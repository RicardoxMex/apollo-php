<?php

namespace Tests\Feature;

use Apollo\Core\Database\Connection\DatabaseManager;
use Apps\Tournaments\Repositories\AuditLogRepository;
use Apps\Tournaments\Repositories\TeamRepository;
use Apps\Tournaments\Repositories\TournamentRepository;
use Apps\Tournaments\Services\AuditLogService;
use Apps\Tournaments\Services\PaymentService;
use Apps\Tournaments\Services\RegistrationService;
use Apps\Tournaments\Services\TeamService;
use Apps\Tournaments\Services\TournamentService;
use PHPUnit\Framework\TestCase;
use PDO;

/**
 * Pagos manuales (PAY-01): PaymentService register/list/delete solo para el
 * organizador, monto > 0, método permitido, inscripción del torneo, auditoría;
 * y fee real > 0 en torneos. SQLite :memory: con migraciones reales.
 */
class PaymentServiceTest extends TestCase
{
    private static ?PDO $pdo = null;
    private static PaymentService $payments;
    private static TournamentService $tournaments;
    private static RegistrationService $registrations;
    private static TeamService $teams;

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
        self::$registrations = new RegistrationService(self::$tournaments, $audit);
        self::$teams = new TeamService(new TeamRepository(), $audit);
        self::$payments = new PaymentService($audit);
    }

    private function createUser(string $username, string $email): int
    {
        self::$pdo->prepare("INSERT INTO users (username, email, password, status) VALUES (?, ?, 'x', 'active')")
            ->execute([$username, $email]);
        return (int) self::$pdo->lastInsertId();
    }

    public function test_fee_persistido_y_pagos_manuales(): void
    {
        $organizer = $this->createUser('pay1', 'pay1@test.local');
        $applicant = $this->createUser('pay2', 'pay2@test.local');

        // Fee real > 0 en la creación (SQLite no escala decimals como MySQL).
        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Pagos',
            'format' => 'round-robin',
            'max_participants' => 8,
            'visibility' => 'publico',
            'registration_fee' => 250,
            'currency' => 'MXN',
        ]);
        $this->assertSame(250.0, (float) $tournament['registration_fee']);
        $this->assertSame('MXN', $tournament['currency']);
        $tournamentId = (int) $tournament['id'];

        // Inscripción (el organizador en borrador) para ligar el pago.
        $team = self::$teams->create($organizer, ['name' => 'Pagos FC']);
        $r = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team['id']]);

        // Registrar pago manual.
        $payment = self::$payments->register($organizer, $tournamentId, [
            'registration_id' => (int) $r['id'],
            'method' => 'transferencia',
            'reference' => 'REF-001',
            'notes' => 'Depósito del equipo',
        ]);
        $this->assertSame(250.0, (float) $payment['amount'], 'Monto sugerido = fee');
        $this->assertSame('transferencia', $payment['method']);
        $this->assertSame('paid', $payment['status']);

        // Listado con inscripción resuelta.
        $list = self::$payments->list($organizer, $tournamentId);
        $this->assertCount(1, $list);
        $this->assertSame('Pagos FC', $list[0]['registration_name']);

        // El solicitante NO puede listar/registrar/eliminar (403).
        try {
            self::$payments->list($applicant, $tournamentId);
            $this->fail('El solicitante no lista pagos');
        } catch (\RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }
        try {
            self::$payments->register($applicant, $tournamentId, ['method' => 'efectivo']);
            $this->fail('El solicitante no registra pagos');
        } catch (\RuntimeException $e) {
            $this->assertSame(403, $e->getCode());
        }

        // Validaciones: monto <= 0 y método inválido → 400 (InvalidArgumentException).
        try {
            self::$payments->register($organizer, $tournamentId, ['amount' => 0, 'method' => 'efectivo']);
            $this->fail('Monto 0 rechazado');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('monto', $e->getMessage());
        }
        try {
            self::$payments->register($organizer, $tournamentId, ['method' => 'cripto']);
            $this->fail('Método inválido rechazado');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Método', $e->getMessage());
        }

        // Eliminar (registro erróneo) y auditoría.
        $paymentId = (int) $payment['id'];
        $this->assertTrue(self::$payments->delete($organizer, $tournamentId, $paymentId));
        $this->assertCount(0, self::$payments->list($organizer, $tournamentId));

        $stmt = self::$pdo->prepare("SELECT action FROM audit_logs WHERE entity_type = 'payment' ORDER BY id DESC LIMIT 2");
        $stmt->execute();
        $actions = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'action');
        sort($actions);
        $this->assertSame(['pago:eliminar', 'pago:registrar'], $actions);
    }

    /**
     * Integridad de pagos (PAYFIX-01): participant_id debe existir y pertenecer
     * al torneo; no se cobran inscripciones rejected/cancelled.
     */
    public function test_rechaza_participante_ajeno_e_inscripciones_no_vigentes(): void
    {
        $organizer = $this->createUser('pay3', 'pay3@test.local');

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Integridad',
            'format' => 'round-robin',
            'max_participants' => 8,
            'visibility' => 'publico',
            'registration_fee' => 100,
        ]);
        $tournamentId = (int) $tournament['id'];

        $team = self::$teams->create($organizer, ['name' => 'Integridad FC']);
        $registration = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team['id']]);
        $registrationId = (int) $registration['id'];

        // participant_id inexistente → 400 de validación (nunca 500 por FK).
        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => $registrationId,
                'participant_id' => 999999,
                'method' => 'efectivo',
            ]);
            $this->fail('Un participant_id inexistente debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('participante', $e->getMessage());
        }

        // participant_id de OTRO torneo → 400 de validación.
        $otherTournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Ajena',
            'format' => 'liga',
            'max_participants' => 8,
            'visibility' => 'publico',
        ]);
        $otherTeam = self::$teams->create($organizer, ['name' => 'Ajena FC']);
        $otherRegistration = self::$registrations->apply($organizer, (int) $otherTournament['id'], ['team_id' => (int) $otherTeam['id']]);
        self::$registrations->decide($organizer, (int) $otherTournament['id'], (int) $otherRegistration['id'], ['action' => 'accepted']);
        $stmt = self::$pdo->prepare('SELECT id FROM tournament_participants WHERE tournament_id = ? LIMIT 1');
        $stmt->execute([(int) $otherTournament['id']]);
        $foreignParticipant = (int) $stmt->fetchColumn();

        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => $registrationId,
                'participant_id' => $foreignParticipant,
                'method' => 'efectivo',
            ]);
            $this->fail('Un participant_id de otro torneo debe rechazarse');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('participante', $e->getMessage());
        }

        // Flujo válido: inscripción aceptada + su propio participante.
        self::$registrations->decide($organizer, $tournamentId, $registrationId, ['action' => 'accepted']);
        $stmt = self::$pdo->prepare('SELECT id FROM tournament_participants WHERE tournament_id = ? LIMIT 1');
        $stmt->execute([$tournamentId]);
        $ownParticipant = (int) $stmt->fetchColumn();
        $payment = self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'participant_id' => $ownParticipant,
            'method' => 'efectivo',
        ]);
        $this->assertSame(100.0, (float) $payment['amount']);

        // Inscripción cancelada → 400 con mensaje.
        self::$registrations->cancel($organizer, $tournamentId, $registrationId);
        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => $registrationId,
                'method' => 'efectivo',
            ]);
            $this->fail('No se cobra una inscripción cancelada');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cancelada', $e->getMessage());
        }

        // Inscripción rechazada → 400 con mensaje.
        $team2 = self::$teams->create($organizer, ['name' => 'Rechazada FC']);
        $rejected = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team2['id']]);
        self::$registrations->decide($organizer, $tournamentId, (int) $rejected['id'], ['action' => 'rejected']);
        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => (int) $rejected['id'],
                'method' => 'efectivo',
            ]);
            $this->fail('No se cobra una inscripción rechazada');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('rechazada', $e->getMessage());
        }
    }

    /**
     * Regla de no sobrepago: los abonos parciales suman hasta el fee, un monto
     * mayor al restante se rechaza (400), un destino ya cubierto no admite más
     * pagos, y eliminar un pago libera saldo de nuevo.
     */
    public function test_no_permite_sobrepasar_el_fee(): void
    {
        $organizer = $this->createUser('pay4', 'pay4@test.local');

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Sobrepago',
            'format' => 'round-robin',
            'max_participants' => 8,
            'visibility' => 'publico',
            'registration_fee' => 100,
        ]);
        $tournamentId = (int) $tournament['id'];

        $team = self::$teams->create($organizer, ['name' => 'Sobrepago FC']);
        $registration = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team['id']]);
        $registrationId = (int) $registration['id'];

        // Abonos parciales válidos: 40 + 40 de 100 → quedan 20.
        $p1 = self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'method' => 'efectivo',
            'amount' => 40,
        ]);
        self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'method' => 'transferencia',
            'amount' => 40,
        ]);

        // 30 > 20 restantes → 400.
        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => $registrationId,
                'method' => 'efectivo',
                'amount' => 30,
            ]);
            $this->fail('El monto no puede exceder el saldo pendiente');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('saldo pendiente', $e->getMessage());
        }

        // Cubrir el restante (20) sí se permite.
        self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'method' => 'tarjeta',
            'amount' => 20,
        ]);

        // Ya pagada: cualquier pago adicional → 400.
        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => $registrationId,
                'method' => 'efectivo',
                'amount' => 1,
            ]);
            $this->fail('Una inscripción pagada no admite más pagos');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ya está pagada', $e->getMessage());
        }

        // Eliminar un pago libera saldo de nuevo.
        self::$payments->delete($organizer, $tournamentId, (int) $p1['id']);
        $p4 = self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'method' => 'otro',
            'amount' => 40,
        ]);
        $this->assertSame(40.0, (float) $p4['amount']);
    }

    /**
     * El mismo equipo no se cobra dos veces aunque el pago venga ligado por
     * participante en vez de por inscripción (misma cuenta de saldo).
     */
    public function test_saldo_por_participante_resuelve_a_su_inscripcion(): void
    {
        $organizer = $this->createUser('pay5', 'pay5@test.local');

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Participante',
            'format' => 'round-robin',
            'max_participants' => 8,
            'visibility' => 'publico',
            'registration_fee' => 100,
        ]);
        $tournamentId = (int) $tournament['id'];

        $team = self::$teams->create($organizer, ['name' => 'Participante FC']);
        $registration = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team['id']]);
        $registrationId = (int) $registration['id'];
        self::$registrations->decide($organizer, $tournamentId, $registrationId, ['action' => 'accepted']);

        $stmt = self::$pdo->prepare('SELECT id FROM tournament_participants WHERE tournament_id = ? LIMIT 1');
        $stmt->execute([$tournamentId]);
        $participantId = (int) $stmt->fetchColumn();

        // Pago por inscripción (100) y luego intento por participante → 400.
        self::$payments->register($organizer, $tournamentId, [
            'registration_id' => $registrationId,
            'method' => 'efectivo',
        ]);

        try {
            self::$payments->register($organizer, $tournamentId, [
                'participant_id' => $participantId,
                'method' => 'transferencia',
                'amount' => 100,
            ]);
            $this->fail('El pago por participante debe contar el saldo de su inscripción');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('ya está pagada', $e->getMessage());
        }
    }

    /** Torneo gratuito: ningún pago ligado a inscripción/participante es válido. */
    public function test_torneo_gratuito_no_admite_pagos(): void
    {
        $organizer = $this->createUser('pay6', 'pay6@test.local');

        $tournament = self::$tournaments->create($organizer, [
            'title' => 'Copa Gratis',
            'format' => 'round-robin',
            'max_participants' => 8,
            'visibility' => 'publico',
        ]);
        $tournamentId = (int) $tournament['id'];

        $team = self::$teams->create($organizer, ['name' => 'Gratis FC']);
        $registration = self::$registrations->apply($organizer, $tournamentId, ['team_id' => (int) $team['id']]);

        try {
            self::$payments->register($organizer, $tournamentId, [
                'registration_id' => (int) $registration['id'],
                'method' => 'efectivo',
                'amount' => 50,
            ]);
            $this->fail('Un torneo sin cuota no admite pagos');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cuota', $e->getMessage());
        }
    }
}