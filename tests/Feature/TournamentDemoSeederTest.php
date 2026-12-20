<?php

namespace Tests\Feature;

use Apollo\Core\Database\Connection\DatabaseManager;
use PHPUnit\Framework\TestCase;
use PDO;

/**
 * TournamentDemoSeeder sobre SQLite :memory: (migraciones reales + RolesSeeder):
 * cubre los cinco estados, los cinco formatos, torneos por equipos e
 * individuales, navegación de cuadro (avances, llave de perdedores y campeón)
 * e idempotencia. Requiere extension=pdo_sqlite (se omite si no está).
 */
class TournamentDemoSeederTest extends TestCase
{
    private static PDO $pdo;

    public static function setUpBeforeClass(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite no disponible');
        }

        new \Apollo\Core\Application(dirname(__DIR__, 2));
        \app('config');

        DatabaseManager::setConfig([
            'connection' => 'sqlite',
            'driver' => 'sqlite',
            'database' => ':memory:',
            'host' => '',
            'port' => 0,
            'username' => '',
            'password' => '',
            'charset' => '',
            'collation' => '',
        ]);
        DatabaseManager::disconnect();
        self::$pdo = DatabaseManager::getConnection();

        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($files);
        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        require_once dirname(__DIR__, 2) . '/database/seeds/RolesSeeder.php';
        ob_start();
        (new \RolesSeeder())->run();
        ob_end_clean();

        require_once dirname(__DIR__, 2) . '/database/seeds/TournamentDemoSeeder.php';
        ob_start();
        (new \TournamentDemoSeeder())->run();
        ob_end_clean();
    }

    private function rows(string $sql, array $params = []): array
    {
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function valor(string $sql, array $params = [])
    {
        $stmt = self::$pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    private function torneoId(string $title): int
    {
        return (int) $this->valor('SELECT id FROM tournaments WHERE title = ?', [$title]);
    }

    public function test_admin_verificado_para_publicar_e_iniciar(): void
    {
        $verificado = $this->valor("SELECT email_verified_at FROM users WHERE email = 'admin@apollo.local'");
        $this->assertNotNull($verificado, 'el admin sembrado debe quedar verificado');
    }

    public function test_cubre_los_cinco_estados_del_ciclo(): void
    {
        $porEstado = [];
        foreach ($this->rows('SELECT status, COUNT(*) AS total FROM tournaments GROUP BY status') as $fila) {
            $porEstado[$fila['status']] = (int) $fila['total'];
        }

        $this->assertSame(2, $porEstado['draft'] ?? 0);
        $this->assertSame(2, $porEstado['open'] ?? 0);
        $this->assertSame(1, $porEstado['paused'] ?? 0);
        $this->assertSame(3, $porEstado['live'] ?? 0);
        $this->assertSame(2, $porEstado['finished'] ?? 0);
        $this->assertCount(10, $this->rows('SELECT id FROM tournaments'));
    }

    public function test_cubre_todos_los_formatos_y_deportes(): void
    {
        $formatos = array_column($this->rows('SELECT DISTINCT format FROM tournaments'), 'format');
        foreach (['single_elimination', 'double_elimination', 'round_robin', 'groups', 'league'] as $formato) {
            $this->assertContains($formato, $formatos, "falta el formato {$formato}");
        }

        $deportes = array_column($this->rows('SELECT DISTINCT sport FROM tournaments'), 'sport');
        foreach (['Soccer', 'Basketball', 'Tennis', 'Esports', 'Volleyball'] as $deporte) {
            $this->assertContains($deporte, $deportes, "falta el deporte {$deporte}");
        }

        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM tournaments WHERE is_individual = 1'));
        $this->assertGreaterThanOrEqual(1, (int) $this->valor('SELECT COUNT(*) FROM tournaments WHERE is_individual = 0'));
    }

    public function test_draft_vacio_y_draft_con_sorteo(): void
    {
        $vacio = $this->torneoId('Copa Barrial de Verano');
        $this->assertSame('draft', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$vacio]));
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?', [$vacio]));

        $conSorteo = $this->torneoId('Pixel Arena Clash II');
        $this->assertSame('draft', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$conSorteo]));
        $this->assertSame('bracket', $this->valor('SELECT type FROM draws WHERE tournament_id = ?', [$conSorteo]));
        $this->assertSame(4, (int) $this->valor('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?', [$conSorteo]));
        // Doble eliminación con 4 participantes: WB R1 (2) + final WB (1) + LB (2) + gran final (1).
        $this->assertSame(6, (int) $this->valor(
            'SELECT COUNT(*) FROM draw_matches dm JOIN draw_rounds r ON r.id = dm.round_id JOIN draws d ON d.id = r.draw_id WHERE d.tournament_id = ?',
            [$conSorteo]
        ));
    }

    public function test_open_con_pocos_y_casi_lleno(): void
    {
        $pocos = $this->torneoId('Beach Volley Cup');
        $this->assertSame('open', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$pocos]));
        $this->assertSame(2, (int) $this->valor('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?', [$pocos]));

        $casiLleno = $this->torneoId('Cuadrangular Premier 7v7');
        $this->assertSame('open', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$casiLleno]));
        $this->assertSame(7, (int) $this->valor('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?', [$casiLleno]));
        $this->assertSame(8, (int) $this->valor('SELECT max_participants FROM tournaments WHERE id = ?', [$casiLleno]));
    }

    public function test_pausado_con_participantes_y_sin_calendario(): void
    {
        $id = $this->torneoId('Basquet Liga Metropolitana');
        $this->assertSame('paused', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));
        $this->assertSame(8, (int) $this->valor('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?', [$id]));
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM matches WHERE tournament_id = ?', [$id]));
    }

    public function test_en_vivo_avanza_ganadores_a_la_ronda_siguiente(): void
    {
        $id = $this->torneoId('Global Esports Masters');
        $this->assertSame('live', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));

        $ronda1 = $this->rows('SELECT status, winner_participant_id FROM matches WHERE tournament_id = ? AND round_number = 1', [$id]);
        $this->assertCount(4, $ronda1);
        foreach ($ronda1 as $partido) {
            $this->assertSame('completed', $partido['status']);
            $this->assertNotNull($partido['winner_participant_id']);
        }

        // Las semifinales ya tienen ambos lados cargados por la propagación.
        $ronda2 = $this->rows(
            'SELECT participant_a_id, participant_b_id FROM matches WHERE tournament_id = ? AND round_number = 2',
            [$id]
        );
        $this->assertCount(2, $ronda2);
        foreach ($ronda2 as $partido) {
            $this->assertNotNull($partido['participant_a_id']);
            $this->assertNotNull($partido['participant_b_id']);
        }
    }

    public function test_en_vivo_grupos_con_jornada_parcial(): void
    {
        $id = $this->torneoId('Basket City Showcase');
        $this->assertSame('live', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));

        $jugados = (int) $this->valor("SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND status = 'completed'", [$id]);
        $programados = (int) $this->valor("SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND status IN ('pending', 'scheduled')", [$id]);
        $this->assertSame(5, $jugados);
        $this->assertGreaterThan(0, $programados);
        $this->assertSame(12, $jugados + $programados);
    }

    public function test_doble_eliminacion_llena_la_llave_de_perdedores(): void
    {
        $id = $this->torneoId('Arcade Fighting League');
        $this->assertSame('live', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));

        $wb1 = $this->rows(
            "SELECT dm.status, dm.winner_participant_id
             FROM draw_matches dm JOIN draw_rounds r ON r.id = dm.round_id JOIN draws d ON d.id = r.draw_id
             WHERE d.tournament_id = ? AND r.round_number = 1",
            [$id]
        );
        $this->assertCount(2, $wb1);
        foreach ($wb1 as $partido) {
            $this->assertSame('completed', $partido['status']);
            $this->assertNotNull($partido['winner_participant_id']);
        }

        // Los perdedores de WB R1 cayeron a la llave de perdedores con ambos lados.
        $llenos = (int) $this->valor(
            "SELECT COUNT(*) FROM draw_matches dm
             JOIN draw_rounds r ON r.id = dm.round_id JOIN draws d ON d.id = r.draw_id
             WHERE d.tournament_id = ? AND dm.side = 'losers'
               AND dm.participant_a_id IS NOT NULL AND dm.participant_b_id IS NOT NULL",
            [$id]
        );
        $this->assertSame(1, $llenos);
    }

    public function test_finalizado_con_campeon(): void
    {
        $id = $this->torneoId('Winter Smash Cup');
        $this->assertSame('finished', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));
        $this->assertSame('single_elimination', $this->valor('SELECT format FROM tournaments WHERE id = ?', [$id]));

        $final = $this->rows(
            'SELECT status, winner_participant_id FROM matches
             WHERE tournament_id = ? AND round_number = (SELECT MAX(round_number) FROM matches WHERE tournament_id = ?)',
            [$id, $id]
        );
        $this->assertCount(1, $final);
        $this->assertSame('completed', $final[0]['status']);
        $this->assertNotNull($final[0]['winner_participant_id']);

        $sinJugar = (int) $this->valor(
            "SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND status IN ('pending', 'scheduled', 'live')",
            [$id]
        );
        $this->assertSame(0, $sinJugar);
    }

    public function test_round_robin_finalizado_sin_partidos_pendientes(): void
    {
        $id = $this->torneoId('Circuito Dobles del Litoral');
        $this->assertSame('finished', $this->valor('SELECT status FROM tournaments WHERE id = ?', [$id]));
        $this->assertSame('round_robin', $this->valor('SELECT format FROM tournaments WHERE id = ?', [$id]));

        // 6 equipos a una vuelta: 15 partidos de jornadas, todos cerrados.
        $this->assertSame(15, (int) $this->valor('SELECT COUNT(*) FROM matches WHERE tournament_id = ?', [$id]));
        $this->assertSame(0, (int) $this->valor(
            "SELECT COUNT(*) FROM matches WHERE tournament_id = ? AND status IN ('pending', 'scheduled', 'live')",
            [$id]
        ));
    }

    public function test_marcadores_y_stats_de_jugador_cargados(): void
    {
        $id = $this->torneoId('Basket City Showcase');
        $this->assertGreaterThan(0, (int) $this->valor('SELECT COUNT(*) FROM match_scores WHERE match_id IN (SELECT id FROM matches WHERE tournament_id = ?)', [$id]));
        $this->assertGreaterThan(0, (int) $this->valor('SELECT COUNT(*) FROM match_player_stats WHERE match_id IN (SELECT id FROM matches WHERE tournament_id = ?)', [$id]));

        // El reparto por jugador no altera el marcador del stat principal.
        $desbalance = (int) $this->valor(
            'SELECT COUNT(*) FROM (
                SELECT ms.match_id, ms.stat_id, ms.score_a, ms.score_b,
                       COALESCE(SUM(CASE WHEN mps.participant_id = m.participant_a_id THEN mps.value END), 0) AS suma_a,
                       COALESCE(SUM(CASE WHEN mps.participant_id = m.participant_b_id THEN mps.value END), 0) AS suma_b
                FROM match_scores ms
                JOIN matches m ON m.id = ms.match_id
                LEFT JOIN match_player_stats mps ON mps.match_id = ms.match_id AND mps.stat_id = ms.stat_id
                WHERE m.tournament_id = ? AND m.status = \'completed\'
                GROUP BY ms.match_id, ms.stat_id
             ) AS reparto WHERE suma_a <> score_a OR suma_b <> score_b',
            [$id]
        );
        $this->assertSame(0, $desbalance, 'la suma por jugador debe cuadrar con el marcador');
    }

    public function test_idempotente_en_segunda_corrida(): void
    {
        $antes = (int) $this->valor('SELECT COUNT(*) FROM tournaments');

        ob_start();
        (new \TournamentDemoSeeder())->run();
        $salida = ob_get_clean();

        $this->assertSame($antes, (int) $this->valor('SELECT COUNT(*) FROM tournaments'));
        $this->assertSame(10, substr_count($salida, 'ya existe'), 'los 10 torneos deben omitirse');
    }

    public function test_no_siembra_en_produccion_sin_override(): void
    {
        $antes = (int) $this->valor('SELECT COUNT(*) FROM tournaments');
        $_ENV['APP_ENV'] = 'production';
        unset($_ENV['SEED_DEMO_DATA']);

        ob_start();
        (new \TournamentDemoSeeder())->run();
        $salida = ob_get_clean();

        unset($_ENV['APP_ENV']);

        $this->assertSame($antes, (int) $this->valor('SELECT COUNT(*) FROM tournaments'));
        $this->assertStringContainsString('production', $salida);
    }
}
