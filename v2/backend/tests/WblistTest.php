<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class WblistTest extends TestCase
{
    private PDO $amavis;

    protected function setUp(): void
    {
        $_SESSION = [];
        // Sous-ensemble des colonnes du vrai schéma (v2/amavisd.sql)
        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, priority INT, email TEXT);
            CREATE TABLE mailaddr (id INTEGER PRIMARY KEY, priority INT, email TEXT);
            CREATE TABLE wblist (rid INT, sid INT, wb TEXT, PRIMARY KEY (rid, sid));
            INSERT INTO users VALUES (1,0,"@."),(2,7,"u@x.fr"),(3,7,"v@x.fr"),(4,7,"b@other.org");
            INSERT INTO mailaddr VALUES (1,9,"spam@evil.com"),(2,9,"ok@ok.com");
            INSERT INTO wblist VALUES (1,1,"B"),(2,1,"B"),(3,1,"B"),(4,1,"B"),(2,2,"W");');
    }

    private function as(string $role, array $domains = [], string $user = 'u@x.fr'): void
    {
        $_SESSION = ['username' => $user, 'role' => $role, 'domains' => $domains];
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

    private function recipients(string $q = ''): array
    {
        [, $rows] = $this->call('GET', '/api/wblist' . $q);
        return array_column($rows, 'recipient');
    }

    public function testRequiresLogin(): void
    {
        $this->assertSame(401, $this->call('GET', '/api/wblist')[0]);
    }

    public function testScopeByRole(): void
    {
        $this->as('global');
        $this->assertSame(['@.', 'b@other.org', 'u@x.fr', 'v@x.fr'], $this->recipients());

        $this->as('domain', ['x.fr']);
        $this->assertSame(['u@x.fr', 'v@x.fr'], $this->recipients());

        $this->as('user');
        $this->assertSame(['u@x.fr'], $this->recipients());
        $this->assertSame(['u@x.fr'], $this->recipients('?wb=W'));
    }

    public function testFilterAppliesBeforePagination(): void
    {
        $this->as('global');
        // 'v@x.fr' est le dernier destinataire : hors de la première page d'une ligne sans filtre.
        $this->assertSame(['v@x.fr'], $this->recipients('?limit=1&q=V%40X'));
        $this->assertSame(['@.', 'b@other.org', 'u@x.fr', 'v@x.fr'], $this->recipients('?q=evil'));
        $this->assertSame([], $this->recipients('?q=%25')); // '%' saisi n'est pas un joker

        $this->as('domain', ['x.fr']);
        $this->assertSame(['u@x.fr', 'v@x.fr'], $this->recipients('?q=evil')); // la portée reste appliquée
    }

    public function testAddCreatesSenderAndUpdatesType(): void
    {
        $this->as('user');
        $this->assertSame(201, $this->call('POST', '/api/wblist', ['recipient' => 'u@x.fr', 'sender' => 'New@Bad.com', 'wb' => 'B'])[0]);
        $this->assertSame(1, (int) $this->amavis->query("SELECT COUNT(*) FROM mailaddr WHERE email = 'new@bad.com'")->fetchColumn());
        // même couple : le type est mis à jour, pas de doublon
        $this->call('POST', '/api/wblist', ['recipient' => 'u@x.fr', 'sender' => 'new@bad.com', 'wb' => 'W']);
        $this->assertSame(1, (int) $this->amavis->query("SELECT COUNT(*) FROM wblist WHERE wb = 'W' AND sid = 3")->fetchColumn());
    }

    public function testCannotWriteOutsideScope(): void
    {
        $this->as('user');
        $this->assertSame(403, $this->call('POST', '/api/wblist', ['recipient' => 'v@x.fr', 'sender' => 'a@b.c', 'wb' => 'B'])[0]);
        $this->assertSame(403, $this->call('POST', '/api/wblist', ['recipient' => '@.', 'sender' => 'a@b.c', 'wb' => 'B'])[0]);
        $this->as('domain', ['x.fr']);
        $this->assertSame(403, $this->call('POST', '/api/wblist', ['recipient' => 'b@other.org', 'sender' => 'a@b.c', 'wb' => 'B'])[0]);
    }

    public function testInvalidInput(): void
    {
        $this->as('global');
        $this->assertSame(422, $this->call('POST', '/api/wblist', ['recipient' => 'u@x.fr', 'sender' => 'a@b.c', 'wb' => 'X'])[0]);
        $this->assertSame(404, $this->call('POST', '/api/wblist', ['recipient' => 'nobody@x.fr', 'sender' => 'a@b.c', 'wb' => 'B'])[0]);
    }

    public function testDeleteRespectsScope(): void
    {
        $this->as('user');
        $this->assertSame(404, $this->call('DELETE', '/api/wblist/3/1')[0]); // v@x.fr : hors portée
        $this->assertSame(1, (int) $this->amavis->query('SELECT COUNT(*) FROM wblist WHERE rid = 3')->fetchColumn());
        $this->assertSame(['deleted' => 1], $this->call('DELETE', '/api/wblist/2/1')[1]);
    }
}
