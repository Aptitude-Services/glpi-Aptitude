/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Sélecteur d'entités (menu utilisateur > « Sélectionnez l'entité désirée ») :
 * GLPI nomme chaque entité habilitée par son chemin complet
 * (« Aptitude > HUDSON »). Ce script ne garde que le nom de l'entité (« HUDSON »).
 *
 * Seules les entrées de premier niveau portent un chemin : leurs sous-entités
 * sont déjà affichées par leur seul nom, en retrait.
 *
 * GLPI 11 / 12 chargent l'arborescence par fetch() sur « ajax/entitytreesons.php » ;
 * le script n'intervient sur aucune autre requête.
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    if (typeof window.fetch !== 'function' || typeof window.Response !== 'function') {
        return;
    }

    var SEPARATOR = ' > ';
    var originalFetch = window.fetch;

    function isEntityTreeRequest(input) {
        var url = '';
        if (typeof input === 'string') {
            url = input;
        } else if (input && typeof input.url === 'string') {
            url = input.url;
        }
        return url.indexOf('/ajax/entitytreesons.php') !== -1;
    }

    function shortenLabels(nodes) {
        if (!Array.isArray(nodes)) {
            return nodes;
        }
        nodes.forEach(function (node) {
            if (node && typeof node.label === 'string' && node.label.indexOf(SEPARATOR) !== -1) {
                node.label = node.label.split(SEPARATOR).pop();
            }
        });
        return nodes;
    }

    window.fetch = function (input, init) {
        var request = originalFetch.apply(this, arguments);
        if (!isEntityTreeRequest(input)) {
            return request;
        }

        return request.then(function (response) {
            if (!response.ok) {
                return response;
            }
            return response.clone().json().then(function (data) {
                return new window.Response(JSON.stringify(shortenLabels(data)), {
                    status: response.status,
                    statusText: response.statusText,
                    headers: {'Content-Type': 'application/json'}
                });
            }, function () {
                // Réponse inattendue : rendue telle quelle à GLPI.
                return response;
            });
        });
    };
})();
