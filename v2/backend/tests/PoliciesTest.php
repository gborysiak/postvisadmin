<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class PoliciesTest extends TestCase
{
    private PDO $amavis;

    protected function setUp(): void
    {
        $_SESSION = ['username' => 'admin@x.fr', 'role' => 'global', 'domains' => []];
        // Sous-ensemble du vrai schéma policy (v2/amavisd.sql) + une colonne que l'API ne doit jamais toucher.
        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE policy (id INTEGER PRIMARY KEY AUTOINCREMENT, policy_name TEXT NOT NULL UNIQUE,
            virus_lover TEXT, spam_lover TEXT, banned_files_lover TEXT, bad_header_lover TEXT,
            bypass_virus_checks TEXT, bypass_spam_checks TEXT, bypass_banned_checks TEXT, bypass_header_checks TEXT,
            warnvirusrecip TEXT, warnbannedrecip TEXT, warnbadhrecip TEXT, spam_modifies_subj TEXT,
            spam_tag_level REAL, spam_tag2_level REAL, spam_kill_level REAL, spam_dsn_cutoff_level REAL, spam_quarantine_cutoff_level REAL,
            message_size_limit INT, spam_subject_tag2 TEXT, spam_quarantine_to TEXT);
            CREATE TABLE users (id INTEGER PRIMARY KEY, policy_id INT, email TEXT);
            INSERT INTO policy (policy_name, spam_lover, spam_tag2_level, message_size_limit, spam_quarantine_to) VALUES ("Default","N",6.2,0,"spam-quarantine"),("Strict","N",4,1000,NULL);
            INSERT INTO users VALUES (1,1,"a@x.fr"),(2,1,"b@x.fr");');
    }

    private function call(string $method, string $uri, ?array $body = null): array
    {
        $app = App::create(fn () => new PDO('sqlite::memory:'), fn () => $this->amavis);
        $q = (new ServerRequestFactory())->createServerRequest($method, $uri);
        if ($body !== null) {
            $q = $q->withParsedBody($body);
        }
        $r = $app->handle($q);
        return [$r->getStatusCode(), json_decode((string) $r->getBody(), true)];
    }

    public function testOnlyGlobalAdmin(): void
    {
        $_SESSION = [];
        $this->assertSame(401, $this->call('GET', '/api/policies')[0]);
        foreach (['domain', 'user'] as $role) {
            $_SESSION = ['username' => 'u@x.fr', 'role' => $role, 'domains' => ['x.fr']];
            $this->assertSame(403, $this->call('GET', '/api/policies')[0]);
            $this->assertSame(403, $this->call('PUT', '/api/policies/1', ['spam_lover' => 'Y'])[0]);
            $this->assertSame(403, $this->call('POST', '/api/policies', ['policy_name' => 'X'])[0]);
        }
    }

    public function testListWithUserCount(): void
    {
        [, $b] = $this->call('GET', '/api/policies');
        $this->assertSame([['id' => 1, 'name' => 'Default', 'users' => 2], ['id' => 2, 'name' => 'Strict', 'users' => 0]], $b);
    }

    public function testDetail(): void
    {
        [$c, $b] = $this->call('GET', '/api/policies/1');
        $this->assertSame(200, $c);
        $this->assertSame([1, 'Default', 'N', 6.2, 0], [$b['id'], $b['policy_name'], $b['spam_lover'], $b['spam_tag2_level'], $b['message_size_limit']]);
        $this->assertArrayNotHasKey('spam_quarantine_to', $b); // hors champs éditables
        $this->assertSame(404, $this->call('GET', '/api/policies/99')[0]);
    }

    public function testPartialUpdateKeepsOtherColumns(): void
    {
        $this->assertSame(200, $this->call('PUT', '/api/policies/1', ['spam_lover' => 'Y', 'spam_kill_level' => 20, 'spam_subject_tag2' => null])[0]);
        [, $b] = $this->call('GET', '/api/policies/1');
        $this->assertEquals(['Y', 20, 6.2], [$b['spam_lover'], $b['spam_kill_level'], $b['spam_tag2_level']]); // JSON : 20 == 20.0
        $this->assertSame('spam-quarantine', $this->amavis->query('SELECT spam_quarantine_to FROM policy WHERE id=1')->fetchColumn());
    }

    public function testUpdateWithSameValuesIsStillOk(): void
    {
        $this->assertSame(200, $this->call('PUT', '/api/policies/1', ['spam_lover' => 'N'])[0]);
        $this->assertSame(404, $this->call('PUT', '/api/policies/99', ['spam_lover' => 'N'])[0]);
    }

    public function testValidation(): void
    {
        foreach ([['spam_lover' => 'yes'], ['spam_tag_level' => 'abc'], ['message_size_limit' => -1], ['message_size_limit' => 1.5],
                  ['policy_name' => '  '], ['policy_name' => str_repeat('a', 256)], ['spam_subject_tag2' => str_repeat('a', 65)], []] as $bad) {
            $this->assertSame(422, $this->call('PUT', '/api/policies/1', $bad)[0], json_encode($bad));
        }
        $this->assertSame('N', $this->call('GET', '/api/policies/1')[1]['spam_lover']);
    }

    public function testNonEditableFieldsRejected(): void
    {
        $this->assertSame(422, $this->call('PUT', '/api/policies/1', ['id' => 5, 'spam_quarantine_to' => 'x'])[0]); // rien d'éditable
        $this->assertSame('spam-quarantine', $this->amavis->query('SELECT spam_quarantine_to FROM policy WHERE id=1')->fetchColumn());
    }

    public function testCreateAndDuplicate(): void
    {
        [$c, $b] = $this->call('POST', '/api/policies', ['policy_name' => ' Nouvelle ', 'spam_lover' => 'N', 'spam_tag_level' => -999]);
        $this->assertSame(201, $c);
        $this->assertSame('Nouvelle', $this->call('GET', '/api/policies/' . $b['id'])[1]['policy_name']);
        $this->assertSame([409, ['error' => 'duplicate']], $this->call('POST', '/api/policies', ['policy_name' => 'Nouvelle']));
        $this->assertSame(409, $this->call('PUT', '/api/policies/2', ['policy_name' => 'Default'])[0]);
        $this->assertSame(422, $this->call('POST', '/api/policies', ['spam_lover' => 'N'])[0]); // nom obligatoire
    }
}
