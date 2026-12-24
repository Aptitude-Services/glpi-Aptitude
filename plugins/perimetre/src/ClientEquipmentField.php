<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\AnswersSet;
use Glpi\Form\Destination\AbstractConfigField;
use Glpi\Form\Destination\CommonITILField\Category;
use Glpi\Form\Destination\FormDestination;
use Glpi\Form\Form;
use InvalidArgumentException;
use Override;

/**
 * Destination ticket : rattache au ticket l'équipement choisi dans les
 * questions « Équipement du client » (section « Éléments » du ticket).
 *
 * Le champ natif « Éléments associés » ne lit que les questions « Élément »
 * et « Matériel de l'utilisateur » du cœur ; celui-ci complète la même entrée
 * `items_id`, ce qui permet aussi au plugin formule de trouver le contrat
 * qui couvre l'équipement.
 */
final class ClientEquipmentField extends AbstractConfigField
{
    #[Override]
    public function getLabel(): string
    {
        return __('Équipement du client', 'perimetre');
    }

    #[Override]
    public function getConfigClass(): string
    {
        return ClientEquipmentFieldConfig::class;
    }

    #[Override]
    public function getWeight(): int
    {
        // Juste après « Éléments associés » (300).
        return 310;
    }

    #[Override]
    public function getCategory(): Category
    {
        return Category::ASSOCIATED_ITEMS;
    }

    #[Override]
    public function getDefaultConfig(Form $form): ClientEquipmentFieldConfig
    {
        return new ClientEquipmentFieldConfig(true);
    }

    #[Override]
    public function renderConfigForm(
        Form $form,
        FormDestination $destination,
        JsonFieldInterface $config,
        string $input_name,
        array $display_options
    ): string {
        if (!$config instanceof ClientEquipmentFieldConfig) {
            throw new InvalidArgumentException('Unexpected config class');
        }

        $template = <<<'TWIG'
<label class="form-check form-switch mb-0">
    <input type="hidden" name="{{ input_name }}[{{ key }}]" value="0">
    <input class="form-check-input" type="checkbox" name="{{ input_name }}[{{ key }}]" value="1"
        {{ enabled ? 'checked' : '' }} {{ disabled ? 'disabled' : '' }}>
    <span class="form-check-label">{{ label }}</span>
</label>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'input_name' => $input_name,
            'key'        => ClientEquipmentFieldConfig::ENABLED,
            'enabled'    => $config->isEnabled(),
            'disabled'   => !empty($display_options['disabled']),
            'label'      => __('Rattacher au ticket l\'équipement choisi dans les questions « Équipement du client »', 'perimetre'),
        ]);
    }

    #[Override]
    public function applyConfiguratedValueToInputUsingAnswers(
        JsonFieldInterface $config,
        array $input,
        AnswersSet $answers_set
    ): array {
        if (!$config instanceof ClientEquipmentFieldConfig) {
            throw new InvalidArgumentException('Unexpected config class');
        }
        if (!$config->isEnabled()) {
            return $input;
        }

        foreach ($answers_set->getAnswersByType(QuestionTypeClientEquipment::class) as $answer) {
            $raw = $answer->getRawAnswer();
            if (!is_array($raw)) {
                continue;
            }
            // Réponse vérifiée à l'envoi (liste du client) ; ici, l'équipement doit encore exister.
            $item = QuestionTypeClientEquipment::getItem($raw);
            if ($item === null) {
                continue;
            }
            $itemtype = $item::class;
            $already  = array_map('intval', (array) ($input['items_id'][$itemtype] ?? []));
            if (!in_array($item->getID(), $already, true)) {
                $input['items_id'][$itemtype][] = $item->getID();
            }
        }

        return $input;
    }
}
