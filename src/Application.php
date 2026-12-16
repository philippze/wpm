<?php

declare(strict_types=1);

namespace Wpm;

use Symfony\Component\Console\Application as BaseApplication;
use Wpm\Command\HelpCommand;
use Wpm\Command\ImportCommand;
use Wpm\Command\InitCommand;
use Wpm\Command\InstallCommand;
use Wpm\Command\UninstallCommand;
use Wpm\Command\UpdateCommand;

final class Application extends BaseApplication
{
    public const VERSION = '0.1.0';

    public function __construct(?string $projectDir = null)
    {
        parent::__construct('WordPress Package Manager', self::VERSION);

        $this->addCommand(new InitCommand($projectDir ?? (getcwd() ?: '.')));
        $this->addCommand(new ImportCommand($projectDir ?? (getcwd() ?: '.')));
        $this->addCommand(new InstallCommand($projectDir ?? (getcwd() ?: '.')));
        $this->addCommand(new UninstallCommand());
        $this->addCommand(new UpdateCommand($projectDir ?? (getcwd() ?: '.')));
        $this->setDefaultCommand('help');
    }

    protected function getDefaultCommands(): array
    {
        $commands = parent::getDefaultCommands();
        $commands[0] = new HelpCommand();

        return $commands;
    }
}