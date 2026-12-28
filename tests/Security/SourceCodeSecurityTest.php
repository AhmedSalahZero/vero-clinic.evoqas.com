<?php

namespace Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use Tests\Security\Support\SourceRules;
use Tests\TestCase;

/**
 * Reads the project's own code (no database) and fails when a dangerous pattern appears:
 * system commands, SQL built from typed text, saving everything the browser sends, public file storage,
 * raw HTML in screens, secrets in code, switched-off clinic filters, sign-in without a password.
 *
 * Run:  php artisan test --group=security
 */
#[Group('security')]
class SourceCodeSecurityTest extends TestCase
{
    public function test_the_code_follows_every_security_rule(): void
    {
        $failures = [];

        foreach (SourceRules::all() as $id => $rule) {
            $hits = ($rule['hits'])();
            if ($hits !== []) {
                $failures[] = "[{$id} · {$rule['severity']}] {$rule['why']}\n  HOW TO FIX: {$rule['fix']}\n  WHERE:\n    ".implode("\n    ", array_slice($hits, 0, 12));
            }
        }

        $this->assertSame([], $failures, "\n\n".implode("\n\n", $failures)."\n");
    }

    public function test_the_rule_list_is_not_empty(): void
    {
        // protects against the rule list being emptied by mistake
        $this->assertGreaterThanOrEqual(10, count(SourceRules::all()));
    }
}
