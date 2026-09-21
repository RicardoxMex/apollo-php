<?php

namespace Apps\Tournaments\Services;

/**
 * Pure bracket generation (no database).
 * Standard single-elimination structure with byes:
 * - The first round is completed to the power of 2; byes are single-participant
 *   matches (direct advance), never empty matches.
 * - Each match references the next one (global next_index + a/b slot).
 */
class BracketGenerator
{
    /**
     * @param array $participantIds ids of tournament_participants (the order defines the seed)
     * @return array{round_number:int, match_number:int, participant_a_id:int|null,
     *               participant_b_id:int|null, next_match_index:int|null,
     *               next_slot:string|null}[]
     */
    public static function generateBracket(array $participantIds): array
    {
        $count = count($participantIds);
        if ($count < 2) {
            return [];
        }

        $capacity = 2 ** (int) ceil(log($count, 2));
        $byes = $capacity - $count;

        // Round 1: byes go first (high seeds pass directly)
        $line = array_values($participantIds);
        $round1Matches = [];
        $idx = 0;
        for ($pos = 0; $pos < $capacity / 2; $pos++) {
            if ($pos < $byes) {
                // Bye: a single participant
                $round1Matches[] = ['a' => $line[$idx] ?? null, 'b' => null];
                $idx++;
            } else {
                $round1Matches[] = ['a' => $line[$idx] ?? null, 'b' => $line[$idx + 1] ?? null];
                $idx += 2;
            }
        }

        $rounds = [1 => $round1Matches];
        $count = $capacity / 2;
        $round = 2;
        while ($count > 1) {
            $rounds[$round] = array_fill(0, (int) ($count / 2), ['a' => null, 'b' => null]);
            $count = (int) ($count / 2);
            $round++;
        }

        // Flatten and compute references to the next match
        $out = [];
        $total = 0;
        $roundCount = count($rounds);
        foreach ($rounds as $rn => $matches) {
            foreach ($matches as $i => $m) {
                $isLast = $rn === $roundCount;
                $out[] = [
                    'round_number' => $rn,
                    'match_number' => $i + 1,
                    'participant_a_id' => $m['a'],
                    'participant_b_id' => $m['b'],
                    // The next match lives after ALL of this round
                    'next_match_index' => $isLast ? null : $total + count($matches) + intdiv($i, 2),
                    'next_slot' => $isLast ? null : ($i % 2 === 0 ? 'a' : 'b'),
                ];
            }
            $total += count($matches);
        }

        return $out;
    }

    /**
     * Double elimination (BRACKET-03): winners + losers (2(L-1) rounds) + grand
     * final. Requires a power-of-two participant count (4, 8, 16...).
     *
     * @param array $participantIds ids of tournament_participants (order = seed)
     * @return array{round_number:int, match_number:int, participant_a_id:int|null,
     *               participant_b_id:int|null, side:string,
     *               next_match_index:int|null, next_slot:string|null,
     *               next_loser_match_index:int|null, next_loser_slot:string|null}[]
     */
    public static function generateDoubleElim(array $participantIds): array
    {
        $count = count($participantIds);
        if ($count < 4 || ($count & ($count - 1)) !== 0) {
            return []; // entrada inválida: el llamador decide (regla potencia de 2)
        }
        $L = (int) round(log($count, 2));
        $totalLoserRounds = 2 * ($L - 1);

        // Rondas: WB 1..L (la L es 'final'), LB L+1..L+2(L-1), gran final.
        $rounds = [];
        for ($r = 1; $r <= $L; $r++) {
            $rounds[$r] = ['side' => $r === $L ? 'final' : 'winners', 'count' => (int) ($count / (2 ** $r))];
        }
        for ($k = 1; $k <= $totalLoserRounds; $k++) {
            if ($k === 1) {
                $c = $count / 4;
            } elseif ($k % 2 === 0) {
                $c = $count / (2 ** ($k / 2 + 1));
            } else {
                $c = $count / (2 ** (($k + 3) / 2));
            }
            $rounds[$L + $k] = ['side' => 'losers', 'count' => max(1, (int) round($c))];
        }
        $gfRound = $L + $totalLoserRounds + 1;
        $rounds[$gfRound] = ['side' => 'final', 'count' => 1];

        // Índices globales (orden plano: WB, LB, GF).
        $base = [];
        $flat = [];
        $index = 0;
        foreach ($rounds as $rn => $info) {
            $base[$rn] = $index;
            for ($i = 0; $i < $info['count']; $i++) {
                $flat[$index] = ['round_number' => $rn, 'match_number' => $i + 1, 'side' => $info['side'], 'position' => $i];
                $index++;
            }
        }

        $line = array_values($participantIds);
        $entries = [];
        foreach ($flat as $idx => $f) {
            $rn = $f['round_number'];
            $i = $f['position'];
            $side = $f['side'];
            $a = null;
            $b = null;
            if ($rn === 1) {
                $a = $line[$i * 2] ?? null;
                $b = $line[$i * 2 + 1] ?? null;
            }
            $entry = [
                'round_number' => $rn,
                'match_number' => $f['match_number'],
                'participant_a_id' => $a,
                'participant_b_id' => $b,
                'side' => $side,
                'next_match_index' => null,
                'next_slot' => null,
                'next_loser_match_index' => null,
                'next_loser_slot' => null,
            ];

            if ($side === 'winners') {
                // Ganador → siguiente ronda WB (paridad i).
                $entry['next_match_index'] = $base[$rn + 1] + intdiv($i, 2);
                $entry['next_slot'] = $i % 2 === 0 ? 'a' : 'b';
                if ($rn === 1) {
                    // Perdedores de WB R1 → LB R1 emparejados (paridad i).
                    $entry['next_loser_match_index'] = $base[$L + 1] + intdiv($i, 2);
                    $entry['next_loser_slot'] = $i % 2 === 0 ? 'a' : 'b';
                } else {
                    // Perdedor de WB r → ronda LB 2(r-1), mismo índice, slot b.
                    $k = 2 * ($rn - 1);
                    $entry['next_loser_match_index'] = $base[$L + $k] + $i;
                    $entry['next_loser_slot'] = 'b';
                }
            } elseif ($side === 'final' && $rn === $L) {
                // Final de ganadores: campeón → GF (slot b); perdedor → última LB.
                $entry['next_match_index'] = $base[$gfRound];
                $entry['next_slot'] = 'b';
                $entry['next_loser_match_index'] = $base[$L + $totalLoserRounds];
                $entry['next_loser_slot'] = 'b';
            } elseif ($side === 'losers') {
                $k = $rn - $L;
                if ($k === $totalLoserRounds) {
                    // Campeón de perdedores → GF (slot a).
                    $entry['next_match_index'] = $base[$gfRound];
                    $entry['next_slot'] = 'a';
                } elseif ($k % 2 === 0) {
                    // Consolidación: floor(i/2) con paridad.
                    $entry['next_match_index'] = $base[$rn + 1] + intdiv($i, 2);
                    $entry['next_slot'] = $i % 2 === 0 ? 'a' : 'b';
                } else {
                    // Ronda de caída: mismo índice, el ganador LB entra por slot a.
                    $entry['next_match_index'] = $base[$rn + 1] + $i;
                    $entry['next_slot'] = 'a';
                }
            }

            $entries[$idx] = $entry;
        }

        return $entries;
    }

    /**
     * Distributes participants into balanced groups.
     *
     * @return array{name:string, position:int, participant_ids:int[]}[]
     */
    public static function assignGroups(array $participantIds, int $numGroups): array
    {
        $numGroups = max(2, $numGroups);
        $count = count($participantIds);
        if ($count === 0) {
            return [];
        }

        $groups = [];
        for ($g = 0; $g < $numGroups; $g++) {
            $groups[] = ['name' => 'Grupo ' . chr(65 + $g), 'position' => $g + 1, 'participant_ids' => []];
        }

        foreach (array_values($participantIds) as $i => $id) {
            $groups[$i % $numGroups]['participant_ids'][] = $id;
        }

        return array_values(array_filter($groups, fn($g) => count($g['participant_ids']) > 0));
    }

    /**
     * Round-robin fixtures for a group (single round, circle method).
     * With an odd number of teams one rests per jornada (bye).
     * If `$idaVuelta` is true, each pairing is duplicated with reversed
     * home/away (double round: everyone plays everyone twice).
     *
     * @param array $participantIds ids of tournament_participants
     * @param bool  $idaVuelta      double round (ida y vuelta)
     * @return array{round_number:int, match_number:int, participant_a_id:int|null, participant_b_id:int|null}[]
     *         `match_number` is global (consecutive across jornadas).
     */
    public static function generateRoundRobin(array $participantIds, bool $idaVuelta = false): array
    {
        $ida = self::roundRobinIda($participantIds);
        if (!$idaVuelta) {
            return $ida;
        }

        // Vuelta: mismas jornadas con los cruces invertidos (a↔b), numeradas
        // a continuación de la ida.
        $maxRonda = 0;
        $maxMatch = 0;
        foreach ($ida as $m) {
            $maxRonda = max($maxRonda, (int) $m['round_number']);
            $maxMatch = max($maxMatch, (int) $m['match_number']);
        }
        $out = [];
        $matchNumber = $maxMatch;
        foreach ($ida as $m) {
            $matchNumber += 1;
            $out[] = [
                'round_number' => (int) $m['round_number'] + $maxRonda,
                'match_number' => $matchNumber,
                'participant_a_id' => $m['participant_b_id'],
                'participant_b_id' => $m['participant_a_id'],
            ];
        }
        return array_merge($ida, $out);
    }

    /**
     * Round-robin single round (ida).
     *
     * @param array $participantIds ids of tournament_participants
     * @return array{round_number:int, match_number:int, participant_a_id:int|null, participant_b_id:int|null}[]
     */
    private static function roundRobinIda(array $participantIds): array
    {
        $teams = array_values($participantIds);
        $count = count($teams);
        if ($count < 2) {
            return [];
        }

        // Odd count: add a dummy that rests (never paired with a real team twice).
        if ($count % 2 === 1) {
            $teams[] = null;
            $count++;
        }

        $jornadas = $count - 1;
        $out = [];
        $matchNumber = 0;
        for ($j = 0; $j < $jornadas; $j++) {
            $first = $teams[0];
            for ($i = 0; $i < $count / 2; $i++) {
                $a = $i === 0 ? $first : $teams[$i];
                $b = $teams[$count - 1 - $i];
                if ($a === null || $b === null) {
                    continue; // the resting team
                }
                $out[] = [
                    'round_number' => $j + 1,
                    'match_number' => ++$matchNumber,
                    'participant_a_id' => $a,
                    'participant_b_id' => $b,
                ];
            }
            // Rotate: keep first fixed, shift the rest.
            $teams = [$teams[0], ...array_slice($teams, -1), ...array_slice($teams, 1, -1)];
        }

        return $out;
    }

    /**
     * Number of matches a bracket with n participants will have (n - 1).
     */
    public static function totalMatches(int $n): int
    {
        return max(0, $n - 1);
    }
}