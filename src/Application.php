<?php

namespace Drupal\omnia_dev;

use Drupal\omnia_dev\Command\Cli\InstallCommand;
use Drupal\omnia_dev\Command\Ddev\DbCommand;
use Drupal\omnia_dev\Command\Ddev\InitCommand;
use Drupal\omnia_dev\Command\Ddev\LinkCommand;
use Drupal\omnia_dev\Command\Ddev\UliCommand;
use Drupal\omnia_dev\Command\Test\MatrixCommand;
use Symfony\Component\Console\Application as BaseApplication;

class Application extends BaseApplication
{
    public const string VERSION = '1.0.0';

    public function __construct()
    {
        parent::__construct('Omnia Developer Utilities', self::VERSION);

        $this->addCommands([
            new DbCommand(),
            new InitCommand(),
            new InstallCommand(),
            new LinkCommand(),
            new MatrixCommand(),
            new UliCommand(),
        ]);
    }
}
