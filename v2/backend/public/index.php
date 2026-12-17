<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => ($_ENV['APP_ENV'] ?? '') === 'prod']);
session_start();

App\App::create(fn () => new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['DB_HOST'], $_ENV['AUTH_DB']),
    $_ENV['DB_USER'],
    $_ENV['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
))->run();
