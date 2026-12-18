# PostVis Admin v2

Réécriture de l'administration web Postfix / Amavis / iRedMail : backend PHP (8.1 minimum, développé sous 8.3) + Slim 4, frontend Vue 3 + TypeScript. Mêmes bases MySQL que l'ancienne application (seule table ajoutée : `postvis_audit`).

- **Documentation technique** : [docs/TECHNIQUE.md](docs/TECHNIQUE.md) (architecture, API, sécurité, configuration, déploiement)
- **Déploiement** : [docs/DEPLOIEMENT.md](docs/DEPLOIEMENT.md) (paquet de release, base, nginx, vérifications, retour arrière)
- Démarrage rapide, backend : `cd backend && composer install && cp .env.example .env && php -S 127.0.0.1:8080 -t public public/index.php`
- Démarrage rapide, frontend : `cd frontend && npm install && npm run dev`
- Tests : `cd backend && vendor/bin/phpunit`
