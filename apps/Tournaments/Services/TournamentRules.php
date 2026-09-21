<?php

namespace Apps\Tournaments\Services;

/**
 * Pure business rules of the tournaments domain (no database).
 * Mirror of the frontend rules: lib/ciclo.ts and lib/edicion.ts.
 */
class TournamentRules
{
    /**
     * Transition draft → open.
     * Public tournaments have no minimum team requirement; private ones need ≥ 2 accepted.
     */
    public static function canPublish(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'draft') {
            return ['ok' => false, 'reason' => 'Solo se pueden publicar torneos en borrador'];
        }

        if (($tournament['visibility'] ?? 'public') === 'private') {
            $accepted = (int) ($tournament['aceptados'] ?? 0);
            if ($accepted < 2) {
                return ['ok' => false, 'reason' => 'Para publicar un torneo privado necesitas al menos 2 equipos inscritos'];
            }
        }

        return ['ok' => true];
    }

    /**
     * Transition open → live.
     *  - round-robin / liga: el "sorteo" es el calendario de jornadas generado
     *    directamente (sin draw); basta con que exista al menos un partido.
     *  - resto de formatos (eliminacion directa, doble eliminacion, grupos):
     *    exige un draw generado.
     */
    public static function canStart(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'open') {
            return ['ok' => false, 'reason' => 'Solo se pueden iniciar torneos abiertos a inscripciones'];
        }

        // Acepta tanto el valor del front (round-robin) como el del DB ENUM (round_robin),
        // porque algunos call sites pasan el formato ya mapeado y otros no.
        $formato = $tournament['format'] ?? '';
        $esFormatoJornadas = in_array($formato, ['round-robin', 'round_robin', 'liga', 'league'], true);

        if ($esFormatoJornadas) {
            if (empty($tournament['tiene_partidos'])) {
                return ['ok' => false, 'reason' => 'Genera las jornadas antes de iniciar el torneo'];
            }
        } else {
            if (empty($tournament['tiene_draw'])) {
                return ['ok' => false, 'reason' => 'Genera el sorteo antes de iniciar el torneo'];
            }
        }

        return ['ok' => true];
    }

    /**
     * Transition live → finished.
     *  - Formatos de jornadas (round-robin / liga) y grupos sin fase final
     *    (`clasificados_eliminacion == 0`): basta con que exista al menos un
     *    partido y ninguno quede en pending|scheduled|live. La bandera
     *    `sin_partidos_pendientes` la calcula TournamentService.
     *  - Resto (brackets y grupos con clasificados): la final (última ronda)
     *    debe tener un ganador.
     */
    public static function canFinish(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'live') {
            return ['ok' => false, 'reason' => 'Solo se pueden finalizar torneos en vivo'];
        }

        // Acepta tanto el valor del front (round-robin) como el del DB ENUM (round_robin).
        $formato = $tournament['format'] ?? '';
        $esFormatoJornadas = in_array($formato, ['round-robin', 'round_robin', 'liga', 'league'], true);
        $esGruposSinFinal = in_array($formato, ['grupos', 'groups'], true)
            && (int) ($tournament['clasificados_eliminacion'] ?? 0) === 0;

        if ($esFormatoJornadas || $esGruposSinFinal) {
            if (empty($tournament['sin_partidos_pendientes'])) {
                return ['ok' => false, 'reason' => 'Finaliza o cancela todos los partidos antes de cerrar el torneo'];
            }

            return ['ok' => true];
        }

        if (empty($tournament['final_con_ganador'])) {
            return ['ok' => false, 'reason' => 'La final debe tener un ganador antes de finalizar el torneo'];
        }

        return ['ok' => true];
    }

    /**
     * Transition open → paused (v1: un torneo live no se pausa).
     */
    public static function canPause(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'open') {
            return ['ok' => false, 'reason' => 'Solo se pueden pausar torneos abiertos a inscripciones'];
        }

        return ['ok' => true];
    }

    /**
     * Transition paused → open.
     */
    public static function canResume(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'paused') {
            return ['ok' => false, 'reason' => 'Solo se pueden reanudar torneos pausados'];
        }

        return ['ok' => true];
    }

    /**
     * Transition open → draft (volver a borrador). Sin restricción: es un paso
     * atrás para reeditar campos estructurales; el torneo deja de ser público.
     * live/finished no vuelven a borrador (hay juego en curso o historial).
     */
    public static function canUnpublish(array $tournament): array
    {
        if (($tournament['status'] ?? '') !== 'open') {
            return ['ok' => false, 'reason' => 'Solo se pueden volver a borrador los torneos abiertos a inscripciones'];
        }

        return ['ok' => true];
    }

    /**
     * Parses a prize amount from free text ("1000", "$400.00", "500€",
     * "1.200,50") into a float. Returns null when no number can be read.
     * Mirrors modules/mis-torneos/lib/monto.ts on the frontend.
     */
    public static function montoANumero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }
        if (!is_string($valor)) {
            return null;
        }
        $limpio = preg_replace('/[^\d.,]/', '', $valor) ?? '';
        if ($limpio === '' || preg_match('/\d/', $limpio) !== 1) {
            return null;
        }
        $sep = max(strrpos($limpio, '.') ?: -1, strrpos($limpio, ',') ?: -1);
        if ($sep < 0) {
            return (float) $limpio;
        }
        $cabeza = substr($limpio, 0, $sep);
        $cola = substr($limpio, $sep + 1);
        $colaEsMiles = strlen($cola) === 3 && preg_match('/[.,]/', $cabeza) !== 1;
        $entero = str_replace(['.', ','], '', $colaEsMiles ? $cabeza . $cola : $cabeza);
        $decimales = $colaEsMiles ? '' : $cola;
        return (float) ($decimales === '' ? $entero : $entero . '.' . $decimales);
    }

    /**
     * Editable fields depending on the state (mirror of lib/edicion.ts):
     * - draft: all
     * - open: structural fields locked (sport, format, max_participants,
     *          players_per_team, is_individual); roster limits and prizes stay
     *          editable (they do not change the draw, only squad sizes)
     * - live/finished: no editing
     */
    public static function editableFields(string $status): array
    {
        if (in_array($status, ['live', 'finished'], true)) {
            return [];
        }

        if ($status === 'open') {
            return [
                'title', 'description', 'location', 'image', 'start_date', 'end_date',
                'registration_deadline', 'registration_fee', 'currency', 'visibility',
                'minimum_age', 'rules', 'max_substitutes', 'squad_size', 'season_id',
                'prizes',
            ];
        }

        return [
            'title', 'sport', 'description', 'location', 'is_online', 'image', 'status',
            'format', 'max_participants', 'clasificados_eliminacion', 'ida_vuelta', 'is_individual', 'start_date', 'end_date',
            'registration_deadline', 'registration_fee', 'currency', 'visibility',
            'minimum_age', 'rules', 'max_substitutes', 'players_per_team', 'squad_size', 'season_id',
            'stats', 'prizes',
        ];
    }

    /**
     * Cupos de plantilla consistentes: el tamaño de escuadra debe poder alojar
     * a los titulares en cancha y a los suplentes (null = sin límite).
     * Espejo de la validación cruzada del wizard (lib/creacion-validation.ts).
     */
    public static function validateSquadSizes(
        ?int $playersPerTeam,
        ?int $squadSize,
        int $maxSubstitutes
    ): void {
        if ($squadSize === null) {
            return;
        }

        if ($playersPerTeam !== null && $squadSize < $playersPerTeam) {
            throw new \InvalidArgumentException(
                'El tamaño de escuadra no puede ser menor que los titulares en cancha'
            );
        }

        $disponibles = $squadSize - ($playersPerTeam ?? 0);

        if ($maxSubstitutes > $disponibles) {
            throw new \InvalidArgumentException('Los suplentes no caben en el tamaño de escuadra');
        }
    }

    /**
     * Keeps only the fields allowed for the current state.
     */
    public static function filterEditableFields(string $status, array $data): array
    {
        $allowed = self::editableFields($status);
        $filtered = array_intersect_key($data, array_flip($allowed));

        if (isset($filtered['visibility'])) {
            $filtered['visibility'] = Mappings::visibilityFromApi($filtered['visibility']) ?? $filtered['visibility'];
        }
        if (isset($filtered['format'])) {
            $filtered['format'] = Mappings::formatFromApi($filtered['format']) ?? $filtered['format'];
        }

        return $filtered;
    }

    /**
     * Validates a registration request (pure rules).
     * $alreadyRegistered: there is a pending or accepted record for the same participant.
     * $isFull: count(participants) >= max_participants.
     * $isOrganizer: the organizer can register directly in draft;
     * the public can only apply when the tournament is open.
     */
    public static function validateRegistration(array $tournament, ?int $teamId, ?int $playerId, bool $alreadyRegistered, bool $isFull, bool $isOrganizer = false): array
    {
        $status = $tournament['status'] ?? '';
        if ($status === 'open') {
            // the rest of the validations apply the same
        } elseif ($status === 'draft' && $isOrganizer) {
            // direct registration of the organizer in draft
        } else {
            return ['ok' => false, 'reason' => 'El torneo no está abierto a inscripciones'];
        }

        $individual = (bool) ($tournament['is_individual'] ?? false);
        if ($individual && $playerId === null) {
            return ['ok' => false, 'reason' => 'Este torneo es individual: inscribe a un jugador'];
        }
        if (!$individual && $teamId === null) {
            return ['ok' => false, 'reason' => 'Este torneo es por equipos: inscribe a un equipo'];
        }
        if ($teamId !== null && $playerId !== null) {
            return ['ok' => false, 'reason' => 'La solicitud debe ser de un equipo O de un jugador, no ambos'];
        }

        if ($alreadyRegistered) {
            return ['ok' => false, 'reason' => 'Este participante ya tiene una solicitud o está inscrito'];
        }

        if ($isFull) {
            return ['ok' => false, 'reason' => 'El torneo alcanzó su cupo máximo'];
        }

        if (!empty($tournament['registration_deadline']) && strtotime($tournament['registration_deadline']) < time()) {
            return ['ok' => false, 'reason' => 'El plazo de inscripción terminó'];
        }

        return ['ok' => true];
    }

    /**
     * Moderation decision validation (accept/reject).
     */
    public static function canDecide(string $currentStatus, string $action): array
    {
        if ($currentStatus !== 'pending') {
            return ['ok' => false, 'reason' => "La solicitud ya fue decidida ({$currentStatus})"];
        }
        if (!in_array($action, ['accepted', 'rejected'], true)) {
            return ['ok' => false, 'reason' => 'Acción inválida: usa accepted o rejected'];
        }
        return ['ok' => true];
    }

    /**
     * El número de clasificados a eliminación directa debe formar un bracket
     * COMPLETO: potencia de 2 (2, 4, 8, 16…) para que ningún equipo se quede
     * sin jornada en el cuadro final. 0 = sin fase final (válido).
     */
    public static function esBracketCompleto(int $clasificados): bool
    {
        if ($clasificados === 0) {
            return true;
        }
        return self::esPotenciaDeDos($clasificados);
    }

    /** ¿n es potencia de 2 (2, 4, 8, 16…)? */
    public static function esPotenciaDeDos(int $n): bool
    {
        return $n >= 2 && ($n & ($n - 1)) === 0;
    }

    /**
     * Cantidades de equipos que el motor actual puede procesar de extremo a
     * extremo por formato (espejo del frontend `lib/formatos.ts`):
     *  - eliminación directa / doble: potencia de 2 (el cuadro queda completo).
     *  - grupos: grupos de 4 con 2 clasificados → potencia de 2 desde 8.
     *  - round-robin / liga: cualquier cantidad desde 3 (impares incluidas).
     */
    private const FORMAT_TEAM_RULES = [
        'eliminacion-directa' => ['min_teams' => 4, 'power_of_two' => true],
        'doble-eliminacion' => ['min_teams' => 4, 'power_of_two' => true],
        'round-robin' => ['min_teams' => 3, 'power_of_two' => false],
        'grupos' => [
            'min_teams' => 8,
            'power_of_two' => true,
            'group_size' => 4,
            'qualified_per_group' => 2,
        ],
        'liga' => ['min_teams' => 3, 'power_of_two' => false],
    ];

    /** Reglas de cantidad de equipos de un formato (acepta valor API o ENUM). */
    public static function teamCountRules(string $format): ?array
    {
        $api = Mappings::formatToApi($format) ?? $format;
        return self::FORMAT_TEAM_RULES[$api] ?? null;
    }

    /**
     * Error (texto ES) si la cantidad de equipos no es válida para el formato;
     * null si es válida. Mismos mensajes que el frontend `lib/formatos.ts`.
     */
    public static function teamCountError(string $format, int $teams): ?string
    {
        $api = Mappings::formatToApi($format) ?? $format;
        $rules = self::FORMAT_TEAM_RULES[$api] ?? null;
        if ($rules === null) {
            return null;
        }

        if ($teams < $rules['min_teams']) {
            if ($api === 'grupos') {
                return 'Fase de grupos se arma con grupos de 4 y 2 clasificados por grupo: usa 8, 16, 32, 64… equipos.';
            }
            if (!empty($rules['power_of_two'])) {
                return 'Este formato necesita una potencia de 2 de equipos (4, 8, 16, 32, 64, 128…).';
            }
            return 'Este formato necesita al menos ' . $rules['min_teams'] . ' equipos.';
        }

        if (!empty($rules['power_of_two']) && !self::esPotenciaDeDos($teams)) {
            if ($api === 'grupos') {
                return 'Fase de grupos se arma con grupos de 4 y 2 clasificados por grupo: usa 8, 16, 32, 64… equipos.';
            }
            return 'Este formato necesita una cantidad de equipos potencia de 2 (4, 8, 16, 32, 64, 128…).';
        }

        return null;
    }
}