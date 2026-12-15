<?php declare(strict_types=1);

namespace ImboReleaser\Command;

use ImboReleaser\Console\ProgressIndicator;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\Release;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Throwable;

use function sprintf;

#[AsCommand(
    name: DeleteRelease::NAME,
    description: 'Delete a release',
)]
final class DeleteRelease extends BaseCommand
{
    public const string NAME = 'release:delete';

    private ?Release $selectedRelease = null;

    public function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);
        $this->selectedRelease = null;
    }

    /**
     * Configure the command options and arguments.
     */
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addArgument(
                'version', InputArgument::OPTIONAL,
                'The version of the release to delete.',
            )
            ->addOption(
                'tag-only', null,
                InputOption::VALUE_NONE,
                'Delete only the Git tag associated with the version.',
            )
            ->addOption(
                'dry-run', 'd',
                InputOption::VALUE_NONE,
                'Show what would be deleted without deleting it.',
            );
    }

    protected function commandHelp(): string
    {
        return sprintf(
            <<<'HELP'
            This command will delete a GitHub release and its associated Git tag.

            <comment>Version</comment>
              The <info>version</info> argument identifies the release to delete. If it is not
              specified, you will be prompted to select from the available releases when
              running interactively. Use the <info>%s</info> command to view the available releases.

              Both the argument and selection list support version tags, including prereleases
              and custom prefixes (e.g. 1.2.3, v1.2.3-rc.1, or release-1.2.3).
              Tags such as nightly are not supported, including with <info>--tag-only</info>.

            <comment>Tag only</comment>
              Use <info>--tag-only</info> to delete only the Git tag. This is useful for recovering
              from an incomplete release deletion. The <info>version</info> argument is required
              when using this option.

            <comment>Dry run</comment>
              Pass <info>-d|--dry-run</info> to preview what would be deleted without deleting a GitHub
              release or Git tag. The <info>version</info> argument is required when using this option.
            HELP,
            ListReleases::NAME,
        );
    }

    /**
     * Interact with the user.
     *
     * If no version argument was provided, present the user with a selection of available releases.
     */
    public function interact(InputInterface $input, OutputInterface $output): void
    {
        parent::interact($input, $output);

        if (null !== $input->getArgument('version') || $input->getOption('tag-only') || $input->getOption('dry-run')) {
            return;
        }

        $this->selectedRelease = $this->selectRelease($this->getRepository($input), $input, $output);
        $input->setArgument('version', $this->selectedRelease->tagName);
    }

    /**
     * Prompt the user to select a release to delete.
     *
     * @throws RuntimeException
     */
    private function selectRelease(Repository $repository, InputInterface $input, OutputInterface $output): Release
    {
        $progress = new ProgressIndicator($output);
        $progress->start('Fetching releases...');

        $releases = [];
        foreach ($this->gitHubClient->getReleases($repository) as $release) {
            $progress->advance();
            if (null === $release->version) {
                continue;
            }

            $releases[] = $release;
        }

        $progress->finish('Fetched releases');
        if ([] === $releases) {
            throw new RuntimeException(sprintf('No releases with supported version tags found in repository "%s".', $repository));
        }

        $question = new ChoiceQuestion('Select the release to delete:', $releases);
        $question->setMaxAttempts(self::MAX_QUESTION_ATTEMPTS);

        try {
            /** @var Release */
            return (new QuestionHelper())->ask($input, $output, $question);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), self::INVALID, $e);
        }
    }

    /**
     * Execute the commands main logic.
     *
     * @return int The exit code of the command (0 for success, non-zero for failure)
     *
     * @throws InvalidArgumentException
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $repository = $this->getRepository($input);

        /** @var ?string */
        $versionArg = $input->getArgument('version');
        if (null === $versionArg) {
            throw new InvalidArgumentException('Specify the version to delete when running non-interactively or using --tag-only or --dry-run.', self::INVALID);
        }

        try {
            $version = Version::fromString($versionArg);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(sprintf('Invalid version "%s": %s', $versionArg, $e->getMessage()), self::INVALID, $e);
        }

        /** @var bool */
        $tagOnly = $input->getOption('tag-only');
        /** @var bool */
        $dryRun = $input->getOption('dry-run');
        if ($dryRun) {
            $output->writeln($tagOnly
                ? sprintf('Would delete Git tag "%s" from repository "%s".', $version, $repository)
                : sprintf('Would delete release "%s" and its associated Git tag from repository "%s".', $version, $repository),
            );

            return self::SUCCESS;
        }

        $question = new ConfirmationQuestion(
            $tagOnly
                ? sprintf('You are about to delete Git tag "%s" from repository "%s". Do you want to continue? (y/N)', $version, $repository)
                : sprintf('You are about to delete release "%s" and its associated Git tag from repository "%s". Do you want to continue? (y/N)', $version, $repository),
            false,
        );
        if ($input->isInteractive() && !(new QuestionHelper())->ask($input, $output, $question)) {
            $output->writeln('Aborting.');

            return self::ABORTED;
        }

        if (!$tagOnly) {
            if (null !== $this->selectedRelease?->id) {
                $this->gitHubClient->deleteReleaseById($repository, $this->selectedRelease->id);
            } else {
                $this->gitHubClient->deleteRelease($repository, $version);
            }
            $output->writeln(sprintf('Successfully deleted release <info>%s</info>', $version));
        }

        try {
            $tagDeleted = $this->gitHubClient->deleteTag($repository, $version, !$tagOnly);
        } catch (RuntimeException $e) {
            if (!$tagOnly) {
                throw new RuntimeException(sprintf('Failed to delete tag "%s" after deleting its GitHub release. The release was deleted, but the tag remains. Retry with: imbo-releaser %s --repository %s --tag-only -- %s', $version, self::NAME, escapeshellarg((string) $repository), escapeshellarg((string) $version)), previous: $e);
            }

            throw $e;
        }
        $output->writeln($tagDeleted
            ? sprintf('Successfully deleted tag <info>%s</info>', $version)
            : sprintf('Tag <info>%s</info> does not exist; nothing to delete.', $version),
        );

        return self::SUCCESS;
    }
}
