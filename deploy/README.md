# Installer GLPI et les plugins

`install-glpi.sh` installe GLPI (image Docker officielle) et les plugins de ce dépôt sur un
serveur Linux. Prérequis : Docker avec Docker Compose v2.

| Besoin | Commande |
|---|---|
| Nouvelle installation, réglages d'origine | `sudo ./deploy/install-glpi.sh` |
| Mettre à jour les plugins (après `git pull`) | `sudo ./deploy/install-glpi.sh --plugins-only` |
| Créer un modèle à partir d'un GLPI réglé | `sudo ./deploy/install-glpi.sh --create-model /root/modele.tar.gz` |
| Installer chez un client avec ce modèle | `sudo ./deploy/install-glpi.sh --model /root/modele.tar.gz` |

`--help` donne toutes les options (dossier, port, adresse, glpiinventory…).

## Le modèle

Un modèle contient les réglages d'une installation et le code de ses plugins, sans aucune donnée
de client. Le créer ne fait que lire GLPI : on peut le lancer sur un serveur en service.

**Repris** : profils et droits, formulaires et tuiles du portail, règles, SLA et calendriers, listes
de choix, gabarits, notifications, tableaux de bord, colonnes des listes, réglages généraux, réglages
et images des plugins, formules et critères.

**Jamais repris** : tickets, contrats, matériels, utilisateurs, groupes, lieux, entités clientes et tout
ce qui leur appartient, mots de passe, annuaires, SMTP, proxy, adresses, clés d'API, base de connaissances.

Seules les lignes de l'entité racine sont lues. Un réglage qui vise une personne, un groupe ou une
entité est laissé ou vidé, et le script l'écrit dans son bilan : lire ce bilan, il dit quoi refaire.

Si le nom d'une entité cliente apparaît dans un réglage (titre d'une règle, texte d'un formulaire…), le
modèle n'est pas créé et le script indique où. Corriger le réglage, ou ajouter `--force`. Ce contrôle ne
connaît que les noms d'entités : relire soi-même les textes libres et les images.

## Chez un nouveau client

1. Copier sur le serveur du client le modèle et ce dépôt (ou seulement le dossier `deploy/`).
2. `sudo ./deploy/install-glpi.sh --model /root/modele.tar.gz --url https://adresse-du-client`
3. Changer les mots de passe des comptes `glpi`, `tech`, `normal` et `post-only`.
4. Régler ce qui est propre au client : nom de l'entité racine, logos et couleurs, texte de la page de
   connexion, notifications et SMTP. Puis créer utilisateurs, groupes, lieux et contrats.

La version de GLPI installée est celle du modèle. Un modèle ne s'installe que sur un GLPI neuf : il
remplace les réglages. En cas d'erreur pendant l'import, rien n'est repris.

Ensuite, on ne réinstalle plus jamais le modèle chez ce client. Les nouveautés passent par les plugins :
`git pull`, puis `--plugins-only`.

## Essayer un modèle avant de le livrer

Sur le même serveur, à côté de l'installation existante :

```bash
sudo ./deploy/install-glpi.sh --model /root/modele.tar.gz --dir /opt/glpi-essai --project glpi-essai
```

Pour supprimer l'essai, avec sa base et ses fichiers :

```bash
cd /opt/glpi-essai && sudo docker compose down -v && cd / && sudo rm -r /opt/glpi-essai
```

Un modèle contient toute la configuration : le garder hors du dépôt (`deploy/.gitignore` écarte les `.tar.gz`).
