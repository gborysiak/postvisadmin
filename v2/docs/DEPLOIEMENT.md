# Déploiement de PostVis Admin v2

Guide pas à pas pour installer la v2 sur le serveur de messagerie (iRedMail : nginx, php-fpm, MariaDB, Amavis). L'ancienne application n'est **ni modifiée ni arrêtée** : la v2 s'installe à côté, sur un autre nom d'hôte, et partage les mêmes bases. On peut revenir en arrière à tout moment (§8).

Les noms ci-dessous sont des exemples : `admin.exemple.fr`, `/var/www/html/postvisadmin-v2` (à côté des autres applications ; **pas** `/var/www/html/postvisadmin`, qui est probablement l'ancienne), `/var/lib/postvis/throttle`, php-fpm 8.1 (Ubuntu 22.04). Les fichiers prêts à adapter sont dans `v2/deploy/` et `v2/sql/`.

## 0. Prérequis

| Élément | Détail |
| --- | --- |
| PHP | 8.1 ou plus, avec php-fpm et les extensions `pdo_mysql`, `mbstring` (`apt install php8.1-fpm php8.1-mysql php8.1-mbstring`, déjà présents sur un serveur iRedMail) |
| nginx | celui d'iRedMail (le vhost fourni est compatible 1.24 et plus) |
| DNS et certificat | un nom d'hôte dédié (ex. `admin.exemple.fr`) et un certificat TLS (Let's Encrypt) |
| Accès | root MariaDB (socket) pour créer le compte et la table ; root ou sudo pour les fichiers |

À ne jamais faire : exposer la v2 en HTTP simple, ou donner le droit `ALL` à son compte MySQL.

## 1. Construire le paquet (poste de build)

```
cd v2
sh tools/build-release.sh          # npm ci + build du front, composer --no-dev
# -> v2/release/postvisadmin-<version>.tar.gz   (SKIP_FRONTEND=1 pour réutiliser frontend/dist)
```

Le paquet contient le backend (vendor sans dépendances de dev), le front compilé, `sql/`, `tools/`, `deploy/` et `docs/`. Il ne contient ni `.env`, ni tests, ni dumps. Copier l'archive sur le serveur (`scp`).

## 2. Base de données

Sur le serveur, en root MariaDB. **Sauvegarder d'abord** (`mysqldump --databases vmail amavisd > /root/avant-postvis.sql`, puis `tail -1` doit afficher « Dump completed »), même si rien d'existant n'est modifié.

```
# L'archive contient un dossier racine « postvisadmin » : le dépaqueter tel quel dans /var/www/html
# écraserait l'ancienne application. On le dépaquette donc dans un dossier dédié, sans ce niveau :
ls -d /var/www/html/postvisadmin-v2 2>/dev/null && echo "existe déjà : voir §8 (mise à jour)" || {
  mkdir /var/www/html/postvisadmin-v2
  tar xzf postvisadmin-<version>.tar.gz -C /var/www/html/postvisadmin-v2 --strip-components=1
}
mysql -u root amavisd < /var/www/html/postvisadmin-v2/sql/audit.sql   # table postvis_audit (nouvelle)

PW=$(openssl rand -hex 24); echo "$PW"                                # NOTER ce mot de passe (DB_PASS)
sed "s/CHANGE_ME/$PW/" /var/www/html/postvisadmin-v2/sql/grants.sql | mysql -u root
```

`grants.sql` crée le compte `postvis` avec les droits minimaux (lecture, plus les seules écritures utilisées : listes, quarantaine, politiques, domaines, rôles, audit). Il doit être exécuté après `audit.sql`. Ces droits ont été validés sur une copie : tous les écrans fonctionnent avec ce seul compte.

## 3. Fichiers et configuration

```
cd /var/www/html/postvisadmin-v2
install -d -o www-data -g www-data -m 0700 /var/lib/postvis/throttle   # limiteur de connexions
cp backend/.env.example backend/.env
chown root:www-data backend/.env && chmod 0640 backend/.env             # lisible par php-fpm seulement
```

Éditer `backend/.env` :

```
APP_ENV=prod                       # cookie de session « Secure » (HTTPS obligatoire)
DB_HOST=127.0.0.1
DB_USER=postvis
DB_PASS=<mot de passe noté à l'étape 2>
AUTH_DB=vmail
POSTFIX_DB=amavisd
AMAVIS_PDP=127.0.0.1:9998          # voir §6 ; laisser vide = libération de quarantaine désactivée
APP_ORIGIN=                        # vide, sauf si un reverse proxy réécrit l'en-tête Host
THROTTLE_DIR=/var/lib/postvis/throttle
```

Droits : le code (`backend`, `frontend`, `tools`) appartient à `root` et n'est pas modifiable par `www-data` ; seul `THROTTLE_DIR` est inscriptible. Ne pas placer le `.env` sous `frontend/dist` (seul ce dossier est publié).

## 4. nginx

```
cp /var/www/html/postvisadmin-v2/deploy/nginx-postvis.conf /etc/nginx/conf.d/postvis.conf
# adapter : server_name, chemins des certificats, `fastcgi_pass` (le vhost utilise l'upstream `php_workers` d'iRedMail, le même que l'ancienne application ; sur une installation sans iRedMail, le remplacer par `unix:/run/php/php8.1-fpm.sock`, à vérifier avec `ls /run/php/`)
nginx -t && systemctl reload nginx
```

**Obligatoire : bloquer le dossier sur le site par défaut.** `/var/www/html` est la racine du site principal d'iRedMail, qui sert aussi les fichiers PHP. Sans blocage, `https://<votre-serveur-mail>/postvisadmin-v2/backend/.env` (mot de passe MySQL) serait lisible, et l'API serait joignable sans HSTS ni limitation de débit. Dans les fichiers du site par défaut (sous iRedMail : `/etc/nginx/sites-enabled/00-default.conf` et `00-default-ssl.conf`, ou le dossier `templates` selon l'installation), ajouter dans chaque bloc `server` :

```
location ^~ /postvisadmin-v2 { return 404; }
```

Puis `nginx -t && systemctl reload nginx`, et **vérifier** (doit répondre 404, jamais le contenu) :

```
curl -sk -o /dev/null -w "%{http_code}\n" https://<votre-serveur-mail>/postvisadmin-v2/backend/.env
curl -sk -o /dev/null -w "%{http_code}\n" https://<votre-serveur-mail>/postvisadmin-v2/backend/public/index.php
```

Le vhost : redirige HTTP vers HTTPS, ajoute HSTS et une CSP stricte, sert `frontend/dist`, envoie `/api/*` à `backend/public/index.php`, limite `/api/login` à 10 requêtes par minute et par IP. Pour obtenir le certificat : `certbot certonly --nginx -d admin.exemple.fr` (avant de recharger nginx avec le bloc 443).

`REMOTE_ADDR` doit être l'IP réelle du client (php-fpm directement derrière nginx convient). Si un proxy HTTP se trouve devant, tous les clients partageraient la même IP et le plafond de 40 tentatives par IP les bloquerait ensemble.

## 5. Tâches planifiées

```
cp /var/www/html/postvisadmin-v2/deploy/postvis-throttle.cron /etc/cron.d/postvis-throttle
chmod 0644 /etc/cron.d/postvis-throttle
```

Purge toutes les 15 minutes du dossier du limiteur (adapter le chemin si `THROTTLE_DIR` diffère). La purge du journal d'audit (plus d'un an) et celle de la quarantaine se font depuis l'écran *Administration > Maintenance*.

## 6. Libération de quarantaine (optionnel, à valider)

La libération passe par le protocole **AM.PDP** d'Amavis. Il faut qu'Amavis écoute en AM.PDP sur une socket réservée à la machine locale (par exemple `127.0.0.1:9998`) et que `AMAVIS_PDP` pointe dessus. Cette fonction n'a été testée qu'avec un faux serveur : **valider sur une vraie instance** (§7, dernière ligne) avant de l'annoncer aux utilisateurs. Tant que `AMAVIS_PDP` est vide, le bouton répond « non configuré » et le reste fonctionne.

## 7. Vérifications après installation

| Test | Attendu |
| --- | --- |
| `curl -s https://admin.exemple.fr/api/health` | `{"status":"ok"}` |
| `curl -sI http://admin.exemple.fr/` | redirection 301 vers HTTPS |
| `curl -sI https://admin.exemple.fr/` | en-têtes `Strict-Transport-Security` et `Content-Security-Policy` |
| `curl -s https://admin.exemple.fr/api/me` | `401 {"error":"unauthenticated"}` |
| `curl -s https://admin.exemple.fr/.env` | pas le fichier (404 ou page d'application) |
| Connexion avec un compte super-admin | les 5 onglets s'affichent, Administration > Journal d'audit montre la connexion |
| Connexion avec un compte utilisateur | onglets Quarantaine, Historique, Listes seulement |
| 9 mauvais mots de passe d'affilée sur un compte de test | refus (429 « Trop de tentatives ») |
| Ajouter puis retirer une entrée dans Listes | audit : `wblist_add` puis `wblist_delete` |
| Libérer un spam de test (si §6) | le message arrive dans la boîte du destinataire, une seconde tentative répond « déjà traité » |

Surveiller les journaux les premiers jours : `journalctl -u php8.1-fpm`, `/var/log/nginx/error.log`. Une ligne `postvis audit:` signale un échec d'écriture du journal d'audit (table absente ou droit manquant).

## 8. Mise à jour et retour arrière

**Mise à jour** : refaire §1, puis dépaqueter à côté, recopier le `.env` et basculer par renommage (instantané). Les dossiers temporaires doivent commencer par `postvisadmin-v2` pour rester couverts par le blocage du site par défaut (§4) :

```
cd /var/www/html
mkdir postvisadmin-v2.new
tar xzf /root/postvisadmin-<version>.tar.gz -C postvisadmin-v2.new --strip-components=1
cp -p postvisadmin-v2/backend/.env postvisadmin-v2.new/backend/.env
mv postvisadmin-v2 postvisadmin-v2.old && mv postvisadmin-v2.new postvisadmin-v2
systemctl reload php8.1-fpm            # vide l'opcache
```

Vérifier (§7), puis supprimer `postvisadmin-v2.old` quand tout va bien.

**Retour arrière de la version** : `cd /var/www/html && mv postvisadmin-v2 postvisadmin-v2.bad && mv postvisadmin-v2.old postvisadmin-v2 && systemctl reload php8.1-fpm`.

**Retour arrière complet** (abandon de la v2) : supprimer `/etc/nginx/conf.d/postvis.conf` et recharger nginx ; supprimer `/etc/cron.d/postvis-throttle` ; puis, si on le souhaite, `DROP USER 'postvis'@'localhost'` et `DROP TABLE amavisd.postvis_audit`. Aucune table iRedMail ou Amavis n'a été modifiée : l'ancienne application continue de fonctionner sans changement.

## 9. Sécurité : rappel

- HTTPS partout, `APP_ENV=prod`, HSTS (déjà dans le vhost).
- Compte MySQL dédié aux droits minimaux, `.env` en `0640`.
- Limitation de débit à deux niveaux : nginx (par IP) et application (par compte et par IP).
- Journal d'audit en lecture seule pour le super-admin, purgé après un an.
- Sauvegarde avant toute mise à jour (`mysqldump`).
