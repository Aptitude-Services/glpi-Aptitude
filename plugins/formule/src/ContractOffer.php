<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDBTM;
use CommonGLPI;
use Contract;
use ContractType;
use Dropdown;
use Html;
use Session;
use SLM;

/**
 * Contenu de l'offre d'un contrat.
 *
 * Contenu final = critères de la formule + suppléments − exclusions.
 *
 * Règles :
 *  - type de contrat (formule active) obligatoire ;
 *  - un critère de la formule n'est jamais enregistré comme supplément ;
 *  - on ne peut exclure qu'un critère de la formule ;
 *  - le forfait de tickets est recopié de la formule à la création, puis modifiable ;
 *  - référence APT<n>-<JJMM>/COM/<AAAA> attribuée à la création, jamais modifiée.
 */
class ContractOffer extends CommonDBTM
{
    public const MODE_EXTRA    = 'extra';
    public const MODE_EXCLUDED = 'excluded';

    // Pas de redéclaration de $rightname (typée en GLPI 12, non typée en 11) :
    // les droits sont contrôlés sur le contrat lui-même ($contract->can()).

    public static function getTypeName($nb = 0)
    {
        return __('Contenu de l\'offre', 'formule');
    }

    public static function getIcon()
    {
        return 'ti ti-list-check';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Contract || $item->isNewItem() || $withtemplate || !Contract::canView()) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(1), 0, $item::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Contract) {
            self::showForContract($item);
        }
        return true;
    }

    // ---------------------------------------------------------------------
    // Hooks du contrat
    // ---------------------------------------------------------------------

    /**
     * Avant création : formule obligatoire et active, référence attribuée.
     * Les gabarits de contrat ne sont pas contrôlés.
     */
    public static function preAddContract(Contract $contract): void
    {
        if (!is_array($contract->input) || !empty($contract->input['is_template'])) {
            return;
        }

        $formula = Formula::getForContractType((int) ($contract->input['contracttypes_id'] ?? 0));
        if ($formula === null || !$formula['is_active']) {
            Session::addMessageAfterRedirect(
                __('Le type de contrat est obligatoire et doit être une formule active.', 'formule'),
                false,
                ERROR
            );
            $contract->input = false;
            return;
        }

        $contract->input['num'] = Reference::next();
    }

    /**
     * Avant modification : référence figée, formule toujours obligatoire.
     */
    public static function preUpdateContract(Contract $contract): void
    {
        if (!is_array($contract->input) || !empty($contract->fields['is_template'])) {
            return;
        }

        // La référence ne se modifie jamais (une fois attribuée).
        if (array_key_exists('num', $contract->input) && (string) $contract->fields['num'] !== '') {
            unset($contract->input['num']);
        }

        if (array_key_exists('contracttypes_id', $contract->input)) {
            $new_type = (int) $contract->input['contracttypes_id'];
            if ($new_type !== (int) $contract->fields['contracttypes_id'] && Formula::getForContractType($new_type) === null) {
                Session::addMessageAfterRedirect(
                    __('Le type de contrat est obligatoire et doit être une formule.', 'formule'),
                    false,
                    ERROR
                );
                unset($contract->input['contracttypes_id']);
            }
        }
    }

    /**
     * Après modification : si la formule a changé, retire les suppléments et
     * exclusions devenus incohérents.
     */
    public static function afterUpdateContract(Contract $contract): void
    {
        if (in_array('contracttypes_id', $contract->updates ?? [], true)) {
            self::normalizeForContract($contract->getID());
        }
    }

    /**
     * Après création : offre initialisée avec le forfait de la formule.
     */
    public static function initForContract(Contract $contract): void
    {
        if (!empty($contract->fields['is_template'])) {
            return;
        }
        $formula = Formula::getForContractType((int) $contract->fields['contracttypes_id']);
        $offer = new self();
        $offer->add([
            'contracts_id' => $contract->getID(),
            'ticket_quota' => $formula['ticket_quota'] ?? null,
        ]);
    }

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * @return array{formula: array<string,mixed>|null, included: int[], extras: int[], excluded: int[], final: int[]}
     */
    public static function getContent(int $contracts_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $contract = new Contract();
        $formula  = $contract->getFromDB($contracts_id)
            ? Formula::getForContractType((int) $contract->fields['contracttypes_id'])
            : null;
        $included = $formula ? Formula::getCriterionIds((int) $formula['id']) : [];

        $extras = $excluded = [];
        foreach (
            $DB->request([
                'FROM'  => 'glpi_plugin_formule_contractoffers_criterions',
                'WHERE' => ['contracts_id' => $contracts_id],
            ]) as $row
        ) {
            if ($row['mode'] === self::MODE_EXCLUDED) {
                $excluded[] = (int) $row['plugin_formule_criterions_id'];
            } else {
                $extras[] = (int) $row['plugin_formule_criterions_id'];
            }
        }

        return [
            'formula'  => $formula,
            'included' => $included,
            'extras'   => $extras,
            'excluded' => $excluded,
            'final'    => array_values(array_diff(array_unique(array_merge($included, $extras)), $excluded)),
        ];
    }

    // ---------------------------------------------------------------------
    // Affichage
    // ---------------------------------------------------------------------

    public static function showForContract(Contract $contract): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $contracts_id = $contract->getID();
        $content      = self::getContent($contracts_id);
        $formula      = $content['formula'];
        $canedit      = $contract->can($contracts_id, UPDATE);
        $disabled     = $canedit ? '' : ' disabled';

        if ($formula === null) {
            echo '<div class="alert alert-warning">' . htmlescape(__('Ce contrat n\'a pas de formule : choisissez un type de contrat configuré comme formule.', 'formule')) . '</div>';
            return;
        }

        $offer = new self();
        $offer->getFromDBByCrit(['contracts_id' => $contracts_id]);

        echo '<form method="post" action="' . htmlescape($CFG_GLPI['root_doc'] . '/plugins/formule/front/contractoffer.form.php') . '">';
        echo Html::hidden('contracts_id', ['value' => $contracts_id]);

        // En-tête : formule, SLM (lu sur la formule, pas sur le contrat), forfait.
        echo '<div class="card mb-3"><div class="card-body row g-3">';
        echo '<div class="col-md-4"><div class="text-muted small">' . htmlescape(Formula::getTypeName(1)) . '</div><div class="fw-bold">'
            . htmlescape(Dropdown::getDropdownName(ContractType::getTable(), (int) $contract->fields['contracttypes_id'])) . '</div></div>';
        echo '<div class="col-md-4"><div class="text-muted small">' . htmlescape(__('SLM (hérité de la formule)', 'formule')) . '</div><div>'
            . htmlescape(Dropdown::getDropdownName(SLM::getTable(), (int) $formula['slms_id'])) . '</div></div>';
        echo '<div class="col-md-4"><label class="form-label text-muted small" for="formule_quota">' . htmlescape(__('Forfait de tickets (informatif)', 'formule')) . '</label>';
        echo '<input type="number" min="0" class="form-control" id="formule_quota" name="ticket_quota" value="'
            . htmlescape((string) ($offer->fields['ticket_quota'] ?? '')) . '" placeholder="' . htmlescape(__('Illimité', 'formule')) . '"' . $disabled . '></div>';
        echo '</div></div>';

        // Critères par catégorie, avec leur badge.
        echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title">' . htmlescape(__('Critères de service', 'formule')) . '</h3></div>';
        echo '<div class="card-body row">';
        foreach (Criterion::getActiveByCategory() as $category => $criteria) {
            echo '<div class="col-md-6 mb-3"><h4 class="h5">' . htmlescape($category) . '</h4>';
            echo '<table class="table table-sm align-middle mb-0"><tbody>';
            foreach ($criteria as $c) {
                $in_formula = in_array($c['id'], $content['included'], true);
                $is_extra   = in_array($c['id'], $content['extras'], true);
                $is_exclude = in_array($c['id'], $content['excluded'], true);

                if ($in_formula && !$is_exclude) {
                    $badge = '<span class="badge bg-blue-lt">' . htmlescape(__('Inclus dans la formule', 'formule')) . '</span>';
                } elseif ($in_formula) {
                    $badge = '<span class="badge bg-red-lt">' . htmlescape(__('Exclu pour ce contrat', 'formule')) . '</span>';
                } elseif ($is_extra) {
                    $badge = '<span class="badge bg-green-lt">' . htmlescape(__('Option personnalisée', 'formule')) . '</span>';
                } else {
                    $badge = '';
                }

                echo '<tr><td' . ($is_exclude ? ' class="text-decoration-line-through text-muted"' : '') . ' title="' . htmlescape($c['comment']) . '">'
                    . htmlescape($c['name']) . ' <span class="text-muted small">' . htmlescape($c['code']) . '</span></td>';
                echo '<td>' . $badge . '</td><td class="text-end text-nowrap">';
                if ($in_formula) {
                    // Critère de la formule : coché et grisé ; seule action possible = l'exclure.
                    echo '<input class="form-check-input me-1" type="checkbox" checked disabled>';
                    echo '<label class="small"><input class="form-check-input me-1" type="checkbox" name="excluded[]" value="' . $c['id'] . '"'
                        . ($is_exclude ? ' checked' : '') . $disabled . '>' . htmlescape(__('Exclure', 'formule')) . '</label>';
                } else {
                    echo '<label class="small"><input class="form-check-input me-1" type="checkbox" name="extras[]" value="' . $c['id'] . '"'
                        . ($is_extra ? ' checked' : '') . $disabled . '>' . htmlescape(__('Supplément', 'formule')) . '</label>';
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div>';

        if ($canedit) {
            echo '<button type="submit" name="save" class="btn btn-primary">'
                . '<i class="ti ti-device-floppy me-1"></i>' . htmlescape(_x('button', 'Save')) . '</button>';
        }
        Html::closeForm();
    }

    // ---------------------------------------------------------------------
    // Enregistrement
    // ---------------------------------------------------------------------

    public static function handlePost(array $post): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $contracts_id = (int) ($post['contracts_id'] ?? 0);
        $contract = new Contract();
        if (!$contract->getFromDB($contracts_id) || !$contract->can($contracts_id, UPDATE)) {
            Session::addMessageAfterRedirect(__('Contrat introuvable ou non modifiable.', 'formule'), false, ERROR);
            return false;
        }

        $content  = self::getContent($contracts_id);
        $included = $content['included'];

        $quota = trim((string) ($post['ticket_quota'] ?? ''));
        if ($quota !== '' && !ctype_digit($quota)) {
            Session::addMessageAfterRedirect(__('Le forfait de tickets doit être un entier positif (ou vide).', 'formule'), false, ERROR);
            return false;
        }

        $extras   = array_values(array_unique(array_filter(array_map('intval', (array) ($post['extras'] ?? [])))));
        $excluded = array_values(array_unique(array_filter(array_map('intval', (array) ($post['excluded'] ?? [])))));

        // Règle : on ne peut exclure qu'un critère de la formule.
        if (array_diff($excluded, $included) !== []) {
            Session::addMessageAfterRedirect(__('Seul un critère de la formule peut être exclu.', 'formule'), false, ERROR);
            return false;
        }
        // Règle : un critère de la formule n'est jamais un supplément (ignoré sans erreur).
        $extras = array_values(array_diff($extras, $included));

        $offer = new self();
        if ($offer->getFromDBByCrit(['contracts_id' => $contracts_id])) {
            $offer->update(['id' => $offer->getID(), 'ticket_quota' => $quota === '' ? null : (int) $quota]);
        } else {
            $offer->add(['contracts_id' => $contracts_id, 'ticket_quota' => $quota === '' ? null : (int) $quota]);
        }

        $DB->delete('glpi_plugin_formule_contractoffers_criterions', ['contracts_id' => $contracts_id]);
        foreach ([self::MODE_EXTRA => $extras, self::MODE_EXCLUDED => $excluded] as $mode => $ids) {
            foreach ($ids as $criterions_id) {
                $DB->insert('glpi_plugin_formule_contractoffers_criterions', [
                    'contracts_id'                 => $contracts_id,
                    'plugin_formule_criterions_id' => $criterions_id,
                    'mode'                         => $mode,
                ]);
            }
        }

        Session::addMessageAfterRedirect(__('Contenu de l\'offre enregistré.', 'formule'));
        return true;
    }

    /**
     * Retire les suppléments déjà inclus dans la formule et les exclusions
     * qui ne portent plus sur un critère de la formule.
     */
    public static function normalizeForContract(int $contracts_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $content = self::getContent($contracts_id);
        $table   = 'glpi_plugin_formule_contractoffers_criterions';

        if ($content['included'] !== []) {
            $DB->delete($table, [
                'contracts_id'                 => $contracts_id,
                'mode'                         => self::MODE_EXTRA,
                'plugin_formule_criterions_id' => $content['included'],
            ]);
        }

        $orphan_exclusions = array_values(array_diff($content['excluded'], $content['included']));
        if ($orphan_exclusions !== []) {
            $DB->delete($table, [
                'contracts_id'                 => $contracts_id,
                'mode'                         => self::MODE_EXCLUDED,
                'plugin_formule_criterions_id' => $orphan_exclusions,
            ]);
        }
    }

    public static function normalizeForContractType(int $contracttypes_id): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        foreach (
            $DB->request([
                'SELECT' => 'id',
                'FROM'   => Contract::getTable(),
                'WHERE'  => ['contracttypes_id' => $contracttypes_id, 'is_template' => 0],
            ]) as $row
        ) {
            self::normalizeForContract((int) $row['id']);
        }
    }
}
