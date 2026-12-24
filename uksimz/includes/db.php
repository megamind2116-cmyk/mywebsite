<?php

declare(strict_types=1);

/**
 * Returns a shared PDO connection to the MySQL database.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $candidates = [
        dirname(__DIR__) . '/database.local.php',
        dirname(__DIR__) . '/config/database.local.php',
        __DIR__ . '/../database.local.php',
    ];
    $configPath = null;
    foreach ($candidates as $path) {
        if (is_file($path)) {
            $configPath = $path;
            break;
        }
    }
    if ($configPath === null) {
        throw new RuntimeException(
            'Missing database.local.php (place it in public_html or public_html/config/).'
        );
    }

    $config = require $configPath;

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $config['host'],
        $config['database'],
        $config['charset'] ?? 'utf8mb4'
    );

    $pdo = new PDO($dsn, $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    // Match table collation so string compares don't fail on Hostinger.
    $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");

    return $pdo;
}
