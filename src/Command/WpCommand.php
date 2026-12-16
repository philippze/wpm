<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Wpm\Infrastructure\WpCli;

#[AsCommand(name: 'wp', description: 'Run wp-cli from the project directory.')]
final class WpCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->ignoreValidationErrors();

        $this
            ->setName('wp')
            ->addArgument('args', InputArgument::IS_ARRAY, 'Arguments and options to pass to wp-cli.')
            ->setHelp(<<<'HELP'
                Runs the Composer-installed wp-cli executable from the project directory and supplies --path=web by default.
                All arguments and options after "wp" are passed directly to wp-cli. Specify --path yourself to override the default.
                Place wp-cli.yml in the project directory; wpm starts wp-cli there, not inside web/.

                Usage:
                  wpm wp <wp-cli arguments...>

                Examples:
                  wpm wp plugin list
                  wpm wp core version
                  wpm wp --path=web plugin status
                  wpm wp --help
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $arguments = $input instanceof ArgvInput
            ? $input->getRawTokens(true)
            : $input->getArgument('args');

        return $this->passthru($arguments, $output);
    }

    public function passthru(array $arguments, OutputInterface $output): int
    {
        try {
            return (new WpCli($this->projectDir))->run($arguments, $output);
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }
    }
}