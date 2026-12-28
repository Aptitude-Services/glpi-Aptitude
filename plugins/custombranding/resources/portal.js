/*
 * Custom Branding : portail self-service moderne (GLPI 11 et 12, interface simplifiée).
 *
 * Servi par front/portal.js.php, précédé de « window.customBrandingPortal » (textes traduits,
 * liens « Nouveau ticket », nombre de tickets en attente).
 *
 *  - menu : repère l'entrée de la page courante (GLPI ne le fait pas sur le self-service) et
 *    garde dépliées, dans la colonne, les rubriques à sous-menu ;
 *  - barre du haut : recherche de tickets, cloche, bouton « Nouveau ticket » (absent des pages
 *    de création : formulaires, catalogue de services) ;
 *  - accueil : onglets, filtres, tri et pagination du tableau rendu par le serveur.
 *    Sans ce script, le tableau affiche simplement tous les tickets.
 */
(function () {
    'use strict';

    var config = window.customBrandingPortal;
    if (!config || typeof config !== 'object') {
        return;
    }
    var texts = config.texts || {};

    /** Remplace %s, %d et %1$s… dans un texte traduit. */
    function format(text, values) {
        var next = 0;
        return String(text).replace(/%(?:(\d+)\$)?[sd]/g, function (match, position) {
            var value = position ? values[Number(position) - 1] : values[next++];
            return value === undefined ? match : String(value);
        });
    }

    /** Élément DOM ; le texte passe toujours par textContent. */
    function el(tag, attributes, children) {
        var node = document.createElement(tag);
        Object.keys(attributes || {}).forEach(function (name) {
            var value = attributes[name];
            if (value === null || value === undefined || value === false) {
                return;
            }
            if (name === 'text') {
                node.textContent = value;
            } else if (name === 'className') {
                node.className = value;
            } else {
                node.setAttribute(name, value === true ? '' : String(value));
            }
        });
        (children || []).forEach(function (child) {
            if (child) {
                node.appendChild(child);
            }
        });
        return node;
    }

    function icon(name) {
        return el('i', {className: 'ti ' + name, 'aria-hidden': 'true'});
    }

    /** Minuscules sans accents, comme côté serveur (attribut data-text des lignes). */
    function fold(text) {
        return String(text)
            .toLowerCase()
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .replace(/œ/g, 'oe')
            .replace(/æ/g, 'ae');
    }

    /** Chemin comparable : « ticket.form.php » appartient à la même rubrique que « ticket.php ». */
    function normalizePath(path) {
        return path.replace(/\.form\.php$/, '.php').replace(/\/+$/, '');
    }

    // ---------------------------------------------------------------------------------------
    // Menu
    // ---------------------------------------------------------------------------------------

    /** Repère le lien du menu qui correspond à la page courante (le plus long préfixe). */
    function enhanceMenu() {
        var menu = document.querySelector('header.topbar #navbar-menu');
        if (!menu) {
            return;
        }

        // Rubriques à sous-menu (Rapports…) : pas de fermeture au clic ailleurs dans la page.
        menu.querySelectorAll('[data-bs-toggle="dropdown"]').forEach(function (toggle) {
            toggle.setAttribute('data-bs-auto-close', 'false');
        });

        var current = normalizePath(window.location.pathname);
        var currentParams = new URLSearchParams(window.location.search);
        var best = null;
        var bestScore = -1;
        menu.querySelectorAll('a.nav-link[href], a.dropdown-item[href]').forEach(function (link) {
            var url;
            try {
                url = new URL(link.getAttribute('href'), window.location.href);
            } catch (e) {
                return;
            }
            if (url.origin !== window.location.origin) {
                return;
            }
            var path = normalizePath(url.pathname);
            if (path === '' || (current !== path && current.indexOf(path + '/') !== 0)) {
                return;
            }
            // Liens d'une même page filtrée (Rapports : ?type=curatif, ?type=preventif…) :
            // seul celui dont les paramètres figurent dans l'adresse courante correspond.
            var paramsMatch = true;
            url.searchParams.forEach(function (value, key) {
                if (currentParams.get(key) !== value) {
                    paramsMatch = false;
                }
            });
            if (!paramsMatch) {
                return;
            }
            var score = path.length * 2 + (url.search !== '' ? 1 : 0);
            if (score > bestScore) {
                best = link;
                bestScore = score;
            }
        });
        if (best === null) {
            return;
        }

        // Interface standard (admin client) : GLPI repère la rubrique, pas toujours la bonne entrée.
        menu.querySelectorAll('.nav-item.active, .nav-link.active, .dropdown-item.active').forEach(function (node) {
            node.classList.remove('active');
            node.removeAttribute('aria-current');
        });
        best.classList.add('active');
        best.setAttribute('aria-current', 'page');
        var item = best.closest('.nav-item');
        if (item) {
            item.classList.add('cb-active');
        }
        var submenu = best.closest('.dropdown-menu');
        if (submenu && item) {
            submenu.classList.add('show');
            var toggle = item.querySelector('[data-bs-toggle="dropdown"]');
            if (toggle) {
                toggle.classList.add('show');
                toggle.setAttribute('aria-expanded', 'true');
            }
        }
    }

    // ---------------------------------------------------------------------------------------
    // Barre du haut
    // ---------------------------------------------------------------------------------------

    /** Tickets en attente ouverts depuis la cloche : son chiffre s'efface, le serveur les note comme vus. */
    function readWaiting() {
        var badge = document.querySelector('.cb-topbar .cb-badge');
        if (!badge || !config.readUrl) {
            return;
        }
        badge.remove();
        window.fetch(config.readUrl, {
            method: 'POST',
            credentials: 'same-origin',
            redirect: 'error',
            keepalive: true, // la page change en même temps
            headers: {'X-Requested-With': 'XMLHttpRequest'},
        }).catch(function () {
            // Session expirée, réseau coupé : le chiffre reviendra à la page suivante.
        });
    }

    function buildTopbar() {
        var wrapper = document.querySelector('.page > .page-wrapper');
        if (!wrapper || document.querySelector('.cb-topbar')) {
            return null;
        }

        var input = el('input', {
            type: 'search',
            name: config.searchParam,
            className: 'form-control',
            placeholder: texts.search,
            'aria-label': texts.searchLabel,
            autocomplete: 'off',
        });
        var search = el('form', {
            className: 'cb-search',
            role: 'search',
            action: config.homeUrl,
            method: 'get',
        }, [icon('ti-search'), input]);

        var waiting = Number(config.waiting) || 0;
        var unread = Number(config.unread) || 0;
        var bellLabel = waiting > 0 ? format(texts.waitingCount, [waiting]) : texts.noWaiting;
        var bell = el('a', {
            className: 'cb-icon-btn',
            href: config.homeUrl + '#waiting',
            title: bellLabel,
            'aria-label': bellLabel,
        }, [
            icon('ti-bell'),
            unread > 0 ? el('span', {className: 'cb-badge', 'aria-hidden': 'true', text: unread > 9 ? '9+' : String(unread)}) : null,
        ]);
        bell.addEventListener('click', readWaiting);

        var topbar = el('div', {className: 'cb-topbar'}, [search, bell, buildNewTicket()]);
        // Interface standard (admin client) : au-dessus du fil d'Ariane et de ses boutons « Ajouter »…
        var breadcrumbs = document.querySelector('.page > .secondary-bar');
        if (breadcrumbs) {
            breadcrumbs.parentNode.insertBefore(topbar, breadcrumbs);
        } else {
            wrapper.insertBefore(topbar, wrapper.firstChild);
        }
        return {input: input, form: search};
    }

    /**
     * Page de création d'un ticket (formulaire, catalogue de services, ancien formulaire de GLPI) :
     * le bouton « Nouveau ticket » y est inutile.
     */
    function isCreationPage() {
        var current = normalizePath(window.location.pathname);
        var root = config.rootUrl || '';
        var prefixes = [root + '/Form/Render/', root + '/ServiceCatalog/'];
        if (current === root + '/ServiceCatalog' || /\/front\/tracking\.injector\.php$/.test(current)) {
            return true;
        }
        for (var i = 0; i < prefixes.length; i++) {
            if (current.indexOf(prefixes[i]) === 0) {
                return true;
            }
        }
        return (Array.isArray(config.newTicket) ? config.newTicket : []).some(function (link) {
            try {
                return normalizePath(new URL(link.url, window.location.href).pathname) === current;
            } catch (e) {
                return false;
            }
        });
    }

    /** Page d'un formulaire renommé dans le menu (« Créer un ticket ») : même nom en titre. */
    function renameFormPage() {
        var heading = document.querySelector('[data-glpi-form-renderer-form-header] .form-title');
        if (!heading) {
            return;
        }
        var current = normalizePath(window.location.pathname);
        (Array.isArray(config.renamed) ? config.renamed : []).forEach(function (link) {
            if (normalizePath(link.url) !== current) {
                return;
            }
            var before = heading.textContent.trim();
            heading.textContent = link.title;
            document.title = document.title.split(before).join(link.title);
        });
    }

    /** Bouton « Nouveau ticket » : lien direct s'il n'y a qu'un formulaire, sinon menu déroulant. */
    function buildNewTicket() {
        var links = Array.isArray(config.newTicket) ? config.newTicket : [];
        if (links.length === 0 || isCreationPage()) {
            return null;
        }
        if (links.length === 1) {
            return el('a', {className: 'btn cb-new', href: links[0].url}, [icon('ti-plus'), el('span', {text: texts.newTicket})]);
        }
        var items = links.map(function (link) {
            return el('a', {className: 'dropdown-item', href: link.url}, [icon(link.icon.replace(/^ti\s+/, '')), el('span', {text: link.title})]);
        });
        return el('div', {className: 'dropdown'}, [
            el('button', {
                type: 'button',
                className: 'btn cb-new dropdown-toggle',
                'data-bs-toggle': 'dropdown',
                'aria-expanded': 'false',
            }, [icon('ti-plus'), el('span', {text: texts.newTicket})]),
            el('div', {className: 'dropdown-menu dropdown-menu-end cb-new-menu'}, items),
        ]);
    }

    // ---------------------------------------------------------------------------------------
    // Tableau de l'accueil
    // ---------------------------------------------------------------------------------------

    var NUMERIC_KEYS = {id: true, priority: true, status: true, modified: true, created: true};
    var DESC_FIRST = {id: true, priority: true, modified: true, created: true};

    function initHome(root, topSearch) {
        var tbody = root.querySelector('.cb-table tbody');
        if (!tbody) {
            return;
        }
        var rows = Array.prototype.slice.call(tbody.rows);
        var tabs = Array.prototype.slice.call(root.querySelectorAll('.cb-tab'));
        var textInput = root.querySelector('[data-filter="text"]');
        var selects = {
            status: root.querySelector('[data-filter="status"]'),
            period: root.querySelector('[data-filter="period"]'),
        };
        var reset = root.querySelector('[data-filter-reset]');
        var tableWrap = root.querySelector('.cb-table-wrap');
        var empty = root.querySelector('.cb-empty');
        var emptyText = root.querySelector('[data-empty-text]');
        var info = root.querySelector('[data-pager-info]');
        var pages = root.querySelector('[data-pages]');
        var perPage = root.querySelector('[data-per-page]');
        var headers = Array.prototype.slice.call(root.querySelectorAll('.cb-table thead th'));

        var state = {
            tab: 'open',
            words: [],
            status: '',
            period: 0,
            sort: 'modified',
            desc: true,
            page: 1,
            perPage: 10,
        };

        function matches(row) {
            if ((' ' + row.dataset.groups + ' ').indexOf(' ' + state.tab + ' ') === -1) {
                return false;
            }
            for (var i = 0; i < state.words.length; i++) {
                if (row.dataset.text.indexOf(state.words[i]) === -1) {
                    return false;
                }
            }
            if (state.status !== '' && row.dataset.status !== state.status) {
                return false;
            }
            if (state.period > 0 && Number(row.dataset.created) < Date.now() / 1000 - state.period * 86400) {
                return false;
            }
            return true;
        }

        function value(row, key) {
            if (NUMERIC_KEYS[key]) {
                return Number(row.dataset[key]) || 0;
            }
            return row.dataset[key] || '';
        }

        function compare(a, b) {
            var va = value(a, state.sort);
            var vb = value(b, state.sort);
            var result = typeof va === 'number' ? va - vb : va.localeCompare(vb);
            if (result === 0) {
                result = (Number(a.dataset.modified) || 0) - (Number(b.dataset.modified) || 0);
            }
            return state.desc ? -result : result;
        }

        function filtersActive() {
            return state.words.length > 0 || state.status !== '' || state.period > 0;
        }

        function pageButton(label, page, options) {
            var button = el('button', {
                type: 'button',
                className: 'cb-page',
                'aria-label': options.label || null,
                'aria-current': options.current ? 'page' : null,
                disabled: options.disabled || null,
            }, [options.icon ? icon(options.icon) : document.createTextNode(label)]);
            button.addEventListener('click', function () {
                state.page = page;
                render();
            });
            return button;
        }

        function renderPages(count) {
            pages.textContent = '';
            if (count <= 1) {
                return;
            }
            pages.appendChild(pageButton('', state.page - 1, {icon: 'ti-chevron-left', label: texts.previous, disabled: state.page === 1}));
            var first = Math.max(1, Math.min(state.page - 2, count - 4));
            var last = Math.min(count, first + 4);
            for (var page = first; page <= last; page++) {
                pages.appendChild(pageButton(String(page), page, {label: format(texts.page, [page]), current: page === state.page}));
            }
            pages.appendChild(pageButton('', state.page + 1, {icon: 'ti-chevron-right', label: texts.next, disabled: state.page === count}));
        }

        function render() {
            var visible = rows.filter(matches).sort(compare);
            var total = visible.length;
            var count = Math.max(1, Math.ceil(total / state.perPage));
            state.page = Math.min(Math.max(1, state.page), count);
            var start = (state.page - 1) * state.perPage;
            var shown = visible.slice(start, start + state.perPage);

            rows.forEach(function (row) {
                row.hidden = true;
            });
            shown.forEach(function (row) {
                row.hidden = false;
                tbody.appendChild(row);
            });

            tableWrap.hidden = total === 0;
            empty.hidden = total !== 0;
            if (total === 0) {
                emptyText.textContent = filtersActive()
                    ? texts.emptyFiltered
                    : {open: texts.emptyOpen, waiting: texts.emptyWaiting, done: texts.emptyDone}[state.tab];
            }
            info.textContent = total > 0 ? format(texts.pagerInfo, [start + 1, start + shown.length, total]) : '';
            renderPages(count);

            tabs.forEach(function (tab) {
                var active = tab.dataset.tab === state.tab;
                tab.classList.toggle('is-active', active);
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            headers.forEach(function (header) {
                var button = header.querySelector('[data-sort]');
                if (button && button.dataset.sort === state.sort) {
                    header.setAttribute('aria-sort', state.desc ? 'descending' : 'ascending');
                } else {
                    header.removeAttribute('aria-sort');
                }
            });
            reset.hidden = !filtersActive();
        }

        function setText(text, source) {
            state.words = fold(text).split(/\s+/).filter(Boolean);
            state.page = 1;
            if (source !== textInput && textInput.value !== text) {
                textInput.value = text;
            }
            if (topSearch && source !== topSearch.input && topSearch.input.value !== text) {
                topSearch.input.value = text;
            }
            render();
        }

        function setTab(tab) {
            if (!tabs.some(function (item) {
                return item.dataset.tab === tab;
            })) {
                return;
            }
            state.tab = tab;
            state.page = 1;
            render();
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                setTab(tab.dataset.tab);
            });
        });

        textInput.addEventListener('input', function () {
            setText(textInput.value, textInput);
        });

        Object.keys(selects).forEach(function (key) {
            selects[key].addEventListener('change', function () {
                state[key] = key === 'period' ? Number(selects[key].value) || 0 : selects[key].value;
                state.page = 1;
                render();
            });
        });

        reset.addEventListener('click', function () {
            Object.keys(selects).forEach(function (key) {
                selects[key].value = '';
            });
            state.status = '';
            state.period = 0;
            setText('', null);
        });

        perPage.addEventListener('change', function () {
            state.perPage = Number(perPage.value) || 10;
            state.page = 1;
            render();
        });

        headers.forEach(function (header) {
            var button = header.querySelector('[data-sort]');
            if (!button) {
                return;
            }
            button.addEventListener('click', function () {
                var key = button.dataset.sort;
                if (state.sort === key) {
                    state.desc = !state.desc;
                } else {
                    state.sort = key;
                    state.desc = !!DESC_FIRST[key];
                }
                render();
            });
        });

        // Clic sur une ligne : ouverture du ticket (le titre reste un vrai lien).
        tbody.addEventListener('click', function (event) {
            if (event.target.closest('a, button, input, select, label')) {
                return;
            }
            var row = event.target.closest('tr[data-href]');
            if (row) {
                window.location.href = row.dataset.href;
            }
        });

        // Recherche de la barre du haut : filtre directement le tableau sur l'accueil.
        if (topSearch) {
            topSearch.input.addEventListener('input', function () {
                setText(topSearch.input.value, topSearch.input);
            });
            topSearch.form.addEventListener('submit', function (event) {
                event.preventDefault();
                setText(topSearch.input.value, topSearch.input);
                root.scrollIntoView({behavior: 'smooth', block: 'start'});
            });
        }

        // Cloche (#waiting) et recherche venue d'une autre page (?cb_q=…).
        function applyHash() {
            var tab = window.location.hash.replace(/^#/, '');
            if (tab === 'waiting' || tab === 'open' || tab === 'done') {
                setTab(tab);
                root.querySelector('.cb-tickets').scrollIntoView({behavior: 'smooth', block: 'start'});
                if (tab === 'waiting') {
                    readWaiting();
                }
            }
        }
        window.addEventListener('hashchange', applyHash);

        var query = new URLSearchParams(window.location.search).get(config.searchParam);
        if (query) {
            setText(query, null);
        } else {
            render();
        }
        applyHash();
    }

    // ---------------------------------------------------------------------------------------
    // Démarrage
    // ---------------------------------------------------------------------------------------

    function start() {
        // Le serveur n'envoie ce script qu'à l'interface simplifiée et à l'admin d'une entité cliente.
        if (!document.body || !document.querySelector('header.topbar')) {
            return;
        }
        document.body.classList.add('cb-portal-ready');

        var home = document.querySelector('[data-cb-portal]');
        enhanceMenu();
        renameFormPage();
        var topSearch = buildTopbar();

        if (home) {
            initHome(home, topSearch);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
