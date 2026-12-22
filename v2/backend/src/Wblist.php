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
 * White/blacklist Amavis (base amavisd : wblist.rid -> users.id = destinataire, wblist.sid -> mailaddr.id = expéditeur).
 * Portée par rôle : global = tout (dont '@.' = liste globale), domain = ses domaines, user = sa propre adresse.
 */
final class Wblist
{
    public static function routes(SlimApp $app, callable $amavis, callable $json, Audit $audit): void
    {
        $auth = function (Req $q, Handler $h) use ($json): Res {
            if (!Scope::authenticated()) {
                return $json(new Response(), ['error' => 'unauthenticated'], 401);
            }
            return $h->handle($q);
        };

        $app->group('/api/wblist', function (RouteCollectorProxy $g) use ($amavis, $json, $audit) {
            $g->get('', function (Req $q, Res $r) use ($amavis, $json) {
                $p = $q->getQueryParams();
                $wb = ($p['wb'] ?? 'B') === 'W' ? 'W' : 'B';
                $limit = max(1, min(500, (int) ($p['limit'] ?? 50)));
                $offset = max(0, (int) ($p['offset'] ?? 0));
                [$where, $args] = Scope::sql('u.email');
                // Filtre sur toute la liste (avant pagination). '!' échappe les jokers LIKE saisis.
                $search = strtolower(trim((string) ($p['q'] ?? '')));
                if ($search !== '') {
                    $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                    $where = "$where AND (m.email LIKE ? ESCAPE '!' OR u.email LIKE ? ESCAPE '!')";
                    array_push($args, $like, $like);
                }

                $st = $amavis()->prepare(
                    "SELECT w.rid, w.sid, w.wb, m.email AS sender, u.email AS recipient
                     FROM wblist w JOIN mailaddr m ON w.sid = m.id JOIN users u ON w.rid = u.id
                     WHERE w.wb = ? AND $where ORDER BY u.email, m.email LIMIT ? OFFSET ?"
                );
                $i = 1;
                foreach ([$wb, ...$args] as $a) {
                    $st->bindValue($i++, $a);
                }
                $st->bindValue($i++, $limit, PDO::PARAM_INT);
                $st->bindValue($i, $offset, PDO::PARAM_INT);
                $st->execute();
                return $json($r, $st->fetchAll(PDO::FETCH_ASSOC));
            });

            $g->post('', function (Req $q, Res $r) use ($amavis, $json, $audit) {
                $b = (array) $q->getParsedBody();
                $recipient = strtolower(trim((string) ($b['recipient'] ?? '')));
                $sender = strtolower(trim((string) ($b['sender'] ?? '')));
                $wb = (string) ($b['wb'] ?? '');

                if (!in_array($wb, ['W', 'B'], true) || $sender === '' || strlen($sender) > 255 || $recipient === '') {
                    return $json($r, ['error' => 'invalid_input'], 422);
                }
                if (!Scope::allows($recipient)) {
                    return $json($r, ['error' => 'forbidden'], 403);
                }

                $pdo = $amavis();
                $rid = self::id($pdo, 'users', $recipient);
                if ($rid === null) {
                    return $json($r, ['error' => 'unknown_recipient'], 404);
                }
                $sid = self::id($pdo, 'mailaddr', $sender);
                if ($sid === null) {
                    $pdo->prepare('INSERT INTO mailaddr (priority, email) VALUES (9, ?)')->execute([$sender]);
                    $sid = (int) $pdo->lastInsertId();
                }
                // Une entrée par (rid, sid) : on met à jour le type si elle existe déjà.
                $up = $pdo->prepare('UPDATE wblist SET wb = ? WHERE rid = ? AND sid = ?');
                $up->execute([$wb, $rid, $sid]);
                $ex = $pdo->prepare('SELECT 1 FROM wblist WHERE rid = ? AND sid = ?');
                $ex->execute([$rid, $sid]);
                if (!$ex->fetchColumn()) {
                    $pdo->prepare('INSERT INTO wblist (rid, sid, wb) VALUES (?, ?, ?)')->execute([$rid, $sid, $wb]);
                }
                $audit->log($q, 'wblist_add', $recipient, ['sender' => $sender, 'wb' => $wb]);
                return $json($r, ['rid' => $rid, 'sid' => $sid, 'wb' => $wb], 201);
            });

            $g->delete('/{rid:[0-9]+}/{sid:[0-9]+}', function (Req $q, Res $r, array $a) use ($amavis, $json, $audit) {
                $pdo = $amavis();
                $st = $pdo->prepare('SELECT email FROM users WHERE id = ?');
                $st->execute([(int) $a['rid']]);
                $email = $st->fetchColumn();
                // 404 aussi hors portée : ne pas révéler l'existence d'entrées d'autres domaines.
                if ($email === false || !Scope::allows((string) $email)) {
                    return $json($r, ['error' => 'not_found'], 404);
                }
                $del = $pdo->prepare('DELETE FROM wblist WHERE rid = ? AND sid = ?');
                $del->execute([(int) $a['rid'], (int) $a['sid']]);
                $sender = $pdo->prepare('SELECT email FROM mailaddr WHERE id = ?');
                $sender->execute([(int) $a['sid']]);
                $audit->log($q, 'wblist_delete', (string) $email, ['sender' => (string) $sender->fetchColumn(), 'deleted' => $del->rowCount()]);
                return $json($r, ['deleted' => $del->rowCount()]);
            });
        })->add($auth);
    }

    private static function id(PDO $pdo, string $table, string $email): ?int
    {
        $st = $pdo->prepare("SELECT id FROM $table WHERE email = ?"); // $table : constante interne, jamais une entrée utilisateur
        $st->execute([$email]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }
}
