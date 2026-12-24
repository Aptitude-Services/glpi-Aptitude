/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Ordre des onglets d'un contrat : Contrat, Contenu de l'offre, SLA, Éléments affectés, Tickets,
 * Rapports, puis les autres, Historique et « Tous » à la fin. GLPI place les onglets des plugins
 * après les siens et ne permet pas de les intercaler.
 *
 * La liste qui remplace la barre sur petit écran et les contenus (vue « Tous ») suivent le même
 * ordre. GLPI et formtabs.js retrouvent un onglet par sa position : les deux restent d'accord.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var FIRST = [
        'Contract$main',
        'GlpiPlugin\\Formule\\ContractOffer$1',
        'GlpiPlugin\\Formule\\ContractSla$1',
        'Contract_Item$1',
        'Ticket_Contract$1',
        'GlpiPlugin\\Rapport\\Report$1',
    ];
    var LAST = ['Log$1'];

    /** Clé GLPI d'un onglet, lue dans l'adresse de son contenu. */
    function tabKey(link) {
        try {
            return new URL(link.getAttribute('data-glpi-ajax-content') || '', window.location.href)
                .searchParams.get('_glpi_tab') || '';
        } catch (e) {
            return '';
        }
    }

    function rank(link) {
        if (link.getAttribute('data-show-all-tabs') === 'true') {
            return 1000;
        }
        var key = tabKey(link);
        var first = FIRST.indexOf(key);
        if (first !== -1) {
            return first;
        }
        var last = LAST.indexOf(key);
        return last !== -1 ? 900 + last : 500;
    }

    function reorder() {
        var bar = document.getElementById('tabspanel');
        if (!bar) {
            return;
        }
        var links = Array.prototype.slice.call(bar.querySelectorAll('li a[data-bs-toggle="tab"]'));
        var select = document.getElementById('tabspanel-select');
        var options = select ? Array.prototype.slice.call(select.options) : [];
        var tabs = links.map(function (link, index) {
            return {link: link, option: options[index] || null, rank: rank(link), index: index};
        });
        tabs.sort(function (a, b) {
            return a.rank - b.rank || a.index - b.index;
        });

        tabs.forEach(function (tab, index) {
            bar.appendChild(tab.link.closest('li'));
            if (tab.option) {
                // GLPI ouvre l'onglet dont la position est la valeur de l'option.
                tab.option.value = String(index);
                select.appendChild(tab.option);
            }
            var target = tab.link.getAttribute('data-bs-target');
            var pane = target ? document.querySelector(target) : null;
            if (pane) {
                pane.parentNode.appendChild(pane);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', reorder);
    } else {
        reorder();
    }
})();
