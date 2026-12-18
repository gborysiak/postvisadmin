<?php
declare(strict_types=1);

namespace App;

use PDO;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Slim\App as SlimApp;
use Slim\Routing\RouteCollectorProxy;

/**
 * Nettoyage de la base amavisd (msgs, msgrcpt, maddr, quarantine), super-admin uniquement.
 * Mêmes opérations que l'ancienne page, avec :
 * - un aperçu (GET) de ce qui serait supprimé avant d'exécuter (POST) ;
 * - une durée de rétention explicite pour la quarantaine (14 jours codés en dur avant) ;
 * - time_num (entier) plutôt que time_iso (chaîne) ;
 * - les orphelins nettoyés APRÈS les suppressions qui les créent, le tout dans une transaction.
 * La table awl (auto-whitelist SpamAssassin) n'est pas dans le schéma amavisd : non reprise.
 */
final class Maintenance
{
    private const DAYS = [7, 14, 30, 90];
    private const AUDIT_DAYS = 365; // rétention du journal d'audit
    // hex() : 'S' (quarantaine) et 's' (livré) ne se distinguent pas avec une collation insensible à la casse.
    private const QUARANTINED = "hex(content) IN ('53', '56')"; // S, V

    public static function routes(SlimApp $app, callable $amavis, callable $json, Audit $audit): void
    {
        $app->group('/api/maintenance', function (RouteCollectorProxy $g) use ($amavis, $json, $audit) {
            // Aperçu : ne modifie rien.
            $g->get('', function (Req $q, Res $r) use ($amavis, $json) {
                $days = self::days($q->getQueryParams()['days'] ?? null);
                $pdo = $amavis();
                return $json($r, [
                    'days' => $days,
                    'unfinished' => self::count($pdo, 'SELECT COUNT(*) FROM msgs WHERE content IS NULL AND time_num < ?', [time() - 3600]),
                    'quarantined' => self::count($pdo, 'SELECT COUNT(*) FROM msgs WHERE ' . self::QUARANTINED . ' AND time_num < ?', [time() - $days * 86400]),
                    'audit' => self::auditCount($pdo),
                    'audit_days' => self::AUDIT_DAYS,
                    'orphans' => [
                        'msgrcpt' => self::count($pdo, 'SELECT COUNT(*) FROM msgrcpt WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE mail_id = msgrcpt.mail_id)'),
                        'quarantine' => self::count($pdo, 'SELECT COUNT(*) FROM quarantine WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE mail_id = quarantine.mail_id)'),
                        'maddr' => self::count($pdo, 'SELECT COUNT(*) FROM maddr WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE sid = id) AND NOT EXISTS (SELECT 1 FROM msgrcpt WHERE rid = id)'),
                    ],
                ]);
            });

            // tasks : logs (messages inachevés) et/ou quarantine (quarantaine plus vieille que `days` jours)
            $g->post('', function (Req $q, Res $r) use ($amavis, $json, $audit) {
                $b = (array) $q->getParsedBody();
                $tasks = $b['tasks'] ?? null;
                if (!is_array($tasks) || !$tasks || array_diff($tasks, ['logs', 'quarantine', 'audit'])) {
                    return $json($r, ['error' => 'invalid_tasks'], 422);
                }
                if (array_key_exists('days', $b) && !in_array($b['days'], self::DAYS, true)) {
                    return $json($r, ['error' => 'invalid_days'], 422); // destructif : pas de valeur par défaut silencieuse
                }
                $days = self::days($b['days'] ?? null);
                $pdo = $amavis();
                $done = ['unfinished' => 0, 'quarantined' => 0, 'audit' => 0, 'msgrcpt' => 0, 'quarantine' => 0, 'maddr' => 0];

                $pdo->beginTransaction();
                try {
                    if (in_array('logs', $tasks, true)) {
                        $done['unfinished'] = self::run($pdo, 'DELETE FROM msgs WHERE content IS NULL AND time_num < ?', [time() - 3600]);
                    }
                    if (in_array('quarantine', $tasks, true)) {
                        $done['quarantined'] = self::run($pdo, 'DELETE FROM msgs WHERE ' . self::QUARANTINED . ' AND time_num < ?', [time() - $days * 86400]);
                    }
                    if (in_array('audit', $tasks, true)) {
                        $done['audit'] = self::run($pdo, 'DELETE FROM postvis_audit WHERE ts < ?', [date('Y-m-d H:i:s', time() - self::AUDIT_DAYS * 86400)]);
                    }
                    // Orphelins : toujours après les suppressions ci-dessus (ordre : dépendants d'abord, adresses en dernier).
                    $done['msgrcpt'] = self::run($pdo, 'DELETE FROM msgrcpt WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE mail_id = msgrcpt.mail_id)');
                    $done['quarantine'] = self::run($pdo, 'DELETE FROM quarantine WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE mail_id = quarantine.mail_id)');
                    $done['maddr'] = self::run($pdo, 'DELETE FROM maddr WHERE NOT EXISTS (SELECT 1 FROM msgs WHERE sid = id) AND NOT EXISTS (SELECT 1 FROM msgrcpt WHERE rid = id)');
                    $pdo->commit();
                } catch (\Throwable $e) {
                    $pdo->rollBack();
                    throw $e;
                }
                $audit->log($q, 'maintenance', implode('+', $tasks), ['days' => $days, 'deleted' => $done]);
                return $json($r, ['deleted' => $done]);
            });
        })->add(Scope::globalOnly($json));
    }

    /** Entrées d'audit à purger ; 0 si la table n'existe pas encore (v2/sql/audit.sql pas passé). */
    private static function auditCount(PDO $pdo): int
    {
        try {
            return self::count($pdo, 'SELECT COUNT(*) FROM postvis_audit WHERE ts < ?', [date('Y-m-d H:i:s', time() - self::AUDIT_DAYS * 86400)]);
        } catch (\PDOException) {
            return 0;
        }
    }

    private static function days(mixed $v): int
    {
        $d = (int) ($v ?? 14);
        return in_array($d, self::DAYS, true) ? $d : 14;
    }

    private static function count(PDO $pdo, string $sql, array $args = []): int
    {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return (int) $st->fetchColumn();
    }

    private static function run(PDO $pdo, string $sql, array $args = []): int
    {
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->rowCount();
    }
}
