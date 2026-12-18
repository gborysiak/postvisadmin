<?php
declare(strict_types=1);

namespace App;

use PDOException;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;
use Slim\Routing\RouteCollectorProxy;

/**
 * Domaines (table domain de la base vmail), super-admin uniquement.
 *
 * Volontairement plus prudent que l'ancienne appli :
 * - la création n'ajoute que la ligne domain (pas de boîte postmaster : le chemin maildir
 *   et ses conventions appartiennent à iRedMail) ;
 * - la suppression est refusée tant que le domaine contient des boîtes ou des alias
 *   (l'ancienne version effaçait les lignes mais jamais les données sur disque).
 */
final class Domains
{
    public static function routes(SlimApp $app, callable $db, callable $json, Audit $audit): void
    {
        $app->group('/api/domains', function (RouteCollectorProxy $g) use ($db, $json, $audit) {
            $g->get('', function (Req $q, Res $r) use ($db, $json) {
                $rows = $db()->query('SELECT d.domain, d.description, d.aliases, d.mailboxes, d.maxquota, d.active,
                        (SELECT COUNT(*) FROM mailbox m WHERE m.domain = d.domain) AS nb_mailboxes,
                        (SELECT COUNT(*) FROM alias a WHERE a.domain = d.domain) AS nb_aliases,
                        (SELECT COUNT(*) FROM domain_admins x WHERE x.domain = d.domain) AS nb_admins
                    FROM domain d ORDER BY d.domain')->fetchAll(\PDO::FETCH_ASSOC);
                return $json($r, array_map(fn (array $x) => [
                    'domain' => (string) $x['domain'],
                    'description' => (string) $x['description'],
                    'max_aliases' => (int) $x['aliases'],
                    'max_mailboxes' => (int) $x['mailboxes'],
                    'max_quota' => (int) $x['maxquota'],
                    'active' => (int) $x['active'] === 1,
                    'mailboxes' => (int) $x['nb_mailboxes'],
                    'aliases' => (int) $x['nb_aliases'],
                    'admins' => (int) $x['nb_admins'],
                ], $rows));
            });

            $g->post('', function (Req $q, Res $r) use ($db, $json, $audit) {
                $b = (array) $q->getParsedBody();
                $name = strtolower(trim((string) ($b['domain'] ?? '')));
                $v = self::validate($b);
                if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $name) || is_string($v)) {
                    return $json($r, ['error' => is_string($v) ? $v : 'invalid_domain'], 422);
                }
                $now = date('Y-m-d H:i:s');
                $cols = ['domain' => $name, 'created' => $now, 'modified' => $now] + $v;
                try {
                    $db()->prepare('INSERT INTO domain (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                        ->execute(array_values($cols));
                } catch (PDOException $e) {
                    return self::dup($e) ? $json($r, ['error' => 'duplicate'], 409) : throw $e;
                }
                $audit->log($q, 'domain_create', $name);
                return $json($r, ['domain' => $name], 201);
            });

            // Mise à jour partielle : seuls les champs envoyés changent.
            $g->put('/{domain:[A-Za-z0-9.-]+}', function (Req $q, Res $r, array $a) use ($db, $json, $audit) {
                $v = self::validate((array) $q->getParsedBody());
                if (is_string($v) || !$v) {
                    return $json($r, ['error' => is_string($v) ? $v : 'invalid'], 422);
                }
                $v['modified'] = date('Y-m-d H:i:s');
                $pdo = $db();
                $pdo->prepare('UPDATE domain SET ' . implode(', ', array_map(fn ($k) => "$k = ?", array_keys($v))) . ' WHERE domain = ?')
                    ->execute([...array_values($v), strtolower($a['domain'])]);
                // rowCount() est fiable ici car « modified » change toujours ; on revérifie quand même l'existence.
                if (!self::exists($pdo, $a['domain'])) {
                    return $json($r, ['error' => 'not_found'], 404);
                }
                unset($v['modified']);
                $audit->log($q, 'domain_update', strtolower($a['domain']), $v);
                return $json($r, ['ok' => true]);
            });

            $g->delete('/{domain:[A-Za-z0-9.-]+}', function (Req $q, Res $r, array $a) use ($db, $json, $audit) {
                $pdo = $db();
                $d = strtolower($a['domain']);
                if (!self::exists($pdo, $d)) {
                    return $json($r, ['error' => 'not_found'], 404);
                }
                foreach (['mailbox', 'alias'] as $t) {
                    $c = $pdo->prepare("SELECT COUNT(*) FROM $t WHERE domain = ?");
                    $c->execute([$d]);
                    if ((int) $c->fetchColumn() > 0) {
                        return $json($r, ['error' => 'not_empty'], 409);
                    }
                }
                // Domaine d'abord : un reste dans domain_admins est inoffensif, l'inverse ne l'est pas.
                $pdo->prepare('DELETE FROM domain WHERE domain = ?')->execute([$d]);
                $pdo->prepare('DELETE FROM domain_admins WHERE domain = ?')->execute([$d]);
                $audit->log($q, 'domain_delete', $d);
                return $json($r, ['ok' => true]);
            });
        })->add(Scope::globalOnly($json));
    }

    /** @return array<string,mixed>|string colonnes validées, ou code d'erreur */
    private static function validate(array $b): array|string
    {
        $out = [];
        foreach (['max_aliases' => 'aliases', 'max_mailboxes' => 'mailboxes', 'max_quota' => 'maxquota'] as $key => $col) {
            if (array_key_exists($key, $b)) {
                if (!is_int($b[$key]) || $b[$key] < -1) { // -1 = désactivé, 0 = illimité (comme avant)
                    return "invalid_$key";
                }
                $out[$col] = $b[$key];
            }
        }
        if (array_key_exists('description', $b)) {
            if (!is_string($b['description']) || mb_strlen($b['description']) > 1000) {
                return 'invalid_description';
            }
            $out['description'] = $b['description'];
        }
        if (array_key_exists('active', $b)) {
            if (!is_bool($b['active'])) {
                return 'invalid_active';
            }
            $out['active'] = (int) $b['active'];
        }
        return $out;
    }

    private static function exists(\PDO $pdo, string $domain): bool
    {
        $st = $pdo->prepare('SELECT 1 FROM domain WHERE domain = ?');
        $st->execute([strtolower($domain)]);
        return (bool) $st->fetchColumn();
    }

    private static function dup(PDOException $e): bool
    {
        // MySQL : "Duplicate entry" ; SQLite (tests) : "UNIQUE constraint failed"
        return str_contains($e->getMessage(), 'Duplicate entry') || stripos($e->getMessage(), 'UNIQUE constraint') !== false;
    }
}
