<?php

namespace Tests\Fixtures;

use RuntimeException;

/**
 * Reads the agreed sample data kept next to this file (tests/Fixtures/*.json).
 *   Fixtures::load('menu_by_role')  →  array
 */
final class Fixtures
{
    public static function load(string $name): array
    {
        $path = __DIR__.'/'.$name.'.json';

        if (! is_file($path)) {
            throw new RuntimeException("Fixture [$name] not found at $path");
        }

        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        unset($data['_about']);

        return $data;
    }
}
