<?php

namespace Tests\Feature;

use Apps\Tournaments\Repositories\AuditLogRepository;
use Apps\Tournaments\Repositories\MatchRepository;
use Apps\Tournaments\Repositories\TournamentRepository;
use Apps\Tournaments\Services\AuditLogService;
use Apps\Tournaments\Services\DrawService;
use Apps\Tournaments\Services\MatchService;
use Apps\Tournaments\Services\RegistrationService;
use Apps\Tournaments\Services\TournamentService;
use Tests\SqliteTestCase;

/**
 * BRACKET-03: doble eliminación en modo conectado.
 * - El sorteo de un torneo `doble-eliminacion` genera WB + LB (2(L-1) rondas) +
 *   gran final, con `side` y destinos de ganador/perdedor.
 * - Al completar un partido de ganadores, el PERDEDOR cae a la llave de
 *   perdedores (draw_matches + partido oficial).
 * - La entrada exige potencia de 2 (regla del formato).
 */
class DoubleEliminationTest extends SqliteTestCase
{
    private static TournamentService $tournaments;
    private static RegistrationService $registrations;
    private static DrawService $draws;
    private static MatchService $matches;

    protected static function migrarBD(): bool
    {
        return true;
    }

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $audit = new AuditLogService(new AuditLogRepository());
        self::$tournaments = new TournamentService(new TournamentRepository(), $audit);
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

    private function createTeam(string $name): int
    {
        $stmt = self::$pdo->prepare('INSERT INTO teams (name, slug, created_at, updated_at) VALUES (?, ?, ?, ?)');
        $stmt->execute([$name, 'equipo-' . bin2hex(random_bytes(4)), date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        return (int) self::$pdo->lastInsertId();
    }

    private function aceptarEquipo(int $organizerId, int $tournamentId): int
    {
        $teamId = $this->createTeam('Equipo ' . uniqid());
        $reg = self::$registrations->apply($organizerId, $tournamentId, ['team_id' => $teamId]);
        self::$registrations->decide($organizerId, $tournamentId, (int) $reg['id'], ['action' => 'accepted']);

        $stmt = self::$pdo->prepare('SELECT id FROM tournament_participants WHERE tournament_id = ? AND team_id = ?');
        $stmt->execute([$tournamentId, $teamId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0:int,1:int[]} tournament id + participant ids */
    private function torneoConParticipantes(int $organizerId, int $total): array
    {
        $tournament = self::$tournaments->create($organizerId, [
            'title' => 'Copa Doble ' . uniqid(),
            'format' => 'doble-eliminacion',
            'max_participants' => 16,
            'visibility' => 'publico',
        ]);
        $tournamentId = (int) $tournament['id'];

        $ids = [];
        for ($i = 0; $i < $total; $i++) {
            $ids[] = $this->aceptarEquipo($organizerId, $tournamentId);
        }
        return [$tournamentId, $ids];
    }

    public function test_double_elim_generates_wb_lb_and_grand_final(): void
    {
        $organizer = $this->createUser('org_dbl_1', 'org.dbl1@test.local');
        [$tournamentId] = $this->torneoConParticipantes($organizer, 8);

        $draw = self::$draws->generate($organizer, $tournamentId, ['type' => 'bracket']);

        $rondas = $draw['rounds'];
        $this->assertCount(8, $rondas, '3 WB + 4 LB + gran final');

        $total = 0;
        $sides = [];
        foreach ($rondas as $r) {
            $total += count($r['matches']);
            $sides[] = $r['matches'][0]['side'] ?? null;
        }
        $this->assertSame(14, $total, '8 equipos: 7 ganadores + 6 perdedores + 1 gran final');
        $this->assertSame(2, count(array_filter($sides, fn($s) => $s === 'winners')), 'WB: R1 y R2');
        $this->assertSame(2, count(array_filter($sides, fn($s) => $s === 'final')), 'WB final + gran final');
        $this->assertSame(4, count(array_filter($sides, fn($s) => $s === 'losers')), 'LB: 2(L-1)');
        $this->assertSame('Gran final', end($rondas)['name']);
        $this->assertSame('final', end($rondas)['matches'][0]['side']);

        // Enlaces: R1 ganadores → R2 (ganador) y LB R1 (perdedor).
        $r1 = $rondas[0]['matches'][0];
        $this->assertNotNull($r1['next_match_id']);
        $this->assertNotNull($r1['next_loser_match_id']);
        $this->assertContains($r1['next_loser_slot'], ['a', 'b']);

        // Partidos oficiales 1:1 con el draw.
        $stmt = self::$pdo->prepare('SELECT COUNT(*) FROM matches WHERE tournament_id = ?');
        $stmt->execute([$tournamentId]);
        $this->assertSame(14, (int) $stmt->fetchColumn());
    }

    public function test_loser_drops_to_losers_bracket_on_completion(): void
    {
        $organizer = $this->createUser('org_dbl_2', 'org.dbl2@test.local');
        [$tournamentId] = $this->torneoConParticipantes($organizer, 8);

        $draw = self::$draws->generate($organizer, $tournamentId, ['type' => 'bracket']);
        $r1 = $draw['rounds'][0]['matches'][0];
        $ganador = (int) $r1['participant_a_id'];
        $perdedor = (int) $r1['participant_b_id'];

        self::$matches->update($organizer, $tournamentId, (int) $r1['match_id'], [
            'status' => 'completed',
            'winner_participant_id' => $ganador,
        ]);

        // El perdedor quedó en el cruce LB destino (slot b de la caída de WB R1: paridad).
        $stmt = self::$pdo->prepare('SELECT participant_a_id, participant_b_id FROM draw_matches WHERE id = ?');
        $stmt->execute([(int) $r1['next_loser_match_id']]);
        $lb = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertContains($perdedor, [(int) $lb['participant_a_id'], (int) $lb['participant_b_id']], 'el perdedor cae a la LB');

        // El partido oficial de la LB también lo refleja.
        $stmt = self::$pdo->prepare('SELECT participant_a_id, participant_b_id FROM matches WHERE draw_match_id = ?');
        $stmt->execute([(int) $r1['next_loser_match_id']]);
        $oficial = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertContains($perdedor, [(int) $oficial['participant_a_id'], (int) $oficial['participant_b_id']]);

        // El ganador avanzó a la ronda 2 de ganadores.
        $stmt = self::$pdo->prepare('SELECT participant_a_id, participant_b_id FROM draw_matches WHERE id = ?');
        $stmt->execute([(int) $r1['next_match_id']]);
        $r2 = $stmt->fetch(\PDO::FETCH_ASSOC);
        $this->assertContains($ganador, [(int) $r2['participant_a_id'], (int) $r2['participant_b_id']]);
    }

    public function test_double_elim_requires_power_of_two(): void
    {
        $organizer = $this->createUser('org_dbl_3', 'org.dbl3@test.local');
        [$tournamentId] = $this->torneoConParticipantes($organizer, 6);

        try {
            self::$draws->generate($organizer, $tournamentId, ['type' => 'bracket']);
            $this->fail('La doble eliminación con 6 equipos debe rechazarse');
        } catch (\RuntimeException $e) {
            $this->assertSame(409, $e->getCode());
            $this->assertStringContainsString('potencia de 2', $e->getMessage());
        }
    }
}
