<?php /** @noinspection PhpUnused */

namespace Drupal\omnia_dev\Command;

use Drupal\omnia_dev\Service\TestMatrixRunner;
use InvalidArgumentException;
use ReflectionProperty;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'test-matrix',
    description: 'Runs PHPUnit across the Drupal 10/11 and PHP version matrix in isolated Docker containers.',
    aliases: ['test:matrix'],
)]
class TestMatrixCommand extends Command
{
    private TestMatrixRunner $runner;

    public function __construct(
        ?TestMatrixRunner $runner = null,
    )
    {
        $this->runner = $runner ?? new TestMatrixRunner();
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'path',
                InputArgument::OPTIONAL,
                'Target Drupal module directory (defaults to current working directory)'
            )
            ->addArgument(
                'phpunit-args',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Pass-through PHPUnit arguments (place after "--", e.g. "-- --filter=MyTest")'
            )
            ->addOption(
                'drupal',
                null,
                InputOption::VALUE_REQUIRED,
                'Drupal major version to test: 10, 11, or all',
                'all'
            )
            ->addOption(
                'php',
                null,
                InputOption::VALUE_REQUIRED,
                'PHP version to test: 8.3, 8.4, 8.5, or all',
                'all'
            )
            ->addOption(
                'coverage',
                null,
                InputOption::VALUE_NONE,
                'Enable Xdebug coverage mode (XDEBUG_MODE=coverage); otherwise passes --no-coverage for speed'
            )
            ->addOption(
                'rebuild',
                null,
                InputOption::VALUE_NONE,
                'Force rebuilding the Docker test images without cache'
            )
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command tests a Drupal module inside isolated Docker containers across
                the supported Drupal 10/11 and PHP 8.3/8.4/8.5 matrix without modifying your host PHP version,
                <comment>composer.json</comment>, <comment>composer.lock</comment>, or <comment>vendor/</comment>.
                
                Examples:
                  <info>omnia-dev test-matrix</info>
                  <info>omnia-dev test-matrix /path/to/module --drupal=11 --php=8.4</info>
                  <info>omnia-dev test-matrix --coverage -- --filter=MyTest</info>
                  <info>omnia-dev test-matrix ../my-module --drupal=10 -- --testsuite=unit</info>
            HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Omnia Dev: Local Drupal & PHP Test-Matrix Runner');

        try {
            [$rawPath, $phpunitArgs] = $this->extractPathAndPhpunitArgs($input);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());
            return Command::INVALID;
        }

        $targetInput = $rawPath ?? (getcwd() ?: '.');
        $modulePath = realpath($targetInput);
        if ($modulePath === false || !is_dir($modulePath)) {
            $io->error(sprintf('Target module directory does not exist: %s', $targetInput));
            return Command::FAILURE;
        }

        if (!is_file($modulePath . DIRECTORY_SEPARATOR . 'composer.json')) {
            $io->error(sprintf('No composer.json found in target directory: %s', $modulePath));
            return Command::FAILURE;
        }

        $drupalFilter = (string)$input->getOption('drupal');
        $phpFilter = (string)$input->getOption('php');
        $coverage = (bool)$input->getOption('coverage');
        $rebuild = (bool)$input->getOption('rebuild');

        try {
            $matrix = $this->runner->resolveMatrix($drupalFilter, $phpFilter);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());
            return Command::INVALID;
        }

        if ($matrix === []) {
            $io->error(sprintf(
                'No supported test combinations match --drupal=%s and --php=%s. Drupal 10 does not support PHP 8.5 (supported PHP versions for Drupal 10: 8.3, 8.4).',
                $drupalFilter,
                $phpFilter
            ));
            return Command::FAILURE;
        }

        if (strtolower(trim($drupalFilter)) === 'all' && trim($phpFilter) === '8.5') {
            $io->note('Skipping Drupal 10 for PHP 8.5 (Drupal 10 does not support PHP 8.5).');
        }

        $runtimeInfo = $this->runner->detectRuntime();
        if ($runtimeInfo['runtime'] === null) {
            $io->error($runtimeInfo['error'] ?? 'Container runtime is not available.');
            return Command::FAILURE;
        }
        $runtime = $runtimeInfo['runtime'];

        $io->definitionList(
            ['Module Path' => $modulePath],
            ['Container Runtime' => $runtime],
            ['Composer Cache Volume' => TestMatrixRunner::COMPOSER_CACHE_VOLUME],
            ['Coverage' => $coverage ? 'Enabled (XDEBUG_MODE=coverage)' : 'Disabled (--no-coverage, XDEBUG_MODE=off)'],
            ['PHPUnit Pass-Through' => $phpunitArgs !== [] ? implode(' ', $phpunitArgs) : '(none)'],
            ['Matrix Combinations' => (string)count($matrix)]
        );

        // 1. Ensure persistent Composer cache volume exists
        if (!$this->runner->ensureCacheVolume($runtime)) {
            $io->error(sprintf('Failed to create or verify container volume "%s".', TestMatrixRunner::COMPOSER_CACHE_VOLUME));
            return Command::FAILURE;
        }

        // 2. Ensure Docker images exist for all unique PHP versions in the selected matrix
        $uniquePhpVersions = array_values(array_unique(array_column($matrix, 'php')));
        $imageStatus = [];

        $io->section('Preparing Test Images');
        foreach ($uniquePhpVersions as $phpVersion) {
            $tag = $this->runner->getImageTag($phpVersion);
            if (!$rebuild && $this->runner->isImageUpToDate($runtime, $phpVersion)) {
                $io->text(sprintf('Using cached image <info>%s</info> (PHP %s)', $tag, $phpVersion));
                $imageStatus[$phpVersion] = true;
                continue;
            }

            $io->text(sprintf('Building image <info>%s</info> (PHP %s)...', $tag, $phpVersion));
            $buildResult = $this->runner->ensureImage(
                $runtime,
                $phpVersion,
                $rebuild,
                static function (string $type, string $buffer) use ($output): void {
                    $output->write($buffer);
                }
            );

            $imageStatus[$phpVersion] = $buildResult['success'];
            if (!$buildResult['success']) {
                $io->error(sprintf('Failed to build Docker image for PHP %s (%s).', $phpVersion, $tag));
            }
        }

        // 3. Run each combination in the matrix
        $results = [];
        $total = count($matrix);
        $index = 0;

        foreach ($matrix as $entry) {
            $index++;
            $expectedConfig = $this->runner->resolveExpectedPhpunitConfig($modulePath, $entry['drupal'], $phpunitArgs);

            $io->section(sprintf(
                '[%d/%d] Drupal %s (%s) | PHP %s | Config: %s',
                $index,
                $total,
                $entry['drupal'],
                $entry['constraint'],
                $entry['php'],
                $expectedConfig
            ));

            if (!($imageStatus[$entry['php']] ?? false)) {
                $io->warning(sprintf('Skipping run because Docker image for PHP %s failed to build.', $entry['php']));
                $results[] = [
                    'drupal' => $entry['drupal'],
                    'constraint' => $entry['constraint'],
                    'php' => $entry['php'],
                    'config' => $expectedConfig,
                    'passed' => false,
                    'exit_code' => 1,
                    'duration' => 0.0,
                    'note' => 'image build failed',
                ];
                continue;
            }

            $result = $this->runner->runCombination(
                $runtime,
                $modulePath,
                $entry,
                $coverage,
                $phpunitArgs,
                static function (string $type, string $buffer) use ($output): void {
                    $output->write($buffer);
                }
            );
            $results[] = $result;
        }

        // 4. Print pass/fail summary table
        $io->section('Test Matrix Summary');

        $rows = [];
        $passedCount = 0;
        $failedCount = 0;

        foreach ($results as $result) {
            if ($result['passed']) {
                $passedCount++;
                $statusCell = '<fg=green;options=bold>PASS</>';
            } else {
                $failedCount++;
                $detail = $result['note'] !== '' ? $result['note'] : sprintf('exit %d', $result['exit_code']);
                $statusCell = sprintf('<fg=red;options=bold>FAIL</> (%s)', $detail);
            }

            $rows[] = [
                'Drupal ' . $result['drupal'],
                $result['constraint'],
                'PHP ' . $result['php'],
                $result['config'],
                $this->formatDuration($result['duration']),
                $statusCell,
            ];
        }

        $io->table(
            ['Drupal', 'Constraint', 'PHP', 'PHPUnit Config', 'Duration', 'Result'],
            $rows
        );

        if ($failedCount > 0) {
            $io->error(sprintf(
                'Test matrix failed: %d passed, %d failed out of %d combination(s).',
                $passedCount,
                $failedCount,
                count($results)
            ));
            return Command::FAILURE;
        }

        $io->success(sprintf(
            'All %d test matrix combination(s) passed!',
            $passedCount
        ));

        return Command::SUCCESS;
    }

    /**
     * Accurately separates the optional target module path from pass-through PHPUnit arguments
     * placed after "--", even when the module path is omitted (e.g. `test-matrix -- --filter=MyTest`).
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public function extractPathAndPhpunitArgs(InputInterface $input): array
    {
        $pathArg = $input->getArgument('path');
        /** @var list<string> $extraArgs */
        $extraArgs = $input->getArgument('phpunit-args') ?? [];

        $allParsedArgs = $pathArg !== null
            ? array_merge([(string)$pathArg], $extraArgs)
            : $extraArgs;

        $rawTokens = $this->getRawArgvTokens($input);
        if ($rawTokens !== null) {
            $dashIndex = array_search('--', $rawTokens, true);
            if ($dashIndex !== false) {
                $phpunitArgs = array_values(array_slice($rawTokens, $dashIndex + 1));
                $preDashCount = max(0, count($allParsedArgs) - count($phpunitArgs));
                $preDashArgs = array_slice($allParsedArgs, 0, $preDashCount);

                if (count($preDashArgs) > 1) {
                    throw new InvalidArgumentException(sprintf(
                        'Unexpected extra positional argument(s) before "--": %s. Pass PHPUnit arguments after "--".',
                        implode(', ', array_slice($preDashArgs, 1))
                    ));
                }

                return [$preDashArgs[0] ?? null, $phpunitArgs];
            }
        }

        return [$pathArg !== null ? (string)$pathArg : null, array_values($extraArgs)];
    }

    /**
     * Returns raw CLI tokens from ArgvInput across Symfony Console 6 and 7.
     *
     * @return list<string>|null
     */
    private function getRawArgvTokens(InputInterface $input): ?array
    {
        if (!$input instanceof ArgvInput) {
            return null;
        }

        if (method_exists($input, 'getRawTokens')) {
            /** @var list<string> $tokens */
            $tokens = $input->getRawTokens(true);
            return $tokens;
        }

        $prop = new ReflectionProperty(ArgvInput::class, 'tokens');
        /** @var list<string> $tokens */
        $tokens = $prop->getValue($input);

        return $tokens;
    }

    /**
     * Formats elapsed seconds into a concise human-readable duration.
     */
    private function formatDuration(float $seconds): string
    {
        if ($seconds < 60.0) {
            return sprintf('%.1fs', $seconds);
        }

        $minutes = (int)floor($seconds / 60);
        $remaining = $seconds - ($minutes * 60);

        return sprintf('%dm %.1fs', $minutes, $remaining);
    }
}
