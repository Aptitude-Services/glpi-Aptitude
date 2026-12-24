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
use CommonITILObject;
use Contract;
use ContractType;
use Dropdown;
use Glpi\Application\View\TemplateRenderer;

/**
 * Onglet « SLA » d'un contrat : couverture et délais P1–P4 de sa formule.
 *
 * En lecture seule : tout vient du SLA de la formule (onglet « Objectifs SLA » du SLA). Un client
 * voit le même onglet que notre équipe.
 */
class ContractSla extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return __('SLA', 'formule');
    }

    public static function getIcon()
    {
        return SlaObjective::getIcon();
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

    public static function showForContract(Contract $contract): void
    {
        $contracttypes_id = (int) $contract->fields['contracttypes_id'];
        $formula          = Formula::getForContractType($contracttypes_id);
        $slms_id          = (int) ($formula['slms_id'] ?? 0);

        if ($slms_id <= 0) {
            TemplateRenderer::getInstance()->display('@formule/contract_sla.html.twig', [
                'message' => ClientAccount::isClient()
                    ? __('Aucun SLA n\'est défini pour ce contrat.', 'formule')
                    : __('Aucun SLA : choisissez un type de contrat configuré comme formule, et un SLA dans l\'onglet « Formule » de ce type.', 'formule'),
            ]);
            return;
        }

        $settings = SlaObjective::getSettings($slms_id);
        $kinds    = [];
        foreach (SlaObjective::KINDS as $kind) {
            $kinds[$kind] = SlaObjective::getKindLabel($kind);
        }
        $levels = [];
        foreach (SlaObjective::getGrid($slms_id) as $level => $targets) {
            $levels[] = [
                'code'       => 'P' . $level,
                'priorities' => self::getPriorityNames($level),
                'targets'    => array_map(SlaObjective::formatDelay(...), $targets),
            ];
        }

        TemplateRenderer::getInstance()->display('@formule/contract_sla.html.twig', [
            'message'  => '',
            'formula'  => Dropdown::getDropdownName(ContractType::getTable(), $contracttypes_id),
            'coverage' => $settings['coverage'],
            'hours'    => SlaObjective::describeHours($settings),
            'is_8x5'   => $settings['coverage'] === SlaObjective::COVERAGE_8X5,
            'kinds'    => $kinds,
            'levels'   => $levels,
        ]);
    }

    /** Priorités GLPI d'un niveau de la grille, la plus haute d'abord : « Majeure, Très haute ». */
    private static function getPriorityNames(int $level): string
    {
        $names = [];
        foreach (array_keys(SlaObjective::PRIORITY_LEVELS, $level, true) as $priority) {
            $names[] = CommonITILObject::getPriorityName($priority);
        }
        return implode(', ', $names);
    }
}
