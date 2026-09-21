<?php
// apps/Users/Services/UserService.php

namespace Apps\Users\Services;

use Apollo\Core\Http\Request;
use Apps\Users\Repositories\UserRepository;

class UserService
{
    /** Columnas reales de `users` que esta API administrativa puede escribir. */
    private const WRITABLE_FIELDS = [
        'username',
        'email',
        'first_name',
        'last_name',
        'phone',
        'status',
        'password',
    ];

    private UserRepository $user;

    public function __construct(UserRepository $user)
    {
        $this->user = $user;
    }

    public function paginate(): array
    {
        $request = Request::capture();
        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('perPage', 10);
        return $this->user->paginate($perPage, $page);
    }

    public function getAllUsers(): array
    {
        return $this->user->all();
    }

    public function getUserById(int $id): ?array
    {
        return $this->user->find($id);
    }

    public function getUserByEmail(string $email): ?array
    {
        return $this->user->query()->where('email', $email)->get();
    }

    /**
     * Filtra el payload a columnas reales (evita el 500 por `name`/`role`,
     * columnas inexistentes) y hashea la contraseña (SEC: nunca texto plano).
     */
    private function prepare(array $data, bool $requirePassword): array
    {
        $data = array_intersect_key($data, array_flip(self::WRITABLE_FIELDS));

        if (array_key_exists('password', $data)) {
            if ($data['password'] === null || $data['password'] === '') {
                unset($data['password']);
            } else {
                $data['password'] = password_hash((string) $data['password'], PASSWORD_DEFAULT);
            }
        }

        if ($requirePassword && !isset($data['password'])) {
            throw new \InvalidArgumentException('Password is required');
        }

        return $data;
    }

    public function createUser(array $data): ?string
    {
        $data = $this->prepare($data, true);

        // Validación básica
        if (empty($data['username']) || empty($data['email'])) {
            throw new \InvalidArgumentException('Username and email are required');
        }

        // Validar email
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Invalid email format');
        }

        return $this->user->create($data);
    }

    public function updateUser(int $id, array $data): int
    {
        $data = $this->prepare($data, false);

        if ($data === []) {
            // Sin columnas escribibles: no-op, pero 0 significa "no existe".
            return $this->user->find($id) ? 1 : 0;
        }

        $rows = $this->user->update($id, $data);

        // Update sin cambios reales devuelve 0 filas: el usuario sí existe.
        if ($rows === 0 && $this->user->find($id)) {
            return 1;
        }

        return $rows;
    }

    public function deleteUser(int $id): int
    {
        return $this->user->delete($id);
    }

    public function searchUsers(string $query): array
    {
        return $this->user->search($query);
    }

    public function searchUsersByEmail(string $email): array
    {
        return $this->user->advancedSearch($email, [
            'fields' => ['email'],
            'type' => 'contains'
        ]);
    }

    public function searchUsersByName(string $name, int $limit = 10): array
    {
        return $this->user->advancedSearch($name, [
            'fields' => ['name'],
            'type' => 'starts_with',
            'limit' => $limit,
            'order_by' => 'name',
            'order_direction' => 'ASC'
        ]);
    }

    public function searchUsersExact(string $term): array
    {
        return $this->user->advancedSearch($term, [
            'type' => 'exact'
        ]);
    }

    // Ejemplos de múltiples WHERE
    public function getUserByEmailAndStatus(string $email, string $status): ?array
    {
        return $this->user->findWhere([
            'email' => $email,
            'status' => $status
        ]);
    }

    public function getActiveUsersByRole(string $role): array
    {
        return $this->user->getWhere([
            'role' => $role,
            'status' => 'active'
        ]);
    }

    // Para consultas más complejas con OR
    public function getUsersWithComplexConditions(string $status, int $minAge): array
    {
        return $this->user->query()
            ->where('status', $status)
            ->where('age', '>=', $minAge)
            ->orWhere('role', 'admin')
            ->orderBy('created_at', 'DESC')
            ->get();
    }
}