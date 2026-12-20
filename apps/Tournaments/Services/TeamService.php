<?php

namespace Apps\Tournaments\Services;

use Apps\Tournaments\Repositories\TeamRepository;
use Apollo\Core\Database\Connection\DatabaseManager;
use PDO;

class TeamService
{
    public function __construct(
        private TeamRepository $teams,
        private AuditLogService $audit,
    ) {
    }

    /**
     * Active teams (no soft-delete), with optional search.
     */
    public function list(?string $q = null): array
    {
        $sql = 'SELECT t.*, COUNT(tp.player_id) AS players_count
                FROM teams t
                LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.left_at IS NULL
                WHERE t.deleted_at IS NULL';
        $params = [];
        if (!empty($q)) {
            $sql .= ' AND (t.name LIKE ? OR t.contact LIKE ?)';
            $params = ["%{$q}%", "%{$q}%"];
        }
        $sql .= ' GROUP BY t.id ORDER BY t.name ASC';

        $stmt = DatabaseManager::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Equipos propios: activos donde el usuario es capitán (alta libre, sin
     * torneo). Incluye `players_count` y el `slug` canónico de URL.
     */
    public function listMine(int $userId): array
    {
        $sql = 'SELECT t.*, COUNT(tp.player_id) AS players_count
                FROM teams t
                JOIN team_captains tc ON tc.team_id = t.id AND tc.user_id = ?
                LEFT JOIN team_players tp ON tp.team_id = t.id AND tp.left_at IS NULL
                WHERE t.deleted_at IS NULL
                GROUP BY t.id ORDER BY t.name ASC';

        $stmt = DatabaseManager::getConnection()->prepare($sql);
        $stmt->execute([$userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function show(int $id): ?array
    {
        $team = $this->teams->find($id);
        if (!$team || $team['deleted_at'] !== null) {
            return null;
        }

        // Backfill: los equipos creados antes de la columna `slug` reciben uno
        // al leerse (idempotente; si otro proceso lo asignó, se relee).
        if (empty($team['slug'])) {
            $slug = $this->slugUnico(DatabaseManager::getConnection(), (string) $team['name'], $id);
            try {
                $this->teams->update($id, ['slug' => $slug]);
                $team['slug'] = $slug;
            } catch (\Throwable) {
                $team['slug'] = $this->teams->find($id)['slug'] ?? $slug;
            }
        }

        $pdo = DatabaseManager::getConnection();

        $stmt = $pdo->prepare('SELECT u.id, u.email, u.phone, u.first_name, u.last_name, u.username FROM team_captains tc JOIN users u ON u.id = tc.user_id WHERE tc.team_id = ?');
        $stmt->execute([$id]);
        $captains = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($captains as &$c) {
            $c['name'] = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: ($c['username'] ?? '');
            unset($c['first_name'], $c['last_name'], $c['username']);
        }
        $team['captains'] = $captains;

        $stmt = $pdo->prepare('SELECT p.id, p.name, p.jersey_number AS player_jersey_number, tp.jersey_number AS team_jersey_number, tp.position, tp.is_starter, tp.is_captain, tp.joined_at, tp.left_at
                               FROM team_players tp JOIN players p ON p.id = tp.player_id WHERE tp.team_id = ? AND tp.left_at IS NULL');
        $stmt->execute([$id]);
        $team['players'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return $team;
    }

    /**
     * Creates a team. The actor becomes captain by default; it accepts players[]
     * with {name?, player_id?, jersey_number} (creates players if they do not exist).
     */
    public function create(int $actorId, array $data): ?array
    {
        $name = trim($data['name'] ?? '');
        if ($name === '') {
            throw new \InvalidArgumentException('El nombre del equipo es obligatorio');
        }

        $pdo = DatabaseManager::getConnection();

        // Datos del representante: recortados; vacío = sin dato (NULL)
        $ownerName = trim((string) ($data['owner_name'] ?? ''));
        $ownerEmail = trim((string) ($data['owner_email'] ?? ''));
        $ownerPhone = trim((string) ($data['owner_phone'] ?? ''));

        $pdo->beginTransaction();
        try {
            $id = $this->teams->create([
                'name' => $name,
                // Slug canónico para URLs (generado en servidor, único global).
                'slug' => $this->slugUnico($pdo, $name),
                'contact' => $data['contact'] ?? null,
                'owner_name' => $ownerName !== '' ? $ownerName : null,
                'owner_email' => $ownerEmail !== '' ? $ownerEmail : null,
                'owner_phone' => $ownerPhone !== '' ? $ownerPhone : null,
                'image' => $data['image'] ?? null,
                'formation' => $this->formacionNormalizada($data['formation'] ?? null),
            ]);

            // Captains: un array explícito manda, incluso vacío (alta del
            // organizador SIN dueño); sin `captains`, el creador capitanea.
            $captains = (array_key_exists('captains', $data) && is_array($data['captains']))
                ? array_map('intval', $data['captains'])
                : [$actorId];
            foreach (array_unique($captains) as $userId) {
                if ($userId > 0) {
                    // In MySQL: INSERT IGNORE; here try/catch for portability (composite PK protects)
                    try {
                        $pdo->prepare('INSERT INTO team_captains (team_id, user_id) VALUES (?, ?)')->execute([$id, $userId]);
                    } catch (\Throwable $ignored) {
                        // Captain already registered: no effect
                    }
                }
            }

            if (!empty($data['players']) && is_array($data['players'])) {
                $this->syncPlayers($pdo, (int) $id, $data['players'], $actorId);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $this->audit->record($actorId, 'team', (int) $id, 'equipo:crear', null, ['name' => $name]);
        return $this->show((int) $id);
    }

    /**
     * ¿El usuario es capitán del equipo? (ownership update/delete, R-PERIM-02)
     */
    public function isCaptain(int $userId, int $teamId): bool
    {
        $stmt = DatabaseManager::getConnection()->prepare(
            'SELECT 1 FROM team_captains WHERE team_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$teamId, $userId]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Ownership de un equipo (R-PERIM-02): capitán del equipo, u organizador
     * de algún torneo donde el equipo tiene una inscripción ACEPTADA (o fila
     * de participante). Una solicitud pending/rejected/cancelled no concede
     * gestión (SEC-01). El admin se resuelve en el controlador.
     */
    public function canManage(int $teamId, int $userId): bool
    {
        if ($this->isCaptain($userId, $teamId)) {
            return true;
        }

        $stmt = DatabaseManager::getConnection()->prepare(
            'SELECT 1 FROM tournaments t
             WHERE t.organizer_id = ?
               AND t.deleted_at IS NULL
               AND (
                    EXISTS (SELECT 1 FROM tournament_registrations r
                            WHERE r.tournament_id = t.id AND r.team_id = ? AND r.status = \'accepted\')
                    OR EXISTS (SELECT 1 FROM tournament_participants p
                               WHERE p.tournament_id = t.id AND p.team_id = ?)
               )
             LIMIT 1'
        );
        $stmt->execute([$userId, $teamId, $teamId]);

        return (bool) $stmt->fetchColumn();
    }

    public function update(int $actorId, int $id, array $data): ?array
    {
        $team = $this->teams->find($id);
        if (!$team || $team['deleted_at'] !== null) {
            return null;
        }

        $pdo = DatabaseManager::getConnection();
        $pdo->beginTransaction();
        try {
            $fields = array_filter([
                'name' => $data['name'] ?? null,
                'contact' => $data['contact'] ?? null,
                'owner_name' => $data['owner_name'] ?? null,
                'owner_email' => $data['owner_email'] ?? null,
                'owner_phone' => $data['owner_phone'] ?? null,
                'image' => $data['image'] ?? null,
            ], fn($v) => $v !== null);
            // La formación sí puede volver a null (tablero automático): se
            // persiste cuando el payload la trae, aunque venga vacía.
            if (array_key_exists('formation', $data)) {
                $fields['formation'] = $this->formacionNormalizada($data['formation']);
            }
            // El slug es un permalink estable: no cambia al renombrar. Solo se
            // genera si falta (equipos previos a la columna o inserts directos).
            if (empty($team['slug'])) {
                $fields['slug'] = $this->slugUnico($pdo, (string) ($fields['name'] ?? $team['name']), $id);
            }
            // Sin campos de equipo (p. ej. PUT solo de plantilla) no hay UPDATE
            if ($fields !== []) {
                $this->teams->update($id, $fields);
            }

            if (isset($data['players']) && is_array($data['players'])) {
                $this->syncPlayers($pdo, $id, $data['players'], $actorId);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $this->audit->record($actorId, 'team', $id, 'equipo:actualizar', $team);
        return $this->show($id);
    }

    public function delete(int $actorId, int $id): bool
    {
        $team = $this->teams->find($id);
        if (!$team || $team['deleted_at'] !== null) {
            return false;
        }

        $this->teams->update($id, ['deleted_at' => date('Y-m-d H:i:s')]);
        $this->audit->record($actorId, 'team', $id, 'equipo:eliminar', $team);
        return true;
    }

    /**
     * Slug base libre de la tabla `teams`: si el nombre ya tiene slug (otro
     * equipo), lo desambigua con sufijo corto (-id en actualización, hex
     * aleatorio de 6 chars en creación). Máx. 90 + sufijo ≤ 100 (columna).
     */
    private function slugUnico(PDO $pdo, string $name, ?int $exceptId = null): string
    {
        $base = mb_substr(Slugs::from($name, 'equipo'), 0, 90);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM teams WHERE slug = ?' . ($exceptId !== null ? ' AND id <> ?' : ''));
        $params = [$base];
        if ($exceptId !== null) {
            $params[] = $exceptId;
        }
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() === 0) {
            return $base;
        }
        if ($exceptId !== null) {
            return $base . '-' . $exceptId;
        }
        return $base . '-' . strtolower(substr(bin2hex(random_bytes(3)), 0, 6));
    }

    /**
     * Formación del tablero: id del catálogo recortado (máx. 20); vacío/null =
     * sin formación elegida (el tablero usa la de mejor encaje con la plantilla).
     */
    private function formacionNormalizada(mixed $valor): ?string
    {
        $formacion = trim((string) $valor);

        return $formacion !== '' ? mb_substr($formacion, 0, 20) : null;
    }

    /**
     * ¿Puede el actor vincular este jugador a la plantilla? Dueño = actor,
     * jugador sin dueño (alta del organizador/legado), o jugador ya vinculado
     * a este equipo o a un equipo que el actor capitanea (edición legítima).
     */
    private function puedeVincularJugador(PDO $pdo, int $actorId, int $teamId, int $playerId): bool
    {
        $stmt = $pdo->prepare('SELECT user_id FROM players WHERE id = ?');
        $stmt->execute([$playerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false; // jugador inexistente: no se vincula
        }

        $owner = $row['user_id'];
        if ($owner === null || (int) $owner === $actorId) {
            return true;
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM team_players tp
             JOIN team_captains tc ON tc.team_id = tp.team_id AND tc.user_id = ?
             WHERE tp.player_id = ? AND tp.left_at IS NULL LIMIT 1'
        );
        $stmt->execute([$actorId, $playerId]);
        if ($stmt->fetchColumn()) {
            return true;
        }

        $stmt = $pdo->prepare('SELECT 1 FROM team_players WHERE team_id = ? AND player_id = ? AND left_at IS NULL LIMIT 1');
        $stmt->execute([$teamId, $playerId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Inserts players (creating them if needed) and syncs team_players.
     * Existing players in the team that are not in the list are retired (left_at).
     *
     * SEC-01: vincular un `player_id` existente exige propiedad (dueño = actor,
     * jugador sin dueño, o ya vinculado a un equipo que el actor gestiona);
     * así un capitán no puede reclamar jugadores ajenos para obtener su gestión.
     */
    private function syncPlayers(PDO $pdo, int $teamId, array $players, int $actorId): void
    {
        $inscribedIds = [];
        $captainAssigned = false; // Un solo capitán de escuadra: gana el primero de la lista
        foreach ($players as $p) {
            $playerId = (int) ($p['player_id'] ?? 0);
            $name = trim($p['name'] ?? '');
            $jerseyNumber = $p['jersey_number'] ?? null;

            // Puesto: texto recortado, vacío/ausente = sin definir (NULL), máx. 40
            $position = mb_substr(trim((string) ($p['position'] ?? '')), 0, 40);
            $position = $position !== '' ? $position : null;

            // Titular: true/false/1/0/"1"/"0"; ausente/null = sin definir (NULL)
            $isStarter = null;
            if (array_key_exists('is_starter', $p) && $p['is_starter'] !== null) {
                $validated = filter_var($p['is_starter'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $isStarter = $validated === null ? null : (int) $validated;
            }

            // Capitán de escuadra: mismo criterio que titular
            $isCaptain = null;
            if (array_key_exists('is_captain', $p) && $p['is_captain'] !== null) {
                $validated = filter_var($p['is_captain'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                $isCaptain = $validated === null ? null : (int) $validated;
            }

            if ($playerId === 0 && $name !== '') {
                $pdo->prepare('INSERT INTO players (name, jersey_number, created_at, updated_at) VALUES (?, ?, ?, ?)')
                    ->execute([$name, $jerseyNumber, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
                $playerId = (int) $pdo->lastInsertId();
            }
            if ($playerId === 0) {
                continue;
            }

            if (!$this->puedeVincularJugador($pdo, $actorId, $teamId, $playerId)) {
                throw new \RuntimeException('Solo puedes vincular jugadores que gestionas', 403);
            }

            // Normaliza a un único capitán: el primer valor verdadero queda 1, el resto 0
            if ($isCaptain === 1) {
                $isCaptain = $captainAssigned ? 0 : 1;
                $captainAssigned = true;
            }

            // Upsert portable: ON DUPLICATE KEY UPDATE es sintaxis MySQL-only
            $exists = $pdo->prepare('SELECT 1 FROM team_players WHERE team_id = ? AND player_id = ? LIMIT 1');
            $exists->execute([$teamId, $playerId]);
            if ($exists->fetchColumn()) {
                $pdo->prepare('UPDATE team_players SET jersey_number = ?, position = ?, is_starter = ?, is_captain = ?, left_at = NULL
                               WHERE team_id = ? AND player_id = ?')
                    ->execute([$jerseyNumber, $position, $isStarter, $isCaptain, $teamId, $playerId]);
            } else {
                $pdo->prepare('INSERT INTO team_players (team_id, player_id, jersey_number, position, is_starter, is_captain, joined_at)
                               VALUES (?, ?, ?, ?, ?, ?, ?)')
                    ->execute([$teamId, $playerId, $jerseyNumber, $position, $isStarter, $isCaptain, date('Y-m-d H:i:s')]);
            }
            $inscribedIds[] = $playerId;
        }

        // Retire (left_at) those no longer in the list
        if (!empty($inscribedIds)) {
            $in = implode(',', array_fill(0, count($inscribedIds), '?'));
            $pdo->prepare("UPDATE team_players SET left_at = ? WHERE team_id = ? AND player_id NOT IN ({$in}) AND left_at IS NULL")
                ->execute(array_merge([date('Y-m-d H:i:s'), $teamId], $inscribedIds));
        } else {
            $pdo->prepare('UPDATE team_players SET left_at = ? WHERE team_id = ? AND left_at IS NULL')
                ->execute([date('Y-m-d H:i:s'), $teamId]);
        }
    }
}