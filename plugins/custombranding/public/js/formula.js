/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formule du compte client dans l'en-tête (voir inc/formulabadge.class.php) : lit la balise
 * <meta name="custombranding-formula"> et place le badge
 *  - dans la barre du haut du portail self-service moderne, juste à gauche de
 *    la cloche ;
 *  - sinon (interface standard, portail de GLPI), à gauche du menu utilisateur.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    function readData() {
        var meta = document.querySelector('meta[name="custombranding-formula"]');
        if (!meta) {
            return null;
        }
        try {
            var data = JSON.parse(meta.getAttribute('content') || '');
            return data && Array.isArray(data.coverages) && data.coverages.length > 0 ? data : null;
        } catch (e) {
            return null;
        }
    }

    function span(className, text) {
        var node = document.createElement('span');
        if (className) {
            node.className = className;
        }
        if (text) {
            node.textContent = text;
        }
        return node;
    }

    function buildBadge(data, inPortal) {
        var details = Array.isArray(data.details) ? data.details.join('\n') : '';
        var badge = span('cb-formula ' + (inPortal ? 'cb-formula--portal' : 'cb-formula--header'));
        badge.setAttribute('data-coverage', data.coverages.join(' '));
        badge.title = details;

        var icon = document.createElement('i');
        icon.className = 'ti ti-headset';
        icon.setAttribute('aria-hidden', 'true');
        badge.appendChild(icon);

        // « Assistance » disparaît sur petit écran, la couverture reste.
        badge.appendChild(span('cb-formula-word', typeof data.word === 'string' ? data.word : ''));
        badge.appendChild(span('cb-formula-coverage', data.coverages.join(' · ')));
        if (details !== '') {
            badge.appendChild(span('visually-hidden', ' — ' + data.details.join(' ; ')));
        }
        return badge;
    }

    function place() {
        var data = readData();
        if (data === null || document.querySelector('.cb-formula')) {
            return;
        }

        // Portail self-service moderne : [recherche] [badge] [cloche] [Nouveau ticket].
        var topbar = document.querySelector('.cb-topbar');
        if (topbar) {
            var bell = topbar.querySelector('.ti-bell');
            var anchor = bell ? bell.closest('a, button') : null;
            if (!anchor || anchor.parentNode !== topbar) {
                var search = topbar.querySelector('.cb-search');
                anchor = search ? search.nextSibling : topbar.firstChild;
            }
            topbar.insertBefore(buildBadge(data, true), anchor);
            return;
        }

        // En-tête de GLPI : à gauche du menu utilisateur (affiché à partir de 992 px).
        var userMenu = document.querySelector('header.navbar .header-container > .ms-md-4');
        if (userMenu) {
            userMenu.parentNode.insertBefore(buildBadge(data, false), userMenu);
        }
    }

    // Après la barre du haut du portail, construite au chargement du document.
    function start() {
        setTimeout(place, 0);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
