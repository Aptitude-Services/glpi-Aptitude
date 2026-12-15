/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formulaires du catalogue de services (« Signaler un incident »…) : dans une réponse
 * longue (Description…), la première lettre tapée dans le champ vide passe en majuscule.
 *
 * GLPI 11 / 12 dessinent ces réponses avec l'éditeur TinyMCE, créé au chargement de la
 * page (ou au premier clic). Ce script, chargé après la bibliothèque TinyMCE et avant la
 * création des éditeurs, s'abonne à chaque nouvel éditeur et ne garde que ceux placés dans
 * une question du formulaire ([data-glpi-form-renderer-question]). Les autres éditeurs
 * (suivis, tâches, fiches…) ne sont pas touchés.
 *
 * Sur mobile, le clavier gère lui-même la majuscule (attribut « autocapitalize »).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var QUESTION_SELECTOR = '[data-glpi-form-renderer-question]';

    function isFormQuestion(editor) {
        var element = typeof editor.getElement === 'function' ? editor.getElement() : null;
        return !!(element && typeof element.closest === 'function' && element.closest(QUESTION_SELECTOR));
    }

    function isEmpty(editor) {
        // \s couvre aussi l'espace insécable ; ​ : caractère invisible posé par TinyMCE.
        return editor.getContent({ format: 'text' }).replace(/[\s​]+/g, '') === '';
    }

    function onKeyDown(editor, event) {
        if (event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        var key = event.key;
        // Une seule lettre : ni touche spéciale (« Enter », « Process », « Unidentified »…), ni raccourci.
        if (typeof key !== 'string' || key.length !== 1) {
            return;
        }
        var upper = key.toLocaleUpperCase('fr-FR');
        // Déjà majuscule, chiffre, ponctuation, ou lettre sans majuscule d'un seul caractère (« ß »).
        if (upper === key || upper.length !== 1) {
            return;
        }
        if (!isEmpty(editor)) {
            return;
        }
        event.preventDefault();
        editor.insertContent(upper);
    }

    function attach(editor) {
        if (!editor || editor.custombrandingAutocapitalize || !isFormQuestion(editor)) {
            return;
        }
        editor.custombrandingAutocapitalize = true;
        editor.on('keydown', function (event) {
            onKeyDown(editor, event);
        });
        editor.on('init', function () {
            var body = editor.getBody();
            if (body) {
                body.setAttribute('autocapitalize', 'sentences');
            }
        });
    }

    function start() {
        var tinymce = window.tinymce;
        if (!tinymce || typeof tinymce.on !== 'function') {
            return false;
        }
        tinymce.on('AddEditor', function (event) {
            attach(event.editor);
        });
        // Éditeurs déjà créés (script chargé plus tard que prévu).
        var editors = typeof tinymce.get === 'function' ? tinymce.get() : [];
        if (Array.isArray(editors)) {
            editors.forEach(function (editor) {
                attach(editor);
                if (editor.initialized && editor.getBody()) {
                    editor.getBody().setAttribute('autocapitalize', 'sentences');
                }
            });
        }
        return true;
    }

    // Page sans éditeur au chargement : nouvelle tentative une fois le document prêt.
    if (!start()) {
        document.addEventListener('DOMContentLoaded', start);
    }
})();
