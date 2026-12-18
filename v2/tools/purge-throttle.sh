#!/bin/sh
# Purge du dossier du limiteur de connexions (un petit fichier par clé compte+IP ou IP, voir backend/src/Throttle.php).
# Un fichier de plus de 15 minutes ne contient plus aucune tentative dans la fenêtre : on peut le supprimer.
#
# Usage : tools/purge-throttle.sh [dossier]
#   dossier : THROTTLE_DIR du .env (défaut : <dossier temporaire PHP>/postvis-throttle, soit /tmp/postvis-throttle).
#
# Cron (toutes les 15 minutes, avec l'utilisateur du serveur web), par exemple /etc/cron.d/postvis-throttle :
#   */15 * * * * www-data /var/www/html/postvisadmin-v2/tools/purge-throttle.sh /var/lib/postvis/throttle
set -eu
dir="${1:-/tmp/postvis-throttle}"
[ -d "$dir" ] || exit 0   # rien à purger : le dossier se crée au premier échec de connexion
# Seulement les fichiers réguliers nommés par leur empreinte sha256 (64 caractères hexadécimaux) : jamais autre chose.
find "$dir" -maxdepth 1 -type f -name '????????????????????????????????????????????????????????????????' -mmin +15 -delete
