<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Wpm\Package\PackageType;
use Wpm\Service\PackageImporter;

#[AsCommand(name: 'import', description: 'Register existing plugin or theme directories with wpm.')]
final class ImportCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('import')
            ->addArgument('type', InputArgument::REQUIRED, 'Package type: plugin or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Existing package directory name(s).')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Accept the current package files without prompting.')
            ->setHelp(<<<'HELP'
                Registers existing plugin or theme directories in the wpm manifest and lock file. No package files are copied or changed.

                Usage:
                  wpm import plugin <name> [<name>...]
                  wpm import theme <name> [<name>...]

                Imported packages are tracked as local files. Their current version and hash are recorded, and the manifest defaults to * when no constraint is present.
                Re-importing is allowed. If the files differ from the previous import, wpm asks before adopting the current state; use --force to accept it without prompting.
                Composer-managed packages should be adopted with wpm install instead.

                Examples:
                  wpm import plugin updraftplus
                  wpm import theme my-theme
                  wpm import plugin one-plugin another-plugin --force
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = PackageType::tryFrom($input->getArgument('type'));
        if ($type === null) {
            $output->writeln(sprintf('<error>Unknown package type "%s". Use plugin or theme.</error>', $input->getArgument('type')));

            return Command::FAILURE;
        }

        $helper = $this->getHelper('question');
        $confirm = function (string $question) use ($helper, $input, $output): bool {
            if (!$input->isInteractive()) {
                $output->writeln('Run interactively to confirm, or use --force to accept the current files.');

                return false;
            }

            return $helper->ask(
                $input,
                $output,
                new ConfirmationQuestion($question . ' [y/N] ', false)
            );
        };

        try {
            $successful = (new PackageImporter($this->projectDir))->import(
                $type,
                $input->getArgument('names'),
                $input->getOption('force'),
                $confirm,
                $output
            );
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        return $successful ? Command::SUCCESS : Command::FAILURE;
    }
}