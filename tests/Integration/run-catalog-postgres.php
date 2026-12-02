<?php

use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();
$pdo = new PDO('pgsql:host='.$_ENV['DB_HOST'].';port='.$_ENV['DB_PORT'].';dbname=postgres;connect_timeout=5', $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database = 'walatra_catalog_test_'.bin2hex(random_bytes(5));
$pdo->exec('CREATE DATABASE "'.$database.'"');
try {
    $environment = [
        'DB_HOST' => $_ENV['DB_HOST'], 'DB_PORT' => $_ENV['DB_PORT'], 'DB_USERNAME' => $_ENV['DB_USERNAME'], 'DB_PASSWORD' => $_ENV['DB_PASSWORD'],
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $database, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'MAXCHAT_ENABLED' => 'false', 'MAXCHAT_API_TOKEN' => '', 'MIDTRANS_SERVER_KEY' => '', 'MIDTRANS_IS_PRODUCTION' => 'false',
        'PRODUCT_DIRECTORY_ENABLED' => 'false', 'WAREHOUSE_REMAINING_STOCK_ENABLED' => 'true',
    ];
    $process = new Process([PHP_BINARY, 'vendor/bin/phpunit',
        'tests/Feature/Api/V1/CatalogAvailabilityTest.php',
        'tests/Feature/Api/V1/CatalogCategoryTest.php',
        'tests/Feature/Api/V1/CatalogQueryPerformanceTest.php',
        'tests/Feature/Api/V1/CatalogAccessRegressionTest.php',
    ], $root, $environment, timeout: 150);
    $process->run();
    echo $process->getOutput().$process->getErrorOutput();
    $exit = $process->getExitCode();
} finally {
    // Only this randomly named test database is dropped, including after a failed run.
    $pdo->exec('DROP DATABASE "'.$database.'" WITH (FORCE)');
    echo 'Temporary catalog PostgreSQL database removed.'.PHP_EOL;
}
exit($exit);
