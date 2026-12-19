<?php
declare(strict_types=1);

use App\App;
use App\Throttle;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Durcissement : limitation des tentatives de connexion, contrôle d'origine (CSRF), en-têtes de sécurité. */
final class SecurityTest extends TestCase
{
    private string $dir;
    private PDO $pdo;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->dir = sys_get_temp_dir() . '/postvis-throttle-test-' . bin2hex(random_bytes(4));
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->exec('CREATE TABLE mailbox (username TEXT, password TEXT, isadmin INT, isglobaladmin INT, domain TEXT, active INT, expired TEXT)');
        $this->pdo->exec('CREATE TABLE domain_admins (username TEXT, domain TEXT, active INT)');
        $st = $this->pdo->prepare('INSERT INTO mailbox VALUES (?, ?, 0, 0, ?, 1, ?)');
        $st->execute(['a@x.fr', password_hash('secret', PASSWORD_DEFAULT), 'x.fr', '9999-12-31 00:00:00']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    private function request(string $method, string $uri, array $body = [], array $headers = [], string $ip = '203.0.113.9'): Psr\Http\Message\ResponseInterface
    {
        $app = App::create(fn () => $this->pdo, null, null, new Throttle($this->dir));
        $q = (new ServerRequestFactory())->createServerRequest($method, $uri, ['REMOTE_ADDR' => $ip])->withParsedBody($body);
        foreach ($headers as $k => $v) {
            $q = $q->withHeader($k, $v);
        }
        return $app->handle($q);
    }

    private function login(string $u, string $p, string $ip = '203.0.113.9'): int
    {
        return $this->request('POST', '/api/login', ['username' => $u, 'password' => $p], [], $ip)->getStatusCode();
    }

    public function testLockoutAfterEightFailures(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->assertSame(401, $this->login('a@x.fr', 'mauvais'));
        }
        $r = $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'mauvais']);
        $this->assertSame(429, $r->getStatusCode());
        $this->assertSame('900', $r->getHeaderLine('Retry-After'));
        // même le bon mot de passe est refusé pendant le blocage (sinon la force brute reste possible)
        $this->assertSame(429, $this->login('a@x.fr', 'secret'));
    }

    public function testIredmailPasswordSchemes(): void
    {
        $salted = fn (string $algo, string $tag) => $tag . base64_encode(hash($algo, 'secret' . 'sel!', true) . 'sel!');
        $hashes = [
            $salted('sha512', '{SSHA512}'),
            $salted('sha256', '{SSHA256}'),
            $salted('sha1', '{SSHA}'),
            '{CRYPT}' . crypt('secret', '$6$abcdefgh$'),
            '{BLF-CRYPT}' . password_hash('secret', PASSWORD_BCRYPT),
        ];
        foreach ($hashes as $i => $hash) {
            $this->pdo->prepare('UPDATE mailbox SET password = ?')->execute([$hash]);
            $this->assertSame(200, $this->login('a@x.fr', 'secret', "198.51.100.$i"), $hash);
            $this->assertSame(401, $this->login('a@x.fr', 'Secret', "198.51.100.$i"), $hash);
        }
        // hash illisible, tronqué (sans sel) ou format en clair : jamais accepté, même si l'on saisit sa valeur
        foreach (['{SSHA512}%%%', '{SSHA}' . base64_encode(sha1('secret', true)), '{PLAIN}secret', 'secret', ''] as $i => $hash) {
            $this->pdo->prepare('UPDATE mailbox SET password = ?')->execute([$hash]);
            $this->assertSame(401, $this->login('a@x.fr', 'secret', "192.0.2.$i"), $hash);
        }
    }

    public function testThrottleReservesBeforeVerifying(): void
    {
        // Une tentative est comptée dès sa réservation : même sans « échec » enregistré, la 9e est refusée (rafale parallèle).
        $t = new Throttle($this->dir);
        $seen = [];
        for ($i = 0; $i < 12; $i++) {
            $seen[] = $t->hit('k', 8);
        }
        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 9, 9, 9], $seen);
        $t->undo('k');
        $this->assertSame(8, $t->hit('k', 8)); // une réussite rend sa tentative
    }

    public function testLockoutIsPerAccountAndIp(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->login('a@x.fr', 'mauvais');
        }
        $this->assertSame(200, $this->login('a@x.fr', 'secret', '198.51.100.7')); // autre IP : pas bloquée
        $this->assertSame(401, $this->login('autre@x.fr', 'mauvais'));            // autre compte, même IP : pas bloqué
    }

    public function testSuccessResetsAccountCounter(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('a@x.fr', 'mauvais');
        }
        $this->assertSame(200, $this->login('a@x.fr', 'secret'));
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(401, $this->login('a@x.fr', 'mauvais')); // repart de zéro : pas de 429 à la 6e
        }
    }

    public function testIpWideLimitStopsPasswordSpraying(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame(401, $this->login("u$i@x.fr", 'mauvais')); // 40 comptes différents, même IP
        }
        $this->assertSame(429, $this->login('u41@x.fr', 'mauvais'));
    }

    public function testUnknownAccountStillGenericError(): void
    {
        $r = $this->request('POST', '/api/login', ['username' => 'inconnu@x.fr', 'password' => 'x']);
        $this->assertSame(401, $r->getStatusCode());
        $this->assertSame('{"error":"invalid_credentials"}', (string) $r->getBody());
    }

    public function testCrossOriginWriteRefused(): void
    {
        $r = $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'secret'], ['Origin' => 'https://evil.example', 'Host' => 'admin.x.fr']);
        $this->assertSame(403, $r->getStatusCode());
        $this->assertSame('{"error":"bad_origin"}', (string) $r->getBody());
    }

    public function testSameOriginAndNoOriginAllowed(): void
    {
        $this->assertSame(200, $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'secret'], ['Origin' => 'https://admin.x.fr', 'Host' => 'admin.x.fr'])->getStatusCode());
        $this->assertSame(200, $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'secret'], ['Origin' => 'http://localhost:5173', 'Host' => 'localhost:5173'])->getStatusCode());
        $this->assertSame(200, $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'secret'])->getStatusCode()); // curl, tests
    }

    public function testAppOriginOverridesHost(): void // reverse proxy qui réécrit Host
    {
        $app = App::create(fn () => $this->pdo, null, null, new Throttle($this->dir), 'https://admin.x.fr');
        $post = fn (string $origin) => $app->handle((new ServerRequestFactory())->createServerRequest('POST', '/api/login')
            ->withParsedBody(['username' => 'a@x.fr', 'password' => 'secret'])->withHeader('Origin', $origin)->withHeader('Host', '10.0.0.5:8080'));
        $this->assertSame(200, $post('https://admin.x.fr')->getStatusCode());
        $this->assertSame(403, $post('https://evil.example')->getStatusCode());
    }

    public function testReadsAreNotBlockedByOriginCheck(): void
    {
        $r = $this->request('GET', '/api/health', [], ['Origin' => 'https://evil.example', 'Host' => 'admin.x.fr']);
        $this->assertSame(200, $r->getStatusCode()); // lecture : pas de contrôle (SameSite=Lax + pas de CORS suffisent)
    }

    public function testSecurityHeadersOnSuccessAndOnErrors(): void
    {
        foreach ([$this->request('GET', '/api/health'), $this->request('GET', '/api/inexistant'), $this->request('POST', '/api/login', ['username' => 'a@x.fr', 'password' => 'faux'])] as $r) {
            $this->assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
            $this->assertSame('DENY', $r->getHeaderLine('X-Frame-Options'));
            $this->assertSame('no-store', $r->getHeaderLine('Cache-Control'));
            $this->assertStringContainsString("default-src 'none'", $r->getHeaderLine('Content-Security-Policy'));
        }
    }
}
