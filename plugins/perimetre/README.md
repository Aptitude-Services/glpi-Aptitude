# Périmètre client (plugin GLPI)

Adapte le formulaire de création de ticket à chaque client : il ne propose que les
familles d'équipements utilisées chez lui ou couvertes par son contrat.

État : **1.1.0**, testé sur une pile locale (GLPI 12.0.3-dev) : réglage par entité, question
dans le formulaire, ticket créé avec l'équipement rattaché.

## Ce que voit le client

Dans « Signaler un incident » / « Demander un service », la question **Équipement concerné** :

1. des boutons par famille : *Serveur, Pare-feu, Point d'accès, Routeur, Switch, Imprimante,
   Téléphone, Software*…, seulement celles cochées pour son entité **et** dont il a au moins un
   équipement dans GLPI ; s'il n'y en a qu'une, elle est déjà choisie ;
2. la liste de **ses** équipements de cette famille (recherche possible), par leur nom ; le lieu
   n'est ajouté que si deux équipements ont le même nom.

**Matériel réseau** : un bouton par type inscrit sur les fiches (*Configuration > Intitulés > Types
de matériel réseau*), dans l'ordre alphabétique. Un nouveau type est dans l'onglet *Formulaire de
ticket* dès sa création, déjà coché, et le client a le bouton dès qu'une de ses fiches l'utilise ;
rien à changer dans le formulaire. Un type renommé change de nom ici aussi. Les fiches sans type
sont sous *Autre matériel réseau* (*Matériel réseau* si le client n'a aucun type).

**Software** : les applicatifs de GLPI, c'est-à-dire les applications du client à protéger, si
« Associable à un ticket » est à *Oui* sur leur fiche (c'est le cas d'origine).

**Postes de travail** : décochés d'origine ; à cocher dans l'onglet pour les proposer. Un serveur
dont la fiche n'a pas un type d'ordinateur « serveur » compte comme un poste de travail.

Un type ajouté à GLPI (*Configuration > Actifs personnalisés*, ou onglet *Types* d'une entité avec
le plugin custombranding) est une famille de plus, avec son nom et son icône. Il est proposé dès que
le client a un équipement de ce type, même si le réglage du client a été enregistré avant ; pour ne
pas le proposer, le décocher dans l'onglet *Formulaire de ticket*. L'onglet *Types* de
custombranding règle seulement ce que l'Admin client voit dans le menu *Parc*, pas ce formulaire.

L'équipement choisi est rattaché au ticket (section « Éléments »), ce qui permet aussi au plugin
**formule** de retrouver le contrat qui le couvre, et ses ingénieurs responsables.

Un ticket concerne toujours un équipement : il n'y a pas de choix « Autre ». Un client sans aucun
équipement proposé voit un message qui l'invite à contacter son interlocuteur, et ne peut pas
envoyer le formulaire (question obligatoire). Son parc doit donc être dans GLPI.

Pourquoi des familles plutôt que les types GLPI : serveurs, machines virtuelles, postes fixes
et portables sont tous des « Ordinateurs ». Retirer « Ordinateur » retirerait les serveurs.

## Où se règle quoi

| Réglage | Où |
|---|---|
| Familles proposées à un client | *Administration > Entités > (client)*, onglet **Formulaire de ticket** : un interrupteur par famille, avec le nombre d'équipements du client. Un type de matériel réseau créé après l'enregistrement est coché, sauf si le client n'en a aucun de coché. |
| Héritage | Par défaut, une entité suit son entité parente (interrupteur « Même réglage que l'entité parente ») ; l'entité racine sans réglage propose tout, sauf les postes de travail. Les sites d'un client (sous-entités) suivent donc le client. |
| Types d'ordinateur « Serveurs » | *Configuration > Plugins > Périmètre client* (clé à molette). Tant que la liste n'est pas enregistrée, elle est déduite des noms (*Serveur*, *Server*, *Machine virtuelle*…), y compris pour les types créés plus tard par l'inventaire. |
| Rattachement au ticket | Formulaire > onglet *Destinations* > ticket > section *Éléments associés* : « Équipement du client », activé par défaut. |

Le profil garde le dernier mot : une famille dont le type n'est pas dans *Profils > Assistance >
Éléments associables aux tickets, changements et problèmes* n'est pas proposée. Pour **Software**, il faut y cocher
« Applicatif » : GLPI ne le coche dans aucun profil d'origine.

Droits : voir l'onglet = lire les entités ; le modifier = modifier les entités.

## Mise en place dans un formulaire

**Option A, à la main** (formulaire déjà en production) : *Administration > Formulaires >
Signaler un incident*, supprimer la question « Type d'équipement » et les 4 questions
« Équipement », ajouter une question de type *Élément > Équipement du client* nommée
« Équipement concerné » (obligatoire), enregistrer. Rien à régler dans la destination.
Même chose pour « Demander un service ».

**Option B, import** : un export GLPI des formulaires qui contiennent déjà cette question
(*Administration > Formulaires > Importer*). L'import exige le plugin installé et activé.

## Installation / mise à jour sur le serveur

Un nouveau fichier du plugin s'ajoute avec `git add -f` : le dépôt ignore `/plugins/*`.

```bash
# Après « git pull », copier plugins/perimetre dans le dossier marketplace de GLPI, puis :
php bin/console plugin:install --username=glpi perimetre
php bin/console plugin:activate perimetre
php bin/console cache:clear
```

## Limites connues

- Types d'origine de GLPI : ordinateurs, matériel réseau, imprimantes, téléphones et applicatifs.
  Écrans, périphériques, logiciels : à ajouter dans `src/Family.php` si besoin. Les types ajoutés le sont tout seuls.
- La question liste tout le parc du client, quel que soit le réglage « Matériel de l'utilisateur »
  du profil (c'était déjà le cas avec les questions « Équipement » précédentes).
- Un technicien qui remplit le formulaire sur l'entité racine voit le parc de tous les clients
  (le nom de l'entité est alors ajouté à chaque équipement).
- Désinstaller le plugin supprime le réglage des entités ; les questions « Équipement du client »
  des formulaires ne s'afficheraient plus : les retirer avant.
- Un formulaire exporté pendant que le plugin est actif le demande à l'import (GLPI ajoute
  les champs de destination des plugins à l'export).

## Fichiers

| Fichier | Rôle |
|---|---|
| `setup.php` | Onglet d'entité, page de configuration, question et champ de destination |
| `hook.php` | Table `glpi_plugin_perimetre_entityscopes` (une ligne par entité réglée ; une famille décochée y est précédée de « - »), purge |
| `src/Family.php` | Les familles (dont une par type de matériel réseau) et les types ajoutés, types « serveurs », parc d'un client, choix proposés à la session |
| `src/EntityScope.php` | Réglage par entité (héritage) et onglet « Formulaire de ticket » |
| `src/QuestionTypeClientEquipment.php` | Question « Équipement du client » : affichage, contrôle, réponse |
| `src/ClientEquipmentField.php` (+ `Config`) | Destination : rattache l'équipement au ticket |
| `front/entityscope.form.php`, `front/config.form.php` | Enregistrement des deux écrans |
