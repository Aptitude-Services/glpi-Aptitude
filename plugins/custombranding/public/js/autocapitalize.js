/**
 * -------------------------------------------------------------------------
 * Custom Branding – plugin GLPI
 * -------------------------------------------------------------------------
 *
 * Formulaires du catalogue de services (« Signaler un incident »…) : dans une réponse
 * texte (Titre, Description…), la première lettre tapée dans le champ vide passe en
 * majuscule. Seules les questions du formulaire ([data-glpi-form-renderer-question])
 * sont concernées : suivis, tâches et fiches ne sont pas touchés.
 *
 * - Réponse courte (Titre…) : champ <input type="text"> ; les réponses e-mail et nombre
 *   gardent leur saisie. La lettre est corrigée pendant l'événement « input », avant que
 *   GLPI ne le reçoive (écoute en phase de capture).
 * - Réponse longue (Description…) : éditeur TinyMCE, créé au chargement de la page.
 *   Ce script, chargé après la bibliothèque TinyMCE et avant la création des éditeurs,
 *   s'abonne à chaque nouvel éditeur.
 *
 * Le texte collé n'est pas modifié. Sur mobile, le clavier gère lui-même la majuscule
 * (attribut « autocapitalize »).
 *
 * @license   GPLv3+ https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */
(function () {
    'use strict';

    var QUESTION_SELECTOR = '[data-glpi-form-renderer-question]';
    var TEXT_SELECTOR = QUESTION_SELECTOR + ' input[type="text"]:not(.select2-search__field)';

    /**
     * Majuscule d'un caractère tapé, ou null : touche spéciale (« Enter », « Process »…),
     * déjà majuscule, chiffre, ponctuation, ou lettre sans majuscule d'un seul caractère (« ß »).
     */
    function capital(character) {
        if (typeof character !== 'string' || character.length !== 1) {
            return null;
        }
        var upper = character.toLocaleUpperCase('fr-FR');
        return upper !== character && upper.length === 1 ? upper : null;
    }

    function isBlank(text) {
        // \s couvre aussi l'espace insécable ; \u200b : caractère invisible posé par TinyMCE.
        return text.replace(/[\s\u200b]+/g, '') === '';
    }

    // ----- Réponses courtes ------------------------------------------------------------

    function isTextAnswer(element) {
        return !!(element && typeof element.matches === 'function' && element.matches(TEXT_SELECTOR));
    }

    function markTextAnswers() {
        document.querySelectorAll(TEXT_SELECTOR).forEach(function (input) {
            if (!input.hasAttribute('autocapitalize')) {
                input.setAttribute('autocapitalize', 'sentences');
            }
        });
    }

    document.addEventListener('input', function (event) {
        var input = event.target;
        // Une seule lettre tapée au clavier (ni collage, ni composition, ni dictée).
        if (!isTextAnswer(input) || event.isComposing || event.inputType !== 'insertText') {
            return;
        }
        var upper = capital(event.data);
        var end = input.selectionEnd;
        if (upper === null || typeof end !== 'number' || end < 1) {
            return;
        }
        var value = input.value;
        var start = end - 1;
        if (value.charAt(start) !== event.data || !isBlank(value.slice(0, start) + value.slice(end))) {
            return;
        }
        input.value = value.slice(0, start) + upper + value.slice(end);
        input.setSelectionRange(end, end);
    }, true);

    // Questions affichées plus tard : l'attribut est posé à la prise du focus.
    document.addEventListener('focusin', function (event) {
        if (isTextAnswer(event.target) && !event.target.hasAttribute('autocapitalize')) {
            event.target.setAttribute('autocapitalize', 'sentences');
        }
    });

    // ----- Réponses longues (TinyMCE) --------------------------------------------------

    function isFormQuestion(editor) {
        var element = typeof editor.getElement === 'function' ? editor.getElement() : null;
        return !!(element && typeof element.closest === 'function' && element.closest(QUESTION_SELECTOR));
    }

    function onKeyDown(editor, event) {
        if (event.defaultPrevented || event.isComposing || event.ctrlKey || event.metaKey || event.altKey) {
            return;
        }
        var upper = capital(event.key);
        if (upper === null || !isBlank(editor.getContent({ format: 'text' }))) {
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

    function startEditors() {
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

    var editorsStarted = startEditors();
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            markTextAnswers();
            // Page sans éditeur au chargement : nouvelle tentative une fois le document prêt.
            if (!editorsStarted) {
                startEditors();
            }
        });
    } else {
        markTextAnswers();
    }
})();
