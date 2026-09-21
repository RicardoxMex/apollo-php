<?php

namespace Tests\Feature;

use Apollo\Core\Auth\JWTManager;
use Apollo\Core\Database\Connection\DatabaseManager;
use Apollo\Core\Http\Request;
use Tests\TestCase;
use PDO;

/**
 * FIX-03 (auth): rotación de refresh, binding sesión↔`sub`, contraseñas
 * hasheadas en la API de Users (sin 500 por columnas inexistentes).
 *
 * SQLite :memory: con migraciones reales + RolesSeeder.
 */
class AuthHardeningTest extends TestCase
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

    /** @return array{0:string,1:int} token + user id */
    private function newUser(string $prefix): array
    {
        self::$seq++;
        $username = "{$prefix}_" . self::$seq;
        $email = "{$username}@test.local";
        [$status] = $this->dispatchJson('POST', '/api/auth/register', [
            'username' => $username,
            'email' => $email,
            'password' => 'clave-auth-123',
        ]);
        $this->assertSame(201, $status, "Registro {$username}");

        [$status, $body] = $this->dispatchJson('POST', '/api/auth/login', [
            'email' => $email,
            'password' => 'clave-auth-123',
        ]);
        $this->assertSame(200, $status, "Login {$username}");

        return [$body['data']['token'], (int) $body['data']['user']['id']];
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

    public function test_refresh_rotates_token(): void
    {
        [$token] = $this->newUser('refresh');

        [$status, $body] = $this->dispatchJson('POST', '/api/auth/refresh', [], $token);
        $this->assertSame(200, $status, 'refresh: ' . json_encode($body));
        $newToken = (string) ($body['data']['token'] ?? '');
        $this->assertNotSame('', $newToken);

        [$status] = $this->dispatchJson('GET', '/api/auth/profile', [], $newToken);
        $this->assertSame(200, $status, 'el token nuevo funciona');

        [$status] = $this->dispatchJson('GET', '/api/auth/profile', [], $token);
        $this->assertSame(401, $status, 'el token anterior queda revocado');
    }

    public function test_token_sub_must_match_session_user(): void
    {
        [$tokenA, $idA] = $this->newUser('sub_a');
        [, $idB] = $this->newUser('sub_b');

        // jti de una sesión válida de B
        $stmt = self::$pdo->prepare('SELECT token_id FROM user_sessions WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$idB]);
        $jtiB = (string) $stmt->fetchColumn();
        $this->assertNotSame('', $jtiB);

        // Token firmado con el secreto de test: jti de B + sub de A.
        $forged = JWTManager::generateToken([
            'sub' => $idA,
            'jti' => $jtiB,
            'username' => 'forged',
            'email' => 'forged@test.local',
            'roles' => [],
            'permissions' => [],
        ]);

        [$status] = $this->dispatchJson('GET', '/api/auth/profile', [], $forged);
        $this->assertSame(401, $status, 'sub ajeno con jti válido debe rechazarse');

        [$status] = $this->dispatchJson('GET', '/api/auth/profile', [], $tokenA);
        $this->assertSame(200, $status, 'el token legítimo de A sigue funcionando');
    }

    public function test_users_api_hashes_password_on_create_and_update(): void
    {
        $admin = $this->adminToken();
        self::$seq++;
        $username = 'api_user_' . self::$seq;
        $email = 'api.user.' . self::$seq . '@test.local';

        [$status, $body] = $this->dispatchJson('POST', '/api/users', [
            'username' => $username,
            'email' => $email,
            'password' => 'clave-api-1',
        ], $admin);
        $this->assertSame(201, $status, 'crear usuario: ' . json_encode($body));

        // La contraseña en BD está hasheada
        $stmt = self::$pdo->prepare('SELECT id, password FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertNotFalse($row);
        $this->assertNotSame('clave-api-1', $row['password']);
        $this->assertTrue(password_verify('clave-api-1', $row['password']));

        // Login con la contraseña creada por la API
        [$status] = $this->dispatchJson('POST', '/api/auth/login', ['email' => $email, 'password' => 'clave-api-1']);
        $this->assertSame(200, $status, 'login con la contraseña creada');

        // PUT con contraseña nueva
        [$status, $body] = $this->dispatchJson('PUT', "/api/users/{$row['id']}", ['password' => 'clave-api-2'], $admin);
        $this->assertSame(200, $status, 'update password: ' . json_encode($body));

        [$status] = $this->dispatchJson('POST', '/api/auth/login', ['email' => $email, 'password' => 'clave-api-1']);
        $this->assertSame(401, $status, 'la contraseña vieja ya no sirve');
        [$status] = $this->dispatchJson('POST', '/api/auth/login', ['email' => $email, 'password' => 'clave-api-2']);
        $this->assertSame(200, $status, 'la contraseña nueva funciona');

        // La API nunca devuelve password
        [$status, $body] = $this->dispatchJson('GET', "/api/users/{$row['id']}", [], $admin);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('"password"', json_encode($body));
    }

    public function test_users_api_ignores_unknown_columns_without_500(): void
    {
        $admin = $this->adminToken();

        // `name`/`role` no existen en la tabla users: antes → 500 con fuga SQL.
        [$status, $body] = $this->dispatchJson('PUT', '/api/users/1', ['name' => 'X', 'role' => 'admin'], $admin);
        $this->assertNotSame(500, $status, 'columnas inexistentes no deben romper: ' . json_encode($body));
    }

    public function test_users_search_works_without_sql_leak(): void
    {
        $admin = $this->adminToken();

        // Antes: `searchable` incluía `name` (columna inexistente) → 500 con SQLSTATE.
        [$status, $body] = $this->dispatchJson('GET', '/api/users?search=zzz_no_existe', [], $admin);
        $this->assertSame(200, $status, 'search no debe romper: ' . json_encode($body));
        $this->assertStringNotContainsString('SQLSTATE', json_encode($body));

        // Y encuentra por columnas reales (username)
        self::$seq++;
        $username = 'search_user_' . self::$seq;
        [$status] = $this->dispatchJson('POST', '/api/users', [
            'username' => $username,
            'email' => $username . '@test.local',
            'password' => 'clave-search-1',
        ], $admin);
        $this->assertSame(201, $status);

        [$status, $body] = $this->dispatchJson('GET', '/api/users?search=' . $username, [], $admin);
        $this->assertSame(200, $status);
        $this->assertContains($username, array_column($body['data'] ?? [], 'username'));
    }

    public function test_failed_authentication_clears_previous_state(): void
    {
        [$token] = $this->newUser('state');

        $service = self::$app->make(\Apps\ApolloAuth\Services\AuthService::class);
        $this->assertNotNull($service->authenticateFromToken($token));
        $this->assertNotNull($service->user());

        $this->assertNull($service->authenticateFromToken('invalid.token.here'));
        $this->assertNull($service->user());
        $this->assertNull($service->token());
    }

    public function test_seeder_verifies_existing_admin(): void
    {
        // Simula una DB previa al gate de email: admin sin verificar (F-B05-3).
        self::$pdo->prepare('UPDATE users SET email_verified_at = NULL WHERE email = ?')
            ->execute(['admin@apollo.local']);

        ob_start();
        (new \RolesSeeder())->run();
        ob_end_clean();

        $stmt = self::$pdo->prepare('SELECT email_verified_at FROM users WHERE email = ?');
        $stmt->execute(['admin@apollo.local']);
        $this->assertNotNull($stmt->fetchColumn(), 'el seeder verifica al admin existente');
    }
}
