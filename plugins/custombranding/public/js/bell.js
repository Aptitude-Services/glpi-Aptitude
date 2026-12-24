/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Cloche de l'en-tête (voir inc/bell.class.php) : lit la balise <meta name="custombranding-bell">,
 * place la cloche à gauche du menu utilisateur et demande son contenu au serveur. L'ouvrir efface le
 * chiffre : son contenu est redemandé en POST, et le serveur le note comme vu. Il est aussi redemandé
 * au retour sur l'onglet, et de temps en temps tant que l'utilisateur se sert de la page (une page
 * oubliée ne prolonge donc pas la session).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var REFRESH_EVERY = 2 * 60 * 1000;
    var IDLE_AFTER    = 5 * 60 * 1000;
    var MIN_INTERVAL  = 10 * 1000;

    var config = null;
    var parts = null;
    var lastLoad = 0;
    var requests = 0;
    var lastActivity = Date.now();

    function readConfig() {
        var meta = document.querySelector('meta[name="custombranding-bell"]');
        try {
            var data = meta ? JSON.parse(meta.getAttribute('content') || '') : null;
            return data && typeof data.url === 'string' ? data : null;
        } catch (e) {
            return null;
        }
    }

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

    function icon(name) {
        var node = el('i', 'ti ' + name);
        node.setAttribute('aria-hidden', 'true');
        return node;
    }

    /** Lien vers une page de GLPI seulement. */
    function link(className, url) {
        var node = el('a', className);
        try {
            var target = new URL(url, window.location.href);
            node.href = target.origin === window.location.origin ? target.href : '#';
        } catch (e) {
            node.href = '#';
        }
        return node;
    }

    function build() {
        var root = el('div', 'cb-bell dropdown');
        var button = el('button', 'cb-bell__button');
        button.type = 'button';
        button.title = config.label;
        button.setAttribute('aria-label', config.label);
        button.setAttribute('aria-expanded', 'false');
        button.setAttribute('data-bs-toggle', 'dropdown');
        button.setAttribute('data-bs-auto-close', 'outside');
        button.appendChild(icon('ti-bell'));
        var badge = el('span', 'cb-bell__badge');
        badge.hidden = true;
        badge.setAttribute('aria-hidden', 'true');
        button.appendChild(badge);

        var menu = el('div', 'dropdown-menu dropdown-menu-end cb-bell__menu');
        root.appendChild(button);
        root.appendChild(menu);
        button.addEventListener('show.bs.dropdown', function () {
            load(true);
        });
        return {root: root, button: button, badge: badge, menu: menu};
    }

    function renderGroup(group, texts) {
        var section = el('section', 'cb-bell__group');
        var head = el('div', 'cb-bell__head');
        head.appendChild(icon(group.icon));
        head.appendChild(el('h3', 'cb-bell__title', group.title));
        head.appendChild(el('span', 'cb-bell__count', String(group.count)));
        section.appendChild(head);

        group.items.forEach(function (item) {
            var row = link('dropdown-item cb-bell__item' + (item.new ? ' cb-bell__item--new' : ''), item.url);
            if (item.new) {
                row.appendChild(el('span', 'visually-hidden', texts.new + ' : '));
            }
            row.appendChild(el('span', 'cb-bell__name', item.title));
            row.appendChild(el('span', 'cb-bell__details', item.details));
            section.appendChild(row);
        });
        if (group.count > group.items.length) {
            var all = link('cb-bell__all', group.url);
            all.textContent = texts.all + ' (' + group.count + ')';
            section.appendChild(all);
        }
        return section;
    }

    function render(data) {
        var texts = data.texts || {};
        var count = Number(data.count) || 0;
        var label = count > 0 ? texts.title + ' : ' + texts.summary : texts.summary;

        parts.badge.hidden = count === 0;
        parts.badge.textContent = count > 99 ? '99+' : String(count);
        if (label) {
            parts.button.title = label;
            parts.button.setAttribute('aria-label', label);
        }

        parts.menu.textContent = '';
        var groups = Array.isArray(data.groups) ? data.groups : [];
        groups.forEach(function (group) {
            parts.menu.appendChild(renderGroup(group, texts));
        });
        if (groups.length === 0) {
            var empty = el('p', 'cb-bell__empty');
            empty.appendChild(icon('ti-circle-check'));
            empty.appendChild(el('span', '', texts.empty || ''));
            parts.menu.appendChild(empty);
        }
    }

    /** @param {boolean} read l'utilisateur ouvre la cloche */
    function load(read) {
        var now = Date.now();
        // Cloche ouverte : la liste que l'utilisateur lit ne change pas sous ses yeux.
        if (!read && (now - lastLoad < MIN_INTERVAL || parts.button.classList.contains('show'))) {
            return;
        }
        lastLoad = now;
        var request = ++requests;
        var wasHidden = parts.badge.hidden;
        if (read) {
            parts.badge.hidden = true;
        }
        // Session expirée : GLPI renvoie vers la page de connexion, qui reconnecterait l'utilisateur
        // (« Se souvenir de moi ») en remplaçant la session en cours. Ce renvoi n'est pas suivi.
        window.fetch(config.url, {
            method: read ? 'POST' : 'GET',
            credentials: 'same-origin',
            redirect: 'error',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (data) {
                // Réponse dépassée par une demande plus récente : elle ramènerait l'ancien chiffre.
                if (request === requests) {
                    render(data);
                }
            })
            .catch(function () {
                // Session expirée, réseau coupé : la cloche garde ce qu'elle affichait.
                if (read && request === requests) {
                    parts.badge.hidden = wasHidden;
                }
            });
    }

    function start() {
        config = readConfig();
        var container = document.querySelector('header.navbar .header-container');
        var userMenu = container ? container.querySelector(':scope > .ms-md-4') : null;
        if (!config || !userMenu || document.querySelector('.cb-bell, .cb-topbar')) {
            return;
        }

        parts = build();
        container.insertBefore(parts.root, userMenu);
        load(false);

        ['pointerdown', 'keydown'].forEach(function (type) {
            document.addEventListener(type, function () {
                lastActivity = Date.now();
            }, {passive: true, capture: true});
        });
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') {
                load(false);
            }
        });
        window.setInterval(function () {
            if (document.visibilityState === 'visible' && Date.now() - lastActivity < IDLE_AFTER) {
                load(false);
            }
        }, REFRESH_EVERY);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
