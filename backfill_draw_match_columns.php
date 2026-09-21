<?php

require_once __DIR__ . '/vendor/autoload.php';

use Apollo\Core\Database\Connection\DatabaseManager;

// Cargar variables de entorno
if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
    $dotenv->load();
}

$app = new Apollo\Core\Application(__DIR__);
$config = $app->make('config');

// Registrar Core Service Providers (configura la conexión de BD desde .env)
foreach ($config->get('providers.core', []) as $providerClass) {
    if (class_exists($providerClass)) {
        $app->registerServiceProvider(new $providerClass($app));
    }
}

// Registrar apps
foreach ($config->get('apps.registered', []) as $appName) {
    try {
        $app->registerApp($appName);
    } catch (Exception $e) {
        echo "App '{$appName}' error: " . $e->getMessage() . "\n";
    }
}

$app->bootServiceProviders();

echo "Columnas de doble eliminación en draw_matches (BRACKET-03)...\n\n";

$pdo = DatabaseManager::getConnection();
$driver = DatabaseManager::driver();

$columnas = [
    'side' => 'VARCHAR(10) NULL',
    'next_loser_match_id' => 'INT NULL',
    'next_loser_slot' => 'VARCHAR(1) NULL',
];

foreach ($columnas as $nombre => $tipo) {
    try {
        $pdo->query("SELECT {$nombre} FROM draw_matches LIMIT 1");
        echo "- Columna {$nombre} ya existe.\n";
        continue;
    } catch (\Throwable $e) {
        // No existe: se crea.
    }
    $sql = "ALTER TABLE draw_matches ADD COLUMN {$nombre} {$tipo}";
    if ($driver !== 'sqlite') {
        $sql .= ' AFTER next_slot';
    }
    try {
        $pdo->exec($sql);
        echo "- Columna {$nombre} creada.\n";
    } catch (\Throwable $e) {
        echo "- ERROR creando {$nombre}: " . $e->getMessage() . "\n";
    }
}

echo "\nListo.\n";
