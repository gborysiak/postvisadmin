<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

// Refuse un identifiant de session non émis par le serveur.
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => ($_ENV['APP_ENV'] ?? '') === 'prod']);
session_start();
// Inactivité de 2 h = session expirée (le ramasse-miettes PHP ne le garantit pas, surtout sous Debian).
if (isset($_SESSION['seen']) && time() - $_SESSION['seen'] > 7200) {
    $_SESSION = [];
}
if (!empty($_SESSION['username'])) {
    $_SESSION['seen'] = time();
}

$connect = fn (string $db) => new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['DB_HOST'], $db),
    $_ENV['DB_USER'],
    $_ENV['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

// Libération de quarantaine : socket AM.PDP d'Amavis (ex. 127.0.0.1:9998). Absent = libération désactivée.
$pdp = empty($_ENV['AMAVIS_PDP']) ? null : function () {
    $s = @stream_socket_client('tcp://' . $_ENV['AMAVIS_PDP'], $errno, $err, 5);
    if ($s) {
        stream_set_timeout($s, 10);
    }
    return $s;
};

// Dossier du limiteur de connexions (THROTTLE_DIR, à placer hors de la racine web ; défaut : dossier temporaire).
$throttle = new App\Throttle(($_ENV['THROTTLE_DIR'] ?? '') ?: sys_get_temp_dir() . '/postvis-throttle');

App\App::create(fn () => $connect($_ENV['AUTH_DB']), fn () => $connect($_ENV['POSTFIX_DB']), $pdp, $throttle, ($_ENV['APP_ORIGIN'] ?? '') ?: null, true)->run();
