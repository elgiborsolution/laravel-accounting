<?php

namespace ESolution\LaravelAccounting\Tests\Feature;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Release review M1 (decision 3: Indonesian by default): every message a user or API client reads comes from
 * lang/{id,en} (Trans::get / __()), never a string literal in src/. Static scan; developer-only exceptions
 * (programming errors that never reach an end user) are allow-listed by class.
 */
class NoHardCodedMessagesTest extends TestCase
{
    /** Exceptions that signal a programming or deployment error to the developer, not a user-facing condition. */
    private const DEVELOPER_ONLY = ['LogicException', 'InvalidArgumentException', 'LegacyConfigException'];

    private const PATTERNS = [
        'throw with literal message' => '/throw\s+new\s+\\\\?([\w\\\\]+)\(\s*([\'"])/',
        'exception default literal message' => '/function\s+__construct\(\s*(?:\?)?string\s+\$message\s*=\s*[\'"]/',
        'validation literal message' => '/withMessages\(\s*\[[^\]]*=>\s*\[\s*[\'"]/',
        'error bag literal message' => '/\$errors\[[^\]]*\](?:\[[^\]]*\])*\[\]\s*=\s*[\'"]/',
    ];

    public function test_no_user_facing_message_literals_in_src(): void
    {
        $offenders = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src'));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            foreach (self::PATTERNS as $what => $pattern) {
                preg_match_all($pattern, $code, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $class = isset($match[1]) && $what === 'throw with literal message' ? basename(str_replace('\\', '/', $match[1][0])) : null;
                    if ($class !== null && in_array($class, self::DEVELOPER_ONLY, true)) {
                        continue;
                    }
                    $line = substr_count(substr($code, 0, $match[0][1]), "\n") + 1;
                    $offenders[] = str_replace(dirname(__DIR__, 2).'/', '', $file->getPathname()).":{$line} ({$what})";
                }
            }
        }

        sort($offenders);
        $this->assertSame([], $offenders, "Route these messages through lang/{id,en} (Trans::get):\n".implode("\n", $offenders));
    }
}
