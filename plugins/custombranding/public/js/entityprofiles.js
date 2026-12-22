/**
 * Custom Branding - fiche d'un profil ouverte par l'admin d'une entite (GLPI 12).
 *
 * Retire les onglets fermes aux comptes clients et, dans les tableaux de droits, les cases des
 * droits que l'admin n'a pas lui-meme. Affichage seulement : le serveur jette le contenu de ces
 * onglets et controle chaque enregistrement (inc/entityprofiles.class.php).
 */
(function () {
    'use strict';

    /** Cle de l'onglet (« Profile$3 »), lue dans l'adresse de son contenu. */
    function tabKey(link) {
        if (link.getAttribute('data-show-all-tabs') === 'true') {
            return ''; // « Tous » : son adresse est celle de la page.
        }
        const sources = [link.getAttribute('data-glpi-ajax-content'), link.getAttribute('href')];
        for (const source of sources) {
            try {
                const params = new URL(source || '', window.location.href).searchParams;
                const key = params.get('_glpi_tab') || params.getAll('forcetab').pop();
                if (key) {
                    return key;
                }
            } catch (e) {
                // Adresse illisible : source suivante.
            }
        }
        return '';
    }

    function hideTabs() {
        const bar = document.getElementById('tabspanel');
        if (bar === null) {
            return;
        }
        const links = Array.from(bar.querySelectorAll('a[data-bs-toggle="tab"]'));
        const keys = links.map(tabKey);
        // « Configuration » (interface standard, la seule a avoir dix onglets) ou « Accueil » du
        // portail (interface simplifiee) : memes onglets que closedTabNumber() cote serveur.
        const closedTab = keys.includes('Profile$10') ? 'Profile$8' : 'Profile$4';
        const select = document.getElementById('tabspanel-select');
        let activeHidden = false;
        let firstVisible = null;

        links.forEach(function (link, index) {
            const key = keys[index];
            if (key.startsWith('Profile$') && key !== closedTab) {
                firstVisible = firstVisible || link;
                return;
            }
            (link.closest('.nav-item') || link).classList.add('d-none');
            if (select && select.options[index]) {
                select.options[index].hidden = true;
                select.options[index].disabled = true;
            }
            activeHidden = activeHidden || link.classList.contains('active');
        });

        if (activeHidden && firstVisible && window.bootstrap && window.bootstrap.Tab) {
            window.bootstrap.Tab.getOrCreateInstance(firstVisible).show();
        }
    }

    function limitRights(grantable) {
        const tables = new Set();
        document.querySelectorAll('form[action$="/front/profile.form.php"] td input[type="checkbox"][name]').forEach(function (box) {
            const match = /^_(.+)\[(\d+)_\d+\]$/.exec(box.name);
            if (match === null || !Object.prototype.hasOwnProperty.call(grantable, match[1])) {
                return;
            }
            tables.add(box.closest('table'));
            const right = Number(match[2]);
            if ((right & grantable[match[1]]) !== right) {
                box.closest('td').replaceChildren();
            }
        });

        tables.forEach(function (table) {
            let left = 0;
            let heading = null;
            table.querySelectorAll('tbody tr').forEach(function (row) {
                if (row.cells.length === 1) {
                    // Titre d'un groupe de droits : garde seulement s'il lui reste une ligne.
                    if (heading) {
                        heading.remove();
                    }
                    heading = row;
                } else if (row.querySelector('input[type="checkbox"][name]') === null) {
                    row.remove();
                } else {
                    heading = null;
                    left++;
                }
            });
            if (heading) {
                heading.remove();
            }
            if (left === 0) {
                (table.closest('.table-responsive') || table).remove();
            }
        });
    }

    /** Appelee par chaque onglet a son affichage, avec les droits que l'admin peut donner. */
    window.customBrandingProfileRights = limitRights;

    // GLPI ouvre l'onglet initial au chargement complet du document : passer apres lui.
    document.addEventListener('DOMContentLoaded', function () {
        setTimeout(hideTabs, 0);
    });
}());
