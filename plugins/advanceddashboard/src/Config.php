<?php

/**
 * -------------------------------------------------------------------------
 * Tableau de bord avancé – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Advanceddashboard;

use Config as GlpiConfig;

/**
 * Objectifs des indicateurs, stockés dans la configuration GLPI (contexte « plugin:advanceddashboard »).
 *
 * Un indicateur « plus haut = mieux » est vert à partir de l'objectif, orange jusqu'à
 * 10 points en dessous, rouge au-delà. Un indicateur « plus bas = mieux » est vert
 * jusqu'à l'objectif, orange jusqu'à 1,5 fois l'objectif, rouge au-delà.
 */
final class Config
{
    public const CONTEXT = 'plugin:advanceddashboard';

    /**
     * Objectifs par défaut.
     *
     * @return array<string, array{label: string, unit: string, default: float, max: float}>
     */
    public static function getDefinitions(): array
    {
        return [
            'target_sla_ttr' => [
                'label'   => __('Respect du SLA de résolution (minimum)', 'advanceddashboard'),
                'unit'    => '%',
                'default' => 95,
                'max'     => 100,
            ],
            'target_sla_tto' => [
                'label'   => __('Respect du SLA de prise en charge (minimum)', 'advanceddashboard'),
                'unit'    => '%',
                'default' => 95,
                'max'     => 100,
            ],
            'target_mtta' => [
                'label'   => __('Délai moyen de prise en charge (maximum)', 'advanceddashboard'),
                'unit'    => 'h',
                'default' => 1,
                'max'     => 10000,
            ],
            'target_mttr' => [
                'label'   => __('Délai moyen de résolution (maximum)', 'advanceddashboard'),
                'unit'    => 'h',
                'default' => 8,
                'max'     => 10000,
            ],
            'target_reopen' => [
                'label'   => __('Taux de réouverture (maximum)', 'advanceddashboard'),
                'unit'    => '%',
                'default' => 5,
                'max'     => 100,
            ],
            'target_direct' => [
                'label'   => __('Résolution directe (minimum)', 'advanceddashboard'),
                'unit'    => '%',
                'default' => 70,
                'max'     => 100,
            ],
        ];
    }

    /**
     * Objectifs en vigueur (valeurs par défaut pour les clés absentes).
     *
     * @return array<string, float>
     */
    public static function getTargets(): array
    {
        $stored  = GlpiConfig::getConfigurationValues(self::CONTEXT);
        $targets = [];
        foreach (self::getDefinitions() as $key => $definition) {
            $value = $stored[$key] ?? null;
            $targets[$key] = is_numeric($value) ? (float) $value : (float) $definition['default'];
        }
        return $targets;
    }

    public static function getTarget(string $key): ?float
    {
        return self::getTargets()[$key] ?? null;
    }

    /** Enregistre les valeurs par défaut manquantes (installation, mise à jour). */
    public static function installDefaults(): void
    {
        $stored  = GlpiConfig::getConfigurationValues(self::CONTEXT);
        $missing = [];
        foreach (self::getDefinitions() as $key => $definition) {
            if (!array_key_exists($key, $stored)) {
                $missing[$key] = $definition['default'];
            }
        }
        if ($missing !== []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    public static function uninstall(): void
    {
        $config = new GlpiConfig();
        $config->deleteConfigurationValues(self::CONTEXT, [
            ...array_keys(self::getDefinitions()),
            ProfileDashboards::GENERAL_LAYOUT_KEY,
        ]);
    }

    /**
     * Enregistre les objectifs saisis ; les valeurs hors bornes sont ignorées.
     *
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        $values = [];
        foreach (self::getDefinitions() as $key => $definition) {
            if (!isset($input[$key])) {
                continue;
            }
            $raw = str_replace(',', '.', trim((string) $input[$key]));
            if (!is_numeric($raw)) {
                continue;
            }
            $value = (float) $raw;
            if ($value < 0 || $value > $definition['max']) {
                continue;
            }
            $values[$key] = $value;
        }
        if ($values === []) {
            return false;
        }
        GlpiConfig::setConfigurationValues(self::CONTEXT, $values);
        return true;
    }

    /** Formulaire des objectifs (Configuration > Plugins > Tableau de bord avancé). */
    public static function showForm(): void
    {
        $targets = self::getTargets();
        $action  = htmlescape(self::getFormUrl());

        echo '<div class="card mx-auto" style="max-width: 760px">';
        echo '<div class="card-header"><h3 class="card-title">' . __s('Objectifs des indicateurs', 'advanceddashboard')
            . self::hint(__('Ces objectifs colorent les indicateurs en vert, orange ou rouge. Un minimum : vert à partir de l\'objectif, orange jusqu\'à 10 points en dessous. Un maximum : vert jusqu\'à l\'objectif, orange jusqu\'à 1,5 fois l\'objectif.', 'advanceddashboard'))
            . '</h3></div>';
        echo '<div class="card-body">';
        echo '<form method="post" action="' . $action . '">';
        foreach (self::getDefinitions() as $key => $definition) {
            $id = 'advdash_' . $key;
            echo '<div class="row mb-3 align-items-center">';
            echo '<label class="col-sm-7 col-form-label" for="' . htmlescape($id) . '">' . htmlescape($definition['label']) . '</label>';
            echo '<div class="col-sm-5"><div class="input-group">';
            echo '<input type="number" step="0.1" min="0" max="' . htmlescape((string) $definition['max']) . '" class="form-control" id="' . htmlescape($id) . '" name="' . htmlescape($key) . '" value="' . htmlescape(self::formatNumber($targets[$key])) . '">';
            echo '<span class="input-group-text">' . htmlescape($definition['unit']) . '</span>';
            echo '</div></div></div>';
        }
        // Pas de jeton CSRF : GLPI 12 protège les formulaires par les en-têtes Origin / Sec-Fetch-Site.
        echo '<div class="text-end"><button type="submit" name="update" value="1" class="btn btn-primary">'
            . '<i class="ti ti-device-floppy me-1" aria-hidden="true"></i>' . _sx('button', 'Save') . '</button></div>';
        echo '</form></div></div>';
    }

    /** Explication d'un libellé : petite icône, texte au survol, au clavier ou au toucher. */
    private static function hint(string $text): string
    {
        return ' <span class="text-muted ms-1" tabindex="0" role="img" aria-label="' . htmlescape($text) . '" title="' . htmlescape($text) . '"'
            . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus" data-bs-placement="top">'
            . '<i class="ti ti-info-circle" aria-hidden="true"></i></span>';
    }

    public static function getFormUrl(): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/advanceddashboard/front/config.form.php';
    }

    private static function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }
}
