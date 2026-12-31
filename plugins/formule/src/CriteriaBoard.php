<?php

/**
 * -------------------------------------------------------------------------
 * Formule – plugin GLPI
 * -------------------------------------------------------------------------
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Formule;

use Html;

/**
 * Tableau des critères & prestations, commun à la formule et au contrat.
 *
 * Une carte par catégorie, un interrupteur par critère, un compteur « cochés / total »
 * par carte et pour l'ensemble, une recherche, et (si l'utilisateur peut créer des
 * critères) un bouton « Ajouter un critère » dans chaque carte.
 *
 * Champs envoyés dans le formulaire englobant :
 *  - criteria[]                       identifiants des critères cochés ;
 *  - new_criteria[n][category|name|comment]  critères à créer (voir Criterion::createFromPost()).
 *
 * Mode contrat (option « in_formula ») : chaque ligne porte un badge recalculé en direct,
 * « Formule » (inclus), « Exclu » (inclus mais décoché) ou « Supplément » (coché hors formule).
 */
final class CriteriaBoard
{
    /**
     * @param list<array{id:int, name:string, criteria:list<array{id:int, code:string, name:string, comment:string}>}> $catalog
     *        catégories et critères actifs (Criterion::getBoardCatalog())
     * @param int[] $checked identifiants des critères cochés
     * @param array{canedit:bool, can_add:bool, title:string, help?:string, add_hint:string, in_formula?:int[]} $options
     *
     * @return string HTML (avec son style et son script)
     */
    public static function render(array $catalog, array $checked, array $options): string
    {
        $canedit       = (bool) $options['canedit'];
        $can_add       = $canedit && (bool) $options['can_add'];
        $contract_mode = array_key_exists('in_formula', $options);
        $in_formula    = $options['in_formula'] ?? [];

        // Une catégorie vide n'est utile que si l'on peut y ajouter un critère.
        if (!$can_add) {
            $catalog = array_values(array_filter($catalog, static fn(array $cat): bool => $cat['criteria'] !== []));
        }

        $badges = [
            'formula' => __('Formule', 'formule'),
            'excluded' => __('Exclu', 'formule'),
            'extra'   => __('Supplément', 'formule'),
        ];

        $html = '<div class="card mb-3 formule-board' . ($canedit ? '' : ' formule-board-readonly') . '" data-formule-board'
            . ' data-label-formula="' . htmlescape($badges['formula']) . '"'
            . ' data-label-excluded="' . htmlescape($badges['excluded']) . '"'
            . ' data-label-extra="' . htmlescape($badges['extra']) . '">';

        // En-tête : titre, total, recherche.
        $html .= '<div class="card-header formule-board-head">'
            . '<h3 class="card-title mb-0">' . htmlescape($options['title']) . (isset($options['help']) ? Hint::icon($options['help']) : '') . '</h3>'
            . '<span class="badge bg-secondary-lt ms-2" data-formule-total></span>'
            . '<div class="ms-auto formule-board-search">'
            . '<input type="search" class="form-control form-control-sm" data-formule-search autocomplete="off"'
            . ' placeholder="' . htmlescape(__('Rechercher un critère…', 'formule')) . '"'
            . ' aria-label="' . htmlescape(__('Rechercher un critère', 'formule')) . '">'
            . '</div></div>';

        $html .= '<div class="card-body">';
        if ($catalog === []) {
            $html .= '<div class="text-muted">'
                . htmlescape(__('Le catalogue est vide : ajoutez des critères dans Configuration > Intitulés > Critères de service.', 'formule'))
                . '</div>';
        }

        $html .= '<div class="formule-board-grid">';
        foreach ($catalog as $category) {
            $html .= '<div class="card formule-cat" data-formule-cat>';
            $html .= '<div class="card-header formule-cat-head">'
                . '<span class="formule-cat-title">' . htmlescape($category['name']) . '</span>'
                . '<span class="badge bg-secondary-lt ms-auto" data-formule-count></span>'
                . '</div>';

            $html .= '<div class="list-group list-group-flush" data-formule-list>';
            foreach ($category['criteria'] as $criterion) {
                $is_checked = in_array($criterion['id'], $checked, true);
                $html .= self::renderItem(
                    $criterion,
                    $is_checked,
                    $canedit,
                    $contract_mode ? in_array($criterion['id'], $in_formula, true) : null,
                    $badges
                );
            }
            $html .= '</div>';

            if ($can_add) {
                $html .= '<div class="card-footer formule-cat-foot">'
                    . '<div data-formule-new-list></div>'
                    . '<button type="button" class="btn btn-sm btn-ghost-secondary" data-formule-add data-category="' . (int) $category['id'] . '"'
                    . ' title="' . htmlescape($options['add_hint']) . '" data-bs-toggle="tooltip">'
                    . '<i class="ti ti-plus me-1"></i>' . htmlescape(__('Ajouter un critère', 'formule')) . '</button>'
                    . '</div>';
            }
            $html .= '</div>';
        }
        $html .= '</div>'; // grille

        if ($can_add) {
            // Ligne de saisie d'un nouveau critère, dupliquée par le script (__K__ = rang, __CAT__ = catégorie).
            $html .= '<template data-formule-new-template>'
                . '<div class="formule-new-row">'
                . '<input type="hidden" name="new_criteria[__K__][category]" value="__CAT__">'
                . '<div class="d-flex gap-2">'
                . '<input type="text" class="form-control form-control-sm" name="new_criteria[__K__][name]" maxlength="255" required'
                . ' placeholder="' . htmlescape(__('Nom du critère', 'formule')) . '">'
                . '<button type="button" class="btn btn-sm btn-ghost-danger" data-formule-remove'
                . ' title="' . htmlescape(__('Retirer', 'formule')) . '" aria-label="' . htmlescape(__('Retirer', 'formule')) . '">'
                . '<i class="ti ti-x"></i></button>'
                . '</div>'
                . '<input type="text" class="form-control form-control-sm mt-1" name="new_criteria[__K__][comment]"'
                . ' placeholder="' . htmlescape(__('Description (facultatif)', 'formule')) . '">'
                . '</div>'
                . '</template>';
        }

        $html .= '</div></div>'; // card-body, card

        return $html . self::getStyle() . self::getScript();
    }

    /**
     * Une ligne : nom, description en info-bulle, badge (mode contrat), interrupteur.
     *
     * @param array{id:int, code:string, name:string, comment:string} $criterion
     * @param bool|null $in_formula null hors mode contrat
     * @param array{formula:string, excluded:string, extra:string} $badges
     */
    private static function renderItem(array $criterion, bool $is_checked, bool $canedit, ?bool $in_formula, array $badges): string
    {
        $input_id = 'formule_crit_' . $criterion['id'] . '_' . mt_rand();

        $html = '<label class="list-group-item formule-item" for="' . $input_id . '" data-formule-item'
            . ' data-search="' . htmlescape($criterion['name'] . ' ' . $criterion['comment']) . '"'
            . ($in_formula === null ? '' : ' data-in-formula="' . ($in_formula ? '1' : '0') . '"') . '>';

        $html .= '<span class="formule-item-name">' . htmlescape($criterion['name']);
        if ($criterion['comment'] !== '') {
            $html .= ' <i class="ti ti-info-circle text-muted" title="' . htmlescape($criterion['comment']) . '" data-bs-toggle="tooltip"></i>';
        }
        $html .= '</span>';

        if ($in_formula !== null) {
            // Badge initial calculé ici (affichage correct même sans script), puis tenu à jour par le script.
            [$text, $class] = match (true) {
                $in_formula && $is_checked  => [$badges['formula'], 'bg-blue-lt'],
                $in_formula                 => [$badges['excluded'], 'bg-red-lt'],
                $is_checked                 => [$badges['extra'], 'bg-green-lt'],
                default                     => ['', 'd-none'],
            };
            $html .= '<span class="badge ' . $class . '" data-formule-badge>' . htmlescape($text) . '</span>';
        }

        $html .= '<span class="form-check form-switch m-0">'
            . '<input class="form-check-input" type="checkbox" role="switch" id="' . $input_id . '"'
            . ' name="criteria[]" value="' . (int) $criterion['id'] . '"'
            . ($is_checked ? ' checked' : '') . ($canedit ? '' : ' disabled') . '>'
            . '</span>';

        return $html . '</label>';
    }

    private static function getStyle(): string
    {
        return <<<'HTML'
<style>
.formule-board-head { display: flex; align-items: center; flex-wrap: wrap; gap: .5rem; }
.formule-board-search { min-width: 16rem; }
.formule-board-grid { column-width: 21rem; column-gap: 1rem; }
.formule-board-grid > .formule-cat { display: inline-block; width: 100%; margin: 0 0 1rem; break-inside: avoid; }
.formule-cat-head { display: flex; align-items: center; gap: .5rem; padding-top: .6rem; padding-bottom: .6rem; }
.formule-cat-title { font-size: .75rem; font-weight: 600; letter-spacing: .03em; text-transform: uppercase; }
.formule-item { display: flex; align-items: center; gap: .5rem; cursor: pointer; padding-top: .55rem; padding-bottom: .55rem; }
.formule-item-name { flex: 1 1 auto; }
.formule-item .form-switch { padding-left: 0; min-height: 0; }
.formule-item .form-switch .form-check-input { float: none; margin: 0; cursor: pointer; }
.formule-cat-foot { padding-top: .4rem; padding-bottom: .4rem; }
.formule-new-row { margin: .25rem 0 .5rem; }
/* Lecture seule (compte client…) : interrupteurs grisés, aucun pointeur de clic. */
.formule-board-readonly .formule-item { cursor: default; }
.formule-board-readonly .formule-item .form-switch .form-check-input { cursor: default; }
.formule-board-readonly .form-check-input:checked { background-color: var(--tblr-gray-400, #9ba9be); border-color: var(--tblr-gray-400, #9ba9be); }
</style>
HTML;
    }

    private static function getScript(): string
    {
        return Html::scriptBlock(<<<'JS'
(function () {
    function norm(value) {
        return String(value || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '');
    }

    var next_key = 0;

    document.querySelectorAll('[data-formule-board]:not([data-formule-ready])').forEach(function (board) {
        board.setAttribute('data-formule-ready', '1');

        function setBadge(item, checked) {
            var badge = item.querySelector('[data-formule-badge]');
            if (!badge) {
                return;
            }
            var in_formula = item.getAttribute('data-in-formula') === '1';
            var state = in_formula ? (checked ? 'formula' : 'excluded') : (checked ? 'extra' : '');
            var classes = {formula: 'bg-blue-lt', excluded: 'bg-red-lt', extra: 'bg-green-lt'};
            badge.className = 'badge ' + (state ? classes[state] : 'd-none');
            badge.textContent = state ? board.getAttribute('data-label-' + state) : '';
        }

        function refresh() {
            var total = 0;
            var on = 0;
            board.querySelectorAll('[data-formule-cat]').forEach(function (cat) {
                var boxes = cat.querySelectorAll('[data-formule-item] input[type="checkbox"]');
                var cat_on = 0;
                boxes.forEach(function (box) {
                    if (box.checked) {
                        cat_on++;
                    }
                    setBadge(box.closest('[data-formule-item]'), box.checked);
                });
                total += boxes.length;
                on += cat_on;
                var count = cat.querySelector('[data-formule-count]');
                if (count) {
                    count.textContent = cat_on + ' / ' + boxes.length;
                    count.className = 'badge ms-auto ' + (cat_on > 0 ? 'bg-primary-lt' : 'bg-secondary-lt');
                }
            });
            var badge = board.querySelector('[data-formule-total]');
            if (badge) {
                badge.textContent = on + ' / ' + total;
            }
        }

        board.addEventListener('change', function (event) {
            if (event.target.closest('[data-formule-item]')) {
                refresh();
            }
        });

        var search = board.querySelector('[data-formule-search]');
        if (search) {
            search.addEventListener('keydown', function (event) {
                if (event.key === 'Enter') {
                    // La recherche ne doit jamais enregistrer le formulaire.
                    event.preventDefault();
                }
            });
            search.addEventListener('input', function () {
                var query = norm(search.value.trim());
                board.querySelectorAll('[data-formule-cat]').forEach(function (cat) {
                    var visible = 0;
                    cat.querySelectorAll('[data-formule-item]').forEach(function (item) {
                        var shown = query === '' || norm(item.getAttribute('data-search')).indexOf(query) !== -1;
                        item.classList.toggle('d-none', !shown);
                        if (shown) {
                            visible++;
                        }
                    });
                    cat.classList.toggle('d-none', query !== '' && visible === 0);
                });
            });
        }

        board.addEventListener('click', function (event) {
            var add = event.target.closest('[data-formule-add]');
            if (add) {
                var template = board.querySelector('[data-formule-new-template]');
                if (!template) {
                    return;
                }
                var wrapper = document.createElement('div');
                wrapper.innerHTML = template.innerHTML
                    .split('__K__').join(String(next_key++))
                    .split('__CAT__').join(add.getAttribute('data-category'));
                var row = wrapper.firstElementChild;
                add.parentNode.querySelector('[data-formule-new-list]').appendChild(row);
                row.querySelector('input[type="text"]').focus();
                return;
            }
            var remove = event.target.closest('[data-formule-remove]');
            if (remove) {
                remove.closest('.formule-new-row').remove();
            }
        });

        refresh();
    });
})();
JS);
    }
}
