<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonDBChild;
use Contract;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;
use Html;

/**
 * Suivi d'un contrat, à part du type de contrat (la formule) : table
 * glpi_plugin_formule_contractinfos, une ligne par contrat.
 *
 * Statut : calculé, jamais saisi (ContractStatus). La table ne sert qu'à porter sa colonne.
 *
 * Ingénieurs responsables : ContractEngineer, saisis dans le même bloc de la fiche.
 *
 * L'activité (Support N2 ou N3) et ses champs sont retirés depuis la 0.10.1, en attendant une nouvelle
 * définition. Leurs colonnes et les valeurs saisies restent dans la table, sans être lues.
 */
class ContractInfo extends CommonDBChild
{
    /** Option de recherche ajoutée aux contrats (plage réservée au plugin : 31501 à 31599). */
    public const SEARCH_STATUS = 31511;

    /** Nom du groupe de champs dans le formulaire du contrat. */
    private const INPUT = '_formule';

    public static string $itemtype = Contract::class;
    public static string $items_id = 'contracts_id';

    /** Rien dans l'historique du contrat, que le client peut lire. */
    public static bool $logs_for_parent = false;

    public static function getTypeName($nb = 0)
    {
        return __('Suivi du contrat', 'formule');
    }

    public static function canView(): bool
    {
        return !ClientAccount::isClient() && parent::canView();
    }

    /**
     * @return array<string, mixed> valeurs enregistrées, ou valeurs par défaut
     */
    public static function getForContract(int $contracts_id): array
    {
        $info = new self();
        return $contracts_id > 0 && $info->getFromDBByCrit(['contracts_id' => $contracts_id])
            ? $info->fields
            : ['notify_client' => 0];
    }

    // ---------------------------------------------------------------------
    // Formulaire du contrat
    // ---------------------------------------------------------------------

    /**
     * Hook « post_item_form » : bas de la fiche contrat (création, modification, gabarit).
     *
     * @param array{item?: mixed, options?: array<string, mixed>} $params
     */
    public static function showInContractForm(array $params): void
    {
        $contract = $params['item'] ?? null;
        if (!$contract instanceof Contract) {
            return;
        }

        $contracts_id = (int) ($contract->fields['id'] ?? 0);
        $info         = self::getForContract($contracts_id);
        // Création refusée : la saisie est gardée, comme les autres champs du formulaire.
        $saved = $contract->fields[self::INPUT] ?? null;
        if (is_array($saved)) {
            $info = array_merge($info, array_intersect_key($saved, $info));
        }

        TemplateRenderer::getInstance()->display('@formule/contract_info.html.twig', [
            'is_client'      => ClientAccount::isClient(),
            // Date de fin, qui calcule la durée : seulement là où la durée se modifie.
            'can_edit'       => !ClientAccount::isClient() && ($contracts_id <= 0 || $contract->can($contracts_id, UPDATE)),
            // Fin de la durée saisie, sans les reconductions tacites : période en cours au premier jour.
            'end_date'       => ContractStatus::lastDay($contract->fields, substr((string) ($contract->fields['begin_date'] ?? ''), 0, 10)),
            'is_new'         => $contracts_id <= 0 || (int) ($params['options']['withtemplate'] ?? 0) === 2,
            'is_template'    => !empty($contract->fields['is_template']),
            'input'          => self::INPUT,
            'info'           => $info,
            'engineers'      => ClientAccount::isClient()
                ? null
                : ContractEngineer::getFormData($contracts_id, is_array($saved) ? ($saved['engineers'] ?? null) : null),
            'status'         => self::statusSummary($contract->fields),
            'alerts'         => ClientAccount::isClient() ? '' : ContractAlert::summary($contract->fields),
            'alert_delays'   => ContractAlertSetting::describe(ContractAlertSetting::getForEntity(
                (int) ($contract->fields['entities_id'] ?? $_SESSION['glpiactive_entity'] ?? 0)
            )),
        ]);
    }

    /**
     * Statut et dernier jour, pour la fiche.
     *
     * @param array<string, mixed> $contract
     */
    private static function statusSummary(array $contract): string
    {
        $status = ContractStatus::of($contract);
        $last   = ContractStatus::lastDay($contract);
        if ($last === null) {
            // Ce qui manque se lit au survol de la pastille.
            return '<span tabindex="0" data-bs-toggle="tooltip" data-bs-trigger="hover focus" title="'
                . htmlescape(__('Renseignez la date de début, puis la durée ou la date de fin.', 'formule')) . '">'
                . ContractStatus::badge($status) . '</span>';
        }
        $text   = match (true) {
            ContractStatus::isTacit($contract)         => sprintf(__('Tacite reconduction, période en cours jusqu\'au %s inclus', 'formule'), Html::convDate($last)),
            $status === ContractStatus::EXPIRED        => sprintf(__('Terminé le %s', 'formule'), Html::convDate($last)),
            $status === ContractStatus::UPCOMING       => sprintf(__('Du %1$s au %2$s inclus', 'formule'), Html::convDate($contract['begin_date']), Html::convDate($last)),
            default                                    => sprintf(__('Jusqu\'au %s inclus', 'formule'), Html::convDate($last)),
        };
        return ContractStatus::badge($status) . ' <span class="text-muted ms-1">' . htmlescape($text) . '</span>';
    }

    /**
     * Le statut est calculé : un statut choisi à la main (formulaire, action sur plusieurs contrats,
     * API) n'est pas enregistré. Les valeurs déjà en base ne changent pas.
     */
    private static function ignoreManualStatus(Contract $contract): void
    {
        if (is_array($contract->input)) {
            unset($contract->input['states_id']);
        }
    }

    public static function preAddContract(Contract $contract): void
    {
        self::ignoreManualStatus($contract);
    }

    public static function afterAddContract(Contract $contract): void
    {
        if (is_array($contract->input[self::INPUT] ?? null)) {
            self::save($contract->getID(), $contract->input[self::INPUT]);
            ContractEngineer::syncTickets($contract->getID());
        }
    }

    /**
     * Avant modification : enregistré ici, car GLPI n'appelle pas le hook « item_update » quand
     * aucun champ natif du contrat ne change.
     */
    public static function preUpdateContract(Contract $contract): void
    {
        self::ignoreManualStatus($contract);
        $posted = is_array($contract->input) ? ($contract->input[self::INPUT] ?? null) : null;
        if (is_array($posted) && !ClientAccount::isClient()) {
            self::save($contract->getID(), $posted);
            ContractEngineer::syncTicketsAfterUpdate($contract);
        }
    }

    public static function purgeContract(Contract $contract): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::getTable(), ['contracts_id' => $contract->getID()]);
    }

    /**
     * @param array<string, mixed> $posted
     */
    private static function save(int $contracts_id, array $posted): void
    {
        if (array_key_exists('engineers', $posted)) {
            ContractEngineer::save($contracts_id, $posted['engineers']);
        }

        $info  = new self();
        $input = ['contracts_id' => $contracts_id] + array_intersect_key($posted, ['notify_client' => true]);
        if ($info->getFromDBByCrit(['contracts_id' => $contracts_id])) {
            $info->update(['id' => $info->getID()] + $input);
        } else {
            $info->add($input);
        }
    }

    public function prepareInputForAdd($input)
    {
        return parent::prepareInputForAdd(self::sanitize($input));
    }

    public function prepareInputForUpdate($input)
    {
        return parent::prepareInputForUpdate(self::sanitize($input));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private static function sanitize(array $input): array
    {
        if (isset($input['notify_client'])) {
            $input['notify_client'] = empty($input['notify_client']) ? 0 : 1;
        }
        return $input;
    }

    // ---------------------------------------------------------------------
    // Liste des contrats
    // ---------------------------------------------------------------------

    /**
     * Colonnes et critères ajoutés aux contrats (hook getAddSearchOptionsNew). Un compte client
     * n'a que le statut.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getSearchOptionsForContract(): array
    {
        $table = self::getTable();
        $child = ['jointype' => 'child'];
        $tab   = [
            ['id' => 'formule', 'name' => self::getTypeName(1)],
            [
                'id'                 => self::SEARCH_STATUS,
                'table'              => $table,
                'field'              => 'status',
                'name'               => __('Statut', 'formule'),
                'datatype'           => 'specific',
                'searchtype'         => ['equals', 'notequals'],
                // Calculé sur le contrat lui-même : aucune ligne n'est nécessaire dans la table.
                // Critère : getSearchCriterion().
                'computation'        => ContractStatus::getSqlExpression(),
                'massiveaction'      => false,
                'nometa'             => true,
                'joinparams'         => $child,
            ],
        ];
        if (ClientAccount::isClient()) {
            return $tab;
        }

        $tab[] = ContractEngineer::getSearchOption();
        $tab[] = [
            'id'            => 31520,
            'table'         => $table,
            'field'         => 'notify_client',
            'name'          => __('Alertes de fin envoyées au client', 'formule'),
            'datatype'      => 'bool',
            'massiveaction' => false,
            'nometa'        => true,
            'joinparams'    => $child,
        ];
        return $tab;
    }

    /**
     * Condition SQL d'un critère sur le statut calculé (hook « addWhere ») : pour cette colonne,
     * GLPI comparerait la table du plugin et non la valeur affichée.
     *
     * @param mixed $value valeur choisie, ou texte cherché
     *
     * @return string chaîne vide : colonne laissée à GLPI
     */
    public static function getSearchCriterion(int $option, mixed $value, string $searchtype, bool $not): string
    {
        if ($option !== self::SEARCH_STATUS) {
            return '';
        }

        $labels = ContractStatus::getLabels();
        $value  = (string) $value;
        if (in_array($searchtype, ['equals', 'notequals'], true)) {
            $keys = array_intersect(array_keys($labels), [$value]);
        } else {
            // Texte cherché dans les colonnes affichées : comparé aux libellés.
            $keys = array_keys(array_filter(
                $labels,
                static fn(string $label): bool => $value !== '' && mb_stripos($label, $value) !== false
            ));
        }
        if (in_array($searchtype, ['notequals', 'notcontains'], true)) {
            $not = !$not;
        }
        if ($keys === []) {
            return $not ? '1 = 1' : '1 = 0';
        }
        // Les clés viennent de la liste des libellés, jamais de la saisie.
        return '(' . ContractStatus::getSqlExpression() . ') ' . ($not ? 'NOT IN' : 'IN') . " ('" . implode("', '", $keys) . "')";
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            return ContractStatus::badge((string) ($values[$field] ?? ''));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, ContractStatus::getLabels(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
