<?php
declare(strict_types=1);

namespace App;

use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;

/**
 * Journal d'audit : qui a fait quoi, depuis quelle IP. Table postvis_audit (v2/sql/audit.sql), dans la base Amavis.
 * Jamais de mot de passe, de hash ni de secret dans `detail`. Un échec d'écriture ne bloque pas l'action
 * (il est signalé dans le journal PHP) : l'audit ne doit pas pouvoir être un moyen de coupure du service.
 */
final class Audit
{
    /** @param callable|null $db connexion à la base Amavis ; null = audit désactivé */
    public function __construct(private mixed $db = null)
    {
    }

    /** Consultation du journal : super-admin uniquement, lecture seule (aucune route ne modifie ni ne supprime). */
    public static function routes(SlimApp $app, callable $amavis, callable $json): void
    {
        $app->get('/api/audit', function (Req $q, Res $r) use ($amavis, $json) {
            $p = $q->getQueryParams();
            $days = in_array((int) ($p['days'] ?? 30), [7, 30, 90, 365], true) ? (int) ($p['days'] ?? 30) : 30;
            $where = ['ts >= ?'];
            $args = [date('Y-m-d H:i:s', time() - $days * 86400)];
            if (($a = (string) ($p['action'] ?? '')) !== '') {
                $where[] = 'action = ?';
                $args[] = $a;
            }
            if (($s = trim((string) ($p['q'] ?? ''))) !== '') {
                $like = '%' . str_replace(['|', '%', '_'], ['||', '|%', '|_'], $s) . '%';
                $where[] = "(actor LIKE ? ESCAPE '|' OR target LIKE ? ESCAPE '|' OR detail LIKE ? ESCAPE '|')";
                array_push($args, $like, $like, $like);
            }
            $size = 50;
            $offset = (max(1, (int) ($p['page'] ?? 1)) - 1) * $size;
            $w = implode(' AND ', $where);

            try {
                $pdo = $amavis();
                $c = $pdo->prepare("SELECT COUNT(*) FROM postvis_audit WHERE $w");
                $c->execute($args);
                $st = $pdo->prepare("SELECT id, ts, actor, role, action, target, detail, ip FROM postvis_audit WHERE $w ORDER BY id DESC LIMIT $size OFFSET $offset");
                $st->execute($args);
                return $json($r, [
                    'total' => (int) $c->fetchColumn(),
                    'items' => $st->fetchAll(\PDO::FETCH_ASSOC),
                    'actions' => $pdo->query('SELECT DISTINCT action FROM postvis_audit ORDER BY action')->fetchAll(\PDO::FETCH_COLUMN),
                ]);
            } catch (\PDOException $e) {
                if (str_contains($e->getMessage(), 'postvis_audit')) {
                    return $json($r, ['error' => 'audit_table_missing'], 503); // migration v2/sql/audit.sql pas encore passée
                }
                throw $e;
            }
        })->add(Scope::globalOnly($json));
    }

    public function log(Req $q, string $action, string $target = '', array $detail = [], ?string $actor = null): void
    {
        if (!$this->db) {
            return;
        }
        try {
            ($this->db)()->prepare('INSERT INTO postvis_audit (ts, actor, role, action, target, detail, ip) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([
                date('Y-m-d H:i:s'),
                mb_substr($actor ?? (string) ($_SESSION['username'] ?? ''), 0, 255),
                mb_substr((string) ($_SESSION['role'] ?? ''), 0, 10),
                mb_substr($action, 0, 40),
                mb_substr($target, 0, 255),
                $detail ? mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 0, 2000) : null,
                mb_substr((string) ($q->getServerParams()['REMOTE_ADDR'] ?? ''), 0, 45),
            ]);
        } catch (\Throwable $e) {
            error_log('postvis audit: ' . $e->getMessage());
        }
    }
}
