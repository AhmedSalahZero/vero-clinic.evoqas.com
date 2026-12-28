<?php

namespace App\Support;

/**
 * Who pays what, with no database: the price and coverage of a service under a contract, the split of an
 * invoice between the patient and the insurer, and whether two contracts overlap in time.
 *
 * The rules agreed with the finance expert:
 *  - the patient's share of what the contract COVERS is the co-pay % of it, rounded to the whole unit
 *    (half rounds up); the insurer pays the rest;
 *  - what the contract does not cover is paid by the patient in full;
 *  - the amounts are the invoice amounts, VAT included.
 */
final class Coverage
{
    /**
     * The terms of one service under a contract.
     *
     * @param array{price: ?float, covered: bool, needs_approval: bool}|null $line the contract's line for this service, if any
     * @return array{price: float, covered: bool, needs_approval: bool, listed: bool}
     */
    public static function terms(float $standardPrice, ?array $line, bool $unlistedCovered): array
    {
        if ($line === null) {
            return ['price' => $standardPrice, 'covered' => $unlistedCovered, 'needs_approval' => false, 'listed' => false];
        }

        return [
            'price'          => $line['price'] ?? $standardPrice,
            'covered'        => (bool) $line['covered'],
            'needs_approval' => (bool) $line['needs_approval'] && (bool) $line['covered'],   // an uncovered service has nothing to approve
            'listed'         => true,
        ];
    }

    /**
     * Split an invoice.
     *
     * @param float $covered   the part of the invoice the contract covers
     * @param float $uncovered the part it does not cover
     * @return array{patient: float, insurer: float}
     */
    public static function split(float $covered, float $uncovered, float $copayPercent): array
    {
        $patientOfCovered = self::roundWhole($covered * $copayPercent / 100);
        $patientOfCovered = min($patientOfCovered, round($covered, 2));

        return [
            'patient' => round($patientOfCovered + $uncovered, 2),
            'insurer' => round($covered - $patientOfCovered, 2),
        ];
    }

    /** Whole units, halves up: 22.5 → 23, 0.49 → 0. */
    public static function roundWhole(float $amount): float
    {
        return (float) floor($amount + 0.5);
    }

    /** Do two periods overlap? A null end means "no end". Touching on the same day counts as overlapping. */
    public static function periodsOverlap(string $startA, ?string $endA, string $startB, ?string $endB): bool
    {
        $aEndsBeforeBStarts = $endA !== null && $endA < $startB;
        $bEndsBeforeAStarts = $endB !== null && $endB < $startA;

        return ! $aEndsBeforeBStarts && ! $bEndsBeforeAStarts;
    }
}
