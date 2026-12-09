# Contributing to Imbo Releaser

If you want to contribute to Imbo Releaser please follow these guidelines.

## Requirements for local development

PHP 8.3 is the minimum supported version. Use it when verifying compatibility with the minimum platform; features added in PHP 8.4 and later MUST NOT be used while PHP 8.3 remains supported.

The required pull request workflow runs Linux tests on PHP 8.3 through 8.6. Static analysis and coding style checks run on PHP 8.3, the project's minimum supported version.

A separate, non-required workflow runs Windows and macOS tests on PHP 8.3. Failures remain visible, but these jobs do not block the required Branch protection check. Each job has a 15-minute execution timeout; this does not guarantee a limit on time spent waiting for a runner.

Refer to [composer.json](../composer.json) for more requirements.

## Installing dependencies

Run the following command to install dependencies using [Composer](https://getcomposer.org):

    composer install

## Running tests and static analysis

[PHPUnit](https://phpunit.de) is used for unit tests. Run the test suite using a Composer script:

    composer run test

[PHPStan](https://phpstan.org) is used for static code analysis. Run the analysis using a Composer script:

    composer run sa

Run the Composer dependency security audit with:

    composer run security:audit

Run all code quality checks and tests with:

    composer run ci

## Coding standards

Imbo Releaser follows the [Imbo coding standard](https://github.com/imbo/imbo-coding-standard), and runs [php-cs-fixer](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer) as a step in the CI workflow, failing the workflow if there are discrepancies. You can also run the check locally using a Composer script:

    composer run cs

You can also have php-cs-fixer automatically fix the issues:

    composer run cs:fix

## Reporting issues

Use the [issue tracker on GitHub](https://github.com/imbo/releaser/issues) when reporting an issue.

## Submitting a pull request

If you want to implement a new feature, create a fork, create a feature branch called `feature/my-awesome-feature`, and send a pull request. The feature needs to be fully documented and tested before it will be merged.

If the pull request is a bug fix, remember to file an issue in the issue tracker first, then create a branch called `issue/<issue number>`. One or more test cases to verify the bug is required. When creating specific test cases for issues, please add a `@see` tag to the docblock or the added test case. For instance:

```php
/**
 * @see https://github.com/imbo/releaser/issues/<issue number>
 */
public function testSomething(): void
{
    // ...
}
```

## Conventional commits

Use lowercase types such as `feat:`, `fix:`, and `docs:`. The PR-title check and commit-message hook reject uppercase or mixed-case types. This project rule is stricter than the Conventional Commits specification; it does not restrict the casing of scopes or descriptions. Use uppercase `BREAKING CHANGE` for breaking-change footers.

Use [conventional commits](https://www.conventionalcommits.org/) for all commits and pull request titles. When a pull request is merged it will be squashed. There is a `commit-msg` Git hook script that you can use to validate your commits locally. Enable the script by running the following command:

    ln -s ../../scripts/conventional-commit-msg.php .git/hooks/commit-msg

Remember to install the dependencies first, otherwise the hook will not work. You can also run the script manually to validate your commit message:

    php scripts/conventional-commit-msg.php "feat: add an export command"

## Maintainer release procedure

If dependency updates are intended for the release, update them deliberately and review the lockfile changes before committing them:

```bash
composer update
git diff -- composer.json composer.lock
```

Before creating a release of Imbo Releaser, verify the release commit with:

```bash
composer validate --strict
composer run ci
```

Also verify that both the required pull request workflow and the Cross-platform tests workflow pass for the release commit before publishing.

Install the candidate in a clean Composer project using both supported installation modes, then verify that `imbo-releaser --help`, `imbo-releaser --version`, and an authenticated API command work:

```bash
composer global require imbo/releaser:<version>
composer require --dev imbo/releaser:<version>
```
