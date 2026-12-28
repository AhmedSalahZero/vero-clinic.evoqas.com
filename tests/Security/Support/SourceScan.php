<?php

namespace Tests\Security\Support;

/**
 * Reads the project's own files (no database, no framework) so the security tests can look for dangerous patterns.
 * Every method returns a list of "file:line  the line" strings; an empty list means clean.
 */
final class SourceScan
{
    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return list<string> absolute paths */
    public static function files(array $dirs, array $extensions): array
    {
        $found = [];
        foreach ($dirs as $dir) {
            $path = self::root().'/'.$dir;
            if (is_file($path)) {
                $found[] = $path;

                continue;
            }
            if (! is_dir($path)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && in_array(strtolower($file->getExtension()), $extensions, true)) {
                    $found[] = $file->getPathname();
                }
            }
        }
        sort($found);

        return $found;
    }

    public static function relative(string $path): string
    {
        return ltrim(str_replace('\\', '/', str_replace(self::root(), '', $path)), '/');
    }

    /**
     * Lines of the given files that match a regex. Comment-only lines are skipped.
     *
     * @param  list<string>  $files
     * @return list<string>
     */
    public static function grep(array $files, string $regex, ?callable $keep = null): array
    {
        $hits = [];
        foreach ($files as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
                $t = ltrim($line);
                if ($t === '' || str_starts_with($t, '//') || str_starts_with($t, '*') || str_starts_with($t, '/*') || str_starts_with($t, '#')) {
                    continue;
                }
                if (preg_match($regex, $line) !== 1) {
                    continue;
                }
                $rel = self::relative($file);
                if ($keep && ! $keep($rel, $line)) {
                    continue;
                }
                $hits[] = $rel.':'.($i + 1).'  '.trim($line);
            }
        }

        return $hits;
    }

    public static function phpApp(): array
    {
        return self::files(['app', 'routes', 'bootstrap/app.php'], ['php']);
    }
}
