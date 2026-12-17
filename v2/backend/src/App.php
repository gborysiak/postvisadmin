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
    public static function create(callable $db): SlimApp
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

            $st = $db()->prepare('SELECT password, isadmin, domain, active FROM mailbox WHERE username = ?');
            $st->execute([$user]);
            $row = $st->fetch(PDO::FETCH_ASSOC);

            // Message unique : ne pas révéler si le compte existe.
            if (!$row || !password_verify($pass, $row['password']) || (int) $row['active'] !== 1) {
                return $json($r, ['error' => 'invalid_credentials'], 401);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
                $_SESSION['username'] = $user; // jamais le hash en session
            }
            return $json($r, ['username' => $user, 'domain' => $row['domain'], 'isadmin' => (int) $row['isadmin'] === 1]);
        });

        $app->post('/api/logout', function (Req $q, Res $r) use ($json) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION = [];
                session_destroy();
            }
            return $json($r, ['status' => 'ok']);
        });

        return $app;
    }
}
