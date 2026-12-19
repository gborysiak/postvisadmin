<?php
declare(strict_types=1);

namespace App;

use PDO;
use Psr\Http\Message\ResponseInterface as Res;
use Psr\Http\Message\ServerRequestInterface as Req;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use Slim\App as SlimApp;
use Slim\Psr7\Response;
use Slim\Routing\RouteCollectorProxy;

/**
 * Historique des mails traités par Amavis (base amavisd : msgs, msgrcpt, maddr), en lecture seule.
 * - journal paginé filtrable (période, type, recherche) ;
 * - statistiques : volumes par type, top domaines expéditeurs, top IP.
 * Portée : messages reçus OU envoyés par le périmètre de l'utilisateur (Scope).
 */
final class History
{
    /** Groupes de types Amavis (msgs.content). Valeurs explicites : 'S' et 's' sont distincts pour Amavis. */
    private const GROUPS = [
        'clean' => ['C'],
        'spam' => ['S', 's', 'Y'],
        'virus' => ['V'],
        'banned' => ['B'],
        'other' => ['H', 'M', 'O', 'T', 'U'],
    ];
    private const FROM = 'FROM msgs m
        JOIN msgrcpt mr ON mr.mail_id = m.mail_id
        JOIN maddr r ON r.id = mr.rid
        JOIN maddr s ON s.id = m.sid';

    public static function routes(SlimApp $app, callable $amavis, callable $json): void
    {
        $auth = function (Req $q, Handler $h) use ($json): Res {
            return Scope::authenticated() ? $h->handle($q) : $json(new Response(), ['error' => 'unauthenticated'], 401);
        };

        $app->group('/api/history', function (RouteCollectorProxy $g) use ($amavis, $json) {
            $g->get('', function (Req $q, Res $r) use ($amavis, $json) {
                $p = $q->getQueryParams();
                $limit = max(1, min(200, (int) ($p['limit'] ?? 25)));
                $offset = max(0, (int) ($p['offset'] ?? 0));
                [$where, $args] = self::filter($p, true);

                $pdo = $amavis();
                $cnt = $pdo->prepare('SELECT COUNT(*) ' . self::FROM . " WHERE $where");
                $cnt->execute($args);

                $st = $pdo->prepare(
                    'SELECT m.mail_id, m.time_num, m.size, m.content, m.spam_level, m.subject, m.client_addr, m.originating,
                            s.email AS sender, r.email AS recipient, mr.ds ' . self::FROM . "
                     WHERE $where ORDER BY m.time_num DESC, m.mail_id LIMIT ? OFFSET ?"
                );
                $i = 1;
                foreach ($args as $a) {
                    $st->bindValue($i++, $a);
                }
                $st->bindValue($i++, $limit, PDO::PARAM_INT);
                $st->bindValue($i, $offset, PDO::PARAM_INT);
                $st->execute();

                $items = array_map(fn (array $row) => [
                    'mail_id' => (string) $row['mail_id'],
                    'time' => (int) $row['time_num'],
                    'sender' => Quarantine::text($row['sender']),
                    'recipient' => Quarantine::text($row['recipient']),
                    'subject' => Quarantine::text($row['subject']),
                    'type' => (string) $row['content'],        // C propre, S spam mis en quarantaine, s spam livré, V virus...
                    'delivery' => trim((string) $row['ds']),   // P livré, D abandonné, B rejeté (bounce), R refusé, Q quarantaine, T erreur temporaire
                    'outbound' => $row['originating'] === 'Y',
                    'score' => $row['spam_level'] === null ? null : round((float) $row['spam_level'], 1),
                    'size' => (int) $row['size'],
                    'ip' => (string) $row['client_addr'],
                ], $st->fetchAll(PDO::FETCH_ASSOC));

                return $json($r, ['total' => (int) $cnt->fetchColumn(), 'items' => $items]);
            });

            $g->get('/stats', function (Req $q, Res $r) use ($amavis, $json) {
                $p = $q->getQueryParams();
                [$where, $args] = self::filter($p, false);
                // Classements : taille (10/25/50/100) et tri par volume (défaut) ou par nombre de spams.
                $top = in_array((int) ($p['top'] ?? 10), [10, 25, 50, 100], true) ? (int) ($p['top'] ?? 10) : 10;
                $order = ($p['sort'] ?? '') === 'spam' ? 'spam DESC, cnt DESC' : 'cnt DESC, spam DESC';
                $pdo = $amavis();
                $spam = "CASE WHEN m.content IN ('S', 's', 'Y') THEN m.mail_id END";

                // hex() : distingue 'S' et 's' même si la collation MySQL ne tient pas compte de la casse.
                $st = $pdo->prepare('SELECT hex(m.content) AS h, COUNT(DISTINCT m.mail_id) AS c ' . self::FROM . " WHERE $where GROUP BY h");
                $st->execute($args);
                $byType = array_fill_keys(array_keys(self::GROUPS), 0);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $code = chr((int) hexdec($row['h']));
                    foreach (self::GROUPS as $name => $codes) {
                        if (in_array($code, $codes, true)) {
                            $byType[$name] += (int) $row['c'];
                        }
                    }
                }

                $st = $pdo->prepare("SELECT s.domain AS d, COUNT(DISTINCT m.mail_id) AS cnt, COUNT(DISTINCT $spam) AS spam, AVG(m.spam_level) AS score "
                    . self::FROM . " WHERE $where GROUP BY s.domain ORDER BY $order LIMIT $top");
                $st->execute($args);
                $senders = array_map(fn (array $row) => [
                    // Amavis stocke maddr.domain à l'envers (com.exemple) : on le remet dans le bon sens.
                    'domain' => implode('.', array_reverse(explode('.', Quarantine::text($row['d'])))),
                    'count' => (int) $row['cnt'],
                    'spam' => (int) $row['spam'],
                    'score' => $row['score'] === null ? null : round((float) $row['score'], 1),
                ], $st->fetchAll(PDO::FETCH_ASSOC));

                $st = $pdo->prepare("SELECT m.client_addr AS ip, COUNT(DISTINCT m.mail_id) AS cnt, COUNT(DISTINCT $spam) AS spam "
                    . self::FROM . " WHERE $where AND m.client_addr <> '' GROUP BY m.client_addr ORDER BY $order LIMIT $top");
                $st->execute($args);
                $ips = array_map(fn (array $row) => ['ip' => (string) $row['ip'], 'count' => (int) $row['cnt'], 'spam' => (int) $row['spam']],
                    $st->fetchAll(PDO::FETCH_ASSOC));

                return $json($r, ['by_type' => $byType, 'total' => array_sum($byType), 'top_senders' => $senders, 'top_ips' => $ips]);
            });
        })->add($auth);
    }

    /** @return array{0:string,1:array} clause WHERE + paramètres (période, portée, type, recherche) */
    private static function filter(array $p, bool $withSearch): array
    {
        $days = (int) ($p['days'] ?? 7);
        if (!in_array($days, [1, 7, 30, 90], true)) {
            $days = 7;
        }
        // Reçus OU envoyés par mon périmètre.
        [$rs, $ra] = Scope::sql('r.email');
        [$ss, $sa] = Scope::sql('s.email');
        $where = "m.content IS NOT NULL AND m.time_num >= ? AND (($rs) OR ($ss))";
        $args = [time() - $days * 86400, ...$ra, ...$sa];

        if ($withSearch) {
            $codes = self::GROUPS[$p['type'] ?? ''] ?? null;
            if ($codes) {
                $where .= ' AND m.content IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')';
                array_push($args, ...$codes);
            }
            $q = trim((string) ($p['q'] ?? ''));
            if ($q !== '') {
                $col = ['recipient' => 'r.email', 'subject' => 'm.subject'][$p['field'] ?? ''] ?? 's.email';
                $where .= " AND CAST($col AS CHAR) LIKE ? ESCAPE '!'";
                $args[] = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            }
        }
        return [$where, $args];
    }
}
