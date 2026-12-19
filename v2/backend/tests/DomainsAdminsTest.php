<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class DomainsAdminsTest extends TestCase
{
    private PDO $vmail;

    protected function setUp(): void
    {
        $_SESSION = ['username' => 'root@a.fr', 'role' => 'global', 'domains' => []];
        // Sous-ensemble du vrai schéma vmail (v2/vmail.sql)
        $this->vmail = new PDO('sqlite::memory:');
        $this->vmail->exec('CREATE TABLE domain (domain TEXT PRIMARY KEY, description TEXT DEFAULT "", aliases INT DEFAULT 0, mailboxes INT DEFAULT 0,
                maxquota INT DEFAULT 0, created TEXT, modified TEXT, active INT DEFAULT 1);
            CREATE TABLE mailbox (username TEXT PRIMARY KEY, name TEXT DEFAULT "", domain TEXT, isadmin INT DEFAULT 0, isglobaladmin INT DEFAULT 0, active INT DEFAULT 1, modified TEXT);
            CREATE TABLE alias (address TEXT PRIMARY KEY, domain TEXT);
            CREATE TABLE domain_admins (username TEXT, domain TEXT, created TEXT, modified TEXT, active INT DEFAULT 1, PRIMARY KEY (username, domain));
            INSERT INTO domain (domain, description) VALUES ("a.fr","A"),("b.fr","B"),("vide.fr","");
            INSERT INTO mailbox (username, domain, isadmin, isglobaladmin) VALUES ("root@a.fr","a.fr",1,1),("da@a.fr","a.fr",1,0),("u@a.fr","a.fr",0,0),("v@b.fr","b.fr",0,0);
            INSERT INTO alias VALUES ("root@a.fr","a.fr");
            INSERT INTO domain_admins (username, domain) VALUES ("da@a.fr","a.fr");');
    }

    private function call(string $method, string $uri, ?array $body = null): array
    {
        $app = App::create(fn () => $this->vmail);
        $q = (new ServerRequestFactory())->createServerRequest($method, $uri);
        if ($body !== null) {
            $q = $q->withParsedBody($body);
        }
        $r = $app->handle($q);
        return [$r->getStatusCode(), json_decode((string) $r->getBody(), true)];
    }

    private function scalar(string $sql): mixed
    {
        return $this->vmail->query($sql)->fetchColumn();
    }

    private function column(string $sql): string
    {
        return implode(',', $this->vmail->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testOnlyGlobalAdmin(): void
    {
        $_SESSION = [];
        $this->assertSame(401, $this->call('GET', '/api/domains')[0]);
        $this->assertSame(401, $this->call('GET', '/api/admins')[0]);
        foreach (['domain', 'user'] as $role) {
            $_SESSION = ['username' => 'da@a.fr', 'role' => $role, 'domains' => ['a.fr']];
            foreach ([['GET', '/api/domains'], ['POST', '/api/domains'], ['DELETE', '/api/domains/a.fr'],
                      ['GET', '/api/admins'], ['PUT', '/api/admins/u@a.fr']] as [$m, $u]) {
                $this->assertSame(403, $this->call($m, $u, [])[0], "$role $m $u");
            }
        }
    }

    public function testListDomainsWithCounts(): void
    {
        [, $b] = $this->call('GET', '/api/domains');
        $this->assertSame(['a.fr', 'b.fr', 'vide.fr'], array_column($b, 'domain'));
        $this->assertSame([3, 1, 1], [$b[0]['mailboxes'], $b[0]['aliases'], $b[0]['admins']]);
        $this->assertTrue($b[0]['active']);
    }

    public function testCreateDomain(): void
    {
        [$c, $b] = $this->call('POST', '/api/domains', ['domain' => ' Neuf.Example.COM ', 'description' => 'x', 'max_quota' => 0, 'max_mailboxes' => 50]);
        $this->assertSame([201, 'neuf.example.com'], [$c, $b['domain']]);
        $this->assertSame(50, (int) $this->scalar('SELECT mailboxes FROM domain WHERE domain="neuf.example.com"'));
        $this->assertSame(409, $this->call('POST', '/api/domains', ['domain' => 'neuf.example.com'])[0]);
        // rien d'autre n'est créé (pas de boîte postmaster)
        $this->assertSame(4, (int) $this->scalar('SELECT COUNT(*) FROM mailbox'));
    }

    public function testCreateDomainValidation(): void
    {
        foreach ([[], ['domain' => 'sans-point'], ['domain' => 'a b.fr'], ['domain' => "x.fr'; DROP TABLE domain;--"], ['domain' => '-a.fr'],
                  ['domain' => 'ok.fr', 'max_quota' => -5], ['domain' => 'ok.fr', 'max_quota' => '10'], ['domain' => 'ok.fr', 'active' => 'oui']] as $bad) {
            $this->assertSame(422, $this->call('POST', '/api/domains', $bad)[0], json_encode($bad));
        }
        $this->assertSame(3, (int) $this->scalar('SELECT COUNT(*) FROM domain'));
    }

    public function testUpdateDomainPartial(): void
    {
        $this->assertSame(200, $this->call('PUT', '/api/domains/b.fr', ['active' => false, 'max_mailboxes' => 5])[0]);
        $this->assertSame(0, (int) $this->scalar('SELECT active FROM domain WHERE domain="b.fr"'));
        $this->assertSame(5, (int) $this->scalar('SELECT mailboxes FROM domain WHERE domain="b.fr"'));
        $this->assertSame('B', $this->scalar('SELECT description FROM domain WHERE domain="b.fr"')); // inchangé
        $this->assertSame(404, $this->call('PUT', '/api/domains/inconnu.fr', ['active' => true])[0]);
        $this->assertSame(422, $this->call('PUT', '/api/domains/b.fr', [])[0]);
        $this->assertSame(422, $this->call('PUT', '/api/domains/b.fr', ['max_aliases' => 1.5])[0]);
    }

    public function testDeleteRefusedWhenNotEmpty(): void
    {
        $this->assertSame([409, ['error' => 'not_empty']], $this->call('DELETE', '/api/domains/a.fr')); // boîtes
        $this->vmail->exec('DELETE FROM mailbox WHERE domain="b.fr"');
        $this->vmail->exec('INSERT INTO alias VALUES ("x@b.fr","b.fr")');
        $this->assertSame(409, $this->call('DELETE', '/api/domains/b.fr')[0]); // alias
        $this->assertSame(404, $this->call('DELETE', '/api/domains/inconnu.fr')[0]);
        $this->assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM domain WHERE domain IN ("a.fr","b.fr")'));
    }

    public function testDeleteEmptyDomainOnlyThatDomain(): void
    {
        $this->vmail->exec('INSERT INTO domain_admins (username, domain) VALUES ("da@a.fr","vide.fr")');
        $this->assertSame(200, $this->call('DELETE', '/api/domains/vide.fr')[0]);
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM domain WHERE domain="vide.fr"'));
        $this->assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM domain_admins WHERE domain="vide.fr"'));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM domain_admins WHERE domain="a.fr"')); // les autres intacts
    }

    public function testListAdmins(): void
    {
        [, $b] = $this->call('GET', '/api/admins');
        $this->assertSame([['da@a.fr', 'domain', ['a.fr']], ['root@a.fr', 'global', []]], array_map(fn ($x) => [$x['username'], $x['role'], $x['domains']], $b));
    }

    public function testCandidates(): void
    {
        $this->assertSame([], $this->call('GET', '/api/admins/candidates?q=u')[1]);               // trop court
        $this->assertSame(['u@a.fr'], array_column($this->call('GET', '/api/admins/candidates?q=u@')[1], 'username'));
        $this->assertSame(['u@a.fr', 'v@b.fr'], array_column($this->call('GET', '/api/admins/candidates?q=.fr')[1], 'username')); // admins exclus
        $this->assertSame([], $this->call('GET', '/api/admins/candidates?q=%25%25')[1]);          // % littéral
    }

    public function testGrantDomainAdmin(): void
    {
        $this->assertSame(200, $this->call('PUT', '/api/admins/u@a.fr', ['role' => 'domain', 'domains' => ['A.fr', 'b.fr', 'a.fr']])[0]);
        $this->assertSame([1, 0], [(int) $this->scalar('SELECT isadmin FROM mailbox WHERE username="u@a.fr"'), (int) $this->scalar('SELECT isglobaladmin FROM mailbox WHERE username="u@a.fr"')]);
        $this->assertSame('a.fr,b.fr', $this->column('SELECT domain FROM domain_admins WHERE username="u@a.fr" ORDER BY domain'));
        // remplacement de la liste
        $this->call('PUT', '/api/admins/u@a.fr', ['role' => 'domain', 'domains' => ['b.fr']]);
        $this->assertSame('b.fr', $this->column('SELECT domain FROM domain_admins WHERE username="u@a.fr"'));
    }

    public function testUsernameDecodedOnlyOnce(): void
    {
        $this->assertSame(200, $this->call('PUT', '/api/admins/u%40a.fr', ['role' => 'global'])[0]);       // %40 = @
        $this->assertSame(404, $this->call('PUT', '/api/admins/u%2540a.fr', ['role' => 'global'])[0]);     // %2540 = « %40 » littéral, pas @
    }

    public function testGrantValidation(): void
    {
        foreach ([[], ['role' => 'root'], ['role' => 'domain'], ['role' => 'domain', 'domains' => []], ['role' => 'domain', 'domains' => [1]],
                  ['role' => 'domain', 'domains' => ['a.fr', 'inconnu.fr']]] as $bad) {
            $this->assertSame(422, $this->call('PUT', '/api/admins/u@a.fr', $bad)[0], json_encode($bad));
        }
        $this->assertSame(0, (int) $this->scalar('SELECT isadmin FROM mailbox WHERE username="u@a.fr"'));
        $this->assertSame(404, $this->call('PUT', '/api/admins/nobody@a.fr', ['role' => 'global'])[0]);
    }

    public function testGrantGlobalThenRevoke(): void
    {
        $this->call('PUT', '/api/admins/da@a.fr', ['role' => 'global']);
        $this->assertSame(1, (int) $this->scalar('SELECT isglobaladmin FROM mailbox WHERE username="da@a.fr"'));
        $this->assertSame(200, $this->call('PUT', '/api/admins/da@a.fr', ['role' => 'none'])[0]);
        $this->assertSame([0, 0, 0], [(int) $this->scalar('SELECT isadmin FROM mailbox WHERE username="da@a.fr"'),
            (int) $this->scalar('SELECT isglobaladmin FROM mailbox WHERE username="da@a.fr"'), (int) $this->scalar('SELECT COUNT(*) FROM domain_admins WHERE username="da@a.fr"')]);
    }

    public function testCannotChangeOwnRole(): void
    {
        $this->assertSame([409, ['error' => 'self']], $this->call('PUT', '/api/admins/root@a.fr', ['role' => 'none']));
        $this->assertSame([409, ['error' => 'self']], $this->call('PUT', '/api/admins/ROOT@a.fr', ['role' => 'none'])); // casse ignorée
        $this->assertSame(1, (int) $this->scalar('SELECT isglobaladmin FROM mailbox WHERE username="root@a.fr"'));
    }
}
