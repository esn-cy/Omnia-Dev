<?php

namespace Drupal\omnia_dev\Service;

use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class TestMatrixRunner
{
    public const string COMPOSER_CACHE_VOLUME = 'omnia-dev-composer-cache';
    public const string IMAGE_REPOSITORY = 'omnia-dev/test-matrix';

    /** @var array<string, string> */
    public const array SUPPORTED_DRUPAL_VERSIONS = [
        '10' => '^10.3',
        '11' => '^11',
    ];

    /** @var list<string> */
    public const array SUPPORTED_PHP_VERSIONS = ['8.3', '8.4', '8.5'];

    /**
     * Supported test matrix matching GitHub Actions.
     * Drupal 10 skips PHP 8.5 because Drupal 10 does not support PHP 8.5.
     *
     * @var list<array{drupal: string, constraint: string, php: string}>
     */
    public const array MATRIX = [
        ['drupal' => '10', 'constraint' => '^10.3', 'php' => '8.3'],
        ['drupal' => '10', 'constraint' => '^10.3', 'php' => '8.4'],
        ['drupal' => '11', 'constraint' => '^11', 'php' => '8.3'],
        ['drupal' => '11', 'constraint' => '^11', 'php' => '8.4'],
        ['drupal' => '11', 'constraint' => '^11', 'php' => '8.5'],
    ];

    private string $dockerContextPath;

    public function __construct(?string $dockerContextPath = null)
    {
        $this->dockerContextPath = $dockerContextPath ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'docker' . DIRECTORY_SEPARATOR . 'test-matrix');
    }

    /**
     * Filters the supported matrix by Drupal major version and PHP version.
     *
     * @return list<array{drupal: string, constraint: string, php: string}>
     */
    public function resolveMatrix(string $drupalFilter = 'all', string $phpFilter = 'all'): array
    {
        $drupalFilter = strtolower(trim($drupalFilter));
        $phpFilter = strtolower(trim($phpFilter));

        $validDrupal = array_merge(['all'], array_map('strval', array_keys(self::SUPPORTED_DRUPAL_VERSIONS)));
        if (!in_array($drupalFilter, $validDrupal, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid --drupal value "%s". Allowed values: %s.',
                $drupalFilter,
                implode(', ', $validDrupal)
            ));
        }

        $validPhp = array_merge(['all'], self::SUPPORTED_PHP_VERSIONS);
        if (!in_array($phpFilter, $validPhp, true)) {
            throw new InvalidArgumentException(sprintf(
                'Invalid --php value "%s". Allowed values: %s.',
                $phpFilter,
                implode(', ', $validPhp)
            ));
        }

        $selected = [];
        foreach (self::MATRIX as $entry) {
            if ($drupalFilter !== 'all' && $entry['drupal'] !== $drupalFilter) {
                continue;
            }
            if ($phpFilter !== 'all' && $entry['php'] !== $phpFilter) {
                continue;
            }
            $selected[] = $entry;
        }

        return $selected;
    }

    /**
     * Returns the Docker image tag for a given PHP version.
     */
    public function getImageTag(string $phpVersion): string
    {
        return self::IMAGE_REPOSITORY . ':php-' . $phpVersion;
    }

    /**
     * Computes a deterministic content hash over the Docker build context files
     * (normalised to LF so macOS, Linux, and Windows produce identical hashes).
     */
    public function getContextHash(): string
    {
        $files = ['Dockerfile', 'entrypoint.sh', 'php.ini'];
        $context = hash_init('sha256');

        foreach ($files as $file) {
            $path = $this->dockerContextPath . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                throw new RuntimeException(sprintf('Docker build context file not found: %s', $path));
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                throw new RuntimeException(sprintf('Failed to read Docker build context file: %s', $path));
            }
            $normalized = str_replace("\r\n", "\n", $contents);
            hash_update($context, $file . "\n" . $normalized . "\n");
        }

        return substr(hash_final($context), 0, 16);
    }

    /**
     * Detects an available, running container runtime (Docker or Podman).
     *
     * @return array{runtime: ?string, error: ?string}
     */
    public function detectRuntime(): array
    {
        $finder = new ExecutableFinder();
        $candidates = ['docker', 'podman'];
        $lastError = null;
        $foundAnyBinary = false;

        foreach ($candidates as $candidate) {
            $binary = $finder->find($candidate);
            if ($binary === null) {
                continue;
            }

            $foundAnyBinary = true;
            $process = new Process([$candidate, 'info']);
            $process->setTimeout(15);
            $process->run();

            if ($process->isSuccessful()) {
                return ['runtime' => $candidate, 'error' => null];
            }

            $stderr = trim($process->getErrorOutput() ?: $process->getOutput());
            $lastError = sprintf('"%s info" failed: %s', $candidate, $stderr !== '' ? $stderr : 'daemon not reachable');
        }

        if (!$foundAnyBinary) {
            return [
                'runtime' => null,
                'error' => 'No supported container runtime found. Please install Docker Desktop, OrbStack, or Podman and ensure it is on your PATH.',
            ];
        }

        return [
            'runtime' => null,
            'error' => 'Container runtime is installed but not running. Please start Docker Desktop, OrbStack, or Podman and try again.'
                . ($lastError ? "\nDetails: " . $lastError : ''),
        ];
    }

    /**
     * Ensures the persistent Composer cache named volume exists.
     */
    public function ensureCacheVolume(string $runtime): bool
    {
        $process = new Process([$runtime, 'volume', 'create', self::COMPOSER_CACHE_VOLUME]);
        $process->setTimeout(30);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * Checks whether the cached image for a PHP version already matches the current build context.
     */
    public function isImageUpToDate(string $runtime, string $phpVersion): bool
    {
        $tag = $this->getImageTag($phpVersion);
        $expectedHash = $this->getContextHash();

        $process = new Process([
            $runtime,
            'image',
            'inspect',
            '--format',
            '{{index .Config.Labels "org.omnia-dev.context-hash"}}',
            $tag,
        ]);
        $process->setTimeout(15);
        $process->run();

        if (!$process->isSuccessful()) {
            return false;
        }

        return trim($process->getOutput()) === $expectedHash;
    }

    /**
     * Ensures the container image for a PHP version exists and is up to date.
     *
     * @return array{built: bool, success: bool, tag: string}
     */
    public function ensureImage(
        string    $runtime,
        string    $phpVersion,
        bool      $rebuild = false,
        ?callable $outputCallback = null
    ): array
    {
        $tag = $this->getImageTag($phpVersion);

        if (!$rebuild && $this->isImageUpToDate($runtime, $phpVersion)) {
            return ['built' => false, 'success' => true, 'tag' => $tag];
        }

        $command = $this->buildImageCommand($runtime, $phpVersion, $rebuild);
        $process = new Process($command);
        $process->setTimeout(null);
        $process->run($outputCallback);

        return [
            'built' => true,
            'success' => $process->isSuccessful(),
            'tag' => $tag,
        ];
    }

    /**
     * Builds the container build command array for a given PHP version.
     *
     * @return list<string>
     */
    public function buildImageCommand(string $runtime, string $phpVersion, bool $rebuild = false): array
    {
        $command = [
            $runtime,
            'build',
            '--build-arg',
            'PHP_VERSION=' . $phpVersion,
            '--build-arg',
            'OMNIA_CONTEXT_HASH=' . $this->getContextHash(),
            '-t',
            $this->getImageTag($phpVersion),
            '-f',
            $this->dockerContextPath . DIRECTORY_SEPARATOR . 'Dockerfile',
        ];

        if ($rebuild) {
            $command[] = '--no-cache';
        }

        $command[] = $this->dockerContextPath;

        return $command;
    }

    /**
     * Builds the container run command array for a single matrix combination.
     *
     * @param array{drupal: string, constraint: string, php: string} $entry
     * @param list<string> $phpunitArgs
     * @return list<string>
     */
    public function buildRunCommand(
        string $runtime,
        string $modulePath,
        array  $entry,
        bool   $coverage = false,
        array  $phpunitArgs = []
    ): array
    {
        $command = [
            $runtime,
            'run',
            '--rm',
        ];

        if ($runtime === 'podman') {
            $command[] = '--security-opt';
            $command[] = 'label=disable';
        }

        $mountPath = $this->normalizeHostMountPath($modulePath);

        $command = array_merge($command, [
            '-v',
            $mountPath . ':/src:ro',
            '-v',
            self::COMPOSER_CACHE_VOLUME . ':/composer-cache',
            '-e',
            'DRUPAL_MAJOR=' . $entry['drupal'],
            '-e',
            'DRUPAL_CONSTRAINT=' . $entry['constraint'],
            '-e',
            'RUN_COVERAGE=' . ($coverage ? '1' : '0'),
            '-e',
            'XDEBUG_MODE=' . ($coverage ? 'coverage' : 'off'),
            $this->getImageTag($entry['php']),
        ]);

        foreach ($phpunitArgs as $arg) {
            $command[] = $arg;
        }

        return $command;
    }

    /**
     * Determines which PHPUnit configuration file will be selected for the module and Drupal version.
     *
     * @param list<string> $phpunitArgs
     */
    public function resolveExpectedPhpunitConfig(string $modulePath, string $drupalMajor, array $phpunitArgs = []): string
    {
        foreach ($phpunitArgs as $index => $arg) {
            if ($arg === '-c' || $arg === '--configuration') {
                return $phpunitArgs[$index + 1] ?? '(custom)';
            }
            if (str_starts_with($arg, '--configuration=')) {
                return substr($arg, strlen('--configuration='));
            }
        }

        $base = rtrim($modulePath, '/\\');
        if ($drupalMajor === '10' && is_file($base . DIRECTORY_SEPARATOR . 'phpunit.d10.xml')) {
            return 'phpunit.d10.xml';
        }
        if (is_file($base . DIRECTORY_SEPARATOR . 'phpunit.xml')) {
            return 'phpunit.xml';
        }
        if (is_file($base . DIRECTORY_SEPARATOR . 'phpunit.xml.dist')) {
            return 'phpunit.xml.dist';
        }

        return '(default)';
    }

    /**
     * Executes a single matrix combination inside an isolated container.
     *
     * @param array{drupal: string, constraint: string, php: string} $entry
     * @param list<string> $phpunitArgs
     * @return array{
     *   drupal: string,
     *   constraint: string,
     *   php: string,
     *   config: string,
     *   passed: bool,
     *   exit_code: int,
     *   duration: float,
     *   note: string
     * }
     */
    public function runCombination(
        string    $runtime,
        string    $modulePath,
        array     $entry,
        bool      $coverage = false,
        array     $phpunitArgs = [],
        ?callable $outputCallback = null
    ): array
    {
        $command = $this->buildRunCommand($runtime, $modulePath, $entry, $coverage, $phpunitArgs);
        $start = microtime(true);

        $process = new Process($command);
        $process->setTimeout(null);
        $process->run($outputCallback);

        $duration = microtime(true) - $start;

        return [
            'drupal' => $entry['drupal'],
            'constraint' => $entry['constraint'],
            'php' => $entry['php'],
            'config' => $this->resolveExpectedPhpunitConfig($modulePath, $entry['drupal'], $phpunitArgs),
            'passed' => $process->isSuccessful(),
            'exit_code' => $process->getExitCode() ?? 1,
            'duration' => $duration,
            'note' => '',
        ];
    }

    /**
     * Normalises host paths for Docker/Podman bind mounts across macOS, Linux, and Windows.
     */
    public function normalizeHostMountPath(string $path): string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return str_replace('\\', '/', $path);
        }

        return $path;
    }
}
