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
use Wpm\Lock\LockFile;
use Wpm\Package\PackageType;
use Wpm\Service\CoreInstaller;
use Wpm\Service\PackageInstaller;

#[AsCommand(name: 'update', description: 'Update WordPress core, plugins, and themes.')]
final class UpdateCommand extends Command
{
    public function __construct(private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setName('update')
            ->addArgument('type', InputArgument::OPTIONAL, 'Package type: core, plugin, or theme.')
            ->addArgument('names', InputArgument::IS_ARRAY, 'Package name(s) to update.')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing package files without prompting.')
            ->setHelp(<<<'HELP'
                Updates wpm-managed WordPress core, plugins, and themes within the constraints in wpackage.json. The manifest is not changed; resolved versions and package checksums are recorded in wpackage-lock.json.

                Usage:
                  wpm update
                  wpm update core
                  wpm update plugin <name> [<name>...]
                  wpm update theme <name> [<name>...]

                With no package type, all managed packages are updated. Local changes to package files require confirmation before they are overwritten; use --force to skip the confirmation.
                WordPress files are under web/. A core update may require a separate WordPress database update.

                Examples:
                  wpm update
                  wpm update core
                  wpm update plugin akismet
                  wpm update theme twentytwentyfive
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $type = $input->getArgument('type');
        $names = $input->getArgument('names');
        $force = $input->getOption('force');
        $helper = $this->getHelper('question');
        $confirmOverwrite = function (string $name, array $_differences, bool $_unverifiable) use ($helper, $input, $output): bool {
            if (!$input->isInteractive()) {
                $output->writeln('Run interactively to confirm, or use --force to overwrite.');

                return false;
            }

            return $helper->ask(
                $input,
                $output,
                new ConfirmationQuestion(sprintf('Overwrite %s? [y/N] ', $name), false)
            );
        };

        if ($type === 'core') {
            if ($names !== []) {
                $output->writeln('<error>WordPress core does not accept package names.</error>');

                return Command::FAILURE;
            }

            return $this->updateCore($output) ? Command::SUCCESS : Command::FAILURE;
        }

        if ($type === 'plugin' || $type === 'theme') {
            return $this->updatePackages(PackageType::from($type), $names, $force, $confirmOverwrite, $output)
                ? Command::SUCCESS
                : Command::FAILURE;
        }

        if ($type !== null) {
            $output->writeln('<error>Package type must be core, plugin, or theme.</error>');

            return Command::FAILURE;
        }

        $successful = true;
        try {
            $lock = (new LockFile($this->projectDir))->read();
            if (is_array($lock['core'] ?? null)) {
                $successful = $this->updateCore($output);
            }
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));
            $successful = false;
        }

        foreach ([PackageType::Plugin, PackageType::Theme] as $packageType) {
            if (!$this->updatePackages($packageType, [], $force, $confirmOverwrite, $output)) {
                $successful = false;
            }
        }

        return $successful ? Command::SUCCESS : Command::FAILURE;
    }

    private function updateCore(OutputInterface $output): bool
    {
        try {
            (new CoreInstaller($this->projectDir))->update($output);

            return true;
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
    }

    private function updatePackages(
        PackageType $type,
        array $names,
        bool $force,
        callable $confirmOverwrite,
        OutputInterface $output
    ): bool {
        try {
            return (new PackageInstaller($this->projectDir))->update(
                $type,
                $names,
                $force,
                $confirmOverwrite,
                $output
            );
        } catch (\Throwable $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return false;
        }
    }
}