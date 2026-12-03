<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use CommonGLPI;
use Config;
use CronTask;
use SoftwareLicense;

/**
 * Alertes avant expiration des licences des solutions couvertes.
 *
 * Seuils réglables (par défaut 5, 3 et 1 mois avant la fin, paramètre
 * « license_alert_months » du contexte « plugin:formule »). Une alerte par
 * licence et par seuil ; si plusieurs seuils sont déjà franchis (licence
 * ajoutée tardivement), seule l'alerte la plus urgente part.
 *
 * Périmètre actuel : licences logicielles (expire) liées à un contrat actif.
 * TODO : matériel (fin de garantie Infocom), actifs personnalisés, et envoi
 * réel via un NotificationTarget (destinataires : ESN, client final, managers).
 */
final class LicenseAlert extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return __('Alertes de fin de licence', 'formule');
    }

    public static function cronInfo($name)
    {
        return ['description' => __('Alertes de fin de licence des solutions couvertes', 'formule')];
    }

    /**
     * @return int[] seuils en mois, du plus grand au plus petit
     */
    public static function getThresholds(): array
    {
        $raw = (string) (Config::getConfigurationValue('plugin:formule', 'license_alert_months') ?? '5,3,1');
        $months = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn($m) => $m > 0)));
        rsort($months);
        return $months !== [] ? $months : [5, 3, 1];
    }

    public static function cronLicenseAlert(?CronTask $task = null): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $thresholds = self::getThresholds();
        $today      = date('Y-m-d');
        $horizon    = date('Y-m-d', strtotime('+' . max($thresholds) . ' months'));

        $licenses = $DB->request([
            'SELECT'     => [
                'glpi_softwarelicenses.id',
                'glpi_softwarelicenses.name',
                'glpi_softwarelicenses.expire',
                'glpi_contracts_items.contracts_id',
            ],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_softwarelicenses',
            'INNER JOIN' => [
                'glpi_contracts_items' => [
                    'ON' => [
                        'glpi_contracts_items'  => 'items_id',
                        'glpi_softwarelicenses' => 'id',
                        ['AND' => ['glpi_contracts_items.itemtype' => SoftwareLicense::class]],
                    ],
                ],
                'glpi_contracts' => [
                    'ON' => [
                        'glpi_contracts'       => 'id',
                        'glpi_contracts_items' => 'contracts_id',
                    ],
                ],
            ],
            'WHERE'      => [
                'glpi_softwarelicenses.is_deleted'  => 0,
                'glpi_contracts.is_deleted'         => 0,
                ['glpi_softwarelicenses.expire' => ['>=', $today]],
                ['glpi_softwarelicenses.expire' => ['<=', $horizon]],
            ],
        ]);

        $sent = 0;
        foreach ($licenses as $license) {
            $reached = array_values(array_filter(
                $thresholds,
                static fn(int $m) => $license['expire'] <= date('Y-m-d', strtotime("+$m months"))
            ));
            if ($reached === []) {
                continue;
            }
            $most_urgent = min($reached);
            if (countElementsInTable('glpi_plugin_formule_licensealerts', [
                'softwarelicenses_id' => (int) $license['id'],
                'expire'              => $license['expire'],
                'months'              => $most_urgent,
            ]) > 0) {
                continue;
            }

            // TODO : NotificationEvent::raiseEvent('formule_license_expiry', …) avec un
            // NotificationTarget dédié (ESN = entité parente, client final, managers).
            $task?->log(sprintf(
                'Licence « %s » (contrat %d) : fin le %s, seuil %d mois.',
                $license['name'],
                $license['contracts_id'],
                $license['expire'],
                $most_urgent
            ));

            // Tous les seuils franchis sont marqués : pas de rattrapage des seuils plus lointains.
            foreach ($reached as $m) {
                $DB->updateOrInsert(
                    'glpi_plugin_formule_licensealerts',
                    ['date_sent' => date('Y-m-d H:i:s')],
                    ['softwarelicenses_id' => (int) $license['id'], 'expire' => $license['expire'], 'months' => $m]
                );
            }
            $sent++;
        }

        $task?->addVolume($sent);
        return $sent > 0 ? 1 : 0;
    }
}
