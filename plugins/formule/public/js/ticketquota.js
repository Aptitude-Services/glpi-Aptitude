/**
 * Formulaire du portail (/Form/Render/…) : GLPI l'envoie sans recharger la page.
 *
 *  - Ticket refusé (forfait épuisé, hors couverture…) : la raison reste affichée au-dessus du bouton
 *    d'envoi. La bulle de GLPI la donne aussi, mais disparaît après quelques secondes.
 *  - Ticket créé : les messages préparés pendant sa création (dernier ticket du forfait…)
 *    attendraient la page suivante. Ils sont affichés dans la page « Formulaire envoyé ». Si GLPI
 *    ouvre le ticket créé, c'est cette page qui les affiche.
 */
(function () {
    'use strict';

    var SUBMIT = /\/Form\/SubmitAnswers$/;
    var STYLES = {1: 'danger', 2: 'warning'}; // ERROR et WARNING de GLPI

    function alertBox(style) {
        return $('<div class="alert mt-4" role="alert" data-formule-message></div>').addClass('alert-' + style);
    }

    $(document).on('ajaxSend', function (event, xhr, settings) {
        if (SUBMIT.test(settings.url)) {
            $('[data-formule-message]').remove();
        }
    });

    $(document).on('ajaxError', function (event, xhr, settings) {
        var errors = SUBMIT.test(settings.url) && xhr.responseJSON && xhr.responseJSON.errors;
        $.each(errors || [], function (index, text) {
            alertBox('danger').text(text).insertBefore($('[data-glpi-form-renderer-actions]').last());
        });
    });

    $(document).on('ajaxSuccess', function (event, xhr, settings, response) {
        if (!SUBMIT.test(settings.url) || !response || response.redirect_url) {
            return;
        }
        $.getJSON(CFG_GLPI.root_doc + '/ajax/displayMessageAfterRedirect.php', {get_raw: true}).done(function (messages) {
            $.each(messages, function (level, texts) {
                $.each(texts, function (index, text) {
                    // Le texte est du HTML déjà échappé par le serveur, comme dans les bulles de GLPI.
                    alertBox(STYLES[level] || 'info').html(text).appendTo('[data-glpi-form-renderer-success]');
                });
            });
        });
    });
})();
