<?php
// apps/Users/Repositories/UserRepository.php

namespace Apps\Users\Repositories;

use Apollo\Core\Database\Repository\BaseRepository;

class UserRepository extends BaseRepository
{
    protected string $table = 'users';

    // Campos reales de `users` en los que se puede buscar. Antes incluía
    // `name` (columna inexistente): GET /api/users?search= devolvía 500 con
    // fuga del mensaje SQL (misma familia que F-B04-04).
    protected array $searchable = [
        'username',
        'email',
        'first_name',
        'last_name',
    ];
}