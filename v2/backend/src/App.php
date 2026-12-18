<?php
declare(strict_types=1);

namespace App;

use PDO;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;
use Slim\Factory\AppFactory;

final class App
{
    /** @param callable():PDO $db connexion paresseuse (base d'authentification) */
    public static function create(callable $db, ?callable $amavis = null, ?callable $pdp = null): SlimApp
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        $json = static function (Res $r, mixed $data, int $code = 200): Res {
            $r->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
            return $r->withHeader('Content-Type', 'application/json')->withStatus($code);
        };

        $app->get('/api/health', fn (Req $q, Res $r) => $json($r, ['status' => 'ok']));

        // Même table et même hash (password_verify) que l'ancienne appli : aucun reset de mot de passe.
        $app->post('/api/login', function (Req $q, Res $r) use ($db, $json) {
            $b = (array) $q->getParsedBody();
            $user = (string) ($b['username'] ?? '');
            $pass = (string) ($b['password'] ?? '');

            $pdo = $db();
            $st = $pdo->prepare('SELECT password, isadmin, isglobaladmin, domain, active, expired FROM mailbox WHERE username = ?');
            $st->execute([$user]);
            $row = $st->fetch(PDO::FETCH_ASSOC);

            // Message unique : ne pas révéler si le compte existe (ni s'il est désactivé ou expiré).
            if (!$row || !password_verify($pass, $row['password']) || (int) $row['active'] !== 1
                || strtotime((string) $row['expired']) <= time()) {
                return $json($r, ['error' => 'invalid_credentials'], 401);
            }

            // Rôles iRedMail : isglobaladmin > isadmin (admin de domaines listés dans domain_admins) > utilisateur.
            $role = 'user';
            $domains = [$row['domain']];
            if ((int) $row['isglobaladmin'] === 1) {
                $role = 'global';
            } elseif ((int) $row['isadmin'] === 1) {
                $role = 'domain';
                $da = $pdo->prepare('SELECT domain FROM domain_admins WHERE username = ? AND active = 1');
                $da->execute([$user]);
                $domains = $da->fetchAll(PDO::FETCH_COLUMN);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
                $_SESSION['username'] = $user; // jamais le hash en session
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['role'] = $role;
                $_SESSION['domains'] = $domains;
            }
            return $json($r, ['username' => $user, 'role' => $role, 'domains' => $domains]);
        });

        $app->post('/api/logout', function (Req $q, Res $r) use ($json) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION = [];
                session_destroy();
            }
            return $json($r, ['status' => 'ok']);
        });

        Domains::routes($app, $db, $json);
        Admins::routes($app, $db, $json);

        if ($amavis) {
            Wblist::routes($app, $amavis, $json);
            Quarantine::routes($app, $amavis, $json, $pdp);
            History::routes($app, $amavis, $json);
            Policies::routes($app, $amavis, $json);
            Maintenance::routes($app, $amavis, $json);
        }

        return $app;
    }
}
