<?php

namespace App\Support;

/**
 * The path of a laboratory request or a scan, and who may do what. Written once; the screens, the server and the
 * answer sheet tests/Fixtures/investigation_flow.json all follow it.
 *
 *   Laboratory:  requested → sample → released
 *   Radiology:   requested → scanned → reported
 */
final class InvestigationFlow
{
    public const PATH = [
        'lab' => ['requested', 'sample', 'released'],
        'rad' => ['requested', 'scanned', 'reported'],
    ];

    /** Who may type results, attach files, release or correct: the team that does the work. */
    public const WRITERS = ['owner', 'branch_manager', 'doctor', 'lab_tech'];

    /** Who may take the sample / start the scan: the writers and the nurse. */
    public const STARTERS = ['owner', 'branch_manager', 'doctor', 'lab_tech', 'nurse'];

    /** Who may write the list of tests and their normal ranges. */
    public const TEST_EDITORS = ['owner', 'branch_manager', 'lab_tech'];

    public static function kinds(): array
    {
        return array_keys(self::PATH);
    }

    public static function statuses(string $kind): array
    {
        return self::PATH[$kind] ?? [];
    }

    public static function first(string $kind): string
    {
        return self::PATH[$kind][0];
    }

    /** The middle step: sample taken (lab) / scan done (radiology). */
    public static function middle(string $kind): string
    {
        return self::PATH[$kind][1];
    }

    /** The last step: result released (lab) / report signed (radiology). */
    public static function last(string $kind): string
    {
        return self::PATH[$kind][2];
    }

    /** The status that follows, or null at the end. */
    public static function next(string $kind, string $status): ?string
    {
        $path = self::PATH[$kind] ?? [];
        $i    = array_search($status, $path, true);

        return $i === false ? null : ($path[$i + 1] ?? null);
    }

    public static function isFinished(string $kind, string $status): bool
    {
        return $status === self::last($kind);
    }

    /** Results and files can be changed until the request is finished. */
    public static function isOpen(string $kind, string $status): bool
    {
        return in_array($status, self::PATH[$kind] ?? [], true) && ! self::isFinished($kind, $status);
    }

    /** What the status becomes when someone corrects a finished request: back to the middle step. */
    public static function reopenedStatus(string $kind): string
    {
        return self::middle($kind);
    }

    public static function mayWrite(?string $role): bool
    {
        return in_array($role, self::WRITERS, true);
    }

    public static function mayStart(?string $role): bool
    {
        return in_array($role, self::STARTERS, true);
    }

    public static function mayEditTests(?string $role): bool
    {
        return in_array($role, self::TEST_EDITORS, true);
    }
}
