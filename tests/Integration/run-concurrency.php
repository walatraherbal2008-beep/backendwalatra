<?php

use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
Dotenv\Dotenv::createImmutable($root)->safeLoad();
$pdo = new PDO('pgsql:host='.$_ENV['DB_HOST'].';port='.$_ENV['DB_PORT'].';dbname=postgres;connect_timeout=5', $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$exit = 0;
foreach (['cart' => 'CartCheckoutConcurrencyTest', 'payment' => 'CorePaymentConcurrencyTest'] as $kind => $test) {
    $db = 'walatra_'.$kind.'_concurrency_test_'.bin2hex(random_bytes(5));
    $pdo->exec('CREATE DATABASE "'.$db.'"');
    try {
        $environment = [
            'DB_HOST' => $_ENV['DB_HOST'], 'DB_PORT' => $_ENV['DB_PORT'], 'DB_USERNAME' => $_ENV['DB_USERNAME'], 'DB_PASSWORD' => $_ENV['DB_PASSWORD'],
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => $db, 'DB_URL' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync', 'MAXCHAT_ENABLED' => 'false', 'MAXCHAT_API_TOKEN' => '', 'MIDTRANS_SERVER_KEY' => '', 'MIDTRANS_IS_PRODUCTION' => 'false',
            'PRODUCT_DIRECTORY_ENABLED' => 'false', 'ORDER_SIMULATION_ENABLED' => 'false', 'CHECKOUT_WAREHOUSE_SELECTION' => 'legacy', 'CHECKOUT_WAREHOUSE_CODE' => '',
        ];
        $process = new Process([PHP_BINARY, 'vendor/bin/phpunit', 'tests/Integration/'.$test.'.php'], $root, $environment, timeout: 120);
        $process->run();
        echo $test.PHP_EOL.$process->getOutput().$process->getErrorOutput();
        $exit = max($exit, $process->getExitCode());
    } finally {
        $pdo->exec('DROP DATABASE "'.$db.'" WITH (FORCE)');
        echo 'Temporary PostgreSQL database removed.'.PHP_EOL;
    }
}
exit($exit);
