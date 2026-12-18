<?php
declare(strict_types=1);

namespace App;

use PDOException;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\App as SlimApp;
use Slim\Psr7\Response;
use Slim\Routing\RouteCollectorProxy;

/**
 * Politiques Amavis (table policy de la base amavisd). Elles s'appliquent à tout le serveur :
 * réservé au super-admin. Seuls les champs ci-dessous sont modifiables, les autres colonnes
 * (quarantine_to, admins, extensions...) ne sont jamais touchées. Pas de suppression (comme avant) :
 * users.policy_id y fait référence.
 */
final class Policies
{
    private const FLAGS = [
        'virus_lover', 'spam_lover', 'banned_files_lover', 'bad_header_lover',
        'bypass_virus_checks', 'bypass_spam_checks', 'bypass_banned_checks', 'bypass_header_checks',
        'warnvirusrecip', 'warnbannedrecip', 'warnbadhrecip', 'spam_modifies_subj',
    ];
    private const LEVELS = ['spam_tag_level', 'spam_tag2_level', 'spam_kill_level', 'spam_dsn_cutoff_level', 'spam_quarantine_cutoff_level'];
    private const FIELDS = ['policy_name', 'spam_subject_tag2', 'message_size_limit', ...self::FLAGS, ...self::LEVELS];

    public static function routes(SlimApp $app, callable $amavis, callable $json): void
    {
        $auth = function (Req $q, Handler $h) use ($json): Res {
            if (!Scope::authenticated()) {
                return $json(new Response(), ['error' => 'unauthenticated'], 401);
            }
            return ($_SESSION['role'] ?? '') === 'global' ? $h->handle($q) : $json(new Response(), ['error' => 'forbidden'], 403);
        };
        $cols = implode(', ', self::FIELDS);

        $app->group('/api/policies', function (RouteCollectorProxy $g) use ($amavis, $json, $cols) {
            $g->get('', function (Req $q, Res $r) use ($amavis, $json) {
                $rows = $amavis()->query('SELECT p.id, p.policy_name AS name, COUNT(u.id) AS users FROM policy p
                    LEFT JOIN users u ON u.policy_id = p.id GROUP BY p.id, p.policy_name ORDER BY p.policy_name')->fetchAll(\PDO::FETCH_ASSOC);
                return $json($r, array_map(fn ($x) => ['id' => (int) $x['id'], 'name' => (string) $x['name'], 'users' => (int) $x['users']], $rows));
            });

            $g->get('/{id:[0-9]+}', function (Req $q, Res $r, array $a) use ($amavis, $json, $cols) {
                $st = $amavis()->prepare("SELECT id, $cols FROM policy WHERE id = ?");
                $st->execute([$a['id']]);
                $row = $st->fetch(\PDO::FETCH_ASSOC);
                return $row ? $json($r, self::out($row)) : $json($r, ['error' => 'not_found'], 404);
            });

            $g->post('', function (Req $q, Res $r) use ($amavis, $json) {
                $v = self::validate((array) $q->getParsedBody(), true);
                if (is_string($v)) {
                    return $json($r, ['error' => $v], 422);
                }
                try {
                    $pdo = $amavis();
                    $pdo->prepare('INSERT INTO policy (' . implode(', ', array_keys($v)) . ') VALUES (' . implode(', ', array_fill(0, count($v), '?')) . ')')
                        ->execute(array_values($v));
                    return $json($r, ['id' => (int) $pdo->lastInsertId()], 201);
                } catch (PDOException $e) {
                    return self::dup($e) ? $json($r, ['error' => 'duplicate'], 409) : throw $e;
                }
            });

            // Mise à jour partielle : seuls les champs envoyés changent.
            $g->put('/{id:[0-9]+}', function (Req $q, Res $r, array $a) use ($amavis, $json) {
                $v = self::validate((array) $q->getParsedBody(), false);
                if (is_string($v) || !$v) {
                    return $json($r, ['error' => is_string($v) ? $v : 'invalid'], 422);
                }
                try {
                    $st = $amavis()->prepare('UPDATE policy SET ' . implode(', ', array_map(fn ($k) => "$k = ?", array_keys($v))) . ' WHERE id = ?');
                    $st->execute([...array_values($v), $a['id']]);
                } catch (PDOException $e) {
                    return self::dup($e) ? $json($r, ['error' => 'duplicate'], 409) : throw $e;
                }
                // rowCount() vaut 0 si rien n'a changé : on revérifie l'existence.
                $ex = $amavis()->prepare('SELECT 1 FROM policy WHERE id = ?');
                $ex->execute([$a['id']]);
                return $ex->fetchColumn() ? $json($r, ['ok' => true]) : $json($r, ['error' => 'not_found'], 404);
            });
        })->add($auth);
    }

    /** @return array<string,mixed>|string champs validés (null = NULL en base), ou code d'erreur */
    private static function validate(array $b, bool $create): array|string
    {
        $out = [];
        foreach (self::FIELDS as $k) {
            if (!array_key_exists($k, $b)) {
                continue;
            }
            $x = $b[$k];
            if ($k === 'policy_name') {
                $x = is_string($x) ? trim($x) : '';
                if ($x === '' || mb_strlen($x) > 255) {
                    return 'invalid_policy_name';
                }
            } elseif (in_array($k, self::FLAGS, true)) {
                if ($x !== null && $x !== 'Y' && $x !== 'N') {
                    return "invalid_$k";
                }
            } elseif ($k === 'message_size_limit') {
                if ($x !== null && !(is_int($x) && $x >= 0)) {
                    return "invalid_$k";
                }
            } elseif (in_array($k, self::LEVELS, true)) {
                if ($x !== null && !(is_int($x) || is_float($x))) {
                    return "invalid_$k";
                }
            } elseif ($x !== null && (!is_string($x) || mb_strlen($x) > 64)) { // spam_subject_tag2
                return "invalid_$k";
            }
            $out[$k] = $x;
        }
        return $create && !isset($out['policy_name']) ? 'invalid_policy_name' : $out;
    }

    private static function out(array $row): array
    {
        foreach (self::LEVELS as $k) {
            $row[$k] = $row[$k] === null ? null : (float) $row[$k];
        }
        $row['id'] = (int) $row['id'];
        $row['message_size_limit'] = $row['message_size_limit'] === null ? null : (int) $row['message_size_limit'];
        return $row;
    }

    private static function dup(PDOException $e): bool
    {
        // MySQL : "Duplicate entry" ; SQLite (tests) : "UNIQUE constraint failed"
        return str_contains($e->getMessage(), 'Duplicate entry') || stripos($e->getMessage(), 'UNIQUE constraint') !== false;
    }
}
