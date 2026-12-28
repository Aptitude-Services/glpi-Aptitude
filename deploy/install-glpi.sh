#!/usr/bin/env bash
#
# Installation rapide de GLPI (image Docker officielle) et des plugins Aptitude
# (custombranding, rapport, formule, advanceddashboard, perimetre).
#
#   sudo ./deploy/install-glpi.sh                          installation complète, réglages d'origine
#   sudo ./deploy/install-glpi.sh --plugins-only           mise à jour des plugins (après un git pull)
#   sudo ./deploy/install-glpi.sh --create-model FICHIER   crée un modèle : les réglages, sans donnée de client
#   sudo ./deploy/install-glpi.sh --model FICHIER          installation complète avec les réglages du modèle
#
# Mode d'emploi : deploy/README.md

set -euo pipefail

# --- Réglages par défaut (modifiables par options) -----------------------------
INSTALL_DIR="/opt/glpi"
PROJECT="glpi"
PORT=""
GLPI_URL=""
# 12.0 = dernière version corrective de GLPI 12.0. Pas « latest » : les plugins s'arrêtent à la 12.0.99.
DEFAULT_GLPI_IMAGE="glpi/glpi:12.0"
GLPI_IMAGE=""
DB_IMAGE="mariadb:11"
ADMIN_USER="glpi"
PLUGINS_ONLY=0
MODEL=""
NEW_MODEL=""
FORCE=0
WITH_INVENTORY=0
INVENTORY_VERSION="1.7.0"
WAIT_SECONDS=900

PLUGINS=(custombranding rapport formule advanceddashboard perimetre)
PORT_CANDIDATES=(8080 8081 8082 8083 8084 8085 8086 8087 8090 8091 8092 9080 9081 9082)

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

PLUGIN_SOURCE="$REPO_DIR/plugins"

COMPOSE_FILE=""
MARKETPLACE=""
STAGING=""
MODEL_DIR=""   # modèle décompressé
WORK_DIR=""    # échange avec le conteneur, dans storage/glpi

cleanup() {
    [[ -z $MODEL_DIR ]] || rm -rf "$MODEL_DIR"
    [[ -z $WORK_DIR ]] || rm -rf "$WORK_DIR"
}
trap cleanup EXIT

# --- Affichage -----------------------------------------------------------------
if [[ -t 1 ]]; then
    C_STEP=$'\e[1;34m'; C_OK=$'\e[32m'; C_WARN=$'\e[33m'; C_ERR=$'\e[1;31m'; C_OFF=$'\e[0m'
else
    C_STEP=""; C_OK=""; C_WARN=""; C_ERR=""; C_OFF=""
fi

step() { printf '\n%s==> %s%s\n' "$C_STEP" "$*" "$C_OFF"; }
ok()   { printf '%s  [ok]%s %s\n' "$C_OK" "$C_OFF" "$*"; }
warn() { printf '%s  [!]%s %s\n' "$C_WARN" "$C_OFF" "$*" >&2; }
die()  { printf '\n%sERREUR :%s %s\n' "$C_ERR" "$C_OFF" "$*" >&2; exit 1; }

usage() {
    cat <<EOF
Usage : sudo $0 [options]

Installe GLPI avec l'image Docker officielle, puis les plugins Aptitude
(${PLUGINS[*]}).

Options :
  --create-model FICHIER
                      crée un modèle (.tar.gz) à partir de l'installation de --dir : réglages, profils,
                      formulaires, règles, images et plugins. Ni ticket, ni client, ni compte, ni mot de passe.
  --model FICHIER     nouvelle installation avec les réglages et les plugins de ce modèle
  --force             crée le modèle même si un nom de client apparaît dans un réglage
  --dir DOSSIER       dossier d'installation (défaut : $INSTALL_DIR)
  --project NOM       nom du projet Docker, pour une deuxième installation sur le même serveur (défaut : $PROJECT)
  --port PORT         port HTTP du serveur (défaut : premier port libre à partir de 8080)
  --url URL           adresse de GLPI utilisée dans les mails (défaut : http://<IP du serveur>:<port>)
  --glpi-image IMAGE  image GLPI (défaut : $DEFAULT_GLPI_IMAGE, ou la version du modèle)
  --admin COMPTE      compte administrateur GLPI qui installe les plugins (défaut : $ADMIN_USER)
  --with-inventory    installe aussi le plugin glpiinventory $INVENTORY_VERSION
  --plugins-only      met seulement à jour les plugins d'une installation existante
  -h, --help          affiche cette aide
EOF
}

parse_args() {
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --create-model)   NEW_MODEL="${2:?--create-model attend un fichier}"; shift 2 ;;
            --model)          MODEL="${2:?--model attend un fichier}"; shift 2 ;;
            --force)          FORCE=1; shift ;;
            --dir)            INSTALL_DIR="${2:?--dir attend un dossier}"; shift 2 ;;
            --project)        PROJECT="${2:?--project attend un nom}"; shift 2 ;;
            --port)           PORT="${2:?--port attend un numéro}"; shift 2 ;;
            --url)            GLPI_URL="${2:?--url attend une adresse}"; shift 2 ;;
            --glpi-image)     GLPI_IMAGE="${2:?--glpi-image attend une image}"; shift 2 ;;
            --admin)          ADMIN_USER="${2:?--admin attend un identifiant}"; shift 2 ;;
            --with-inventory) WITH_INVENTORY=1; shift ;;
            --plugins-only)   PLUGINS_ONLY=1; shift ;;
            -h|--help)        usage; exit 0 ;;
            *)                usage >&2; die "option inconnue : $1" ;;
        esac
    done

    INSTALL_DIR="${INSTALL_DIR%/}"
    [[ $INSTALL_DIR == /* ]] || die "--dir doit être un chemin absolu (ex. /opt/glpi)"
    [[ $PROJECT =~ ^[a-z0-9][a-z0-9_-]*$ ]] || die "--project : lettres minuscules, chiffres, - et _ seulement"
    if (( PLUGINS_ONLY )) && [[ -n $MODEL$NEW_MODEL ]] || [[ -n $MODEL && -n $NEW_MODEL ]]; then
        die "--plugins-only, --model et --create-model ne vont pas ensemble"
    fi
    if [[ -n $PORT ]] && ! [[ $PORT =~ ^[0-9]+$ && $PORT -ge 1 && $PORT -le 65535 ]]; then
        die "port invalide : $PORT"
    fi
    if [[ -n $GLPI_URL && $GLPI_URL != http://* && $GLPI_URL != https://* ]]; then
        die "--url doit commencer par http:// ou https://"
    fi
}

# --- Vérifications -------------------------------------------------------------
check_prereqs() {
    step "Vérification des prérequis"
    [[ $(id -u) -eq 0 ]] || die "lance le script avec sudo : sudo $0"

    local cmd
    for cmd in docker curl openssl ss ip tar stat; do
        command -v "$cmd" >/dev/null 2>&1 || die "commande « $cmd » introuvable"
    done
    docker info >/dev/null 2>&1 || die "Docker ne répond pas (sudo systemctl start docker)"
    docker compose version >/dev/null 2>&1 || die "Docker Compose v2 est requis (paquet docker-compose-plugin)"
    if (( WITH_INVENTORY )); then
        command -v bzip2 >/dev/null 2>&1 || die "bzip2 est requis pour glpiinventory : sudo apt install -y bzip2"
    fi

    if [[ -n $MODEL$NEW_MODEL ]]; then
        [[ -f "$SCRIPT_DIR/modele.php" ]] || die "fichier $SCRIPT_DIR/modele.php introuvable : il accompagne ce script"
    fi
    if [[ -n $NEW_MODEL ]]; then
        ok "Docker et Docker Compose sont présents"
        return 0
    fi

    local p
    for p in "${PLUGINS[@]}"; do
        [[ -f "$PLUGIN_SOURCE/$p/setup.php" ]] \
            || die "plugin « $p » absent de $PLUGIN_SOURCE : le dépôt est-il sur la branche 12.0/bugfixes ? (git checkout 12.0/bugfixes)"
    done
    ok "Docker, Docker Compose et les plugins sont présents"
}

# Un port est occupé s'il est écouté sur le serveur ou publié par un conteneur.
port_in_use() {
    local port=$1 listening published
    listening=$(ss -tln | awk 'NR > 1 { print $4 }')
    if grep -Eq ":${port}\$" <<<"$listening"; then
        return 0
    fi
    published=$(docker ps --format '{{.Ports}}')
    grep -Eq ":${port}->" <<<"$published"
}

choose_port() {
    if [[ -n $PORT ]]; then
        if port_in_use "$PORT"; then
            die "le port $PORT est déjà utilisé (voir : sudo ss -tlnp)"
        fi
        return 0
    fi
    local p
    for p in "${PORT_CANDIDATES[@]}"; do
        if ! port_in_use "$p"; then
            PORT=$p
            return 0
        fi
    done
    die "aucun port libre parmi ${PORT_CANDIDATES[*]} : choisis-en un avec --port"
}

server_ip() {
    local addr=""
    addr=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{ for (i = 1; i < NF; i++) if ($i == "src") { print $(i + 1); exit } }') || true
    if [[ -z $addr ]]; then
        addr=$(hostname -I 2>/dev/null | awk '{ print $1 }') || true
    fi
    printf '%s' "${addr:-127.0.0.1}"
}

find_compose_file() {
    local f
    for f in docker-compose.yml docker-compose.yaml compose.yaml compose.yml; do
        if [[ -f "$INSTALL_DIR/$f" ]]; then
            COMPOSE_FILE="$INSTALL_DIR/$f"
            return 0
        fi
    done
    return 1
}

compose()      { docker compose -f "$COMPOSE_FILE" "$@"; }
glpi_console() { compose exec -T -u www-data -w /var/www/glpi glpi php bin/console -n "$@"; }

# Requête SQL dans le conteneur de la base (identifiants lus dans ses variables d'environnement).
db_query() {
    compose exec -T db sh -c \
        'exec mariadb -N -B -u"${MARIADB_USER:-$MYSQL_USER}" -p"${MARIADB_PASSWORD:-$MYSQL_PASSWORD}" "${MARIADB_DATABASE:-$MYSQL_DATABASE}" -e "$1"' \
        sh "$1"
}

plugin_version() {
    local line re="define\('PLUGIN_[A-Z_]+_VERSION', *'([^']+)'\)"
    while IFS= read -r line; do
        if [[ $line =~ $re ]]; then
            printf '%s' "${BASH_REMATCH[1]}"
            return 0
        fi
    done <"$1/setup.php"
    printf '?'
}

# --- Installation de GLPI --------------------------------------------------------
install_glpi() {
    step "Préparation de $INSTALL_DIR"
    if find_compose_file; then
        die "GLPI est déjà installé dans $INSTALL_DIR. Pour mettre à jour les plugins : sudo $0 --plugins-only"
    fi
    if [[ -n $(ls -A "$INSTALL_DIR/storage/glpi" 2>/dev/null) ]]; then
        die "$INSTALL_DIR/storage/glpi contient déjà des données : choisis un autre dossier avec --dir"
    fi

    # Le projet Docker ne doit pas déjà exister ailleurs.
    local other
    other=$(docker ps -a --filter "label=com.docker.compose.project=$PROJECT" \
        --format '{{.Label "com.docker.compose.project.working_dir"}}' | sort -u)
    if [[ -n $other ]]; then
        die "un projet Docker « $PROJECT » existe déjà dans : $other. Pour une deuxième installation : --project et --dir"
    fi
    if docker volume inspect "${PROJECT}_db_data" >/dev/null 2>&1; then
        die "le volume Docker ${PROJECT}_db_data (base d'une ancienne installation) existe encore. S'il ne sert plus : docker volume rm ${PROJECT}_db_data"
    fi

    choose_port
    ok "port HTTP : $PORT"

    step "Téléchargement des images Docker"
    docker pull "$GLPI_IMAGE"
    docker pull "$DB_IMAGE"

    local uid gid
    uid=$(docker run --rm --entrypoint id "$GLPI_IMAGE" -u)
    gid=$(docker run --rm --entrypoint id "$GLPI_IMAGE" -g)
    [[ $uid =~ ^[0-9]+$ && $gid =~ ^[0-9]+$ ]] || die "impossible de lire l'utilisateur de l'image $GLPI_IMAGE"

    step "Création des fichiers"
    mkdir -p "$INSTALL_DIR/storage/glpi"
    chown "$uid:$gid" "$INSTALL_DIR/storage/glpi"
    ok "données de GLPI : $INSTALL_DIR/storage/glpi (propriétaire $uid:$gid)"

    COMPOSE_FILE="$INSTALL_DIR/docker-compose.yml"
    cat >"$COMPOSE_FILE" <<EOF
name: $PROJECT

services:
  glpi:
    image: "$GLPI_IMAGE"
    restart: "unless-stopped"
    volumes:
      - "./storage/glpi:/var/glpi"
    env_file: .env
    depends_on:
      db:
        condition: service_healthy
    ports:
      - "$PORT:80"

  db:
    image: "$DB_IMAGE"
    restart: "unless-stopped"
    volumes:
      - "db_data:/var/lib/mysql"
    environment:
      MARIADB_RANDOM_ROOT_PASSWORD: "yes"
      MARIADB_DATABASE: \${GLPI_DB_NAME}
      MARIADB_USER: \${GLPI_DB_USER}
      MARIADB_PASSWORD: \${GLPI_DB_PASSWORD}
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 10s
      retries: 10

volumes:
  db_data:
EOF
    ok "$COMPOSE_FILE"

    (
        umask 077
        printf 'GLPI_DB_HOST=db\nGLPI_DB_PORT=3306\nGLPI_DB_NAME=glpi\nGLPI_DB_USER=glpi\nGLPI_DB_PASSWORD=%s\n' \
            "$(openssl rand -hex 24)" >"$INSTALL_DIR/.env"
    )
    ok "$INSTALL_DIR/.env (mot de passe de la base généré, lisible par root seulement)"

    compose config --quiet || die "fichier $COMPOSE_FILE invalide"

    step "Démarrage de GLPI (création de la base : quelques minutes)"
    compose up -d
    wait_for_glpi
}

wait_for_glpi() {
    local url="http://127.0.0.1:$PORT/" page elapsed=0
    printf '  attente de la page de connexion '
    while (( elapsed < WAIT_SECONDS )); do
        page=$(curl -fsSL --noproxy '*' --max-time 10 "$url" 2>/dev/null) || page=""
        if [[ $page == *login_name* ]]; then
            printf '\n'
            ok "GLPI répond sur le port $PORT"
            return 0
        fi
        printf '.'
        sleep 5
        elapsed=$((elapsed + 5))
    done
    printf '\n'
    compose logs --tail 40 glpi >&2 || true
    die "GLPI ne répond pas après $((WAIT_SECONDS / 60)) minutes. Suivre : cd $INSTALL_DIR && docker compose logs -f glpi"
}

# --- Plugins --------------------------------------------------------------------
deploy_plugins() {
    MARKETPLACE="$INSTALL_DIR/storage/glpi/marketplace"
    STAGING="$INSTALL_DIR/storage/glpi/.aptitude-staging"
    [[ -d $MARKETPLACE ]] || die "dossier $MARKETPLACE introuvable : GLPI a-t-il fini son premier démarrage ?"

    local owner p
    owner=$(stat -c '%u:%g' "$MARKETPLACE")

    step "Préparation des plugins"
    rm -rf "$STAGING"
    mkdir -p "$STAGING"
    for p in "${PLUGINS[@]}"; do
        cp -r "$PLUGIN_SOURCE/$p" "$STAGING/$p"
        ok "$p $(plugin_version "$STAGING/$p")"
    done
    chown -R "$owner" "$STAGING"

    # Contrôle de syntaxe avant de toucher aux plugins en place.
    step "Vérification de la syntaxe PHP"
    local errors
    for p in "${PLUGINS[@]}"; do
        errors=$(compose exec -T glpi sh -c \
            'find "/var/glpi/.aptitude-staging/$1" -name "*.php" -exec php -l {} \; 2>&1' sh "$p" \
            | grep -v '^No syntax errors detected' || true)
        if [[ -n $errors ]]; then
            printf '%s\n' "$errors" >&2
            rm -rf "$STAGING"
            die "erreur dans le plugin $p : aucun plugin n'a été modifié"
        fi
        ok "$p"
    done

    step "Copie des plugins dans GLPI"
    for p in "${PLUGINS[@]}"; do
        swap_plugin "$p"
    done
    rm -rf "$STAGING"

    step "Installation et activation dans GLPI"
    for p in "${PLUGINS[@]}"; do
        activate_plugin "$p"
    done
}

# Après l'import d'un modèle, qui remplace les règles et les droits.
deploy_inventory() {
    step "Plugin glpiinventory"
    mkdir -p "$STAGING"
    fetch_inventory
    if [[ -d "$STAGING/glpiinventory" ]]; then
        chown -R "$(stat -c '%u:%g' "$MARKETPLACE")" "$STAGING/glpiinventory"
        swap_plugin glpiinventory
    fi
    rm -rf "$STAGING"
    activate_plugin glpiinventory
}

# Remplacement par renommage : l'ancien dossier disparaît d'un coup (fichiers supprimés compris).
swap_plugin() {
    local p=$1
    if [[ -e "$MARKETPLACE/$p" ]]; then
        mv "$MARKETPLACE/$p" "$STAGING/$p.old"
    fi
    mv "$STAGING/$p" "$MARKETPLACE/$p"
    rm -rf "$STAGING/$p.old"
    ok "$MARKETPLACE/$p"
}

fetch_inventory() {
    if [[ -d "$MARKETPLACE/glpiinventory" ]]; then
        ok "glpiinventory déjà présent : conservé"
        return 0
    fi
    local url="https://github.com/glpi-project/glpi-inventory-plugin/releases/download/${INVENTORY_VERSION}/glpi-glpiinventory-${INVENTORY_VERSION}.tar.bz2"
    curl -fsSL --retry 3 -o "$STAGING/glpiinventory.tar.bz2" "$url" || die "téléchargement impossible : $url"
    tar -xjf "$STAGING/glpiinventory.tar.bz2" -C "$STAGING"
    rm -f "$STAGING/glpiinventory.tar.bz2"
    [[ -f "$STAGING/glpiinventory/setup.php" ]] || die "contenu inattendu dans l'archive glpiinventory $INVENTORY_VERSION"
    ok "glpiinventory $INVENTORY_VERSION téléchargé"
}

# plugin:install fait aussi la mise à jour quand la version change ; les deux commandes
# échouent si c'est déjà fait. On juge donc sur l'état final en base (1 = activé).
activate_plugin() {
    local p=$1 out state
    out=$(glpi_console plugin:install --username="$ADMIN_USER" "$p" 2>&1) || true
    out+=$'\n'$(glpi_console plugin:activate "$p" 2>&1) || true
    state=$(db_query "SELECT state FROM glpi_plugins WHERE directory = '$p'" 2>/dev/null) || state=""
    state=${state//[[:space:]]/}
    if [[ $state == 1 ]]; then
        ok "$p activé"
        return 0
    fi
    printf '%s\n' "$out" >&2
    die "le plugin $p n'est pas activé (état en base : ${state:-inconnu})"
}

# --- Modèle ----------------------------------------------------------------------
# modele.php tourne dans le conteneur, avec l'utilisateur du serveur web.
prepare_work() {
    WORK_DIR="$INSTALL_DIR/storage/glpi/.modele-$$"
    mkdir -m 700 "$WORK_DIR"
    cp "$SCRIPT_DIR/modele.php" "$WORK_DIR/"
}

run_model() {
    local action=$1 folder=$2
    shift 2
    chown -R "$(stat -c '%u:%g' "$INSTALL_DIR/storage/glpi")" "$WORK_DIR"
    compose exec -T -u www-data -w /var/www/glpi glpi \
        php "/var/glpi/${WORK_DIR##*/}/modele.php" "$action" "/var/glpi/${WORK_DIR##*/}/$folder" "$@"
}

create_model() {
    step "Création du modèle à partir de $INSTALL_DIR"
    [[ ! -e $NEW_MODEL ]] || die "$NEW_MODEL existe déjà : choisis un autre nom"
    [[ -d $(dirname "$NEW_MODEL") ]] || die "dossier $(dirname "$NEW_MODEL") introuvable"

    prepare_work
    mkdir "$WORK_DIR/contenu"
    local options=()
    if (( FORCE )); then
        options+=(--force)
    fi
    run_model export contenu "$(IFS=,; printf '%s' "${PLUGINS[*]}")" "${options[@]}" \
        || die "modèle non créé (rien n'a été modifié dans GLPI)"

    ( umask 077; tar -czf "$NEW_MODEL" --owner=0 --group=0 -C "$WORK_DIR/contenu" . ) \
        || { rm -f "$NEW_MODEL"; die "écriture de $NEW_MODEL impossible"; }

    cat <<EOF

${C_OK}Modèle créé : $NEW_MODEL${C_OFF} ($(du -h "$NEW_MODEL" | cut -f1))

  Copie sur le serveur du client ce fichier et le dossier deploy/, puis :
    sudo ./deploy/install-glpi.sh --model $(basename "$NEW_MODEL")
EOF
}

# Lu avant toute installation : version de GLPI et plugins du modèle.
open_model() {
    step "Lecture du modèle"
    [[ -f $MODEL ]] || die "modèle $MODEL introuvable"
    local names version p
    names=$(tar -tzf "$MODEL" 2>/dev/null) || die "$MODEL n'est pas un modèle lisible (.tar.gz)"
    if grep -Eq '^/|(^|/)\.\.(/|$)' <<<"$names"; then
        die "$MODEL contient des chemins interdits"
    fi
    MODEL_DIR=$(mktemp -d)
    tar -xzf "$MODEL" --no-same-owner -C "$MODEL_DIR"
    if [[ -n $(find "$MODEL_DIR" ! -type f ! -type d -print -quit) ]]; then
        die "$MODEL contient autre chose que des fichiers et des dossiers"
    fi
    [[ -f "$MODEL_DIR/MANIFESTE" && -f "$MODEL_DIR/donnees.json" ]] || die "$MODEL n'est pas un modèle créé par ce script"

    version=$(sed -n 's/^glpi=//p' "$MODEL_DIR/MANIFESTE")
    [[ $version =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "version de GLPI du modèle inattendue : ${version:-absente}"
    GLPI_IMAGE="${GLPI_IMAGE:-glpi/glpi:$version}"

    PLUGINS=()
    while read -r p _; do
        [[ $p =~ ^[a-z0-9]+$ ]] || die "nom de plugin inattendu dans le modèle : $p"
        PLUGINS+=("$p")
    done < <(sed -n 's/^plugin=//p' "$MODEL_DIR/MANIFESTE")
    (( ${#PLUGINS[@]} )) || die "le modèle ne contient aucun plugin"
    PLUGIN_SOURCE="$MODEL_DIR/plugins"
    ok "GLPI $version, plugins : ${PLUGINS[*]}"
}

import_model() {
    step "Réglages du modèle"
    prepare_work
    mkdir "$WORK_DIR/contenu"
    cp -r "$MODEL_DIR/MANIFESTE" "$MODEL_DIR/donnees.json" "$WORK_DIR/contenu/"
    if [[ -d "$MODEL_DIR/fichiers" ]]; then
        cp -r "$MODEL_DIR/fichiers" "$WORK_DIR/contenu/"
    fi
    run_model import contenu \
        || die "GLPI est installé dans $INSTALL_DIR, mais sans les réglages du modèle (rien n'a été repris)"
    ok "réglages, profils, formulaires, règles et images en place"
}

# --- Fin ------------------------------------------------------------------------
finish_config() {
    step "Réglages finaux"
    if [[ -n $GLPI_URL ]]; then
        if glpi_console config:set url_base "$GLPI_URL" >/dev/null 2>&1; then
            ok "adresse de GLPI : $GLPI_URL"
        else
            warn "adresse non enregistrée : la régler dans Configuration > Générale"
        fi
    fi
    if glpi_console cache:clear >/dev/null 2>&1; then
        ok "cache de GLPI vidé"
    else
        warn "cache non vidé : docker compose exec glpi php bin/console cache:clear"
    fi
}

summary_next() {
    if [[ -n $MODEL ]]; then
        cat <<EOF
  - Administration > Entités > entité racine : nom, adresse et e-mails de ce client.
  - Configuration > Plugins > Custom Branding (clé à molette) : logos, couleurs et texte de connexion.
  - Configuration > Notifications : les activer, puis régler les courriels (SMTP).
  - Utilisateurs, groupes, lieux et contrats : à créer, le modèle n'en contient aucun.
EOF
    else
        cat <<EOF
  - Configuration > Plugins > Custom Branding (clé à molette) : logos et couleurs.
    La nouvelle page de connexion apparaît dès que le « Logo de la page de connexion » est déposé.
  - Configuration > Notifications : courriels (SMTP).
  - Administration > Profils : droits des menus Rapports et Formules pour les techniciens.
EOF
    fi
}

summary_install() {
    cat <<EOF

${C_OK}GLPI est installé.${C_OFF}

  Adresse   : $GLPI_URL
  Comptes   : glpi/glpi (super-admin), tech/tech, normal/normal, post-only/postonly
              -> change ces mots de passe tout de suite (Administration > Utilisateurs)
  Dossier   : $INSTALL_DIR (docker-compose.yml, .env, storage/)
  Plugins   : ${PLUGINS[*]}$( (( WITH_INVENTORY )) && printf ' glpiinventory')

  Ensuite, dans GLPI :
$(summary_next)

  Mettre à jour les plugins plus tard :
    cd $REPO_DIR && git pull && sudo ./deploy/install-glpi.sh --plugins-only$([[ $INSTALL_DIR == /opt/glpi ]] || printf ' --dir %s' "$INSTALL_DIR")
EOF
}

require_running() {
    find_compose_file || die "aucune installation trouvée dans $INSTALL_DIR (préciser le dossier avec --dir)"
    local running
    running=$(compose ps --status running --services 2>/dev/null) || running=""
    grep -qx glpi <<<"$running" || die "le conteneur glpi n'est pas démarré : cd $INSTALL_DIR && docker compose up -d"
}

main() {
    parse_args "$@"
    if [[ -n $MODEL ]]; then
        open_model
    fi
    GLPI_IMAGE="${GLPI_IMAGE:-$DEFAULT_GLPI_IMAGE}"
    check_prereqs

    if [[ -n $NEW_MODEL ]]; then
        require_running
        create_model
    elif (( PLUGINS_ONLY )); then
        require_running
        deploy_plugins
        if (( WITH_INVENTORY )); then
            deploy_inventory
        fi
        finish_config
        printf '\n%sPlugins à jour.%s\n' "$C_OK" "$C_OFF"
    else
        install_glpi
        [[ -n $GLPI_URL ]] || GLPI_URL="http://$(server_ip):$PORT"
        deploy_plugins
        if [[ -n $MODEL ]]; then
            import_model
        fi
        if (( WITH_INVENTORY )); then
            deploy_inventory
        fi
        finish_config
        summary_install
    fi
}

main "$@"
