/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Listes du menu Parc, d'après ce que donne leur barre de filtres (inc/assetmenu.class.php) :
 *  - « Software » : statuts d'une application en pastilles de couleur ;
 *  - « Hardware » : type précis (AP, switch…) à la place de « Matériel réseau » dans la colonne
 *    « Type d'élément ».
 * GLPI remplace le tableau à chaque tri ou changement de page : tout est alors refait.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    function paintStates(list, column, colors) {
        list.querySelectorAll('td[data-searchopt-content-id="' + column + '"]').forEach(function (cell) {
            var name = cell.textContent.trim();
            if (cell.querySelector('.badge') || !colors.has(name)) {
                return;
            }
            var badge = document.createElement('span');
            badge.className = 'badge bg-' + colors.get(name) + '-lt';
            badge.textContent = name;
            cell.replaceChildren(badge);
        });
    }

    function writeKinds(list, kinds) {
        list.querySelectorAll('tbody a[href*="/networkequipment.form.php?"]').forEach(function (link) {
            var name = kinds.get(new URL(link.href).searchParams.get('id'));
            var cell = link.closest('tr').lastElementChild;
            if (name && !cell.contains(link) && cell.textContent.trim() !== name) {
                cell.textContent = name;
            }
        });
    }

    function start() {
        var bar = document.querySelector('.cb-assetbar');
        var list = document.querySelector('[data-glpi-search-container]');
        if (!bar || !list) {
            return;
        }
        var colors = new Map(Object.entries(JSON.parse(bar.dataset.states || '{}')));
        var kinds = new Map();
        Object.entries(JSON.parse(bar.dataset.kinds || '{}')).forEach(function (entry) {
            entry[1].forEach(function (id) {
                kinds.set(String(id), entry[0]);
            });
        });
        if (colors.size === 0 && kinds.size === 0) {
            return;
        }

        function update() {
            paintStates(list, bar.dataset.column, colors);
            writeKinds(list, kinds);
        }

        update();
        new MutationObserver(update).observe(list, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
