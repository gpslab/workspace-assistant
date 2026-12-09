<?php

declare(strict_types=1);

namespace GpsLab\WorkspaceAssistant\Coder;

/** Repository-provided check commands; no shell is involved. */
final class CheckContract
{
    /**
     * The execution engine cannot replace the gates it is graded by. The contract comes from the
     * immutable base commit and the checkout must still carry exactly the same check-script definitions.
     *
     * @param array<string, mixed> $jobDiagnostics
     * @param \Closure():void|null $onTick
     *
     * @return array{targeted:list<list<string>>, full:list<list<string>>, composer:string}
     */
    public static function forRepository(string $repository, array $jobDiagnostics, ?\Closure $onTick = null): array
    {
        $baseHead = $jobDiagnostics['base_head'] ?? null;
        if (!is_string($baseHead) || $baseHead === '') {
            throw new \RuntimeException('The coder check contract requires a base head.');
        }
        $result = Process::run(
            ['git', 'show', $baseHead.':composer.json'],
            $repository,
            30,
            ExecutionEnvironment::sanitize(),
            $onTick,
        );
        if ($result['exit'] !== 0) {
            throw new \RuntimeException('The base commit has no readable composer.json check contract.');
        }
        $composer = self::definitions($result['stdout']);
        $current = file_get_contents($repository.'/composer.json');
        if (!is_string($current) || self::definitions($current) !== $composer) {
            throw new \RuntimeException('A coder job cannot change the Composer check definitions.');
        }
        $targeted = $jobDiagnostics['targeted_checks'] ?? [['composer', 'cs:check']];
        if (!is_array($targeted) || !array_is_list($targeted) || $targeted === []) {
            throw new \RuntimeException('targeted_checks must be a non-empty list of argv arrays.');
        }

        return [
            'targeted' => self::targetedCommands($targeted),
            'full' => [['composer', 'cs:check'], ['composer', 'stan'], ['composer', 'test']],
            'composer' => $composer,
        ];
    }

    /** Pin only the executable gates, leaving dependencies and unrelated Composer metadata editable. */
    public static function definitions(string $composer): string
    {
        /** @var array{scripts?:array<string, mixed>}|null $data */
        $data = json_decode($composer, true);
        $scripts = is_array($data) && is_array($data['scripts'] ?? null) ? $data['scripts'] : [];
        $definitions = [];
        foreach (['cs:check', 'stan', 'test'] as $required) {
            if (!array_key_exists($required, $scripts)) {
                throw new \RuntimeException("The target repository check contract lacks composer {$required}.");
            }
            $definitions[$required] = $scripts[$required];
        }

        return json_encode($definitions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Job diagnostics cannot introduce arbitrary worker commands. Test-specific targeting remains
     * available through PHPUnit filter options passed to the fixed Composer test script.
     *
     * @param list<mixed> $commands
     *
     * @return list<list<string>>
     */
    public static function targetedCommands(array $commands): array
    {
        if ($commands === []) {
            throw new \RuntimeException('At least one targeted implementation check is required.');
        }
        $result = [];
        foreach ($commands as $command) {
            if (!is_array($command) || count($command) < 2 || ($command[0] ?? null) !== 'composer') {
                throw new \RuntimeException('A targeted check must invoke a fixed Composer script.');
            }
            $script = $command[1] ?? null;
            $arguments = array_slice($command, 2);
            if ($script === 'cs:check' || $script === 'stan') {
                if ($arguments !== []) {
                    throw new \RuntimeException('A targeted '.$script.' accepts no arguments.');
                }
            } elseif ($script === 'test') {
                // Idempotent: the check broker re-validates commands already transformed here, which
                // carry the inserted leading `--`. Strip it before validating and re-insert it below,
                // so the second pass accepts the transformed form.
                if (($arguments[0] ?? null) === '--') {
                    $arguments = array_slice($arguments, 1);
                }
                foreach ($arguments as $argument) {
                    if (!is_string($argument) || preg_match('/^--(?:filter|testsuite)(?:=.+)?$/', $argument) !== 1) {
                        throw new \RuntimeException('A targeted composer test accepts only --filter or --testsuite options.');
                    }
                }
                if ($arguments !== []) {
                    $command = [$command[0], $command[1], '--', ...$arguments];
                }
            } else {
                throw new \RuntimeException('A targeted check must invoke composer cs:check, stan, or test with optional test filters.');
            }
            $result[] = array_values($command);
        }

        return $result;
    }

    /**
     * The worker's final check set, scoped to the diff: nothing for a docs-only diff (no non-doc
     * file changed), otherwise `cs:check` + `stan` plus a diff-scoped `composer test` (skipped when
     * no changed file maps to an existing test). The full matrix stays in CI.
     *
     * @param list<string> $changedFiles
     *
     * @return list<list<string>>
     */
    public static function scopedFull(array $changedFiles, string $worktree): array
    {
        $hasCode = false;
        $phpFiles = [];
        foreach ($changedFiles as $file) {
            if (!self::isDocsFile($file)) {
                $hasCode = true;
            }
            if (str_ends_with($file, '.php')) {
                $phpFiles[] = $file;
            }
        }
        if (!$hasCode) {
            return [];
        }
        $commands = [['composer', 'cs:check'], ['composer', 'stan']];
        $filter = self::testFilter($phpFiles, $worktree);
        if ($filter !== null) {
            $commands[] = ['composer', 'test', '--', '--filter='.$filter];
        }

        return $commands;
    }

    /**
     * Whether a full-check record is the diff-scoped ``composer test`` — the only advisory check.
     * Applied only to the full-set records at the worker call site, never as a global argv predicate:
     * a targeted ``composer test`` shares the same argv form and must stay blocking, so the worker
     * separates the full check's test record from its ``cs:check``/``stan`` records before gating.
     *
     * @param array{argv:list<string>, exit:int, seconds:float, timed_out:bool} $record
     */
    public static function isFullTestRecord(array $record): bool
    {
        return ($record['argv'][0] ?? null) === 'composer' && ($record['argv'][1] ?? null) === 'test';
    }

    private static function isDocsFile(string $file): bool
    {
        return in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), ['md', 'txt', 'rst', 'adoc', 'markdown'], true);
    }

    /**
     * The PHPUnit `--filter` for the tests that cover the changed files, or null when none maps.
     *
     * @param list<string> $changedPhpFiles
     */
    private static function testFilter(array $changedPhpFiles, string $worktree): ?string
    {
        $names = [];
        foreach ($changedPhpFiles as $file) {
            $base = basename($file, '.php');
            if (str_starts_with($file, 'tests/') && str_ends_with($file, 'Test.php')) {
                $names[] = $base;
            } elseif (str_starts_with($file, 'src/') && is_file($worktree.'/'.self::testPath($file))) {
                $names[] = $base.'Test';
            }
        }
        $names = array_values(array_unique($names));
        if ($names === []) {
            return null;
        }

        return implode('|', array_map(static fn (string $name): string => preg_quote($name, '~'), $names));
    }

    /** The mirrored test path of a source file: src/Coder/Process.php -> tests/Coder/ProcessTest.php. */
    private static function testPath(string $file): string
    {
        return 'tests/'.substr($file, 4, -4).'Test.php';
    }
}
