#!/bin/bash
# Publication of Deizi by FTPS (FTP over TLS), from the working copy.
#
#   tools/deploy.sh --dry-run   lists the files that would be sent, sends nothing
#   tools/deploy.sh             checks the PHP files, then sends the files changed since the last publication
#   tools/deploy.sh --all       sends every file of the application, changed or not
#   tools/deploy.sh --yes       does not ask for confirmation
#
# Settings in .deploy.env at the root (not versioned, see .deploy.env.example): DEPLOY_HOST,
# DEPLOY_USER and DEPLOY_DIR. The password is read from the macOS keychain (internet password of
# DEPLOY_HOST and DEPLOY_USER), never written in a file.
#
# The data folder of the server (data/) is never written, except its .htaccess, which forbids
# HTTP access to it. Files are never deleted on the server.
# .deploy-state (not versioned) keeps the SHA-256 of the files sent, to send only the changed ones.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
STATE_FILE="$ROOT/.deploy-state"

dry_run=0
send_all=0
assume_yes=0
for argument in "$@"; do
    case "$argument" in
        --dry-run|-n) dry_run=1 ;;
        --all) send_all=1 ;;
        --yes|-y) assume_yes=1 ;;
        --help|-h) sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Option inconnue : $argument (voir --help)" >&2; exit 2 ;;
    esac
done

if [ ! -f "$ROOT/.deploy.env" ]; then
    echo "Fichier .deploy.env absent : copiez .deploy.env.example et complétez-le." >&2
    exit 1
fi
# shellcheck source=/dev/null
. "$ROOT/.deploy.env"
: "${DEPLOY_HOST:?DEPLOY_HOST manquant dans .deploy.env}"
: "${DEPLOY_USER:?DEPLOY_USER manquant dans .deploy.env}"
DEPLOY_DIR="${DEPLOY_DIR:-}"
DEPLOY_DIR="${DEPLOY_DIR#/}"
DEPLOY_DIR="${DEPLOY_DIR%/}"

PHP="${DEPLOY_PHP:-}"
if [ -z "$PHP" ]; then
    if [ -x /Applications/XAMPP/xamppfiles/bin/php ]; then
        PHP=/Applications/XAMPP/xamppfiles/bin/php
    else
        PHP="$(command -v php || true)"
    fi
fi

# Files of the application, relative to the root. Left out: data (except data/.htaccess),
# development tools (router.php, setup-admin.php, tools/), documentation (README, releases/,
# OnBoarding texts) and system files.
list_files() {
    {
        ls -1 ./*.php ./*.js ./*.css ./*.html ./*.json robots.txt .htaccess 2>/dev/null | sed 's#^\./##'
        find lib lang assets OnBoarding -type f ! -name '.DS_Store' ! -name '*.md' 2>/dev/null
        [ -f data/.htaccess ] && echo data/.htaccess
    } | grep -vxE 'router\.php|setup-admin\.php' | LC_ALL=C sort -u
}

# Safety: nothing of data/ but its .htaccess, nothing outside the application.
check_path() {
    case "$1" in
        data/.htaccess) return 0 ;;
        data/*|data|../*|*/../*|/*) echo "Chemin refusé : $1" >&2; exit 1 ;;
    esac
}

current_hashes="$(mktemp)"
config_file="$(mktemp)"
chmod 600 "$config_file"
trap 'rm -f "$current_hashes" "$config_file"' EXIT

list_files | while IFS= read -r file; do
    check_path "$file"
    shasum -a 256 "$file"
done > "$current_hashes"

if [ "$send_all" -eq 1 ] || [ ! -f "$STATE_FILE" ]; then
    changed="$(sed 's/^[0-9a-f]*  //' "$current_hashes")"
else
    changed="$(grep -Fxv -f "$STATE_FILE" "$current_hashes" | sed 's/^[0-9a-f]*  //' || true)"
fi

if [ -z "$changed" ]; then
    echo "Rien à publier : aucun fichier modifié depuis la dernière publication."
    exit 0
fi
count="$(printf '%s\n' "$changed" | wc -l | tr -d ' ')"
destination="ftps://$DEPLOY_HOST/${DEPLOY_DIR:+$DEPLOY_DIR/}"
echo "$count fichier(s) à envoyer vers $destination :"
printf '%s\n' "$changed" | sed 's/^/  /'
if [ ! -f "$STATE_FILE" ] && [ "$send_all" -eq 0 ]; then
    echo "(première publication avec ce script : tous les fichiers sont envoyés)"
fi
if [ -n "$(git status --porcelain 2>/dev/null)" ]; then
    echo "Attention : la copie de travail contient des modifications non commitées ; elles seront publiées telles quelles."
fi

# Checks before sending: syntax of the PHP files sent and completeness of the translations.
if [ -n "$PHP" ]; then
    errors=0
    while IFS= read -r file; do
        case "$file" in
            *.php) "$PHP" -l "$file" > /dev/null 2>&1 || { "$PHP" -l "$file" >&2 || true; errors=1; } ;;
        esac
    done <<< "$changed"
    if ! "$PHP" tools/i18n-check.php > /dev/null 2>&1; then
        "$PHP" tools/i18n-check.php | grep -E 'missing:' >&2 || true
        echo "Traductions manquantes (php tools/i18n-check.php)." >&2
        errors=1
    fi
    if [ "$errors" -ne 0 ]; then
        echo "Publication annulée : corrigez les erreurs ci-dessus." >&2
        exit 1
    fi
    echo "Vérifications : syntaxe PHP et traductions OK."
else
    echo "PHP introuvable : vérifications de syntaxe sautées."
fi

if [ "$dry_run" -eq 1 ]; then
    echo "Essai (--dry-run) : rien n'a été envoyé."
    exit 0
fi

if [ "$assume_yes" -eq 0 ]; then
    printf 'Publier ces %s fichier(s) ? [o/N] ' "$count"
    read -r answer
    case "$answer" in
        o|O|oui|y|Y|yes) ;;
        *) echo "Publication annulée."; exit 0 ;;
    esac
fi

password="$(security find-internet-password -s "$DEPLOY_HOST" -a "$DEPLOY_USER" -w 2>/dev/null)" || {
    echo "Mot de passe introuvable dans le trousseau pour $DEPLOY_USER sur $DEPLOY_HOST." >&2
    exit 1
}
# curl configuration (file readable by the user only, deleted at the end): the password does not
# appear in the command line. One connection for every file; stops at the first failure.
escape() { printf '%s' "$1" | sed 's/[\\"]/\\&/g'; }
{
    printf 'user = "%s:%s"\n' "$(escape "$DEPLOY_USER")" "$(escape "$password")"
    while IFS= read -r file; do
        printf 'upload-file = "%s"\n' "$(escape "$file")"
        printf 'url = "ftp://%s/%s%s"\n' "$DEPLOY_HOST" "${DEPLOY_DIR:+$DEPLOY_DIR/}" "$(escape "$file")"
    done <<< "$changed"
} > "$config_file"
unset password

echo "Envoi…"
if curl --silent --show-error --ssl-reqd --ftp-create-dirs --fail-early --connect-timeout 20 -K "$config_file"; then
    # Kept only after a complete success: a failed publication is sent again entirely next time.
    cp "$current_hashes" "$STATE_FILE"
    echo "Publication terminée : $count fichier(s) envoyé(s)."
else
    echo "Échec de l'envoi : la publication est incomplète, relancez le script." >&2
    exit 1
fi
