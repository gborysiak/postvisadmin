<?php
declare(strict_types=1);

use App\App;
use App\Quarantine;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class QuarantineTest extends TestCase
{
    private PDO $amavis;

    private const RAW = "Received: from mx.evil.com by mail.x.fr; Mon, 1 Jan 2024 10:00:00 +0000\r\n"
        . "From: Bad Guy <bad@evil.com>\r\nTo: u@x.fr\r\nSubject: =?UTF-8?B?w6l0w6k=?=\r\n"
        . "Date: Mon, 1 Jan 2024 10:00:00 +0000\r\nMessage-ID: <1@evil.com>\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n\r\nAchetez maintenant !\r\n";

    protected function setUp(): void
    {
        $_SESSION = [];
        // Sous-ensemble des colonnes du vrai schéma (v2/amavisd.sql)
        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE maddr (id INTEGER PRIMARY KEY, email TEXT);
            CREATE TABLE msgs (mail_id TEXT PRIMARY KEY, secret_id TEXT, partition_tag INT, time_num INT, size INT, content TEXT, spam_level REAL, subject TEXT, sid INT);
            CREATE TABLE msgrcpt (mail_id TEXT, rid INT, rs TEXT);
            CREATE TABLE quarantine (mail_id TEXT, chunk_ind INT, mail_text TEXT);
            INSERT INTO maddr VALUES (1,"bad@evil.com"),(2,"u@x.fr"),(3,"v@x.fr"),(4,"b@other.org");
            INSERT INTO msgs VALUES
              ("m1","sec1",0,1700000100,2048,"S",12.34,"Promo =?UTF-8?B?w6l0w6k=?=",1),
              ("m2","sec2",0,1700000200,1024,"V",0.0,"Virus pour v",1),
              ("m3","sec3",0,1700000300,512,"S",8.0,"Autre domaine",1),
              ("m4","sec4",0,1700000400,512,"S",9.0,"Multi domaines",1),
              ("m5","sec5",0,1700000500,512,"S",9.0,"Deja supprime",1);
            INSERT INTO msgrcpt VALUES ("m1",2," "),("m2",3," "),("m3",4," "),("m4",2," "),("m4",4," "),("m5",2,"D");
            INSERT INTO quarantine VALUES ("m2",1,"x"),("m3",1,"x"),("m4",1,"x"),("m5",1,"x");');
        // Le message m1 est stocké en deux morceaux (chunks), comme Amavis le fait.
        $half = intdiv(strlen(self::RAW), 2);
        $ins = $this->amavis->prepare('INSERT INTO quarantine VALUES ("m1", ?, ?)');
        $ins->execute([1, substr(self::RAW, 0, $half)]);
        $ins->execute([2, substr(self::RAW, $half)]);
    }

    private function as(string $role, array $domains = [], string $user = 'u@x.fr'): void
    {
        $_SESSION = ['username' => $user, 'role' => $role, 'domains' => $domains];
    }

    private function call(string $method, string $uri, ?callable $pdp = null): array
    {
        $app = App::create(fn () => new PDO('sqlite::memory:'), fn () => $this->amavis, $pdp);
        $r = $app->handle((new ServerRequestFactory())->createServerRequest($method, $uri));
        return [$r->getStatusCode(), json_decode((string) $r->getBody(), true)];
    }

    private function ids(string $q = ''): array
    {
        [, $body] = $this->call('GET', '/api/quarantine' . $q);
        return array_column($body['items'], 'mail_id');
    }

    private function rs(string $id): string
    {
        return (string) $this->amavis->query("SELECT rs FROM msgrcpt WHERE mail_id = '$id' LIMIT 1")->fetchColumn();
    }

    public function testRequiresLogin(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/quarantine')[0]);
    }

    public function testListScopeByRole(): void
    {
        $this->as('global');
        $this->assertSame(['m4', 'm4', 'm3', 'm2', 'm1'], $this->ids()); // m4 : une ligne par destinataire ; m5 (supprimé) absent
        $this->as('domain', ['x.fr']);
        $this->assertSame(['m4', 'm2', 'm1'], $this->ids());
        $this->as('user');
        $this->assertSame(['m4', 'm1'], $this->ids());
    }

    public function testListFieldsAndSearch(): void
    {
        $this->as('user');
        [, $b] = $this->call('GET', '/api/quarantine');
        $this->assertSame(2, $b['total']);
        $m1 = $b['items'][1];
        $this->assertSame(['u@x.fr', 'bad@evil.com', 'Promo été', 1700000100, 'S', 12.3],
            [$m1['recipient'], $m1['sender'], $m1['subject'], $m1['time'], $m1['type'], $m1['score']]);
        $this->assertArrayNotHasKey('secret_id', $m1); // jamais exposé au navigateur

        $this->assertSame(['m1'], $this->ids('?field=subject&q=PROMO')); // insensible à la casse
        $this->assertSame(['m4', 'm1'], $this->ids('?field=sender&q=evil'));
        $this->assertSame([], $this->ids('?q=100%25')); // % est littéral, pas un joker
        $this->assertSame(['m4'], $this->ids('?limit=1'));
        $this->assertSame(['m1'], $this->ids('?limit=1&offset=1'));
    }

    public function testDetailParsesMessage(): void
    {
        $this->as('user');
        [$code, $d] = $this->call('GET', '/api/quarantine/m1');
        $this->assertSame(200, $code);
        $this->assertSame('été', $d['headers']['subject']);
        $this->assertStringContainsString('bad@evil.com', $d['headers']['from']);
        $this->assertStringContainsString('Achetez maintenant', $d['text']);
        $this->assertCount(1, $d['received']);
        $this->assertSame(['u@x.fr'], $d['recipients']);
    }

    public function testDetailHidesOtherUsersMessages(): void
    {
        $this->as('user');
        $this->assertSame(404, $this->call('GET', '/api/quarantine/m2')[0]); // pour v@x.fr
        $this->assertSame(404, $this->call('GET', '/api/quarantine/inconnu')[0]);
        $this->assertSame(404, $this->call('GET', '/api/quarantine/a%27b')[0]);
    }

    public function testDelete(): void
    {
        $this->as('user');
        $this->assertSame(['status' => 'deleted'], $this->call('POST', '/api/quarantine/m1/delete')[1]);
        $this->assertSame('D', $this->rs('m1'));
        $this->assertSame(['m4'], $this->ids());
    }

    public function testActionRefusedOutsideScope(): void
    {
        $this->as('user');
        $this->assertSame(404, $this->call('POST', '/api/quarantine/m2/delete')[0]);  // message d'un autre
        $this->assertSame(403, $this->call('POST', '/api/quarantine/m4/delete')[0]);  // vise aussi b@other.org
        $this->assertSame(' ', $this->rs('m2'));
        $this->assertSame(' ', $this->rs('m4'));
        $this->as('global');
        $this->assertSame(200, $this->call('POST', '/api/quarantine/m4/delete')[0]);
    }

    public function testUserCannotReleaseVirus(): void
    {
        $this->as('user', [], 'v@x.fr');
        $this->assertSame(403, $this->call('POST', '/api/quarantine/m2/release', fn () => throw new RuntimeException('Amavis ne doit pas être appelé'))[0]);
        $this->assertSame(' ', $this->rs('m2'));
        $this->as('domain', ['x.fr']); // un admin de domaine le peut
        $this->assertNotSame(403, $this->call('POST', '/api/quarantine/m2/release', fn () => null)[0]);
    }

    public function testReleaseNeedsPdp(): void
    {
        $this->as('user');
        $this->assertSame(501, $this->call('POST', '/api/quarantine/m1/release')[0]);
        $this->assertSame(' ', $this->rs('m1'));
    }

    public function testReleaseSendsAmPdpRequest(): void
    {
        $this->as('user');
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, "setreply=250 2.5.0 Ok\r\n\r\n");

        $this->assertSame(['status' => 'released'], $this->call('POST', '/api/quarantine/m1/release', fn () => $client)[1]);
        $this->assertSame(
            "request=release\r\nmail_id=m1\r\nsecret_id=sec1\r\nquar_type=Q\r\n\r\n",
            stream_get_contents($server, -1)
        );
        $this->assertSame('R', $this->rs('m1'));
    }

    public function testReleaseRefusedByAmavisKeepsMessage(): void
    {
        $this->as('user');
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, "setreply=550 5.5.0 Refused\r\n\r\n");

        $this->assertSame(502, $this->call('POST', '/api/quarantine/m1/release', fn () => $client)[0]);
        $this->assertSame(' ', $this->rs('m1'));
    }

    public function testPdpRejectsLineBreakInjection(): void
    {
        [$client] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertFalse(Quarantine::release($client, 'm1', "sec\r\nrequest=other"));
    }
}
