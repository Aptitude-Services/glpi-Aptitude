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
use ContractType;
use Dropdown;
use Html;
use Session;
use SLM;

/**
 * Formule (STARTER, BRONZE, SILVER, GOLD, PLATINUM…).
 *
 * Une formule n'est pas un nouvel objet : c'est le type de contrat natif de
 * GLPI (nom, description) complété par un onglet « Formule » :
 *  - SLM obligatoire (calendrier de couverture + SLA P1–P4) ;
 *  - critères inclus, cochés dans le catalogue ;
 *  - forfait de tickets recopié sur chaque nouveau contrat (vide = illimité) ;
 *  - active / inactive (une formule inactive n'est plus proposée).
 */
class Formula extends CommonDBTM
{
    // Pas de redéclaration de $rightname : typée en GLPI 12, non typée en 11,
    // toute redéclaration casse l'une des deux versions. Les droits sont
    // contrôlés sur le type de contrat (ContractType::canUpdate()).

    public static function getTypeName($nb = 0)
    {
        return _n('Formule', 'Formules', $nb, 'formule');
    }

    public static function getIcon()
    {
        return 'ti ti-stack-2';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof ContractType || $item->isNewItem() || !ContractType::canView()) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(1), 0, $item::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof ContractType) {
            self::showForContractType($item);
        }
        return true;
    }

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>|null ligne de la formule, ou null si le type n'en a pas
     */
    public static function getForContractType(int $contracttypes_id): ?array
    {
        if ($contracttypes_id <= 0) {
            return null;
        }
        $formula = new self();
        return $formula->getFromDBByCrit(['contracttypes_id' => $contracttypes_id])
            ? $formula->fields
            : null;
    }

    /**
     * @return int[] identifiants des critères inclus dans la formule
     */
    public static function getCriterionIds(int $formulas_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach (
            $DB->request([
                'SELECT' => 'plugin_formule_criterions_id',
                'FROM'   => 'glpi_plugin_formule_formulas_criterions',
                'WHERE'  => ['plugin_formule_formulas_id' => $formulas_id],
            ]) as $row
        ) {
            $ids[] = (int) $row['plugin_formule_criterions_id'];
        }
        return $ids;
    }

    // ---------------------------------------------------------------------
    // Affichage
    // ---------------------------------------------------------------------

    public static function showForContractType(ContractType $type): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $formula  = self::getForContractType($type->getID());
        $included = $formula ? self::getCriterionIds((int) $formula['id']) : [];
        $canedit  = ContractType::canUpdate();
        $disabled = $canedit ? '' : ' disabled';

        echo '<form method="post" action="' . htmlescape($CFG_GLPI['root_doc'] . '/plugins/formule/front/formula.form.php') . '">';
        echo Html::hidden('contracttypes_id', ['value' => $type->getID()]);

        echo '<div class="card mb-3"><div class="card-body row g-3">';

        echo '<div class="col-md-4"><label class="form-label">' . htmlescape(__('SLM (couverture et SLA P1–P4)', 'formule')) . ' <span class="text-danger">*</span></label>';
        echo Dropdown::show(SLM::class, [
            'name'     => 'slms_id',
            'value'    => (int) ($formula['slms_id'] ?? 0),
            'display'  => false,
            'readonly' => !$canedit,
        ]);
        echo '</div>';

        echo '<div class="col-md-4"><label class="form-label" for="formule_quota">' . htmlescape(__('Forfait de tickets', 'formule')) . '</label>';
        echo '<input type="number" min="0" class="form-control" id="formule_quota" name="ticket_quota" value="'
            . htmlescape((string) ($formula['ticket_quota'] ?? '')) . '" placeholder="' . htmlescape(__('Illimité', 'formule')) . '"' . $disabled . '>';
        echo '<div class="form-text">' . htmlescape(__('Recopié sur chaque nouveau contrat ; vide = illimité.', 'formule')) . '</div></div>';

        echo '<div class="col-md-4"><label class="form-label">' . htmlescape(__('Formule active', 'formule')) . '</label><div>';
        echo Dropdown::showYesNo('is_active', (int) ($formula['is_active'] ?? 1), -1, ['display' => false, 'disabled' => !$canedit]);
        echo '</div></div>';

        echo '</div></div>';

        echo '<div class="card mb-3"><div class="card-header"><h3 class="card-title">'
            . htmlescape(__('Critères inclus', 'formule')) . '</h3></div><div class="card-body row">';
        $groups = Criterion::getActiveByCategory();
        if ($groups === []) {
            echo '<div class="text-muted">' . htmlescape(__('Le catalogue est vide : ajoutez des critères dans Configuration > Intitulés > Critères de service.', 'formule')) . '</div>';
        }
        foreach ($groups as $category => $criteria) {
            echo '<div class="col-md-6 mb-3"><h4 class="h5">' . htmlescape($category) . '</h4>';
            foreach ($criteria as $c) {
                $id = 'formule_crit_' . $c['id'];
                echo '<div class="form-check">';
                echo '<input class="form-check-input" type="checkbox" name="criteria[]" value="' . $c['id'] . '" id="' . $id . '"'
                    . (in_array($c['id'], $included, true) ? ' checked' : '') . $disabled . '>';
                echo '<label class="form-check-label" for="' . $id . '" title="' . htmlescape($c['comment']) . '">'
                    . htmlescape($c['name']) . ' <span class="text-muted small">' . htmlescape($c['code']) . '</span></label>';
                echo '</div>';
            }
            echo '</div>';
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

    /**
     * Enregistre la formule d'un type de contrat et ses critères.
     *
     * Effets sur les contrats existants (héritage « en direct ») :
     *  - un critère ajouté à la formule n'est plus un supplément des contrats ;
     *  - un critère retiré de la formule ne peut plus être une exclusion.
     */
    public static function handlePost(array $post): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $contracttypes_id = (int) ($post['contracttypes_id'] ?? 0);
        $type = new ContractType();
        if (!$type->getFromDB($contracttypes_id) || !$type->can($contracttypes_id, UPDATE)) {
            Session::addMessageAfterRedirect(__('Type de contrat introuvable ou non modifiable.', 'formule'), false, ERROR);
            return false;
        }

        $slms_id = (int) ($post['slms_id'] ?? 0);
        if ($slms_id <= 0) {
            Session::addMessageAfterRedirect(__('Le SLM est obligatoire pour une formule.', 'formule'), false, ERROR);
            return false;
        }

        $quota = trim((string) ($post['ticket_quota'] ?? ''));
        if ($quota !== '' && (!ctype_digit($quota))) {
            Session::addMessageAfterRedirect(__('Le forfait de tickets doit être un entier positif (ou vide).', 'formule'), false, ERROR);
            return false;
        }

        // Seuls des critères existants et actifs peuvent être cochés.
        $criteria = array_values(array_unique(array_filter(array_map('intval', (array) ($post['criteria'] ?? [])))));
        if ($criteria !== []) {
            $criteria = array_map('intval', array_column(iterator_to_array($DB->request([
                'SELECT' => 'id',
                'FROM'   => Criterion::getTable(),
                'WHERE'  => ['id' => $criteria, 'is_active' => 1],
            ])), 'id'));
        }

        $fields = [
            'contracttypes_id' => $contracttypes_id,
            'slms_id'          => $slms_id,
            'ticket_quota'     => $quota === '' ? null : (int) $quota,
            'is_active'        => (int) !empty($post['is_active']),
        ];

        $formula = new self();
        $existing = self::getForContractType($contracttypes_id);
        if ($existing === null) {
            $formulas_id = (int) $formula->add($fields);
        } else {
            $formulas_id = (int) $existing['id'];
            $formula->update(['id' => $formulas_id] + $fields);
        }
        if ($formulas_id <= 0) {
            return false;
        }

        $DB->delete('glpi_plugin_formule_formulas_criterions', ['plugin_formule_formulas_id' => $formulas_id]);
        foreach ($criteria as $criterions_id) {
            $DB->insert('glpi_plugin_formule_formulas_criterions', [
                'plugin_formule_formulas_id'   => $formulas_id,
                'plugin_formule_criterions_id' => $criterions_id,
            ]);
        }

        ContractOffer::normalizeForContractType($contracttypes_id);

        Session::addMessageAfterRedirect(__('Formule enregistrée.', 'formule'));
        return true;
    }
}
