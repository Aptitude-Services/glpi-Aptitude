/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Bouton « Confirmer la résolution » de la frise d'un ticket (voir
 * inc/ticketprogress.class.php) : amène à l'encart « Approbation de la solution » de GLPI et
 * place le focus sur « Approuver ». Rien n'est envoyé : le client choisit dans l'encart.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var HIGHLIGHT_MS = 2500;

    function goToApproval() {
        var approve = document.querySelector('.itil-timeline button[name="add_close"]');
        if (!approve) {
            return;
        }

        var card = approve.closest('.timeline-content') || approve;
        var timeline = approve.closest('.itil-left-side');
        var zone = timeline || document.documentElement;
        // Encart plus grand que la zone visible (téléphone) : viser le bouton, sans décaler la page de côté.
        var fits = card.offsetHeight <= Math.min(window.innerHeight, zone.clientHeight)
            && card.offsetWidth <= Math.min(document.documentElement.clientWidth, zone.clientWidth);
        var target = fits ? card : approve;
        var still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        target.scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'center' });
        approve.focus({ preventScroll: true });

        card.classList.add('ec-approval-target');
        window.setTimeout(function () {
            card.classList.remove('ec-approval-target');
        }, HIGHLIGHT_MS);
    }

    // L'onglet du ticket est chargé après la page : écoute sur le document.
    document.addEventListener('click', function (event) {
        if (event.target instanceof Element && event.target.closest('[data-ec-confirm]')) {
            goToApproval();
        }
    });
})();
