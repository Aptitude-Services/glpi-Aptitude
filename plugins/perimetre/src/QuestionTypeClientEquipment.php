<?php

/**
 * -------------------------------------------------------------------------
 * Périmètre – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Perimetre;

use CommonDBTM;
use Glpi\Application\View\TemplateRenderer;
use Glpi\DBAL\JsonFieldInterface;
use Glpi\Form\Condition\ConditionHandler\VisibilityConditionHandler;
use Glpi\Form\Question;
use Glpi\Form\QuestionType\AbstractQuestionType;
use Glpi\Form\QuestionType\QuestionTypeCategory;
use Glpi\Form\QuestionType\QuestionTypeCategoryInterface;
use Glpi\Form\QuestionType\QuestionTypeValidationInterface;
use Glpi\Form\ValidationResult;
use Override;

/**
 * Question « Équipement du client ».
 *
 * La personne choisit d'abord une famille (Serveur, Imprimante…), puis
 * l'équipement dans le parc de son entité. Seules les familles cochées
 * pour le client (onglet « Formulaire de ticket » de l'entité) sont proposées.
 * Un ticket concerne toujours un équipement : il n'y a pas de choix « Autre ».
 *
 * Réponse brute envoyée : ['family' => clé, 'items' => [clé => "Itemtype_id"]].
 * Réponse enregistrée   : ['family' => clé, 'itemtype' => …, 'items_id' => …]
 * L'équipement est rattaché au ticket par ClientEquipmentField.
 */
final class QuestionTypeClientEquipment extends AbstractQuestionType implements QuestionTypeValidationInterface
{
    #[Override]
    public function getCategory(): QuestionTypeCategoryInterface
    {
        return QuestionTypeCategory::ITEM;
    }

    #[Override]
    public function getName(): string
    {
        return __('Équipement du client', 'perimetre');
    }

    #[Override]
    public function getIcon(): string
    {
        return 'ti ti-devices-pc';
    }

    #[Override]
    public function getWeight(): int
    {
        return 40;
    }

    #[Override]
    public function isAllowedForUnauthenticatedAccess(): bool
    {
        // Le parc dépend de l'entité de la personne connectée.
        return false;
    }

    #[Override]
    public function getConditionHandlers(?JsonFieldInterface $question_config): array
    {
        // Seulement « visible / masquée » : la réponse n'est pas un texte
        // (les conditions sur la valeur, expressions rationnelles comprises, n'ont pas de sens ici).
        return [new VisibilityConditionHandler()];
    }

    // ---------------------------------------------------------------------
    // Éditeur de formulaire
    // ---------------------------------------------------------------------

    #[Override]
    public function renderAdministrationTemplate(?Question $question): string
    {
        $template = <<<'TWIG'
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    {% for family in families %}
        <span class="btn btn-outline-secondary disabled"><i class="{{ family.icon }} me-1" aria-hidden="true"></i>{{ family.one }}</span>
    {% endfor %}
    {{ call('GlpiPlugin\\Perimetre\\Hint::icon', [help])|raw }}
</div>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'families' => Family::all(),
            'help'     => __('Le client ne voit que les familles cochées dans l\'onglet « Formulaire de ticket » de son entité, puis la liste de ses équipements. L\'équipement choisi est rattaché au ticket.', 'perimetre'),
        ]);
    }

    // ---------------------------------------------------------------------
    // Formulaire rempli par le client
    // ---------------------------------------------------------------------

    #[Override]
    public function renderEndUserTemplate(Question $question): string
    {
        $choices = Family::getChoicesForSession();

        $template = <<<'TWIG'
{% import 'components/form/fields_macros.html.twig' as fields %}
{% if choices is empty %}
    <div class="alert alert-warning mb-0" role="status">{{ no_item }}</div>
{% endif %}
<div id="{{ id }}" data-perimetre-equipment>
    <div class="d-flex flex-wrap gap-2" role="radiogroup" aria-label="{{ type_label }}">
        {% for key, family in choices %}
            <input type="radio" class="btn-check" name="{{ name }}[family]" id="{{ id }}_{{ key }}"
                value="{{ key }}" autocomplete="off" {{ selected == key ? 'checked' : '' }}>
            <label class="btn btn-outline-secondary" for="{{ id }}_{{ key }}">
                <i class="{{ family.icon }} me-1" aria-hidden="true"></i>{{ family.one }}
            </label>
        {% endfor %}
    </div>
    {% for key, family in choices %}
        <div class="mt-2 {{ selected == key ? '' : 'd-none' }}" data-perimetre-family="{{ key }}">
            {{ fields.dropdownArrayField(
                name ~ '[items][' ~ key ~ ']',
                family.items|length == 1 ? family.items|keys|first : '',
                family.items,
                '',
                {
                    'no_label'           : true,
                    'field_class'        : 'col-12 col-sm-8',
                    'display_emptychoice': family.items|length > 1,
                    'emptylabel'         : item_placeholder,
                    'width'              : '100%',
                    'aria_label'         : family.one,
                    'mb'                 : '',
                }
            ) }}
        </div>
    {% endfor %}
</div>
<script>
    (() => {
        const root = document.getElementById('{{ id }}');
        if (!root) {
            return;
        }
        root.querySelectorAll('input[type="radio"]').forEach((radio) => {
            radio.addEventListener('change', () => {
                root.querySelectorAll('[data-perimetre-family]').forEach((block) => {
                    block.classList.toggle('d-none', block.dataset.perimetreFamily !== radio.value);
                });
            });
        });
    })();
</script>
TWIG;

        return TemplateRenderer::getInstance()->renderFromStringTemplate($template, [
            'id'               => 'perimetre_' . $question->getID() . '_' . mt_rand(),
            'name'             => $question->getEndUserInputName(),
            'choices'          => $choices,
            // Une seule famille : rien à choisir.
            'selected'         => count($choices) === 1 ? array_key_first($choices) : '',
            'no_item'          => self::getNoItemMessage(),
            'type_label'       => __('Type d\'équipement', 'perimetre'),
            'item_placeholder' => __('Choisissez l\'équipement…', 'perimetre'),
        ]);
    }

    #[Override]
    public function validateAnswer(Question $question, mixed $answer): ValidationResult
    {
        $result = new ValidationResult();
        $family = is_array($answer) ? (string) ($answer['family'] ?? '') : '';

        if ($family === '') {
            if ($question->fields['is_mandatory']) {
                $result->addError($question, Family::getChoicesForSession() === [] ? self::getNoItemMessage() : __('This field is mandatory'));
            }
            return $result;
        }

        $value = (string) ($answer['items'][$family] ?? '');
        if ($value === '') {
            $result->addError($question, __('Choisissez l\'équipement dans la liste.', 'perimetre'));
            return $result;
        }
        if (self::findAllowedItem($family, $value) === null) {
            $result->addError($question, __('Cet équipement ne fait pas partie de ceux proposés.', 'perimetre'));
        }

        return $result;
    }

    #[Override]
    public function prepareEndUserAnswer(Question $question, mixed $answer): mixed
    {
        $family = is_array($answer) ? (string) ($answer['family'] ?? '') : '';
        if ($family === '') {
            return [];
        }

        $item = self::findAllowedItem($family, (string) ($answer['items'][$family] ?? ''));
        if ($item === null) {
            return [];
        }

        return [
            'family'   => $family,
            'itemtype' => $item::class,
            'items_id' => $item->getID(),
        ];
    }

    #[Override]
    public function formatRawAnswer(mixed $answer, Question $question): string
    {
        if (!is_array($answer) || !isset($answer['family'])) {
            return '';
        }
        $item = self::getItem($answer);
        if ($item === null) {
            return '';
        }
        $family = Family::all()[$answer['family']]['one'] ?? $item::getTypeName(1);

        return sprintf(__('%1$s : %2$s', 'perimetre'), $family, $item->getName());
    }

    // ---------------------------------------------------------------------
    // Outils
    // ---------------------------------------------------------------------

    private static function getNoItemMessage(): string
    {
        return __('Aucun équipement n\'est enregistré pour vous. Contactez votre interlocuteur pour l\'ajouter : un ticket concerne toujours un équipement.', 'perimetre');
    }

    /**
     * Équipement d'une réponse enregistrée, s'il existe toujours.
     *
     * @param array<mixed> $answer
     */
    public static function getItem(array $answer): ?CommonDBTM
    {
        $itemtype = (string) ($answer['itemtype'] ?? '');
        $items_id = (int) ($answer['items_id'] ?? 0);
        if ($items_id <= 0) {
            return null;
        }
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof CommonDBTM || !$item->getFromDB($items_id)) {
            return null;
        }
        return $item;
    }

    /**
     * L'équipement "Itemtype_id" s'il fait partie de ceux proposés à la personne
     * connectée pour cette famille (même calcul que la liste affichée).
     */
    private static function findAllowedItem(string $family, string $value): ?CommonDBTM
    {
        $choices = Family::getChoicesForSession();
        if (!isset($choices[$family]['items'][$value])) {
            return null;
        }
        if (preg_match('/^(?<itemtype>[A-Za-z0-9_\\\\]+)_(?<id>\d+)$/', $value, $parts) !== 1) {
            return null;
        }
        return self::getItem(['itemtype' => $parts['itemtype'], 'items_id' => $parts['id']]);
    }
}
