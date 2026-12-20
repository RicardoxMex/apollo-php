<?php

use Apps\Tournaments\Repositories\AuditLogRepository;
use Apps\Tournaments\Repositories\MatchRepository;
use Apps\Tournaments\Repositories\PlayerRepository;
use Apps\Tournaments\Repositories\TeamRepository;
use Apps\Tournaments\Repositories\TournamentRepository;
use Apps\Tournaments\Services\AuditLogService;
use Apps\Tournaments\Services\BracketGenerator;
use Apps\Tournaments\Services\DrawService;
use Apps\Tournaments\Services\MatchService;
use Apps\Tournaments\Services\PlayerService;
use Apps\Tournaments\Services\RegistrationService;
use Apps\Tournaments\Services\TeamService;
use Apps\Tournaments\Services\TournamentService;
use Apollo\Core\Database\Connection\DatabaseManager;

/**
 * Torneos de demostración (seed del backend).
 *
 * Cubre el ciclo completo por estados — draft, open, paused, live, finished —
 * y todos los formatos del motor (grupos, eliminación directa, doble
 * eliminación, round-robin y liga) con equipos, jugadores, inscripciones
 * aceptadas, sorteos, partidos con marcadores y navegación de cuadro
 * (avances, llave de perdedores y final con campeón).
 *
 * Todos los torneos pertenecen al admin sembrado por RolesSeeder (verificado).
 * Idempotente: cada torneo se identifica por título; si ya existe, se omite.
 */
class TournamentDemoSeeder
{
    private PDO $pdo;
    private int $adminId;
    private TournamentService $tournaments;
    private TeamService $teams;
    private RegistrationService $registrations;
    private DrawService $draws;
    private MatchService $matches;
    private PlayerService $players;

    private int $jugadorSeq = 0;

    private const PRIMEROS = [
        'Lucas', 'Mateo', 'Santiago', 'Nico', 'Bruno', 'Iker', 'Leo', 'Dani',
        'Pablo', 'Axel', 'Ramiro', 'Ciro', 'Facundo', 'Tadeo', 'Gael', 'Iván',
        'Julián', 'Marco', 'Tony', 'Emanuel', 'Valentina', 'Camila', 'Renata',
        'Miriam', 'Claudia',
    ];

    private const SEGUNDOS = [
        'García', 'Torres', 'Molina', 'Vega', 'Ríos', 'Castro', 'Navarro',
        'Ortega', 'Silva', 'Romero', 'Fuentes', 'Cabrera', 'Aguilar', 'Peña',
        'Campos', 'Ibáñez', 'Rojas', 'Meza', 'Perdomo', 'Luna',
    ];

    /** Presets de stats por deporte (espejo de `lib/stat-presets.ts` del front). */
    private const STATS_POR_DEPORTE = [
        'Soccer' => [
            ['Goles', true], ['Asistencias', true], ['Tarjetas amarillas', true],
            ['Tarjetas rojas', true], ['Faltas', true],
        ],
        'Basketball' => [['Puntos', true], ['Faltas', true], ['Asistencias', true]],
        'Tennis' => [['Sets', false], ['Puntos', false]],
        'Esports' => [['Rondas de mapa', false], ['Kills', true]],
        'Volleyball' => [['Sets', false], ['Puntos', false]],
    ];

    public function run(): void
    {
        if ($this->enProduccionSinOverride()) {
            echo "⚠️  APP_ENV=production: torneos de demostración omitidos (usa SEED_DEMO_DATA=true para forzarlos)\n";
            return;
        }

        $this->pdo = DatabaseManager::getConnection();
        $this->adminId = $this->adminId();

        $audit = new AuditLogService(new AuditLogRepository());
        $this->tournaments = new TournamentService(new TournamentRepository(), $audit);
        $this->teams = new TeamService(new TeamRepository(), $audit);
        $this->registrations = new RegistrationService($this->tournaments, $audit);
        $this->draws = new DrawService($audit);
        $this->matches = new MatchService(new MatchRepository(), $audit);
        $this->players = new PlayerService(new PlayerRepository(), $audit);

        echo "\n🏟️  Torneos de demostración\n";

        $this->copaBarrialDeVerano();
        $this->pixelArenaClash();
        $this->beachVolleyCup();
        $this->cuadrangularPremier();
        $this->basquetLigaMetropolitana();
        $this->globalEsportsMasters();
        $this->basketCityShowcase();
        $this->arcadeFightingLeague();
        $this->winterSmashCup();
        $this->circuitoDoblesDelLitoral();

        echo "\n✅ Torneos de demostración completados\n";
    }

    // ---- Casos de demostración -------------------------------------------------

    /** Draft recién creado: sin equipos, listo para configurar. */
    private function copaBarrialDeVerano(): void
    {
        $id = $this->nuevo('Copa Barrial de Verano', [
            'sport' => 'Soccer',
            'format' => 'grupos',
            'max_participants' => 8,
            'description' => 'Torneo de demostración recién creado: todavía sin equipos inscritos.',
            'location' => 'Rosario, AR',
            'start_date' => '2026-10-03 10:00:00',
            'end_date' => '2026-10-04 19:00:00',
            'registration_deadline' => '2026-10-01 10:00:00',
            'players_per_team' => 5,
            'squad_size' => 10,
            'max_substitutes' => 5,
            'rules' => 'Fase de grupos y eliminación directa. Formato 5x5.',
            'stats' => $this->statsDeporte('Soccer'),
            'prizes' => $this->premios([['Trofeo', 0], ['Medallas', 0], ['', 0]]),
        ], 'draft, sin equipos');

        if ($id === null) {
            return;
        }
    }

    /** Draft con equipos y sorteo de doble eliminación ya generado. */
    private function pixelArenaClash(): void
    {
        $id = $this->nuevo('Pixel Arena Clash II', [
            'sport' => 'Esports',
            'format' => 'doble-eliminacion',
            'max_participants' => 8,
            'description' => 'Doble eliminación 4v4: Bo3 hasta la final. Sorteo listo, faltan inscripciones.',
            'location' => 'Online (EU Region)',
            'is_online' => true,
            'start_date' => '2026-10-09 16:00:00',
            'end_date' => '2026-10-11 22:00:00',
            'registration_deadline' => '2026-10-05 16:00:00',
            'minimum_age' => 18,
            'players_per_team' => 4,
            'squad_size' => 6,
            'max_substitutes' => 2,
            'rules' => 'Bo3 definitivo. Sin smurfing.',
            'stats' => $this->statsDeporte('Esports'),
            'prizes' => $this->premios([['', 300], ['', 100], ['', 0]]),
        ], 'draft con sorteo');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Team Aurora', 'Ninjas del Pixel', 'Virtual Vipers', 'Zero Lag'],
            ['posiciones' => ['Top', 'Jungla', 'Medio', 'Tirador', 'Soporte'], 'titulares' => 4, 'jugadores' => 6]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->sortear($id, 'bracket');
    }

    /** Abierto con pocos equipos: muestra el cupo 2/8. */
    private function beachVolleyCup(): void
    {
        $id = $this->nuevo('Beach Volley Cup', [
            'sport' => 'Volleyball',
            'format' => 'round-robin',
            'max_participants' => 8,
            'description' => 'Copa de vóley playa 2x2 recién abierta: pocos equipos todavía.',
            'location' => 'Valencia, ES',
            'start_date' => '2026-10-10 09:00:00',
            'end_date' => '2026-10-11 19:00:00',
            'registration_deadline' => '2026-10-08 09:00:00',
            'players_per_team' => 2,
            'squad_size' => 3,
            'max_substitutes' => 1,
            'rules' => '2x2, sets a 21.',
            'stats' => $this->statsDeporte('Volleyball'),
            'prizes' => $this->premios([['Trofeo', 400], ['', 150], ['', 50]]),
        ], 'open 2/8');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Ola Austral', 'Playa Blanca'],
            ['posiciones' => ['Receptor', 'Bloqueador'], 'titulares' => 2, 'jugadores' => 3]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->transicionar($id, 'publish');
    }

    /** Abierto casi lleno: 7 de 8 lugares ocupados. */
    private function cuadrangularPremier(): void
    {
        $id = $this->nuevo('Cuadrangular Premier 7v7', [
            'sport' => 'Soccer',
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'description' => 'Eliminación directa casi con el cupo lleno: esperando al último equipo para sortear.',
            'location' => 'Córdoba, AR',
            'start_date' => '2026-10-17 10:00:00',
            'end_date' => '2026-10-18 20:00:00',
            'registration_deadline' => '2026-10-12 10:00:00',
            'minimum_age' => 16,
            'players_per_team' => 7,
            'squad_size' => 9,
            'max_substitutes' => 2,
            'rules' => '7v7, partidos de 25 minutos.',
            'stats' => $this->statsDeporte('Soccer'),
            'prizes' => $this->premios([['Copa', 600], ['', 250], ['', 100]]),
        ], 'open 7/8');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['CF Boquerón', 'La Máquina', 'Once Leones', 'Real del Valle', 'Atlético Norte', 'Deportivo Cima', 'Colosos'],
            ['posiciones' => ['Portero', 'Defensa', 'Mediocampista', 'Delantero'], 'titulares' => 7, 'jugadores' => 9]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->transicionar($id, 'publish');
    }

    /** Pausado: liga a doble ronda con equipos inscriptos y sin calendario aún. */
    private function basquetLigaMetropolitana(): void
    {
        $id = $this->nuevo('Basquet Liga Metropolitana', [
            'sport' => 'Basketball',
            'format' => 'liga',
            'max_participants' => 12,
            'ida_vuelta' => true,
            'description' => 'Liga de basket a ida y vuelta pausada por el organizador.',
            'location' => 'Avellaneda, AR',
            'start_date' => '2026-10-24 18:00:00',
            'end_date' => '2026-12-20 22:00:00',
            'registration_deadline' => '2026-10-18 18:00:00',
            'minimum_age' => 14,
            'players_per_team' => 5,
            'squad_size' => 8,
            'max_substitutes' => 3,
            'rules' => 'Cuartos de 10 minutos. A ida y vuelta.',
            'stats' => $this->statsDeporte('Basketball'),
            'prizes' => $this->premios([['Trofeo', 800], ['', 300], ['', 100]]),
        ], 'paused 8/12');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Toros Rojos', 'Halcones', 'Cestas Doradas', 'Leones del Este', 'Gigantes', 'Ráfaga', 'Potros', 'Marea Azul'],
            ['posiciones' => ['Base', 'Escolta', 'Alero', 'Ala-Pívot', 'Pívot'], 'titulares' => 5, 'jugadores' => 8]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'pause');
    }

    /** En vivo: cuadro de 8 sorteado con la primera ronda ya jugada (avances cargados). */
    private function globalEsportsMasters(): void
    {
        $id = $this->nuevo('Global Esports Masters', [
            'sport' => 'Esports',
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'description' => 'Torneo en vivo: primera ronda completada y semifinales ya definidas.',
            'location' => 'Global Online',
            'is_online' => true,
            'start_date' => '2026-09-21 14:00:00',
            'end_date' => '2026-09-23 22:00:00',
            'players_per_team' => 4,
            'squad_size' => 6,
            'max_substitutes' => 2,
            'rules' => '4v4, Bo3 en todas las rondas.',
            'stats' => $this->statsDeporte('Esports'),
            'prizes' => $this->premios([['', 1000], ['', 400], ['', 150]]),
        ], 'live, R1 jugada');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Phantom Five', 'Storm Riders', 'Ice Wolves', 'Ember Clan', 'Shadow Squad', 'Quantum', 'Titan Esports', 'Blaze'],
            ['posiciones' => ['Top', 'Jungla', 'Medio', 'Tirador', 'Soporte'], 'titulares' => 4, 'jugadores' => 6]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->sortear($id, 'bracket');
        $this->cerrarInscripcion($id, '2026-09-20 14:00:00');
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'start');
        $this->programarPartidos($id, '2026-09-21 14:00:00', 1);
        $this->completarPartidos($id, ['max_ronda' => 1, 'min' => 0, 'max' => 2]);
    }

    /** En vivo: fase de grupos con la jornada 1 a medio jugar. */
    private function basketCityShowcase(): void
    {
        $id = $this->nuevo('Basket City Showcase', [
            'sport' => 'Basketball',
            'format' => 'grupos',
            'max_participants' => 8,
            'description' => 'En plena fase de grupos: dos grupos de cuatro y la jornada 1 en juego.',
            'location' => 'Ciudad de México, MX',
            'start_date' => '2026-09-20 18:00:00',
            'end_date' => '2026-09-24 22:00:00',
            'players_per_team' => 5,
            'squad_size' => 8,
            'max_substitutes' => 3,
            'rules' => 'Top 2 de cada grupo a la fase final.',
            'stats' => $this->statsDeporte('Basketball'),
            'prizes' => $this->premios([['Trofeo', 900], ['', 350], ['', 120]]),
        ], 'live, grupos J1 parcial');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Lobos', 'Serpientes', 'Águilas del Sur', 'Bestias', 'Centauros', 'Fénix', 'Tiburones', 'Panteras'],
            ['posiciones' => ['Base', 'Escolta', 'Alero', 'Ala-Pívot', 'Pívot'], 'titulares' => 5, 'jugadores' => 8]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->sortear($id, 'groups', 2);
        $this->cerrarInscripcion($id, '2026-09-19 18:00:00');
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'start');
        $this->programarPartidos($id, '2026-09-20 18:00:00', 1);
        $this->completarPartidos($id, ['limite' => 5, 'min' => 65, 'max' => 110, 'permite_empate' => true]);
    }

    /** En vivo: doble eliminación con la llave de ganadores estrenada. */
    private function arcadeFightingLeague(): void
    {
        $id = $this->nuevo('Arcade Fighting League', [
            'sport' => 'Esports',
            'format' => 'doble-eliminacion',
            'max_participants' => 4,
            'description' => 'Doble eliminación en vivo: la primera ronda de ganadores ya cayó a la llave de perdedores.',
            'location' => 'Global Online',
            'is_online' => true,
            'start_date' => '2026-09-19 17:00:00',
            'end_date' => '2026-09-21 23:00:00',
            'players_per_team' => 4,
            'squad_size' => 6,
            'max_substitutes' => 2,
            'rules' => 'Winner stays. Bo3 en la llave de ganadores.',
            'stats' => $this->statsDeporte('Esports'),
            'prizes' => $this->premios([['', 300], ['', 100], ['', 0]]),
        ], 'live, WB R1 jugada');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['GG EZ', 'Tryharders', 'Solo Q', 'Elite Rush'],
            ['posiciones' => ['Top', 'Jungla', 'Medio', 'Tirador', 'Soporte'], 'titulares' => 4, 'jugadores' => 6]
        );
        $this->inscribirEquipos($id, $equipos);
        $this->sortear($id, 'bracket');
        $this->cerrarInscripcion($id, '2026-09-18 17:00:00');
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'start');
        $this->programarPartidos($id, '2026-09-19 17:00:00', 1);
        $this->completarPartidos($id, ['max_ronda' => 1, 'min' => 0, 'max' => 2]);
    }

    /** Finalizado: cuadro individual de tenis completo con campeón. */
    private function winterSmashCup(): void
    {
        $id = $this->nuevo('Winter Smash Cup', [
            'sport' => 'Tennis',
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'is_individual' => true,
            'description' => 'Torneo individual finalizado: cuadro completo y premiación entregada.',
            'location' => 'Córdoba, AR',
            'start_date' => '2026-07-10 10:00:00',
            'end_date' => '2026-07-12 18:00:00',
            'rules' => 'Cuadro de 8 jugadores. Sets a 6 con tie-break.',
            'stats' => $this->statsDeporte('Tennis'),
            'prizes' => $this->premios([['Copa', 600], ['', 250], ['', 100]]),
        ], 'finished, cuadro completo');
        if ($id === null) {
            return;
        }

        $this->inscribirJugadores($id, 8);
        $this->sortear($id, 'bracket');
        $this->cerrarInscripcion($id, '2026-07-09 10:00:00');
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'start');
        $this->programarPartidos($id, '2026-07-10 10:00:00', 1);
        $this->completarPartidos($id, ['min' => 0, 'max' => 2]);
        $this->transicionar($id, 'finish');
    }

    /** Finalizado: round-robin de dobles con todas las jornadas cerradas. */
    private function circuitoDoblesDelLitoral(): void
    {
        $id = $this->nuevo('Circuito Dobles del Litoral', [
            'sport' => 'Tennis',
            'format' => 'round-robin',
            'max_participants' => 6,
            'description' => 'Torneo de dobles finalizado: todos contra todos, calendario cerrado.',
            'location' => 'Santa Fe, AR',
            'start_date' => '2026-09-10 09:00:00',
            'end_date' => '2026-09-14 19:00:00',
            'players_per_team' => 2,
            'squad_size' => 3,
            'max_substitutes' => 1,
            'rules' => 'Todos contra todos. Sets a 6 con tie-break.',
            'stats' => $this->statsDeporte('Tennis'),
            'prizes' => $this->premios([['Copa', 250], ['', 100], ['', 50]]),
        ], 'finished, round-robin');
        if ($id === null) {
            return;
        }

        $equipos = $this->crearEquipos(
            ['Dobles del Plata', 'Metegol Boys', 'Racket Club', 'Punto de Quiebre', 'La Raqueta', 'Ace Team'],
            ['posiciones' => ['Drive', 'Revés'], 'titulares' => 2, 'jugadores' => 3]
        );
        $this->inscribirEquipos($id, $equipos);

        // Calendario de jornadas (sin sorteo): partidos oficiales directos.
        $participantes = $this->participantes($id);
        $inicio = strtotime('2026-09-10 09:00:00');
        foreach (BracketGenerator::generateRoundRobin(array_column($participantes, 'id'), false) as $par) {
            $this->matches->create($this->adminId, $id, [
                'round_number' => $par['round_number'],
                'label' => 'Jornada ' . $par['round_number'],
                'participant_a_id' => $par['participant_a_id'],
                'participant_b_id' => $par['participant_b_id'],
                'scheduled_at' => date('Y-m-d H:i:s', $inicio + ($par['round_number'] - 1) * 86400),
            ]);
        }

        $this->cerrarInscripcion($id, '2026-09-08 09:00:00');
        $this->transicionar($id, 'publish');
        $this->transicionar($id, 'start');
        $this->completarPartidos($id, ['min' => 0, 'max' => 2]);
        $this->transicionar($id, 'finish');
    }

    // ---- Helpers de siembra ----------------------------------------------------

    /** Crea el torneo (draft) si su título no existe; devuelve el id o null si se omite. */
    private function nuevo(string $title, array $data, string $estado): ?int
    {
        if ($this->yaExiste($title)) {
            echo "⚠️  Demo '{$title}' ya existe — se omite\n";
            return null;
        }

        $tournament = $this->tournaments->create($this->adminId, $data + ['title' => $title, 'currency' => 'EUR', 'visibility' => 'publico']);
        echo "✅ Demo '{$title}' creado ({$estado})\n";
        return (int) $tournament['id'];
    }

    /**
     * Mueve el cierre de inscripciones al pasado después de inscribir: los
     * torneos en vivo/finalizados ya no admiten solicitudes nuevas. Se aplica
     * en draft (el estado todavía permite editar la fecha).
     */
    private function cerrarInscripcion(int $tournamentId, string $fecha): void
    {
        $this->tournaments->update($this->adminId, $tournamentId, ['registration_deadline' => $fecha]);
    }

    /**
     * Crea equipos sin capitán (alta del organizador) con plantilla determinista.
     *
     * @param string[] $nombres
     * @param array{posiciones?: string[], titulares?: int, jugadores?: int} $opciones
     * @return array<int, array{id:int, nombre:string}>
     */
    private function crearEquipos(array $nombres, array $opciones = []): array
    {
        $posiciones = $opciones['posiciones'] ?? ['Jugador'];
        $titulares = (int) ($opciones['titulares'] ?? 5);
        $total = (int) ($opciones['jugadores'] ?? $titulares + 2);

        $equipos = [];
        foreach ($nombres as $nombre) {
            $plantilla = [];
            for ($i = 0; $i < $total; $i++) {
                $plantilla[] = [
                    'name' => $this->nombreJugador(),
                    'jersey_number' => (string) ($i + 1),
                    'position' => $posiciones[$i % count($posiciones)],
                    'is_starter' => $i < $titulares ? 1 : 0,
                    'is_captain' => $i === 0 ? 1 : 0,
                ];
            }

            $equipo = $this->teams->create($this->adminId, [
                'name' => $nombre,
                'captains' => [],
                'players' => $plantilla,
            ]);
            $equipos[] = ['id' => (int) $equipo['id'], 'nombre' => $nombre];
        }

        return $equipos;
    }

    /** Inscribe (solicitud + aceptación) los equipos en el torneo. */
    private function inscribirEquipos(int $tournamentId, array $equipos): void
    {
        foreach ($equipos as $equipo) {
            $registro = $this->registrations->apply($this->adminId, $tournamentId, [
                'team_id' => $equipo['id'],
                'message' => 'Inscripción de demostración',
            ]);
            $this->registrations->decide($this->adminId, $tournamentId, (int) $registro['id'], ['action' => 'accepted']);
        }
    }

    /** Inscribe `$cantidad` jugadores individuales (creados al vuelo). */
    private function inscribirJugadores(int $tournamentId, int $cantidad): void
    {
        for ($i = 0; $i < $cantidad; $i++) {
            $playerId = (int) $this->players->create($this->adminId, [
                'name' => $this->nombreJugador(),
                'jersey_number' => (string) ($i + 1),
            ]);
            $registro = $this->registrations->apply($this->adminId, $tournamentId, ['player_id' => $playerId]);
            $this->registrations->decide($this->adminId, $tournamentId, (int) $registro['id'], ['action' => 'accepted']);
        }
    }

    /** Genera el sorteo activo (bracket o grupos) antes de iniciar el torneo. */
    private function sortear(int $tournamentId, string $tipo, ?int $grupos = null): void
    {
        $payload = ['type' => $tipo];
        if ($tipo === 'groups') {
            $payload['num_groups'] = max(2, (int) ($grupos ?? 2));
        }
        $this->draws->generate($this->adminId, $tournamentId, $payload);
    }

    /** Aplica una transición de ciclo de vida (publish/start/finish/pause/resume). */
    private function transicionar(int $tournamentId, string $accion): void
    {
        $this->tournaments->transition($this->adminId, $tournamentId, $accion);
    }

    /**
     * Programa los partidos sin fecha: jornada N se juega `$diasPorRonda`
     * días después de la anterior. Los partidos quedan en estado `scheduled`.
     */
    private function programarPartidos(int $tournamentId, string $fechaBase, int $diasPorRonda): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT id, round_number FROM matches
             WHERE tournament_id = ? AND scheduled_at IS NULL AND status IN ('pending', 'scheduled')
             ORDER BY round_number ASC, match_number ASC, id ASC"
        );
        $stmt->execute([$tournamentId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $partido) {
            $dias = max(0, (int) $partido['round_number'] - 1) * $diasPorRonda;
            $this->matches->update($this->adminId, $tournamentId, (int) $partido['id'], [
                'status' => 'scheduled',
                'scheduled_at' => date('Y-m-d H:i:s', strtotime($fechaBase) + $dias * 86400),
            ]);
        }
    }

    /**
     * Completa partidos con marcadores deterministas sobre el stat principal,
     * ronda a ronda (para que los ganadores avancen y la ronda siguiente ya
     * tenga participantes), según las opciones:
     *
     * @param array{max_ronda?:int, limite?:int, min?:int, max?:int, permite_empate?:bool} $opciones
     * @return int partidos completados
     */
    private function completarPartidos(int $tournamentId, array $opciones = []): int
    {
        $min = (int) ($opciones['min'] ?? 0);
        $max = (int) ($opciones['max'] ?? 4);
        if ($max <= $min) {
            $max = $min + 1;
        }
        $permiteEmpate = (bool) ($opciones['permite_empate'] ?? false);
        $maxRonda = $opciones['max_ronda'] ?? null;
        $limite = $opciones['limite'] ?? null;
        $principal = $this->statPrincipal($tournamentId);

        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(round_number), 0) FROM matches WHERE tournament_id = ?');
        $stmt->execute([$tournamentId]);
        $ultimaRonda = (int) $stmt->fetchColumn();

        $completados = 0;
        for ($ronda = 1; $ronda <= $ultimaRonda; $ronda++) {
            if ($maxRonda !== null && $ronda > $maxRonda) {
                break;
            }

            foreach ($this->partidosDeRonda($tournamentId, $ronda) as $indice => $partido) {
                if ($limite !== null && $completados >= $limite) {
                    break 2;
                }

                [$scoreA, $scoreB] = $this->marcador((int) $partido['id'], $ronda, $indice, $min, $max, $permiteEmpate);
                $payload = [
                    'status' => 'completed',
                    'scores' => [['stat_id' => $principal['id'], 'a' => $scoreA, 'b' => $scoreB]],
                    'winner_participant_id' => $scoreA > $scoreB
                        ? (int) $partido['participant_a_id']
                        : ($scoreB > $scoreA ? (int) $partido['participant_b_id'] : null),
                ];

                if ($principal['per_player']) {
                    $payload['player_stats'] = $this->statsJugadores($principal['id'], $partido, $scoreA, $scoreB);
                }

                $this->matches->update($this->adminId, $tournamentId, (int) $partido['id'], $payload);
                $completados++;
            }
        }

        return $completados;
    }

    /**
     * Marcador determinista por partido/ronda/índice (sin azar: re-ejecutar
     * produce los mismos resultados). Con `$permiteEmpate=false` nunca empata.
     *
     * @return array{0:int, 1:int}
     */
    private function marcador(int $matchId, int $ronda, int $indice, int $min, int $max, bool $permiteEmpate): array
    {
        $hash = (($matchId * 2654435761) ^ ($ronda * 40503) ^ ($indice * 97)) & 0x7fffffff;
        $scoreA = $min + ($hash % ($max - $min + 1));
        $scoreB = $min + (intdiv($hash, 7) % ($max - $min + 1));

        if (!$permiteEmpate && $scoreA === $scoreB) {
            $scoreB = $scoreA === $max ? max($min, $scoreA - 1) : $scoreA + 1;
        }

        return [$scoreA, $scoreB];
    }

    /**
     * Reparte el marcador del stat principal entre los jugadores del
     * participante (equipo: hasta 4 titulares; individual: el jugador).
     *
     * @return array<int, array{participant_id:int, player_id:int|null, stat_id:int, value:int}>
     */
    private function statsJugadores(int $statId, array $partido, int $scoreA, int $scoreB): array
    {
        $stats = [];
        $lados = [
            [(int) $partido['participant_a_id'], $scoreA],
            [(int) $partido['participant_b_id'], $scoreB],
        ];

        foreach ($lados as [$participantId, $total]) {
            if ($participantId <= 0 || $total <= 0) {
                continue;
            }

            $jugadores = $this->jugadoresDeParticipante($participantId);
            $cantidad = count($jugadores);
            if ($cantidad === 0) {
                continue;
            }

            $restante = $total;
            foreach ($jugadores as $indice => $playerId) {
                $valor = $indice === $cantidad - 1 ? $restante : max(1, intdiv($total, $cantidad));
                $valor = max(0, min($valor, $restante));
                $restante -= $valor;
                if ($valor > 0) {
                    $stats[] = [
                        'participant_id' => $participantId,
                        'player_id' => $playerId,
                        'stat_id' => $statId,
                        'value' => $valor,
                    ];
                }
                if ($restante <= 0) {
                    break;
                }
            }
        }

        return $stats;
    }

    // ---- Consultas -------------------------------------------------------------

    /** ¿Corremos en producción sin autorización explícita? (datos demo fuera). */
    private function enProduccionSinOverride(): bool
    {
        $env = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: 'local';
        $override = $_ENV['SEED_DEMO_DATA'] ?? $_SERVER['SEED_DEMO_DATA'] ?? getenv('SEED_DEMO_DATA') ?: 'false';

        return $env === 'production' && $override !== 'true';
    }

    private function adminId(): int
    {
        $stmt = $this->pdo->prepare('SELECT id, email_verified_at FROM users WHERE email = ? LIMIT 1');
        $stmt->execute(['admin@apollo.local']);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$admin) {
            throw new RuntimeException('Falta el admin: ejecuta RolesSeeder antes de los torneos de demostración');
        }

        // Defensa para BD sembradas antes del fix de verificación: publicar e
        // iniciar exigen el email verificado del organizador.
        if ($admin['email_verified_at'] === null) {
            $this->pdo->prepare('UPDATE users SET email_verified_at = ? WHERE id = ?')
                ->execute([date('Y-m-d H:i:s'), (int) $admin['id']]);
            echo "✅ Email del admin verificado (requerido para publicar/iniciar)\n";
        }

        return (int) $admin['id'];
    }

    private function yaExiste(string $title): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM tournaments WHERE title = ?');
        $stmt->execute([$title]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** Participantes aceptados del torneo (id, team_id, player_id) por seed. */
    private function participantes(int $tournamentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, team_id, player_id FROM tournament_participants WHERE tournament_id = ? ORDER BY seed ASC, id ASC'
        );
        $stmt->execute([$tournamentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Partidos jugables de una ronda (ambos lados definidos y sin cerrar). */
    private function partidosDeRonda(int $tournamentId, int $ronda): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM matches
             WHERE tournament_id = ? AND round_number = ?
               AND status IN ('pending', 'scheduled')
               AND participant_a_id IS NOT NULL AND participant_b_id IS NOT NULL
             ORDER BY match_number ASC, id ASC"
        );
        $stmt->execute([$tournamentId, $ronda]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Stat principal del torneo (primer `number`); define ganador y tabla. */
    private function statPrincipal(int $tournamentId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, type, per_player FROM tournament_stats WHERE tournament_id = ? ORDER BY id ASC');
        $stmt->execute([$tournamentId]);
        $stats = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($stats === []) {
            throw new RuntimeException("El torneo {$tournamentId} no tiene stats configuradas");
        }

        foreach ($stats as $stat) {
            if ($stat['type'] === 'number') {
                return ['id' => (int) $stat['id'], 'per_player' => (bool) $stat['per_player']];
            }
        }

        return ['id' => (int) $stats[0]['id'], 'per_player' => (bool) $stats[0]['per_player']];
    }

    /** Ids de jugadores de un participante (equipo: plantilla activa; individual: el jugador). */
    private function jugadoresDeParticipante(int $participantId): array
    {
        $stmt = $this->pdo->prepare('SELECT team_id, player_id FROM tournament_participants WHERE id = ?');
        $stmt->execute([$participantId]);
        $participante = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$participante) {
            return [];
        }

        if ($participante['player_id'] !== null) {
            return [(int) $participante['player_id']];
        }

        $stmt = $this->pdo->prepare(
            'SELECT player_id FROM team_players
             WHERE team_id = ? AND left_at IS NULL
             ORDER BY is_starter DESC, player_id ASC LIMIT 4'
        );
        $stmt->execute([(int) $participante['team_id']]);
        return array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'player_id'));
    }

    // ---- Datos deterministas ---------------------------------------------------

    private function nombreJugador(): string
    {
        $indice = $this->jugadorSeq++;
        return self::PRIMEROS[$indice % count(self::PRIMEROS)]
            . ' ' . self::SEGUNDOS[($indice * 3) % count(self::SEGUNDOS)];
    }

    /** Stats del torneo en el formato del payload de creación. */
    private function statsDeporte(string $sport): array
    {
        $definiciones = self::STATS_POR_DEPORTE[$sport] ?? [['Puntos', false]];
        return array_map(
            fn (array $def) => ['label' => $def[0], 'type' => 'number', 'per_player' => $def[1]],
            $definiciones
        );
    }

    /**
     * Premios posicionados desde pares [label, monto].
     *
     * @param array<int, array{0:string, 1:int|float}> $definiciones
     */
    private function premios(array $definiciones): array
    {
        $prizes = [];
        foreach (array_values($definiciones) as $indice => [$label, $monto]) {
            $prizes[] = [
                'position' => $indice + 1,
                'amount' => $monto,
                'currency' => 'EUR',
                'label' => $label,
            ];
        }
        return $prizes;
    }
}
