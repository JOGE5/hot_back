<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// This harness cannot use the project's operational database.
$root = dirname(__DIR__, 3);
$dbUser = getenv('HOT_RESERVATION_TEST_DB_USERNAME');
$dbPassword = getenv('HOT_RESERVATION_TEST_DB_PASSWORD');
$runtime = getenv('HOT_RESERVATION_TEST_RUNTIME_DIR');
if ($dbUser === false || $dbUser === '' || $dbPassword === false) {
    throw new RuntimeException('Configure las credenciales exclusivas de la base aislada mediante HOT_RESERVATION_TEST_DB_USERNAME y HOT_RESERVATION_TEST_DB_PASSWORD.');
}
if ($runtime === false || ! is_dir($runtime) || (fileperms($runtime) & 0077) !== 0
    || str_starts_with(realpath($runtime).'/', realpath($root).'/')) {
    throw new RuntimeException('HOT_RESERVATION_TEST_RUNTIME_DIR debe ser un directorio privado (0700) fuera del repositorio.');
}
define('RESERVATION_TEST_RUNTIME_DIR', realpath($runtime));
require $root.'/vendor/autoload.php';
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '33317', 'DB_DATABASE' => 'hot_diagnostic_fix', 'DB_USERNAME' => $dbUser, 'DB_PASSWORD' => $dbPassword, 'DB_URL' => '', 'DB_SOCKET' => '', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'errorlog'] as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$d = DB::connection();
if ($d->getDatabaseName() !== 'hot_diagnostic_fix' || $d->getDriverName() !== 'mysql' || $d->getConfig('host') !== '127.0.0.1' || (int) $d->getConfig('port') !== 33317) {
    throw new RuntimeException('Isolation guard');
}
