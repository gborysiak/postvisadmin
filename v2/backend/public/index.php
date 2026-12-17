<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => ($_ENV['APP_ENV'] ?? '') === 'prod']);
session_start();

$connect = fn (string $db) => new PDO(
    sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['DB_HOST'], $db),
    $_ENV['DB_USER'],
    $_ENV['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

App\App::create(fn () => $connect($_ENV['AUTH_DB']), fn () => $connect($_ENV['POSTFIX_DB']))->run();
