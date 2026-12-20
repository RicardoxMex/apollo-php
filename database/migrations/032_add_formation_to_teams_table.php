<?php

use Apollo\Core\Database\Connection\DatabaseManager;
use Apollo\Core\Database\Migration;

/**
 * `teams.formation`: formación elegida en el tablero de la escuadra.
 *
 * La migración fresca (010) ya trae la columna; esta existe para bases creadas
 * antes y es idempotente (si la columna ya está, no hace nada).
 */
return new class extends Migration
{
    public function up(): void
    {
        $pdo = DatabaseManager::getConnection();

        // ¿La tabla teams ya tiene la columna? (portable MySQL/SQLite)
        try {
            $pdo->query('SELECT formation FROM teams LIMIT 1');
            return;
        } catch (\Throwable) {
            // no existe: se agrega
        }

        $sql = DatabaseManager::driver() === 'sqlite'
            ? 'ALTER TABLE teams ADD COLUMN formation VARCHAR(20) NULL'
            : 'ALTER TABLE teams ADD COLUMN formation VARCHAR(20) NULL AFTER image';

        $pdo->exec($sql);
    }

    public function down(): void
    {
        // SQLite < 3.35 no soporta DROP COLUMN; allí el rollback no aplica.
        if (DatabaseManager::driver() === 'sqlite') {
            return;
        }

        try {
            DatabaseManager::getConnection()->exec('ALTER TABLE teams DROP COLUMN formation');
        } catch (\Throwable) {
            // ya no existe: sin efecto
        }
    }
};
