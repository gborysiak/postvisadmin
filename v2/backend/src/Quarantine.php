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
use ZBateson\MailMimeParser\MailMimeParser;

/**
 * Quarantaine Amavis (base amavisd : msgs, msgrcpt, maddr, quarantine).
 * - liste paginée avec recherche, limitée à la portée de l'utilisateur (Scope) ;
 * - détail en texte seul (jamais de HTML de spam rendu) ;
 * - supprimer : msgrcpt.rs = 'D' ; libérer : demande AM.PDP à Amavis puis rs = 'R'.
 * Le secret_id n'est jamais envoyé au navigateur : il est lu côté serveur.
 */
final class Quarantine
{
    private const MAX_RAW = 2 * 1024 * 1024;   // on ne parse pas plus de 2 Mo de message
    private const MAX_TEXT = 20000;            // aperçu texte renvoyé

    /** @param ?callable():mixed $pdp ouvre la socket AM.PDP d'Amavis ; null = libération désactivée */
    public static function routes(SlimApp $app, callable $amavis, callable $json, ?callable $pdp, Audit $audit): void
    {
        $auth = function (Req $q, Handler $h) use ($json): Res {
            return Scope::authenticated() ? $h->handle($q) : $json(new Response(), ['error' => 'unauthenticated'], 401);
        };

        $app->group('/api/quarantine', function (RouteCollectorProxy $g) use ($amavis, $json, $pdp, $audit) {
            $g->get('', function (Req $q, Res $r) use ($amavis, $json) {
                $p = $q->getQueryParams();
                $limit = max(1, min(200, (int) ($p['limit'] ?? 20)));
                $offset = max(0, (int) ($p['offset'] ?? 0));

                [$scope, $args] = Scope::sql('r.email');
                $from = "FROM msgs m
                    JOIN msgrcpt mr ON mr.mail_id = m.mail_id
                    JOIN maddr r ON r.id = mr.rid
                    JOIN maddr s ON s.id = m.sid
                    WHERE mr.rs NOT IN ('R', 'D')
                      AND EXISTS (SELECT 1 FROM quarantine qq WHERE qq.mail_id = m.mail_id)
                      AND $scope";

                $search = trim((string) ($p['q'] ?? ''));
                if ($search !== '') {
                    $col = ($p['field'] ?? 'sender') === 'subject' ? 'm.subject' : 's.email';
                    $from .= " AND CAST($col AS CHAR) LIKE ? ESCAPE '!'";
                    $args[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                }

                $pdo = $amavis();
                $cnt = $pdo->prepare("SELECT COUNT(*) $from");
                $cnt->execute($args);

                $st = $pdo->prepare(
                    "SELECT m.mail_id, m.time_num, m.size, m.content, m.spam_level, m.subject,
                            s.email AS sender, r.email AS recipient $from
                     ORDER BY m.time_num DESC, m.mail_id LIMIT ? OFFSET ?"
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
                    'recipient' => self::text($row['recipient']),
                    'sender' => self::text($row['sender']),
                    'subject' => self::text($row['subject']),
                    'time' => (int) $row['time_num'],
                    'size' => (int) $row['size'],
                    'type' => (string) $row['content'],   // S spam, V virus, B interdit, H en-tête, ...
                    'score' => $row['spam_level'] === null ? null : round((float) $row['spam_level'], 1),
                ], $st->fetchAll(PDO::FETCH_ASSOC));

                return $json($r, ['total' => (int) $cnt->fetchColumn(), 'items' => $items]);
            });

            $g->get('/{id:[A-Za-z0-9_-]+}', function (Req $q, Res $r, array $a) use ($amavis, $json) {
                $pdo = $amavis();
                $mine = array_values(array_filter(self::recipients($pdo, $a['id']), [Scope::class, 'allows']));
                if (!$mine) {
                    return $json($r, ['error' => 'not_found'], 404); // aussi hors portée : on ne révèle rien
                }

                $st = $pdo->prepare('SELECT mail_text FROM quarantine WHERE mail_id = ? ORDER BY chunk_ind');
                $st->execute([$a['id']]);
                $raw = '';
                while (($chunk = $st->fetchColumn()) !== false && strlen($raw) < self::MAX_RAW) {
                    $raw .= is_resource($chunk) ? stream_get_contents($chunk) : (string) $chunk;
                }
                if ($raw === '') {
                    return $json($r, ['error' => 'not_found'], 404);
                }

                $msg = (new MailMimeParser())->parse($raw, false);
                $text = $msg->getTextContent();
                $html = $msg->getHtmlContent();
                $text = $text ?? ($html !== null ? html_entity_decode(strip_tags($html)) : '');
                $received = array_map(fn ($h) => self::text($h->getRawValue()), $msg->getAllHeadersByName('Received'));

                return $json($r, [
                    'mail_id' => $a['id'],
                    'recipients' => $mine, // seulement ceux de la portée
                    'headers' => [
                        'from' => self::text($msg->getHeader('From')?->getRawValue()),
                        'to' => self::text($msg->getHeader('To')?->getRawValue()),
                        'subject' => self::text($msg->getHeaderValue('Subject')),
                        'date' => self::text($msg->getHeader('Date')?->getRawValue()),
                        'message_id' => self::text($msg->getHeader('Message-ID')?->getRawValue()),
                    ],
                    'received' => $received,
                    'text' => mb_substr(self::text($text), 0, self::MAX_TEXT),
                    'has_html' => $html !== null,
                    'truncated' => strlen($raw) >= self::MAX_RAW,
                ]);
            });

            $g->post('/{id:[A-Za-z0-9_-]+}/{action:release|delete}', function (Req $q, Res $r, array $a) use ($amavis, $json, $pdp, $audit) {
                $pdo = $amavis();
                $all = self::recipients($pdo, $a['id']);
                $mine = array_filter($all, [Scope::class, 'allows']);
                if (!$mine) {
                    return $json($r, ['error' => 'not_found'], 404);
                }
                // Libérer/supprimer agit sur le message entier : refusé s'il vise aussi des destinataires hors portée.
                if (count($mine) !== count($all)) {
                    return $json($r, ['error' => 'forbidden'], 403);
                }
                // Une seule décision par message : déjà libéré ou supprimé (par n'importe qui) = 409, rien n'est renvoyé à Amavis.
                $done = $pdo->prepare("SELECT COUNT(*) FROM msgrcpt WHERE mail_id = ? AND rs IN ('R', 'D')");
                $done->execute([$a['id']]);
                if ((int) $done->fetchColumn() > 0) {
                    return $json($r, ['error' => 'already_processed'], 409);
                }

                if ($a['action'] === 'release') {
                    if (!$pdp) {
                        return $json($r, ['error' => 'pdp_not_configured'], 501);
                    }
                    $st = $pdo->prepare('SELECT secret_id, partition_tag, content FROM msgs WHERE mail_id = ?');
                    $st->execute([$a['id']]);
                    $m = $st->fetch(PDO::FETCH_ASSOC);
                    // Un virus ne se libère pas soi-même : un utilisateur trompé par un mail d'hameçonnage pourrait le faire.
                    if ($m && ($_SESSION['role'] ?? '') === 'user' && (string) $m['content'] === 'V') {
                        return $json($r, ['error' => 'release_forbidden'], 403);
                    }
                    if (!$m || !self::release($pdp(), (string) $a['id'], (string) $m['secret_id'], (string) $m['partition_tag'])) {
                        return $json($r, ['error' => 'amavis_refused'], 502);
                    }
                }

                $up = $pdo->prepare("UPDATE msgrcpt SET rs = ? WHERE mail_id = ? AND rs NOT IN ('R', 'D')");
                $up->execute([$a['action'] === 'release' ? 'R' : 'D', $a['id']]);
                $audit->log($q, 'quarantine_' . $a['action'], (string) $a['id'], ['recipients' => array_values($all)]);
                return $json($r, ['status' => $a['action'] === 'release' ? 'released' : 'deleted']);
            });
        })->add($auth);
    }

    /** Demande de libération AM.PDP sur une socket déjà ouverte. Vrai si Amavis répond « setreply=250 ». */
    public static function release(mixed $stream, string $mailId, string $secretId, string $partitionTag = '0'): bool
    {
        $fields = ['request' => 'release', 'mail_id' => $mailId, 'secret_id' => $secretId, 'quar_type' => 'Q'];
        if ($partitionTag !== '' && $partitionTag !== '0') {
            $fields['partition_tag'] = $partitionTag;
        }
        $out = '';
        foreach ($fields as $k => $v) {
            if (preg_match('/[\r\n]/', $v)) { // jamais de retour ligne : ce serait injecter une commande AM.PDP
                return false;
            }
            $out .= "$k=$v\r\n";
        }
        if (!is_resource($stream) || fwrite($stream, $out . "\r\n") === false) {
            return false;
        }
        $reply = '';
        while (($line = fgets($stream)) !== false && trim($line) !== '') {
            $reply .= $line;
        }
        fclose($stream);
        return str_contains($reply, 'setreply=250');
    }

    /** @return string[] adresses des destinataires du message */
    private static function recipients(PDO $pdo, string $mailId): array
    {
        $st = $pdo->prepare('SELECT r.email FROM msgrcpt mr JOIN maddr r ON r.id = mr.rid WHERE mr.mail_id = ?');
        $st->execute([$mailId]);
        return array_map(fn ($e) => self::text($e), $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Chaîne d'octets Amavis -> UTF-8 valide (décodage MIME des en-têtes si besoin). */
    public static function text(mixed $v): string
    {
        $s = (string) $v;
        if (str_contains($s, '=?')) {
            $s = mb_decode_mimeheader($s);
        }
        return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
    }
}
