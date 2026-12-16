# Configuration

## Generate a configuration

Run `imbo-releaser init` to generate `.imbo-releaser.dist.php` in the current directory. You can commit this file to share it with your team.

The command asks for the GitHub repository, the default release branch, and an optional initial version. If the local Git `origin` points to GitHub, the command suggests that repository.

Enter a branch such as `main` to save it as the default, or press Enter to leave it unset and choose a branch at release time. With `--no-interaction`, omit `--branch` to leave it unset. Leave the initial version blank to keep the built-in default (`v0.1.0`). An explicit initial version must be a stable version and only applies when there is no matching reachable stable tag.

To generate the file without prompts, supply the repository explicitly:

```bash
imbo-releaser init --no-interaction --repository owner/repo --branch main --initial-version v1.0.0
```

The generated file contains no credentials. Interactive `init` previews the file and asks before writing. If `.imbo-releaser.dist.php` already exists, `init` exits without overwriting it.

## Customize a configuration

To customize behavior, provide a configuration file that returns an instance of `ImboReleaser\ConfigInterface`. The easiest approach is to extend the `ImboReleaser\Config` class, which holds the default configuration values, and override only what you need:

```php
<?php declare(strict_types=1);

use ImboReleaser\Config;

return new class extends Config {
    public function gitHubRepository(): ?string
    {
        return 'myorg/myproject';
    }

    public function branch(): ?string
    {
        return 'main';
    }
};
```

See [`ConfigInterface`](../src/ConfigInterface.php) for the available configuration hooks and [`Config`](../src/Config.php) for their defaults and the protected methods you can override.

## Extending default policies

Override the protected default-provider methods to add to the built-in branch names, excluded usernames, or excluded pull request labels. Call the parent method to retain future defaults:

```php
return new class extends Config {
    protected function usernamesToExclude(): array
    {
        return [
            ...parent::usernamesToExclude(),
            'renovate[bot]',
        ];
    }
};
```

By default, pull requests authored by `dependabot[bot]` and pull requests labelled `skip-release` are excluded. Excluded pull requests are not included in release notes and do not affect the calculated version.

Pull requests whose authors are no longer available still affect version calculation and appear in release notes, but have no author attribution and are not listed as new contributors. Their `user` property is `null` on both `PullRequest` and `ReleasePullRequest`; custom filters and templates should handle this case.

## Where the configuration is loaded from

You can choose a configuration file with the `--config` / `-c` option. Otherwise the application checks the following locations in order and uses the first configuration file it finds:

1. `.imbo-releaser.php` in the current working directory
2. `.imbo-releaser.dist.php` in the current working directory

Only the first file found is used; settings from different files are not combined. If neither file exists, the built-in defaults are used.

Configuration files are executable PHP. Only load files you trust, whether they are discovered automatically or selected with `--config`. The `--repository` option selects the GitHub repository; it does not fetch or select that repository's configuration file.

If a project relies on custom release logic, pass its configuration file explicitly with `--config`. Use an absolute path to select the same file regardless of your working directory.

## Pre-release checks

Override `validateRelease(Repository $repository, Branch $branch, Version $version, string $commitSha): void` in a configuration extending `Config` to add project-specific release checks. The default implementation does nothing. Return normally to accept the release, or throw `ImboReleaser\Exception\RuntimeException` with an actionable message to reject it. A rejected release exits with code `1` without creating a tag or GitHub release.

The hook receives the selected repository and branch, the final calculated version (including any prerelease suffix), and the pinned commit SHA used to calculate the release and create its tag. Check that exact SHA rather than the latest branch head, which may have advanced.

For a real release, the hook runs once after editing and confirmation, immediately before the first GitHub write. Non-interactive releases run it too. For `--dry-run`, it runs once before displaying the preview, without asking for confirmation. Declining confirmation or failing earlier release validation does not run the hook. It also applies to drafts, prereleases, and initial releases.

Checks must be read-only so dry runs remain safe. Give external commands and API requests bounded timeouts, and fail with instructions to retry when a prerequisite is missing, queued, or still running. The tool does not automatically wait or retry the hook.

Pass `--skip-pre-release-checks` to skip the configured hook for a real release or dry run. The command reports that these checks were skipped. This does not bypass built-in validation, such as maintenance-branch version bounds or duplicate-tag detection. Use this explicit override only when you have independently verified that releasing is safe.

Configurations implementing `ConfigInterface` directly must implement `validateRelease()` too; leave its body empty if no checks are needed. Configurations extending `Config` inherit the no-op implementation.

### Example: block releases during a freeze

This check rejects releases when the `RELEASE_FREEZE` environment variable is set to `1`:

```php
<?php declare(strict_types=1);

use ImboReleaser\Config;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\Branch;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\Version;

return new class extends Config {
    public function validateRelease(Repository $repository, Branch $branch, Version $version, string $commitSha): void
    {
        if ('1' === getenv('RELEASE_FREEZE')) {
            throw new RuntimeException('Releases are frozen. Retry after the freeze is lifted.');
        }
    }
};
```

For workflow-based checks, require a successful run for `$commitSha`. Ensure workflows run on the final release commit; a PR-only run may check a different commit, especially after a squash merge.

## Release notes templates

Release notes are generated using [Twig](https://twig.symfony.com/) templates. The default template groups changes by Conventional Commit type and credits the contributors.

The New Contributors section welcomes contributors and links to their first merged pull request. Anyone with a merged pull request outside this release is not listed.

For example, someone is not listed if an earlier pull request was already released, merged into another branch, or left out of the release notes because of its title or the configuration. A later merged pull request outside this release also prevents them from being listed.

Pull request entries include their scopes and mark breaking changes with `!`. Text from `BREAKING CHANGE` or `BREAKING-CHANGE` footers appears beneath the entry, including any migration guidance provided there.

To use a custom template, either override `template()` in your config or pass `--template` on the command line when running `release:create`.

Templates produce Markdown, so characters such as `<`, `>`, and `&` are preserved rather than converted to HTML entities. This keeps code examples and links intact.

### Available template variables

The following variables are available in all templates:

| Variable              | Type                                     | Description                                                                                                                             |
| --------------------- | ---------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| `nextVersion`         | `Version`                                | The next version being released (e.g. `1.2.0`)                                                                                          |
| `repository`          | `Repository`                             | The GitHub repository                                                                                                                   |
| `pullRequests`        | `list<ReleasePullRequest>`               | All filtered pull requests included in this release                                                                                     |
| `groupedPullRequests` | `array<string,list<ReleasePullRequest>>` | Pull requests grouped by their Conventional Commit type label, as defined by `pullRequestGroups()` and `fallbackGroup()` in your config |
| `newContributors`     | `array<string,ReleasePullRequest>`       | Map of username to their first pull request, for contributors making their first contribution in this release                           |
| `releaserVersion`     | `?string`                                | Installed Imbo Releaser version, if available                                                                                           |

## Version calculation

The next version is determined automatically based on the Conventional Commit types of merged pull requests:

| Condition                                                                | Version bump    |
| ------------------------------------------------------------------------ | --------------- |
| Any PR has a breaking change (e.g. `feat!:` or `BREAKING CHANGE` footer) | Major (`X.0.0`) |
| Any PR is a feature (`feat:`)                                            | Minor (`x.Y.0`) |
| Otherwise                                                                | Patch (`x.y.Z`) |

The default policy uses the highest matching stable tag whose commit is reachable from the selected branch snapshot, after applying your tag filter. If the selected tag is unreachable, the command calls `getLatestTagForBranch()` again with the remaining candidates. If no matching reachable stable tag is found, the configured `initialVersion()` is used (default `v0.1.0`). This also applies when only prerelease tags exist.

Tag names are unique across the repository. If the calculated tag already exists, even on a different branch, the command stops before creating a tag or release.

### Tag prefix

By default, `tagPrefix()` returns `TagPrefix::Inherit`. The default version calculation keeps the prefix of the previous release tag, or uses the configured initial version as-is when there is no previous release.

To always use a lowercase `v` for new release tags, override `tagPrefix()` in your configuration:

```php
<?php declare(strict_types=1);

use ImboReleaser\Config;
use ImboReleaser\TagPrefix;

return new class extends Config {
    public function tagPrefix(): TagPrefix
    {
        return TagPrefix::V;
    }
};
```

With `TagPrefix::V`, a breaking change after `2.3.0` produces `v3.0.0`. Return `TagPrefix::None` to omit the prefix: a breaking change after `v2.3.0` then produces `3.0.0`. Both settings keep the existing tag as the previous release and apply to initial releases, prereleases, and `--dry-run` previews.

Configurations that implement `ConfigInterface` directly must define `tagPrefix(): TagPrefix`. Return `TagPrefix::Inherit` to keep the existing behavior. Configurations extending `Config` inherit this default.

### Maintenance branch version bounds

Release versions must stay within the version line named by a maintenance branch:

| Branch names                     | Allowed release versions |
| -------------------------------- | ------------------------ |
| `1`, `v1`, `1.x`, `v1.x`         | `1.*.*`                  |
| `1.2`, `v1.2`, `1.2.x`, `v1.2.x` | `1.2.*`                  |

For example, a `feat:` pull request can produce `v1.3.0` on `1.x`, but not on `1.2.x`. A breaking change that requires `v2.0.0` cannot be released from either branch. The command fails with exit code `1` before creating a tag or release; it never silently reduces the required version bump to fit the branch.

The same check applies to dry runs, prereleases, and initial releases. When creating the first release on a maintenance branch, configure `initialVersion()` to return a version within that branch's line. Prerelease suffixes, build metadata, and tag prefixes do not affect these numeric bounds.

Configured main branches (`main` and `master` by default) and branches with custom names have no default version bounds. Override `validateVersionForBranch(Branch $branch, Version $version): void` in your configuration to customize the policy, keeping it consistent with `getLatestTagForBranch()`. Classes extending `Config` inherit the default check; configurations implementing `ConfigInterface` directly must implement this method too.

### Numeric limits

Major, minor, and patch components must not exceed PHP's `PHP_INT_MAX` (`9223372036854775807` on 64-bit PHP). Tags with larger components are ignored when scanning the repository. Explicitly supplying one to `release:delete`, including with `--tag-only`, returns exit code `2` before making API requests; the version is never silently changed to fit the limit.

Release creation fails with exit code `1` before creating a tag or release if a required version increment would exceed this limit, or if the matching prerelease sequence number is already at or above the limit.

Prerelease suffixes and build metadata are otherwise preserved as text. Provided their major, minor, and patch components are within range, tags with oversized prerelease sequence numbers can still be listed and deleted using their exact names; only continuing the matching prerelease sequence fails.
