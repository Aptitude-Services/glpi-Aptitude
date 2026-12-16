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
 * Intitulés masqués de la page « Configuration > Intitulés », pour tous les profils.
 *
 * GLPI range les intitulés en groupes (Général, Assistance, Types, Modèles…, puis un groupe
 * par plugin) sans réglage pour en retirer. Les intitulés cochés disparaissent :
 *  - de la page « Intitulés » ; un groupe dont tous les intitulés sont masqués disparaît aussi ;
 *  - de « Chercher dans le menu » (voir PluginCustombrandingMenu::hideInSession()).
 *
 * Ce n'est qu'un filtre d'affichage : un intitulé masqué garde ses valeurs, reste accessible
 * par son adresse et reste proposé dans les formulaires qui l'utilisent.
 *
 *  - stockage : clé « dropdowns_hidden » de la configuration = liste JSON de classes
 *    (ex. ["PDUType","RackModel"]), chaîne vide = rien de masqué. Les classes ne dépendent
 *    pas de la langue, contrairement aux noms des groupes : masquer un groupe entier revient
 *    à masquer tous ses intitulés ;
 *  - script : resources/dropdowns.js, servi par front/dropdowns.js.php précédé des adresses
 *    des intitulés masqués, sur la seule page « Intitulés » (le modèle de GLPI n'offre aucun
 *    point d'accroche côté serveur pour cette liste).
 */
class PluginCustombrandingDropdowns
{
    /** Clé de la configuration. */
    public const CONFIG_KEY = 'dropdowns_hidden';

    /** Script du filtre. */
    private const JS_FILE = __DIR__ . '/../resources/dropdowns.js';

    /** Bornes de la configuration stockée. */
    private const MAX_KEY_LENGTH = 255;
    private const MAX_ENTRIES    = 1000;

    /**
     * Des intitulés sont masqués ? (lecture seule de la configuration : appelé à chaque
     * requête par setup.php)
     *
     * @return bool
     */
    public static function isEnabled(): bool
    {
        return PluginCustombrandingConfig::get(self::CONFIG_KEY) !== '';
    }

    /**
     * La requête en cours affiche la page « Configuration > Intitulés » (front/dropdown.php
     * de GLPI, pas celui d'un plugin) ?
     *
     * @return bool
     */
    public static function isListPage(): bool
    {
        $uri  = $_SERVER['REQUEST_URI'] ?? '';
        $path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
        return is_string($path)
            && preg_match('#/front/dropdown\.php$#', $path) === 1
            && preg_match('#/(plugins|marketplace)/#', $path) === 0;
    }

    /**
     * Intitulés masqués, revalidés à la lecture.
     *
     * @return array<string, true> classe => true
     */
    public static function getHidden(): array
    {
        $raw = PluginCustombrandingConfig::get(self::CONFIG_KEY);
        if ($raw === '') {
            return [];
        }
        return self::normalize(json_decode($raw, true));
    }

    /**
     * Groupes et intitulés proposés dans le formulaire : ceux de la page « Intitulés »
     * de l'administrateur qui configure, dans le même ordre.
     *
     * @return array<string, array<string, array{title: string, icon: string}>> groupe => [classe => intitulé]
     */
    public static function getChoices(): array
    {
        $choices = [];
        foreach (Dropdown::getStandardDropdownItemTypes() as $group => $itemtypes) {
            if (!is_array($itemtypes)) {
                continue;
            }
            $items = [];
            foreach ($itemtypes as $itemtype => $label) {
                $itemtype = (string) $itemtype;
                if (!self::isValidItemtype($itemtype)) {
                    continue;
                }
                $items[$itemtype] = [
                    'title' => (string) $label,
                    'icon'  => self::getIcon($itemtype),
                ];
            }
            if (count($items) > 0) {
                $choices[(string) $group] = $items;
            }
        }
        return $choices;
    }

    /**
     * Nouvelle configuration à partir du formulaire.
     *
     * Les intitulés affichés dans le formulaire prennent l'état de leur case. Les intitulés
     * masqués que le formulaire n'affichait pas (droit absent, plugin désactivé…) restent masqués.
     *
     * @param mixed $posted    Valeur reçue pour « dropdowns_hidden » : [classe, …]
     * @param bool  $is_glpi10 GLPI 10 transmet $_POST échappé pour SQL et encodé en HTML
     *
     * @return string valeur à stocker (JSON non échappé pour SQL), chaîne vide si rien n'est masqué
     */
    public static function buildFromPost($posted, bool $is_glpi10): string
    {
        $offered = [];
        foreach (self::getChoices() as $items) {
            $offered += $items;
        }

        $hidden = array_diff_key(self::getHidden(), $offered);

        if (is_array($posted)) {
            foreach ($posted as $itemtype) {
                if (!is_string($itemtype)) {
                    continue;
                }
                if ($is_glpi10) {
                    $itemtype = html_entity_decode(stripslashes($itemtype), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                if (isset($offered[$itemtype])) {
                    $hidden[$itemtype] = true;
                }
            }
        }

        $hidden = self::normalize(array_keys($hidden));
        if (count($hidden) === 0) {
            return '';
        }
        $json = json_encode(array_keys($hidden), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return is_string($json) ? $json : '';
    }

    /**
     * Carte « Intitulés » du formulaire de configuration (dans le formulaire principal).
     * Un groupe par bloc repliable ; « Masquer tout le groupe » coche ses intitulés.
     *
     * @return void
     */
    public static function showFormCard(): void
    {
        $choices = self::getChoices();
        $hidden  = self::getHidden();

        echo '<div class="card mb-3">';
        echo '<div class="card-header"><h3 class="card-title"><i class="ti ti-list-details me-2"></i>'
            . PluginCustombrandingToolbox::e(_n('Dropdown', 'Dropdowns', Session::getPluralNumber())) . '</h3></div>';
        echo '<div class="card-body">';
        // Repère : la section a bien été envoyée (aucune case cochée = aucune valeur reçue).
        echo '<input type="hidden" name="dropdowns_form" value="1">';
        echo '<p class="mb-1">' . PluginCustombrandingToolbox::e(
            __('Tick the groups or dropdowns to hide from the "Setup > Dropdowns" page and from "Find menu", for all profiles.', 'custombranding')
        ) . '</p>';
        echo '<p class="small text-muted">' . PluginCustombrandingToolbox::e(
            __('Display only: a hidden dropdown keeps its values, remains reachable from its address and is still offered in the forms that use it.', 'custombranding')
        ) . '</p>';

        foreach ($choices as $group => $items) {
            $nb_hidden = count(array_intersect_key($items, $hidden));
            $nb_items  = count($items);

            echo '<details class="py-2 border-bottom custombranding-dropdowns-group">';
            echo '<summary class="py-1" style="cursor: pointer">';
            echo '<span class="fw-bold">' . PluginCustombrandingToolbox::e($group) . '</span>';
            // Nombre masqué / total, sans texte : mis à jour par le script ci-dessous.
            echo ' <span class="badge bg-secondary-lt ms-2 custombranding-dropdowns-count' . ($nb_hidden > 0 ? '' : ' d-none') . '"'
                . ' title="' . PluginCustombrandingToolbox::e(__('Hidden', 'custombranding')) . '">'
                . '<i class="ti ti-eye-off me-1" aria-hidden="true"></i>'
                . '<span class="custombranding-dropdowns-count-value">' . $nb_hidden . '</span> / ' . $nb_items
                . '</span>';
            echo '</summary>';

            echo '<div class="pt-2">';
            echo '<label class="form-check form-switch mb-2">'
                . '<input type="checkbox" class="form-check-input custombranding-dropdowns-all"'
                . ($nb_hidden === $nb_items ? ' checked' : '') . '>'
                . '<span class="form-check-label">'
                . PluginCustombrandingToolbox::e(__('Hide the whole group', 'custombranding'))
                . '</span></label>';
            echo '<div class="row g-1">';
            foreach ($items as $itemtype => $item) {
                echo '<div class="col-12 col-sm-6 col-lg-4 col-xl-3">';
                echo '<label class="form-check mb-1">'
                    . '<input type="checkbox" class="form-check-input custombranding-dropdowns-item"'
                    . ' name="dropdowns_hidden[]"'
                    . ' value="' . PluginCustombrandingToolbox::e($itemtype) . '"'
                    . (isset($hidden[$itemtype]) ? ' checked' : '') . '>'
                    . '<span class="form-check-label">';
                if ($item['icon'] !== '') {
                    echo '<i class="' . PluginCustombrandingToolbox::e($item['icon']) . ' me-1" aria-hidden="true"></i>';
                }
                echo PluginCustombrandingToolbox::e($item['title']) . '</span></label>';
                echo '</div>';
            }
            echo '</div>';
            echo '</div>';
            echo '</details>';
        }

        echo '</div></div>';

        // « Masquer tout le groupe » coche ou décoche ses intitulés ; il est à moitié coché
        // quand une partie seulement est masquée. Le compteur suit les cases.
        echo Html::scriptBlock(<<<'JS'
            (function () {
                document.querySelectorAll('.custombranding-dropdowns-group').forEach(function (group) {
                    var all = group.querySelector('.custombranding-dropdowns-all');
                    var items = group.querySelectorAll('.custombranding-dropdowns-item');
                    var count = group.querySelector('.custombranding-dropdowns-count');
                    var value = group.querySelector('.custombranding-dropdowns-count-value');

                    function refresh() {
                        var checked = 0;
                        items.forEach(function (item) {
                            if (item.checked) {
                                checked++;
                            }
                        });
                        all.checked = checked === items.length;
                        all.indeterminate = checked > 0 && checked < items.length;
                        value.textContent = String(checked);
                        count.classList.toggle('d-none', checked === 0);
                    }

                    all.addEventListener('change', function () {
                        items.forEach(function (item) {
                            item.checked = all.checked;
                        });
                        refresh();
                    });
                    items.forEach(function (item) {
                        item.addEventListener('change', refresh);
                    });
                    refresh();
                });
            })();
            JS);
    }

    /**
     * Envoie le script au navigateur (front/dropdowns.js.php).
     *
     * @return void
     */
    public static function sendScript(): void
    {
        $source = is_readable(self::JS_FILE) ? file_get_contents(self::JS_FILE) : false;
        $urls   = self::getHiddenUrls();
        if (count($urls) === 0 || !is_string($source)) {
            // Script vide mais valide : jamais d'erreur dans la console du navigateur.
            $js = '/* Custom Branding : aucun intitulé masqué. */' . "\n";
        } else {
            $json = json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $js   = 'window.customBrandingHiddenDropdowns = ' . ($json !== false ? $json : '[]') . ";\n" . $source;
        }

        $etag = '"' . md5($js) . '"';
        header('Content-Type: application/javascript; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        // Revalidation systématique : un changement de la liste est pris en compte immédiatement.
        PluginCustombrandingToolbox::sendCacheHeaders($etag, 'no-cache');

        if (PluginCustombrandingToolbox::isNotModified($etag)) {
            http_response_code(304);
            return;
        }

        echo $js;
    }

    /**
     * Adresses des intitulés masqués, telles que la page « Intitulés » les écrit dans ses liens.
     *
     * @return string[]
     */
    private static function getHiddenUrls(): array
    {
        $urls = [];
        foreach (array_keys(self::getHidden()) as $itemtype) {
            // Classe absente (plugin désactivé…) : rien à retirer de la page.
            if (!class_exists($itemtype) || !is_a($itemtype, CommonGLPI::class, true)) {
                continue;
            }
            try {
                $url = $itemtype::getSearchURL();
            } catch (\Throwable $e) {
                continue;
            }
            if (is_string($url) && $url !== '' && !in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }
        return $urls;
    }

    /**
     * @param string $itemtype
     *
     * @return string classe CSS de l'icône, chaîne vide si aucune
     */
    private static function getIcon(string $itemtype): string
    {
        if (!is_a($itemtype, CommonGLPI::class, true)) {
            return '';
        }
        try {
            $icon = $itemtype::getIcon();
        } catch (\Throwable $e) {
            return '';
        }
        return is_string($icon) ? $icon : '';
    }

    /**
     * Valide une configuration décodée : noms de classes valides, sans doublon, en nombre borné.
     *
     * @param mixed $raw [classe, …]
     *
     * @return array<string, true>
     */
    private static function normalize($raw): array
    {
        $hidden = [];
        if (!is_array($raw)) {
            return [];
        }
        foreach ($raw as $itemtype) {
            if (!is_string($itemtype) || !self::isValidItemtype($itemtype)) {
                continue;
            }
            if (count($hidden) >= self::MAX_ENTRIES) {
                break;
            }
            $hidden[$itemtype] = true;
        }
        return $hidden;
    }

    /**
     * Nom de classe PHP, avec ou sans espace de noms (« PDUType », « Glpi\Socket »).
     *
     * @param string $itemtype
     *
     * @return bool
     */
    private static function isValidItemtype(string $itemtype): bool
    {
        return strlen($itemtype) <= self::MAX_KEY_LENGTH
            && preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $itemtype) === 1;
    }
}
