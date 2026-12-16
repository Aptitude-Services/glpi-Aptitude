/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Intitulés masqués : retire de la page « Configuration > Intitulés » les intitulés
 * masqués, puis les groupes devenus vides.
 *
 * Servi par front/dropdowns.js.php, précédé de « window.customBrandingHiddenDropdowns »
 * (adresses des listes masquées, ex. ["/front/pdutype.php"]).
 *
 * Les liens sont retirés du document (et non cachés) : le champ « Rechercher » de la page
 * réaffiche tous les liens qu'il trouve. La grille (Masonry) est recalculée ensuite. Elle
 * reste invisible le temps du tri, pour ne jamais montrer un intitulé masqué.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var hidden = window.customBrandingHiddenDropdowns;
    if (!Array.isArray(hidden) || hidden.length === 0) {
        return;
    }

    // Adresse comparable : chemin et paramètres, quelle que soit l'écriture du lien.
    function key(href) {
        if (typeof href !== 'string' || href === '') {
            return null;
        }
        try {
            var url = new URL(href, window.location.href);
            return url.pathname + url.search;
        } catch (e) {
            return null;
        }
    }

    var keys = {};
    hidden.forEach(function (href) {
        var k = key(href);
        if (k !== null) {
            keys[k] = true;
        }
    });

    var veil = document.createElement('style');
    veil.textContent = '.dropdowns-list .masonry_grid { visibility: hidden; }';
    (document.head || document.documentElement).appendChild(veil);

    function masonryOf(grid) {
        return grid && window.Masonry && typeof window.Masonry.data === 'function'
            ? window.Masonry.data(grid) || null
            : null;
    }

    function clean() {
        var list = document.querySelector('.dropdowns-list');
        if (list === null) {
            return;
        }

        Array.prototype.forEach.call(list.querySelectorAll('a.list-group-item'), function (link) {
            var k = key(link.getAttribute('href'));
            if (k !== null && keys[k] === true) {
                link.remove();
            }
        });

        var grids = [];
        Array.prototype.forEach.call(list.querySelectorAll('.list-group'), function (group) {
            if (group.querySelector('a.list-group-item') !== null) {
                return;
            }
            var item = group.closest('.grid-item') || group.closest('.card');
            if (item === null) {
                return;
            }
            var masonry = masonryOf(item.closest('.masonry_grid'));
            if (masonry !== null) {
                // Grille déjà disposée : Masonry doit oublier la carte.
                masonry.remove(item);
                if (grids.indexOf(masonry) === -1) {
                    grids.push(masonry);
                }
            } else {
                // Grille pas encore disposée : elle ne verra que les cartes restantes.
                item.remove();
            }
        });

        grids.forEach(function (masonry) {
            masonry.layout();
        });
    }

    function start() {
        try {
            clean();
        } finally {
            veil.remove();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
