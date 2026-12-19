<?php
declare(strict_types=1);

use App\App;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

final class MaintenanceTest extends TestCase
{
    private PDO $amavis;
    private int $now;

    protected function setUp(): void
    {
        $_SESSION = ['username' => 'root@a.fr', 'role' => 'global', 'domains' => []];
        $this->now = time();
        $d = fn (int $days) => $this->now - $days * 86400;
        // Sous-ensemble du vrai schéma amavisd (v2/amavisd.sql)
        $this->amavis = new PDO('sqlite::memory:');
        $this->amavis->exec('CREATE TABLE maddr (id INTEGER PRIMARY KEY, email TEXT);
            CREATE TABLE msgs (mail_id TEXT PRIMARY KEY, time_num INT, content TEXT, sid INT);
            CREATE TABLE msgrcpt (mail_id TEXT, rid INT);
            CREATE TABLE quarantine (mail_id TEXT, chunk_ind INT, mail_text TEXT);
            INSERT INTO maddr VALUES (1,"a@x"),(2,"b@x"),(3,"orphelin@x");');
        $ins = $this->amavis->prepare('INSERT INTO msgs VALUES (?,?,?,?)');
        foreach ([
            ['q_vieux_S', $d(20), 'S', 1],            // spam en quarantaine, 20 j : purgé à 14 j, pas à 30 j
            ['q_vieux_V', $d(20), 'V', 1],            // virus, 20 j
            ['q_recent', $d(2), 'S', 1],              // récent : gardé
            ['livre_vieux', $d(40), 's', 1],          // spam LIVRÉ (s minuscule) : jamais purgé
            ['propre_vieux', $d(40), 'C', 2],         // propre : gardé
            ['inacheve_vieux', $this->now - 7200, null, 2], // jamais terminé, > 1 h : supprimé
            ['inacheve_recent', $this->now - 60, null, 2],  // en cours, < 1 h : gardé
        ] as $row) {
            $ins->execute($row);
        }
        $this->amavis->exec('INSERT INTO msgrcpt VALUES ("q_vieux_S",2),("q_vieux_V",2),("q_recent",2),("livre_vieux",2),("propre_vieux",1),("inacheve_vieux",1),("inacheve_recent",1),("fantome",2)');
        $this->amavis->exec('INSERT INTO quarantine VALUES ("q_vieux_S",0,"x"),("q_vieux_V",0,"x"),("q_recent",0,"x"),("fantome",0,"x")');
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

    private function ids(string $table, string $col = 'mail_id'): array
    {
        return array_map('strval', $this->amavis->query("SELECT DISTINCT $col FROM $table ORDER BY $col")->fetchAll(PDO::FETCH_COLUMN));
    }

    private function rows(string $table): int
    {
        return (int) $this->amavis->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }

    public function testOnlyGlobalAdmin(): void
    {
        $_SESSION = [];
        $this->assertSame(401, $this->call('GET', '/api/maintenance')[0]);
        foreach (['domain', 'user'] as $role) {
            $_SESSION = ['username' => 'u@a.fr', 'role' => $role, 'domains' => ['a.fr']];
            $this->assertSame(403, $this->call('GET', '/api/maintenance')[0]);
            $this->assertSame(403, $this->call('POST', '/api/maintenance', ['tasks' => ['logs']])[0]);
        }
        $this->assertSame(8, $this->rows('msgrcpt')); // rien supprimé
    }

    public function testPreviewChangesNothing(): void
    {
        [$c, $b] = $this->call('GET', '/api/maintenance?days=14');
        $this->assertSame(200, $c);
        $this->assertSame([14, 1, 2], [$b['days'], $b['unfinished'], $b['quarantined']]);
        $this->assertSame(['msgrcpt' => 1, 'quarantine' => 1, 'maddr' => 1], $b['orphans']); // fantome / orphelin@x
        $this->assertSame(0, $this->call('GET', '/api/maintenance?days=30')[1]['quarantined']); // 20 j < 30 j
        $this->assertSame([7, 8, 4, 3], [$this->rows('msgs'), $this->rows('msgrcpt'), $this->rows('quarantine'), $this->rows('maddr')]);
    }

    public function testLogsOnlyDeletesUnfinishedAndOrphans(): void
    {
        [$c, $b] = $this->call('POST', '/api/maintenance', ['tasks' => ['logs']]);
        $this->assertSame(200, $c);
        $this->assertSame([1, 0], [$b['deleted']['unfinished'], $b['deleted']['quarantined']]);
        $this->assertNotContains('inacheve_vieux', $this->ids('msgs'));
        $this->assertContains('inacheve_recent', $this->ids('msgs'));      // en cours : gardé
        $this->assertContains('q_vieux_S', $this->ids('msgs'));            // quarantaine non demandée : gardée
        $this->assertNotContains('fantome', $this->ids('msgrcpt'));        // orphelin supprimé
        $this->assertNotContains('inacheve_vieux', $this->ids('msgrcpt')); // son destinataire part avec lui
        $this->assertNotContains('fantome', $this->ids('quarantine'));
    }

    public function testQuarantinePurgeRespectsRetentionAndCase(): void
    {
        [, $b] = $this->call('POST', '/api/maintenance', ['tasks' => ['quarantine'], 'days' => 14]);
        $this->assertSame(2, $b['deleted']['quarantined']);
        $left = $this->ids('msgs');
        $this->assertNotContains('q_vieux_S', $left);
        $this->assertNotContains('q_vieux_V', $left);
        $this->assertContains('q_recent', $left);
        $this->assertContains('livre_vieux', $left);    // 's' minuscule : jamais touché
        $this->assertContains('propre_vieux', $left);
        $this->assertContains('inacheve_vieux', $left); // tâche "logs" non demandée
        $this->assertSame(['q_recent'], $this->ids('quarantine')); // blocs liés + orphelin supprimés
        $this->assertSame(['a@x', 'b@x'], $this->ids('maddr', 'email')); // orphelin@x supprimé
    }

    public function testShorterRetentionPurgesMore(): void
    {
        $this->amavis->exec('UPDATE msgs SET time_num = ' . ($this->now - 10 * 86400) . ' WHERE mail_id = "q_recent"');
        $this->assertSame(3, $this->call('POST', '/api/maintenance', ['tasks' => ['quarantine'], 'days' => 7])[1]['deleted']['quarantined']);
    }

    public function testAuditPurgeKeepsLastYearAndLogsItself(): void
    {
        $this->amavis->exec('CREATE TABLE postvis_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT, actor TEXT, role TEXT, action TEXT, target TEXT, detail TEXT, ip TEXT)');
        $ins = $this->amavis->prepare('INSERT INTO postvis_audit (ts, action) VALUES (?, ?)');
        $ins->execute([date('Y-m-d H:i:s', $this->now - 400 * 86400), 'vieux']);
        $ins->execute([date('Y-m-d H:i:s', $this->now - 364 * 86400), 'recent']);
        $this->assertSame([365, 1], [$this->call('GET', '/api/maintenance')[1]['audit_days'], $this->call('GET', '/api/maintenance')[1]['audit']]);

        $this->assertSame(1, $this->call('POST', '/api/maintenance', ['tasks' => ['audit']])[1]['deleted']['audit']);
        $this->assertSame(['recent', 'maintenance'], $this->amavis->query('SELECT action FROM postvis_audit ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
        $this->assertSame(0, $this->call('GET', '/api/maintenance')[1]['audit']);
    }

    public function testPreviewWithoutAuditTable(): void
    {
        $this->assertSame(0, $this->call('GET', '/api/maintenance')[1]['audit']); // table absente : pas d'erreur
    }

    public function testValidation(): void
    {
        foreach ([[], ['tasks' => []], ['tasks' => ['tout']], ['tasks' => ['logs', 'drop']], ['tasks' => 'logs'],
                  ['tasks' => ['quarantine'], 'days' => 0], ['tasks' => ['quarantine'], 'days' => '14'], ['tasks' => ['quarantine'], 'days' => 3650]] as $bad) {
            $this->assertSame(422, $this->call('POST', '/api/maintenance', $bad)[0], json_encode($bad));
        }
        $this->assertSame(7, $this->rows('msgs')); // rien supprimé
    }
}
