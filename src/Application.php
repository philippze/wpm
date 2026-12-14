<?php

declare(strict_types=1);

namespace Wpm;

use Symfony\Component\Console\Application as BaseApplication;
use Wpm\Command\InitCommand;
use Wpm\Command\InstallCommand;
use Wpm\Command\UninstallCommand;
use Wpm\Command\UpdateCommand;

final class Application extends BaseApplication
{
    public const VERSION = '0.1.0';

    public function __construct()
    {
        parent::__construct('WordPress Package Manager', self::VERSION);

        $this->addCommand(new InitCommand());
        $this->addCommand(new InstallCommand());
        $this->addCommand(new UninstallCommand());
        $this->addCommand(new UpdateCommand());
    }
}