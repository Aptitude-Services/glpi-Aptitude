<?php

/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

/**
 * Entrées masquées du menu du portail (GLPI 11 et 12, présentation moderne) : utilisateurs de
 * l'interface simplifiée et admins clients (voir PluginCustombrandingPortal).
 *
 * Ce menu est construit après le masquage de la carte « Menu » (PluginCustombrandingMenu), qui
 * ne vise que les rubriques de l'interface standard : ses entrées ont donc leur propre réglage.
 *
 * Un formulaire ou le catalogue de services masqué disparaît aussi du bouton « Nouveau ticket »,
 * sauf pour un compte à qui il ne resterait rien pour créer un ticket
 * (PluginCustombrandingPortal::getNewTicketLinks()). Ce n'est qu'un filtre d'affichage : les
 * droits ne changent pas, la page reste accessible par son adresse.
 * « Tableau de bord » et « Mes tickets » ne sont pas masquables.
 *
 * Stockage : clé « portal_menu_hidden » de la configuration = liste JSON de clés
 * (ex. ["form_2","reservation","faq"]), chaîne vide = menu complet. Un formulaire est désigné
 * par son identifiant : il est masqué dans toutes les entités dont une tuile y mène.
 */
class PluginCustombrandingPortalmenu
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'portal_menu_hidden';

    /** Section du formulaire (« <section>_form » : section envoyée ; « <section>_hidden » : cases). */
    public const SECTION = 'portal_menu';

    /** Clé des liens « Validations » (tuile « page de GLPI »). */
    public const APPROVAL = 'approval';

    /** Préfixe de la clé d'un formulaire, suivi de son identifiant. */
    private const FORM_PREFIX = 'form_';

    /** Clés acceptées : entrées du menu de GLPI (Html::generateHelpMenu()), validations, formulaires. */
    private const KEY_PATTERN = '/^(?:create_ticket|reservation|faq|approval|form_[1-9][0-9]{0,9})$/D';

    /** Borne de la configuration stockée. */
    private const MAX_ENTRIES = 500;

    /**
     * Clé d'un formulaire dans la configuration.
     *
     * @param int $forms_id
     *
     * @return string
     */
    public static function getFormKey(int $forms_id): string
    {
        return self::FORM_PREFIX . $forms_id;
    }

    /**
     * Entrées masquées, revalidées à la lecture.
     *
     * @return array<string, true> clé => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(self::CONFIG_KEY);
        return $raw === '' ? [] : self::normalize(json_decode($raw, true));
    }

    /**
     * Retire les entrées masquées du menu natif du portail. « display » suffit : l'entrée n'est
     * plus dessinée, mais son titre reste au fil d'Ariane si la page est ouverte autrement.
     *
     * @param array $menu
     *
     * @return array
     */
    public static function apply(array $menu): array
    {
        foreach (array_keys(self::getHidden()) as $key) {
            if (isset($menu[$key]) && is_array($menu[$key])) {
                $menu[$key]['display'] = false;
            }
        }
        return $menu;
    }

    /**
     * Entrées proposées dans le formulaire, dans l'ordre du menu : formulaires et validations
     * des tuiles de toutes les entités et de tous les profils, puis pages de GLPI. Toutes sont
     * proposées : leur présence dépend des droits de chaque utilisateur, pas de ceux de
     * l'administrateur.
     *
     * @return array<string, array{title: string, icon: string}>
     */
    public static function getChoices(): array
    {
        return self::getTileChoices() + [
            'create_ticket' => ['title' => __('Service catalog'), 'icon' => 'ti ti-brand-telegram'],
            'reservation'   => [
                'title' => _n('Reservation', 'Reservations', Session::getPluralNumber()),
                'icon'  => ReservationItem::getIcon(),
            ],
            'faq'           => ['title' => __('FAQ'), 'icon' => KnowbaseItem::getIcon()],
        ];
    }

    /**
     * @return array<string, array{title: string, icon: string}>
     */
    private static function getTileChoices(): array
    {
        $manager = 'Glpi\\Helpdesk\\Tile\\TilesManager';
        if (!class_exists($manager) || !method_exists($manager, 'getAllTiles')) {
            return [];
        }

        $choices = [];
        $titles  = [];
        foreach ($manager::getInstance()->getAllTiles() as $tile) {
            $link = PluginCustombrandingPortal::describeTile($tile);
            if ($link === null || isset($choices[$link['key']])) {
                continue;
            }
            $choices[$link['key']] = ['title' => $link['title'], 'icon' => $link['icon']];
            $titles[]              = $link['title'];
        }

        // Formulaires différents de même titre (un par client…) : l'identifiant les distingue.
        $count = array_count_values($titles);
        foreach ($choices as $key => $choice) {
            if ($count[$choice['title']] > 1 && strpos($key, self::FORM_PREFIX) === 0) {
                $choices[$key]['title'] .= ' (' . substr($key, strlen(self::FORM_PREFIX)) . ')';
            }
        }
        return $choices;
    }

    /**
     * Nouvelle configuration à partir du formulaire : chaque entrée proposée prend l'état de sa
     * case ; une entrée masquée qui n'est plus proposée (tuile retirée) reste masquée.
     *
     * @param mixed $posted Valeur reçue pour « portal_menu_hidden » : [clé, …]
     *
     * @return string valeur à stocker (JSON), chaîne vide si rien n'est masqué
     */
    public static function buildFromPost($posted): string
    {
        $choices = self::getChoices();
        $hidden  = array_intersect_key(self::normalize($posted), $choices)
            + array_diff_key(self::getHidden(), $choices);
        if (count($hidden) === 0) {
            return '';
        }
        $json = json_encode(array_keys($hidden));
        return is_string($json) ? $json : '';
    }

    /**
     * Ligne « Entrées masquées du menu » de la carte « Portail self-service » (dans le
     * formulaire principal), repliée tant que la présentation moderne n'est pas choisie.
     *
     * @param string $toggle_id Identifiant de l'interrupteur « Présentation moderne »
     *
     * @return void
     */
    public static function showFormRow(string $toggle_id): void
    {
        $hidden = self::getHidden();
        $id     = 'custombranding_' . self::SECTION;

        echo '<fieldset class="border-top pt-2' . (PluginCustombrandingConfig::isPortalModern() ? '' : ' d-none') . '"'
            . ' id="' . PluginCustombrandingToolbox::e($id) . '" aria-labelledby="' . PluginCustombrandingToolbox::e($id . '_title') . '">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        echo '<input type="hidden" name="' . self::SECTION . '_form" value="1">';
        echo '<div class="row g-3 py-2">';
        echo '<div class="col-12 col-lg-4">';
        echo '<div class="form-label fw-bold mb-1" id="' . PluginCustombrandingToolbox::e($id . '_title') . '">'
            . PluginCustombrandingToolbox::e(__('Entries hidden from the menu', 'custombranding')) . '</div>';
        echo '<div class="small text-muted">'
            . PluginCustombrandingToolbox::e(__('For client accounts. Access rights do not change.', 'custombranding')) . '</div>';
        echo '</div>';

        echo '<div class="col-12 col-lg-8"><div class="row g-1">';
        foreach (self::getChoices() as $key => $entry) {
            echo '<div class="col-12 col-sm-6">';
            echo '<label class="form-check mb-1">'
                . '<input type="checkbox" class="form-check-input" name="' . self::SECTION . '_hidden[]"'
                . ' value="' . PluginCustombrandingToolbox::e($key) . '"'
                . (isset($hidden[$key]) ? ' checked' : '') . '>'
                . '<span class="form-check-label">'
                . '<i class="' . PluginCustombrandingToolbox::e($entry['icon']) . ' me-1" aria-hidden="true"></i>'
                . PluginCustombrandingToolbox::e($entry['title'])
                . '</span></label>';
            echo '</div>';
        }
        echo '</div></div>';
        echo '</div></fieldset>';

        $ids = json_encode([$toggle_id, $id], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        echo Html::scriptBlock(<<<JS
            (function (ids) {
                var toggle = document.getElementById(ids[0]);
                var row = document.getElementById(ids[1]);
                toggle.addEventListener('change', function () {
                    row.classList.toggle('d-none', !toggle.checked);
                });
            })({$ids});
            JS);
    }

    /**
     * Valide une liste de clés.
     *
     * @param mixed $raw [clé, …]
     *
     * @return array<string, true>
     */
    private static function normalize($raw): array
    {
        $hidden = [];
        if (!is_array($raw)) {
            return $hidden;
        }
        foreach ($raw as $key) {
            if (is_string($key) && preg_match(self::KEY_PATTERN, $key) === 1) {
                $hidden[$key] = true;
            }
            if (count($hidden) >= self::MAX_ENTRIES) {
                break;
            }
        }
        return $hidden;
    }
}
