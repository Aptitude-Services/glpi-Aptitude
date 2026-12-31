/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Équipements d'un contrat (inc/contractitems.class.php) : fenêtre d'ajout, retrait d'une ligne et,
 * pour un nouveau contrat, liste des équipements choisis. Textes et adresse : attributs du bloc.
 *
 * L'onglet est chargé après la page, puis remplacé après chaque ajout : les clics sont écoutés sur
 * le document.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
/* global $, bootstrap, glpi_toast_info, glpi_toast_warning, glpi_toast_error */
(function () {
    'use strict';

    /** Lignes affichées dans la fenêtre : au-delà, la recherche est plus rapide que le défilement. */
    var MAX_ROWS = 200;

    /** Équipements choisis pour un nouveau contrat, par bloc. */
    var chosen = new WeakMap();

    function texts(root) {
        return JSON.parse(root.getAttribute('data-texts') || '{}');
    }

    function format(text, value) {
        return (Array.isArray(text) ? text[value > 1 ? 1 : 0] : text).replace('%d', value);
    }

    /** Élément HTML ; `text` n'est jamais lu comme du HTML. */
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

    function button(className, text) {
        var node = el('button', className, text);
        node.type = 'button';
        return node;
    }

    function isNew(root) {
        return root.getAttribute('data-cb-contractitems') === 'new';
    }

    // -----------------------------------------------------------------------------------------
    // Fenêtre d'ajout
    // -----------------------------------------------------------------------------------------

    /**
     * @param {Element}  root
     * @param {Object}   query     paramètres de la liste
     * @param {string[]} excluded  équipements déjà choisis (nouveau contrat)
     * @param {?number}  left      nombre encore accepté par le contrat, null : illimité
     * @param {number}   max
     * @param {Function} onConfirm reçoit les équipements choisis et une fonction qui ferme la fenêtre
     */
    function openPicker(root, query, excluded, left, max, onConfirm) {
        var t = texts(root);
        var items = [];
        var selected = new Set();
        var kind = '';
        var empty = '';
        var busy = false;

        var modal = el('div', 'modal fade cb-ci-modal');
        modal.tabIndex = -1;
        modal.setAttribute('aria-label', t.title);
        var content = el('div', 'modal-content');
        var dialog = el('div', 'modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered');
        dialog.appendChild(content);
        modal.appendChild(dialog);

        var header = el('div', 'modal-header');
        header.appendChild(el('h4', 'modal-title', t.title));
        var close = button('btn-close');
        close.setAttribute('data-bs-dismiss', 'modal');
        close.setAttribute('aria-label', t.close);
        header.appendChild(close);

        var tools = el('div', 'cb-ci-tools');
        var search = el('input', 'form-control');
        search.type = 'search';
        search.placeholder = t.search;
        search.setAttribute('aria-label', t.search);
        var filters = el('div', 'cb-ci-filters');
        tools.appendChild(search);
        tools.appendChild(filters);

        var body = el('div', 'modal-body cb-ci-rows');
        body.appendChild(el('p', 'cb-ci-message', t.loading));

        var note = el('p', 'cb-ci-note');
        note.hidden = true;
        var footer = el('div', 'modal-footer');
        var count = el('span', 'cb-ci-count');
        var cancel = button('btn btn-outline-secondary', t.cancel);
        cancel.setAttribute('data-bs-dismiss', 'modal');
        var confirm = button('btn btn-primary', t.add);
        confirm.disabled = true;
        footer.appendChild(count);
        footer.appendChild(cancel);
        footer.appendChild(confirm);

        [header, tools, body, note, footer].forEach(function (part) {
            content.appendChild(part);
        });
        document.body.appendChild(modal);
        var instance = new bootstrap.Modal(modal);

        function matching() {
            var words = search.value.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
            return items.filter(function (item) {
                var text = [item.name, item.serial, item.kind, item.entity].join(' ').toLocaleLowerCase();
                return (kind === '' || item.kind === kind) && words.every(function (word) {
                    return text.indexOf(word) !== -1;
                });
            });
        }

        function drawFilters(shown) {
            var counts = new Map();
            items.forEach(function (item) {
                counts.set(item.kind, (counts.get(item.kind) || 0) + 1);
            });
            filters.replaceChildren();
            if (counts.size > 1) {
                [['', t.all, items.length]].concat(Array.from(counts, function (entry) {
                    return [entry[0], entry[0], entry[1]];
                })).forEach(function (filter) {
                    var chip = button('cb-ci-filter', filter[1] + ' ');
                    chip.appendChild(el('span', '', String(filter[2])));
                    chip.setAttribute('data-kind', filter[0]);
                    chip.setAttribute('aria-pressed', String(filter[0] === kind));
                    filters.appendChild(chip);
                });
            }
            if (shown.length > 0) {
                var all = shown.every(function (item) {
                    return selected.has(item.key);
                });
                filters.appendChild(button('cb-ci-all', all ? t.select_none : t.select_all));
            }
        }

        function drawRows(shown) {
            var top = body.scrollTop;
            body.replaceChildren();
            if (shown.length === 0) {
                body.appendChild(el('p', 'cb-ci-message', items.length === 0 ? empty : t.no_match));
                return;
            }
            shown.slice(0, MAX_ROWS).forEach(function (item) {
                var on = selected.has(item.key);
                var row = button('cb-ci-row');
                row.setAttribute('data-key', item.key);
                row.setAttribute('aria-pressed', String(on));
                var name = el('span', 'cb-ci-name', item.name);
                [item.entity, item.note].filter(Boolean).forEach(function (detail, index) {
                    name.appendChild(el('small', index === 0 && item.entity ? '' : 'cb-ci-other', detail));
                });
                row.appendChild(name);
                row.appendChild(el('span', 'cb-ci-kind', item.kind));
                row.appendChild(el('span', 'cb-ci-serial', item.serial));
                row.appendChild(icon(on ? 'ti-circle-check-filled' : 'ti-plus'));
                body.appendChild(row);
            });
            if (shown.length > MAX_ROWS) {
                body.appendChild(el('p', 'cb-ci-message', format(t.more, shown.length - MAX_ROWS)));
            }
            body.scrollTop = top;
        }

        function draw() {
            var shown = matching();
            drawFilters(shown);
            drawRows(shown);

            var too_many = left !== null && selected.size > left;
            var other = t.other !== '' && items.some(function (item) {
                return item.note && selected.has(item.key);
            });
            note.hidden = !too_many && !other;
            note.textContent = too_many ? format(t.max, max) : (other ? t.other : '');

            count.textContent = selected.size > 0 ? format(t.selected, selected.size) : '';
            confirm.textContent = selected.size > 0 ? format(t.confirm, selected.size) : t.add;
            confirm.disabled = busy || too_many || selected.size === 0;
        }

        /** Redessine sans perdre la position du clavier. */
        function redraw(selector) {
            draw();
            var target = selector ? modal.querySelector(selector) : null;
            if (target) {
                target.focus({preventScroll: true});
            }
        }

        search.addEventListener('input', draw);
        filters.addEventListener('click', function (event) {
            var chip = event.target.closest('.cb-ci-filter');
            if (chip) {
                kind = chip.getAttribute('data-kind');
                redraw('.cb-ci-filter[aria-pressed="true"]');
            } else if (event.target.closest('.cb-ci-all')) {
                var shown = matching();
                var all = shown.every(function (item) {
                    return selected.has(item.key);
                });
                shown.forEach(function (item) {
                    selected[all ? 'delete' : 'add'](item.key);
                });
                redraw('.cb-ci-all');
            }
        });
        body.addEventListener('click', function (event) {
            var row = event.target.closest('.cb-ci-row');
            if (row) {
                var key = row.getAttribute('data-key');
                selected[selected.has(key) ? 'delete' : 'add'](key);
                redraw('.cb-ci-row[data-key="' + CSS.escape(key) + '"]');
            }
        });
        confirm.addEventListener('click', function () {
            busy = true;
            draw();
            onConfirm(items.filter(function (item) {
                return selected.has(item.key);
            }), function (done) {
                busy = false;
                if (done) {
                    instance.hide();
                } else {
                    draw();
                }
            });
        });
        modal.addEventListener('shown.bs.modal', function () {
            search.focus();
        });
        modal.addEventListener('hidden.bs.modal', function () {
            instance.dispose();
            modal.remove();
        });

        instance.show();
        $.ajax({url: root.getAttribute('data-url'), data: query, dataType: 'json'}).done(function (data) {
            items = data.items.filter(function (item) {
                return excluded.indexOf(item.key) === -1;
            });
            empty = data.empty || t.no_match;
            draw();
        }).fail(function () {
            body.replaceChildren(el('p', 'cb-ci-message', t.error));
        });
    }

    // -----------------------------------------------------------------------------------------
    // Contrat existant : onglet « Éléments affectés »
    // -----------------------------------------------------------------------------------------

    /** Nombre affiché à côté du titre de l'onglet. */
    function updateCounter(root) {
        var pane = root.closest('[data-glpi-tab-content]');
        var link = pane ? document.querySelector('#tabspanel a[data-bs-target="#' + CSS.escape(pane.id) + '"]') : null;
        if (!link) {
            return;
        }
        var count = parseInt(root.getAttribute('data-count'), 10) || 0;
        var badge = link.querySelector('.glpi-badge');
        if (!badge && count > 0) {
            badge = el('span', 'badge glpi-badge');
            var title = link.querySelector('span') || link;
            title.appendChild(document.createTextNode(' '));
            title.appendChild(badge);
        }
        if (badge) {
            badge.textContent = String(count);
            badge.hidden = count === 0;
        }
        // Téléphone : les onglets sont une liste déroulante, avec le nombre entre parenthèses.
        var label = link.getAttribute('aria-label') || '';
        var updated = label.replace(/\s*\(\d+\)\s*$/, '') + (count > 0 ? ' (' + count + ')' : '');
        document.querySelectorAll('#tabspanel-select option').forEach(function (option) {
            if (label !== '' && option.textContent.trim() === label.trim()) {
                option.textContent = updated;
            }
        });
        link.setAttribute('aria-label', updated);
    }

    function send(root, data, finish) {
        data.contracts_id = root.getAttribute('data-contract');
        $.ajax({url: root.getAttribute('data-url'), method: 'POST', data: data, dataType: 'json'}).done(function (answer) {
            var holder = document.createElement('div');
            holder.innerHTML = answer.html; // rendu par le serveur, textes échappés
            var fresh = holder.firstElementChild;
            root.replaceWith(fresh);
            updateCounter(fresh);
            fresh.querySelectorAll('tr[data-key]').forEach(function (row) {
                row.classList.toggle('cb-ci-added', answer.added.indexOf(row.getAttribute('data-key')) !== -1);
            });
            // GLPI affiche ces messages comme du HTML.
            answer.messages.forEach(function (message) {
                (message.warning ? glpi_toast_warning : glpi_toast_info)(el('span', '', message.text).innerHTML);
            });
            finish(true);
        }).fail(function () {
            glpi_toast_error(el('span', '', texts(root).error).innerHTML);
            finish(false);
        });
    }

    function addToContract(root) {
        var left = root.getAttribute('data-left');
        openPicker(
            root,
            {contracts_id: root.getAttribute('data-contract')},
            [],
            left === null ? null : parseInt(left, 10),
            parseInt(root.getAttribute('data-max'), 10) || 0,
            function (items, finish) {
                send(root, {add: items.map(function (item) {
                    return item.key;
                })}, finish);
            }
        );
    }

    /** Demande de confirmation, à la place de la croix. */
    function askRemoval(root, cell) {
        var t = texts(root);
        root.querySelectorAll('.cb-ci-ask').forEach(function (other) {
            cancelRemoval(other);
        });
        var ask = el('span', 'cb-ci-ask', t.remove_ask + ' ');
        ask.appendChild(button('btn btn-sm btn-danger cb-ci-yes', t.yes));
        ask.appendChild(button('btn btn-sm btn-outline-secondary cb-ci-no', t.no));
        cell.querySelector('.cb-ci-remove').hidden = true;
        cell.appendChild(ask);
        ask.querySelector('.cb-ci-no').focus();
    }

    function cancelRemoval(ask) {
        var cross = ask.parentNode.querySelector('.cb-ci-remove');
        cross.hidden = false;
        ask.remove();
        return cross;
    }

    // -----------------------------------------------------------------------------------------
    // Nouveau contrat : équipements choisis, envoyés avec le formulaire
    // -----------------------------------------------------------------------------------------

    function drawChosen(root) {
        var t = texts(root);
        var items = chosen.get(root);
        var body = root.querySelector('.cb-ci-body');
        var add = root.querySelector('.cb-ci-add');
        body.replaceChildren();

        if (items.length === 0) {
            var none = el('div', 'cb-ci-empty');
            none.appendChild(el('p', '', t.none));
            none.appendChild(add);
            body.appendChild(none);
            return;
        }

        var head = el('div', 'cb-ci-head');
        var count = el('span', '', format(t.count, items.length));
        count.insertAdjacentHTML('beforeend', t.later);
        head.appendChild(count);
        head.appendChild(add);
        body.appendChild(head);
        window.initTooltips(head);

        var table = el('table', 'table card-table');
        var titles = table.createTHead().insertRow();
        [t.name, t.type, t.serial, ''].forEach(function (title) {
            titles.appendChild(el('th', title === '' ? 'cb-ci-action' : '', title));
        });
        var rows = table.createTBody();
        items.forEach(function (item) {
            var row = rows.insertRow();
            row.setAttribute('data-key', item.key);
            [item.name, item.kind, item.serial].forEach(function (value) {
                row.appendChild(el('td', '', value));
            });
            var action = el('td', 'cb-ci-action');
            var cross = button('cb-ci-remove');
            cross.title = t.remove;
            cross.setAttribute('aria-label', t.remove);
            cross.appendChild(icon('ti-x'));
            action.appendChild(cross);
            var input = el('input');
            input.type = 'hidden';
            input.name = root.getAttribute('data-input');
            input.value = item.key;
            action.appendChild(input);
            row.appendChild(action);
        });
        var wrapper = el('div', 'cb-ci-table table-responsive');
        wrapper.appendChild(table);
        body.appendChild(wrapper);
    }

    function addToForm(root) {
        var form = root.closest('form');
        var entity = form ? form.querySelector('input[name="entities_id"]') : null;
        var recursive = document.querySelector('input[type="checkbox"][name="is_recursive"]');
        var limit = form ? form.querySelector('[name="max_links_allowed"]') : null;
        var max = limit ? parseInt(limit.value, 10) || 0 : 0;
        var items = chosen.get(root);
        openPicker(
            root,
            {entities_id: entity ? entity.value : '', is_recursive: recursive && recursive.checked ? 1 : 0},
            items.map(function (item) {
                return item.key;
            }),
            max > 0 ? Math.max(0, max - items.length) : null,
            max,
            function (added, finish) {
                chosen.set(root, items.concat(added));
                drawChosen(root);
                finish(true);
            }
        );
    }

    /** Le bloc du plugin formule est ajouté au formulaire après celui-ci : les équipements passent en dernier. */
    function prepareForms() {
        document.querySelectorAll('[data-cb-contractitems="new"]').forEach(function (root) {
            if (chosen.has(root)) {
                return;
            }
            chosen.set(root, JSON.parse(root.getAttribute('data-selected') || '[]'));
            var buttons = root.parentNode.querySelector(':scope > .form-button-separator');
            if (buttons) {
                root.parentNode.insertBefore(root, buttons);
            }
            if (chosen.get(root).length > 0) {
                drawChosen(root);
            }
        });
    }

    // -----------------------------------------------------------------------------------------

    document.addEventListener('click', function (event) {
        var root = event.target.closest('[data-cb-contractitems]');
        if (!root) {
            return;
        }
        var row = event.target.closest('tr[data-key]');
        if (event.target.closest('.cb-ci-add')) {
            prepareForms();
            (isNew(root) ? addToForm : addToContract)(root);
        } else if (event.target.closest('.cb-ci-remove')) {
            if (isNew(root)) {
                chosen.set(root, chosen.get(root).filter(function (item) {
                    return item.key !== row.getAttribute('data-key');
                }));
                drawChosen(root);
            } else {
                askRemoval(root, event.target.closest('td'));
            }
        } else if (event.target.closest('.cb-ci-no')) {
            cancelRemoval(event.target.closest('.cb-ci-ask')).focus();
        } else if (event.target.closest('.cb-ci-yes')) {
            var ask = event.target.closest('.cb-ci-ask');
            ask.querySelectorAll('button').forEach(function (choice) {
                choice.disabled = true;
            });
            send(root, {remove: row.getAttribute('data-link')}, function (done) {
                if (!done) {
                    cancelRemoval(ask);
                }
            });
        }
    });

    /** GLPI compte aussi, à côté du titre, les types que le compte n'a pas le droit de voir. */
    function prepareTabs() {
        document.querySelectorAll('[data-cb-contractitems="tab"]').forEach(updateCounter);
    }

    $(function () {
        prepareForms();
        // Le formulaire d'un nouveau contrat est lui aussi le contenu d'un onglet.
        $(document).on('glpi.tab.loaded', function () {
            prepareForms();
            prepareTabs();
        });
    });
})();
