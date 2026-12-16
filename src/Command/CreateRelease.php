<?php declare(strict_types=1);

namespace ImboReleaser\Command;

use ImboReleaser\Console\ProgressIndicator;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\ReleaseCreationException;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\Exception\TagCreationException;
use ImboReleaser\GitHub\Branch;
use ImboReleaser\GitHub\PullRequest;
use ImboReleaser\GitHub\ReleasePullRequest;
use ImboReleaser\GitHub\ReleaseTag;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\TagPrefix;
use ImboReleaser\TemplateData;
use ImboReleaser\Version;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Throwable;
use Twig\Environment;
use Twig\Error\Error as TwigError;
use Twig\Loader\FilesystemLoader;

use function count;
use function dirname;
use function is_string;
use function sprintf;
use function usort;

use const PHP_INT_MAX;

#[AsCommand(
    name: CreateRelease::NAME,
    description: 'Create a new release',
)]
final class CreateRelease extends BaseCommand
{
    public const string NAME = 'release:create';

    /**
     * Configure the command options and arguments.
     */
    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption(
                'branch', 'b',
                InputOption::VALUE_REQUIRED,
                'The branch to create a release from.',
            )
            ->addOption(
                'template', 't',
                InputOption::VALUE_REQUIRED,
                'Path to the Twig template for the release notes.',
            )
            ->addOption(
                'name', null,
                InputOption::VALUE_REQUIRED,
                'The name of the GitHub release.',
            )
            ->addOption(
                'draft', null,
                InputOption::VALUE_NONE,
                'Create the GitHub release as a draft.',
            )
            ->addOption(
                'prerelease', null,
                InputOption::VALUE_REQUIRED,
                'Create a prerelease using the given identifier, such as "rc" or "beta".',
            )
            ->addOption(
                'dry-run', 'd',
                InputOption::VALUE_NONE,
                'Show the release that would be created without creating it.',
            )
            ->addOption(
                'no-edit', null,
                InputOption::VALUE_NONE,
                'Don\'t edit automatically generated release notes.',
            )
            ->addOption(
                'skip-pre-release-checks', null,
                InputOption::VALUE_NONE,
                'Skip configured pre-release checks.',
            );
    }

    protected function commandHelp(): string
    {
        return <<<'HELP'
        This command will create a new annotated Git tag and a GitHub release with
        release notes from a branch.

        <comment>Branch</comment>
          The <info>-b|--branch</info> option selects the branch to create a release from. If it is
          not specified, the value is read from the configuration, and you will be
          prompted to select one of the repository branches when running
          interactively.

        <comment>Template</comment>
          The <info>-t|--template</info> option takes a path to the Twig template used to render
          the release notes. If it is not specified, the template from the
          configuration is used.

        <comment>Name</comment>
          The <info>--name</info> option sets the name of the GitHub release. If it is not
          specified, the calculated release version is used.

        <comment>Draft</comment>
          Pass <info>--draft</info> to create the GitHub release as a draft.

        <comment>Prerelease</comment>
          The <info>--prerelease</info> option creates a prerelease with the given identifier.
          For example, <info>--prerelease rc</info> creates tags such as <info>v1.2.3-rc.1</info>.

        <comment>Dry run</comment>
          Pass <info>--dry-run</info> to preview the calculated release and release notes without
          creating a Git tag or GitHub release.

        <comment>Editing</comment>
          When running interactively, the rendered release notes are opened in an
          editor (<info>$VISUAL</info>, <info>$EDITOR</info>, or the configured editor) when the terminal
          supports it. On Windows or when TTY mode is unavailable, the command shows
          the notes before asking for confirmation. Pass <info>--no-edit</info> to skip this step.

        <comment>Pre-release checks</comment>
          Configured pre-release checks run after confirmation, before creating a
          tag or release. They also run before a dry-run preview. A failed check
          stops the release; resolve the reported prerequisite and retry.
          Pass <info>--skip-pre-release-checks</info> to skip configured checks.
          Built-in validation still applies, including version bounds and
          duplicate-tag checks.
        HELP;
    }

    /**
     * Initialize the command.
     *
     * Load the configuration and set default values where applicable.
     */
    public function initialize(InputInterface $input, OutputInterface $output): void
    {
        parent::initialize($input, $output);

        if (null === $input->getOption('branch')) {
            $input->setOption('branch', $this->config->branch());
        }

        if (null === $input->getOption('template')) {
            $input->setOption('template', $this->config->template());
        }

        /** @var string */
        $template = $input->getOption('template');
        $output->writeln(sprintf('Using template: <info>%s</info>', $template), OutputInterface::VERBOSITY_DEBUG);
    }

    /**
     * Interact with the user.
     *
     * Gather any missing information required for the release process. This method is not executed
     * if the application is run in non-interactive mode (e.g. when the -n|--no-interaction option
     * is used).
     */
    public function interact(InputInterface $input, OutputInterface $output): void
    {
        parent::interact($input, $output);

        /** @var ?string */
        $branch = $input->getOption('branch');
        $branch ??= (string) $this->selectBranch($this->getRepository($input), $input, $output)->name;

        $input->setOption('branch', $branch);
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
        $branchName = $input->getOption('branch');
        if (null === $branchName) {
            throw new InvalidArgumentException('Specify a branch using the -b|--branch option or override the branch() method in your config.', self::INVALID);
        }
        $branch = new Branch($branchName);

        /** @var string */
        $template = $input->getOption('template');
        if (!is_file($template) || !is_readable($template)) {
            throw new InvalidArgumentException(sprintf('The specified template file "%s" does not exist or is not readable.', $template), self::INVALID);
        }

        /** @var ?string */
        $prereleaseIdentifier = $input->getOption('prerelease');
        if (null !== $prereleaseIdentifier) {
            try {
                (new Version())->withPrerelease($prereleaseIdentifier, 1);
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException($e->getMessage(), self::INVALID, $e);
            }
        }

        $branchSha = $this->gitHubClient->getBranchSha($repository, $branch);
        [$allPullRequests, $pullRequests] = $this->getMergedPullRequests($branch, $repository, $output);

        $allTags = $this->getTags($repository, $output);
        $tags = array_values(array_filter($allTags, $this->config->filterTag(...)));
        [$tag, $commits] = $this->getReleaseRange($repository, $branch, $branchSha, $tags, $output);
        $commitShas = array_fill_keys(iterator_to_array($commits), true);
        $pullRequestsInRelease = [];
        foreach ($pullRequests as $pullRequest) {
            if (null === $pullRequest->mergeCommitSha) {
                $output->writeln(sprintf('Skipping pull request #%d: GitHub did not provide a merge commit ID.', $pullRequest->number), OutputInterface::VERBOSITY_VERBOSE);
                continue;
            }

            if (!isset($commitShas[$pullRequest->mergeCommitSha])) {
                $output->writeln(null === $tag
                    ? sprintf('Skipping pull request #%d: its merge commit is not reachable from branch snapshot "%s".', $pullRequest->number, $branchSha)
                    : sprintf('Skipping pull request #%d: its merge commit is not in the changes since tag "%s".', $pullRequest->number, $tag->name),
                    OutputInterface::VERBOSITY_VERBOSE,
                );
                continue;
            }

            $pullRequestsInRelease[] = $pullRequest;
        }

        if ([] === $pullRequestsInRelease) {
            $message = null === $tag
                ? sprintf('No eligible pull requests match the branch snapshot "%s" on branch "%s". Run with -v to see why pull requests were skipped.', $branchSha, $branch->name)
                : sprintf('No eligible pull requests match the changes since tag "%s" on branch "%s". Run with -v to see why pull requests were skipped.', $tag->name, $branch->name);
            throw new RuntimeException($message);
        }

        $nextVersion = null === $tag
            ? $this->config->initialVersion()
            : $this->config->determineNextVersion($tag, $pullRequestsInRelease);

        $nextVersion = match ($this->config->tagPrefix()) {
            TagPrefix::Inherit => $nextVersion,
            TagPrefix::V => $nextVersion->withPrefix('v'),
            TagPrefix::None => $nextVersion->withPrefix(''),
        };

        if (null !== $prereleaseIdentifier) {
            $nextVersion = $this->nextPrereleaseVersion($nextVersion, $prereleaseIdentifier, $allTags);
        }

        $this->config->validateVersionForBranch($branch, $nextVersion);

        foreach ($allTags as $tag) {
            if ($tag->name === (string) $nextVersion) {
                throw new RuntimeException(sprintf('Tag "%s" already exists in repository "%s".', $nextVersion, $repository));
            }
        }

        $releaseNotes = $this->generateReleaseNotes($template, new TemplateData(
            $nextVersion,
            $repository,
            $pullRequestsInRelease,
            $this->groupedPullRequests($pullRequestsInRelease, $this->config->pullRequestGroups(), $this->config->fallbackGroup()),
            $this->getNewContributors($allPullRequests, $pullRequestsInRelease),
            $this->getApplication()?->getVersion(),
        ));

        /** @var ?string */
        $name = $input->getOption('name') ?? (string) $nextVersion;

        /** @var bool */
        $draft = $input->getOption('draft');
        $releaseType = match (true) {
            $draft && null !== $prereleaseIdentifier => 'draft prerelease',
            $draft => 'draft release',
            null !== $prereleaseIdentifier => 'prerelease',
            default => 'release',
        };

        /** @var bool */
        $dryRun = $input->getOption('dry-run');
        if ($input->isInteractive() && !$input->getOption('no-edit')) {
            if (Process::isTtySupported()) {
                $releaseNotes = $this->editReleaseNotes($releaseNotes, $this->config->editor());
            } elseif (!$dryRun) {
                // Keep the notes visible alongside the confirmation prompt if stdout is redirected.
                $reviewOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
                $reviewOutput->writeln('<comment>Interactive editor unavailable. Review the generated release notes below.</comment>');
                $reviewOutput->writeln($releaseNotes, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($dryRun) {
            $this->validateRelease($input, $output, $repository, $branch, $nextVersion, $branchSha);
            $output->writeln(sprintf('Would create %s "%s" with tag "%s" in "%s".', $releaseType, $name, $nextVersion, $repository));
            $output->writeln('Release notes:');
            $output->writeln($releaseNotes, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        $prompt = sprintf(
            'You are about to create the %s "%s" for tag "%s" in repository "%s". Do you want to continue? (Y/n)',
            $releaseType,
            $name,
            $nextVersion,
            $repository,
        );
        if (!$this->confirmRelease($input, $output, $prompt)) {
            $output->writeln('Aborting.');

            return self::ABORTED;
        }

        $this->validateRelease($input, $output, $repository, $branch, $nextVersion, $branchSha);

        try {
            $release = $this->gitHubClient->createRelease($repository, $branch, $nextVersion, $releaseNotes, $name, $draft, null !== $prereleaseIdentifier, $branchSha);
        } catch (TagCreationException $e) {
            throw new RuntimeException(sprintf('Tag "%s" creation in repository "%s" could not be confirmed. The tag may already exist. GitHub release creation was not attempted. Inspect tags (%s/tags) and releases, including drafts (%s/releases), before deleting the tag or retrying. An existing stable tag will be treated as a previous release on retry. Only if it is an orphaned tag from this attempt, remove it with: imbo-releaser %s --repository %s --tag-only -- %s', $nextVersion, $repository, $repository->url(), $repository->url(), DeleteRelease::NAME, escapeshellarg((string) $repository), escapeshellarg((string) $nextVersion)), previous: $e);
        } catch (ReleaseCreationException $e) {
            throw new RuntimeException(sprintf('Tag "%s" was created in repository "%s", but GitHub release creation could not be confirmed. The release may already exist. Inspect releases, including drafts, before deleting the tag or retrying: %s/releases (or imbo-releaser %s --repository %s).', $nextVersion, $repository, $repository->url(), ListReleases::NAME, escapeshellarg((string) $repository)), previous: $e);
        }

        $output->writeln(sprintf('Release created: <info>%s</info>', $release->htmlUrl));

        return self::SUCCESS;
    }

    private function validateRelease(InputInterface $input, OutputInterface $output, Repository $repository, Branch $branch, Version $version, string $commitSha): void
    {
        if ($input->getOption('skip-pre-release-checks')) {
            $output->writeln('<comment>Skipping configured pre-release checks (--skip-pre-release-checks).</comment>');

            return;
        }

        $this->config->validateRelease($repository, $branch, $version, $commitSha);
    }

    private function confirmRelease(InputInterface $input, OutputInterface $output, string $prompt): bool
    {
        if (!$input->isInteractive()) {
            return true;
        }

        // A blank line reaches the normalizer with the null default; EOF throws instead.
        $question = (new Question($prompt, null))
            ->setNormalizer(static fn (mixed $answer): bool => null === $answer || (is_string($answer) && 1 === preg_match('/^y/i', $answer)));

        try {
            return true === (new QuestionHelper())->ask($input, $output, $question);
        } catch (MissingInputException) {
            return false;
        }
    }

    /**
     * Get a list of new contributors.
     *
     * Check all merged pull requests in the repository, regardless of branch, title, or filters.
     * Contributors with a pull request outside this release are excluded. For new contributors,
     * use their earliest merged pull request in the release and sort by username. Pull requests
     * without an author cannot identify a new contributor.
     *
     * @param list<PullRequest>        $pullRequests
     * @param list<ReleasePullRequest> $pullRequestsInRelease
     *
     * @return array<string,ReleasePullRequest> an associative array where the keys are the GitHub usernames of the new contributors and the values are the first pull request merged by the contributor
     */
    private function getNewContributors(array $pullRequests, array $pullRequestsInRelease): array
    {
        usort($pullRequestsInRelease, static fn (ReleasePullRequest $a, ReleasePullRequest $b): int => $b->mergedAt <=> $a->mergedAt);

        $releaseNumbers = [];
        $newContributors = [];
        foreach ($pullRequestsInRelease as $pullRequest) {
            $releaseNumbers[$pullRequest->number] = true;
            if (null !== $pullRequest->user) {
                $newContributors[$pullRequest->user->login] = $pullRequest;
            }
        }

        foreach ($pullRequests as $pullRequest) {
            if (null !== $pullRequest->user && !isset($releaseNumbers[$pullRequest->number])) {
                unset($newContributors[$pullRequest->user->login]);
            }
        }

        ksort($newContributors);

        return $newContributors;
    }

    /**
     * Prompt the user to select a GitHub branch.
     *
     * @throws RuntimeException
     */
    private function selectBranch(Repository $repository, InputInterface $input, OutputInterface $output): Branch
    {
        $progress = new ProgressIndicator($output);
        $progress->start('Fetching branches...');

        $branches = [];
        foreach ($this->gitHubClient->getBranches($repository) as $branch) {
            $progress->advance();
            if (!$this->config->filterBranch($branch)) {
                continue;
            }

            $branches[] = $branch;
        }

        $progress->finish('Fetched branches');

        if ([] === $branches) {
            throw new RuntimeException('No valid branches found in the repository. Either add a branch, or override the filterBranch method in your config.');
        }

        if (1 === count($branches)) {
            $output->writeln(sprintf('Only one branch available (<info>%s</info>)', $branches[0]->name));

            return $branches[0];
        }

        $question =
            (new ChoiceQuestion('Select the branch you want to create a release for: ', $branches))
            ->setMaxAttempts(self::MAX_QUESTION_ATTEMPTS)
            ->setErrorMessage('"%s" is not a valid branch.');

        try {
            /** @var Branch */
            return (new QuestionHelper())->ask($input, $output, $question);
        } catch (Throwable $e) {
            throw new InvalidArgumentException($e->getMessage(), self::INVALID, $e);
        }
    }

    /**
     * @return list<ReleaseTag>
     */
    private function getTags(Repository $repository, OutputInterface $output): array
    {
        $progress = new ProgressIndicator($output);
        $progress->start('Fetching tags...');

        $tags = [];
        foreach ($this->gitHubClient->getTags($repository) as $tag) {
            $progress->advance();
            try {
                $releaseTag = ReleaseTag::fromTag($tag);
            } catch (InvalidArgumentException) {
                continue;
            }

            $tags[] = $releaseTag;
        }

        $progress->finish('Fetched tags');

        return $tags;
    }

    /**
     * @param list<ReleaseTag> $tags
     *
     * @return array{?ReleaseTag, iterable<string>}
     */
    private function getReleaseRange(Repository $repository, Branch $branch, string $branchSha, array $tags, OutputInterface $output): array
    {
        while (null !== ($tag = $this->config->getLatestTagForBranch($branch, $tags))) {
            $commits = $this->gitHubClient->getCommitShasSinceAncestor($repository, $tag->sha, $branchSha);
            if (null !== $commits) {
                return [$tag, $commits];
            }

            $remainingTags = array_values(array_filter($tags, static fn (ReleaseTag $candidate): bool => $candidate->sha !== $tag->sha));
            if ($remainingTags === $tags) {
                throw new RuntimeException(sprintf('The configured getLatestTagForBranch() selected tag "%s", which is not reachable from the branch snapshot and does not match a remaining candidate. Update the configuration to select from the supplied tags.', $tag->name));
            }

            $output->writeln(sprintf('Skipping tag "%s": its commit is not reachable from branch snapshot "%s".', $tag->name, $branchSha), OutputInterface::VERBOSITY_VERBOSE);
            $tags = $remainingTags;
        }

        return [null, $this->gitHubClient->getCommitShas($repository, $branchSha)];
    }

    /**
     * @param list<ReleaseTag> $tags
     */
    private function nextPrereleaseVersion(Version $version, string $identifier, array $tags): Version
    {
        $number = 0;
        foreach ($tags as $tag) {
            if (Version::EQUAL !== $tag->version->compareTo($version)) {
                continue;
            }

            $number = max($number, $tag->version->prereleaseNumber($identifier) ?? 0);
        }

        if (PHP_INT_MAX === $number) {
            throw new RuntimeException(sprintf('Cannot increment prerelease sequence beyond the maximum supported integer (%d) for version "%s" and identifier "%s".', PHP_INT_MAX, $version, $identifier));
        }

        return $version->withPrerelease($identifier, $number + 1);
    }

    /**
     * Get all merged pull requests and the eligible pull requests for the given branch.
     *
     * The returned pull requests are sorted by creation date in descending order.
     *
     * @return array{list<PullRequest>,list<ReleasePullRequest>}
     *
     * @throws RuntimeException
     */
    private function getMergedPullRequests(Branch $branch, Repository $repository, OutputInterface $output): array
    {
        $progress = new ProgressIndicator($output);
        $progress->start('Fetching pull requests...');

        $allPullRequests = [];
        $pullRequests = [];
        $mergedCount = 0;
        foreach ($this->gitHubClient->getAllMergedPullRequests($repository) as $pullRequest) {
            $allPullRequests[] = $pullRequest;
            $progress->advance();
            if ($pullRequest->baseRef !== $branch->name) {
                continue;
            }

            ++$mergedCount;
            try {
                $releasePullRequest = ReleasePullRequest::fromPullRequest($pullRequest);
            } catch (InvalidArgumentException) {
                $output->writeln(sprintf('Skipping pull request #%d: its title or body is not a valid Conventional Commit message.', $pullRequest->number), OutputInterface::VERBOSITY_VERBOSE);
                continue;
            }

            if (!$this->config->filterPullRequest($releasePullRequest)) {
                $output->writeln(sprintf('Skipping pull request #%d: excluded by filterPullRequest() in the configuration.', $pullRequest->number), OutputInterface::VERBOSITY_VERBOSE);
                continue;
            }

            $pullRequests[] = $releasePullRequest;
        }

        $progress->finish('Fetched pull requests');

        if (0 === $mergedCount) {
            throw new RuntimeException(sprintf('No merged pull requests were returned for branch "%s" in repository "%s". Merge a pull request into this branch before creating a release.', $branch->name, $repository));
        }

        if ([] === $pullRequests) {
            throw new RuntimeException('No eligible pull requests remain: all were excluded by the configuration or have invalid Conventional Commit messages. Run with -v to see why each pull request was skipped.');
        }

        return [$allPullRequests, $pullRequests];
    }

    /**
     * @param list<ReleasePullRequest>   $pullRequests
     * @param array<string,list<string>> $groups
     *
     * @return array<string,list<ReleasePullRequest>>
     */
    private function groupedPullRequests(array $pullRequests, array $groups, string $fallbackGroup): array
    {
        $groupsByType = [];
        foreach ($groups as $name => $types) {
            foreach ($types as $type) {
                $groupsByType[strtolower($type)] = $name;
            }
        }

        $groupedPullRequests = array_fill_keys([...array_keys($groups), $fallbackGroup], []);
        foreach ($pullRequests as $pullRequest) {
            $type = strtolower($pullRequest->message->getType()->toString());
            $groupedPullRequests[$groupsByType[$type] ?? $fallbackGroup][] = $pullRequest;
        }

        return array_filter($groupedPullRequests);
    }

    /**
     * @throws RuntimeException
     */
    private function generateReleaseNotes(string $template, TemplateData $data): string
    {
        $twig = new Environment(new FilesystemLoader(dirname($template)), ['autoescape' => false]);

        try {
            return $twig->render(basename($template), $data->toContext());
        } catch (TwigError $e) {
            throw new RuntimeException(sprintf('Failed to render release notes template "%s": %s', $template, $e->getMessage()), previous: $e);
        }
    }

    /**
     * @throws RuntimeException
     */
    private function editReleaseNotes(string $releaseNotes, string $defaultEditor): string
    {
        $editor = getenv('VISUAL') ?: getenv('EDITOR') ?: $defaultEditor;
        $tmpFile = tempnam(sys_get_temp_dir(), 'release_notes_');
        if (false === $tmpFile) {
            throw new RuntimeException('Failed to create a temporary file for editing release notes.');
        }

        try {
            if (false === file_put_contents($tmpFile, $releaseNotes)) {
                throw new RuntimeException('Failed to write release notes to temporary file.');
            }

            $process = Process::fromShellCommandline($editor.' '.escapeshellarg($tmpFile));
            $process->setTimeout(null);
            $process->setTty(true);

            try {
                $process->mustRun();
            } catch (ProcessFailedException $e) {
                throw new RuntimeException(sprintf('Editor exited with code %d', $process->getExitCode() ?? -1), 0, $e);
            }

            $contents = file_get_contents($tmpFile);
            if (false === $contents) {
                throw new RuntimeException('Failed to read edited release notes from temporary file.');
            }

            return $contents;
        } finally {
            is_file($tmpFile) && unlink($tmpFile);
        }
    }
}
