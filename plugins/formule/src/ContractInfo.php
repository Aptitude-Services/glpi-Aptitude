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
use Log;
use Manufacturer;
use Session;

/**
 * Suivi d'un contrat, à part du type de contrat (la formule) : table
 * glpi_plugin_formule_contractinfos, une ligne par contrat.
 *
 * Activité :
 *  - Support N2 : nous assurons le niveau 2 sur la solution d'un autre éditeur ;
 *  - Support N3 : nous sommes constructeur de la solution, donc le niveau 3 ;
 *  - À qualifier : contrat d'avant ce champ, ou copie d'un contrat.
 *
 * Statut : calculé, jamais saisi (ContractStatus). La table ne sert qu'à porter sa colonne.
 *
 * Ingénieurs responsables : ContractEngineer, saisis dans le même bloc de la fiche.
 *
 * L'activité est obligatoire à la création. Chaque activité a ses propres champs (éditeur et escalade,
 * ou produit et équipe N3), réservés à notre équipe : un compte client voit seulement
 * « Support N2 » ou « Support N3 ».
 */
class ContractInfo extends CommonDBChild
{
    public const ACTIVITY_NONE = 'none';
    public const ACTIVITY_N2   = 'n2';
    public const ACTIVITY_N3   = 'n3';

    /** Options de recherche ajoutées aux contrats (plage réservée au plugin : 31501 à 31599). */
    public const SEARCH_STATUS   = 31511;
    public const SEARCH_ACTIVITY = 31512;

    /** Nom du groupe de champs dans le formulaire du contrat. */
    private const INPUT = '_formule';

    /** Champs propres à chaque activité. */
    private const FIELDS = [
        self::ACTIVITY_N2 => ['manufacturers_id', 'publisher_reference', 'escalation_contact', 'publisher_end_date'],
        self::ACTIVITY_N3 => ['product', 'product_version', 'groups_id'],
    ];

    public static string $itemtype = Contract::class;
    public static string $items_id = 'contracts_id';

    /** Rien dans l'historique du contrat, que le client peut lire, sauf l'activité (voir save()). */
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
     * @return array<string, string>
     */
    public static function getActivities(): array
    {
        return [
            self::ACTIVITY_NONE => __('À qualifier', 'formule'),
            self::ACTIVITY_N2   => __('Support N2', 'formule'),
            self::ACTIVITY_N3   => __('Support N3', 'formule'),
        ];
    }

    /** Pastille de l'activité. « À qualifier » est une étape interne : rien pour un compte client. */
    public static function activityBadge(string $activity): string
    {
        $activity = isset(self::getActivities()[$activity]) ? $activity : self::ACTIVITY_NONE;
        if ($activity === self::ACTIVITY_NONE && ClientAccount::isClient()) {
            return '';
        }
        $class = match ($activity) {
            self::ACTIVITY_N2 => 'bg-azure-lt',
            self::ACTIVITY_N3 => 'bg-purple-lt',
            default           => 'bg-orange-lt',
        };
        return '<span class="badge ' . $class . '">' . htmlescape(self::getActivities()[$activity]) . '</span>';
    }

    /**
     * @return array<string, mixed> valeurs enregistrées, ou valeurs par défaut
     */
    public static function getForContract(int $contracts_id): array
    {
        $defaults = [
            'activity'            => self::ACTIVITY_NONE,
            'notify_client'       => 0,
            'manufacturers_id'    => 0,
            'publisher_reference' => '',
            'escalation_contact'  => '',
            'publisher_end_date'  => null,
            'product'             => '',
            'product_version'     => '',
            'groups_id'           => 0,
        ];
        $info = new self();
        return $contracts_id > 0 && $info->getFromDBByCrit(['contracts_id' => $contracts_id])
            ? $info->fields + $defaults
            : $defaults;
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
            'activities'     => self::getActivities(),
            'activity_badge' => self::activityBadge((string) $info['activity']),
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
        $text   = match (true) {
            $last === null                             => __('Renseignez la date de début, puis la durée ou la date de fin.', 'formule'),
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

    /**
     * Avant création d'un contrat : l'activité est obligatoire. Un gabarit peut s'en passer ; la
     * copie d'un contrat est « À qualifier ».
     */
    public static function preAddContract(Contract $contract): void
    {
        self::ignoreManualStatus($contract);
        if (!is_array($contract->input) || !empty($contract->input['is_template']) || !empty($contract->input['clone'])) {
            return;
        }

        $activity = $contract->input[self::INPUT]['activity'] ?? null;
        if (!is_string($activity) || !isset(self::FIELDS[$activity])) {
            Session::addMessageAfterRedirect(
                htmlescape(__('L\'activité du contrat est obligatoire : Support N2 ou Support N3.', 'formule')),
                false,
                ERROR
            );
            $contract->input = false;
        }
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
            unset($posted['engineers']);
        }

        $info    = new self();
        $exists  = $info->getFromDBByCrit(['contracts_id' => $contracts_id]);
        $current = $exists ? (string) $info->fields['activity'] : self::ACTIVITY_NONE;

        if (($posted['activity'] ?? null) === self::ACTIVITY_NONE && $current !== self::ACTIVITY_NONE) {
            Session::addMessageAfterRedirect(
                htmlescape(__('L\'activité du contrat est obligatoire : elle n\'a pas été changée.', 'formule')),
                false,
                WARNING
            );
            unset($posted['activity']);
        }

        $input = ['contracts_id' => $contracts_id] + $posted;
        $saved = $exists ? $info->update(['id' => $info->getID()] + $input) : $info->add($input);

        $activity = (string) ($info->fields['activity'] ?? $current);
        if ($saved && $exists && $activity !== $current) {
            $labels = self::getActivities();
            Log::history($contracts_id, Contract::class, [self::SEARCH_ACTIVITY, $labels[$current] ?? '', $labels[$activity] ?? '']);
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
        if (isset($input['activity']) && !isset(self::getActivities()[$input['activity']])) {
            unset($input['activity']);
        }
        foreach (['publisher_reference', 'escalation_contact', 'product', 'product_version'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = mb_substr(trim((string) $input[$field]), 0, 255);
            }
        }
        foreach (['manufacturers_id', 'groups_id'] as $field) {
            if (isset($input[$field])) {
                $input[$field] = max(0, (int) $input[$field]);
            }
        }
        if (isset($input['notify_client'])) {
            $input['notify_client'] = empty($input['notify_client']) ? 0 : 1;
        }
        if (array_key_exists('publisher_end_date', $input)) {
            $date = (string) $input['publisher_end_date'];
            $input['publisher_end_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : 'NULL';
        }
        return $input;
    }

    // ---------------------------------------------------------------------
    // Liste des contrats
    // ---------------------------------------------------------------------

    /**
     * Colonnes et critères ajoutés aux contrats (hook getAddSearchOptionsNew). Un compte client
     * n'a que le statut et l'activité.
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
                'computation'        => ContractStatus::getSqlExpression(),
                'massiveaction'      => false,
                'nometa'             => true,
                'joinparams'         => $child,
            ],
            [
                'id'                 => self::SEARCH_ACTIVITY,
                'table'              => $table,
                'field'              => 'activity',
                'name'               => __('Activité', 'formule'),
                'datatype'           => 'specific',
                'searchtype'         => ['equals', 'notequals'],
                // Critère : getSearchCriterion().
                'computation'        => self::getActivitySql('TABLE'),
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
            'id'            => 31513,
            'table'         => Manufacturer::getTable(),
            'field'         => 'name',
            'name'          => __('Éditeur', 'formule'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
            'nometa'        => true,
            'joinparams'    => ['beforejoin' => ['table' => $table, 'joinparams' => $child]],
        ];
        $tab[] = [
            'id'            => 31519,
            'table'         => 'glpi_groups',
            'field'         => 'completename',
            'name'          => __('Équipe N3', 'formule'),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
            'nometa'        => true,
            'joinparams'    => ['beforejoin' => ['table' => $table, 'joinparams' => $child]],
        ];
        foreach (
            [
                31514 => ['publisher_reference', __('Référence du contrat éditeur', 'formule'), 'string'],
                31515 => ['escalation_contact', __('Contact d\'escalade', 'formule'), 'string'],
                31516 => ['publisher_end_date', __('Fin chez l\'éditeur', 'formule'), 'date'],
                31517 => ['product', __('Produit', 'formule'), 'string'],
                31518 => ['product_version', __('Version', 'formule'), 'string'],
                31520 => ['notify_client', __('Alertes de fin envoyées au client', 'formule'), 'bool'],
            ] as $id => [$field, $name, $datatype]
        ) {
            $tab[] = [
                'id'            => $id,
                'table'         => $table,
                'field'         => $field,
                'name'          => $name,
                'datatype'      => $datatype,
                'maybefuture'   => true,
                'massiveaction' => false,
                'nometa'        => true,
                'joinparams'    => $child,
            ];
        }
        return $tab;
    }

    /**
     * Condition SQL d'un critère sur une valeur calculée (hook « addWhere ») : pour ces colonnes,
     * GLPI comparerait la table du plugin et non la valeur affichée.
     *
     * @param mixed $value valeur choisie, ou texte cherché
     *
     * @return string chaîne vide : colonne laissée à GLPI
     */
    public static function getSearchCriterion(int $option, mixed $value, string $searchtype, bool $not): string
    {
        [$expression, $labels] = match ($option) {
            self::SEARCH_STATUS   => [ContractStatus::getSqlExpression(), ContractStatus::getLabels()],
            self::SEARCH_ACTIVITY => [self::getActivitySql('`' . self::getTable() . '`'), self::getActivities()],
            default               => [null, []],
        };
        if ($expression === null) {
            return '';
        }

        $value = (string) $value;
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
        return "($expression) " . ($not ? 'NOT IN' : 'IN') . " ('" . implode("', '", $keys) . "')";
    }

    /** Contrat sans ligne dans la table : à qualifier. */
    private static function getActivitySql(string $table): string
    {
        return "IFNULL($table.`activity`, '" . self::ACTIVITY_NONE . "')";
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'activity') {
            return self::activityBadge((string) ($values[$field] ?? ''));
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
        if ($field === 'activity' || $field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray(
                $name,
                $field === 'status' ? ContractStatus::getLabels() : self::getActivities(),
                $options
            );
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }
}
