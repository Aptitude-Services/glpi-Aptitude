/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * « Un client à la fois » (voir inc/clientspace.class.php), sur chaque page chez un client. Lit la
 * balise <meta name="custombranding-client"> et :
 *  - nomme le client dans le menu, devant le titre d'un ticket, sur la réponse et son bouton ;
 *  - dit au serveur, à chaque requête, de quel client est la page ;
 *  - bloque cet onglet quand un autre onglet est passé chez un autre client. Le texte commencé
 *    reste dans la page : il est retrouvé en revenant chez le client.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var meta = document.querySelector('meta[name="custombranding-client"]');
    var config = null;
    try {
        config = JSON.parse(meta.getAttribute('content') || '');
    } catch (e) {
        config = null;
    }
    if (!config || !config.client) {
        return;
    }

    var self = config.client;
    var texts = config.texts;
    var storageKey = 'custombranding-client-' + config.user;
    var overlay = null;

    /** Élément DOM ; le texte passe toujours par textContent. */
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /** Un texte réécrit à l'identique compte comme un changement : decorate() serait rappelé sans fin. */
    function setText(node, text) {
        if (node.textContent !== text) {
            node.textContent = text;
        }
    }

    function icon(name) {
        var node = el('i', 'ti ' + name);
        node.setAttribute('aria-hidden', 'true');
        return node;
    }

    function letter(className, client) {
        var node = el('span', className, client.letter);
        node.setAttribute('aria-hidden', 'true');
        return node;
    }

    // -----------------------------------------------------------------------------------------
    // Onglets
    // -----------------------------------------------------------------------------------------

    /** Dernier client choisi dans ce navigateur, d'après les autres onglets. */
    function readLast() {
        try {
            var last = JSON.parse(window.localStorage.getItem(storageKey) || 'null');
            return last && last.client && typeof last.client.at === 'number' ? last.client : null;
        } catch (e) {
            return null;
        }
    }

    function writeLast(client) {
        try {
            window.localStorage.setItem(storageKey, JSON.stringify({client: client}));
        } catch (e) {
            // Stockage refusé par le navigateur : le serveur vérifie de toute façon.
        }
    }

    /** Client chez qui un autre onglet est passé depuis, null si cet onglet est à jour. */
    function findNewer() {
        var last = readLast();
        return last && last.at > self.at && last.id !== self.id ? last : null;
    }

    function check() {
        var newer = findNewer();
        if (newer) {
            block(newer);
        } else if (overlay && readLast() && readLast().id === self.id) {
            // Revenu chez le client de cet onglet, ici ou ailleurs.
            unblock();
        }
        return !overlay;
    }

    /**
     * @param {Object|null} client client choisi depuis ; null : plus aucun
     */
    function block(client) {
        if (window.top !== window.self) {
            return; // fenêtre dans une page : la page elle-même est bloquée
        }
        var key = client ? String(client.id) : '';
        if (overlay) {
            if (overlay.dataset.client === key) {
                return;
            }
            overlay.remove();
        }
        var page = document.querySelector('body > .page');
        if (page) {
            page.inert = true;
        }

        overlay = el('div', 'cb-tab-lock');
        overlay.dataset.client = key;
        overlay.setAttribute('role', 'alertdialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.setAttribute('aria-labelledby', 'cb-tab-lock-title');
        overlay.appendChild(el('div', 'cb-tab-lock__menu'));

        var box = el('section', 'cb-guard');
        if (client) {
            box.appendChild(letter('cb-guard__letter', client));
        }
        var title = el('h1', '', client ? texts.old_title.replace('%s', client.name) : texts.none_title);
        title.id = 'cb-tab-lock-title';
        box.appendChild(title);
        box.appendChild(el('p', '', client ? texts.old_text : texts.none_text));

        var actions = el('div', 'cb-guard__actions');
        var go = el('a', 'cb-guard__go', client ? texts.old_go.replace('%s', client.name) : texts.none_go);
        go.href = client ? config.home : config.url;
        var back = el('button', 'cb-guard__stay', texts.old_back);
        back.type = 'button';
        back.addEventListener('click', comeBack);
        actions.appendChild(go);
        actions.appendChild(back);
        box.appendChild(actions);

        var main = el('div', 'cb-tab-lock__main');
        main.appendChild(box);
        overlay.appendChild(main);
        document.body.appendChild(overlay);
        document.documentElement.classList.add('cb-tab-locked');
        go.focus();
    }

    function unblock() {
        overlay.remove();
        overlay = null;
        document.documentElement.classList.remove('cb-tab-locked');
        var page = document.querySelector('body > .page');
        if (page) {
            page.inert = false;
        }
    }

    /** Revient chez le client de cet onglet, sans recharger la page. */
    function comeBack(event) {
        event.currentTarget.disabled = true;
        var data = new window.FormData();
        data.append('client', String(self.id));
        originalFetch.call(window, config.url, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            redirect: 'error',
            headers: {'X-Requested-With': 'XMLHttpRequest'}
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        }).then(function (data) {
            if (!data.client || data.client.id !== self.id) {
                throw new Error('client');
            }
            self = data.client;
            writeLast(self);
            unblock();
        }).catch(function () {
            // Session expirée, ou client retiré à l'ingénieur.
            window.location.href = config.url;
        });
    }

    // -----------------------------------------------------------------------------------------
    // Requêtes : de quel client est la page
    // -----------------------------------------------------------------------------------------

    function isOwn(url) {
        try {
            return new URL(url, window.location.href).origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    /** Réponse « cet onglet n'est plus chez le bon client » (code 409 et en-tête). */
    function isRefusal(status, header) {
        return status === 409 && header !== null;
    }

    function onRefusal(body) {
        var client = null;
        try {
            client = JSON.parse(body).client;
        } catch (e) {
            client = null;
        }
        if (client) {
            writeLast(client);
        }
        block(client);
    }

    var originalOpen = window.XMLHttpRequest.prototype.open;
    var originalSend = window.XMLHttpRequest.prototype.send;
    window.XMLHttpRequest.prototype.open = function (method, url) {
        this.cbOwn = isOwn(url);
        return originalOpen.apply(this, arguments);
    };
    window.XMLHttpRequest.prototype.send = function () {
        if (this.cbOwn) {
            this.setRequestHeader(config.header, String(self.id));
            this.addEventListener('load', function () {
                if (isRefusal(this.status, this.getResponseHeader(config.header))) {
                    onRefusal(this.responseType === '' || this.responseType === 'text' ? this.responseText : JSON.stringify(this.response));
                }
            });
        }
        return originalSend.apply(this, arguments);
    };

    var originalFetch = window.fetch;
    window.fetch = function (input, init) {
        if (!isOwn(input instanceof window.Request ? input.url : String(input))) {
            return originalFetch.apply(this, arguments);
        }
        var options = Object.assign({}, init);
        options.headers = new window.Headers(options.headers || (input instanceof window.Request ? input.headers : undefined));
        options.headers.set(config.header, String(self.id));
        return originalFetch.call(this, input, options).then(function (response) {
            if (isRefusal(response.status, response.headers.get(config.header))) {
                response.clone().text().then(onRefusal);
            }
            return response;
        });
    };

    /** Formulaire envoyé par le navigateur : false s'il ne doit pas partir. */
    function mark(form) {
        if ((form.getAttribute('method') || '').toLowerCase() !== 'post' || !isOwn(form.getAttribute('action') || '')) {
            return true;
        }
        if (!check()) {
            return false;
        }
        var field = form.querySelector('input[name="' + config.field + '"]');
        if (!field) {
            field = el('input');
            field.type = 'hidden';
            field.name = config.field;
            form.appendChild(field);
        }
        field.value = String(self.id);
        return true;
    }

    document.addEventListener('submit', function (event) {
        // Le formulaire qui entre chez un client doit partir, d'où qu'il vienne.
        if (event.target instanceof HTMLFormElement && event.target.getAttribute('action') !== config.url && !mark(event.target)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    var originalSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (mark(this)) {
            originalSubmit.call(this);
        }
    };

    // -----------------------------------------------------------------------------------------
    // Nom du client
    // -----------------------------------------------------------------------------------------

    /** Menu : nom du client, sauf si son logo est déjà au-dessus, et retour à la page de choix. */
    function addIdentity() {
        var brand = document.querySelector('.sidebar .navbar-brand, .topbar .navbar-brand');
        if (!brand || document.querySelector('.cb-client-id')) {
            return;
        }
        var box = el('div', 'cb-client-id');
        if (!meta.hasAttribute('data-logo')) {
            box.appendChild(letter('cb-client-id__letter', self));
            box.appendChild(el('span', 'cb-client-id__name', self.name));
        }

        var change = el('a', 'cb-client-id__change');
        change.href = config.url;
        change.title = texts.change;
        change.appendChild(icon('ti-arrows-exchange'));
        change.appendChild(el('span', '', texts.change));
        box.appendChild(change);
        brand.insertAdjacentElement('afterend', box);
    }

    function setSearchLabel() {
        var input = document.getElementById('global-search');
        if (input) {
            input.placeholder = texts.search;
            input.setAttribute('aria-label', texts.search);
        }
    }

    /** Fiche d'un ticket, d'un changement, d'un problème : nom du client devant le titre. */
    function addChip() {
        var title = document.querySelector('.navigationheader .card-title, .navigationheader h1, .navigationheader h2, .navigationheader h3');
        if (!title || title.querySelector('.cb-client-chip') || !/\/front\/(ticket|change|problem)\.form\.php$/.test(window.location.pathname)) {
            return;
        }
        var chip = el('span', 'cb-client-chip');
        chip.appendChild(letter('cb-client-chip__letter', self));
        chip.appendChild(el('span', '', self.name));
        title.insertBefore(chip, title.firstChild);
    }

    /** Réponse et solution : à quel client elles partent. Une note interne ne part pas. */
    function labelReply(block) {
        var card = block.querySelector('.timeline-content');
        var button = block.querySelector('button[type="submit"][name="add"]');
        if (!card || !button) {
            return;
        }
        var head = card.querySelector('.cb-reply-head');
        if (!head) {
            head = el('div', 'cb-reply-head');
            card.insertBefore(head, card.firstChild);
        }
        var label = button.querySelector('span');
        if (!button.dataset.cbLabel) {
            button.dataset.cbLabel = label ? label.textContent : '';
        }

        var secret = block.querySelector('input[type="checkbox"][name="is_private"]');
        var internal = secret !== null && secret.checked;
        var text = internal ? button.dataset.cbLabel : texts.send;
        setText(head, internal
            ? texts.internal
            : (block.id === 'new-ITILSolution-block' ? texts.solution : texts.reply));
        head.classList.toggle('cb-reply-head--internal', internal);
        if (label) {
            setText(label, text);
        }
        var symbol = button.querySelector('.ti-plus, .ti-send');
        if (symbol) {
            symbol.classList.toggle('ti-plus', internal);
            symbol.classList.toggle('ti-send', !internal);
        }
        if (button.hasAttribute('aria-label')) {
            button.setAttribute('aria-label', text);
        }
    }

    function labelReplies() {
        document.querySelectorAll('#new-ITILFollowup-block, #new-ITILSolution-block').forEach(labelReply);
    }

    function decorate() {
        setSearchLabel();
        addChip();
        labelReplies();
    }

    // Gabarit de réponse : GLPI coche « Privé » sans événement ; le contrôle suit aussi le clic.
    document.addEventListener('change', labelReplies);
    document.addEventListener('focusin', function (event) {
        if (event.target.closest && event.target.closest('[id^="new-ITIL"]')) {
            labelReplies();
        }
    });

    // Raccourci du sélecteur d'entités de GLPI (Ctrl+Alt+E) : la page de choix le remplace.
    document.addEventListener('keydown', function (event) {
        if ((event.ctrlKey || event.metaKey) && event.altKey && String(event.key).toLowerCase() === 'e') {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.location.href = config.url;
        }
    }, true);

    // -----------------------------------------------------------------------------------------

    function start() {
        var last = readLast();
        if (!last || last.at <= self.at) {
            writeLast(self);
        }
        addIdentity();
        decorate();

        // Onglets et formulaires d'une fiche : chargés après la page.
        var waiting = false;
        new MutationObserver(function () {
            if (!waiting) {
                waiting = true;
                window.requestAnimationFrame(function () {
                    waiting = false;
                    decorate();
                });
            }
        }).observe(document.getElementById('page') || document.body, {childList: true, subtree: true});

        window.addEventListener('storage', function (event) {
            if (event.key === storageKey) {
                check();
            }
        });
        // « pageshow » : page retrouvée avec le bouton Précédent.
        window.addEventListener('pageshow', check);
        window.addEventListener('focus', check);
        document.addEventListener('visibilitychange', check);
        check();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
