/*
 * Formule – pages des SLA GLPI (front/slm.php et front/slm.form.php), chargé sur elles seulement.
 *
 * Fiche :
 *  - onglets à l'horizontale (GLPI les met à la verticale sur les fiches) ;
 *  - « Objectifs SLA » en premier, puis « Historique » ;
 *  - onglets natifs « Niveau de service », « SLA », « OLA » et « Tous » masqués :
 *    tout se règle dans « Objectifs SLA ». Rien n'est masqué sur le formulaire de création.
 * Liste :
 *  - colonne « Couverture » (GLPI l'intitule « Plugins - Couverture »).
 */
(function () {
    'use strict';

    const OWN_TAB = 'GlpiPlugin\\Formule\\SlaObjective$1';
    const COVERAGE_OPTION = '31501';
    const COVERAGE_LABEL = 'Couverture';
    const isHidden = (link) => {
        if (link.hasAttribute('data-show-all-tabs')) {
            return true;
        }
        const url = link.getAttribute('data-glpi-ajax-content');
        if (!url) {
            return false;
        }
        const tab = new URL(url, window.location.origin).searchParams.get('_glpi_tab') || '';
        return tab === 'SLM$main' || tab.startsWith('SLA$') || tab.startsWith('OLA$');
    };

    const apply = () => {
        const list = document.getElementById('tabspanel');
        if (!list) {
            return;
        }
        const links = Array.from(list.querySelectorAll(':scope > li > a.nav-link'));
        const own = links.find((link) => {
            const url = link.getAttribute('data-glpi-ajax-content') || '';
            return new URL(url, window.location.origin).searchParams.get('_glpi_tab') === OWN_TAB;
        });
        if (!own) {
            return; // création d'un SLA : formulaire natif seulement
        }

        // « Objectifs SLA » en premier. La liste déroulante des petits écrans désigne les
        // onglets par leur rang : ses options suivent le même ordre.
        const select = document.getElementById('tabspanel-select');
        const options = links.map((link, index) => (select ? select.querySelector('option[value="' + index + '"]') : null));
        const ownIndex = links.indexOf(own);
        list.prepend(own.parentElement);
        links.splice(ownIndex, 1);
        links.unshift(own);
        const ownOption = options.splice(ownIndex, 1)[0];
        options.unshift(ownOption);
        options.forEach((option, index) => {
            if (option) {
                option.value = String(index);
                select.appendChild(option);
            }
        });

        // Onglets masqués, aussi dans la liste déroulante.
        links.forEach((link, index) => {
            if (!isHidden(link)) {
                return;
            }
            link.parentElement.hidden = true;
            if (options[index]) {
                options[index].hidden = true;
            }
        });

        // Onglets à l'horizontale (mêmes classes que GLPI pour une fiche horizontale).
        const container = list.closest('.card-tabs');
        if (container && container.classList.contains('vertical')) {
            container.classList.remove('vertical', 'flex-md-row');
            container.classList.add('horizontal');
            list.classList.remove('flex-md-column', 'd-md-block');
            list.classList.add('d-md-flex');
            list.style.minWidth = '';
            list.querySelectorAll(':scope > li').forEach((item) => item.classList.remove('ms-0'));
            links.forEach((link) => link.classList.remove('pe-1'));
            const content = container.querySelector(':scope > .tab-content');
            if (content) {
                content.classList.remove('border-start-0');
            }
        }
    };

    // Liste des SLA : chargée par AJAX, l'en-tête est renommé à chaque affichage.
    const renameCoverageHeader = () => {
        document.querySelectorAll('th[data-searchopt-id="' + COVERAGE_OPTION + '"]').forEach((th) => {
            const text = Array.from(th.childNodes).find((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim() !== '');
            if (text && text.textContent.trim() !== COVERAGE_LABEL) {
                text.textContent = ' ' + COVERAGE_LABEL + ' ';
            }
        });
    };

    const start = () => {
        if (window.location.pathname.endsWith('/front/slm.form.php')) {
            apply();
            return;
        }
        renameCoverageHeader();
        new MutationObserver(renameCoverageHeader).observe(document.body, {childList: true, subtree: true});
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();
