<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Journal d'audit, rôles dynamiques, une seule décision par message en quarantaine. */
final class AuditTest extends TestCase
{
    private PDO $vmail;
    private PDO $amavis;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->vmail = new PDO('sqlite::memory:');
        $this->vmail->exec('CREATE TABLE mailbox (username TEXT, password TEXT, isadmin INT, isglobaladmin INT, domain TEXT, active INT, expired TEXT);
            CREATE TABLE domain_admins (username TEXT, domain TEXT, active INT);
            CREATE TABLE domain (domain TEXT PRIMARY KEY, description TEXT DEFAULT "", aliases INT DEFAULT 0, mailboxes INT DEFAULT 0, maxquota INT DEFAULT 0, quota INT DEFAULT 0, active INT DEFAULT 1, created TEXT, modified TEXT);');
        $st = $this->vmail->prepare('INSERT INTO mailbox VALUES (?, ?, ?, ?, ?, ?, ?)');
        $hash = password_hash('secret', PASSWORD_DEFAULT);
        $st->execute(['boss@x.fr', $hash, 1, 1, 'x.fr', 1, '9999-12-31 00:00:00']);
        $st->execute(['joe@x.fr', $hash, 0, 0, 'x.fr', 1, '9999-12-31 00:00:00']);

        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE postvis_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT, actor TEXT, role TEXT, action TEXT, target TEXT, detail TEXT, ip TEXT);
            CREATE TABLE maddr (id INTEGER PRIMARY KEY, email TEXT);
            CREATE TABLE msgs (mail_id TEXT PRIMARY KEY, secret_id TEXT, partition_tag INT, time_num INT, size INT, content TEXT, spam_level REAL, subject TEXT, sid INT);
            CREATE TABLE msgrcpt (mail_id TEXT, rid INT, rs TEXT);
            CREATE TABLE quarantine (mail_id TEXT, chunk_ind INT, mail_text TEXT);
            INSERT INTO maddr VALUES (1,"bad@evil.com"),(2,"joe@x.fr");
            INSERT INTO msgs VALUES ("m1","s1",0,1700000100,1,"S",9.0,"x",1);
            INSERT INTO msgrcpt VALUES ("m1",2," ");');
    }

    private function call(string $method, string $uri, array $body = [], bool $live = false, ?callable $pdp = null): array
    {
        $app = App::create(fn () => $this->vmail, fn () => $this->amavis, $pdp, null, null, $live);
        $q = (new ServerRequestFactory())->createServerRequest($method, $uri, ['REMOTE_ADDR' => '203.0.113.7'])->withParsedBody($body);
        $r = $app->handle($q);
        return [$r->getStatusCode(), json_decode((string) $r->getBody(), true)];
    }

    private function as(string $user, string $role): void
    {
        $_SESSION = ['username' => $user, 'role' => $role, 'domains' => ['x.fr']];
    }

    private function actions(): array
    {
        return $this->amavis->query('SELECT action FROM postvis_audit ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testLoginsAreLogged(): void
    {
        $this->call('POST', '/api/login', ['username' => 'joe@x.fr', 'password' => 'faux']);
        $this->call('POST', '/api/login', ['username' => 'joe@x.fr', 'password' => 'secret']);
        $this->assertSame(['login_fail', 'login_ok'], $this->actions());
        $row = $this->amavis->query('SELECT actor, ip, detail FROM postvis_audit LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['actor' => 'joe@x.fr', 'ip' => '203.0.113.7', 'detail' => null], $row);
    }

    public function testNoPasswordEverStored(): void
    {
        $this->call('POST', '/api/login', ['username' => 'joe@x.fr', 'password' => 'motdepassesecret']);
        $this->assertStringNotContainsString('motdepassesecret', json_encode($this->amavis->query('SELECT * FROM postvis_audit')->fetchAll()));
    }

    public function testAdminActionsAreLogged(): void
    {
        $this->as('boss@x.fr', 'global');
        $this->call('POST', '/api/domains', ['domain' => 'neuf.fr']);
        $this->assertSame(['domain_create'], $this->actions());
        $row = $this->amavis->query('SELECT actor, role, target FROM postvis_audit')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['actor' => 'boss@x.fr', 'role' => 'global', 'target' => 'neuf.fr'], $row);
    }

    public function testViewIsGlobalAdminOnly(): void
    {
        $this->as('joe@x.fr', 'user');
        $this->assertSame(403, $this->call('GET', '/api/audit')[0]);
        $this->as('da@x.fr', 'domain');
        $this->assertSame(403, $this->call('GET', '/api/audit')[0]);
        $_SESSION = [];
        $this->assertSame(401, $this->call('GET', '/api/audit')[0]);
    }

    public function testViewFiltersAndPaginates(): void
    {
        $this->as('boss@x.fr', 'global');
        $this->call('POST', '/api/domains', ['domain' => 'a.fr']);
        $this->call('POST', '/api/domains', ['domain' => 'b.fr']);
        $this->call('POST', '/api/maintenance', ['tasks' => ['logs']]);
        [$code, $b] = $this->call('GET', '/api/audit');
        $this->assertSame(200, $code);
        $this->assertSame(3, $b['total']);
        $this->assertSame('maintenance', $b['items'][0]['action']); // plus récent d'abord
        $this->assertSame(['domain_create', 'maintenance'], $b['actions']);
        $this->assertSame(2, $this->call('GET', '/api/audit?action=domain_create')[1]['total']);
        $this->assertSame(1, $this->call('GET', '/api/audit?q=b.fr')[1]['total']);
        $this->assertSame(0, $this->call('GET', '/api/audit?q=%25')[1]['total']); // % littéral, pas un joker
    }

    public function testViewReportsMissingTable(): void
    {
        $this->amavis->exec('DROP TABLE postvis_audit');
        $this->as('boss@x.fr', 'global');
        $this->assertSame([503, ['error' => 'audit_table_missing']], $this->call('GET', '/api/audit'));
    }

    public function testMissingTableNeverBlocksActions(): void
    {
        $this->amavis->exec('DROP TABLE postvis_audit');
        $this->as('boss@x.fr', 'global');
        $this->assertSame(201, $this->call('POST', '/api/domains', ['domain' => 'neuf.fr'])[0]);
    }

    public function testRoleChangesApplyImmediately(): void
    {
        $this->as('boss@x.fr', 'global');
        $this->assertSame(200, $this->call('GET', '/api/audit', [], true)[0]);
        $this->vmail->exec("UPDATE mailbox SET isadmin = 0, isglobaladmin = 0 WHERE username = 'boss@x.fr'");
        $this->assertSame(403, $this->call('GET', '/api/audit', [], true)[0]); // rétrogradé : plus d'accès, sans reconnexion
        $this->assertSame('user', $_SESSION['role']);
    }

    public function testPromotionAppliesImmediately(): void
    {
        $this->as('joe@x.fr', 'user');
        $this->assertSame(403, $this->call('GET', '/api/audit', [], true)[0]);
        $this->vmail->exec("UPDATE mailbox SET isadmin = 1, isglobaladmin = 1 WHERE username = 'joe@x.fr'");
        $this->assertSame(200, $this->call('GET', '/api/audit', [], true)[0]);
    }

    public function testDisabledOrDeletedAccountLosesSession(): void
    {
        $this->as('joe@x.fr', 'user');
        $this->vmail->exec("UPDATE mailbox SET active = 0 WHERE username = 'joe@x.fr'");
        $this->assertSame(401, $this->call('GET', '/api/wblist', [], true)[0]);
        $this->assertSame([], $_SESSION);

        $this->as('boss@x.fr', 'global');
        $this->vmail->exec("DELETE FROM mailbox WHERE username = 'boss@x.fr'");
        $this->assertSame(401, $this->call('GET', '/api/audit', [], true)[0]);
    }

    public function testExpiredAccountLosesSession(): void
    {
        $this->as('joe@x.fr', 'user');
        $this->vmail->exec("UPDATE mailbox SET expired = '2000-01-01 00:00:00' WHERE username = 'joe@x.fr'");
        $this->assertSame(401, $this->call('GET', '/api/wblist', [], true)[0]);
    }

    public function testQuarantineActsOnlyOnce(): void
    {
        $this->as('joe@x.fr', 'user');
        $calls = 0;
        $servers = []; // les extrémités « Amavis » doivent rester ouvertes pendant la requête
        $pdp = function () use (&$calls, &$servers) {
            $calls++;
            [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $servers[] = $server;
            fwrite($server, "setreply=250 2.5.0 Ok\r\n\r\n");
            return $client;
        };
        $this->assertSame(200, $this->call('POST', '/api/quarantine/m1/release', [], false, $pdp)[0]);
        $this->assertSame([409, ['error' => 'already_processed']], $this->call('POST', '/api/quarantine/m1/release', [], false, $pdp));
        $this->assertSame(409, $this->call('POST', '/api/quarantine/m1/delete')[0]); // pas non plus supprimable après libération
        $this->assertSame(1, $calls, 'Amavis ne reçoit qu\'une seule demande de libération');
        $this->assertSame(['quarantine_release'], $this->actions());
    }
}
