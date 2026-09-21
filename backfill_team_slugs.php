<?php

require_once __DIR__ . '/vendor/autoload.php';

use Apollo\Core\Database\Connection\DatabaseManager;
use Apps\Tournaments\Services\TeamService;

// Cargar variables de entorno
if (file_exists(__DIR__ . '/.env')) {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
    $dotenv->load();
}

// Crear aplicación
$app = new Apollo\Core\Application(__DIR__);
$config = $app->make('config');

// Registrar Core Service Providers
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

echo "Slugs de equipos: asegurar columna + backfill...\n\n";

$pdo = DatabaseManager::getConnection();
$driver = DatabaseManager::driver();

/** ¿La tabla teams tiene la columna slug? */
$tieneColumna = true;
try {
    $pdo->query('SELECT slug FROM teams LIMIT 1');
} catch (\Throwable $e) {
    $tieneColumna = false;
}

if (!$tieneColumna) {
    $sql = $driver === 'sqlite'
        ? 'ALTER TABLE teams ADD COLUMN slug VARCHAR(100) NULL'
        : 'ALTER TABLE teams ADD COLUMN slug VARCHAR(100) NULL AFTER name';
    $pdo->exec($sql);
    echo "- Columna slug creada (nullable, para poder rellenar las filas existentes).\n";
} else {
    echo "- Columna slug ya existe.\n";
}

/** @var TeamService $service */
$service = $app->make(TeamService::class);

$ids = $pdo->query(
    "SELECT id FROM teams WHERE deleted_at IS NULL AND (slug IS NULL OR slug = '')"
)->fetchAll(PDO::FETCH_COLUMN);

$generados = 0;
foreach ($ids as $id) {
    if ($service->show((int) $id) !== null) {
        $generados++;
    }
}
echo "- Slugs generados: {$generados} de " . count($ids) . " equipos sin slug.\n";

// Cierre del esquema: sin nulos, NOT NULL + índice único (MySQL no permite
// cambiar constraints en SQLite; allí lo cubre la migración fresca).
$pendientes = (int) $pdo->query("SELECT COUNT(*) FROM teams WHERE slug IS NULL OR slug = ''")->fetchColumn();

if ($pendientes === 0 && $driver !== 'sqlite') {
    $pdo->exec('ALTER TABLE teams MODIFY slug VARCHAR(100) NOT NULL');
    $indice = $pdo->query("SHOW INDEX FROM teams WHERE Key_name = 'teams_slug_unique'")->fetchAll();
    if ($indice === []) {
        $pdo->exec('ALTER TABLE teams ADD UNIQUE INDEX teams_slug_unique (slug)');
        echo "- Índice único teams_slug_unique creado.\n";
    }
    echo "- Columna slug: NOT NULL.\n";
} elseif ($pendientes > 0) {
    echo "- AVISO: quedan {$pendientes} equipos sin slug; no se aplicó NOT NULL/unique.\n";
}

echo "\nListo.\n";
