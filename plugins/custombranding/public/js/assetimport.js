/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Page « Importer un parc » (voir inc/assetimport.class.php) : ne propose que les contrats du client
 * choisi (le seul est choisi d'office), et montre qu'un envoi est en cours. Le serveur refait tous
 * les contrôles.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    function bindContracts(entity, contract) {
        var none = contract.options[0];
        var all = Array.prototype.slice.call(contract.options, 1).map(function (option) {
            return { option: option, entities: JSON.parse(option.getAttribute('data-entities')) };
        });

        function refresh(keep) {
            var id = entity.value === '' ? null : Number(entity.value);
            var options = all.filter(function (item) {
                return id !== null && item.entities.indexOf(id) !== -1;
            }).map(function (item) {
                return item.option;
            });
            contract.replaceChildren.apply(contract, [none].concat(options));
            if (keep && options.some(function (option) { return option.value === keep; })) {
                contract.value = keep;
            } else {
                contract.value = options.length === 1 ? options[0].value : none.value;
            }
            contract.disabled = options.length === 0;
        }

        entity.addEventListener('change', function () {
            refresh(null);
        });
        refresh(contract.value === none.value ? null : contract.value);
    }

    function start() {
        var form = document.querySelector('[data-cb-import]');
        if (!form) {
            return;
        }
        var entity = form.querySelector('#cb-import-entity');
        var contract = form.querySelector('#cb-import-contract');
        if (entity && contract) {
            bindContracts(entity, contract);
        }

        form.addEventListener('submit', function (event) {
            var button = event.submitter;
            var text = button ? button.getAttribute('data-cb-wait') : null;
            if (!text) {
                return;
            }
            // Après l'envoi : un bouton désactivé avant ne ferait pas partie du formulaire.
            window.setTimeout(function () {
                button.disabled = true;
                button.textContent = text;
            }, 0);
        });
        // Retour en arrière du navigateur : la page est rendue telle qu'elle était, bouton désactivé.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                window.location.reload();
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
