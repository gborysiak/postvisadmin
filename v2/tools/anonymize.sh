#!/usr/bin/env bash
# Anonymise un export des bases vmail et amavisd (structure de v2/vmail.sql et v2/amavisd.sql).
#
#   tools/anonymize.sh vmail.sql amavisd.sql [dossier-sortie]
#
# - Les dumps viennent de `mysqldump vmail` / `mysqldump amavisd` (SANS --databases : pas de USE ni CREATE DATABASE).
# - Tout se passe sur un MariaDB/MySQL LOCAL, dans deux bases temporaires (vmail_anon, amavisd_anon).
#   Connexion : ANON_MYSQL_OPTS (défaut "-uroot"), hôte local obligatoire.
# - Sortie : <dossier>/vmail.anon.sql et <dossier>/amavisd.anon.sql (défaut ./anon-out, à ne pas commiter).
# - Mot de passe de tous les comptes anonymisés : ANON_PASSWORD (défaut "devpass").
set -euo pipefail

[ $# -ge 2 ] || { echo "usage: $0 vmail.sql amavisd.sql [dossier-sortie]" >&2; exit 2; }
V="$1"; A="$2"; OUT="${3:-./anon-out}"
HERE="$(cd "$(dirname "$0")" && pwd)"
OPTS="${ANON_MYSQL_OPTS:--uroot}"
M() { mysql $OPTS "$@"; }

# Garde-fous : base locale uniquement, dumps sans USE / CREATE DATABASE (sinon on écraserait une vraie base locale).
case " $OPTS " in *" -h"*|*"--host"*) echo "$OPTS" | grep -qE -- "(-h|--host=?) ?(127\.0\.0\.1|localhost|::1)( |$)" || { echo "refus : hôte MySQL non local" >&2; exit 1; } ;; esac
for f in "$V" "$A"; do
  [ -r "$f" ] || { echo "illisible : $f" >&2; exit 1; }
  if grep -qiE '^(USE |CREATE DATABASE)' "$f"; then echo "refus : $f contient USE/CREATE DATABASE (refaire le dump sans --databases)" >&2; exit 1; fi
done

cleanup() { M -e "DROP DATABASE IF EXISTS vmail_anon; DROP DATABASE IF EXISTS amavisd_anon;" 2>/dev/null || true; rm -f "${DOMS:-}"; }
trap cleanup EXIT
M -e "DROP DATABASE IF EXISTS vmail_anon; DROP DATABASE IF EXISTS amavisd_anon; CREATE DATABASE vmail_anon CHARACTER SET utf8mb3; CREATE DATABASE amavisd_anon CHARACTER SET utf8mb3;"
echo "Chargement des dumps…"
M vmail_anon < "$V"
M amavisd_anon < "$A"

# Toute table inconnue pourrait contenir des données personnelles non traitées : on s'arrête.
check() { # base, tables attendues
  local extra; extra=$(M -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$1'" | grep -vxF -f <(tr ' ' '\n' <<<"$2") || true)
  [ -z "$extra" ] || { echo "table(s) non prévue(s) dans $1 : $(echo $extra) — compléter anonymize.sql avant de continuer" >&2; exit 1; }
}
check vmail_anon "admin alias alias_domain anyone_shares deleted_mailboxes domain domain_admins expires forwardings last_login mailbox maillist_owners maillists moderators recipient_bcc_domain recipient_bcc_user sender_bcc_domain sender_bcc_user sender_relayhost share_folder used_quota"
check amavisd_anon "admin maddr mailaddr mailbox msgrcpt msgs outbound_wblist policy quarantine users wblist"

# Domaines d'origine : servent à vérifier qu'aucun ne subsiste dans les sorties.
DOMS="$(mktemp)"
M -N -e "SELECT domain FROM vmail_anon.domain WHERE CHAR_LENGTH(domain) > 3" > "$DOMS"

SALT="$(head -c 16 /dev/urandom | md5sum | cut -d' ' -f1)"
HASH="$(ANON_PW="${ANON_PASSWORD:-devpass}" php -r 'echo password_hash(getenv("ANON_PW"), PASSWORD_BCRYPT);')"
echo "Anonymisation…"
{ echo "SET @salt='$SALT'; SET @pw='$HASH';"; cat "$HERE/anonymize.sql"; } | M -t

mkdir -p "$OUT"
DUMP="mysqldump $OPTS --no-tablespaces --skip-comments --routines=false"
$DUMP vmail_anon > "$OUT/vmail.anon.sql"
$DUMP amavisd_anon > "$OUT/amavisd.anon.sql"

# Contrôle : aucun domaine d'origine ne doit rester dans les sorties.
if grep -ciF -f "$DOMS" "$OUT"/*.anon.sql | grep -qv ':0$'; then
  grep -ciF -f "$DOMS" "$OUT"/*.anon.sql >&2
  rm -f "$OUT"/*.anon.sql; echo "ÉCHEC : un domaine d'origine subsiste, sorties supprimées" >&2; exit 1
fi
echo "OK : $OUT/vmail.anon.sql et $OUT/amavisd.anon.sql (mot de passe de tous les comptes : ${ANON_PASSWORD:-devpass})"
