<?php declare(strict_types=1);

namespace ImboReleaser;

use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\Branch;
use ImboReleaser\GitHub\ReleasePullRequest;
use ImboReleaser\GitHub\ReleaseTag;
use ImboReleaser\GitHub\Repository;

interface ConfigInterface
{
    /**
     * Get the initial version.
     *
     * Used when getLatestTagForBranch() finds no previous tag for the selected branch.
     * By default, only matching stable tags are considered, after applying filterTag().
     */
    public function initialVersion(): Version;

    /**
     * Choose whether to keep the calculated version's prefix, replace it with a lowercase v, or
     * remove it.
     */
    public function tagPrefix(): TagPrefix;

    /**
     * Get the GitHub repository to use for the release process, in the format "owner/repo". If null
     * is returned, the user must specify a repository manually or by using the CLI option.
     */
    public function gitHubRepository(): ?string;

    /**
     * Get the branch to use for the release process. If null is returned, the user must select a
     * branch interactively or by using the CLI option.
     */
    public function branch(): ?string;

    /**
     * Determine whether a branch should be included in the release process.
     */
    public function filterBranch(Branch $branch): bool;

    /**
     * Determine whether a valid release tag belongs to the release stream being created.
     *
     * Tags excluded by this filter are not considered when choosing the previous release. They
     * still prevent reuse of an existing tag name and are considered for prerelease numbering.
     */
    public function filterTag(ReleaseTag $tag): bool;

    /**
     * Determine whether a release pull request should be included in the release process.
     */
    public function filterPullRequest(ReleasePullRequest $pullRequest): bool;

    /**
     * Determine the version of the next release.
     *
     * @param list<ReleasePullRequest> $pullRequests
     */
    public function determineNextVersion(ReleaseTag $currentTag, array $pullRequests): Version;

    /**
     * Reject a version that is incompatible with the selected branch's release line.
     *
     * Called for initial releases, subsequent releases, and prereleases, including dry runs. Return
     * normally to accept the version, or throw RuntimeException with an actionable message to
     * reject it and stop release creation before any tag or release is created.
     *
     * @throws RuntimeException if the version is incompatible with the branch's release line
     */
    public function validateVersionForBranch(Branch $branch, Version $version): void;

    /**
     * Return normally to accept the release, or throw RuntimeException to reject it.
     *
     * Unless skipped with --skip-pre-release-checks, called once after confirmation, immediately
     * before tag creation. For dry runs, called before the preview without confirmation. The commit
     * SHA is the pinned snapshot used for release calculation and tag creation, not necessarily
     * the current branch head.
     *
     * Checks must be read-only, should use bounded timeouts, and should fail rather than wait
     * indefinitely when prerequisites are missing or still running.
     *
     * @throws RuntimeException if the release is not ready
     */
    public function validateRelease(Repository $repository, Branch $branch, Version $version, string $commitSha): void;

    /**
     * Get the latest version for a given branch.
     *
     * Override this when your tag-prefix convention requires different maintenance branch matching.
     * The command may call this again with fewer candidates after rejecting an unreachable tag.
     *
     * @param list<ReleaseTag> $tags
     */
    public function getLatestTagForBranch(Branch $branch, array $tags): ?ReleaseTag;

    /**
     * Get the template to use for the release notes.
     */
    public function template(): string;

    /**
     * Get the pull request groups for the release process.
     *
     * The keys of the array represent the group names that will be used in the release notes, and
     * the values are lists of pull request types (e.g., "feat", "fix") that belong to each group.
     * The ordering of the keys in the array determines the order of the groups in the release
     * notes. Pull requests that don't match any of the types defined in the groups will be placed
     * in a fallback group, which can be defined using the `fallbackGroup()` method.
     *
     * @return array<string,list<string>>
     */
    public function pullRequestGroups(): array;

    /**
     * The name of the group to use for pull requests that don't match any of the groups defined in
     * `pullRequestGroups()`.
     */
    public function fallbackGroup(): string;

    /**
     * Get the editor to use for editing release notes. This can be overridden by setting the
     * `VISUAL` or `EDITOR` environment variables.
     */
    public function editor(): string;
}
