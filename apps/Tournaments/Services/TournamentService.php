<?php

namespace Apps\Tournaments\Services;

use Apps\ApolloAuth\Exceptions\EmailNotVerifiedException;
use Apps\ApolloAuth\Models\User;
use Apps\Tournaments\Repositories\TournamentRepository;
use Apollo\Core\Database\Connection\DatabaseManager;
use Apollo\Core\Http\Request;
use PDO;

class TournamentService
{
    /** Estados visibles para el listado público (D-F0-4). */
    private const PUBLIC_STATUSES = ['open', 'live', 'finished', 'paused'];

    public function __construct(
        private TournamentRepository $tournaments,
        private AuditLogService $audit,
    ) {
    }

    /**
     * Listing (explore): filters + pagination, ENUMs mapped to the API.
     * Sin organizador el listado es la vitrina pública: solo visibilidad
     * pública y estados públicos (nunca borradores/privados) — D-F0-4.
     */
    public function index(array $filters, int $perPage = 20, int $page = 1): array
    {
        $filters['visibility'] = Mappings::visibilityFromApi($filters['visibility'] ?? null) ?? $filters['visibility'] ?? null;

        if (empty($filters['organizer_id'])) {
            // La vitrina pública ignora cualquier visibility/status que no sea público.
            $filters['visibility'] = 'public';

            $status = $filters['status'] ?? null;
            if ($status === null || $status === '') {
                $filters['status'] = self::PUBLIC_STATUSES;
            } elseif (in_array($status, self::PUBLIC_STATUSES, true)) {
                $filters['status'] = [$status];
            } else {
                // Estado no público (p. ej. draft): el listado anónimo queda vacío.
                return [
                    'data' => [],
                    'meta' => [
                        'total' => 0,
                        'per_page' => $perPage,
                        'current_page' => $page,
                        'last_page' => 0,
                    ],
                ];
            }
        }

        $result = $this->tournaments->filter($filters, $perPage, $page);
        $aceptados = $this->countAceptadosPorTorneo(array_column($result['data'], 'id'));

        foreach ($result['data'] as &$t) {
            $t['format'] = Mappings::formatToApi($t['format'] ?? null);
            $t['visibility'] = Mappings::visibilityToApi($t['visibility'] ?? null);
            $t['aceptados'] = (int) ($aceptados[(int) $t['id']] ?? 0);
        }

        return $result;
    }

    /**
     * Conteo de inscripciones aceptadas para varios torneos en una sola consulta
     * (evita N+1 al enriquecer el listado). Devuelve [tournament_id => total].
     */
    private function countAceptadosPorTorneo(array $tournamentIds): array
    {
        $tournamentIds = array_values(array_unique(array_filter(array_map('intval', $tournamentIds), static fn ($id) => $id > 0)));
        if ($tournamentIds === []) {
            return [];
        }

        $pdo = DatabaseManager::getConnection();
        $placeholders = implode(', ', array_fill(0, count($tournamentIds), '?'));
        $stmt = $pdo->prepare("SELECT tournament_id, COUNT(*) AS total
            FROM tournament_registrations
            WHERE status = 'accepted' AND tournament_id IN ({$placeholders})
            GROUP BY tournament_id");
        $stmt->execute($tournamentIds);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['tournament_id']] = (int) $row['total'];
        }
        return $out;
    }

    /**
     * Tournament detail with its configuration sub-resources.
     */
    public function show(int $id): ?array
    {
        $tournament = $this->tournaments->find($id);
        if (!$tournament || $tournament['deleted_at'] !== null) {
            return null;
        }

        $pdo = DatabaseManager::getConnection();

        $stmt = $pdo->prepare('SELECT * FROM tournament_prizes WHERE tournament_id = ? ORDER BY position ASC');
        $stmt->execute([$id]);
        $tournament['prizes'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare('SELECT * FROM tournament_stats WHERE tournament_id = ? ORDER BY id ASC');
        $stmt->execute([$id]);
        $tournament['stats'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM tournament_registrations WHERE tournament_id = ? AND status = 'accepted'");
        $stmt->execute([$id]);
        $tournament['aceptados'] = (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];

        $stmt = $pdo->prepare('SELECT COUNT(*) AS total FROM draws WHERE tournament_id = ?');
        $stmt->execute([$id]);
        $tournament['tiene_draw'] = ((int) $stmt->fetch(PDO::FETCH_ASSOC)['total']) > 0;

        $tournament['format'] = Mappings::formatToApi($tournament['format'] ?? null);
        $tournament['visibility'] = Mappings::visibilityToApi($tournament['visibility'] ?? null);

        return $tournament;
    }

    /**
     * Gate de lectura pública (SEC-02): un torneo es legible sin sesión solo
     * si su visibilidad es pública y su estado es público (misma regla que el
     * listado, D-F0-4). El organizador y el admin autenticados siempre leen.
     */
    public function isPubliclyReadable(array $tournament): bool
    {
        // `show()` devuelve la visibilidad mapeada a la API ('publico'/'privado');
        // `find()` devuelve el valor de BD ('public'/'private'): aceptar ambos.
        $visibility = $tournament['visibility'] ?? '';
        $esPublica = $visibility === 'public' || $visibility === 'publico';

        return $esPublica
            && in_array($tournament['status'] ?? '', self::PUBLIC_STATUSES, true);
    }

    /**
     * Aplica el gate de lectura: 404 (no 403) para no revelar la existencia de
     * torneos privados/borradores por enumeración de IDs.
     */
    public function ensureReadable(?array $tournament, ?User $user): void
    {
        if (!$tournament || ($tournament['deleted_at'] ?? null) !== null) {
            throw new \RuntimeException('Torneo no encontrado', 404);
        }

        if ($this->isPubliclyReadable($tournament)) {
            return;
        }

        if ($user && ((int) $user->id === (int) $tournament['organizer_id'] || $user->hasAnyRole(['admin']))) {
            return;
        }

        throw new \RuntimeException('Torneo no encontrado', 404);
    }

    /**
     * Carga un torneo para lectura aplicando el gate (SEC-02). Usado por los
     * endpoints públicos que no pasan por `show()`.
     */
    public function findForRead(int $id, ?User $user): array
    {
        $tournament = $this->tournaments->find($id);
        $this->ensureReadable($tournament, $user);

        return $tournament;
    }

/**
     * Creates the tournament (draft) with optional prizes and stats.
     */
    public function create(int $actorId, array $data, ?Request $request = null): ?array
    {
        $title = trim($data['title'] ?? '');
        $format = Mappings::formatFromApi($data['format'] ?? null);
        $maxParticipants = (int) ($data['max_participants'] ?? 0);

        if ($title === '') {
            throw new \InvalidArgumentException('El t�tulo del torneo es obligatorio');
        }
        if ($format === null) {
            throw new \InvalidArgumentException('Formato inv�lido');
        }

        $teamCountError = TournamentRules::teamCountError((string) $format, $maxParticipants);
        if ($teamCountError !== null) {
            throw new \InvalidArgumentException($teamCountError);
        }

        $clasificados = max(0, (int) ($data['clasificados_eliminacion'] ?? 0));
        if ($clasificados > $maxParticipants) {
            throw new \InvalidArgumentException('El n\u00famero de clasificados no puede superar el de equipos');
        }
        if (!TournamentRules::esBracketCompleto($clasificados)) {
            throw new \InvalidArgumentException('El cuadro final debe ser completo: usa una potencia de 2 (2, 4, 8, 16\u2026) para que ning\u00fan equipo se quede sin jornada');
        }

        TournamentRules::validateSquadSizes(
            !empty($data['players_per_team']) ? (int) $data['players_per_team'] : null,
            !empty($data['squad_size']) ? (int) $data['squad_size'] : null,
            (int) ($data['max_substitutes'] ?? 0)
        );

        $pdo = DatabaseManager::getConnection();
        $pdo->beginTransaction();
        try {
            $id = $this->tournaments->create([
                'organizer_id' => $actorId,
                'season_id' => !empty($data['season_id']) ? (int) $data['season_id'] : null,
                'title' => $title,
                'slug' => $this->slugUnico($pdo, $title),
                'sport' => trim($data['sport'] ?? ''),
                'description' => $data['description'] ?? null,
                'location' => $data['location'] ?? null,
                'is_online' => filter_var($data['is_online'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'image' => $data['image'] ?? null,
                'status' => 'draft',
                'format' => $format,
                'max_participants' => $maxParticipants,
                'clasificados_eliminacion' => max(0, (int) ($data['clasificados_eliminacion'] ?? 0)),
                'ida_vuelta' => filter_var($data['ida_vuelta'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'is_individual' => filter_var($data['is_individual'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
                'registration_deadline' => $data['registration_deadline'] ?? null,
                'registration_fee' => (float) ($data['registration_fee'] ?? 0),
                'currency' => strtoupper($data['currency'] ?? 'USD'),
                'visibility' => Mappings::visibilityFromApi($data['visibility'] ?? 'publico') ?? 'public',
                'minimum_age' => !empty($data['minimum_age']) ? (int) $data['minimum_age'] : null,
                'rules' => $data['rules'] ?? null,
                'max_substitutes' => (int) ($data['max_substitutes'] ?? 0),
                'players_per_team' => !empty($data['players_per_team']) ? (int) $data['players_per_team'] : null,
                'squad_size' => !empty($data['squad_size']) ? (int) $data['squad_size'] : null,
            ]);

            if (array_key_exists('stats', $data) || array_key_exists('prizes', $data)) {
                $this->persistStatsAndPrizes($pdo, (int) $id, $data);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $this->audit->record($actorId, 'tournament', (int) $id, 'torneo:crear', null, ['title' => $title], $request);
        return $this->show((int) $id);
    }

    /**
     * Updates applying the per-state editing rules (lib/edicion.ts).
     */
    public function update(int $actorId, int $id, array $data, ?Request $request = null): ?array
    {
        $pdo = DatabaseManager::getConnection();
        $tournament = $this->tournaments->find($id);
        if (!$tournament || $tournament['deleted_at'] !== null) {
            return null;
        }
        $this->ensureOrganizer($actorId, $tournament);

        $editable = TournamentRules::filterEditableFields($tournament['status'], $data);

        // PDO enlaza false como '' → MySQL rechaza el TINYINT. Normalizar a 0/1.
        foreach (['is_online', 'is_individual', 'ida_vuelta'] as $boolField) {
            if (array_key_exists($boolField, $editable)) {
                $editable[$boolField] = filter_var($editable[$boolField], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
            }
        }

if ($editable === [] && $data !== []) {
            throw new \RuntimeException('Este torneo no admite edici\u00f3n en su estado actual');
        }

        if (array_key_exists('clasificados_eliminacion', $editable)) {
            $clasificados = max(0, (int) $editable['clasificados_eliminacion']);
            $max = (int) ($editable['max_participants'] ?? $tournament['max_participants']);
            if ($clasificados > $max) {
                throw new \InvalidArgumentException('El n\u00famero de clasificados no puede superar el de equipos');
            }
            if (!TournamentRules::esBracketCompleto($clasificados)) {
                throw new \InvalidArgumentException('El cuadro final debe ser completo: usa una potencia de 2 (2, 4, 8, 16\u2026) para que ning\u00fan equipo se quede sin jornada');
            }
        }

        // Cupos de plantilla: se validan sobre el estado resultante (lo enviado
        // o lo ya guardado) para que no queden combinaciones imposibles.
        if (array_key_exists('players_per_team', $editable) || array_key_exists('squad_size', $editable) || array_key_exists('max_substitutes', $editable)) {
            TournamentRules::validateSquadSizes(
                array_key_exists('players_per_team', $editable)
                    ? (!empty($editable['players_per_team']) ? (int) $editable['players_per_team'] : null)
                    : (!empty($tournament['players_per_team']) ? (int) $tournament['players_per_team'] : null),
                array_key_exists('squad_size', $editable)
                    ? (!empty($editable['squad_size']) ? (int) $editable['squad_size'] : null)
                    : (!empty($tournament['squad_size']) ? (int) $tournament['squad_size'] : null),
                array_key_exists('max_substitutes', $editable)
                    ? (int) $editable['max_substitutes']
                    : (int) $tournament['max_substitutes']
            );
        }

        // Cantidad de equipos válida por formato: solo cuando cambia la pareja
        // formato + cupo (los torneos existentes se pueden seguir editando).
        $formatoCambia = array_key_exists('format', $editable)
            && $editable['format'] !== $tournament['format'];        $cupoCambia = array_key_exists('max_participants', $editable)
            && (int) $editable['max_participants'] !== (int) $tournament['max_participants'];
        if ($formatoCambia || $cupoCambia) {
            $formatoFinal = (string) ($editable['format'] ?? $tournament['format']);
            $cupoFinal = (int) ($editable['max_participants'] ?? $tournament['max_participants']);
            $teamCountError = TournamentRules::teamCountError($formatoFinal, $cupoFinal);
            if ($teamCountError !== null) {
                throw new \InvalidArgumentException($teamCountError);
            }
        }

        // Si cambia el título, el slug se regenera (único contra el resto).
        if (array_key_exists('title', $editable)) {
            $editable['slug'] = $this->slugUnico($pdo, (string) $editable['title'], $id);
        }

        // Stats y premios se persisten en sus tablas anidadas (reemplazo total),
        // igual que en create; el update genérico no las conoce.
        if (array_key_exists('stats', $editable) || array_key_exists('prizes', $editable)) {
            $pdo->beginTransaction();
            try {
                $this->persistStatsAndPrizes($pdo, $id, $editable, true);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            unset($editable['stats'], $editable['prizes']);
        }

        // Un update solo de premios/stats deja $editable vacío: no hay columnas
        // que actualizar en la tabla principal (un UPDATE sin SET es SQL inválido).
        if ($editable !== []) {
            $this->tournaments->update($id, $editable);
        }
        $this->audit->record($actorId, 'tournament', $id, 'torneo:actualizar', $tournament, $editable, $request);
        return $this->show($id);
    }

    /**
     * Persiste la configuración anidada del torneo (tournament_stats y
     * tournament_prizes). Con $reemplazar=true borra las filas previas del
     * torneo antes de insertar (semántica del update).
     */
    private function persistStatsAndPrizes(PDO $pdo, int $id, array $data, bool $reemplazar = false): void
    {
        if ($reemplazar) {
            if (array_key_exists('stats', $data)) {
                $pdo->prepare('DELETE FROM tournament_stats WHERE tournament_id = ?')->execute([$id]);
            }
            if (array_key_exists('prizes', $data)) {
                $pdo->prepare('DELETE FROM tournament_prizes WHERE tournament_id = ?')->execute([$id]);
            }
        }

        if (!empty($data['stats']) && is_array($data['stats'])) {
            $stmt = $pdo->prepare('INSERT INTO tournament_stats (tournament_id, label, type, per_player) VALUES (?, ?, ?, ?)');
            foreach ($data['stats'] as $stat) {
                $type = $stat['type'] ?? $stat['tipo'] ?? null;
                $perPlayer = $stat['per_player'] ?? $stat['porJugador'] ?? 0;
                $stmt->execute([
                    $id,
                    $stat['label'] ?? 'Puntos',
                    in_array($type, ['number', 'boolean', 'bool'], true)
                        ? ($type === 'bool' ? 'boolean' : $type)
                        : 'number',
                    !empty($perPlayer) ? 1 : 0,
                ]);
            }
        }

        if (!empty($data['prizes']) && is_array($data['prizes'])) {
            $stmt = $pdo->prepare('INSERT INTO tournament_prizes (tournament_id, position, amount, currency, label) VALUES (?, ?, ?, ?, ?)');
            foreach (array_slice($data['prizes'], 0, 3) as $prize) {
                $crudo = $prize['amount'] ?? null;
                $monto = ($crudo === null || (is_string($crudo) && trim($crudo) === ''))
                    ? 0.0
                    : TournamentRules::montoANumero($crudo);
                if ($monto === null) {
                    throw new \InvalidArgumentException(
                        'Monto de premio inválido: usa un número, con o sin moneda (ej. 1000 o 500€).'
                    );
                }
                $stmt->execute([
                    $id,
                    (int) ($prize['position'] ?? 1),
                    $monto,
                    strtoupper($prize['currency'] ?? $data['currency'] ?? 'USD'),
                    $prize['label'] ?? null,
                ]);
            }
        }
    }

    public function delete(int $actorId, int $id, ?Request $request = null): bool
    {
        $tournament = $this->tournaments->find($id);
        if (!$tournament || $tournament['deleted_at'] !== null) {
            return false;
        }
        $this->ensureOrganizer($actorId, $tournament);

        $this->tournaments->update($id, ['deleted_at' => date('Y-m-d H:i:s')]);
        $this->audit->record($actorId, 'tournament', $id, 'torneo:eliminar', $tournament, null, $request);
        return true;
    }

    /**
     * Copies the tournament as a new draft: title " (copia)", no participants,
     * draw, matches or registrations; prizes and stats are copied.
     */
    public function duplicate(int $actorId, int $id, ?Request $request = null): ?array
    {
        $tournament = $this->tournaments->find($id);
        if (!$tournament || $tournament['deleted_at'] !== null) {
            return null;
        }
        $this->ensureOrganizer($actorId, $tournament);

        $pdo = DatabaseManager::getConnection();
        $pdo->beginTransaction();
        try {
            $newId = $this->tournaments->create([
                'organizer_id' => $actorId,
                'season_id' => $tournament['season_id'],
                'title' => $tournament['title'] . ' (copia)',
                'slug' => $this->slugUnico($pdo, $tournament['title'] . ' (copia)'),
                'sport' => $tournament['sport'],
                'description' => $tournament['description'],
                'location' => $tournament['location'],
                'is_online' => $tournament['is_online'],
                'image' => $tournament['image'],
                'status' => 'draft',
                'format' => $tournament['format'],
                'max_participants' => $tournament['max_participants'],
                'clasificados_eliminacion' => (int) ($tournament['clasificados_eliminacion'] ?? 0),
                'ida_vuelta' => (int) ($tournament['ida_vuelta'] ?? 0),
                'is_individual' => $tournament['is_individual'],
                'start_date' => $tournament['start_date'],
                'end_date' => $tournament['end_date'],
                'registration_deadline' => $tournament['registration_deadline'],
                'registration_fee' => $tournament['registration_fee'],
                'currency' => $tournament['currency'],
                'visibility' => $tournament['visibility'],
                'minimum_age' => $tournament['minimum_age'],
                'rules' => $tournament['rules'],
                'max_substitutes' => $tournament['max_substitutes'],
                'players_per_team' => $tournament['players_per_team'],
                'squad_size' => $tournament['squad_size'] ?? null,
            ]);

            $stmt = $pdo->prepare('SELECT * FROM tournament_prizes WHERE tournament_id = ? ORDER BY position ASC');
            $stmt->execute([$id]);
            $prizeStmt = $pdo->prepare('INSERT INTO tournament_prizes (tournament_id, position, amount, currency, label) VALUES (?, ?, ?, ?, ?)');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $prize) {
                $prizeStmt->execute([$newId, $prize['position'], $prize['amount'], $prize['currency'], $prize['label']]);
            }

            $stmt = $pdo->prepare('SELECT * FROM tournament_stats WHERE tournament_id = ? ORDER BY id ASC');
            $stmt->execute([$id]);
            $statStmt = $pdo->prepare('INSERT INTO tournament_stats (tournament_id, label, type, per_player) VALUES (?, ?, ?, ?)');
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $stat) {
                $statStmt->execute([$newId, $stat['label'], $stat['type'], $stat['per_player']]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $this->audit->record($actorId, 'tournament', (int) $newId, 'torneo:duplicar', ['from' => $id], ['title' => $tournament['title'] . ' (copia)'], $request);
        return $this->show((int) $newId);
    }

    /**
     * Lifecycle transitions: publish (draft→open), start (open→live),
     * finish (live→finished), pause (open→paused), resume (paused→open),
     * unpublish (open→draft).
     */
    public function transition(int $actorId, int $id, string $action, ?Request $request = null): ?array
    {
        $tournament = $this->tournaments->find($id);
        if (!$tournament || $tournament['deleted_at'] !== null) {
            return null;
        }
        $this->ensureOrganizer($actorId, $tournament);

        $nextStatus = match ($action) {
            'publish' => 'open',
            'start' => 'live',
            'finish' => 'finished',
            'pause' => 'paused',
            'resume' => 'open',
            'unpublish' => 'draft',
            default => throw new \InvalidArgumentException('Acción inválida: publish, start, finish, pause, resume o unpublish'),
        };

        // D2/EGATE-01: publicar o iniciar exige el email del organizador verificado.
        // pause/resume/unpublish quedan fuera del gate (D-F0-7).
        if (in_array($action, ['publish', 'start'], true)) {
            $actor = User::find($actorId);
            if (!$actor || !$actor->hasVerifiedEmail()) {
                throw new EmailNotVerifiedException();
            }
        }

        $pdo = DatabaseManager::getConnection();

        if ($action === 'publish') {
            $check = TournamentRules::canPublish($tournament + ['aceptados' => $this->countAccepted($pdo, $id)]);
        } elseif ($action === 'start') {
            $check = TournamentRules::canStart($tournament + [
                'tiene_draw' => $this->hasDraw($pdo, $id),
                'tiene_partidos' => $this->hasMatches($pdo, $id),
            ]);
        } elseif ($action === 'finish') {
            $check = TournamentRules::canFinish($tournament + [
                'final_con_ganador' => $this->hasFinalWinner($pdo, $id),
                'sin_partidos_pendientes' => $this->sinPartidosPendientes($pdo, $id),
            ]);
        } elseif ($action === 'pause') {
            $check = TournamentRules::canPause($tournament);
        } elseif ($action === 'unpublish') {
            $check = TournamentRules::canUnpublish($tournament);
        } else {
            $check = TournamentRules::canResume($tournament);
        }

        if (!$check['ok']) {
            throw new \RuntimeException($check['reason']);
        }

        $this->tournaments->update($id, ['status' => $nextStatus]);
        $this->audit->record($actorId, 'tournament', $id, $this->auditAction($action), ['status' => $tournament['status']], ['status' => $nextStatus], $request);

        return $this->show($id);
    }

    private function auditAction(string $action): string
    {
        return match ($action) {
            'pause' => 'torneo:pausar',
            'resume' => 'torneo:reanudar',
            'unpublish' => 'torneo:despublicar',
            default => "torneo:{$action}",
        };
    }

    /**
     * Resolved participants (team or player) with their seed.
     */
    public function participants(int $tournamentId): array
    {
        $pdo = DatabaseManager::getConnection();
        $stmt = $pdo->prepare(
            'SELECT tp.id, tp.tournament_id, tp.team_id, tp.player_id, tp.seed,
                    COALESCE(t.name, p.name) AS display_name
             FROM tournament_participants tp
             LEFT JOIN teams t ON t.id = tp.team_id
             LEFT JOIN players p ON p.id = tp.player_id
             WHERE tp.tournament_id = ?
             ORDER BY tp.seed ASC, tp.id ASC'
        );
        $stmt->execute([$tournamentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function isOrganizer(int $userId, array $tournament): bool
    {
        return (int) $tournament['organizer_id'] === (int) $userId;
    }

    private function ensureOrganizer(int $userId, array $tournament): void
    {
        if (!$this->isOrganizer($userId, $tournament)) {
            throw new \RuntimeException('No eres el organizador de este torneo', 403);
        }
    }

    private function countAccepted(PDO $pdo, int $tournamentId): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM tournament_registrations WHERE tournament_id = ? AND status = 'accepted'");
        $stmt->execute([$tournamentId]);
        return (int) $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    }

    /**
     * Slug base libre: si el título ya tiene slug (otro torneo), lo
     * desambigua con un sufijo corto (-id si es una actualización, o un
     * hex aleatorio de 6 chars en creación).
     */
    private function slugUnico(PDO $pdo, string $title, ?int $exceptId = null): string
    {
        $base = Slugs::from($title);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM tournaments WHERE slug = ?' . ($exceptId !== null ? ' AND id <> ?' : ''));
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

    private function hasDraw(PDO $pdo, int $tournamentId): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS total FROM draws WHERE tournament_id = ?');
        $stmt->execute([$tournamentId]);
        return ((int) $stmt->fetch(PDO::FETCH_ASSOC)['total']) > 0;
    }

    private function hasMatches(PDO $pdo, int $tournamentId): bool
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ?');
        $stmt->execute([$tournamentId]);
        return ((int) $stmt->fetch(PDO::FETCH_ASSOC)['total']) > 0;
    }

    /**
     * Cierre de jornadas (D-F0-7): hay al menos un partido y ninguno queda
     * en pending|scheduled|live (todos completed/cancelled).
     */
    private function sinPartidosPendientes(PDO $pdo, int $tournamentId): bool
    {
        if (!$this->hasMatches($pdo, $tournamentId)) {
            return false;
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) AS total FROM matches WHERE tournament_id = ? AND status IN ('pending','scheduled','live')");
        $stmt->execute([$tournamentId]);
        return ((int) $stmt->fetch(PDO::FETCH_ASSOC)['total']) === 0;
    }

    private function hasFinalWinner(PDO $pdo, int $tournamentId): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) AS total FROM matches
             WHERE tournament_id = ?
               AND round_number = (SELECT MAX(round_number) FROM matches WHERE tournament_id = ?)
               AND status = 'completed'
               AND winner_participant_id IS NOT NULL"
        );
        $stmt->execute([$tournamentId, $tournamentId]);
        return ((int) $stmt->fetch(PDO::FETCH_ASSOC)['total']) > 0;
    }
}