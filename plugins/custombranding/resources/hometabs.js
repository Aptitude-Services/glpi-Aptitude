/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Onglets de l'accueil masqués : retire de la page d'accueil les onglets masqués (barre
 * d'onglets, liste qui la remplace sur petit écran, contenu affiché par « Tous »), puis
 * ouvre le premier onglet restant si l'onglet ouvert était masqué.
 *
 * Servi par front/hometabs.js.php, précédé de « window.customBrandingHiddenHomeTabs » :
 * { tabs: clés GLPI des onglets masqués (ex. ["Central$1", "-1"]), keepClass: classe posée
 * sur la barre quand elle reste intacte (la feuille de style réaffiche alors ses liens) }.
 *
 * GLPI place les scripts des plugins en fin de page : la barre d'onglets existe déjà, et GLPI
 * n'a pas encore ouvert l'onglet initial (il le fait au chargement complet du document).
 * Les onglets masqués sont donc retirés avant toute ouverture ; le premier onglet restant
 * est ouvert ensuite, une fois les gestionnaires d'onglets de GLPI en place.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var config = window.customBrandingHiddenHomeTabs;
    var bar = document.getElementById('tabspanel');
    if (!config || !Array.isArray(config.tabs) || config.tabs.length === 0 || bar === null) {
        return;
    }

    // Clé GLPI d'un onglet (« Central$1 », « -1 » pour « Tous »), lue dans ses adresses
    // (GLPI 12 : contenu « _glpi_tab » et lien direct « forcetab » ; GLPI 10 : lien du contenu).
    function tabKey(link) {
        if (link.getAttribute('data-show-all-tabs') === 'true') {
            return '-1';
        }
        var sources = [link.getAttribute('data-glpi-ajax-content'), link.getAttribute('href')];
        for (var i = 0; i < sources.length; i++) {
            var source = sources[i];
            if (typeof source !== 'string' || source === '' || source === '#') {
                continue;
            }
            try {
                var params = new URL(source, window.location.href).searchParams;
                var key = params.get('_glpi_tab') || params.get('forcetab');
                if (key) {
                    return key;
                }
            } catch (e) {
                // Adresse illisible : source suivante.
            }
        }
        return null;
    }

    var links = Array.prototype.slice.call(bar.querySelectorAll('a[data-bs-toggle="tab"]'));
    var keys = links.map(tabKey);

    // Barre d'onglets de l'accueil seulement.
    var isHome = keys.some(function (key) {
        return typeof key === 'string' && key.indexOf('Central$') === 0;
    });
    if (!isHome) {
        return;
    }

    var removed = [];
    var regular = [];
    links.forEach(function (link, index) {
        if (keys[index] !== null && config.tabs.indexOf(keys[index]) !== -1) {
            removed.push(index);
        } else if (keys[index] !== '-1') {
            regular.push(index);
        }
    });
    if (removed.length === 0) {
        return;
    }

    // Jamais de page sans onglet : s'il ne reste que « Tous » (ou rien), la barre reste intacte.
    if (regular.length === 0) {
        if (typeof config.keepClass === 'string' && config.keepClass !== '') {
            bar.classList.add(config.keepClass);
        }
        return;
    }

    // Retrait du lien, du contenu (que « Tous » afficherait sinon) et du choix de la liste
    // mobile. Cette liste désigne les onglets par leur rang : rangs recalculés ensuite.
    var select = document.getElementById(bar.id + '-select');
    var options = select !== null && select.options.length === links.length
        ? Array.prototype.slice.call(select.options)
        : [];
    removed.forEach(function (index) {
        var link = links[index];
        var target = link.getAttribute('data-bs-target');
        if (typeof target === 'string' && target.charAt(0) === '#') {
            var pane = document.getElementById(target.slice(1));
            if (pane !== null) {
                pane.remove();
            }
        }
        (link.closest('li') || link).remove();
        if (options[index]) {
            options[index].remove();
        }
    });
    if (select !== null) {
        Array.prototype.forEach.call(select.options, function (option, rank) {
            option.value = String(rank);
        });
    }

    function show(link) {
        if (window.jQuery && window.jQuery.fn && typeof window.jQuery.fn.tab === 'function') {
            window.jQuery(link).tab('show');
        } else if (window.bootstrap && window.bootstrap.Tab) {
            window.bootstrap.Tab.getOrCreateInstance(link).show();
        }
    }

    // Onglet initial masqué : GLPI n'a rien ouvert, le premier onglet restant s'ouvre (GLPI
    // le retient alors comme onglet courant). La liste mobile suit l'onglet ouvert.
    function openVisibleTab() {
        var active = bar.querySelector('a[data-bs-toggle="tab"].active');
        if (active === null) {
            active = links[regular[0]];
            show(active);
        }
        if (select !== null) {
            var rank = Array.prototype.indexOf.call(bar.querySelectorAll('a[data-bs-toggle="tab"]'), active);
            if (rank !== -1) {
                select.value = String(rank);
            }
        }
    }

    function afterGlpi() {
        window.setTimeout(openVisibleTab, 0);
    }

    if (window.jQuery) {
        window.jQuery(afterGlpi);
    } else if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', afterGlpi);
    } else {
        afterGlpi();
    }
})();
