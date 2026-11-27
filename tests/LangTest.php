<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use PHPUnit\Framework\TestCase;

/** Every language file has the same keys and the same placeholders as English. */
final class LangTest extends TestCase
{
    public function test_every_language_matches_english(): void
    {
        $dir = dirname(__DIR__) . '/resources/lang/';
        $en = self::flat(require $dir . 'en.php');
        $files = glob($dir . '*.php') ?: [];
        self::assertGreaterThanOrEqual(9, count($files));
        foreach ($files as $file) {
            $lang = basename($file, '.php');
            $lines = self::flat(require $file);
            self::assertSame([], array_values(array_diff(array_keys($en), array_keys($lines))), $lang . ': missing keys');
            self::assertSame([], array_values(array_diff(array_keys($lines), array_keys($en))), $lang . ': extra keys');
            foreach ($en as $key => $text) {
                self::assertNotSame('', trim((string) $lines[$key]), $lang . ': empty ' . $key);
                self::assertSame(self::placeholders($text), self::placeholders((string) $lines[$key]), $lang . ': placeholders of ' . $key);
            }
        }
    }

    /** @return list<string> */
    private static function placeholders(string $text): array
    {
        preg_match_all('/:[a-z_]+|\{[a-z_.]+\}/', $text, $m);
        $found = array_values(array_unique($m[0]));
        sort($found);

        return $found;
    }

    /** @return array<string, string> */
    private static function flat(array $lines, string $prefix = ''): array
    {
        $out = [];
        foreach ($lines as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += self::flat($value, $path);
            } else {
                $out[$path] = (string) $value;
            }
        }

        return $out;
    }
}
