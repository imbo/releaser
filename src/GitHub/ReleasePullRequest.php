<?php declare(strict_types=1);

namespace ImboReleaser\GitHub;

use DateTimeImmutable;
use ImboReleaser\Exception\InvalidArgumentException;
use Ramsey\ConventionalCommits\Exception\InvalidCommitMessage;
use Ramsey\ConventionalCommits\Message;
use Ramsey\ConventionalCommits\Parser;

use function sprintf;

final readonly class ReleasePullRequest
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public int $number,
        public ?User $user,
        public DateTimeImmutable $mergedAt,
        public Message $message,
        public string $baseRef,
        public array $labels = [],
        public ?string $mergeCommitSha = null,
    ) {
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function fromPullRequest(PullRequest $pullRequest): self
    {
        try {
            $message = (new Parser())->parse($pullRequest->rawMessage);
        } catch (InvalidCommitMessage $e) {
            throw new InvalidArgumentException(sprintf('Pull request #%d does not have a valid Conventional Commit message.', $pullRequest->number), previous: $e);
        }

        return new self(
            $pullRequest->number,
            $pullRequest->user,
            $pullRequest->mergedAt,
            $message,
            $pullRequest->baseRef,
            $pullRequest->labels,
            $pullRequest->mergeCommitSha,
        );
    }
}
