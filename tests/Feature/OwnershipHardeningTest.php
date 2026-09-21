<?php

namespace Tests\Feature;

use Apollo\Core\Database\Connection\DatabaseManager;
use Apollo\Core\Http\Request;
use Tests\TestCase;
use PDO;

/**
 * SEC-01 (FIX-01): cierre de la escalada de ownership.
 *
 * - El organizador NO puede inscribir equipos con capitanes ajenos (era el
 *   vector: una inscripción pending concedía gestión vía canManage).
 * - Una inscripción pending/rejected/cancelled no concede gestión: canManage
 *   exige accepted (o fila de participante).
 * - Se preservan los flujos legítimos: capitán inscribe su equipo, organizador
 *   inscribe equipos sin capitán y gestiona equipos con inscripción aceptada.
 *
 * SQLite :memory: con migraciones reales + RolesSeeder. Usuarios compartidos
 * por clase (2 registros) para no chocar con el rate limit de auth.
 */
class OwnershipHardeningTest extends TestCase
{
    private static PDO $pdo;
    private static int $seq = 0;
    /** @var array{0:string,1:int}|null */
    private static ?array $userA = null;
    /** @var array{0:string,1:int}|null */
    private static ?array $userB = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';

        $config = self::$app->make('config');
        foreach ($config->get('providers.core', []) as $providerClass) {
            if (class_exists($providerClass)) {
                self::$app->registerServiceProvider(new $providerClass(self::$app));
            }
        }
        foreach ($config->get('providers.app', []) as $providerClass) {
            if (class_exists($providerClass)) {
                self::$app->registerServiceProvider(new $providerClass(self::$app));
            }
        }
        foreach ($config->get('apps.registered', []) as $appName) {
            try {
                self::$app->registerApp($appName);
            } catch (\Throwable $e) {
            }
        }
        self::$app->bootServiceProviders();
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
    }

    private function dispatchJson(string $method, string $uri, array $body = [], string $token = ''): array
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'HTTP_HOST' => 'localhost',
            'CONTENT_TYPE' => 'application/json',
        ];
        if ($token !== '') {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }
        $response = self::$app->handle(new Request([], [], [], [], [], $server, json_encode($body)));
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /** @return array{0:string,1:int} token + user id */
    private function newUser(string $prefix): array
    {
        self::$seq++;
        $username = "{$prefix}_" . self::$seq;
        $email = "{$username}@test.local";
        [$status] = $this->dispatchJson('POST', '/api/auth/register', [
            'username' => $username,
            'email' => $email,
            'password' => 'clave-seg-123',
            'first_name' => $prefix,
        ]);
        $this->assertSame(201, $status, "Registro {$username}");

        [$status, $body] = $this->dispatchJson('POST', '/api/auth/login', [
            'email' => $email,
            'password' => 'clave-seg-123',
        ]);
        $this->assertSame(200, $status, "Login {$username}");

        return [$body['data']['token'], (int) $body['data']['user']['id']];
    }

    /** @return array{0:string,1:int} */
    private function userA(): array
    {
        if (self::$userA === null) {
            self::$userA = $this->newUser('dueno');
        }
        return self::$userA;
    }

    /** @return array{0:string,1:int} */
    private function userB(): array
    {
        if (self::$userB === null) {
            self::$userB = $this->newUser('atacante');
        }
        return self::$userB;
    }

    private function createTeam(string $token, string $name, array $extra = []): int
    {
        [$status, $body] = $this->dispatchJson('POST', '/api/teams', array_merge([
            'name' => $name,
            'players' => [],
        ], $extra), $token);
        $this->assertSame(201, $status, "Crear equipo {$name}: " . json_encode($body));
        return (int) $body['data']['id'];
    }

    private function createTournament(string $token, string $title, array $extra = []): int
    {
        [$status, $body] = $this->dispatchJson('POST', '/api/tournaments', array_merge([
            'title' => $title,
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'visibility' => 'publico',
        ], $extra), $token);
        $this->assertSame(201, $status, "Crear torneo {$title}: " . json_encode($body));
        return (int) $body['data']['id'];
    }

    private function insertRegistration(int $tournamentId, ?int $teamId, ?int $playerId, int $applicantId, string $status): int
    {
        $now = date('Y-m-d H:i:s');
        $stmt = self::$pdo->prepare(
            'INSERT INTO tournament_registrations (tournament_id, team_id, player_id, applicant_id, status, message, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NULL, ?, ?)'
        );
        $stmt->execute([$tournamentId, $teamId, $playerId, $applicantId, $status, $now, $now]);
        return (int) self::$pdo->lastInsertId();
    }

    private function insertPlayer(?int $userId, string $name): int
    {
        $now = date('Y-m-d H:i:s');
        self::$pdo->prepare('INSERT INTO players (user_id, name, created_at, updated_at) VALUES (?, ?, ?, ?)')
            ->execute([$userId, $name, $now, $now]);
        return (int) self::$pdo->lastInsertId();
    }

    /** Abre el torneo a inscripciones sin pasar por publish (fixture). */
    private function openTournament(int $id): void
    {
        self::$pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ?')->execute(['open', $id]);
    }

    private function adminToken(): string
    {
        [, $body] = $this->dispatchJson('POST', '/api/auth/login', [
            'email' => 'admin@apollo.local',
            'password' => 'admin123',
        ]);
        return (string) $body['data']['token'];
    }

    public function test_decide_revalidates_ownership_of_legacy_rows(): void
    {
        [$tokenA, $idA] = $this->userA();
        [$tokenB, $idB] = $this->userB();

        // Legacy: fila pending con jugador ajeno insertada directamente.
        $playerA = $this->insertPlayer($idA, 'Legacy jugador ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Legacy individual ' . self::$seq, ['is_individual' => true]);
        $rid = $this->insertRegistration($torneoB, null, $playerA, $idB, 'pending');

        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations/{$rid}/decide", ['action' => 'accepted'], $tokenB);
        $this->assertSame(409, $status, 'legacy con jugador ajeno no se acepta: ' . json_encode($body));
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM tournament_participants WHERE tournament_id = ?');
        $stmt->execute([$torneoB]);
        $this->assertSame(0, (int) $stmt->fetchColumn(), 'sin participante creado');

        // Equipo con capitán ajeno (legacy) → 409.
        $teamA = $this->createTeam($tokenA, 'Legacy equipo ' . self::$seq);
        $torneoC = $this->createTournament($tokenB, 'Legacy equipos ' . self::$seq);
        $rid2 = $this->insertRegistration($torneoC, $teamA, null, $idB, 'pending');
        [$status] = $this->dispatchJson('POST', "/api/tournaments/{$torneoC}/registrations/{$rid2}/decide", ['action' => 'accepted'], $tokenB);
        $this->assertSame(409, $status, 'legacy con equipo ajeno no se acepta');

        // Legítimo: equipo sin dueño → se acepta.
        $teamSinDueno = $this->createTeam($tokenA, 'Legacy sin dueno ' . self::$seq, ['captains' => []]);
        $torneoD = $this->createTournament($tokenB, 'Legacy unowned ' . self::$seq);
        $rid3 = $this->insertRegistration($torneoD, $teamSinDueno, null, $idB, 'pending');
        [$status] = $this->dispatchJson('POST', "/api/tournaments/{$torneoD}/registrations/{$rid3}/decide", ['action' => 'accepted'], $tokenB);
        $this->assertSame(200, $status, 'equipo sin dueño se acepta');
    }

    public function test_player_create_cannot_link_foreign_user(): void
    {
        [, $idA] = $this->userA();
        [$tokenB, $idB] = $this->userB();

        [$status, $body] = $this->dispatchJson('POST', '/api/players', [
            'name' => 'Vinculo ajeno ' . self::$seq,
            'user_id' => $idA,
        ], $tokenB);
        $this->assertSame(403, $status, 'no puede vincular a otra cuenta: ' . json_encode($body));

        [$status] = $this->dispatchJson('POST', '/api/players', [
            'name' => 'Vinculo propio ' . self::$seq,
            'user_id' => $idB,
        ], $tokenB);
        $this->assertSame(201, $status, 'puede vincularse a sí mismo');

        [$status] = $this->dispatchJson('POST', '/api/players', [
            'name' => 'Vinculo admin ' . self::$seq,
            'user_id' => $idA,
        ], $this->adminToken());
        $this->assertSame(201, $status, 'el admin sí puede vincular a cualquiera');
    }

    public function test_retired_link_does_not_grant_management(): void
    {
        [$tokenA] = $this->userA();
        [, $idB] = $this->userB();

        $playerB = $this->insertPlayer($idB, 'Retirado ' . self::$seq);
        $equipoA = $this->createTeam($tokenA, 'Equipo retiro ' . self::$seq);
        $now = date('Y-m-d H:i:s');
        self::$pdo->prepare('INSERT INTO team_players (team_id, player_id, joined_at) VALUES (?, ?, ?)')
            ->execute([$equipoA, $playerB, $now]);

        [$status] = $this->dispatchJson('PUT', "/api/players/{$playerB}", ['name' => 'Activo ' . self::$seq], $tokenA);
        $this->assertSame(200, $status, 'un vínculo activo concede gestión');

        self::$pdo->prepare('UPDATE team_players SET left_at = ? WHERE team_id = ? AND player_id = ?')
            ->execute([$now, $equipoA, $playerB]);
        [$status] = $this->dispatchJson('PUT', "/api/players/{$playerB}", ['name' => 'Retirado ' . self::$seq], $tokenA);
        $this->assertSame(403, $status, 'un vínculo retirado no concede gestión');
    }

    public function test_organizer_cannot_register_captain_owned_team(): void
    {
        [$tokenA] = $this->userA();
        [$tokenB] = $this->userB();

        $teamA = $this->createTeam($tokenA, 'Equipo con dueno ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Torneo atacante ' . self::$seq);

        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations", [
            'team_id' => $teamA,
        ], $tokenB);

        $this->assertSame(403, $status, 'El organizador no puede inscribir un equipo con capitán ajeno: ' . json_encode($body));
    }

    public function test_pending_registration_does_not_grant_team_management(): void
    {
        [$tokenA] = $this->userA();
        [$tokenB, $idB] = $this->userB();

        $teamA = $this->createTeam($tokenA, 'Equipo victima ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Torneo escalador ' . self::$seq);

        // Fila pending insertada directamente (simula el vector original y
        // cualquier dato legado): no debe conceder gestión.
        $this->insertRegistration($torneoB, $teamA, null, $idB, 'pending');

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamA}", ['name' => 'HACKEADO'], $tokenB);
        $this->assertSame(403, $status, 'Una inscripción pending no concede gestión del equipo: ' . json_encode($body));
    }

    public function test_organizer_can_register_unowned_team(): void
    {
        [$tokenA] = $this->userA();
        [$tokenB] = $this->userB();

        // Alta sin dueño: `captains: []` explícito (flujo del organizador).
        $teamSinDueno = $this->createTeam($tokenA, 'Equipo sin dueno ' . self::$seq, ['captains' => []]);
        $torneoB = $this->createTournament($tokenB, 'Torneo abierto ' . self::$seq);

        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations", [
            'team_id' => $teamSinDueno,
        ], $tokenB);

        $this->assertSame(201, $status, 'El organizador sí inscribe equipos sin capitán: ' . json_encode($body));
    }

    public function test_captain_can_register_own_team(): void
    {
        [$tokenA] = $this->userA();
        [$tokenB] = $this->userB();

        $teamA = $this->createTeam($tokenA, 'Equipo propio ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Torneo ajeno ' . self::$seq);
        $this->openTournament($torneoB);

        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations", [
            'team_id' => $teamA,
        ], $tokenA);

        $this->assertSame(201, $status, 'El capitán inscribe su propio equipo: ' . json_encode($body));
    }

    public function test_accepted_registration_allows_organizer_management(): void
    {
        [$tokenA] = $this->userA();
        [$tokenB] = $this->userB();

        $teamA = $this->createTeam($tokenA, 'Equipo aceptado ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Torneo con aceptada ' . self::$seq);
        $this->openTournament($torneoB);

        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations", [
            'team_id' => $teamA,
        ], $tokenA);
        $this->assertSame(201, $status);
        $registrationId = (int) $body['data']['id'];

        [$status] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations/{$registrationId}/decide", [
            'action' => 'accepted',
        ], $tokenB);
        $this->assertSame(200, $status, 'El organizador acepta la inscripción');

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamA}", ['name' => 'Gestionada ' . self::$seq], $tokenB);
        $this->assertSame(200, $status, 'El organizador gestiona un equipo con inscripción aceptada: ' . json_encode($body));
    }

    public function test_pending_player_registration_does_not_grant_management(): void
    {
        [, $idA] = $this->userA();
        [$tokenB, $idB] = $this->userB();

        $playerId = $this->insertPlayer($idA, 'Jugador victima ' . self::$seq);

        $torneoB = $this->createTournament($tokenB, 'Torneo individual ' . self::$seq, ['is_individual' => true]);
        $this->insertRegistration($torneoB, null, $playerId, $idB, 'pending');

        [$status, $body] = $this->dispatchJson('PUT', "/api/players/{$playerId}", ['name' => 'HACKEADO'], $tokenB);
        $this->assertSame(403, $status, 'Una inscripción pending no concede gestión del jugador: ' . json_encode($body));
    }

    public function test_organizer_cannot_claim_foreign_player_via_registration(): void
    {
        [, $idA] = $this->userA();
        [$tokenB] = $this->userB();

        $playerA = $this->insertPlayer($idA, 'Jugador ajeno ' . self::$seq);
        $torneoB = $this->createTournament($tokenB, 'Individual atacante ' . self::$seq, ['is_individual' => true]);

        // El organizador tampoco puede inscribir jugadores con dueño ajeno
        // (mismo criterio que los equipos, sin bypass).
        [$status, $body] = $this->dispatchJson('POST', "/api/tournaments/{$torneoB}/registrations", [
            'player_id' => $playerA,
        ], $tokenB);
        $this->assertSame(403, $status, 'El organizador no puede inscribir un jugador ajeno: ' . json_encode($body));
    }

    public function test_captain_cannot_claim_foreign_player_via_roster(): void
    {
        [, $idA] = $this->userA();
        [$tokenB] = $this->userB();

        $playerA = $this->insertPlayer($idA, 'Jugador pivot ' . self::$seq);
        $equipoB = $this->createTeam($tokenB, 'Equipo pivot ' . self::$seq);

        // Pivot: meter el jugador ajeno en la plantilla propia no debe conceder
        // su gestión (PlayerService: capitán de un equipo que lo contiene).
        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$equipoB}", [
            'players' => [['player_id' => $playerA, 'name' => 'x']],
        ], $tokenB);
        $this->assertSame(403, $status, 'Un capitán no puede reclamar un jugador ajeno en su plantilla: ' . json_encode($body));
    }

    public function test_legit_player_links_are_preserved(): void
    {
        [$tokenA, $idA] = $this->userA();

        $propio = $this->insertPlayer($idA, 'Propio ' . self::$seq);
        $sinDueno = $this->insertPlayer(null, 'Sin dueno ' . self::$seq);
        $equipoA = $this->createTeam($tokenA, 'Equipo legit ' . self::$seq);

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$equipoA}", [
            'players' => [
                ['player_id' => $propio, 'name' => 'Propio'],
                ['player_id' => $sinDueno, 'name' => 'Sin dueno'],
            ],
        ], $tokenA);
        $this->assertSame(200, $status, 'Vincular jugadores propios o sin dueño sigue permitido: ' . json_encode($body));
    }
}
