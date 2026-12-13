<?php /** @noinspection PhpUnused */

namespace Drupal\omnia_dev\Command\Cli;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

#[AsCommand(
    name: 'cli:install',
    description: 'Installs the omnia-dev CLI binary onto your PATH (symlink on Unix, shim on Windows).',
)]
class InstallCommand extends Command
{
    private const string SHIM_MARKER = 'Managed by omnia-dev cli:install';

    protected function configure(): void
    {
        $this
            ->addOption(
                'dir',
                'd',
                InputOption::VALUE_REQUIRED,
                'Target bin directory for the link/shim (defaults to a writable PATH bin directory or ~/.local/bin)'
            )
            ->addOption(
                'name',
                null,
                InputOption::VALUE_REQUIRED,
                'Executable name to create in the target bin directory',
                'omnia-dev'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Replace an existing symlink, shim, or file at the target path'
            )
            ->addOption(
                'uninstall',
                'u',
                InputOption::VALUE_NONE,
                'Remove the installed global symlink or shim instead of creating it'
            )
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command permanently exposes this <comment>omnia-dev</comment>
                binary inside a directory on your <comment>PATH</comment>, allowing you to run <info>omnia-dev</info>
                from any directory.

                On macOS and Linux, it creates a symlink (e.g. in <comment>~/.local/bin</comment> or
                <comment>/usr/local/bin</comment>). On Windows, it creates a <comment>.bat</comment> shim (and a
                companion POSIX shim for Git Bash) without requiring symlink privileges.

                Alternatively, you can install Omnia Dev globally via Composer:
                  <info>composer global require esn-cy/omnia-dev</info>

                Examples:
                  <info>./bin/omnia-dev cli:install</info>
                  <info>php bin/omnia-dev cli:install</info>
                  <info>./bin/omnia-dev cli:install --dir=/usr/local/bin --force</info>
                  <info>omnia-dev cli:install --uninstall</info>
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Omnia Dev: Global CLI Install');

        $binaryPath = realpath(dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'omnia-dev');
        if ($binaryPath === false || !is_file($binaryPath)) {
            $io->error('Could not locate bin/omnia-dev binary.');
            return Command::FAILURE;
        }

        $binName = trim((string)$input->getOption('name'));
        if ($binName === '' || str_contains($binName, '/') || str_contains($binName, '\\')) {
            $io->error('Invalid executable name: ' . $binName);
            return Command::FAILURE;
        }

        $targetDir = $this->resolveTargetDir($input->getOption('dir'));

        if ($this->isWindows()) {
            return $this->executeWindows($input, $io, $binaryPath, $targetDir, $binName);
        }

        return $this->executeUnix($input, $io, $binaryPath, $targetDir, $binName);
    }

    private function executeUnix(
        InputInterface $input,
        SymfonyStyle   $io,
        string         $binaryPath,
        string         $targetDir,
        string         $binName
    ): int
    {
        $linkPath = rtrim($targetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binName;

        if ($input->getOption('uninstall')) {
            if (!is_link($linkPath) && !file_exists($linkPath)) {
                $io->warning(sprintf('No link found at %s.', $linkPath));
                return Command::SUCCESS;
            }

            if (!is_link($linkPath)) {
                $io->error(sprintf('Refusing to remove "%s" because it is not a symlink.', $linkPath));
                return Command::FAILURE;
            }

            if (!@unlink($linkPath)) {
                $io->error(sprintf('Failed to remove symlink "%s". Check directory permissions.', $linkPath));
                return Command::FAILURE;
            }

            $io->success(sprintf('Removed global symlink: %s', $linkPath));
            return Command::SUCCESS;
        }

        if (!$this->ensureWritableDir($io, $targetDir)) {
            return Command::FAILURE;
        }

        // Ensure bin/omnia-dev is executable
        @chmod($binaryPath, 0755);

        if (is_link($linkPath) || file_exists($linkPath)) {
            $existingTarget = is_link($linkPath) ? readlink($linkPath) : null;
            if ($existingTarget === $binaryPath) {
                $io->success(sprintf('"%s" is already linked to %s.', $linkPath, $binaryPath));
                $this->warnIfNotInPath($io, $targetDir);
                return Command::SUCCESS;
            }

            if (!$input->getOption('force')) {
                $io->error(sprintf(
                    'Target "%s" already exists%s. Re-run with --force to replace it.',
                    $linkPath,
                    $existingTarget ? sprintf(' (points to %s)', $existingTarget) : ''
                ));
                return Command::FAILURE;
            }

            if (!@unlink($linkPath)) {
                $io->error(sprintf('Failed to remove existing file at "%s".', $linkPath));
                return Command::FAILURE;
            }
        }

        if (!@symlink($binaryPath, $linkPath)) {
            $io->error(sprintf('Failed to create symlink "%s" -> "%s".', $linkPath, $binaryPath));
            return Command::FAILURE;
        }

        $io->success(sprintf('Linked %s -> %s', $linkPath, $binaryPath));
        $this->warnIfNotInPath($io, $targetDir);

        $io->definitionList(
            ['Symlink' => $linkPath],
            ['Target' => $binaryPath],
            ['Usage' => sprintf('%s project:scaffold', $binName)],
        );

        return Command::SUCCESS;
    }

    private function executeWindows(
        InputInterface $input,
        SymfonyStyle   $io,
        string         $binaryPath,
        string         $targetDir,
        string         $binName
    ): int
    {
        $baseName = preg_replace('/\.(bat|cmd)$/i', '', $binName) ?? $binName;
        if ($baseName === '') {
            $io->error('Invalid executable name: ' . $binName);
            return Command::FAILURE;
        }
        $batName = preg_match('/\.(bat|cmd)$/i', $binName) === 1 ? $binName : $baseName . '.bat';

        $normalizedDir = rtrim($targetDir, '/\\');
        $batPath = $normalizedDir . DIRECTORY_SEPARATOR . $batName;
        $posixShimPath = $normalizedDir . DIRECTORY_SEPARATOR . $baseName;

        if ($input->getOption('uninstall')) {
            $batExists = is_link($batPath) || file_exists($batPath);
            $posixExists = is_link($posixShimPath) || file_exists($posixShimPath);

            if (!$batExists && !$posixExists) {
                $io->warning(sprintf('No shim found at %s.', $batPath));
                return Command::SUCCESS;
            }

            $removed = [];
            foreach ([$batPath, $posixShimPath] as $path) {
                if (!is_link($path) && !file_exists($path)) {
                    continue;
                }

                if (!is_link($path) && !$this->isManagedShim($path)) {
                    $io->error(sprintf(
                        'Refusing to remove "%s" because it was not created by omnia-dev cli:install.',
                        $path
                    ));
                    return Command::FAILURE;
                }

                if (!@unlink($path)) {
                    $io->error(sprintf('Failed to remove shim "%s". Check directory permissions.', $path));
                    return Command::FAILURE;
                }

                $removed[] = $path;
            }

            $io->success(sprintf('Removed global shim(s): %s', implode(', ', $removed)));
            return Command::SUCCESS;
        }

        if (!$this->ensureWritableDir($io, $normalizedDir)) {
            return Command::FAILURE;
        }

        $batExists = is_link($batPath) || file_exists($batPath);
        if ($batExists) {
            $existingTarget = $this->extractManagedTarget($batPath);
            if ($existingTarget !== null && $this->pathsEqual($existingTarget, $binaryPath)) {
                // Ensure the companion POSIX shim is also present for Git Bash users.
                if (!file_exists($posixShimPath) && !is_link($posixShimPath)) {
                    @file_put_contents($posixShimPath, $this->buildPosixShimContent($binaryPath));
                }

                $io->success(sprintf('"%s" is already linked to %s.', $batPath, $binaryPath));
                $this->warnIfNotInPath($io, $normalizedDir);
                return Command::SUCCESS;
            }

            if (!$input->getOption('force')) {
                $io->error(sprintf(
                    'Target "%s" already exists%s. Re-run with --force to replace it.',
                    $batPath,
                    $existingTarget ? sprintf(' (points to %s)', $existingTarget) : ''
                ));
                return Command::FAILURE;
            }
        }

        if ((is_link($posixShimPath) || file_exists($posixShimPath)) && !$this->isManagedShim($posixShimPath) && !$input->getOption('force')) {
            $io->error(sprintf(
                'Target "%s" already exists. Re-run with --force to replace it.',
                $posixShimPath
            ));
            return Command::FAILURE;
        }

        if (is_link($batPath)) {
            @unlink($batPath);
        }

        if (@file_put_contents($batPath, $this->buildWindowsBatContent($binaryPath)) === false) {
            $io->error(sprintf('Failed to write Windows shim "%s".', $batPath));
            return Command::FAILURE;
        }

        // Write companion POSIX shim so Git Bash / MSYS2 users can also run `omnia-dev` directly.
        if (is_link($posixShimPath)) {
            @unlink($posixShimPath);
        }
        $posixCreated = @file_put_contents($posixShimPath, $this->buildPosixShimContent($binaryPath)) !== false;
        if ($posixCreated) {
            @chmod($posixShimPath, 0755);
        }

        $io->success(sprintf('Created Windows shim %s -> %s', $batPath, $binaryPath));
        $this->warnIfNotInPath($io, $normalizedDir);

        $rows = [
            ['Windows shim' => $batPath],
            ['Target' => $binaryPath],
            ['Usage' => sprintf('%s project:scaffold', $baseName)],
        ];
        if ($posixCreated) {
            $rows[] = ['Git Bash shim' => $posixShimPath];
        }
        $io->definitionList(...$rows);

        return Command::SUCCESS;
    }

    private function ensureWritableDir(SymfonyStyle $io, string $targetDir): bool
    {
        $fs = new Filesystem();
        if (!is_dir($targetDir)) {
            try {
                $fs->mkdir($targetDir, 0755);
            } catch (Throwable $e) {
                $io->error(sprintf('Could not create target directory "%s": %s', $targetDir, $e->getMessage()));
                return false;
            }
        }

        if (!is_writable($targetDir)) {
            $io->error(sprintf(
                'Target directory "%s" is not writable. Try passing --dir=~/.local/bin or running with appropriate permissions.',
                $targetDir
            ));
            return false;
        }

        return true;
    }

    private function buildWindowsBatContent(string $binaryPath): string
    {
        $escapedPath = str_replace('%', '%%', $binaryPath);

        return "@ECHO OFF\r\n"
            . 'REM ' . self::SHIM_MARKER . "\r\n"
            . "setlocal DISABLEDELAYEDEXPANSION\r\n"
            . 'SET "BIN_TARGET=' . $escapedPath . "\"\r\n"
            . "php \"%BIN_TARGET%\" %*\r\n";
    }

    private function buildPosixShimContent(string $binaryPath): string
    {
        $forwardPath = str_replace('\\', '/', $binaryPath);
        $escapedPath = str_replace("'", "'\\''", $forwardPath);

        return "#!/usr/bin/env sh\n"
            . '# ' . self::SHIM_MARKER . "\n"
            . "exec php '" . $escapedPath . "' \"\$@\"\n";
    }

    private function isManagedShim(string $path): bool
    {
        if (!is_file($path) || is_link($path)) {
            return false;
        }

        $contents = @file_get_contents($path);
        return is_string($contents) && str_contains($contents, self::SHIM_MARKER);
    }

    private function extractManagedTarget(string $path): ?string
    {
        if (!$this->isManagedShim($path)) {
            return null;
        }

        $contents = @file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }

        if (preg_match('/^SET "BIN_TARGET=(.+)"\r?$/m', $contents, $matches) === 1) {
            return str_replace('%%', '%', $matches[1]);
        }

        return null;
    }

    private function resolveTargetDir(mixed $dirOption): string
    {
        $home = $this->resolveHomeDir();

        if (is_string($dirOption) && trim($dirOption) !== '') {
            $dir = trim($dirOption);
            if ($home !== '' && ($dir === '~' || str_starts_with($dir, '~/') || str_starts_with($dir, '~\\'))) {
                $dir = rtrim($home, '/\\') . substr($dir, 1);
            }
            return rtrim($dir, '/\\');
        }

        $pathEntries = $this->getNormalizedPathEntries();
        $candidates = [];

        if ($this->isWindows()) {
            $appData = getenv('APPDATA') ?: ($_SERVER['APPDATA'] ?? '');
            if ($appData !== '') {
                $candidates[] = rtrim($appData, '/\\') . DIRECTORY_SEPARATOR . 'Composer' . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'bin';
            }
            if ($home !== '') {
                $candidates[] = rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.local' . DIRECTORY_SEPARATOR . 'bin';
            }
            $localAppData = getenv('LOCALAPPDATA') ?: ($_SERVER['LOCALAPPDATA'] ?? '');
            if ($localAppData !== '') {
                $candidates[] = rtrim($localAppData, '/\\') . DIRECTORY_SEPARATOR . 'omnia-dev' . DIRECTORY_SEPARATOR . 'bin';
            }
        } else {
            if ($home !== '') {
                $candidates[] = rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.local' . DIRECTORY_SEPARATOR . 'bin';
            }
            $candidates[] = '/usr/local/bin';
            $candidates[] = '/opt/homebrew/bin';
        }

        // Prefer a candidate that is already in PATH and writable (or creatable under the user's home/profile).
        foreach ($candidates as $candidate) {
            if (in_array($this->normalizePathForComparison($candidate), $pathEntries, true)) {
                if (is_dir($candidate) && is_writable($candidate)) {
                    return $candidate;
                }
                if (!file_exists($candidate) && $home !== '' && $this->isPathUnder($candidate, $home)) {
                    return $candidate;
                }
            }
        }

        // Fall back to ~/.local/bin if home is available, otherwise platform default.
        if ($home !== '') {
            return rtrim($home, '/\\') . DIRECTORY_SEPARATOR . '.local' . DIRECTORY_SEPARATOR . 'bin';
        }

        if ($this->isWindows()) {
            $localAppData = getenv('LOCALAPPDATA') ?: ($_SERVER['LOCALAPPDATA'] ?? '');
            if ($localAppData !== '') {
                return rtrim($localAppData, '/\\') . DIRECTORY_SEPARATOR . 'omnia-dev' . DIRECTORY_SEPARATOR . 'bin';
            }
        }

        return '/usr/local/bin';
    }

    private function warnIfNotInPath(SymfonyStyle $io, string $targetDir): void
    {
        $pathEntries = $this->getNormalizedPathEntries();

        if (!in_array($this->normalizePathForComparison($targetDir), $pathEntries, true)) {
            if ($this->isWindows()) {
                $io->warning(sprintf(
                    'Directory "%s" is not currently in your PATH. Add it to your user PATH in PowerShell and restart your terminal:',
                    $targetDir
                ));
                $io->text(sprintf(
                    '  [Environment]::SetEnvironmentVariable("Path", [Environment]::GetEnvironmentVariable("Path", "User") + ";%s", "User")',
                    $targetDir
                ));
                return;
            }

            $io->warning(sprintf(
                'Directory "%s" is not currently in your PATH. Add the following to your shell profile (~/.zshrc or ~/.bashrc):',
                $targetDir
            ));
            $io->text(sprintf('  export PATH="%s:$PATH"', $targetDir));
        }
    }

    private function isWindows(): bool
    {
        return PHP_OS_FAMILY === 'Windows';
    }

    private function resolveHomeDir(): string
    {
        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
        if ($home !== '') {
            return $home;
        }

        if ($this->isWindows()) {
            $userProfile = getenv('USERPROFILE') ?: ($_SERVER['USERPROFILE'] ?? '');
            if ($userProfile !== '') {
                return $userProfile;
            }

            $homeDrive = getenv('HOMEDRIVE') ?: ($_SERVER['HOMEDRIVE'] ?? '');
            $homePath = getenv('HOMEPATH') ?: ($_SERVER['HOMEPATH'] ?? '');
            if ($homeDrive !== '' && $homePath !== '') {
                return $homeDrive . $homePath;
            }
        }

        return '';
    }

    /**
     * @return string[]
     */
    private function getNormalizedPathEntries(): array
    {
        $rawPath = getenv('PATH');
        if ($rawPath === false || $rawPath === '') {
            $rawPath = getenv('Path') ?: '';
        }

        return array_map(
            fn(string $p): string => $this->normalizePathForComparison($p),
            array_filter(explode(PATH_SEPARATOR, $rawPath))
        );
    }

    private function normalizePathForComparison(string $path): string
    {
        $trimmed = rtrim(trim($path), '/\\');
        if ($this->isWindows()) {
            return strtolower(str_replace('/', '\\', $trimmed));
        }

        return $trimmed;
    }

    private function pathsEqual(string $a, string $b): bool
    {
        return $this->normalizePathForComparison($a) === $this->normalizePathForComparison($b);
    }

    private function isPathUnder(string $path, string $parent): bool
    {
        $normalizedPath = $this->normalizePathForComparison($path);
        $normalizedParent = $this->normalizePathForComparison($parent);
        $sep = $this->isWindows() ? '\\' : '/';

        return str_starts_with($normalizedPath, $normalizedParent . $sep);
    }
}
