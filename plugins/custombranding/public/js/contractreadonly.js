/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Fiche contrat d'un compte client (espace client, GLPI 12) : le contrat est en lecture seule
 * (voir inc/contractscope.class.php). GLPI n'ouvre alors ni formulaire ni bouton, mais affiche
 * des champs d'apparence modifiable : ils sont grisés ici. Rien n'est enregistrable de toute
 * façon ; ce script ne fait que le montrer.
 *
 * Chargé sur la seule page d'un contrat, pour un compte client. L'onglet principal arrive par
 * Ajax : chaque ajout à la page est surveillé.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    // Le thème donne aux champs texte désactivés un fond presque blanc : même gris que les
    // listes déroulantes désactivées (select2).
    var STYLE = '#mainformtable.custombranding-readonly .form-control:disabled'
        + ' { background-color: #eee; cursor: default; }';

    function addStyle() {
        if (document.getElementById('custombranding-contractreadonly')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'custombranding-contractreadonly';
        style.textContent = STYLE;
        document.head.appendChild(style);
    }

    function lock() {
        document.querySelectorAll('#mainformtable').forEach(function (table) {
            if (table.closest('form')) {
                return; // fiche modifiable : GLPI a ouvert un formulaire
            }
            addStyle();
            table.classList.add('custombranding-readonly');
            table.querySelectorAll('input:not([type="hidden"]), select, textarea, button').forEach(function (field) {
                if (!field.disabled) {
                    field.disabled = true;
                }
            });
        });
    }

    var pending = false;
    function schedule() {
        if (pending) {
            return;
        }
        pending = true;
        window.requestAnimationFrame(function () {
            pending = false;
            lock();
        });
    }

    function start() {
        lock();
        new MutationObserver(schedule).observe(document.body, {childList: true, subtree: true});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
