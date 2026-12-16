# Imbo Releaser

Imbo Releaser is a configurable CLI application designed to simplify the release process for projects hosted on GitHub.

When creating a release, Imbo Releaser will:

- Create a new annotated Git tag and a corresponding GitHub release for a selected branch
- Generate release notes based on [Conventional Commits](https://www.conventionalcommits.org/) since the previous release on that branch

## Requirements

- [PHP](https://www.php.net/) 8.3 or later
- [Composer](https://getcomposer.org/) installed
- A GitHub API token (see [Authentication](docs/usage.md#authentication))

## Installation

The recommended way is to install Imbo Releaser globally using Composer:

```bash
composer global require imbo/releaser
imbo-releaser # display available commands and options
```

The snippet above requires you to add the global vendor binaries directory to your `$PATH` environment variable. You can get the absolute path to the directory by running the following command:

```bash
composer global config bin-dir --absolute -q
```

To enable Tab completion after installation, see [Shell completion](docs/usage.md#shell-completion).

To pin Imbo Releaser for a Composer project's release workflow, install it as a development dependency from the project root:

```bash
composer require --dev imbo/releaser
vendor/bin/imbo-releaser # display available commands and options
```

## Quick start

Set `GITHUB_TOKEN` or authenticate with `gh auth login`, then preview a release:

```bash
imbo-releaser release:create --repository owner/repo --branch main --dry-run --no-interaction
```

Replace `owner/repo` and `main` with your GitHub repository and release branch. The preview shows the calculated version and release notes without creating a tag or release. The tool uses the GitHub API; it does not require a local checkout.

## Documentation

- [Usage](docs/usage.md): authentication and token permissions, commands, prereleases, drafts, and recovery.
- [Configuration](docs/configuration.md): config discovery, version calculation, maintenance branches, and release-note templates.
- [Contributing](https://github.com/imbo/releaser/blob/main/.github/CONTRIBUTING.md): development, checks, and the maintainer release procedure.

## License

MIT, see [LICENSE](LICENSE).
