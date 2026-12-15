# Usage

Imbo Releaser is designed to be run from the command line. It makes certain assumptions about the layout of your repository, but it is highly configurable and can be used in a wide variety of scenarios. See [Configuration](configuration.md) for more details.

The key points regarding how Imbo Releaser works out of the box are as follows:

- Git branches are named `main` or `master` (for development of the latest major version), and `X.x` (e.g. `1.x`) or `X.Y.x` (e.g. `1.2.x`) for maintenance releases. Maintenance branches may contain an optional `v` prefix (e.g. `v1.x` or `v1.2.x`), and do not have to include the `.x` suffix (e.g. `v1` or `v1.2`).
- Git tags are named `X.Y.Z` (e.g. `1.0.0`). Tags may also contain an optional `v` prefix (e.g. `v1.0.0`).
- Only pull requests are used when generating release notes and calculating the next version to release. Commits pushed directly to branches are ignored. The pull request titles must follow the [Conventional Commits](https://www.conventionalcommits.org/) specification. Types are matched case-insensitively: `feat:`, `Feat:`, and `FEAT:` have the same effect on version calculation and release-note grouping. The `BREAKING CHANGE` footer must remain uppercase.
- Release notes are attached to the GitHub release and annotated tags, and are not committed to the repository.
- It does all repository operations using the GitHub API, and not using a local checkout of your repository.

Release tags must end in a semantic version such as `1.2.3` or `v1.2.3`; other Git tags are ignored. Other tag prefixes are supported. Override `filterTag()` to exclude release tags and, when using maintenance branches, override `getLatestTagForBranch()` to define how the prefix maps to a branch.

Tags may include build metadata, such as `v1.2.3+build.4.5.6`. It is preserved when listing or deleting a release but does not affect version ordering. Increasing the major, minor, or patch version drops the previous build metadata.

If reading from GitHub fails because of a connection problem, temporary server error, or rate limit, Imbo Releaser retries up to three times. It waits as instructed by GitHub, up to one minute. If GitHub requires a longer wait, the command fails so you can try again later.

Run `imbo-releaser` to see the available commands.

## Shell completion

Imbo Releaser can complete command and option names in Bash, Zsh, and Fish. A global Composer install provides the `completion` command, but each shell needs to load its generated script. Make sure `imbo-releaser` is on your `PATH` before loading completion.

- **Bash:** Run `eval "$(imbo-releaser completion bash)"` in your current shell. Add the same line to `~/.bashrc` after your `PATH` setup to enable it in new shells.
- **Zsh:** Run `eval "$(imbo-releaser completion zsh)"` in your current shell. Add the same line to `~/.zshrc` after your `PATH` setup and after `compinit` has run. If your Zsh configuration does not already initialize completion, put `autoload -Uz compinit && compinit` before the `eval` line.
- **Fish:** Run `imbo-releaser completion fish | source` in your current shell. To enable it in new shells, save the generated script as `~/.config/fish/completions/imbo-releaser.fish`:

  ```fish
  mkdir -p ~/.config/fish/completions
  imbo-releaser completion fish > ~/.config/fish/completions/imbo-releaser.fish
  ```

To try it, type `imbo-releaser release:cre` and press Tab. No GitHub token is needed for completion.

## Authentication

Imbo Releaser requires a GitHub API token to interact with the GitHub API. It looks for a token in the following places, in order:

1. The `GITHUB_TOKEN` environment variable (also loaded from a `.env` file in the current directory if present; externally provided values take precedence)
2. The output of `gh auth token` (requires the [GitHub CLI](https://cli.github.com/) to be installed and authenticated)

If neither source provides a token, the application will exit with an error.

### Token permissions

For a fine-grained personal access token, select the repository you want to work with and grant these repository permissions:

| Command                                   | Permissions                                           |
| ----------------------------------------- | ----------------------------------------------------- |
| `release:list`                            | **Contents: Read**                                    |
| `release:create --dry-run`                | **Contents: Read**, **Pull requests: Read**           |
| `release:create`                          | **Contents: Read and write**, **Pull requests: Read** |
| `release:delete` (including `--tag-only`) | **Contents: Read and write**                          |

A classic personal access token needs the `public_repo` scope for public repositories or the `repo` scope for private repositories when creating or deleting releases and tags. The account owning the token must also have write access to the repository. Organization policies and repository rules can impose additional restrictions.

When using the GitHub Actions `GITHUB_TOKEN`, grant `contents: write` and `pull-requests: read` for release creation; read-only previews need `contents: read` and `pull-requests: read`. The token normally applies only to the repository running the workflow.

See GitHub's [personal access token documentation](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/managing-your-personal-access-tokens) for token setup.

## Commands

Use [`init`](configuration.md#generate-a-configuration) to generate a project configuration file in the current directory. It does not contact GitHub or require authentication.

The commands described below share a few common options, most notably `--repository` / `-r` for specifying the GitHub repository and `--config` / `-c` for pointing to a configuration file. If you omit `--config`, the application looks for a configuration file in the [default locations](configuration.md#where-the-configuration-is-loaded-from). If you omit `--repository`, it uses the repository from your configuration or asks you to enter one when running interactively. Run any command with `--help` to see all available options and arguments.

Specify repositories as plain `owner/repo` names, not URLs or URL-encoded values. Owners may contain ASCII letters, digits, and internal hyphens or underscores (for Enterprise Managed Users); repository names may contain ASCII letters, digits, dots, underscores, and hyphens, but cannot be `.` or `..`. Invalid names, including query strings and fragments such as `owner/repo#123`, are rejected with exit code `2` before any API request.

For non-interactive environments such as CI, pass `--no-interaction` (or `-n`) and provide every value that would otherwise be prompted for. For example:

```bash
imbo-releaser release:create --no-interaction --no-edit --repository owner/repo --branch main
```

### Create a new release

```bash
imbo-releaser release:create --help
```

This command calculates the next version, generates release notes from the pull requests merged since the previous release, and creates an annotated Git tag and a GitHub release. In interactive mode, it opens your editor so you can review and adjust the notes. On Windows or when the terminal does not support TTY mode, it shows the generated notes in the terminal instead. Pass `--no-edit` to skip this review step.

The command asks for confirmation before creating anything. At the confirmation prompt, pressing Enter accepts the default (Yes), but closing stdin without an answer aborts the release. Pass `--no-interaction` to skip confirmation in automation.

Before fetching pull requests, the application resolves the selected branch to a commit identifier. Release calculation and tag creation use this same snapshot, even if the branch advances while you review the notes. Changes merged after the snapshot are left for a later release. This also applies to dry runs, but a separate `release:create` invocation resolves a new snapshot.

Projects can configure optional [pre-release checks](configuration.md#pre-release-checks), such as requiring successful GitHub workflows for the selected snapshot. These checks run immediately before tag creation, after confirmation, and also before a dry-run preview. A failed check stops the release without creating a tag or GitHub release; resolve the reported prerequisite and retry.

Pass `--skip-pre-release-checks` to skip configured pre-release checks, including during a dry run. Version bounds, duplicate-tag detection, and other normal release checks still apply. Only use this override when you have independently verified that the release is safe.

When a matching previous tag is reachable from the branch snapshot, the application checks which pull requests added commits between that tag and the snapshot. For a first release, it checks which pull requests added commits reachable from the snapshot. It uses commit identifiers rather than dates, so differences between a commit's date and the time its pull request was merged do not cause already released changes to be included again. If GitHub does not provide the resulting commit's identifier for a pull request, that pull request is skipped and affects neither the release notes nor the next version, including for a first release.

Pass `--name` to set the GitHub release name; otherwise the calculated version is used. Pass `--draft` to create the GitHub release as a draft.

GitHub chooses the latest release using its [date and semantic-version policy](https://docs.github.com/en/rest/releases/releases?apiVersion=2026-03-10#create-a-release); publishing a maintenance release does not force it to become latest. Drafts and prereleases are not eligible to be latest.

Pass `--prerelease <identifier>` to create a prerelease, for example `--prerelease rc` creates `v1.2.3-rc.1`. Repeating the command with the same identifier increments the prerelease number, such as `v1.2.3-rc.2`. Run the command without `--prerelease` to create the stable release; prerelease tags do not affect stable version calculation.

As required by [Semantic Versioning](https://semver.org/spec/v2.0.0.html#spec-item-9), prerelease identifiers made entirely of digits cannot have leading zeros. For example, `0` and `1` are allowed, but `01` is not. Identifiers containing letters or hyphens, such as `rc` or `01alpha`, are also allowed.

Pass `--dry-run` to preview the calculated release and release notes without creating a tag or release.

If no eligible pull requests are found, run `release:create` with `-v` to see which pull requests were skipped and why. Reasons include invalid Conventional Commit messages, configuration filters, missing merge commit IDs, commits outside the branch snapshot, or commits already included in the previous tag.

If release creation reports an error after creating a tag, inspect GitHub releases, including drafts, before deleting the tag or retrying: the release may already exist despite the error. The application does not automatically retry creation or delete the tag.

If tag-reference creation cannot be confirmed, the tag may already exist even though GitHub release creation was not attempted. Inspect the repository's tags and releases, including drafts, before retrying. An existing stable tag will be treated as a previous release, potentially leaving its changes out of the next release. If you confirm that the tag is an orphan from the failed attempt and has no release, remove it using the printed `release:delete --tag-only` recovery command before retrying. Do not delete a tag belonging to an existing release.

### Example release workflow

Imbo Releaser calculates the next version from the titles of merged pull requests. Use a [Conventional Commit](https://www.conventionalcommits.org/) title when creating a pull request:

```bash
git switch -c feat/add-export
git commit -am "feat: add export command"
git push --set-upstream origin feat/add-export
gh pr create --title "feat: add export command" --base main
gh pr merge --merge --delete-branch
```

After the pull request is merged, create a release candidate. With a latest stable tag of `v1.2.3`, the feature pull request makes the next version `v1.3.0`:

```bash
imbo-releaser release:create --repository owner/repo --branch main --prerelease rc --name "Version 1.3 release candidate"
# Creates the v1.3.0-rc.1 tag and GitHub prerelease
```

Run the same command after further changes to create the next candidate:

```bash
imbo-releaser release:create --repository owner/repo --branch main --prerelease rc --name "Version 1.3 release candidate"
# Creates the v1.3.0-rc.2 tag and GitHub prerelease
```

When the candidate is ready to publish, omit `--prerelease` to create the stable release:

```bash
imbo-releaser release:create --repository owner/repo --branch main --name "Version 1.3"
# Creates the v1.3.0 tag and GitHub release
```

### List existing releases

```bash
imbo-releaser release:list --help
```

This command lists releases whose tags match the supported version format, including prereleases and custom prefixes such as `1.2.3`, `v1.2.3-rc.1`, and `release-1.2.3`. Releases with tags such as `nightly` are not listed. The table includes the release name, tag name, and publication date, with the most recently published releases first. The date is when the release was published on GitHub, rather than when its commit was created.

Releases with no publication date show `Unknown` after dated releases. Drafts show `Draft` and appear last. Entries with the same date, unknown dates, or draft status are ordered alphabetically by tag name.

Releases without a name are displayed using their tag name.

### Delete a release

```bash
imbo-releaser release:delete --help
```

This command deletes a GitHub release and its associated Git tag. If no version is given, you are prompted to select a release to delete.

Both the version argument and the selection list use the same supported version tags as `release:list`, including prereleases and custom prefixes. Tags such as `nightly` are not supported, including when using `--tag-only`. Supply the exact tag name, including any prefix.

Draft releases are supported too: supply their tag name as the version or select them from the list. Your token must have access to the draft.

After successfully deleting a release, a confirmed missing tag is treated as success. This includes drafts whose tags have not been created yet. No extra option is needed. Permission and server errors still fail, and standalone `--tag-only` deletion still fails if the tag is missing.

Pass `-d` or `--dry-run` with a version to preview the deletion without deleting the GitHub release or tag.

The GitHub release and its tag are deleted in separate steps. If the release is deleted but deleting the tag fails, remove the remaining tag with:

```bash
imbo-releaser release:delete --repository owner/repo --tag-only -- 1.2.3
```

Recovery commands printed after a partial creation or deletion failure include the original repository so they do not depend on your default repository configuration.

## Exit codes

| Code | Meaning                                                   |
| ---- | --------------------------------------------------------- |
| `0`  | Success                                                   |
| `1`  | Error                                                     |
| `2`  | Invalid usage (e.g. missing required argument)            |
| `3`  | Aborted by the user (e.g. declined a confirmation prompt) |

Invalid commands, options, argument values, and configuration files return `2`. Missing Composer dependencies, GitHub API failures, and releases with no eligible pull requests return `1`.
