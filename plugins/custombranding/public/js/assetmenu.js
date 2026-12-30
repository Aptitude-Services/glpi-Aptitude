/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Liste « Software » : statuts d'une application en pastilles de couleur. Les noms, les couleurs et
 * la colonne viennent de la barre de filtres (inc/assetmenu.class.php). GLPI remplace le tableau
 * à chaque tri ou changement de page : les pastilles sont alors refaites.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    function start() {
        var bar = document.querySelector('.cb-assetbar[data-states]');
        var list = document.querySelector('[data-glpi-search-container]');
        if (!bar || !list) {
            return;
        }
        var colors = new Map(Object.entries(JSON.parse(bar.dataset.states)));
        var cells = 'td[data-searchopt-content-id="' + bar.dataset.column + '"]';

        function paint() {
            list.querySelectorAll(cells).forEach(function (cell) {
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

        paint();
        new MutationObserver(paint).observe(list, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
