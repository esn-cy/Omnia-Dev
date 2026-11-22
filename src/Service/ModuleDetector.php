<?php

namespace Drupal\omnia_dev\Service;

use Symfony\Component\Yaml\Yaml;

class ModuleDetector
{
    public const array LINKABLE_DIRS = [
        'src',
        'assets',
        'templates',
        'config',
        'css',
        'js',
        'images',
        'html',
        'fonts',
        'includes',
        'build',
        'dist',
        'components',
    ];

    public const array LINKABLE_FILE_PATTERNS = [
        '*.yml',
        '*.module',
        '*.install',
        '*.theme',
        '*.tokens.inc',
        '*.post_update.php',
        'theme-settings.php',
        'logo.*',
        'screenshot.*',
        'favicon.*',
    ];

    private string $rootPath;

    public function __construct(string $rootPath)
    {
        $this->rootPath = rtrim($rootPath, '/');
    }

    /**
     * Finds the primary Drupal extension info file.
     */
    public function findInfoFile(): ?string
    {
        $files = glob($this->rootPath . '/*.info.yml');
        if (!empty($files)) {
            return $files[0];
        }
        return null;
    }

    /**
     * Returns the extension machine name.
     */
    public function getMachineName(): ?string
    {
        $infoFile = $this->findInfoFile();
        if ($infoFile) {
            return basename($infoFile, '.info.yml');
        }
        return null;
    }

    /**
     * Parses the .info.yml file metadata.
     */
    public function getInfoData(): array
    {
        $infoFile = $this->findInfoFile();
        if ($infoFile && file_exists($infoFile)) {
            return Yaml::parseFile($infoFile) ?? [];
        }
        return [];
    }

    /**
     * Returns the Drupal extension type ('module', 'theme', etc.).
     */
    public function getExtensionType(): string
    {
        $info = $this->getInfoData();
        if (!empty($info['type'])) {
            return strtolower((string)$info['type']);
        }

        $composerType = strtolower((string)($this->getComposerData()['type'] ?? ''));
        if ($composerType === 'drupal-theme' || $composerType === 'drupal-custom-theme') {
            return 'theme';
        }

        return 'module';
    }

    /**
     * Returns true when the detected Drupal extension is a theme.
     */
    public function isTheme(): bool
    {
        return $this->getExtensionType() === 'theme';
    }

    /**
     * Returns the human-readable module or theme name.
     */
    public function getModuleName(): string
    {
        $info = $this->getInfoData();
        $fallback = $this->isTheme() ? 'Unknown Theme' : 'Unknown Module';
        return $info['name'] ?? $this->getMachineName() ?? $fallback;
    }

    /**
     * Returns all Drupal dependencies declared in .info.yml (core and contrib).
     */
    public function getAllDrupalDependencies(): array
    {
        $info = $this->getInfoData();
        $deps = $info['dependencies'] ?? [];
        $result = [];

        foreach ($deps as $dep) {
            $cleanDep = preg_replace('/\s*\(.*?\)/', '', (string)$dep);
            $parts = explode(':', $cleanDep);
            $moduleName = trim(end($parts));

            if ($moduleName === '' || $moduleName === $this->getMachineName()) {
                continue;
            }

            $result[] = $moduleName;
        }

        return array_values(array_unique($result));
    }

    /**
     * Detects contrib Drupal module dependencies from .info.yml (excluding core and Satellite-bundled modules).
     */
    public function getDrupalDependencies(): array
    {
        $info = $this->getInfoData();
        $deps = $info['dependencies'] ?? [];

        // Core Drupal 10/11 modules to exclude from Composer requirements
        $coreModules = [
            'action', 'announcements_feed', 'automated_cron', 'ban', 'basic_auth','big_pipe', 'block', 'block_content',
            'book', 'breakpoint', 'ckeditor5', 'claro', 'comment', 'config', 'contact', 'content_moderation',
            'content_translation', 'contextual', 'datetime', 'datetime_range', 'dblog', 'dynamic_page_cache', 'editor',
            'field', 'field_layout', 'field_ui', 'file', 'filter', 'forum', 'hal', 'help', 'history', 'image',
            'inline_form_errors', 'jsonapi', 'language', 'layout_builder', 'layout_discovery', 'link', 'locale',
            'media', 'media_library', 'menu_link_content', 'menu_ui', 'migrate', 'migrate_drupal', 'migrate_drupal_ui',
            'mysql', 'node', 'options', 'page_cache', 'path', 'path_alias', 'pgsql', 'quickedit', 'rdf',
            'responsive_image', 'rest', 'search', 'serialization', 'settings_tray', 'shortcut', 'sqlite', 'statistics',
            'syslog', 'system', 'taxonomy', 'telephone', 'text', 'toolbar', 'tour', 'tracker', 'update', 'user',
            'views', 'views_ui', 'workflows', 'workspaces',
        ];

        $result = [];
        foreach ($deps as $dep) {
            $cleanDep = preg_replace('/\s*\(.*?\)/', '', (string)$dep);
            $parts = explode(':', $cleanDep);
            $project = count($parts) > 1 ? trim($parts[0]) : '';
            $moduleName = trim(end($parts));

            if ($moduleName === '' || $moduleName === $this->getMachineName()) {
                continue;
            }

            if ($project === 'drupal' || $project === 'satellite' || str_starts_with($moduleName, 'satellite_')) {
                continue;
            }

            if (in_array($moduleName, $coreModules, true)) {
                continue;
            }

            $result[] = $moduleName;
        }

        return array_values(array_unique($result));
    }

    /**
     * Parses the module root composer.json file.
     */
    public function getComposerData(): array
    {
        $composerJsonPath = $this->rootPath . '/composer.json';
        if (!file_exists($composerJsonPath)) {
            return [];
        }

        return json_decode(file_get_contents($composerJsonPath), true) ?? [];
    }

    /**
     * Returns the composer package name from composer.json.
     */
    public function getComposerName(): ?string
    {
        $data = $this->getComposerData();
        return $data['name'] ?? null;
    }

    /**
     * Detects Composer dependencies from module root composer.json.
     */
    public function getComposerDependencies(): array
    {
        $content = $this->getComposerData();
        $require = $content['require'] ?? [];
        $packages = [];

        foreach ($require as $pkg => $constraint) {
            if ($pkg === 'php' || str_starts_with($pkg, 'ext-') || $pkg === 'drupal/core') {
                continue;
            }
            $packages[$pkg] = $constraint;
        }

        return $packages;
    }

    /**
     * Detects Composer allow-plugins from module root composer.json.
     *
     * @return array<string, bool>
     */
    public function getAllowPlugins(): array
    {
        $content = $this->getComposerData();
        return $content['config']['allow-plugins'] ?? [];
    }

    /**
     * Returns all relative file and directory paths in the root that belong to this extension.
     */
    public function getModuleFiles(): array
    {
        $items = [];

        foreach (self::LINKABLE_DIRS as $dir) {
            if (is_dir($this->rootPath . '/' . $dir)) {
                $items['dirs'][] = $dir;
            }
        }

        foreach (self::LINKABLE_FILE_PATTERNS as $pattern) {
            foreach (glob($this->rootPath . '/' . $pattern) ?: [] as $file) {
                if (is_file($file)) {
                    $items['files'][] = basename($file);
                }
            }
        }
        if (!empty($items['files'])) {
            $items['files'] = array_values(array_unique($items['files']));
        }

        return $items;
    }
}
