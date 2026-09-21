<?php

namespace Tests\Feature;

use Apollo\Core\Database\Connection\DatabaseManager;
use Apollo\Core\Http\Request;
use Tests\TestCase;
use PDO;

/**
 * SEC-02 (FIX-02): gate de lectura pública.
 *
 * - Anónimo: solo `visibility=public` + estado público (open/live/finished/paused)
 *   en los 6 endpoints públicos; el resto → 404 (no revela existencia).
 * - Organizador autenticado (Bearer) y admin: leen sus borradores/privados.
 * - El listado anónimo sigue excluyendo drafts/privados.
 *
 * SQLite :memory: con migraciones reales + RolesSeeder.
 */
class TournamentVisibilityTest extends TestCase
{
    private static PDO $pdo;
    private static int $seq = 0;
    private static ?string $adminToken = null;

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

    private function adminToken(): string
    {
        if (self::$adminToken === null) {
            [, $body] = $this->dispatchJson('POST', '/api/auth/login', [
                'email' => 'admin@apollo.local',
                'password' => 'admin123',
            ]);
            self::$adminToken = $body['data']['token'];
        }
        return self::$adminToken;
    }

    private function userToken(string $prefix): string
    {
        self::$seq++;
        $username = "{$prefix}_" . self::$seq;
        $email = "{$username}@test.local";
        [$status] = $this->dispatchJson('POST', '/api/auth/register', [
            'username' => $username,
            'email' => $email,
            'password' => 'clave-vis-123',
        ]);
        $this->assertSame(201, $status, "Registro {$username}");
        [, $body] = $this->dispatchJson('POST', '/api/auth/login', [
            'email' => $email,
            'password' => 'clave-vis-123',
        ]);
        return $body['data']['token'];
    }

    private function createTournament(string $token, string $visibility = 'publico'): int
    {
        self::$seq++;
        [$status, $body] = $this->dispatchJson('POST', '/api/tournaments', [
            'title' => 'Visibilidad ' . self::$seq,
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'visibility' => $visibility,
        ], $token);
        $this->assertSame(201, $status, 'Crear torneo: ' . json_encode($body));
        return (int) $body['data']['id'];
    }

    /** @return string[] */
    private function readEndpoints(int $id): array
    {
        return [
            "/api/tournaments/{$id}",
            "/api/tournaments/{$id}/participants",
            "/api/tournaments/{$id}/draws",
            "/api/tournaments/{$id}/matches",
            "/api/tournaments/{$id}/standings",
            "/api/tournaments/{$id}/announcements",
        ];
    }

    private function setStatus(int $id, string $status, ?string $visibility = null): void
    {
        if ($visibility !== null) {
            self::$pdo->prepare('UPDATE tournaments SET status = ?, visibility = ? WHERE id = ?')->execute([$status, $visibility, $id]);
            return;
        }
        self::$pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ?')->execute([$status, $id]);
    }

    public function test_anonymous_cannot_read_draft_endpoints(): void
    {
        $id = $this->createTournament($this->adminToken());

        foreach ($this->readEndpoints($id) as $uri) {
            [$status] = $this->dispatchJson('GET', $uri);
            $this->assertSame(404, $status, "Anónimo no lee draft: {$uri}");
        }
    }

    public function test_organizer_can_read_own_draft(): void
    {
        $token = $this->adminToken();
        $id = $this->createTournament($token);

        foreach ($this->readEndpoints($id) as $uri) {
            [$status] = $this->dispatchJson('GET', $uri, [], $token);
            $this->assertSame(200, $status, "Organizador lee su draft: {$uri}");
        }
    }

    public function test_third_party_cannot_read_draft(): void
    {
        $id = $this->createTournament($this->adminToken());
        $otro = $this->userToken('tercero');

        foreach ($this->readEndpoints($id) as $uri) {
            [$status] = $this->dispatchJson('GET', $uri, [], $otro);
            $this->assertSame(404, $status, "Tercero no lee draft ajeno: {$uri}");
        }
    }

    public function test_anonymous_can_read_public_open(): void
    {
        $id = $this->createTournament($this->adminToken());
        $this->setStatus($id, 'open');

        foreach ($this->readEndpoints($id) as $uri) {
            [$status] = $this->dispatchJson('GET', $uri);
            $this->assertSame(200, $status, "Anónimo lee público+open: {$uri}");
        }
    }

    public function test_private_tournament_is_not_public(): void
    {
        $token = $this->adminToken();
        $id = $this->createTournament($token, 'privado');
        $this->setStatus($id, 'open');

        [$status] = $this->dispatchJson('GET', "/api/tournaments/{$id}");
        $this->assertSame(404, $status, 'Anónimo no lee un torneo privado aunque esté open');

        [$status] = $this->dispatchJson('GET', "/api/tournaments/{$id}", [], $token);
        $this->assertSame(200, $status, 'El organizador sí lee su torneo privado');
    }

    public function test_public_listing_excludes_drafts(): void
    {
        $id = $this->createTournament($this->adminToken());

        [$status, $body] = $this->dispatchJson('GET', '/api/tournaments?perPage=100');
        $this->assertSame(200, $status);
        $ids = array_map(static fn ($t) => (int) $t['id'], $body['data'] ?? []);
        $this->assertNotContains($id, $ids, 'El listado anónimo no incluye drafts');
    }
}
