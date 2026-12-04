<?php

declare(strict_types=1);

/**
 * Lightweight standalone test bootstrap for glpi-changeguard.
 */

require_once dirname(__DIR__) . '/setup.php';

final class TestRunner
{
    private int $passed = 0;
    private int $failed = 0;

    public function __construct(private readonly string $suiteName)
    {
    }

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  [PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            fwrite(STDERR, "  [FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n");
        }
    }

    public function summary(): int
    {
        $total = $this->passed + $this->failed;
        echo sprintf("%s: %d/%d passed\n", $this->suiteName, $this->passed, $total);
        return $this->failed === 0 ? 0 : 1;
    }
}

function assertTrue(bool $cond, string $message = 'Expected true'): void
{
    if (!$cond) {
        throw new \RuntimeException($message);
    }
}

function assertFalse(bool $cond, string $message = 'Expected false'): void
{
    if ($cond) {
        throw new \RuntimeException($message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        $msg = $message !== '' ? $message . ' — ' : '';
        throw new \RuntimeException(
            $msg . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function assertContainsString(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        $msg = $message !== '' ? $message . ' — ' : '';
        throw new \RuntimeException($msg . "Expected string to contain '{$needle}'");
    }
}

function assertNotContainsString(string $needle, string $haystack, string $message = ''): void
{
    if (str_contains($haystack, $needle)) {
        $msg = $message !== '' ? $message . ' — ' : '';
        throw new \RuntimeException($msg . "Expected string NOT to contain '{$needle}'");
    }
}
