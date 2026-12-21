<?php
declare(strict_types=1);

// Testbootstrap. Kör mot en SEPARAT databas (signera_test) som skapas om vid varje körning.
// Kräver att `docker compose up -d` körs (MySQL på port 3307, root/root). Överstyr med TEST_DB_HOST/PORT/USER/PASS.

use Signera\App;
use Signera\Db;

require dirname(__DIR__) . '/vendor/autoload.php';

$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = getenv('TEST_DB_PORT') ?: '3307';
$user = getenv('TEST_DB_USER') ?: 'root';
$pass = getenv('TEST_DB_PASS') !== false ? getenv('TEST_DB_PASS') : 'root';
$name = 'signera_test';

try {
    $admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $admin->exec("DROP DATABASE IF EXISTS $name");
    $admin->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $admin->exec('DROP DATABASE IF EXISTS signera_test_legacy');
    $admin->exec('CREATE DATABASE signera_test_legacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
} catch (PDOException $e) {
    fwrite(STDERR, "Kan inte nå testdatabasen ($host:$port): " . $e->getMessage() . "\nStarta den med: docker compose up -d\n");
    exit(1);
}

$_SESSION = [];
ini_set('error_log', sys_get_temp_dir() . '/signera-test.log');

App::setConfig([
    'app_name' => 'Signera',
    'base_url' => 'http://localhost:8000',
    'timezone' => 'Europe/Stockholm',
    'force_https' => false,
    'debug' => true,
    'db' => ['dsn' => "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", 'user' => $user, 'pass' => $pass],
    // Mejl går mot en port ingen lyssnar på: leveransen misslyckas direkt, och det loggas som mail_failed.
    'mail' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'secure' => '', 'user' => '', 'pass' => '', 'from' => 'test@example.se', 'from_name' => 'Signera'],
    'registration_enabled' => true,
    'payments' => [
        'enabled' => true,
        'paypal' => ['mode' => 'sandbox', 'client_id' => 'test-client', 'client_secret' => 'test-secret', 'webhook_id' => 'WH-TEST', 'merchant_id' => 'MERCHANT1'],
        'price_ore' => 1000,
        'currency' => 'SEK',
    ],
], dirname(__DIR__));

date_default_timezone_set('Europe/Stockholm');
Db::migrate();
