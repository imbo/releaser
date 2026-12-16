<?php declare(strict_types=1);

namespace ImboReleaser\Command;

use ImboReleaser\Config\Resolver;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;

use function dirname;
use function is_string;
use function sprintf;
use function strlen;

use const DIRECTORY_SEPARATOR;

#[AsCommand(
    name: InitConfig::NAME,
    description: 'Generate a project release configuration',
)]
final class InitConfig extends Command
{
    public const string NAME = 'init';

    public function __construct(private readonly ?string $cwd = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('repository', 'r', InputOption::VALUE_REQUIRED, 'GitHub repository in owner/repo format.')
            ->addOption('branch', 'b', InputOption::VALUE_REQUIRED, 'Default release branch (optional).')
            ->addOption('initial-version', null, InputOption::VALUE_REQUIRED, 'Version to use when there is no matching stable tag.')
            ->setHelp(<<<HELP
             Generate <info>.imbo-releaser.dist.php</info> in the current directory. This command
             works offline and never overwrites an existing file.

             In interactive mode, review the preview before confirming. With
             <info>--no-interaction</info>, specify <info>--repository</info> explicitly to write
             the file without prompting.
            HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $cwd = $this->cwd ?? getcwd();
        if (false === $cwd) {
            throw new RuntimeException('Could not determine the current working directory.');
        }

        $displayPath = Resolver::SHARED_CONFIG_FILE;
        $file = $cwd.DIRECTORY_SEPARATOR.$displayPath;
        if (file_exists($file) || is_link($file)) {
            throw new RuntimeException(sprintf('%s already exists. Edit it directly to change the configuration.', $displayPath));
        }

        $interactive = $input->isInteractive();
        $questions = new QuestionHelper();
        /** @var ?string $repository */
        $repository = $input->getOption('repository');
        /** @var ?string $branch */
        $branch = $input->getOption('branch');
        /** @var ?string $initialVersion */
        $initialVersion = $input->getOption('initial-version');
        try {
            if ($interactive) {
                $repository ??= $this->ask($questions, $input, $output, 'GitHub repository (owner/repo): ', $this->detectRepository($cwd), $this->validateRepository(...));
                $branch ??= $this->ask($questions, $input, $output, 'Default release branch (e.g. main; Enter to skip): ', null, $this->validateBranch(...));
                $initialVersion ??= $this->ask($questions, $input, $output, 'Initial version when no matching stable tag exists (Enter to keep the built-in default): ', null, $this->validateInitialVersion(...));
            }
        } catch (MissingInputException) {
            return $this->abort($output);
        }

        // On EOF, Symfony can return a default and mark the input non-interactive.
        if ($interactive && !$input->isInteractive()) {
            return $this->abort($output);
        }

        $repository = $this->validateRepository($repository);
        $branch = $this->validateBranch($branch);
        $initialVersion = $this->validateInitialVersion($initialVersion);
        $contents = $this->renderConfig($repository, $branch, $initialVersion);
        $output->writeln(sprintf('Preview of %s:', $displayPath), OutputInterface::OUTPUT_RAW);
        $output->writeln($contents, OutputInterface::OUTPUT_RAW);

        $localConfig = $cwd.DIRECTORY_SEPARATOR.Resolver::LOCAL_CONFIG_FILE;
        if (file_exists($localConfig) || is_link($localConfig)) {
            $output->writeln(sprintf('<comment>%s takes precedence over the generated configuration in this directory.</comment>', Resolver::LOCAL_CONFIG_FILE));
        }

        if ($interactive && true !== $questions->ask($input, $output, new ConfirmationQuestion('Write this configuration? (y/N) ', false))) {
            return $this->abort($output);
        }

        // Exclusive creation also protects a file created while the preview was open.
        $stream = @fopen($file, 'x');
        if (false === $stream) {
            throw new RuntimeException(sprintf('Could not create %s. Check that the file does not exist and its directory is writable.', $displayPath));
        }

        $written = @fwrite($stream, $contents);
        $closed = @fclose($stream);
        if ($written !== strlen($contents) || !$closed) {
            if (!@unlink($file)) {
                throw new RuntimeException(sprintf('Writing %s failed. Remove the incomplete file before retrying.', $displayPath));
            }

            throw new RuntimeException(sprintf('Could not write %s.', $displayPath));
        }

        $output->writeln(sprintf('Created %s.', $displayPath), OutputInterface::OUTPUT_RAW);
        $output->writeln('Review the generated configuration before using it to create a release.');
        $output->writeln('For additional overrides, including tag prefixes, pull request filters, and release notes templates, see:');
        $output->writeln('https://github.com/imbo/releaser/blob/main/docs/configuration.md');

        return self::SUCCESS;
    }

    /** @param callable(?string): ?string $validate */
    private function ask(QuestionHelper $questions, InputInterface $input, OutputInterface $output, string $prompt, ?string $default, callable $validate): ?string
    {
        if (null !== $default) {
            $prompt = rtrim($prompt, ': ').sprintf(' [%s]: ', $default);
        }

        /** @var ?string */
        return $questions->ask($input, $output, (new Question($prompt, $default))
            ->setValidator(static fn (mixed $answer): ?string => $validate(is_string($answer) ? $answer : null))
            ->setMaxAttempts(3),
        );
    }

    private function detectRepository(string $cwd): ?string
    {
        try {
            $git = new Process(['git', 'remote', 'get-url', 'origin'], $cwd, timeout: 3);
            $git->run();
        } catch (ProcessException) {
            return null;
        }

        if (!$git->isSuccessful() || 1 !== preg_match('~^(?:https://github\.com/|ssh://git@github\.com(?::22)?/|git@github\.com:)([^/\s]+/[^/\s]+)/?$~Di', trim($git->getOutput()), $matches)) {
            return null;
        }

        $repository = preg_replace('/\.git$/D', '', $matches[1]);

        return null !== $repository && Repository::isValid($repository) ? $repository : null;
    }

    private function validateRepository(?string $repository): string
    {
        if (null === $repository || !Repository::isValid($repository)) {
            throw new InvalidArgumentException('Specify a GitHub repository in owner/repo format with --repository or at the prompt.', self::INVALID);
        }

        return $repository;
    }

    private function validateBranch(?string $branch): ?string
    {
        if (null !== $branch && ('' === $branch || 0 !== preg_match('/\s/', $branch))) {
            throw new InvalidArgumentException('Specify a non-empty branch name without whitespace.', self::INVALID);
        }

        return $branch;
    }

    private function validateInitialVersion(?string $version): ?string
    {
        if (null === $version) {
            return null;
        }

        try {
            $parsed = Version::fromString($version);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage(), self::INVALID, $e);
        }

        if ($parsed->isPrerelease()) {
            throw new InvalidArgumentException('Specify a stable initial version (for example v1.0.0).', self::INVALID);
        }

        return $version;
    }

    private function renderConfig(string $repository, ?string $branch, ?string $initialVersion): string
    {
        try {
            $twig = new Environment(
                new FilesystemLoader(dirname(__DIR__, 2).'/templates'),
                ['autoescape' => false],
            );

            return $twig->render('imbo-releaser.dist.php.twig', [
                'repositoryLiteral' => var_export($repository, true),
                'branchLiteral' => null === $branch ? null : var_export($branch, true),
                'initialVersionLiteral' => null === $initialVersion ? null : var_export($initialVersion, true),
            ]);
        } catch (TwigError $e) {
            throw new RuntimeException(sprintf('Could not render the configuration template: %s', $e->getMessage()), previous: $e);
        }
    }

    private function abort(OutputInterface $output): int
    {
        $output->writeln('Aborting. No configuration was written.');

        return BaseCommand::ABORTED;
    }
}
