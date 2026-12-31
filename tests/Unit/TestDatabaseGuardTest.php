<?php

declare(strict_types=1);

use Tests\TestCase;

/*
 * Intent (rule 742): the test run must abort before any database work unless the connection is
 * sqlite with an in-memory database. The first group proves the guard's decision, the second proves
 * that booting the TestCase with a real-looking connection really aborts the process (exit code 2).
 */

it('accepts an in-memory sqlite database', function (): void {
    TestCase::assertIsolatedDatabase('sqlite', ':memory:');
    TestCase::assertIsolatedDatabase('sqlite', ':memory:', '');

    expect(true)->toBeTrue();
});

it('rejects non-sqlite drivers', function (string $driver): void {
    expect(fn () => TestCase::assertIsolatedDatabase($driver, 'jp'))
        ->toThrow(RuntimeException::class, 'not sqlite');
})->with(['mysql', 'mariadb', 'pgsql', 'sqlsrv']);

it('rejects a missing driver', function (): void {
    expect(fn () => TestCase::assertIsolatedDatabase(null, ':memory:'))
        ->toThrow(RuntimeException::class);
});

it('rejects sqlite file databases', function (?string $database): void {
    expect(fn () => TestCase::assertIsolatedDatabase('sqlite', $database))
        ->toThrow(RuntimeException::class, 'not :memory:');
})->with([
    'the real project database' => '/var/www/html/database/database.sqlite',
    'a relative file' => 'database/database.sqlite',
    'a temp file' => '/tmp/test.sqlite',
    'empty string' => '',
    'null' => null,
]);

it('rejects a connection configured through a url', function (): void {
    expect(fn () => TestCase::assertIsolatedDatabase('sqlite', ':memory:', 'mysql://root@db/jp'))
        ->toThrow(RuntimeException::class, 'URL');
});

describe('booting the test case', function (): void {
    /**
     * Boot Tests\TestCase in a child process with a controlled database environment and return the
     * exit code and stderr. No test trait is used, so no database work can happen in the child.
     *
     * @param  array<string, string>  $env
     * @return array{int, string}
     */
    function bootTestCaseWith(array $env): array
    {
        $script = <<<'PHP'
            require getenv('JP_BASE').'/vendor/autoload.php';
            $case = new class('guard') extends Tests\TestCase {
                public function boot(): void
                {
                    $this->refreshApplication();
                }
            };
            $case->boot();
            echo 'booted';
            PHP;

        $base = dirname(__DIR__, 2);

        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $base,
            ['JP_BASE' => $base, 'PATH' => (string) getenv('PATH'), 'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32))] + $env,
        );

        expect($process)->not->toBeFalse();

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        return [$exit, $stdout.$stderr];
    }

    it('aborts with exit code 2 for a mysql connection', function (): void {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'jp']);

        expect($exit)->toBe(2)
            ->and($output)->toContain('Refusing to run tests')
            ->and($output)->not->toContain('booted');
    });

    it('aborts with exit code 2 for a sqlite file', function (): void {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/tmp/jp-guard-check.sqlite']);

        expect($exit)->toBe(2)
            ->and($output)->toContain('not :memory:')
            ->and($output)->not->toContain('booted');
    });

    it('boots normally for sqlite in memory', function (): void {
        [$exit, $output] = bootTestCaseWith(['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:']);

        expect($exit)->toBe(0, $output)
            ->and($output)->toContain('booted');
    });
});
