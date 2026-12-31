/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Onglets retirés d'une fiche (utilisateur, contrat, matériel, application ; voir inc/formtabs.class.php). La feuille
 * de style cache déjà leur titre dans la barre d'onglets, et GLPI n'envoie plus leur contenu.
 * Ce script :
 *  - cache les mêmes onglets dans la liste qui remplace la barre sur petit écran (même
 *    position que dans la barre) ;
 *  - ouvre le premier onglet restant si l'onglet ouvert, gardé par GLPI depuis la dernière
 *    visite, est un onglet retiré.
 *
 * Servi par front/usertabs.js.php, contracttabs.js.php, assettabs.js.php ou softwaretabs.js.php, précédé de
 * « window.customBrandingHiddenTabs » :
 * { tabs: clés GLPI des onglets retirés (ex. ["Reservation$1", "ManualLink$1"]) }.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var config = window.customBrandingHiddenTabs;
    if (!config || !Array.isArray(config.tabs) || config.tabs.length === 0) {
        return;
    }

    // Clé GLPI d'un onglet, lue dans l'adresse de son contenu (« _glpi_tab ») ou, à défaut, dans
    // son lien direct : GLPI ajoute « forcetab » à l'adresse de la page, qui peut déjà en porter
    // un (fiche ouverte sur un onglet précis) ; c'est le dernier qui compte.
    function tabKey(link) {
        var sources = [
            [link.getAttribute('data-glpi-ajax-content'), '_glpi_tab'],
            [link.getAttribute('href'), 'forcetab'],
        ];
        for (var i = 0; i < sources.length; i++) {
            var source = sources[i][0];
            if (typeof source !== 'string' || source === '' || source === '#') {
                continue;
            }
            try {
                var values = new URL(source, window.location.href).searchParams.getAll(sources[i][1]);
                if (values.length > 0 && values[values.length - 1] !== '') {
                    return values[values.length - 1];
                }
            } catch (e) {
                // Adresse illisible : source suivante.
            }
        }
        return null;
    }

    function apply() {
        var bar = document.getElementById('tabspanel');
        if (bar === null) {
            return;
        }
        var links = Array.prototype.slice.call(bar.querySelectorAll('a[data-bs-toggle="tab"]'));
        var select = document.getElementById('tabspanel-select');
        var activeHidden = false;
        var firstVisible = null;

        links.forEach(function (link, index) {
            if (config.tabs.indexOf(tabKey(link)) !== -1) {
                if (select && select.options[index]) {
                    select.options[index].hidden = true;
                    select.options[index].disabled = true;
                }
                activeHidden = activeHidden || link.classList.contains('active');
            } else if (firstVisible === null && link.getAttribute('data-show-all-tabs') !== 'true') {
                firstVisible = link;
            }
        });

        if (activeHidden && firstVisible && window.bootstrap && window.bootstrap.Tab) {
            window.bootstrap.Tab.getOrCreateInstance(firstVisible).show();
        }
    }

    // GLPI ouvre l'onglet initial au chargement complet du document : passer après lui.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            setTimeout(apply, 0);
        });
    } else {
        setTimeout(apply, 0);
    }
})();
