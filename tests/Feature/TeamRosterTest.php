<?php

namespace Tests\Feature;

use Apollo\Core\Http\Request;
use Tests\SqliteTestCase;

/**
 * Plantilla de equipo (roster): position/is_starter/is_captain en team_players
 * a través de POST/PUT /api/teams, alta sin dueño con `captains: []` y datos
 * del representante (owner_name/owner_email/owner_phone).
 * SQLite :memory: con migraciones reales, kernel in-process.
 */
class TeamRosterTest extends SqliteTestCase
{
    private const PASSWORD = 'clave-roster-1';

    protected static function migrarBD(): bool
    {
        return true;
    }

    protected static function sqliteFreshPerTest(): bool
    {
        return true;
    }

    public static function setUpBeforeClass(): void
    {
        // Entorno determinista para el kernel/JWT (equivalente a Tests\TestCase)
        $_ENV['APP_DEBUG'] = false;
        $_ENV['JWT_SECRET_KEY'] = 'unit-test-secret-0123456789abcdef';
        $_ENV['JWT_ALGORITHM'] = 'HS256';
        $_ENV['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DRIVER'] = 'sqlite';
        $_ENV['DB_DATABASE'] = ':memory:';

        // Bootea Application + config + SQLite :memory: y corre las migraciones
        parent::setUpBeforeClass();

        // El kernel in-process necesita providers y rutas registradas
        $app = app();
        $config = $app->make('config');
        foreach ($config->get('providers.core', []) as $providerClass) {
            if (class_exists($providerClass)) {
                $app->registerServiceProvider(new $providerClass($app));
            }
        }
        foreach ($config->get('providers.app', []) as $providerClass) {
            if (class_exists($providerClass)) {
                $app->registerServiceProvider(new $providerClass($app));
            }
        }
        foreach ($config->get('apps.registered', []) as $appName) {
            try {
                $app->registerApp($appName);
            } catch (\Throwable $e) {
            }
        }
        $app->bootServiceProviders();
    }

    protected function setUp(): void
    {
        parent::setUp();

        // sqliteFreshPerTest() entrega una BD :memory: vacía por test:
        // reaplicar las migraciones reales antes de cada caso.
        self::migrar();
    }

    /**
     * Migraciones reales (database/migrations/*.php) sobre la conexión actual.
     */
    private static function migrar(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($files);

        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }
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
        $response = app()->handle(new Request([], [], [], [], [], $server, json_encode($body)));
        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
    }

    /**
     * Registra y loguea un usuario; devuelve [token, id].
     */
    private function usuario(string $username, string $email): array
    {
        // El rate limit de auth no es objeto de este test: ventana limpia
        self::$pdo->exec('DELETE FROM rate_limits');

        [$status] = $this->dispatchJson('POST', '/api/auth/register', [
            'username' => $username,
            'email' => $email,
            'password' => self::PASSWORD,
        ]);
        $this->assertSame(201, $status, "Registro {$email}");

        [$status, $body] = $this->dispatchJson('POST', '/api/auth/login', [
            'email' => $email,
            'password' => self::PASSWORD,
        ]);
        $this->assertSame(200, $status, "Login {$email}");

        $stmt = self::$pdo->prepare('SELECT id FROM users WHERE email = ?');
        $stmt->execute([$email]);

        return [$body['data']['token'], (int) $stmt->fetchColumn()];
    }

    /**
     * Jugadores de la respuesta indexados por nombre.
     */
    private function porNombre(array $players): array
    {
        $indexed = [];
        foreach ($players as $player) {
            $indexed[$player['name']] = $player;
        }

        return $indexed;
    }

    public function test_create_team_persists_roster_fields(): void
    {
        [$token] = $this->usuario('roster_crear', 'roster.crear@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Roster FC',
            'players' => [
                ['name' => 'Ana Delantera', 'jersey_number' => '9', 'position' => 'Delantero (DEL)', 'is_starter' => true],
                ['name' => 'Gari Portero', 'position' => 'Portero (POR)', 'is_starter' => false],
            ],
        ], $token);

        $this->assertSame(201, $status, 'Alta de equipo con plantilla');
        $this->assertCount(2, $body['data']['players']);

        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals('Delantero (DEL)', $players['Ana Delantera']['position']);
        $this->assertEquals(1, $players['Ana Delantera']['is_starter']);
        $this->assertEquals('Portero (POR)', $players['Gari Portero']['position']);
        $this->assertEquals(0, $players['Gari Portero']['is_starter']);
    }

    public function test_create_and_update_team_persists_formation(): void
    {
        [$token] = $this->usuario('roster_formacion', 'roster.formacion@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Formación FC',
            'formation' => '3-2-2#8',
        ], $token);
        $this->assertSame(201, $status, 'Alta con formación');
        $this->assertSame('3-2-2#8', $body['data']['formation']);

        $teamId = (int) $body['data']['id'];

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'formation' => '4-3-3',
        ], $token);
        $this->assertSame(200, $status, 'PUT de formación');
        $this->assertSame('4-3-3', $body['data']['formation']);

        // Vuelta al tablero automático: null explícito limpia la formación.
        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'formation' => null,
        ], $token);
        $this->assertSame(200, $status, 'PUT sin formación');
        $this->assertNull($body['data']['formation']);
    }

    public function test_update_team_changes_roster_fields(): void
    {
        [$token] = $this->usuario('roster_editar', 'roster.editar@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Roster Edit FC',
            'players' => [
                ['name' => 'Ana Delantera', 'jersey_number' => '9', 'position' => 'Delantero (DEL)', 'is_starter' => true],
                ['name' => 'Gari Portero', 'position' => 'Portero (POR)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(201, $status, 'Alta previa al PUT');

        $teamId = (int) $body['data']['id'];
        $ids = [];
        foreach ($body['data']['players'] as $p) {
            $ids[$p['name']] = (int) $p['id'];
        }

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'players' => [
                ['player_id' => $ids['Ana Delantera'], 'jersey_number' => '9', 'position' => 'Mediocampista (MED)', 'is_starter' => false],
                ['player_id' => $ids['Gari Portero'], 'position' => 'Portero (POR)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(200, $status, 'PUT de plantilla');

        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals('Mediocampista (MED)', $players['Ana Delantera']['position']);
        $this->assertEquals(0, $players['Ana Delantera']['is_starter']);

        // Persistido: GET devuelve los mismos valores
        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');

        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals('Mediocampista (MED)', $players['Ana Delantera']['position']);
        $this->assertEquals(0, $players['Ana Delantera']['is_starter']);
        $this->assertEquals(1, $players['Gari Portero']['is_starter']);
    }

    public function test_create_team_with_explicit_empty_captains_has_no_owner(): void
    {
        [$token] = $this->usuario('roster_sin_dueno', 'roster.sin.dueno@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Sin Dueño FC',
            'captains' => [],
        ], $token);

        $this->assertSame(201, $status, 'Alta con captains explícitamente vacío');
        $this->assertSame([], $body['data']['captains']);
    }

    public function test_create_team_without_captains_uses_creator(): void
    {
        [$token, $userId] = $this->usuario('roster_creador', 'roster.creador@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Con Creador FC',
        ], $token);

        $this->assertSame(201, $status, 'Alta sin captains');
        $this->assertCount(1, $body['data']['captains']);
        $this->assertSame($userId, (int) $body['data']['captains'][0]['id']);
    }

    public function test_create_team_persists_owner_fields(): void
    {
        [$token] = $this->usuario('roster_dueno', 'roster.dueno@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Dueño FC',
            'owner_name' => '  Rosa Dueña  ',
            'owner_email' => 'rosa.duena@test.local',
            'owner_phone' => '+34 600 111 222',
        ], $token);

        $this->assertSame(201, $status, 'Alta con datos del representante');
        $this->assertSame('Rosa Dueña', $body['data']['owner_name']);
        $this->assertSame('rosa.duena@test.local', $body['data']['owner_email']);
        $this->assertSame('+34 600 111 222', $body['data']['owner_phone']);
        $teamId = (int) $body['data']['id'];

        // Persistido: GET devuelve los mismos valores
        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');
        $this->assertSame('Rosa Dueña', $body['data']['owner_name']);
        $this->assertSame('rosa.duena@test.local', $body['data']['owner_email']);
        $this->assertSame('+34 600 111 222', $body['data']['owner_phone']);
    }

    public function test_update_team_changes_owner_phone(): void
    {
        [$token] = $this->usuario('roster_dueno_editar', 'roster.dueno.editar@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Dueño Edit FC',
            'owner_phone' => '+34 600 111 222',
        ], $token);
        $this->assertSame(201, $status, 'Alta previa al PUT');
        $teamId = (int) $body['data']['id'];

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'owner_phone' => '+34 600 333 444',
        ], $token);
        $this->assertSame(200, $status, 'PUT del representante');
        $this->assertSame('+34 600 333 444', $body['data']['owner_phone']);

        // Persistido: GET devuelve el teléfono nuevo
        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');
        $this->assertSame('+34 600 333 444', $body['data']['owner_phone']);

        // Teléfono solo-dígitos: el validador no debe interpretarlo como número
        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'owner_phone' => '600111222',
        ], $token);
        $this->assertSame(200, $status, 'PUT con teléfono solo-dígitos');
        $this->assertSame('600111222', $body['data']['owner_phone']);

        // Formato inválido: letras → 422
        [$status] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'owner_phone' => 'llamar a Rosa',
        ], $token);
        $this->assertSame(422, $status, 'Teléfono con letras rechazado');
    }

    public function test_update_team_keeps_only_one_captain(): void
    {
        [$token] = $this->usuario('roster_cap', 'roster.cap@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Un Capitán FC',
            'players' => [
                ['name' => 'Ana Delantera', 'position' => 'Delantero (DEL)'],
                ['name' => 'Gari Portero', 'position' => 'Portero (POR)'],
            ],
        ], $token);
        $this->assertSame(201, $status, 'Alta previa con dos jugadores');
        $teamId = (int) $body['data']['id'];

        $ids = [];
        foreach ($body['data']['players'] as $p) {
            $ids[$p['name']] = (int) $p['id'];
        }

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'players' => [
                ['player_id' => $ids['Ana Delantera'], 'position' => 'Delantero (DEL)', 'is_captain' => true],
                ['player_id' => $ids['Gari Portero'], 'position' => 'Portero (POR)', 'is_captain' => true],
            ],
        ], $token);
        $this->assertSame(200, $status, 'PUT con dos capitanes marcados');

        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals(1, $players['Ana Delantera']['is_captain'], 'El primero conserva la capitanía');
        $this->assertEquals(0, $players['Gari Portero']['is_captain'], 'El segundo se normaliza a 0');

        // Persistido: GET devuelve la misma normalización
        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');
        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals(1, $players['Ana Delantera']['is_captain']);
        $this->assertEquals(0, $players['Gari Portero']['is_captain']);
    }

    public function test_captains_payload_includes_phone(): void
    {
        [$token, $userId] = $this->usuario('roster_cap_phone', 'roster.cap.phone@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Cap Phone FC',
            'captains' => [$userId],
        ], $token);
        $this->assertSame(201, $status, 'Alta con capitán explícito');
        $teamId = (int) $body['data']['id'];

        $this->assertCount(1, $body['data']['captains']);
        $this->assertArrayHasKey('phone', $body['data']['captains'][0]);
        $this->assertNull($body['data']['captains'][0]['phone'], 'Sin teléfono registrado');

        // Con teléfono en users, GET lo devuelve
        self::$pdo->prepare('UPDATE users SET phone = ? WHERE id = ?')->execute(['699888777', $userId]);

        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');
        $this->assertArrayHasKey('phone', $body['data']['captains'][0]);
        $this->assertSame('699888777', $body['data']['captains'][0]['phone']);
    }

    public function test_create_team_generates_slug_without_accents(): void
    {
        [$token] = $this->usuario('roster_slug', 'roster.slug@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Águilas FC',
        ], $token);
        $this->assertSame(201, $status, 'Alta de equipo con slug');
        $this->assertSame('aguilas-fc', $body['data']['slug']);
    }

    public function test_create_team_desambiguates_repeated_slug(): void
    {
        [$token] = $this->usuario('roster_slug_dup', 'roster.slug.dup@test.local');

        [$status, $primero] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Leones FC',
        ], $token);
        $this->assertSame(201, $status);
        $this->assertSame('leones-fc', $primero['data']['slug']);

        [$status, $segundo] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Leones FC',
        ], $token);
        $this->assertSame(201, $status, 'Segundo equipo con el mismo nombre');
        $this->assertNotSame($primero['data']['slug'], $segundo['data']['slug']);
        $this->assertMatchesRegularExpression('/^leones-fc-[0-9a-f]{6}$/', $segundo['data']['slug']);
    }

    public function test_update_team_keeps_slug_stable_when_renaming(): void
    {
        [$token] = $this->usuario('roster_slug_edit', 'roster.slug.edit@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Nombre Original',
        ], $token);
        $this->assertSame(201, $status);
        $teamId = (int) $body['data']['id'];
        $slugOriginal = $body['data']['slug'];

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'name' => 'Nombre Nuevo',
        ], $token);
        $this->assertSame(200, $status, 'Renombrar el equipo');
        $this->assertSame('Nombre Nuevo', $body['data']['name']);
        $this->assertSame($slugOriginal, $body['data']['slug'], 'El slug es un permalink estable');
    }

    public function test_search_by_name_still_works_after_slug(): void
    {
        [$token] = $this->usuario('roster_slug_search', 'roster.slug.search@test.local');

        $this->dispatchJson('POST', '/api/teams', ['name' => 'Buscables FC'], $token);
        [$status, $body] = $this->dispatchJson('GET', '/api/teams?q=buscables', [], $token);
        $this->assertSame(200, $status);
        $this->assertNotEmpty($body['data']);
        $this->assertSame('Buscables FC', $body['data'][0]['name']);
        $this->assertSame('buscables-fc', $body['data'][0]['slug']);
    }

    public function test_mine_lists_only_teams_where_actor_is_captain(): void
    {
        [$tokenA] = $this->usuario('mine_cap_a', 'mine.cap.a@test.local');
        [$tokenB] = $this->usuario('mine_cap_b', 'mine.cap.b@test.local');

        // A: equipo propio (el creador es capitán por defecto)
        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Mi Equipo FC',
            'players' => [['name' => 'Ana', 'jersey_number' => '10']],
        ], $tokenA);
        $this->assertSame(201, $status, 'Alta del equipo propio');

        // A: equipo sin dueño de cuenta (captains: []) → NO es suyo
        $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Sin Dueño FC',
            'captains' => [],
        ], $tokenA);

        // B: un equipo ajeno
        $this->dispatchJson('POST', '/api/teams', ['name' => 'Ajeno FC'], $tokenB);

        [$status, $body] = $this->dispatchJson('GET', '/api/teams/mine', [], $tokenA);
        $this->assertSame(200, $status, 'Listado de equipos propios');
        $this->assertCount(1, $body['data']);
        $this->assertSame('Mi Equipo FC', $body['data'][0]['name']);
        $this->assertSame(1, (int) $body['data'][0]['players_count']);
        $this->assertSame('mi-equipo-fc', $body['data'][0]['slug']);
    }

    /**
     * F-BUG-16: guardar la plantilla sin `player_id` (como hacía el front antes
     * del fix) creaba jugadores nuevos en cada guardado y la plantilla se
     * duplicaba. El GET solo debe devolver jugadores activos (left_at NULL).
     */
    public function test_saving_without_player_ids_does_not_duplicate_the_roster(): void
    {
        [$token] = $this->usuario('roster_dup', 'roster.dup@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Roster Duplicado FC',
            'players' => [
                ['name' => 'Ana Delantera', 'position' => 'Delantero (DEL)', 'is_starter' => true],
                ['name' => 'Gari Portero', 'position' => 'Portero (POR)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(201, $status, 'Alta previa al PUT');
        $teamId = (int) $body['data']['id'];

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'players' => [
                ['name' => 'Ana Delantera', 'position' => 'Mediocampista (MED)', 'is_starter' => false],
                ['name' => 'Gari Portero', 'position' => 'Portero (POR)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(200, $status, 'PUT sin player_id');
        $this->assertCount(2, $body['data']['players'], 'La respuesta no debe traer bajas');

        [$status, $body] = $this->dispatchJson('GET', "/api/teams/{$teamId}", [], $token);
        $this->assertSame(200, $status, 'GET del equipo');
        $this->assertCount(2, $body['data']['players'], 'La plantilla sigue teniendo 2, no 4');

        $players = $this->porNombre($body['data']['players']);
        $this->assertEquals('Mediocampista (MED)', $players['Ana Delantera']['position']);
        $this->assertEquals('Portero (POR)', $players['Gari Portero']['position']);
    }

    /** F-BUG-16: con `player_id` la API actualiza en sitio (los ids no cambian). */
    public function test_update_with_player_ids_keeps_the_same_players(): void
    {
        [$token] = $this->usuario('roster_ids', 'roster.ids@test.local');

        [$status, $body] = $this->dispatchJson('POST', '/api/teams', [
            'name' => 'Roster Ids FC',
            'players' => [
                ['name' => 'Ana Delantera', 'position' => 'Delantero (DEL)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(201, $status, 'Alta previa');
        $teamId = (int) $body['data']['id'];
        $playerId = (int) $body['data']['players'][0]['id'];

        $jugadoresAntes = (int) self::$pdo->query('SELECT COUNT(*) FROM players')->fetchColumn();

        [$status, $body] = $this->dispatchJson('PUT', "/api/teams/{$teamId}", [
            'players' => [
                ['player_id' => $playerId, 'name' => 'Ana Delantera', 'position' => 'Extremo (EXT)', 'is_starter' => true],
            ],
        ], $token);
        $this->assertSame(200, $status, 'PUT con player_id');
        $this->assertCount(1, $body['data']['players']);
        $this->assertSame(
            $playerId,
            (int) $body['data']['players'][0]['id'],
            'El jugador se actualiza en sitio, no se recrea'
        );
        $this->assertEquals('Extremo (EXT)', $body['data']['players'][0]['position']);

        // Con id no se crean jugadores nuevos (el bug creaba uno por guardado).
        $jugadoresDespues = (int) self::$pdo->query('SELECT COUNT(*) FROM players')->fetchColumn();
        $this->assertSame($jugadoresAntes, $jugadoresDespues, 'El guardado no debe crear jugadores');
    }
}
