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
use Wpm\Infrastructure\Composer;
use Wpm\Manifest\Manifest;
use Wpm\Manifest\ManifestFile;
use Wpm\Manifest\Production;
use Wpm\Manifest\ServerPath;
use Wpm\Manifest\SshLocation;
use Wpm\Manifest\SiteUrl;

#[AsCommand(name: 'init', description: 'Initialize a wpm project and route HTTP requests to web/.')]
final class InitCommand extends Command
{
    private readonly ManifestFile $manifestFile;

    private readonly WordPressDetector $wordpressDetector;

    private readonly Composer $composer;

    public function __construct(string $projectDir)
    {
        parent::__construct();

        $this->manifestFile = new ManifestFile($projectDir);
        $this->wordpressDetector = new WordPressDetector($projectDir);
        $this->composer = new Composer($projectDir);
    }

    protected function configure(): void
    {
        $this
            ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Use the suggested core version constraint without asking.')
            ->addOption('siteurl', null, InputOption::VALUE_REQUIRED, 'Set production.siteurl (WP_SITEURL).')
            ->addOption('production-ssh', null, InputOption::VALUE_REQUIRED, 'Set the production SSH location ([user@]host:/absolute/path).')
            ->addOption('production-composer', null, InputOption::VALUE_REQUIRED, 'Set the Composer file path on the production server.')
            ->setHelp(<<<'HELP'
                Creates a wpackage.json manifest and a root .htaccess that routes HTTP requests to web/, then adds wp-cli/wp-cli-bundle to the Composer requirements.
                An existing root .htaccess is left unchanged.
                This command does not install WordPress core, plugins, or themes.

                If WordPress is already present in web/, its version is used to suggest a Composer constraint. Otherwise, the default is *.
                In interactive mode, wpm also asks for optional production settings. Use --siteurl, --production-ssh, and --production-composer to provide them directly.
                Use --yes to accept the suggested constraint without prompts; without production settings, no production object is written.

                Examples:
                  wpm init
                  wpm init --yes
                  wpm init --siteurl=https://www.example.com
                  wpm init --production-ssh=user@host:/var/www/mysite --production-composer=/usr/local/bin/composer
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

        try {
            $siteurl = $this->askOptionalValue(
                $input,
                $output,
                'siteurl',
                'Production site URL (WP_SITEURL), e.g. https://www.example.com (leave blank to skip): ',
                static fn (string $value): string => SiteUrl::normalize($value)
            );
            $ssh = $this->askOptionalValue(
                $input,
                $output,
                'production-ssh',
                'Production SSH location, e.g. user@host:/var/www/mysite (leave blank to skip): ',
                static fn (string $value): string => SshLocation::normalize($value)
            );
            $composer = $this->askOptionalValue(
                $input,
                $output,
                'production-composer',
                'Composer file path on the production server (leave blank to skip): ',
                static fn (string $value): string => ServerPath::normalize($value)
            );
        } catch (\InvalidArgumentException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $production = new Production($siteurl, $ssh, $composer);
        if ($production->siteurl === null) {
            $output->writeln('No production site URL set. Add "production.siteurl" to wpackage.json when one is available.');
        }

        try {
            $this->manifestFile->write(new Manifest($constraint, [], [], $production));
        } catch (\RuntimeException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf('Wrote %s', $this->manifestFile->getPath()));

        $htaccessPath = dirname($this->manifestFile->getPath()) . '/.htaccess';
        if (file_exists($htaccessPath)) {
            $output->writeln('Root .htaccess already exists; leaving it unchanged.');
        } else {
            $htaccessContents = "RewriteEngine On\nRewriteCond %{ENV:REDIRECT_STATUS} ^$\nRewriteRule ^(.*)$ web/$1 [L]\n";
            $htaccessFile = @fopen($htaccessPath, 'x');
            if ($htaccessFile === false) {
                if (file_exists($htaccessPath)) {
                    $output->writeln('Root .htaccess already exists; leaving it unchanged.');
                } else {
                    $output->writeln(sprintf('<error>Could not write %s.</error>', $htaccessPath));

                    return Command::FAILURE;
                }
            } else {
                $bytesWritten = fwrite($htaccessFile, $htaccessContents);
                $closed = fclose($htaccessFile);
                if ($bytesWritten !== strlen($htaccessContents) || !$closed) {
                    @unlink($htaccessPath);
                    $output->writeln(sprintf('<error>Could not write %s.</error>', $htaccessPath));

                    return Command::FAILURE;
                }

                $output->writeln(sprintf('Wrote %s', $htaccessPath));
            }
        }

        try {
            if ($this->composer->requiredConstraint('wp-cli/wp-cli-bundle') === null) {
                $this->composer->run([
                    'require',
                    'wp-cli/wp-cli-bundle:*',
                    '--no-interaction',
                ], $output);
            } else {
                $output->writeln('wp-cli/wp-cli-bundle is already required in composer.json.');
            }
        } catch (\Throwable $exception) {
            $output->writeln(sprintf(
                '<error>Could not install wp-cli. The manifest was created. Run "composer require wp-cli/wp-cli-bundle" manually and try again. %s</error>',
                $exception->getMessage()
            ));

            return Command::FAILURE;
        }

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

    private function askOptionalValue(
        InputInterface $input,
        OutputInterface $output,
        string $option,
        string $questionText,
        callable $normalize
    ): ?string {
        $value = $input->getOption($option);
        if ($value !== null) {
            return $normalize((string) $value);
        }

        if ($input->getOption('yes') || !$input->isInteractive()) {
            return null;
        }

        $question = new Question($questionText);
        $question->setValidator(static function (mixed $answer) use ($normalize): ?string {
            $answer = trim((string) $answer);

            return $answer === '' ? null : $normalize($answer);
        });

        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');

        return $helper->ask($input, $output, $question);
    }
}