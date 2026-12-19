# PostVis Admin v2 — documentation technique

Interface d'administration web pour une pile **Postfix + Amavis-New + iRedMail**. La v2 remplace l'ancienne application PHP (racine du dépôt) en gardant **les mêmes bases MySQL, sans aucun changement de schéma sur les tables existantes** : l'ancienne et la nouvelle application peuvent fonctionner côte à côte pendant la migration.

## 1. Vue d'ensemble

```
Navigateur ──HTTPS──> serveur web (nginx/Apache)
                         ├─ /        fichiers statiques du front (frontend/dist)
                         └─ /api/*   PHP (backend/public/index.php, Slim 4)
                                        ├─ base vmail    (iRedMail : comptes, domaines, admins)
                                        ├─ base amavisd  (Amavis : messages, quarantaine, listes, politiques)
                                        │     + table postvis_audit (seule table ajoutée)
                                        └─ socket AM.PDP d'Amavis (libération de quarantaine, optionnel)
```

| Couche | Technologies |
| --- | --- |
| Backend | PHP 8.1 minimum en production (développé et testé sous 8.3), Slim 4 (slim/psr7), vlucas/phpdotenv, zbateson/mail-mime-parser, PDO (MariaDB/MySQL) |
| Frontend | Vue 3 (`<script setup>`), TypeScript, Vite 8, CSS maison, `<dialog>` natif, aucune bibliothèque d'UI |
| Tests | PHPUnit 12, bases SQLite en mémoire (sous-ensemble des vrais schémas) |

Le front ne contient ni `v-html` ni stockage navigateur (`localStorage`) : le contenu des mails est toujours affiché en texte.

## 2. Arborescence

```
v2/
├── backend/
│   ├── public/index.php     point d'entrée : .env, session, connexions PDO, AM.PDP, limiteur
│   ├── src/                 App, Scope, Throttle, Audit, Wblist, Quarantine, History,
│   │                        Policies, Domains, Admins, Maintenance
│   ├── tests/               un fichier par module + SecurityTest + AuditTest
│   └── .env.example         variables de configuration
├── frontend/src/            App.vue (connexion, navigation) et components/*.vue (un par écran)
├── sql/                     audit.sql (table postvis_audit), grants.sql (compte MySQL minimal)
├── tools/                   anonymize.sh/.sql (anonymisation), purge-throttle.sh (cron), build-release.sh (paquet)
├── deploy/                  nginx-postvis.conf, postvis-throttle.cron
├── docs/                    TECHNIQUE.md (ce document), DEPLOIEMENT.md
├── vmail.sql, amavisd.sql   schémas de référence des deux bases
```

## 3. Authentification, rôles et portée

**Connexion** (`POST /api/login`) : même table (`vmail.mailbox`) que l'ancienne application, aucun reset de mot de passe. Formats acceptés : `{SSHA512}`, `{SSHA256}`, `{SSHA}` (Dovecot/iRedMail) et les hashs `crypt()` (bcrypt, SHA-512…), préfixés ou non ; les formats en clair sont refusés. Un compte doit être `active = 1` et non expiré. Le message d'erreur est unique (`invalid_credentials`) et un compte inexistant coûte autant de temps qu'un compte réel (hash factice), pour ne pas révéler l'existence des comptes.

**Rôles** (iRedMail) :

| Rôle | Condition | Portée |
| --- | --- | --- |
| `global` | `mailbox.isglobaladmin = 1` | tout |
| `domain` | `mailbox.isadmin = 1` | domaines listés dans `domain_admins` (`active = 1`) |
| `user` | autre | sa propre adresse |

**Rôles dynamiques** : à chaque requête d'une session ouverte, le compte est relu (`App::account`). Une rétrogradation, une promotion, une désactivation, une expiration ou une suppression s'appliquent immédiatement ; si le compte n'est plus utilisable, la session est détruite (401). `GET /api/me` renvoie le profil à jour ; le front l'appelle au chargement, au retour sur l'onglet et chaque minute.

**Portée** (`Scope`) : `Scope::sql($col)` produit le fragment SQL et ses paramètres qui limitent une colonne d'adresse à la portée de la session ; `Scope::allows($email)` fait le même contrôle en PHP ; `Scope::globalOnly()` est un middleware (401 sans session, 403 si pas super-admin). Hors portée, les routes répondent **404** (ne rien révéler sur l'existence de données d'autrui).

**Session** : cookie `HttpOnly`, `SameSite=Lax`, `Secure` si `APP_ENV=prod`, `session.use_strict_mode`, identifiant régénéré à la connexion, expiration après 2 h d'inactivité. Le hash n'est jamais mis en session.

## 4. API

Toutes les réponses sont en JSON. Sans session : `401 {"error":"unauthenticated"}`. Rôle insuffisant : `403 {"error":"forbidden"}`.

| Méthode et chemin | Accès | Rôle |
| --- | --- | --- |
| `GET /api/health` | public | état |
| `POST /api/login` `{username,password}` | public | connexion (429 si trop de tentatives) |
| `POST /api/logout` | session | déconnexion |
| `GET /api/me` | session | profil à jour |
| `GET /api/wblist?wb=W\|B&limit&offset` | session | listes blanche/noire dans la portée |
| `POST /api/wblist` `{recipient,sender,wb}` | session | ajoute ou change une entrée |
| `DELETE /api/wblist/{rid}/{sid}` | session | supprime une entrée |
| `GET /api/quarantine?q&field=sender\|subject&limit&offset` | session | messages en quarantaine (hors déjà libérés/supprimés) |
| `GET /api/quarantine/{id}` | session | détail (en-têtes, texte, `Received`) |
| `POST /api/quarantine/{id}/release` | session | libère via AM.PDP (501 si non configuré, 502 si refusé) |
| `POST /api/quarantine/{id}/delete` | session | marque supprimé (`msgrcpt.rs = 'D'`) |
| `GET /api/history?days=1\|7\|30\|90&type&q&field&limit&offset` | session | journal Amavis (`type` : clean, spam, virus, banned, other) |
| `GET /api/history/stats?days&top=10\|25\|50\|100&sort=volume\|spam` | session | volumes par type, top domaines expéditeurs, top IP |
| `GET/POST /api/policies`, `GET/PUT /api/policies/{id}` | global | politiques Amavis (pas de suppression) |
| `GET/POST /api/domains`, `PUT/DELETE /api/domains/{domaine}` | global | domaines iRedMail |
| `GET /api/admins`, `GET /api/admins/candidates?q`, `PUT /api/admins/{user}` `{role:none\|domain\|global,domains}` | global | rôles d'administration |
| `GET /api/maintenance?days`, `POST /api/maintenance` `{tasks,days}` | global | nettoyage (voir §7) |
| `GET /api/audit?days&action&q&page` | global | journal d'audit (50 lignes par page) |

Codes d'erreur courants : `422` entrée invalide, `409` conflit (doublon, domaine non vide, **message déjà traité**), `403 release_forbidden` (un utilisateur ne libère pas un virus), `503 audit_table_missing`.

### Règles métier notables

- **Quarantaine** : libérer ou supprimer agit sur le message entier ; refusé (403) s'il vise aussi des destinataires hors portée. Une seule décision par message : après libération ou suppression, toute nouvelle action renvoie `409 already_processed` et rien n'est renvoyé à Amavis. Un utilisateur (rôle `user`) ne peut pas libérer un virus (`content = 'V'`).
- **Libération AM.PDP** : champs `request=release`, `mail_id`, `secret_id`, `quar_type=Q` (et `partition_tag` si non nul) ; tout retour à la ligne dans une valeur est refusé (injection de commande). Succès = réponse `setreply=250`.
- **Types Amavis** (`msgs.content`) : comparés avec `hex()` quand la casse compte (`S` quarantaine / `s` livré, collation insensible à la casse).
- **Domaines** : la création n'ajoute que la ligne `domain` (pas de postmaster ni de maildir) ; la suppression est refusée tant qu'il reste des boîtes ou des alias.
- **Admins** : on accorde ou retire un rôle à une boîte **existante** ; un admin ne peut pas modifier son propre rôle. Tables MyISAM sans transaction : l'ordre des écritures évite tout privilège en trop après interruption.
- **Politiques** : seuls les champs de `Policies::FIELDS` sont modifiables.
- **Listes** : pas de limite ni de validation de format sur l'expéditeur (choix assumé, comme l'ancienne application).

## 5. Sécurité

| Mesure | Détail |
| --- | --- |
| SQL | requêtes préparées partout ; fragments dynamiques (tri, colonnes, tailles) issus de listes blanches |
| Force brute | `Throttle` : 8 tentatives par compte+IP et 40 par IP, par fenêtre de 15 min ; réponse 429 + `Retry-After`. La tentative est **réservée atomiquement (`flock`) avant** la vérification du mot de passe, ce qui résiste aux rafales parallèles |
| CSRF | `SameSite=Lax` + refus (403 `bad_origin`) d'une requête d'écriture dont l'en-tête `Origin` n'est pas notre hôte ; `APP_ORIGIN` si un proxy réécrit `Host` |
| En-têtes | `X-Content-Type-Options`, `X-Frame-Options: DENY`, `Referrer-Policy`, `Cache-Control: no-store`, CSP d'API, sur toutes les réponses, erreurs comprises |
| Audit | toute modification et toute connexion sont journalisées (§6) |
| Erreurs | aucun détail interne exposé (`displayErrorDetails` désactivé) |
| Données | aucun mot de passe ni hash dans la session, les réponses ou le journal |

Le contenu des mails est analysé côté serveur avec une taille maximale (`Quarantine::MAX_RAW`) et rendu en texte brut côté front.

## 6. Journal d'audit

Table `postvis_audit` (`sql/audit.sql`), **dans la base Amavis** : `id, ts, actor, role, action, target, detail (JSON), ip`. C'est la seule table ajoutée ; Postfix, Amavis et Dovecot l'ignorent. L'application n'a besoin que de `INSERT`, `SELECT` et `DELETE` (purge).

Actions : `login_ok`, `login_fail`, `login_locked`, `wblist_add`, `wblist_delete`, `quarantine_release`, `quarantine_delete`, `domain_create`, `domain_update`, `domain_delete`, `admin_role`, `policy_create`, `policy_update`, `maintenance`.

Un échec d'écriture (table absente, base indisponible) **ne bloque jamais l'action** : il est écrit dans le journal d'erreurs PHP. Consultation : onglet *Administration*, super-admin uniquement, lecture seule.

## 7. Maintenance

`/api/maintenance` (super-admin) : un aperçu (GET) puis une exécution (POST `{tasks, days}`) en une transaction, orphelins nettoyés en dernier.

| Tâche | Effet |
| --- | --- |
| `logs` | supprime les messages jamais terminés (`content IS NULL`) vieux de plus d'une heure |
| `quarantine` | supprime les spams/virus en quarantaine plus vieux que `days` (7, 14, 30 ou 90) ; les messages livrés ne sont pas touchés |
| `audit` | supprime les entrées d'audit de plus de 365 jours |

Les orphelins (`msgrcpt`, `quarantine`, `maddr`) sont toujours nettoyés avec les tâches choisies. La table `awl` (auto-whitelist SpamAssassin) n'est pas dans le schéma et n'est pas reprise.

**Cron du limiteur** : `tools/purge-throttle.sh [dossier]` supprime les fichiers du limiteur de plus de 15 minutes (uniquement ceux dont le nom est une empreinte sha256). Exemple, `/etc/cron.d/postvis-throttle` :

```
*/15 * * * * www-data /var/www/html/postvisadmin-v2/tools/purge-throttle.sh /var/lib/postvis/throttle
```

## 8. Configuration (`backend/.env`)

| Variable | Rôle |
| --- | --- |
| `APP_ENV` | `prod` active le cookie `Secure` |
| `DB_HOST`, `DB_USER`, `DB_PASS` | accès MySQL (un seul compte pour les deux bases) |
| `AUTH_DB` | base iRedMail (`vmail`) |
| `POSTFIX_DB` | base Amavis (`amavisd`) |
| `AMAVIS_PDP` | `hôte:port` du socket AM.PDP d'Amavis ; vide = libération désactivée |
| `APP_ORIGIN` | origine publique si un proxy réécrit `Host` ; vide = comparaison à `Host` |
| `THROTTLE_DIR` | dossier du limiteur (hors racine web, inscriptible par PHP) ; vide = `<tmp>/postvis-throttle` |

Le fichier `.env` est ignoré par git.

**Droits MySQL du compte applicatif** (script prêt à l'emploi : `sql/grants.sql`, validé sur une copie anonymisée avec tous les écrans) :

| Base | Tables | Droits |
| --- | --- | --- |
| `vmail` | `mailbox` | `SELECT`, `UPDATE` (indicateurs d'admin) |
| `vmail` | `domain`, `domain_admins` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` |
| `vmail` | `alias` | `SELECT` |
| `amavisd` | `msgs`, `msgrcpt`, `maddr`, `quarantine` | `SELECT`, `UPDATE` (`msgrcpt.rs`), `DELETE` (maintenance) |
| `amavisd` | `users`, `mailaddr`, `wblist`, `policy` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` selon l'écran (`policy` : pas de `DELETE`) |
| `amavisd` | `postvis_audit` | `SELECT`, `INSERT`, `DELETE` |

## 9. Développement

Prérequis : PHP 8.3 avec `pdo_mysql`, `pdo_sqlite`, `mbstring`, Composer, Node récent (Vite 8). PHP 8.3 n'est requis que pour lancer les tests (PHPUnit 12) : le code de production n'utilise rien de postérieur à PHP 8.1 (`composer.json` : `^8.1`).

```
# backend
cd v2/backend && composer install
cp .env.example .env            # puis renseigner la base
php -S 127.0.0.1:8080 -t public public/index.php

# frontend (proxy /api vers le backend)
cd v2/frontend && npm install
npm run dev                     # http://localhost:5173
```

- Le serveur PHP intégré exige le script de routage (`-t public public/index.php`).
- Si le backend tourne dans WSL et n'est pas joignable via `localhost` : `API_TARGET=http://<ip WSL>:8080 npm run dev`.
- Le proxy Vite garde le `Host` du navigateur (`changeOrigin: false`) : nécessaire au contrôle d'origine.
- Avec la CLI PHP, pour que les variables d'environnement l'emportent : `php -d variables_order=EGPCS`.

**Tests** : `cd v2/backend && vendor/bin/phpunit` (85 tests). Les modules sont testés sur SQLite en mémoire ; les requêtes sont écrites pour fonctionner sur MariaDB et SQLite. Le front se vérifie avec `npm run build` (`vue-tsc` puis Vite).

**Données de test** : `tools/anonymize.sh vmail.sql amavisd.sql [dossier]` charge deux dumps dans des bases temporaires **locales** (il refuse un hôte distant), remplace domaines, adresses, IP, sujets, identifiants et mots de passe par des pseudonymes déterministes, puis produit deux dumps anonymisés (`v2/anon-out/`, ignoré par git). Variables : `ANON_MYSQL_OPTS` (défaut `-uroot`), `ANON_PASSWORD` (défaut `devpass`). Ne jamais lancer contre la production.

## 10. Déploiement

Procédure complète, pas à pas, avec vérifications et retour arrière : [DEPLOIEMENT.md](DEPLOIEMENT.md). En résumé :

- `tools/build-release.sh` construit le paquet (backend sans dépendances de dev, front compilé) ;
- `sql/audit.sql` crée la table d'audit, `sql/grants.sql` crée le compte MySQL aux droits minimaux ;
- `deploy/nginx-postvis.conf` (HTTPS, HSTS, CSP, limitation de `/api/login`, php-fpm) et `deploy/postvis-throttle.cron` sont les fichiers serveur à adapter ;
- `REMOTE_ADDR` doit être l'IP réelle du client (php-fpm direct derrière nginx convient), sinon le plafond par IP bloquerait tous les clients ensemble ;
- la libération de quarantaine (`AMAVIS_PDP`) n'a pas encore été validée sur une vraie instance Amavis.

## 11. Limites connues

- Le code n'a été exécuté (tests et essais) que sous PHP 8.3. La compatibilité 8.1 repose sur l'analyse (dépendances de production toutes compatibles, aucune syntaxe ou fonction postérieure à 8.1) : à confirmer sur le serveur (`find backend/src backend/public -name '*.php' -exec php -l {} \;` puis les vérifications de `DEPLOIEMENT.md`).
- Libération AM.PDP non testée contre un Amavis réel (testée avec un faux serveur).
- Le rôle de domaine n'a été testé qu'en tests unitaires, pas sur des données réelles.
- Le limiteur est basé sur des fichiers : un seul serveur web (passer à Redis/APCu sinon).
- Le journal d'audit est purgé à 365 jours (constante `Maintenance::AUDIT_DAYS`).
- Pas de suppression de politiques (`users.policy_id` y fait référence), pas de création de boîtes (domaine d'iRedMail).
