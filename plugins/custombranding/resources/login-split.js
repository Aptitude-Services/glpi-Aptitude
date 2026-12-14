/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page de connexion en deux colonnes : compléments du formulaire.
 *
 * Servi par front/login.js.php, qui le précède des textes traduits
 * (« window.customBrandingLogin ») ; chargé seulement quand l'option est active.
 *
 *  - titre court (« Connexion » au lieu de « Connexion à votre compte ») ;
 *  - « Mot de passe oublié ? » sur la ligne de « Se souvenir de moi » ;
 *  - bouton pour afficher ou masquer le mot de passe ;
 *  - alerte quand les majuscules sont verrouillées.
 *
 * Sans ce script, la page reste utilisable : seul l'agencement diffère.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var texts = window.customBrandingLogin || {};

    var EYE = '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
        + ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        + '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>';
    var EYE_OFF = '<svg width="19" height="19" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"'
        + ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
        + '<path d="M3 3l18 18"/><path d="M10.6 5.1A10.8 10.8 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.1'
        + 'M6.6 6.6C3.8 8.4 2 12 2 12s3.5 7 10 7c1.6 0 3-.4 4.3-1"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg>';

    function text(key, fallback) {
        return typeof texts[key] === 'string' && texts[key] !== '' ? texts[key] : fallback;
    }

    function setTitle(container) {
        var title = container.querySelector('.main-content-card .card-header.mb-4 h2');
        if (title) {
            title.textContent = text('title', title.textContent);
        }
    }

    function moveForgottenPasswordLink(container, passwordBlock) {
        var forgot = container.querySelector('.forgot_password');
        if (!forgot) {
            return;
        }
        var remember = document.getElementById('login_remember');
        var row = remember ? remember.closest('.mb-2') : null;
        if (!row) {
            // Option « Se souvenir de moi » désactivée : ligne créée sous le mot de passe.
            row = document.createElement('div');
            passwordBlock.parentNode.insertBefore(row, passwordBlock.nextSibling);
        }
        row.classList.add('cb-login-options');
        row.appendChild(forgot);
    }

    function addPasswordToggle(password) {
        var show = text('showPassword', 'Show password');
        var hide = text('hidePassword', 'Hide password');

        var wrapper = document.createElement('div');
        wrapper.className = 'cb-password';
        password.parentNode.insertBefore(wrapper, password);
        wrapper.appendChild(password);

        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'cb-password-toggle';
        toggle.setAttribute('aria-controls', password.id);
        toggle.setAttribute('aria-pressed', 'false');
        toggle.setAttribute('aria-label', show);
        toggle.title = show;
        toggle.innerHTML = EYE;
        wrapper.appendChild(toggle);

        toggle.addEventListener('click', function () {
            var visible = password.type === 'password';
            password.type = visible ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(visible));
            toggle.setAttribute('aria-label', visible ? hide : show);
            toggle.title = visible ? hide : show;
            toggle.innerHTML = visible ? EYE_OFF : EYE;
        });

        // Le mot de passe repart masqué : le navigateur l'enregistre comme tel.
        if (password.form) {
            password.form.addEventListener('submit', function () {
                password.type = 'password';
            });
        }

        return wrapper;
    }

    function addCapsLockWarning(password, after) {
        var warning = document.createElement('div');
        warning.id = 'cb-caps-lock';
        warning.className = 'cb-caps-lock';
        warning.setAttribute('role', 'status');
        warning.hidden = true;
        warning.textContent = text('capsLock', 'Caps Lock is on');
        after.parentNode.insertBefore(warning, after.nextSibling);
        password.setAttribute('aria-describedby', warning.id);

        function update(event) {
            if (event.getModifierState) {
                warning.hidden = !event.getModifierState('CapsLock');
            }
        }
        password.addEventListener('keydown', update);
        password.addEventListener('keyup', update);
        password.addEventListener('blur', function () {
            warning.hidden = true;
        });
    }

    function init() {
        var login = document.getElementById('login_name');
        var password = document.getElementById('login_password');
        if (!login || !password || password.closest('.cb-password')) {
            return;
        }
        var container = login.closest('.container-tight');
        if (!container) {
            return;
        }
        var passwordBlock = password.closest('.mb-4') || password.parentNode;

        setTitle(container);
        moveForgottenPasswordLink(container, passwordBlock);
        addCapsLockWarning(password, addPasswordToggle(password));
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
