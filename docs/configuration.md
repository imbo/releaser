# Configuration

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
3. `config.php` in your config home (`$XDG_CONFIG_HOME/imbo-releaser/config.php`, falling back to `~/.config/imbo-releaser/config.php`)

Only the first file found is used; settings from different files are not combined. You can keep a personal configuration in your user configuration directory for projects that don't provide their own. A configuration file in the working directory is used instead when present. If none of these files exist, the built-in defaults are used.

Configuration files are executable PHP. Only load files you trust, whether they are discovered automatically or selected with `--config`. The `--repository` option selects the GitHub repository; it does not fetch or select that repository's configuration file.

If a project relies on custom release logic, pass its configuration file explicitly with `--config`. Use an absolute path to select the same file regardless of your working directory.

## Release notes templates

Release notes are generated using [Twig](https://twig.symfony.com/) templates. The default template groups changes by Conventional Commit type and credits the contributors.

The New Contributors section welcomes contributors and links to their first merged pull request. Anyone with a merged pull request outside this release is not listed.

For example, someone is not listed if an earlier pull request was already released, merged into another branch, or left out of the release notes because of its title or the configuration. A later merged pull request outside this release also prevents them from being listed.

Pull request entries include their scopes and mark breaking changes with `!`. Text from `BREAKING CHANGE` or `BREAKING-CHANGE` footers appears beneath the entry, including any migration guidance provided there.

To use a custom template, either override `template()` in your config or pass `--template` on the command line when running the `create` command.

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

If no matching stable tag is found for the selected branch after applying your tag filter, the configured `initialVersion()` is used (default `v0.1.0`). This also applies when only prerelease tags exist.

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

Major, minor, and patch components must not exceed PHP's `PHP_INT_MAX` (`9223372036854775807` on 64-bit PHP). Tags with larger components are ignored when scanning the repository. Explicitly supplying one to `delete`, including with `--tag-only`, returns exit code `2` before making API requests; the version is never silently changed to fit the limit.

Release creation fails with exit code `1` before creating a tag or release if a required version increment would exceed this limit, or if the matching prerelease sequence number is already at or above the limit.

Prerelease suffixes and build metadata are otherwise preserved as text. Provided their major, minor, and patch components are within range, tags with oversized prerelease sequence numbers can still be listed and deleted using their exact names; only continuing the matching prerelease sequence fails.
