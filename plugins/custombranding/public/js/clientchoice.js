/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page « Chez quel client allez-vous ? » (voir inc/clientchoice.class.php) : le champ « Trouver un
 * client » garde les clients dont le nom, ou celui d'un contrat, contient ce qui est écrit. Entrée
 * ouvre le client quand il n'en reste qu'un.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    /** Sans accents ni majuscules. */
    function plain(text) {
        return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    }

    function start() {
        var input = document.querySelector('[data-cb-doors-find]');
        if (!input) {
            return;
        }
        var doors = Array.prototype.slice.call(document.querySelectorAll('[data-cb-door]'));
        var none = document.querySelector('[data-cb-doors-none]');

        function visible() {
            return doors.filter(function (door) {
                return !door.form.hidden;
            });
        }

        input.addEventListener('input', function () {
            var words = plain(input.value).split(/\s+/);
            doors.forEach(function (door) {
                var name = plain(door.getAttribute('data-cb-door'));
                door.form.hidden = !words.every(function (word) {
                    return name.indexOf(word) !== -1;
                });
            });
            none.hidden = visible().length > 0;
        });
        input.addEventListener('keydown', function (event) {
            var left = visible();
            if (event.key === 'Enter' && input.value.trim() !== '' && left.length === 1) {
                event.preventDefault();
                left[0].click();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
