<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class HistoryTest extends TestCase
{
    private PDO $amavis;

    protected function setUp(): void
    {
        $_SESSION = [];
        $now = time();
        // Sous-ensemble des colonnes du vrai schéma (v2/amavisd.sql). maddr.domain est stocké À L'ENVERS par Amavis.
        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE maddr (id INTEGER PRIMARY KEY, email TEXT, domain TEXT);
            CREATE TABLE msgs (mail_id TEXT PRIMARY KEY, time_num INT, size INT, content TEXT, spam_level REAL, subject TEXT, client_addr TEXT, originating TEXT, sid INT);
            CREATE TABLE msgrcpt (mail_id TEXT, rid INT, ds TEXT);
            INSERT INTO maddr VALUES (1,"bad@evil.com","com.evil"),(2,"u@x.fr","fr.x"),(3,"v@x.fr","fr.x"),(4,"b@other.org","org.other"),(5,"ok@good.net","net.good");');
        $ins = $this->amavis->prepare('INSERT INTO msgs VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ([
            ['h1', $now - 3600, 1000, 'C', 0.5, 'Bonjour', '1.1.1.1', '', 5],
            ['h2', $now - 7200, 2000, 'S', 12.3, 'Promo', '6.6.6.6', '', 1],
            ['h3', $now - 8000, 2000, 's', 6.0, 'Soupconneux', '6.6.6.6', '', 1],
            ['h4', $now - 9000, 3000, 'V', 0.0, 'Virus', '7.7.7.7', '', 1],
            ['h5', $now - 10 * 86400, 2000, 'S', 9.0, 'Ancien', '6.6.6.6', '', 1],
            ['h6', $now - 100, 500, 'C', 0.0, 'Sortant', '', 'Y', 2],
            ['h7', $now - 50, 500, null, null, 'En cours', '', '', 1],
        ] as $row) {
            $ins->execute($row);
        }
        $this->amavis->exec('INSERT INTO msgrcpt VALUES ("h1",2,"P"),("h2",2,"D"),("h3",3,"P"),("h4",4,"D"),("h5",2,"D"),("h6",4,"P"),("h7",2," ")');
    }

    private function as(string $role, array $domains = [], string $user = 'u@x.fr'): void
    {
        $_SESSION = ['username' => $user, 'role' => $role, 'domains' => $domains];
    }

    private function get(string $uri): array
    {
        $app = App::create(fn () => new PDO('sqlite::memory:'), fn () => $this->amavis);
        $r = $app->handle((new ServerRequestFactory())->createServerRequest('GET', $uri));
        return [$r->getStatusCode(), json_decode((string) $r->getBody(), true)];
    }

    private function ids(string $q = ''): array
    {
        [, $b] = $this->get('/api/history' . $q);
        return array_column($b['items'], 'mail_id');
    }

    public function testRequiresLogin(): void
    {
        $this->assertSame(401, $this->get('/api/history')[0]);
        $this->assertSame(401, $this->get('/api/history/stats')[0]);
    }

    public function testPeriodAndInProgressExcluded(): void
    {
        $this->as('global');
        $this->assertSame(['h6', 'h1', 'h2', 'h3', 'h4'], $this->ids());          // h5 trop ancien, h7 en cours
        $this->assertSame(['h6', 'h1', 'h2', 'h3', 'h4', 'h5'], $this->ids('?days=30'));
        $this->assertSame(['h6', 'h1', 'h2', 'h3', 'h4'], $this->ids('?days=3'));   // valeur invalide -> 7 jours
        $this->assertSame(['h6'], $this->ids('?days=1&limit=1'));
    }

    public function testScopeReceivedOrSent(): void
    {
        $this->as('domain', ['x.fr']);
        $this->assertSame(['h6', 'h1', 'h2', 'h3'], $this->ids()); // h6 : envoyé par u@x.fr ; h4 : hors domaine
        $this->as('user');
        $this->assertSame(['h6', 'h1', 'h2'], $this->ids());       // pas h3 (destiné à v@x.fr)
    }

    public function testFilters(): void
    {
        $this->as('global');
        $this->assertSame(['h2', 'h3'], $this->ids('?type=spam'));   // S et s
        $this->assertSame(['h4'], $this->ids('?type=virus'));
        $this->assertSame(['h2', 'h3', 'h4'], $this->ids('?field=sender&q=EVIL'));
        $this->assertSame(['h2'], $this->ids('?field=subject&q=promo'));
        $this->assertSame(['h3'], $this->ids('?field=recipient&q=v@'));
        $this->assertSame([], $this->ids('?q=100%25'));              // % littéral
    }

    public function testRowFields(): void
    {
        $this->as('global');
        [, $b] = $this->get('/api/history?type=clean');
        $this->assertSame(2, $b['total']);
        [$out, $in] = $b['items'];
        $this->assertTrue($out['outbound']);
        $this->assertFalse($in['outbound']);
        $this->assertSame(['ok@good.net', 'u@x.fr', 'Bonjour', 'C', 'P', 0.5, 1000, '1.1.1.1'],
            [$in['sender'], $in['recipient'], $in['subject'], $in['type'], $in['delivery'], $in['score'], $in['size'], $in['ip']]);
    }

    public function testStatsGlobal(): void
    {
        $this->as('global');
        [$code, $s] = $this->get('/api/history/stats');
        $this->assertSame(200, $code);
        $this->assertSame(['clean' => 2, 'spam' => 2, 'virus' => 1, 'banned' => 0, 'other' => 0], $s['by_type']);
        $this->assertSame(5, $s['total']);

        $top = $s['top_senders'][0];
        $this->assertSame('evil.com', $top['domain']);  // domaine remis à l'endroit
        $this->assertSame([3, 2, 6.1], [$top['count'], $top['spam'], $top['score']]);

        $this->assertSame(['ip' => '6.6.6.6', 'count' => 2, 'spam' => 2], $s['top_ips'][0]);
    }

    public function testTopsSortAndSize(): void
    {
        $this->as('global');
        // good.net / 1.1.1.1 : beaucoup de mails propres ; evil.com / 6.6.6.6 : moins de mails mais du spam
        $now = time();
        for ($i = 8; $i <= 11; $i++) {
            $this->amavis->exec("INSERT INTO msgs VALUES ('h$i', " . ($now - 60) . ", 100, 'C', 0.0, 'ok', '1.1.1.1', '', 5)");
            $this->amavis->exec("INSERT INTO msgrcpt VALUES ('h$i', 2, 'P')");
        }
        $order = fn (string $q) => [array_column($this->get("/api/history/stats$q")[1]['top_senders'], 'domain'), array_column($this->get("/api/history/stats$q")[1]['top_ips'], 'ip')];

        [$d, $ip] = $order('');                  // volume par défaut
        $this->assertSame(['good.net', '1.1.1.1'], [$d[0], $ip[0]]);
        [$d, $ip] = $order('?sort=spam');
        $this->assertSame(['evil.com', '6.6.6.6'], [$d[0], $ip[0]]);
        [$d] = $order('?sort=n_importe_quoi');   // valeur inconnue -> volume
        $this->assertSame('good.net', $d[0]);

        $this->assertSame(200, $this->get('/api/history/stats?top=9999')[0]); // taille invalide -> 10, pas d'erreur
    }

    public function testStatsFollowScope(): void
    {
        $this->as('user');
        [, $s] = $this->get('/api/history/stats');
        $this->assertSame(['clean' => 2, 'spam' => 1, 'virus' => 0, 'banned' => 0, 'other' => 0], $s['by_type']);
        $this->assertSame(3, $s['total']);
    }
}
