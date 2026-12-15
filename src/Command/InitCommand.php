<?php

declare(strict_types=1);

namespace Wpm\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Helper\QuestionHelper;
use Wpm\Environment\WordPressDetector;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Manifest\SiteUrl;

#[AsCommand(name: 'init', description: 'Initialize a wpm project.')]
final class InitCommand extends Command
{
    private readonly ManifestFile $manifestFile;

    private readonly WordPressDetector $wordpressDetector;

    public function __construct(string $projectDir)
    {
        parent::__construct();

        $this->manifestFile = new ManifestFile($projectDir);
        $this->wordpressDetector = new WordPressDetector($projectDir);
    }

    protected function configure(): void
    {
        $this
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Use the suggested core version constraint without asking.')
            ->addOption('siteurl', null, InputOption::VALUE_REQUIRED, 'Set the production site URL (WP_SITEURL).')
            ->setHelp(<<<'HELP'
                Creates a wpackage.json manifest in the project root. This command does not install WordPress or any packages.

                If WordPress is already present in web/, its version is used to suggest a Composer constraint. Otherwise, the default is *.
                In interactive mode, wpm also asks for the production site URL (WP_SITEURL). Use --siteurl to provide it directly.
                Use --yes to accept the suggested constraint without prompts; without --siteurl, no siteurl is written.

                Examples:
                  wpm init
                  wpm init --yes
                  wpm init --siteurl=https://www.example.com
                HELP
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->manifestFile->exists()) {
            $output->writeln('<error>wpackage.json already exists.</error>');

            return Command::FAILURE;
        }

        $defaultConstraint = $this->wordpressDetector->suggestConstraint();

        if ($input->getOption('yes') || !$input->isInteractive()) {
            $constraint = $this->validateConstraint($defaultConstraint);
        } else {
            $detectedVersion = $this->wordpressDetector->detectVersion();
            if ($detectedVersion !== null) {
                $output->writeln(sprintf('Detected WordPress %s in web/.', OutputFormatter::escape($detectedVersion)));
            }

            $output->writeln('Use a Composer version constraint, e.g. ^6.9, ~6.9.0 or * for any version.');

            $question = new Question(
                sprintf('WordPress core version constraint [<comment>%s</comment>]: ', OutputFormatter::escape($defaultConstraint)),
                $defaultConstraint
            );
            $question->setValidator(fn (mixed $answer): string => $this->validateConstraint($answer, $defaultConstraint));

            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            $constraint = $helper->ask($input, $output, $question);
        }

        $siteurlOption = $input->getOption('siteurl');
        if ($siteurlOption !== null) {
            try {
                $siteurl = SiteUrl::normalize((string) $siteurlOption);
            } catch (\InvalidArgumentException $exception) {
                $output->writeln('<error>' . $exception->getMessage() . '</error>');

                return Command::FAILURE;
            }
        } elseif ($input->getOption('yes') || !$input->isInteractive()) {
            $siteurl = null;
            $output->writeln('No production site URL set. Add "siteurl" to wpackage.json when one is available.');
        } else {
            $question = new Question('Production site URL (WP_SITEURL), e.g. https://www.example.com (leave blank to skip): ');
            $question->setValidator(static function (mixed $answer): ?string {
                $answer = trim((string) $answer);

                return $answer === '' ? null : SiteUrl::normalize($answer);
            });

            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            try {
                $siteurl = $helper->ask($input, $output, $question);
            } catch (\InvalidArgumentException $exception) {
                $output->writeln('<error>' . $exception->getMessage() . '</error>');

                return Command::FAILURE;
            }
            if ($siteurl === null) {
                $output->writeln('No production site URL set. Add "siteurl" to wpackage.json when one is available.');
            }
        }

        try {
            $this->manifestFile->write(new Manifest($constraint, [], [], $siteurl));
        } catch (\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Wrote %s', $this->manifestFile->getPath()));

        return Command::SUCCESS;
    }

    private function validateConstraint(mixed $constraint, ?string $defaultConstraint = null): string
    {
        $constraint = trim((string) $constraint);
        if ($constraint === '') {
            $constraint = $defaultConstraint ?? $this->wordpressDetector->suggestConstraint();
        }

        try {
            (new \Composer\Semver\VersionParser())->parseConstraints($constraint);
        } catch (\Throwable $exception) {
            throw new \RuntimeException(sprintf('"%s" is not a valid version constraint.', $constraint), 0, $exception);
        }

        return $constraint;
    }
}