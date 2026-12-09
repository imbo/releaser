<?php declare(strict_types=1);

namespace ImboReleaser\GitHub;

use DateMalformedStringException;
use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Header;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\ReleaseCreationException;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\Exception\TagCreationException;
use ImboReleaser\Version;
use JsonException;
use Psr\Http\Message\ResponseInterface;

use function array_key_exists;
use function gettype;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function sprintf;
use function str_ends_with;

use const JSON_BIGINT_AS_STRING;
use const JSON_OBJECT_AS_ARRAY;
use const JSON_THROW_ON_ERROR;

final readonly class Client
{
    /**
     * @param ClientInterface $httpClient an HTTP client to use for making API requests
     */
    public function __construct(private ClientInterface $httpClient)
    {
    }

    /**
     * Get all branches for the given repository.
     *
     * @see https://docs.github.com/en/rest/branches/branches?apiVersion=2026-03-10#list-branches
     *
     * @return iterable<Branch>
     */
    public function getBranches(Repository $repository): iterable
    {
        return $this->fetchPaginated(
            sprintf('%s/branches?per_page=100', $this->repositoryPath($repository)),
            Branch::fromAPI(...),
        );
    }

    /**
     * Get all releases for the given repository.
     *
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#list-releases
     *
     * @return iterable<Release>
     */
    public function getReleases(Repository $repository): iterable
    {
        return $this->fetchPaginated(
            sprintf('%s/releases?per_page=100', $this->repositoryPath($repository)),
            Release::fromAPI(...),
        );
    }

    /**
     * Get all tags for the given repository.
     *
     * @see https://docs.github.com/en/rest/repos/repos?apiVersion=2026-03-10#list-repository-tags
     *
     * @return iterable<Tag>
     */
    public function getTags(Repository $repository): iterable
    {
        return $this->fetchPaginated(
            sprintf('%s/tags?per_page=100', $this->repositoryPath($repository)),
            Tag::fromAPI(...),
        );
    }

    /**
     * Get merged pull requests across all branches in the given repository.
     *
     * Drafts and pull requests missing a merged timestamp are skipped. Pull requests with missing
     * authors are preserved so their changes still affect release calculation.
     *
     * The returned pull requests use GitHub's creation-date descending order.
     *
     * @see https://docs.github.com/en/graphql/reference/repos#object-repository
     * @see https://docs.github.com/en/graphql/reference/pulls#object-pullrequest
     *
     * @return iterable<PullRequest>
     */
    public function getAllMergedPullRequests(Repository $repository): iterable
    {
        $query = <<<'GRAPHQL'
        query MergedPullRequests($owner: String!, $name: String!, $cursor: String) {
          repository(owner: $owner, name: $name) {
            pullRequests(states: MERGED, orderBy: {field: CREATED_AT, direction: DESC}, first: 100, after: $cursor) {
              nodes {
                number
                title
                body
                mergedAt
                isDraft
                baseRefName
                author { __typename login }
                mergeCommit { oid }
                labels(first: 100) {
                  nodes { name }
                  pageInfo { hasNextPage endCursor }
                }
              }
              pageInfo { hasNextPage endCursor }
            }
          }
        }
        GRAPHQL;

        $cursor = null;
        do {
            $data = $this->queryRepository($repository, $query, ['cursor' => $cursor]);
            [$nodes, $cursor] = $this->graphQLPage($data['pullRequests'] ?? null, 'pull requests', $cursor);
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    throw new RuntimeException('Invalid pull request in GitHub GraphQL response.');
                }

                $author = $node['author'] ?? null;
                if (false !== ($node['isDraft'] ?? false) || null === ($node['mergedAt'] ?? null)) {
                    continue;
                }

                $login = is_array($author) ? ($author['login'] ?? null) : null;
                // Preserve the REST login used by configuration filters and release notes.
                if (is_array($author) && 'Bot' === ($author['__typename'] ?? null) && is_string($login) && !str_ends_with($login, '[bot]')) {
                    $login .= '[bot]';
                }

                $number = $node['number'] ?? null;
                if (!is_int($number) || !array_key_exists('mergeCommit', $node)) {
                    throw new RuntimeException('Missing pull request number or merge commit data in GitHub GraphQL response.');
                }

                $mergeCommit = $node['mergeCommit'];
                $sha = is_array($mergeCommit) ? ($mergeCommit['oid'] ?? null) : null;
                if (null !== $mergeCommit && (!is_string($sha) || '' === $sha)) {
                    throw new RuntimeException(sprintf('Invalid merge commit ID for pull request #%d in "%s".', $number, $repository));
                }

                yield PullRequest::fromAPI([
                    'number' => $number,
                    'title' => $node['title'] ?? null,
                    'body' => $node['body'] ?? null,
                    'merged_at' => $node['mergedAt'],
                    'base' => ['ref' => $node['baseRefName'] ?? null],
                    'user' => null === $author ? null : ['login' => $login],
                    'merge_commit_sha' => $sha,
                    'labels' => $this->getPullRequestLabels($repository, $number, $node['labels'] ?? null),
                ]);
            }
        } while (null !== $cursor);
    }

    /**
     * @return list<array{name:string}>
     */
    private function getPullRequestLabels(Repository $repository, int $number, mixed $connection): array
    {
        $query = <<<'GRAPHQL'
        query PullRequestLabels($owner: String!, $name: String!, $number: Int!, $cursor: String!) {
          repository(owner: $owner, name: $name) {
            pullRequest(number: $number) {
              labels(first: 100, after: $cursor) {
                nodes { name }
                pageInfo { hasNextPage endCursor }
              }
            }
          }
        }
        GRAPHQL;

        $description = sprintf('labels for pull request #%d', $number);
        $labels = [];
        $cursor = null;
        while (true) {
            [$nodes, $cursor] = $this->graphQLPage($connection, $description, $cursor);
            foreach ($nodes as $node) {
                $name = is_array($node) ? ($node['name'] ?? null) : null;
                if (!is_string($name)) {
                    throw new RuntimeException(sprintf('Invalid label for pull request #%d in GitHub GraphQL response.', $number));
                }

                $labels[] = ['name' => $name];
            }

            if (null === $cursor) {
                return $labels;
            }

            $data = $this->queryRepository($repository, $query, ['number' => $number, 'cursor' => $cursor]);
            $pullRequest = $data['pullRequest'] ?? null;
            $connection = is_array($pullRequest) ? ($pullRequest['labels'] ?? null) : null;
        }
    }

    /**
     * @see https://docs.github.com/en/graphql/guides/using-pagination-in-the-graphql-api
     *
     * @return array{list<mixed>, ?string}
     */
    private function graphQLPage(mixed $connection, string $description, ?string $previousCursor): array
    {
        $nodes = is_array($connection) ? ($connection['nodes'] ?? null) : null;
        $pageInfo = is_array($connection) ? ($connection['pageInfo'] ?? null) : null;
        $hasNextPage = is_array($pageInfo) ? ($pageInfo['hasNextPage'] ?? null) : null;
        if (!is_array($nodes) || !array_is_list($nodes) || !is_bool($hasNextPage)) {
            throw new RuntimeException(sprintf('Invalid page of %s in GitHub GraphQL response.', $description));
        }

        if (!$hasNextPage) {
            return [$nodes, null];
        }

        $cursor = $pageInfo['endCursor'] ?? null;
        if (!is_string($cursor) || '' === $cursor || $cursor === $previousCursor) {
            throw new RuntimeException(sprintf('Invalid pagination cursor for %s in GitHub GraphQL response.', $description));
        }

        return [$nodes, $cursor];
    }

    /**
     * @param array<string, int|string|null> $variables
     *
     * @return array<mixed>
     */
    private function queryRepository(Repository $repository, string $query, array $variables): array
    {
        try {
            $response = $this->httpClient->request('POST', '/graphql', [
                'json' => [
                    'query' => $query,
                    'variables' => ['owner' => $repository->owner, 'name' => $repository->repo, ...$variables],
                ],
            ]);
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to query pull requests for "%s", got: "%s"', $repository, $this->responseStatus($e)), previous: $e);
        }

        $data = $this->responseToArray($response);
        $errors = $data['errors'] ?? [];
        if ([] !== $errors) {
            $firstError = is_array($errors) ? ($errors[0] ?? null) : null;
            $message = is_array($firstError) ? ($firstError['message'] ?? null) : null;
            throw new RuntimeException(sprintf('Failed to query pull requests for "%s": %s', $repository, is_string($message) ? $message : 'Unknown GraphQL error.'));
        }

        $result = $data['data'] ?? null;
        $repositoryData = is_array($result) ? ($result['repository'] ?? null) : null;
        if (!is_array($repositoryData)) {
            throw new RuntimeException(sprintf('Missing repository data when querying pull requests for "%s".', $repository));
        }

        return $repositoryData;
    }

    /**
     * Get all commits reachable from head, following all pages.
     *
     * @see https://docs.github.com/en/rest/commits/commits?apiVersion=2026-03-10#list-commits
     *
     * @return iterable<string>
     *
     * @throws RuntimeException
     */
    public function getCommitShas(Repository $repository, string $head): iterable
    {
        return $this->fetchPaginated(
            sprintf('%s/commits?sha=%s&per_page=100', $this->repositoryPath($repository), rawurlencode($head)),
            static function (array $commit): string {
                if (!is_string($commit['sha'] ?? null) || '' === $commit['sha']) {
                    throw new RuntimeException('Missing or invalid commit "sha" in GitHub commits response.');
                }

                return $commit['sha'];
            },
        );
    }

    /**
     * Get commits reachable from head but not from base, following all comparison pages.
     *
     * @see https://docs.github.com/en/rest/commits/commits?apiVersion=2026-03-10#compare-two-commits
     *
     * @return iterable<string>
     *
     * @throws RuntimeException
     */
    public function getCommitShasBetween(Repository $repository, string $base, string $head): iterable
    {
        [$data, $nextUrl] = $this->getJsonAsArray($this->comparisonUrl($repository, $base, $head));

        yield from $this->comparisonCommitShas($data, $nextUrl);
    }

    /**
     * Get commits after an ancestor of head, or null if base is not reachable from head.
     *
     * @return iterable<string>|null
     */
    public function getCommitShasSinceAncestor(Repository $repository, string $base, string $head): ?iterable
    {
        try {
            [$data, $nextUrl] = $this->getJsonAsArray($this->comparisonUrl($repository, $base, $head));
        } catch (RuntimeException $e) {
            $previous = $e->getPrevious();
            if ($previous instanceof ResponseException && 404 === $previous->getResponse()->getStatusCode()) {
                $error = json_decode((string) $previous->getResponse()->getBody(), true);
                $message = is_array($error) ? ($error['message'] ?? null) : null;
                if (is_string($message) && str_starts_with($message, 'No common ancestor between ')) {
                    return null;
                }
            }

            throw $e;
        }

        return match ($data['status'] ?? null) {
            'ahead', 'identical' => $this->comparisonCommitShas($data, $nextUrl),
            'behind', 'diverged' => null,
            default => throw new RuntimeException('Missing or invalid "status" in GitHub comparison response.'),
        };
    }

    private function comparisonUrl(Repository $repository, string $base, string $head): string
    {
        return sprintf('%s/compare/%s...%s?per_page=100', $this->repositoryPath($repository), rawurlencode($base), rawurlencode($head));
    }

    /**
     * @param array<mixed> $data
     *
     * @return iterable<string>
     */
    private function comparisonCommitShas(array $data, ?string $nextUrl): iterable
    {
        while (true) {
            $commits = $data['commits'] ?? null;
            if (!is_array($commits) || !array_is_list($commits)) {
                throw new RuntimeException('Missing or invalid "commits" in GitHub comparison response.');
            }

            foreach ($commits as $commit) {
                if (!is_array($commit) || !is_string($commit['sha'] ?? null) || '' === $commit['sha']) {
                    throw new RuntimeException('Missing or invalid commit "sha" in GitHub comparison response.');
                }

                yield $commit['sha'];
            }

            if (null === $nextUrl) {
                return;
            }

            [$data, $nextUrl] = $this->getJsonAsArray($nextUrl);
        }
    }

    /**
     * Get the commit timestamp for a given SHA in the specified repository.
     *
     * @see https://docs.github.com/en/rest/git/commits?apiVersion=2026-03-10#get-a-commit-object
     *
     * @throws RuntimeException
     */
    public function getShaDateTime(Repository $repository, string $sha): DateTimeImmutable
    {
        try {
            $response = $this->httpClient->request('GET', sprintf('%s/git/commits/%s', $this->repositoryPath($repository), $sha));
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to get commit data for "%s", got: "%s"', $sha, $this->responseStatus($e)), previous: $e);
        }

        $data = $this->responseToArray($response);

        $committer = $data['committer'] ?? null;
        if (!is_array($committer)) {
            throw new RuntimeException(sprintf('Missing required "committer" key for commit "%s"', $sha));
        }

        $dateString = $committer['date'] ?? null;
        if (!is_string($dateString)) {
            throw new RuntimeException(sprintf('Missing required "committer.date" key for commit "%s"', $sha));
        }

        try {
            $dateTime = new DateTimeImmutable($dateString);
        } catch (DateMalformedStringException $e) {
            throw new InvalidArgumentException(sprintf('Invalid "committer.date" value: %s', $dateString), previous: $e);
        }

        return $dateTime;
    }

    /**
     * Create a GitHub release.
     *
     * Supply a commit SHA to tag a previously resolved snapshot instead of the current branch head.
     *
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#create-a-release
     */
    public function createRelease(Repository $repository, Branch $branch, Version $version, string $releaseNotes, ?string $name = null, bool $draft = false, bool $prerelease = false, ?string $commitSha = null): Release
    {
        $commitSha ??= $this->getBranchSha($repository, $branch);

        $this->createAnnotatedTag($repository, $commitSha, $version, $releaseNotes);

        try {
            $response = $this->httpClient->request('POST', sprintf('%s/releases', $this->repositoryPath($repository)), [
                'json' => [
                    'tag_name' => (string) $version,
                    'name' => $name ?? (string) $version,
                    'body' => $releaseNotes,
                    'generate_release_notes' => false,
                    'draft' => $draft,
                    'prerelease' => $prerelease,
                    // Let GitHub consider creation date and SemVer for maintenance releases too.
                    'make_latest' => 'legacy',

                    // 'discussion_category_name' => '...',
                ],
            ]);
        } catch (TransferException $e) {
            throw new ReleaseCreationException(sprintf('Failed to create GitHub release for version "%s", got: "%s"', $version, $this->responseStatus($e)), previous: $e);
        }

        try {
            return Release::fromAPI($this->responseToArray($response));
        } catch (RuntimeException|InvalidArgumentException $e) {
            throw new ReleaseCreationException(sprintf('Invalid GitHub response when creating release for version "%s".', $version), previous: $e);
        }
    }

    /**
     * Delete a GitHub release, leaving its associated Git tag in place.
     *
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#get-a-release-by-tag-name
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#list-releases
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#delete-a-release
     *
     * @throws RuntimeException
     */
    public function deleteRelease(Repository $repository, Version $version): void
    {
        try {
            $response = $this->httpClient->request('GET', sprintf('%s/releases/tags/%s', $this->repositoryPath($repository), rawurlencode((string) $version)));
        } catch (TransferException $e) {
            if ($e instanceof ResponseException && 404 === $e->getResponse()->getStatusCode()) {
                foreach ($this->getReleases($repository) as $release) {
                    if ($release->draft && $release->tagName === (string) $version) {
                        if (null === $release->id) {
                            throw new RuntimeException(sprintf('Missing required "id" key for release with version "%s"', $version));
                        }

                        $this->deleteReleaseById($repository, $release->id);

                        return;
                    }
                }
            }

            throw new RuntimeException(sprintf('Failed to find release for version "%s", got: "%s"', $version, $this->responseStatus($e)), previous: $e);
        }

        $data = $this->responseToArray($response);
        $releaseId = $data['id'] ?? null;
        if (!is_int($releaseId)) {
            throw new RuntimeException(sprintf('Missing required "id" key for release with version "%s"', $version));
        }

        $this->deleteReleaseById($repository, $releaseId);
    }

    /**
     * Delete a published or draft release by its GitHub ID, leaving its tag in place.
     *
     * @see https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#delete-a-release
     *
     * @throws RuntimeException
     */
    public function deleteReleaseById(Repository $repository, int $releaseId): void
    {
        try {
            $this->httpClient->request('DELETE', sprintf('%s/releases/%d', $this->repositoryPath($repository), $releaseId));
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to delete GitHub release with ID %d in repository "%s", got: "%s"', $releaseId, $repository, $this->responseStatus($e)), previous: $e);
        }
    }

    /**
     * Delete a Git tag reference from the repository.
     *
     * When missing tags are allowed, confirm absence after a 404 or 422 deletion response.
     * Other failures are not treated as missing tags.
     *
     * @see https://docs.github.com/en/rest/git/refs?apiVersion=2026-03-10#delete-a-reference
     *
     * @return bool true if deleted, false if confirmed missing and allowed
     *
     * @throws RuntimeException
     */
    public function deleteTag(Repository $repository, Version $version, bool $allowMissing = false): bool
    {
        try {
            $this->httpClient->request('DELETE', sprintf('%s/git/refs/tags/%s', $this->repositoryPath($repository), rawurlencode((string) $version)));
        } catch (TransferException $e) {
            if ($allowMissing
                && $e instanceof ResponseException
                && in_array($e->getResponse()->getStatusCode(), [404, 422], true)
                && !$this->tagExists($repository, $version)
            ) {
                return false;
            }

            throw new RuntimeException(sprintf('Failed to delete tag reference "%s", got: "%s"', $version, $this->responseStatus($e)), previous: $e);
        }

        return true;
    }

    /**
     * Get the commit SHA for the head of the specified branch in the given repository.
     *
     * @see https://docs.github.com/en/rest/branches/branches?apiVersion=2026-03-10#get-a-branch
     *
     * @throws RuntimeException
     */
    public function getBranchSha(Repository $repository, Branch $branch): string
    {
        try {
            $response = $this->httpClient->request('GET', sprintf('%s/branches/%s', $this->repositoryPath($repository), rawurlencode($branch->name)));
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to request branch data from the GitHub API for branch "%s", got: "%s"', $branch->name, $this->responseStatus($e)), previous: $e);
        }

        $data = $this->responseToArray($response);
        if (!is_array($data['commit'] ?? null) || !is_string($data['commit']['sha'] ?? null)) {
            throw new RuntimeException(sprintf('Missing required "commit.sha" key for branch "%s"', $branch->name));
        }

        return $data['commit']['sha'];
    }

    /**
     * Check whether an exact tag reference exists, without accepting other request failures as absence.
     *
     * @see https://docs.github.com/en/rest/git/refs?apiVersion=2026-03-10#get-a-reference
     *
     * @throws RuntimeException
     */
    private function tagExists(Repository $repository, Version $version): bool
    {
        try {
            $this->httpClient->request('GET', sprintf('%s/git/ref/tags/%s', $this->repositoryPath($repository), rawurlencode((string) $version)));
        } catch (TransferException $e) {
            if ($e instanceof ResponseException && 404 === $e->getResponse()->getStatusCode()) {
                return false;
            }

            throw new RuntimeException(sprintf('Failed to check tag reference "%s", got: "%s"', $version, $this->responseStatus($e)), previous: $e);
        }

        return true;
    }

    /**
     * Create an annotated tag in the specified repository, pointing to the given commit.
     *
     * @see https://docs.github.com/en/rest/git/tags?apiVersion=2026-03-10#create-a-tag-object
     * @see https://docs.github.com/en/rest/git/refs?apiVersion=2026-03-10#create-a-reference
     *
     * @throws RuntimeException
     */
    private function createAnnotatedTag(Repository $repository, string $commitSha, Version $version, string $releaseNotes): void
    {
        try {
            $response = $this->httpClient->request('POST', sprintf('%s/git/tags', $this->repositoryPath($repository)), [
                'json' => [
                    'tag' => (string) $version,
                    'message' => $releaseNotes,
                    'object' => $commitSha,
                    'type' => 'commit',

                    // 'tagger' => ['name' => '...', 'email' => '...'],
                ],
            ]);
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to create tag object for version "%s", got: "%s"', $version, $this->responseStatus($e)), previous: $e);
        }

        $tagData = $this->responseToArray($response);
        if (!isset($tagData['sha']) || !is_string($tagData['sha'])) {
            throw new RuntimeException(sprintf('Missing required "sha" key for tag "%s"', $version));
        }

        try {
            $this->httpClient->request('POST', sprintf('%s/git/refs', $this->repositoryPath($repository)), [
                'json' => [
                    'ref' => sprintf('refs/tags/%s', $version),
                    'sha' => $tagData['sha'],
                ],
            ]);
        } catch (TransferException $e) {
            throw new TagCreationException(sprintf('Failed to create tag reference for version "%s" and sha "%s", got: "%s"', $version, $tagData['sha'], $this->responseStatus($e)), previous: $e);
        }
    }

    /**
     * Fetch paginated results from the GitHub API.
     *
     * This method will automatically follow pagination links provided in the "Link" header of the
     * API response, and yield converted items one by one.
     *
     * @template T
     *
     * @param callable(array<mixed>): T $convertItem
     *
     * @return iterable<T>
     *
     * @throws RuntimeException
     */
    private function fetchPaginated(string $url, callable $convertItem): iterable
    {
        while (null !== $url) {
            [$items, $url] = $this->getJsonAsArray($url);

            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new RuntimeException(sprintf('Expected each item from the GitHub API to be an array, got: "%s"', gettype($item)));
                }

                yield $convertItem($item);
            }
        }
    }

    /**
     * Fetch JSON data as an array from a URL.
     *
     * Returns an array containing the decoded JSON data as the first element, and the URL for the
     * next page of results (if any) as the second element.
     *
     * @return array{0:array<mixed>,1:?string}
     *
     * @throws RuntimeException
     */
    private function getJsonAsArray(string $url): array
    {
        try {
            $response = $this->httpClient->request('GET', $url);
        } catch (TransferException $e) {
            throw new RuntimeException(sprintf('Failed to request data from the GitHub API, got: "%s"', $this->responseStatus($e)), previous: $e);
        }

        return [$this->responseToArray($response), $this->getNextUrl($response)];
    }

    /**
     * Get the URL for the next page of results from the "Link" header, if available.
     */
    private function getNextUrl(ResponseInterface $response): ?string
    {
        $header = $response->getHeaderLine('Link');

        /** @var list<array<string>> */
        $links = Header::parse($header);
        foreach ($links as $link) {
            if (array_key_exists('rel', $link) && 'next' === $link['rel']) {
                return trim((string) $link[0], '<>');
            }
        }

        return null;
    }

    /**
     * Convert a GitHub API response to an array.
     *
     * @return array<mixed>
     *
     * @throws RuntimeException
     */
    private function responseToArray(ResponseInterface $response): array
    {
        try {
            $data = json_decode((string) $response->getBody(), flags: JSON_THROW_ON_ERROR | JSON_OBJECT_AS_ARRAY | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            throw new RuntimeException(sprintf('Failed to decode response body: "%s"', $e->getMessage()), previous: $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException(sprintf('Expected an array, got: "%s"', gettype($data)));
        }

        return $data;
    }

    private function repositoryPath(Repository $repository): string
    {
        return sprintf('/repos/%s/%s', rawurlencode($repository->owner), rawurlencode($repository->repo));
    }

    private function responseStatus(TransferException $exception): string
    {
        if (!$exception instanceof ResponseException) {
            return 'no response';
        }

        $response = $exception->getResponse();

        return sprintf('%d %s', $response->getStatusCode(), $response->getReasonPhrase());
    }
}
