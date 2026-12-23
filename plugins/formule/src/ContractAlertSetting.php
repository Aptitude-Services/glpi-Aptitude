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

use CommonGLPI;
use DbUtils;
use Entity;
use Glpi\Application\View\TemplateRenderer;
use Log;
use Notification_NotificationTemplate;
use Plugin;
use Session;

/**
 * Échéances des alertes de fin de contrat, réglées par entité : onglet « Échéances des contrats »
 * de l'entité, réservé au super-administrateur.
 *
 * Une ligne de glpi_plugin_formule_contractalertsettings par entité qui a son propre réglage. Sans
 * ligne, l'entité suit son entité parente ; l'entité racine sans ligne garde les échéances d'origine
 * (ContractAlert::DEFAULT_MONTHS).
 *
 * Un changement s'applique aussitôt aux contrats de l'entité et des sous-entités qui la suivent :
 * voir ContractAlert::schedule(). Une alerte déjà envoyée n'est ni effacée ni renvoyée.
 */
class ContractAlertSetting extends CommonGLPI
{
    private const TABLE = 'glpi_plugin_formule_contractalertsettings';

    /** Échéances possibles par entité, en plus du dernier jour. */
    private const MAX_ENTRIES = 12;

    /** Cases affichées au départ ; le bouton « + » en ajoute, jusqu'à MAX_ENTRIES. */
    private const SHOWN_ENTRIES = 4;

    private const MAX_MONTHS = 60;

    /** @var array<int, list<int>>|null entité => mois avant la fin, du plus grand au plus petit */
    private static ?array $settings = null;

    /** @var array<int, int> entité => entité parente */
    private static array $parents = [];

    public static function getTypeName($nb = 0)
    {
        return __('Échéances des contrats', 'formule');
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-time';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$item instanceof Entity || $item->isNewItem() || !self::canEdit($item)) {
            return '';
        }
        return self::createTabEntry(self::getTypeName(), 0, $item::class, self::getIcon());
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof Entity && self::canEdit($item)) {
            self::showForEntity($item);
        }
        return true;
    }

    private static function canEdit(Entity $entity): bool
    {
        return ContractOffer::isSuperAdmin()
            && !ClientAccount::isClient()
            && Entity::canUpdate()
            && $entity->canUpdateItem();
    }

    // ---------------------------------------------------------------------
    // Lecture
    // ---------------------------------------------------------------------

    /**
     * Échéances d'une entité : son réglage, sinon celui du plus proche parent réglé, sinon celles
     * d'origine.
     *
     * @return list<int> mois avant la fin, du plus grand au plus petit ; 0 = dernier jour
     */
    public static function getForEntity(int $entities_id): array
    {
        $source = self::getSource($entities_id);
        return $source === null ? ContractAlert::DEFAULT_MONTHS : self::getSettings()[$source];
    }

    /** Entité dont le réglage s'applique (elle-même ou un parent), null si aucune n'est réglée. */
    private static function getSource(int $entities_id): ?int
    {
        $settings = self::getSettings();
        while (!isset($settings[$entities_id])) {
            if ($entities_id <= 0) {
                return null;
            }
            $entities_id = self::getParent($entities_id);
        }
        return $entities_id;
    }

    private static function getParent(int $entities_id): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!isset(self::$parents[$entities_id])) {
            $row = $DB->request([
                'SELECT' => 'entities_id',
                'FROM'   => Entity::getTable(),
                'WHERE'  => ['id' => $entities_id],
            ])->current();
            self::$parents[$entities_id] = (int) ($row['entities_id'] ?? 0);
        }
        return self::$parents[$entities_id];
    }

    /**
     * @return array<int, list<int>>
     */
    private static function getSettings(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (self::$settings === null) {
            self::$settings = [];
            foreach ($DB->request(['SELECT' => ['entities_id', 'months'], 'FROM' => self::TABLE]) as $row) {
                $months = $row['months'] === '' ? [] : array_map('intval', explode(',', $row['months']));
                self::$settings[(int) $row['entities_id']] = $months;
            }
        }
        return self::$settings;
    }

    public static function resetCache(): void
    {
        self::$settings = null;
        self::$parents  = [];
    }

    /**
     * « 6 mois, 3 mois, 1 mois avant la fin, puis le dernier jour ».
     *
     * @param list<int> $months
     */
    public static function describe(array $months): string
    {
        $before = array_map(
            static fn(int $value): string => sprintf(__('%d mois', 'formule'), $value),
            array_values(array_filter($months))
        );
        $last_day = in_array(0, $months, true);
        return match (true) {
            $before !== [] && $last_day => sprintf(__('%s avant la fin, puis le dernier jour', 'formule'), implode(', ', $before)),
            $before !== []              => sprintf(__('%s avant la fin', 'formule'), implode(', ', $before)),
            $last_day                   => __('le dernier jour seulement', 'formule'),
            default                     => __('aucune alerte', 'formule'),
        };
    }

    // ---------------------------------------------------------------------
    // Onglet « Échéances des contrats » de l'entité
    // ---------------------------------------------------------------------

    private static function showForEntity(Entity $entity): void
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $entities_id = $entity->getID();
        $is_root     = $entities_id === 0;
        $months      = self::getForEntity($entities_id);
        $parent_id   = $is_root ? 0 : (int) $entity->fields['entities_id'];
        $parent      = new Entity();
        $parent_name = !$is_root && $parent->getFromDB($parent_id) ? (string) $parent->fields['name'] : '';

        TemplateRenderer::getInstance()->display('@formule/contract_alert_setting.html.twig', [
            'action'        => $CFG_GLPI['root_doc'] . '/plugins/formule/front/contractalertsetting.form.php',
            'entities_id'   => $entities_id,
            'is_root'       => $is_root,
            'inherits'      => !$is_root && self::getSource($entities_id) !== $entities_id,
            'parent_name'   => $parent_name,
            'parent_delays' => $is_root ? '' : self::describe(self::getForEntity($parent_id)),
            'months'        => array_pad(array_values(array_filter($months)), self::SHOWN_ENTRIES, ''),
            'max_entries'   => self::MAX_ENTRIES,
            'max_months'    => self::MAX_MONTHS,
            'last_day'      => in_array(0, $months, true),
            'warnings'      => self::getWarnings($months),
        ]);
    }

    /**
     * Ce qui empêcherait une alerte de partir.
     *
     * @param list<int> $months
     *
     * @return list<string>
     */
    private static function getWarnings(array $months): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $warnings = [];
        if (empty($CFG_GLPI['use_notifications']) || !Notification_NotificationTemplate::hasActiveMode()) {
            $warnings[] = __('Les notifications de GLPI sont désactivées : aucune alerte ne part.', 'formule');
        }
        foreach ($months as $value) {
            if (!ContractAlert::hasActiveNotification($value)) {
                $warnings[] = sprintf(
                    __('« %s » : notification désactivée ou supprimée dans Configuration > Notifications, cette alerte ne part pas.', 'formule'),
                    ContractAlert::getLabel($value)
                );
            }
        }
        return $warnings;
    }

    // ---------------------------------------------------------------------
    // Enregistrement
    // ---------------------------------------------------------------------

    /**
     * @param array<mixed> $post
     */
    public static function handlePost(array $post): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $entities_id = filter_var($post['entities_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $entity      = new Entity();
        if ($entities_id === false || !$entity->getFromDB($entities_id) || !self::canEdit($entity)) {
            Session::addMessageAfterRedirect(__s('Entité introuvable ou non modifiable.', 'formule'), false, ERROR);
            return false;
        }

        $before = self::describe(self::getForEntity($entities_id));
        if ($entities_id !== 0 && !empty($post['inherit'])) {
            $DB->delete(self::TABLE, ['entities_id' => $entities_id]);
        } else {
            $months = self::readMonths($post);
            if ($months === null) {
                Session::addMessageAfterRedirect(
                    htmlescape(sprintf(__('Échéances non enregistrées : chaque échéance est un nombre entier de mois, de 1 à %d.', 'formule'), self::MAX_MONTHS)),
                    false,
                    ERROR
                );
                return false;
            }
            $DB->updateOrInsert(
                self::TABLE,
                ['months' => implode(',', $months), 'date_mod' => date('Y-m-d H:i:s')],
                ['entities_id' => $entities_id]
            );
            // Une notification par échéance : celles qui n'existent pas encore sont créées.
            Plugin::includeHook('formule');
            plugin_formule_install_notifications($months);
        }
        self::resetCache();

        $after = self::describe(self::getForEntity($entities_id));
        if ($after !== $before) {
            Log::history(
                $entities_id,
                Entity::class,
                [0, '', sprintf(__('Échéances des contrats : %1$s (avant : %2$s)', 'formule'), $after, $before)],
                '',
                Log::HISTORY_LOG_SIMPLE_MESSAGE
            );
        }
        ContractAlert::scheduleAll(null, array_map('intval', array_values((new DbUtils())->getSonsOf('glpi_entities', $entities_id))));

        Session::addMessageAfterRedirect(htmlescape(sprintf(
            __('Échéances des contrats enregistrées pour « %1$s » : %2$s.', 'formule'),
            $entity->fields['name'],
            $after
        )));
        return true;
    }

    /**
     * Échéances saisies, sans doublon, de la plus lointaine au dernier jour ; une case vide est
     * ignorée.
     *
     * @param array<mixed> $post
     *
     * @return list<int>|null null si une valeur n'est pas valable
     */
    private static function readMonths(array $post): ?array
    {
        $months = [];
        foreach (array_slice(array_values((array) ($post['months'] ?? [])), 0, self::MAX_ENTRIES) as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '?';
            if ($value === '') {
                continue;
            }
            $number = ctype_digit($value) ? (int) $value : 0;
            if ($number < 1 || $number > self::MAX_MONTHS) {
                return null;
            }
            $months[$number] = $number;
        }
        if (!empty($post['last_day'])) {
            $months[0] = 0;
        }
        rsort($months);
        return $months;
    }

    public static function purgeEntity(Entity $entity): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $DB->delete(self::TABLE, ['entities_id' => $entity->getID()]);
        self::resetCache();
    }
}
