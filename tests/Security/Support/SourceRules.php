<?php

namespace Tests\Security\Support;

/**
 * The rules the code must keep following. Each rule returns the offending lines ([] = clean).
 * The ids work like the ones in the previous app's suite: a red test starts with the id, says WHERE and HOW TO FIX.
 */
final class SourceRules
{
    /** @return array<string, array{severity:string, why:string, fix:string, hits:callable():list<string>}> */
    public static function all(): array
    {
        $php = SourceScan::phpApp();

        return [
            'SEC-CMD' => [
                'severity' => 'CRITICAL',
                'why' => 'Running a system command from the web app lets an attacker run their own commands on the server.',
                'fix' => 'Remove the call, or use a Laravel/PHP feature that does the same job without a shell.',
                'hits' => fn () => SourceScan::grep($php, '/(^|[^>:\w$])(shell_exec|exec|system|passthru|proc_open|popen|eval|unserialize)\s*\(/'),
            ],
            'SEC-SQL' => [
                'severity' => 'CRITICAL',
                'why' => 'Database text built from something the user typed (SQL injection) can read or destroy every clinic\'s data.',
                'fix' => 'Pass the typed value as a ? placeholder (binding), never inside the SQL text.',
                'hits' => fn () => SourceScan::grep($php, '/(whereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw|DB::raw|DB::statement|DB::select|DB::unprepared)\s*\(.*(\$request|request\(|\$_(GET|POST|REQUEST)|->input\(|->query\()/'),
            ],
            'SEC-SQL-UNPREPARED' => [
                'severity' => 'CRITICAL',
                'why' => 'DB::unprepared sends text to the database with no protection at all.',
                'fix' => 'Use a normal query with bindings.',
                'hits' => fn () => SourceScan::grep($php, '/DB::unprepared\s*\(/'),
            ],
            'SEC-MASS' => [
                'severity' => 'HIGH',
                'why' => 'Saving everything the browser sends lets a user set fields they must never touch (role, clinic, price).',
                'fix' => 'Save only validated fields: $request->validated() or Arr::only(...).',
                'hits' => fn () => SourceScan::grep($php, '/\b(create|update|fill|forceFill|insert|upsert|firstOrCreate|updateOrCreate)\s*\(\s*\$request->(all|input)\(\s*\)/')
                    + SourceScan::grep(SourceScan::files(['app/Models'], ['php']), '/\$guarded\s*=\s*\[\s*\]/'),
            ],
            'SEC-DEBUG' => [
                'severity' => 'MEDIUM',
                'why' => 'dd(), dump() and similar calls left in the code print internal data on a live page.',
                'fix' => 'Delete the call.',
                'hits' => fn () => SourceScan::grep($php, '/(^|[^>:\w$])(dd|dump|var_dump|print_r|ray|phpinfo)\s*\(/'),
            ],
            'SEC-UPLOAD-DISK' => [
                'severity' => 'HIGH',
                'why' => 'A file saved on the public disk can be opened by anyone who guesses its address. Medical files must stay private.',
                'fix' => "Store with the second argument 'local' (the private disk).",
                'hits' => fn () => SourceScan::grep($php, '/->(store|storeAs|storePublicly|storePubliclyAs)\s*\(/', fn ($f, $l) => ! str_contains($l, "'local'"))
                    + SourceScan::grep($php, "/disk\\(\\s*'public'\\s*\\)/"),
            ],
            'SEC-UPLOAD-CONTENT' => [
                'severity' => 'MEDIUM',
                'why' => "`mimes:` alone accepts a program or web page that is merely NAMED .pdf. The content must be checked too.",
                'fix' => 'Add \\App\\Support\\UploadRules::pdfImages() (or ::documents()) next to the mimes rule.',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['app/Http'], ['php']), "/'mimes:/", fn ($f, $l) => ! str_contains($l, 'UploadRules::')),
            ],
            'SEC-ENV' => [
                'severity' => 'MEDIUM',
                'why' => 'env() outside the config folder returns nothing once the settings are cached on the live server, which breaks features silently.',
                'fix' => 'Read the value from config(...) and set it in a config file.',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['app', 'routes'], ['php']), '/(^|[^>:\w$])env\s*\(/', fn ($f, $l) => ! str_contains($f, 'Console/Commands/DiagnoseMail.php')),
            ],
            'SEC-SECRET' => [
                'severity' => 'CRITICAL',
                'why' => 'A real key or password written in the code is visible to everyone who can read the code.',
                'fix' => 'Remove it, change the key at its provider, and keep it in .env (which is never shared).',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['app', 'routes', 'config', 'database', 'resources/js', 'resources/views'], ['php', 'js', 'vue']), '/(-----BEGIN [A-Z ]*PRIVATE KEY-----|AKIA[0-9A-Z]{16}|sk_live_[0-9A-Za-z]{10,}|ghp_[0-9A-Za-z]{30,}|xox[baprs]-[0-9A-Za-z-]{10,})/'),
            ],
            'SEC-XSS-VUE' => [
                'severity' => 'HIGH',
                'why' => 'v-html / innerHTML show text as live HTML. A script typed by one user would run in every colleague\'s browser.',
                'fix' => 'Show the value with {{ }} (which is always safe). If HTML is really needed, clean it first and add the file to the reviewed list in this test.',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['resources/js'], ['vue', 'js']), '/(v-html|innerHTML|outerHTML|insertAdjacentHTML|document\.write)/', fn ($f, $l) => ! str_ends_with($f, 'Components/Icon.vue')),
            ],
            'SEC-XSS-BLADE' => [
                'severity' => 'HIGH',
                'why' => '{!! !!} prints raw HTML. Only the fixed email style map is allowed to.',
                'fix' => 'Use {{ }}.',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['resources/views'], ['php']), '/\{!!\s*[$(\w]/', fn ($f, $l) => ! preg_match('/\{!!\s*\$s\[/', $l)),
            ],
            'SEC-TENANT-BYPASS' => [
                'severity' => 'HIGH',
                'why' => 'withoutGlobalScopes() in a controller switches off the "only my clinic" filter. Each use must be reviewed.',
                'fix' => 'Prefer the normal scoped query. If the bypass is really needed, it must filter by company_id, and the number below may be raised only after review.',
                'hits' => function () {
                    $hits = SourceScan::grep(SourceScan::files(['app/Http'], ['php']), '/withoutGlobalScopes\s*\(/');

                    // reviewed on 22 Nov 2026: 11 uses, each filters by the clinic or is the platform owner's own view
                    return count($hits) > 11 ? $hits : [];
                },
            ],
            'SEC-LOGIN-CALLS' => [
                'severity' => 'HIGH',
                'why' => 'Code that signs a person in without a password is the most sensitive code there is.',
                'fix' => 'Only the e-mail-code check and the reset-password step may do it. Review any new use carefully, then add it to the reviewed list.',
                'hits' => fn () => SourceScan::grep(SourceScan::files(['app'], ['php']), '/(Auth::login|Auth::loginUsingId|->loginUsingId|guard\([^)]*\)->login)\s*\(/',
                    fn ($f, $l) => ! str_ends_with($f, 'Auth/VerifyEmailCodeController.php') && ! str_ends_with($f, 'Auth/NewPasswordController.php')),
            ],
        ];
    }
}
