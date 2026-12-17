#!/usr/bin/env bash
# Déploiement de mad_tracker en production (VPS ntech-services).
# À lancer depuis le Mac, à la racine du repo :   ./deploy.sh
#
# Variables optionnelles :
#   SSH_USER=root           utilisateur SSH sur le serveur
#   APP=/var/www/mad_tracker  dossier de l'app (valeur par défaut)
set -euo pipefail

HOST_IP=62.171.137.196
SSH_USER=${SSH_USER:-root}
ALIAS=ntech-services
KEY=~/.ssh/id_ed25519_ntech

step() { printf '\n\033[1;34m==> %s\033[0m\n' "$*"; }

# 1. Clé SSH dédiée + raccourci « ntech-services » (une seule fois) -------------
if [ ! -f "$KEY" ]; then
  step "Création de la clé SSH $KEY"
  ssh-keygen -t ed25519 -f "$KEY" -C "ntech-services" -N ""
fi

if ! grep -q "^Host $ALIAS\$" ~/.ssh/config 2>/dev/null; then
  step "Ajout du raccourci « $ALIAS » dans ~/.ssh/config"
  printf '\nHost %s\n  HostName %s\n  User %s\n  IdentityFile %s\n  IdentitiesOnly yes\n' \
    "$ALIAS" "$HOST_IP" "$SSH_USER" "$KEY" >> ~/.ssh/config
fi

if ! ssh -o BatchMode=yes -o ConnectTimeout=10 "$ALIAS" true 2>/dev/null; then
  step "Copie de la clé sur le serveur (mot de passe du serveur demandé une seule fois)"
  ssh-copy-id -i "$KEY.pub" "$SSH_USER@$HOST_IP"
fi

# 2. Le code à déployer doit être sur GitHub -------------------------------------
step "Vérification que main est poussé sur GitHub"
git fetch origin main --quiet
if [ "$(git rev-parse main)" != "$(git rev-parse origin/main)" ]; then
  echo "main local ≠ origin/main : pousse (ou mets à jour) avant de déployer." >&2
  exit 1
fi
echo "OK — déploiement de $(git log --oneline -1 origin/main)"

# 3. Déploiement sur le serveur ---------------------------------------------------
step "Déploiement sur $ALIAS"
ssh -t "$ALIAS" "APP='${APP:-}' bash -s" <<'REMOTE'
set -euo pipefail

APP=${APP:-/var/www/mad_tracker}
[ -f "$APP/artisan" ] || { echo "Dossier de l'app introuvable : $APP. Relance avec APP=/chemin ./deploy.sh" >&2; exit 1; }
cd "$APP"

# Procédure éprouvée (déploiements du 24/11 et du 17/12/2026) : tout en root,
# puis on rend les fichiers à leur propriétaire (www-data).
OWNER=$(stat -c %U storage)
export COMPOSER_ALLOW_SUPERUSER=1
echo "App : $APP — propriétaire : $OWNER — branche : $(git branch --show-current)"

if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "Fichiers modifiés directement sur le serveur — arrêt, rien n'a été touché :" >&2
  git status --short >&2
  exit 1
fi

# Sauvegarde de la base avant toute migration.
set -a; . ./.env; set +a
mkdir -p /root/backups
BACKUP=/root/backups/mad_tracker-$(date +%Y%m%d-%H%M%S).sql.gz
MYSQL_PWD="$DB_PASSWORD" mysqldump --no-tablespaces --single-transaction \
  -h "${DB_HOST:-127.0.0.1}" -P "${DB_PORT:-3306}" -u "$DB_USERNAME" "$DB_DATABASE" | gzip > "$BACKUP"
zcat "$BACKUP" | tail -1 | grep -q "Dump completed" || { echo "Sauvegarde incomplète : $BACKUP — arrêt." >&2; exit 1; }
echo "Sauvegarde : $BACKUP ($(du -h "$BACKUP" | cut -f1))"

# Si une commande échoue, on remet quand même le site en ligne.
trap 'echo "ÉCHEC — remise en ligne du site (sauvegarde : $BACKUP)"; php artisan up || true' ERR

php artisan down --retry=30
# L'historique du serveur a divergé (merges + chmod) : pull avec merge, comme d'habitude.
git pull --no-rebase --no-edit origin main
composer install --no-dev --optimize-autoloader --no-interaction
npm ci --no-audit --no-fund
npm run build
php artisan migrate --force
chown -R "$OWNER:$OWNER" "$APP"
php artisan optimize:clear
sudo -u "$OWNER" php artisan optimize
php artisan queue:restart
sudo -u "$OWNER" php artisan alertes:recalculer
php artisan up
trap - ERR

echo
echo "Version en ligne : $(git log --oneline -1)"

echo
echo "--- Vérifications ---"
if (crontab -l -u "$OWNER" 2>/dev/null; crontab -l 2>/dev/null) | grep -q 'schedule:run'; then
  echo "✔ cron schedule:run présent"
else
  echo "✘ PAS de cron schedule:run → le mail d'alertes de 7 h ne partira pas."
  echo "  Ajoute avec : crontab -e -u $OWNER"
  echo "  * * * * * cd $APP && php artisan schedule:run >> /dev/null 2>&1"
fi

if command -v supervisorctl >/dev/null && supervisorctl status 2>/dev/null | grep -i -E 'mad|queue' | grep -q RUNNING; then
  echo "✔ worker de queue actif :"
  supervisorctl status | grep -i -E 'mad|queue'
else
  echo "✘ Aucun worker de queue trouvé en RUNNING → les emails ne partent pas."
fi

sudo -u "$OWNER" php artisan schedule:list | grep -i alertes || true
REMOTE

step "Terminé. Vérifie la fiche CG 260508-001DB-PJ C3 : plus de signe ⚠️."
