<?php

namespace Tests\Feature;

use Apollo\Core\Database\Connection\DatabaseManager;
use Apps\Tournaments\Repositories\AuditLogRepository;
use Apps\Tournaments\Repositories\MatchRepository;
use Apps\Tournaments\Repositories\TeamRepository;
use Apps\Tournaments\Repositories\TournamentRepository;
use Apps\Tournaments\Services\AuditLogService;
use Apps\Tournaments\Services\DrawService;
use Apps\Tournaments\Services\MatchService;
use Apps\Tournaments\Services\RegistrationService;
use Apps\Tournaments\Services\TeamService;
use Apps\Tournaments\Services\TournamentService;
use PHPUnit\Framework\TestCase;
use PDO;

/**
 * Full tournament domain flow on SQLite :memory: (real migrations):
 * team → tournament (draft) → organizer direct registration → publish → public
 * request → moderation → draw (byes + advances) → live → matches with score/winner
 * → finish. Validates the services without needing MySQL.
 * Requires extension=pdo_sqlite (skipped if not loaded).
 */
class TournamentsSqliteFlowTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static TournamentService $tournaments;
    private static TeamService $teams;
    private static RegistrationService $registrations;
    private static DrawService $draws;
    private static MatchService $matches;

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
        ]);
        DatabaseManager::disconnect();

        self::$pdo = DatabaseManager::getConnection();

        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.php');
        sort($files);
        foreach ($files as $file) {
            $migration = require $file;
            $migration->up();
        }

        $audit = new AuditLogService(new AuditLogRepository());
        self::$tournaments = new TournamentService(new TournamentRepository(), $audit);
        self::$teams = new TeamService(new TeamRepository(), $audit);
        self::$registrations = new RegistrationService(self::$tournaments, $audit);
        self::$draws = new DrawService($audit);
        self::$matches = new MatchService(new MatchRepository(), $audit);
    }

    private function createUser(string $username, string $email): int
    {
        $stmt = self::$pdo->prepare("INSERT INTO users (username, email, password, status, email_verified_at) VALUES (?, ?, ?, 'active', ?)");
        $stmt->execute([$username, $email, password_hash('secret', PASSWORD_DEFAULT), date('Y-m-d H:i:s')]);
        return (int) self::$pdo->lastInsertId();
    }

    public function test_full_tournament_flow(): void
    {
        $organizer = $this->createUser('organizador', 'org@test.local');
        $applicant1 = $this->createUser('jugador1', 'j1@test.local');

        // 1. Teams (the creator becomes captain)
        $team1 = self::$teams->create($organizer, ['name' => 'Los Pumas', 'contact' => 'a@x.com']);
        $team2 = self::$teams->create($organizer, ['name' => 'Las Águilas']);
        $team3 = self::$teams->create($applicant1, ['name' => 'Los Tigres']);
        $this->assertNotNull($team1);
        $this->assertCount(1, $team1['captains']);
        $this->assertSame($organizer, (int) $team1['captains'][0]['id']);

        // 2. Draft tournament (private, with a configured stat)
        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Verano 2026',
            'sport' => 'Fútbol',
            'format' => 'eliminacion-directa',
            'max_participants' => 8,
            'players_per_team' => 5,
            'squad_size' => 9,
            'visibility' => 'privado',
            'stats' => [['label' => 'Goles', 'type' => 'number']],
        ]);
        $this->assertSame('draft', $tournament['status']);
        $this->assertSame('privado', $tournament['visibility']);
        $this->assertSame('eliminacion-directa', $tournament['format']);
        $this->assertSame(5, (int) $tournament['players_per_team']);
        $this->assertSame(9, (int) $tournament['squad_size']);
        $this->assertCount(1, $tournament['stats']);
        $tournamentId = (int) $tournament['id'];
        $statId = (int) $tournament['stats'][0]['id'];

        // 3. The public cannot register in draft; the organizer can (direct)
        try {
            self::$registrations->apply($applicant1, $tournamentId, ['team_id' => (int) $team3['id']]);
            $this->fail('El público no aplica en borrador');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('no está abierto', $e->getMessage());
        }

        $r1 = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team1['id']]);
        $r2 = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team2['id']]);
        $this->assertSame('pending', $r1['status']);

        // 4. Double registration rejected
        try {
            self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team1['id']]);
            $this->fail('Debería rechazar la doble inscripción');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ya tiene', $e->getMessage());
        }

        // 5. Moderation: accept both.
        self::$registrations->decide($organizer, $tournamentId, (int) $r1['id'], ['action' => 'accepted']);
        self::$registrations->decide($organizer, $tournamentId, (int) $r2['id'], ['action' => 'accepted']);

        $participants = self::$tournaments->participants($tournamentId);
        $this->assertCount(2, $participants);
        $this->assertSame('Los Pumas', $participants[0]['display_name']);
        $this->assertSame(1, (int) $participants[0]['seed']);

        try {
            self::$registrations->list($tournamentId, $applicant1);
            $this->fail('Solo el organizador lista solicitudes');
        } catch (\RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // 6. Publish → open. An external participant applies with the 3rd team → accepted.
        $published = self::$tournaments->transition($organizer, $tournamentId, 'publish');
        $this->assertSame('open', $published['status']);

        $r3 = self::$registrations->apply($applicant1, $tournamentId, ['team_id' => (int) $team3['id']]);
        $this->assertSame('pending', $r3['status']);
        self::$registrations->decide($organizer, $tournamentId, (int) $r3['id'], ['action' => 'accepted']);
        $this->assertCount(3, self::$tournaments->participants($tournamentId));

        // 6b. El listado incluye el conteo de aceptados para las tarjetas.
        $listado = self::$tournaments->index(['organizer_id' => $organizer], 50, 1);
        $fila = null;
        foreach ($listado['data'] as $t) {
            if ((int) $t['id'] === $tournamentId) {
                $fila = $t;
            }
        }
        $this->assertNotNull($fila, 'El torneo debería aparecer en el listado del organizador');
        $this->assertSame(3, (int) ($fila['aceptados'] ?? 0), 'El listado debe reportar el conteo de participantes aceptados');

        // 7. Start without draw → rejected; generate bracket (3 teams → bye) + start
        try {
            self::$tournaments->transition($organizer, $tournamentId, 'start');
            $this->fail('Debería exigir sorteo');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sorteo', $e->getMessage());
        }

        $draw = self::$draws->generate($organizer, $tournamentId, ['type' => 'bracket']);
        $this->assertSame(1, $draw['draw']['version']);
        $this->assertCount(2, $draw['rounds']);
        $this->assertCount(2, $draw['rounds'][0]['matches']); // bye + real
        $this->assertCount(1, $draw['rounds'][1]['matches']); // final
        $this->assertNull($draw['rounds'][0]['matches'][0]['participant_b_id']); // bye

        // Official matches 1:1 (round 1: Los Pumas bye + Águilas vs Tigres; round 2: final)
        $matches = self::$matches->list($tournamentId);
        $this->assertCount(3, $matches);
        $this->assertSame('Las Águilas', $matches[1]['display_a']);
        $this->assertSame('Los Tigres', $matches[1]['display_b']);

        $live = self::$tournaments->transition($organizer, $tournamentId, 'start');
        $this->assertSame('live', $live['status']);

        // 8. Score registration with automatic advance to the next match
        // 8a. The bye (Los Pumas, best seed) advances alone to the final
        $matchBye = $matches[0];
        $this->assertNull($matchBye['participant_b_id']);
        $pById = self::$tournaments->participants($tournamentId);
        $participantePumas = (int) $pById[0]['id'];
        $match = self::$matches->update($organizer, $tournamentId, (int) $matchBye['id'], ['status' => 'completed']);
        $this->assertSame($participantePumas, (int) $match['winner_participant_id']);

        // 8b. The real one: score 3-1 → Las Águilas win (a) and advance to the final
        $matchReal = $matches[1];
        $participanteAguilas = (int) $matchReal['participant_a_id'];
        $match = self::$matches->update($organizer, $tournamentId, (int) $matchReal['id'], [
            'status' => 'completed',
            'scores' => [['stat_id' => $statId, 'a' => 3, 'b' => 1]],
        ]);
        $this->assertSame($participanteAguilas, (int) $match['winner_participant_id']);

        // The final is populated with both winners (round-trip propagation)
        $matches = self::$matches->list($tournamentId);
        $final = $matches[2];
        $this->assertSame($participantePumas, (int) $final['participant_a_id']);
        $this->assertSame($participanteAguilas, (int) $final['participant_b_id']);

        // 8c. Final: score 0-2 → champion Las Águilas; draw_match propagated
        $finalMatch = self::$matches->update($organizer, $tournamentId, (int) $final['id'], [
            'status' => 'completed',
            'scores' => [['stat_id' => $statId, 'a' => 0, 'b' => 2]],
        ]);
        $this->assertSame($participanteAguilas, (int) $finalMatch['winner_participant_id']);

        $drawFinal = self::$pdo->query('SELECT status, winner_participant_id FROM draw_matches ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('completed', $drawFinal['status']);
        $this->assertSame($participanteAguilas, (int) $drawFinal['winner_participant_id']);

        // 9. Finish → finished
        $finished = self::$tournaments->transition($organizer, $tournamentId, 'finish');
        $this->assertSame('finished', $finished['status']);

        // 10. Complete audit
        $stmt = self::$pdo->query('SELECT COUNT(*) FROM audit_logs');
        $this->assertGreaterThan(10, (int) $stmt->fetchColumn());
    }

    private function createTeams(int $organizer, array $names): array
    {
        return array_map(fn($name) => (int) self::$teams->create($organizer, ['name' => $name])['id'], $names);
    }

    private function applyAndAccept(int $organizer, int $tournamentId, array $teamIds): void
    {
        foreach ($teamIds as $teamId) {
            $registration = self::$registrations->apply($organizer, $tournamentId, ['team_id' => $teamId]);
            self::$registrations->decide($organizer, $tournamentId, (int) $registration['id'], ['action' => 'accepted']);
        }
    }

    /**
     * Los premios no son campos estructurales: con el torneo abierto se pueden
     * añadir/reemplazar (y quitar), mientras el resto de estructurales se ignora.
     */
    public function test_open_tournament_accepts_prize_changes(): void
    {
        $organizer = $this->createUser('org-premios', 'premios@test.local');

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Premios',
            'sport' => 'Fútbol',
            'format' => 'liga',
            'max_participants' => 6,
            'visibility' => 'publico',
        ]);
        $id = (int) $tournament['id'];
        $this->assertSame('draft', $tournament['status']);

        $published = self::$tournaments->transition($organizer, $id, 'publish');
        $this->assertSame('open', $published['status']);

        $updated = self::$tournaments->update($organizer, $id, [
            'title' => 'Copa Premios',
            'sport' => 'Baloncesto',      // estructural: se ignora
            'format' => 'grupos',         // estructural: se ignora
            'max_participants' => 99,     // estructural: se ignora
            'players_per_team' => 7,      // estructural: se ignora
            'squad_size' => 14,           // cupo de plantilla: editable al estar abierto
            'max_substitutes' => 6,       // cupo de banquillo: editable al estar abierto
            'prizes' => [
                ['position' => 1, 'amount' => 400, 'label' => 'Trofeo', 'currency' => 'USD'],
                ['position' => 2, 'amount' => 150, 'label' => 'Medallas'],
            ],
        ]);

        $this->assertCount(2, $updated['prizes']);
        $this->assertSame('Trofeo', $updated['prizes'][0]['label']);
        $this->assertSame(400.0, (float) $updated['prizes'][0]['amount']);
        $this->assertSame('USD', $updated['prizes'][0]['currency']);
        $this->assertSame('Medallas', $updated['prizes'][1]['label']);
        $this->assertSame('Fútbol', $updated['sport'], 'El deporte sigue bloqueado con el torneo abierto');
        $this->assertSame('liga', $updated['format'], 'El formato sigue bloqueado con el torneo abierto');
        $this->assertSame(6, (int) $updated['max_participants'], 'El cupo sigue bloqueado con el torneo abierto');
        $this->assertSame(14, (int) $updated['squad_size'], 'El tamaño de escuadra se edita con el torneo abierto');
        $this->assertSame(6, (int) $updated['max_substitutes']);
        $this->assertNull($updated['players_per_team'], 'Los titulares en cancha siguen bloqueados con el torneo abierto');

        // Reemplazo total: guardar sin premios los elimina.
        $sinPremios = self::$tournaments->update($organizer, $id, ['prizes' => []]);
        $this->assertCount(0, $sinPremios['prizes']);

        // Montos en texto libre: se parsean a decimal; sin número → 400 claro.
        $conSimbolo = self::$tournaments->update($organizer, $id, [
            'prizes' => [
                ['position' => 1, 'amount' => '500€', 'label' => 'Trofeo', 'currency' => 'EUR'],
                ['position' => 2, 'amount' => '1.200,50', 'label' => 'Medallas'],
            ],
        ]);
        $this->assertSame(500.0, (float) $conSimbolo['prizes'][0]['amount']);
        $this->assertSame(1200.5, (float) $conSimbolo['prizes'][1]['amount']);

        try {
            self::$tournaments->update($organizer, $id, [
                'prizes' => [['position' => 1, 'amount' => 'peso uwu', 'label' => 'Trofeo']],
            ]);
            $this->fail('Un monto sin número debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Monto de premio inválido', $e->getMessage());
        }
    }

    public function test_groups_draw_generates_jornadas_fixtures(): void
    {
        $organizer = $this->createUser('org-grupos', 'grupos@test.local');
        $teams = $this->createTeams($organizer, ['Grupo A1', 'Grupo A2', 'Grupo B1', 'Grupo B2']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Fase de grupos', 'format' => 'grupos', 'max_participants' => 8,
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);

        $draw = self::$draws->generate($organizer, (int) $tournament['id'], ['type' => 'groups', 'num_groups' => 2]);

        // 2 grupos de 2 equipos → 1 jornada por grupo → 2 partidos oficiales
        $this->assertCount(2, $draw['groups']);
        $matches = self::$matches->list((int) $tournament['id']);
        $this->assertCount(2, $matches);
        foreach ($matches as $m) {
            $this->assertSame(1, (int) $m['round_number']);
            $this->assertNotNull($m['participant_a_id']);
            $this->assertNotNull($m['participant_b_id']);
        }

        // Each pair of the same group plays (no cross-group pairings)
        $pairs = [];
        foreach ($matches as $m) {
            $pair = [(int) $m['participant_a_id'], (int) $m['participant_b_id']];
            sort($pair);
            $pairs[] = implode('-', $pair);
        }
        $byGroup = [];
        foreach ($draw['groups'] as $g) {
            $ids = array_map(fn($p) => (int) $p['tournament_participant_id'], $g['participants']);
            sort($ids);
            $byGroup[] = implode('-', $ids);
        }
        $this->assertCount(2, $pairs);
        $this->assertContains($pairs[0], $byGroup);
        $this->assertContains($pairs[1], $byGroup);
    }

    public function test_manual_draw_validates_and_persists_groups(): void
    {
        $organizer = $this->createUser('org-manual', 'manual@test.local');
        $teams = $this->createTeams($organizer, ['M1', 'M2', 'M3', 'M4']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Manual', 'format' => 'grupos', 'max_participants' => 8,
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);

        $participants = self::$tournaments->participants((int) $tournament['id']);
        $ids = array_map(fn($p) => (int) $p['id'], $participants);

        // Unassigned participant → 409
        $this->expectException(\RuntimeException::class);
        self::$draws->generate($organizer, (int) $tournament['id'], [
            'type' => 'manual',
            'groups' => [
                ['name' => 'Grupo A', 'participant_ids' => [$ids[0], $ids[1]]],
                ['name' => 'Grupo B', 'participant_ids' => [$ids[2]]],
            ],
        ]);
    }

    public function test_manual_draw_persists_groups_and_fixtures(): void
    {
        $organizer = $this->createUser('org-manual2', 'manual2@test.local');
        $teams = $this->createTeams($organizer, ['X1', 'X2', 'Y1', 'Y2']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Manual OK', 'format' => 'grupos', 'max_participants' => 8,
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);

        $participants = self::$tournaments->participants((int) $tournament['id']);
        $ids = array_map(fn($p) => (int) $p['id'], $participants);

        $draw = self::$draws->generate($organizer, (int) $tournament['id'], [
            'type' => 'manual',
            'groups' => [
                ['name' => 'Grupo A', 'participant_ids' => [$ids[0], $ids[1]]],
                ['name' => 'Grupo B', 'participant_ids' => [$ids[2], $ids[3]]],
            ],
        ]);

        $this->assertSame('manual', $draw['draw']['type']);
        $this->assertCount(2, $draw['groups']);
        $this->assertSame('Grupo A', $draw['groups'][0]['name']);
        $this->assertCount(2, self::$matches->list((int) $tournament['id']));
    }

    public function test_clear_draw_removes_fixtures_and_groups(): void
    {
        $organizer = $this->createUser('org-clear', 'clear@test.local');
        $teams = $this->createTeams($organizer, ['C1', 'C2', 'C3', 'C4']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Limpiar', 'format' => 'grupos', 'max_participants' => 8,
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);
        self::$draws->generate($organizer, (int) $tournament['id'], ['type' => 'groups', 'num_groups' => 2]);

        $this->assertCount(2, self::$matches->list((int) $tournament['id']));
        $cleared = self::$draws->delete($organizer, (int) $tournament['id']);

        $this->assertNull($cleared['draw']);
        $this->assertSame([], self::$matches->list((int) $tournament['id']));
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM draws WHERE tournament_id = ?');
        $stmt->execute([(int) $tournament['id']]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM draw_groups g JOIN draws d ON d.id = g.draw_id WHERE d.tournament_id = ?');
        $stmt->execute([(int) $tournament['id']]);
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function test_duplicate_copies_tournament_without_draw(): void
    {
        $organizer = $this->createUser('org-dupe', 'dupe@test.local');
        $teams = $this->createTeams($organizer, ['D1', 'D2']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Original', 'format' => 'eliminacion-directa', 'max_participants' => 8,
            'stats' => [['label' => 'Goles', 'type' => 'number']],
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);
        self::$draws->generate($organizer, (int) $tournament['id'], ['type' => 'bracket']);

        $copy = self::$tournaments->duplicate($organizer, (int) $tournament['id']);

        $this->assertNotSame((int) $tournament['id'], (int) $copy['id']);
        $this->assertSame('Original (copia)', $copy['title']);
        $this->assertSame('draft', $copy['status']);
        $this->assertFalse((bool) $copy['tiene_draw']);
        $this->assertCount(1, $copy['stats']);
        $this->assertSame('Goles', $copy['stats'][0]['label']);
        $this->assertSame([], self::$tournaments->participants((int) $copy['id']));
    }

    /**
     * Programación manual: sin fecha no hay Programado ni En vivo; con fecha,
     * un partido pendiente se guarda como Programado y la fecha persiste.
     */
    public function test_match_scheduling_rules(): void
    {
        $organizer = $this->createUser('org-sched', 'sched@test.local');
        $teams = $this->createTeams($organizer, ['Prog A', 'Prog B']);

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Liga Programación', 'format' => 'liga', 'max_participants' => 8,
        ]);
        $this->applyAndAccept($organizer, (int) $tournament['id'], $teams);
        $participants = self::$tournaments->participants((int) $tournament['id']);
        $pidA = (int) $participants[0]['id'];
        $pidB = (int) $participants[1]['id'];

        // Programar sin fecha → rechazado.
        try {
            self::$matches->create($organizer, (int) $tournament['id'], [
                'participant_a_id' => $pidA, 'participant_b_id' => $pidB, 'status' => 'scheduled',
            ]);
            $this->fail('scheduled sin fecha debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('fecha', $e->getMessage());
        }

        // Iniciar sin fecha → rechazado.
        try {
            self::$matches->create($organizer, (int) $tournament['id'], [
                'participant_a_id' => $pidA, 'participant_b_id' => $pidB, 'status' => 'live',
            ]);
            $this->fail('live sin fecha debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('fecha', $e->getMessage());
        }

        // Pendiente + fecha → Programado, con la fecha persistida.
        $match = self::$matches->create($organizer, (int) $tournament['id'], [
            'participant_a_id' => $pidA,
            'participant_b_id' => $pidB,
            'status' => 'pending',
            'scheduled_at' => '2026-09-20 18:00:00',
        ]);
        $this->assertSame('scheduled', $match['status']);
        $this->assertSame('2026-09-20 18:00:00', $match['scheduled_at']);

        // Iniciar quitando la fecha → rechazado.
        try {
            self::$matches->update($organizer, (int) $tournament['id'], (int) $match['id'], [
                'status' => 'live', 'scheduled_at' => null,
            ]);
            $this->fail('live sin fecha debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('fecha', $e->getMessage());
        }

        // Programado → En vivo con fecha → OK.
        $live = self::$matches->update($organizer, (int) $tournament['id'], (int) $match['id'], [
            'status' => 'live', 'scheduled_at' => '2026-09-20 18:00:00',
        ]);
        $this->assertSame('live', $live['status']);

        // Quitar la fecha vuelve a Pendiente y limpia scheduled_at.
        $pending = self::$matches->update($organizer, (int) $tournament['id'], (int) $match['id'], [
            'status' => 'pending', 'scheduled_at' => null,
        ]);
        $this->assertSame('pending', $pending['status']);
        $this->assertNull($pending['scheduled_at']);
    }

    /**
     * Cantidad de equipos válida por formato (espejo del frontend): las
     * eliminatorias solo potencias de 2, grupos potencias de 2 desde 8 y
     * round-robin/liga cualquier cantidad desde 3. Se valida en create y update.
     */
    public function test_team_count_must_match_format(): void
    {
        $organizer = $this->createUser('org-cupo', 'cupo@test.local');

        $single = self::$tournaments->create($organizer, [
            'title' => 'Cupo Single', 'format' => 'eliminacion-directa', 'max_participants' => 8,
        ]);
        $this->assertSame(8, (int) $single['max_participants']);

        $groups = self::$tournaments->create($organizer, [
            'title' => 'Cupo Grupos', 'format' => 'grupos', 'max_participants' => 16,
        ]);
        $this->assertSame(16, (int) $groups['max_participants']);

        $league = self::$tournaments->create($organizer, [
            'title' => 'Cupo Liga', 'format' => 'liga', 'max_participants' => 5,
        ]);
        $this->assertSame(5, (int) $league['max_participants']);

        $casos = [
            ['eliminacion-directa', 6, 'potencia de 2'],
            ['doble-eliminacion', 12, 'potencia de 2'],
            ['grupos', 12, 'grupos de 4'],
            ['round-robin', 2, 'al menos 3'],
            ['liga', 2, 'al menos 3'],
        ];
        foreach ($casos as [$formato, $cupo, $fragmento]) {
            try {
                self::$tournaments->create($organizer, [
                    'title' => "Cupo {$formato}", 'format' => $formato, 'max_participants' => $cupo,
                ]);
                $this->fail("{$formato} + {$cupo} debe rechazarse");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($fragmento, $e->getMessage());
            }
        }

        // Update: cambiar el cupo a una cantidad inválida se rechaza.
        try {
            self::$tournaments->update($organizer, (int) $single['id'], ['max_participants' => 6]);
            $this->fail('Actualizar a 6 en eliminación directa debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('potencia de 2', $e->getMessage());
        }

        // Update: cambiar el cupo a una cantidad válida se acepta.
        $ok = self::$tournaments->update($organizer, (int) $single['id'], ['max_participants' => 16]);
        $this->assertSame(16, (int) $ok['max_participants']);
    }
}