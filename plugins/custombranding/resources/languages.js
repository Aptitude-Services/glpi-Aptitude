/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Langues proposées : retire des listes de langues celles qui ne sont pas retenues.
 *
 * Servi par front/languages.js.php, précédé de « window.customBrandingLanguages »
 * (codes retenus, ex. ["fr_FR", "en_GB"]).
 *
 * Listes visées : les <select name="language"> de GLPI (menu utilisateur, préférences,
 * fiche utilisateur, valeurs par défaut, traductions), y compris celles chargées plus
 * tard dans un onglet. Sont gardés : le choix vide et la langue déjà enregistrée, même
 * si elle n'est pas retenue, pour ne jamais afficher un champ vide. Select2 relit les
 * options à chaque ouverture : rien d'autre à faire.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var offered = window.customBrandingLanguages;
    if (!Array.isArray(offered) || offered.length === 0) {
        return;
    }

    var SELECTOR = 'select[name="language"]';

    function filter(select) {
        Array.prototype.slice.call(select.options).forEach(function (option) {
            if (option.value === '' || option.defaultSelected || offered.indexOf(option.value) !== -1) {
                return;
            }
            option.remove();
        });
    }

    function scan(root) {
        if (root.nodeType !== 1) {
            return;
        }
        if (root.matches(SELECTOR)) {
            filter(root);
        }
        Array.prototype.forEach.call(root.querySelectorAll(SELECTOR), filter);
    }

    function start() {
        scan(document.documentElement);

        // Onglets et fenêtres chargés en AJAX (préférences, fiche utilisateur…).
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                Array.prototype.forEach.call(mutation.addedNodes, scan);
            });
        }).observe(document.documentElement, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
