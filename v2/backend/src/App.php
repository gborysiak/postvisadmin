<?php
declare(strict_types=1);

namespace App;

use PDO;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\Factory\AppFactory;

final class App
{
    /** Hash bcrypt factice (mot de passe inconnu) : sert à égaliser le temps de réponse d'un compte inexistant. */
    private const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    /** @param callable():PDO $db connexion paresseuse (base d'authentification) */
    public static function create(callable $db, ?callable $amavis = null, ?callable $pdp = null, ?Throttle $throttle = null, ?string $origin = null): SlimApp
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();
        $app->addErrorMiddleware(false, true, true);

        // Le plus externe (ajouté en dernier) : s'applique aussi aux erreurs.
        // Nom d'hôte seul (sans schéma ni port) : Slim normalise Host sans port, et un reverse proxy TLS change schéma/port.
        $hostOf = static fn (string $url): string => strtolower((string) parse_url($url, PHP_URL_HOST));
        $app->add(function (Req $q, Handler $h) use ($origin, $hostOf): Res {
            // CSRF : une requête qui modifie l'état doit venir de notre propre origine (en plus de SameSite=Lax).
            // APP_ORIGIN (ex. https://admin.exemple.fr) si un reverse proxy réécrit Host ; sinon on compare à Host.
            if (!in_array($q->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true) && ($o = $q->getHeaderLine('Origin')) !== '') {
                $expected = $origin ? $hostOf($origin) : $hostOf('//' . ($q->getHeaderLine('Host') ?: $q->getUri()->getHost()));
                if ($hostOf($o) !== $expected) {
                    $r = new \Slim\Psr7\Response(403);
                    $r->getBody()->write('{"error":"bad_origin"}');
                    return $r->withHeader('Content-Type', 'application/json');
                }
            }
            return $h->handle($q)
                ->withHeader('X-Content-Type-Options', 'nosniff')
                ->withHeader('X-Frame-Options', 'DENY')
                ->withHeader('Referrer-Policy', 'same-origin')
                ->withHeader('Cache-Control', 'no-store') // réponses personnelles : jamais en cache
                ->withHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        });

        $json = static function (Res $r, mixed $data, int $code = 200): Res {
            $r->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
            return $r->withHeader('Content-Type', 'application/json')->withStatus($code);
        };

        $app->get('/api/health', fn (Req $q, Res $r) => $json($r, ['status' => 'ok']));

        // Même table et même hash (password_verify) que l'ancienne appli : aucun reset de mot de passe.
        $app->post('/api/login', function (Req $q, Res $r) use ($db, $json, $throttle) {
            $b = (array) $q->getParsedBody();
            $user = (string) ($b['username'] ?? '');
            $pass = (string) ($b['password'] ?? '');

            // Ce mot de passe est aussi celui de la boîte mail : on freine la force brute (par compte+IP, et par IP).
            $ip = (string) ($q->getServerParams()['REMOTE_ADDR'] ?? '');
            $kUser = 'u:' . $ip . '|' . strtolower($user);
            $kIp = 'ip:' . $ip;
            if ($throttle && ($throttle->tooMany($kUser, 8) || $throttle->tooMany($kIp, 40))) {
                return $json($r, ['error' => 'too_many_attempts'], 429)->withHeader('Retry-After', (string) Throttle::WINDOW);
            }

            $pdo = $db();
            $st = $pdo->prepare('SELECT password, isadmin, isglobaladmin, domain, active, expired FROM mailbox WHERE username = ?');
            $st->execute([$user]);
            $row = $st->fetch(PDO::FETCH_ASSOC);

            // Même coût (un password_verify) que le compte existe ou non : pas de différence de temps exploitable.
            $ok = password_verify($pass, $row['password'] ?? self::DUMMY_HASH) && $row;

            // Message unique : ne pas révéler si le compte existe (ni s'il est désactivé ou expiré).
            if (!$ok || (int) $row['active'] !== 1 || strtotime((string) $row['expired']) <= time()) {
                $throttle?->fail($kUser);
                $throttle?->fail($kIp);
                return $json($r, ['error' => 'invalid_credentials'], 401);
            }
            $throttle?->clear($kUser);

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
