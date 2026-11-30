/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Remplacement du favicon.
 *
 * GLPI insère les balises <link> des plugins AVANT son propre favicon : la
 * plupart des navigateurs retiendraient donc l'icône native. Ce script retire
 * les icônes de GLPI et replace celle du plugin en fin de <head>.
 *
 * Il n'est chargé que si un favicon personnalisé a été déposé.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    function applyFavicon() {
        var custom = document.querySelector('link[data-custombranding="favicon"]');
        if (!custom) {
            return;
        }

        // « rel~="icon" » couvre « icon » et « shortcut icon ».
        var icons = document.querySelectorAll('link[rel~="icon"]');
        for (var i = 0; i < icons.length; i++) {
            if (icons[i] !== custom && icons[i].parentNode) {
                icons[i].parentNode.removeChild(icons[i]);
            }
        }

        // Ré-insertion en fin de <head> : force la prise en compte par le navigateur.
        document.head.appendChild(custom);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', applyFavicon);
    } else {
        applyFavicon();
    }
})();
