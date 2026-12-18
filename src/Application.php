<?php

declare(strict_types=1);

namespace Wpm;

use Symfony\Component\Console\Application as BaseApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Wpm\Command\HelpCommand;
use Wpm\Command\ImportCommand;
use Wpm\Command\InitCommand;
use Wpm\Command\InstallCommand;
use Wpm\Command\UninstallCommand;
use Wpm\Command\UpdateCommand;
use Wpm\Command\WpCommand;

final class Application extends BaseApplication
{
    public const VERSION = '0.1.0';

    private readonly WpCommand $wpCommand;

    public function __construct(?string $projectDir = null)
    {
        parent::__construct('WordPress Package Manager', self::VERSION);

        $projectDir ??= getcwd() ?: '.';
        $this->addCommand(new InitCommand($projectDir));
        $this->addCommand(new ImportCommand($projectDir));
        $this->addCommand(new InstallCommand($projectDir));
        $this->addCommand(new UninstallCommand($projectDir));
        $this->addCommand(new UpdateCommand($projectDir));
        $this->wpCommand = new WpCommand($projectDir);
        $this->addCommand($this->wpCommand);
        $this->setDefaultCommand('help');
    }

    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        if ($input instanceof ArgvInput && $input->getFirstArgument() === 'wp') {
            return $this->wpCommand->passthru($input->getRawTokens(true), $output);
        }

        return parent::doRun($input, $output);
    }

    protected function getDefaultCommands(): array
    {
        $commands = parent::getDefaultCommands();
        $commands[0] = new HelpCommand();

        return $commands;
    }
}