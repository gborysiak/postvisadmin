<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class AppTest extends TestCase
{
    private function app(): Slim\App
    {
        $pdo = new PDO('sqlite::memory:');
        // Sous-ensemble des colonnes du vrai schéma iRedMail (v2/vmail.sql)
        $pdo->exec('CREATE TABLE mailbox (username TEXT, password TEXT, isadmin INT, isglobaladmin INT, domain TEXT, active INT, expired TEXT)');
        $pdo->exec('CREATE TABLE domain_admins (username TEXT, domain TEXT, active INT)');
        $h = password_hash('secret', PASSWORD_DEFAULT);
        $ins = $pdo->prepare('INSERT INTO mailbox VALUES (?,?,?,?,?,?,?)');
        foreach ([
            ['a@x.fr', 1, 1, 'x.fr', 1, '9999-12-31 00:00:00'],
            ['da@x.fr', 1, 0, 'x.fr', 1, '9999-12-31 00:00:00'],
            ['u@x.fr', 0, 0, 'x.fr', 1, '9999-12-31 00:00:00'],
            ['off@x.fr', 0, 0, 'x.fr', 0, '9999-12-31 00:00:00'],
            ['old@x.fr', 0, 0, 'x.fr', 1, '2020-01-01 00:00:00'],
        ] as [$u, $a, $g, $d, $act, $exp]) {
            $ins->execute([$u, $h, $a, $g, $d, $act, $exp]);
        }
        $pdo->exec("INSERT INTO domain_admins VALUES ('da@x.fr','x.fr',1), ('da@x.fr','y.fr',1), ('da@x.fr','z.fr',0)");
        return App::create(fn () => $pdo);
    }

    private function login(string $u, string $p): Psr\Http\Message\ResponseInterface
    {
        $q = (new ServerRequestFactory())->createServerRequest('POST', '/api/login')
            ->withParsedBody(['username' => $u, 'password' => $p]);
        return $this->app()->handle($q);
    }

    public function testHealth(): void
    {
        $r = $this->app()->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/health'));
        $this->assertSame(200, $r->getStatusCode());
    }

    public function testLoginOk(): void
    {
        $this->assertSame(200, $this->login('a@x.fr', 'secret')->getStatusCode());
    }

    public function testLoginBadPassword(): void
    {
        $this->assertSame(401, $this->login('a@x.fr', 'nope')->getStatusCode());
    }

    public function testDisabledAccountRejected(): void // le bug `$active = 0` de l'ancienne appli
    {
        $this->assertSame(401, $this->login('off@x.fr', 'secret')->getStatusCode());
    }

    public function testExpiredAccountRejected(): void
    {
        $this->assertSame(401, $this->login('old@x.fr', 'secret')->getStatusCode());
    }

    public function testRoles(): void
    {
        $body = fn (string $u) => json_decode((string) $this->login($u, 'secret')->getBody(), true);
        $this->assertSame('global', $body('a@x.fr')['role']);
        $this->assertSame('user', $body('u@x.fr')['role']);
        $da = $body('da@x.fr');
        $this->assertSame('domain', $da['role']);
        $this->assertSame(['x.fr', 'y.fr'], $da['domains']); // z.fr inactif exclu
    }
}
