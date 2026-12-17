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
        $pdo->exec('CREATE TABLE mailbox (username TEXT, password TEXT, isadmin INT, domain TEXT, active INT)');
        $pdo->prepare('INSERT INTO mailbox VALUES (?,?,?,?,?)')
            ->execute(['a@x.fr', password_hash('secret', PASSWORD_DEFAULT), 1, 'x.fr', 1]);
        $pdo->prepare('INSERT INTO mailbox VALUES (?,?,?,?,?)')
            ->execute(['off@x.fr', password_hash('secret', PASSWORD_DEFAULT), 0, 'x.fr', 0]);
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
}
