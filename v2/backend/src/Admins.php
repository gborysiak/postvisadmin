<?php
declare(strict_types=1);

namespace App;

use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;
use Slim\Routing\RouteCollectorProxy;

/**
 * Administrateurs, super-admin uniquement. Dans iRedMail, un admin est une boîte (mailbox) dont
 * isadmin / isglobaladmin valent 1 ; les domaines d'un admin de domaine sont dans domain_admins.
 * On accorde ou retire ce rôle à une boîte EXISTANTE : créer des boîtes (maildir, quota...) reste
 * du ressort d'iRedMail.
 *
 * Les tables sont en MyISAM (pas de transaction) : l'ordre des écritures est choisi pour que
 * une interruption ne laisse qu'un reste inoffensif (domain_admins sans privilège), jamais un privilège en trop.
 * Un changement de rôle s'applique tout de suite aux sessions ouvertes (le compte est relu à chaque requête, voir App).
 */
final class Admins
{
    public static function routes(SlimApp $app, callable $db, callable $json, Audit $audit): void
    {
        $app->group('/api/admins', function (RouteCollectorProxy $g) use ($db, $json, $audit) {
            $g->get('', function (Req $q, Res $r) use ($db, $json) {
                $pdo = $db();
                $rows = $pdo->query('SELECT username, name, isglobaladmin, active FROM mailbox
                    WHERE isadmin = 1 OR isglobaladmin = 1 ORDER BY username')->fetchAll(\PDO::FETCH_ASSOC);
                $doms = [];
                foreach ($pdo->query('SELECT username, domain FROM domain_admins WHERE active = 1 ORDER BY domain')->fetchAll(\PDO::FETCH_ASSOC) as $d) {
                    $doms[$d['username']][] = $d['domain'];
                }
                return $json($r, array_map(fn (array $x) => [
                    'username' => $x['username'],
                    'name' => (string) $x['name'],
                    'role' => (int) $x['isglobaladmin'] === 1 ? 'global' : 'domain',
                    'domains' => $doms[$x['username']] ?? [],
                    'active' => (int) $x['active'] === 1,
                ], $rows));
            });

            // Boîtes actives non-admin, pour choisir à qui accorder un rôle.
            $g->get('/candidates', function (Req $q, Res $r) use ($db, $json) {
                $term = trim((string) ($q->getQueryParams()['q'] ?? ''));
                if (mb_strlen($term) < 2) {
                    return $json($r, []);
                }
                $st = $db()->prepare("SELECT username, name FROM mailbox WHERE active = 1 AND isadmin = 0 AND isglobaladmin = 0
                    AND username LIKE ? ESCAPE '!' ORDER BY username LIMIT 10");
                $st->execute(['%' . strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%']);
                return $json($r, $st->fetchAll(\PDO::FETCH_ASSOC));
            });

            // role = none (retirer) | domain (+ domains) | global
            $g->put('/{username:[^/]+}', function (Req $q, Res $r, array $a) use ($db, $json, $audit) {
                $b = (array) $q->getParsedBody();
                $user = $a['username']; // déjà décodé par Slim : ne pas décoder une seconde fois
                $role = $b['role'] ?? null;
                if (!in_array($role, ['none', 'domain', 'global'], true)) {
                    return $json($r, ['error' => 'invalid_role'], 422);
                }
                // Ne pas pouvoir se retirer (ou se changer) soi-même : évite de se verrouiller dehors.
                if (strcasecmp($user, (string) ($_SESSION['username'] ?? '')) === 0) {
                    return $json($r, ['error' => 'self'], 409);
                }

                $pdo = $db();
                $st = $pdo->prepare('SELECT 1 FROM mailbox WHERE username = ?');
                $st->execute([$user]);
                if (!$st->fetchColumn()) {
                    return $json($r, ['error' => 'not_found'], 404);
                }

                $domains = [];
                if ($role === 'domain') {
                    $given = $b['domains'] ?? null;
                    if (!is_array($given) || !$given || array_filter($given, fn ($d) => !is_string($d))) {
                        return $json($r, ['error' => 'invalid_domains'], 422);
                    }
                    $domains = array_values(array_unique(array_map('strtolower', $given)));
                    $in = implode(', ', array_fill(0, count($domains), '?'));
                    $known = $pdo->prepare("SELECT COUNT(*) FROM domain WHERE domain IN ($in)");
                    $known->execute($domains);
                    if ((int) $known->fetchColumn() !== count($domains)) {
                        return $json($r, ['error' => 'unknown_domain'], 422);
                    }
                }

                $now = date('Y-m-d H:i:s');
                $setFlags = fn (int $admin, int $global) => $pdo->prepare('UPDATE mailbox SET isadmin = ?, isglobaladmin = ?, modified = ? WHERE username = ?')
                    ->execute([$admin, $global, $now, $user]);
                $dropDomains = fn () => $pdo->prepare('DELETE FROM domain_admins WHERE username = ?')->execute([$user]);

                if ($role === 'none') {
                    $setFlags(0, 0);   // privilège retiré d'abord...
                    $dropDomains();    // ...puis le nettoyage
                } elseif ($role === 'global') {
                    $setFlags(1, 1);
                } else {
                    $dropDomains();    // domaines d'abord...
                    $ins = $pdo->prepare('INSERT INTO domain_admins (username, domain, created, modified) VALUES (?, ?, ?, ?)');
                    foreach ($domains as $d) {
                        $ins->execute([$user, $d, $now, $now]);
                    }
                    $setFlags(1, 0);   // ...puis le privilège
                }
                $audit->log($q, 'admin_role', $user, ['role' => $role, 'domains' => $domains]);
                return $json($r, ['ok' => true]);
            });
        })->add(Scope::globalOnly($json));
    }
}
