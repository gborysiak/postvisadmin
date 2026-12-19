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
    public static function create(callable $db, ?callable $amavis = null, ?callable $pdp = null, ?Throttle $throttle = null, ?string $origin = null, bool $liveRoles = false): SlimApp
    {
        $app = AppFactory::create();
        $app->addBodyParsingMiddleware();

        // Rôles dynamiques : le compte est relu à chaque requête (2 petites requêtes indexées). Un changement de droits,
        // une désactivation ou une expiration s'appliquent tout de suite, sans attendre la prochaine connexion.
        // Ajouté avant le middleware d'erreurs : une panne de base devient une réponse 500 JSON, pas une erreur brute.
        if ($liveRoles) {
            $app->add(function (Req $q, Handler $h) use ($db): Res {
                if (!empty($_SESSION['username'])) {
                    $pdo = $db();
                    $user = (string) $_SESSION['username'];
                    $row = self::account($pdo, $user);
                    if ($row && self::usable($row)) {
                        [$_SESSION['role'], $_SESSION['domains']] = self::roleOf($pdo, $row, $user);
                    } else {
                        $_SESSION = [];
                        if (session_status() === PHP_SESSION_ACTIVE) {
                            session_destroy();
                        }
                    }
                }
                return $h->handle($q);
            });
        }

        $app->addErrorMiddleware(false, true, true);
        $audit = new Audit($amavis);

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

        // Même table mailbox et mêmes hashs qu'iRedMail / Dovecot : aucun reset de mot de passe.
        $app->post('/api/login', function (Req $q, Res $r) use ($db, $json, $throttle, $audit) {
            $b = (array) $q->getParsedBody();
            $user = (string) ($b['username'] ?? '');
            $pass = (string) ($b['password'] ?? '');

            // Ce mot de passe est aussi celui de la boîte mail : on freine la force brute (par compte+IP, et par IP).
            $ip = (string) ($q->getServerParams()['REMOTE_ADDR'] ?? '');
            $kUser = 'u:' . $ip . '|' . strtolower($user);
            $kIp = 'ip:' . $ip;
            // La tentative est réservée avant la vérification (atomique) : une rafale parallèle ne peut pas dépasser la limite.
            $n = $throttle?->hit($kUser, 8) ?? 0;
            if ($throttle && ($n > 8 || $throttle->hit($kIp, 40) > 40)) {
                return $json($r, ['error' => 'too_many_attempts'], 429)->withHeader('Retry-After', (string) Throttle::WINDOW);
            }

            $pdo = $db();
            $row = self::account($pdo, $user);

            // Coût comparable que le compte existe ou non : pas de différence de temps exploitable.
            $ok = self::verify($pass, $row['password'] ?? self::DUMMY_HASH) && $row;

            // Message unique : ne pas révéler si le compte existe (ni s'il est désactivé ou expiré).
            if (!$ok || !self::usable($row)) {
                $audit->log($q, 'login_fail', '', [], $user);
                if ($n === 8) {
                    $audit->log($q, 'login_locked', '', [], $user); // une seule fois : ensuite les tentatives sont refusées avant vérification
                }
                return $json($r, ['error' => 'invalid_credentials'], 401);
            }
            $throttle?->clear($kUser);
            $throttle?->undo($kIp); // une connexion réussie ne compte pas dans le plafond par IP

            [$role, $domains] = self::roleOf($pdo, $row, $user);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
                $_SESSION['username'] = $user; // jamais le hash en session
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION['role'] = $role;
                $_SESSION['domains'] = $domains;
            }
            $audit->log($q, 'login_ok', '', [], $user);
            return $json($r, ['username' => $user, 'role' => $role, 'domains' => $domains]);
        });

        $app->post('/api/logout', function (Req $q, Res $r) use ($json) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                $_SESSION = [];
                session_destroy();
            }
            return $json($r, ['status' => 'ok']);
        });

        // Profil courant (rôle relu à chaque requête quand $liveRoles) : l'interface s'y recale sans reconnexion.
        $app->get('/api/me', function (Req $q, Res $r) use ($json) {
            return Scope::authenticated()
                ? $json($r, ['username' => $_SESSION['username'], 'role' => $_SESSION['role'], 'domains' => $_SESSION['domains']])
                : $json($r, ['error' => 'unauthenticated'], 401);
        });

        Domains::routes($app, $db, $json, $audit);
        Admins::routes($app, $db, $json, $audit);

        if ($amavis) {
            Wblist::routes($app, $amavis, $json, $audit);
            Quarantine::routes($app, $amavis, $json, $pdp, $audit);
            History::routes($app, $amavis, $json);
            Policies::routes($app, $amavis, $json, $audit);
            Maintenance::routes($app, $amavis, $json, $audit);
            Audit::routes($app, $amavis, $json);
        }

        return $app;
    }

    /** Ligne mailbox du compte (ou false). */
    private static function account(PDO $pdo, string $user): array|false
    {
        $st = $pdo->prepare('SELECT password, isadmin, isglobaladmin, domain, active, expired FROM mailbox WHERE username = ?');
        $st->execute([$user]);
        return $st->fetch(PDO::FETCH_ASSOC);
    }

    /** Formats Dovecot/iRedMail : {SSHA512}, {SSHA256}, {SSHA}, et les hashs crypt(), préfixés ou non. */
    private static function verify(string $pass, string $hash): bool
    {
        if (preg_match('/^\{SSHA(512|256|)\}(.+)$/i', $hash, $m)) {
            // Un bcrypt factice : sinon ces comptes répondraient plus vite que les comptes inconnus.
            password_verify($pass, self::DUMMY_HASH);
            $algo = $m[1] === '' ? 'sha1' : 'sha' . $m[1];
            $len = strlen(hash($algo, '', true));
            $raw = (string) base64_decode($m[2], true);
            return strlen($raw) > $len
                && hash_equals(substr($raw, 0, $len), hash($algo, $pass . substr($raw, $len), true));
        }
        return password_verify($pass, preg_replace('/^\{(CRYPT|BLF-CRYPT|SHA512-CRYPT|SHA256-CRYPT|MD5-CRYPT)\}/i', '', $hash));
    }

    /** Compte actif et non expiré. */
    private static function usable(array $row): bool
    {
        return (int) $row['active'] === 1 && strtotime((string) $row['expired']) > time();
    }

    /**
     * Rôles iRedMail : isglobaladmin > isadmin (admin des domaines de domain_admins) > utilisateur.
     * @return array{0:string,1:array} [rôle, domaines]
     */
    private static function roleOf(PDO $pdo, array $row, string $user): array
    {
        if ((int) $row['isglobaladmin'] === 1) {
            return ['global', [$row['domain']]];
        }
        if ((int) $row['isadmin'] === 1) {
            $da = $pdo->prepare('SELECT domain FROM domain_admins WHERE username = ? AND active = 1');
            $da->execute([$user]);
            return ['domain', $da->fetchAll(PDO::FETCH_COLUMN)];
        }
        return ['user', [$row['domain']]];
    }
}
