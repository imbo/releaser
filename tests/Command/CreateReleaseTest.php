<?php declare(strict_types=1);

namespace ImboReleaser\Command;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use ImboReleaser\Config;
use ImboReleaser\Config\Resolver;
use ImboReleaser\ConfigInterface;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\Exception\TagCreationException;
use ImboReleaser\GitHub\Branch;
use ImboReleaser\GitHub\Client;
use ImboReleaser\GitHub\ReleasePullRequest;
use ImboReleaser\GitHub\ReleaseTag;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\TagPrefix;
use ImboReleaser\TestHttpClientTrait;
use ImboReleaser\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

use function sprintf;

use const PHP_INT_MAX;

#[CoversClass(CreateRelease::class)]
class CreateReleaseTest extends TestCase
{
    use TestHttpClientTrait;

    /**
     * @return iterable<string,array{initial:bool,dryRun:bool,prerelease:?string,draft:bool,interactive:bool,expected:string}>
     */
    public static function validatedReleaseProvider(): iterable
    {
        yield 'initial interactive release' => ['initial' => true, 'dryRun' => false, 'prerelease' => null, 'draft' => false, 'interactive' => true, 'expected' => 'v0.1.0'];
        yield 'initial dry run' => ['initial' => true, 'dryRun' => true, 'prerelease' => null, 'draft' => false, 'interactive' => false, 'expected' => 'v0.1.0'];
        yield 'stable dry run' => ['initial' => false, 'dryRun' => true, 'prerelease' => null, 'draft' => false, 'interactive' => false, 'expected' => 'v1.1.0'];
        yield 'non-interactive release' => ['initial' => false, 'dryRun' => false, 'prerelease' => null, 'draft' => false, 'interactive' => false, 'expected' => 'v1.1.0'];
        yield 'draft prerelease' => ['initial' => false, 'dryRun' => false, 'prerelease' => 'rc', 'draft' => true, 'interactive' => true, 'expected' => 'v1.1.0-rc.1'];
        yield 'prerelease dry run' => ['initial' => false, 'dryRun' => true, 'prerelease' => 'rc', 'draft' => false, 'interactive' => false, 'expected' => 'v1.1.0-rc.1'];
    }

    /**
     * @return iterable<string,array{initial:bool,dryRun:bool,prerelease:?string,draft:bool,interactive:bool,expected:string,skipValidation:bool}>
     */
    public static function releaseValidationProvider(): iterable
    {
        foreach (self::validatedReleaseProvider() as $name => $arguments) {
            yield $name => [...$arguments, 'skipValidation' => false];
            yield $name.' skipping validation' => [...$arguments, 'skipValidation' => true];
        }
    }

    #[DataProvider('releaseValidationProvider')]
    public function testRunsConfiguredValidationUnlessSkipped(bool $initial, bool $dryRun, ?string $prerelease, bool $draft, bool $interactive, string $expected, bool $skipValidation): void
    {
        $responses = [
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: add export',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json($initial ? [] : [['name' => 'v1.0.0', 'commit' => ['sha' => 'tagSha']]])),
            new Response(200, [], $this->json($initial ? [['sha' => 'merge1']] : ['status' => 'ahead', 'commits' => [['sha' => 'merge1']]])),
        ];
        if (!$dryRun) {
            $responses[] = new Response(201, [], $this->json(['sha' => 'newTagSha']));
            $responses[] = new Response(201);
            $responses[] = new Response(201, [], $this->json([
                'name' => $expected, 'tag_name' => $expected, 'html_url' => 'https://github.com/owner/repo/releases/tag/'.$expected,
                'created_at' => '2026-01-02T00:00:00Z', 'draft' => $draft,
            ]));
        }
        [$guzzleClient, $history] = $this->getGuzzleClient(...$responses);
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($skipValidation ? $this->never() : $this->once())->method('validateRelease')
            ->with(Repository::fromString('owner/repo'), new Branch('main'), Version::fromString($expected), 'snapshotSha')
            ->willReturnCallback(function () use ($history): void {
                $this->assertCount(4, $history);
            });
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $tester->setInputs(['yes']);
        $input = ['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true, '--dry-run' => $dryRun, '--draft' => $draft, '--skip-pre-release-checks' => $skipValidation];
        if (null !== $prerelease) {
            $input['--prerelease'] = $prerelease;
        }
        $tester->execute($input, ['interactive' => $interactive]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertCount($dryRun ? 4 : 7, $history);
        $this->assertStringContainsString($dryRun ? 'Would create' : 'Release created', $tester->getDisplay());
        if ($skipValidation) {
            $this->assertStringContainsString('Skipping configured pre-release checks (--skip-pre-release-checks).', $tester->getDisplay());
        } else {
            $this->assertStringNotContainsString('Skipping configured pre-release checks', $tester->getDisplay());
        }
        if (!$dryRun) {
            /** @var array{object:string} $tagPayload */
            $tagPayload = json_decode((string) $history[4]['request']->getBody(), true);
            $this->assertSame('snapshotSha', $tagPayload['object']);
        }
    }

    /**
     * @return iterable<string,array{dryRun:bool}>
     */
    public static function rejectedReleaseProvider(): iterable
    {
        yield 'real release' => ['dryRun' => false];
        yield 'dry run' => ['dryRun' => true];
    }

    #[DataProvider('rejectedReleaseProvider')]
    public function testFailedReleaseValidationStopsBeforeAnyWrite(bool $dryRun): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: add export',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([])),
            new Response(200, [], $this->json([['sha' => 'merge1']])),
        );
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($this->once())->method('validateRelease')
            ->with(Repository::fromString('owner/repo'), new Branch('main'), Version::fromString('v0.1.0'), 'snapshotSha')
            ->willThrowException(new RuntimeException('Cross-platform tests is still queued for snapshotSha. Retry after it completes.'));
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cross-platform tests is still queued for snapshotSha');
        try {
            $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => $dryRun], ['interactive' => false]);
        } finally {
            $this->assertCount(4, $history);
            $this->assertStringNotContainsString('Would create', $tester->getDisplay());
            $this->assertStringNotContainsString('Release created', $tester->getDisplay());
        }
    }

    #[DataProvider('rejectedReleaseProvider')]
    public function testCanBypassFailingConfiguredChecks(bool $dryRun): void
    {
        $responses = [
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: add export',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([])),
            new Response(200, [], $this->json([['sha' => 'merge1']])),
        ];
        if (!$dryRun) {
            $responses[] = new Response(201, [], $this->json(['sha' => 'newTagSha']));
            $responses[] = new Response(201);
            $responses[] = new Response(201, [], $this->json([
                'name' => 'v0.1.0', 'tag_name' => 'v0.1.0', 'html_url' => 'https://github.com/owner/repo/releases/tag/v0.1.0',
                'created_at' => '2026-01-02T00:00:00Z',
            ]));
        }
        [$guzzleClient, $history] = $this->getGuzzleClient(...$responses);
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($this->never())->method('validateRelease')
            ->willThrowException(new RuntimeException('Releases are frozen.'));
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => $dryRun, '--skip-pre-release-checks' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Skipping configured pre-release checks (--skip-pre-release-checks).', $tester->getDisplay());
        $this->assertStringContainsString($dryRun ? 'Would create' : 'Release created', $tester->getDisplay());
        $this->assertCount($dryRun ? 4 : 7, $history);
    }

    public function testValidatesReleaseWithDirectConfigInterfaceImplementation(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: add export',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([])),
            new Response(200, [], $this->json([['sha' => 'merge1']])),
        );
        $config = $this->createMock(ConfigInterface::class);
        $config->method('template')->willReturn((new Config())->template());
        $config->method('initialVersion')->willReturn(Version::fromString('0.1.0'));
        $config->method('tagPrefix')->willReturn(TagPrefix::V);
        $config->method('filterPullRequest')->willReturn(true);
        $config->expects($this->once())->method('validateRelease')
            ->with(Repository::fromString('owner/repo'), new Branch('main'), Version::fromString('v0.1.0'), 'snapshotSha');
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('Would create', $tester->getDisplay());
    }

    /**
     * @return iterable<string,array{branch:string,title:string,current:?string,expected:string,prerelease:?string,dryRun:bool}>
     */
    public static function incompatibleMaintenanceReleaseProvider(): iterable
    {
        foreach (['1', 'v1', '1.x', 'v1.x'] as $branch) {
            yield $branch.' major bump' => ['branch' => $branch, 'title' => 'feat!: breaking change', 'current' => 'v1.2.3', 'expected' => 'v2.0.0', 'prerelease' => null, 'dryRun' => false];
        }
        foreach (['1.2', 'v1.2', '1.2.x', 'v1.2.x'] as $branch) {
            yield $branch.' minor bump' => ['branch' => $branch, 'title' => 'feat: add export', 'current' => 'v1.2.3', 'expected' => 'v1.3.0', 'prerelease' => null, 'dryRun' => false];
        }
        yield 'minor branch major bump' => ['branch' => '1.2.x', 'title' => 'fix!: breaking fix', 'current' => 'v1.2.3', 'expected' => 'v2.0.0', 'prerelease' => null, 'dryRun' => false];
        yield 'prerelease' => ['branch' => '1.2.x', 'title' => 'feat: add export', 'current' => 'v1.2.3', 'expected' => 'v1.3.0-rc.1', 'prerelease' => 'rc', 'dryRun' => false];
        yield 'dry run' => ['branch' => '1.2.x', 'title' => 'feat: add export', 'current' => 'v1.2.3', 'expected' => 'v1.3.0', 'prerelease' => null, 'dryRun' => true];
        yield 'initial release' => ['branch' => '1.2.x', 'title' => 'fix: a bug', 'current' => null, 'expected' => 'v0.1.0', 'prerelease' => null, 'dryRun' => false];
        yield 'initial prerelease' => ['branch' => '1.x', 'title' => 'feat: add export', 'current' => null, 'expected' => 'v0.1.0-beta.1', 'prerelease' => 'beta', 'dryRun' => false];
    }

    #[DataProvider('incompatibleMaintenanceReleaseProvider')]
    public function testIncompatibleMaintenanceVersionStopsBeforeWriting(string $branch, string $title, ?string $current, string $expected, ?string $prerelease, bool $dryRun): void
    {
        $commits = [['sha' => 'merge1']];
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => $title,
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => $branch,
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json(null === $current ? [] : [['name' => $current, 'commit' => ['sha' => 'tagSha']]])),
            new Response(200, [], $this->json(null === $current ? $commits : ['status' => 'ahead', 'commits' => $commits])),
        );
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($this->never())->method('validateRelease');
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $input = ['--repository' => 'owner/repo', '--branch' => $branch, '--no-edit' => true, '--dry-run' => $dryRun, '--skip-pre-release-checks' => true];
        if (null !== $prerelease) {
            $input['--prerelease'] = $prerelease;
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('Cannot release version "%s" from maintenance branch "%s"', $expected, $branch));
        try {
            $tester->execute($input, ['interactive' => false]);
        } finally {
            $this->assertCount(4, $history);
            foreach ($history as $transaction) {
                $this->assertSame('/graphql' === $transaction['request']->getRequestTarget() ? 'POST' : 'GET', $transaction['request']->getMethod());
            }
        }
    }

    /**
     * @return iterable<string,array{branch:string,title:string,versions:list<string>}>
     */
    public static function consecutiveMaintenanceReleaseProvider(): iterable
    {
        yield 'major maintenance features' => ['branch' => '1.x', 'title' => 'feat: add export', 'versions' => ['v1.2.3', 'v1.3.0', 'v1.4.0']];
        yield 'minor maintenance fixes' => ['branch' => 'v1.2.x', 'title' => 'fix: a bug', 'versions' => ['v1.2.3', 'v1.2.4', 'v1.2.5']];
    }

    /**
     * @param list<string> $versions
     */
    #[DataProvider('consecutiveMaintenanceReleaseProvider')]
    public function testMaintenanceBranchCanCreateConsecutiveReleases(string $branch, string $title, array $versions): void
    {
        $tags = [];
        $pullRequests = [];
        foreach ([1, 2] as $number) {
            $current = $versions[$number - 1];
            $expected = $versions[$number];
            $tags[] = ['name' => $current, 'commit' => ['sha' => 'tagSha'.$number]];
            $pullRequests[] = [
                'number' => $number, 'author' => ['login' => 'alice'], 'title' => $title.' '.$number,
                'mergedAt' => '2026-01-0'.$number.'T00:00:00Z', 'baseRefName' => $branch,
                'mergeCommit' => ['oid' => 'merge'.$number],
            ];
            [$guzzleClient, $history] = $this->getGuzzleClient(
                new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha'.$number]])),
                $this->pullRequestsResponse($pullRequests),
                new Response(200, [], $this->json($tags)),
                new Response(200, [], $this->json(['status' => 'ahead', 'commits' => [['sha' => 'merge'.$number]]])),
                new Response(201, [], $this->json(['sha' => 'newTagSha'])),
                new Response(201),
                new Response(201, [], $this->json([
                    'name' => $expected, 'tag_name' => $expected, 'html_url' => 'url',
                    'created_at' => '2026-01-03T00:00:00Z',
                ])),
            );
            $tester = new CommandTester($this->createCommand($guzzleClient));
            $tester->execute(['--repository' => 'owner/repo', '--branch' => $branch, '--no-edit' => true], ['interactive' => false]);

            $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
            $this->assertCount(7, $history);
            $this->assertSame('/repos/owner/repo/compare/tagSha'.$number.'...branchSha'.$number.'?per_page=100', $history[3]['request']->getRequestTarget());
            /** @var array{tag:string,message:string} $tagPayload */
            $tagPayload = json_decode((string) $history[4]['request']->getBody(), true);
            $this->assertSame($expected, $tagPayload['tag']);
            $this->assertStringContainsString($title.' '.$number, $tagPayload['message']);
            if (2 === $number) {
                $this->assertStringNotContainsString($title.' 1', $tagPayload['message']);
            }
        }
    }

    /**
     * @return iterable<string,array{prerelease:bool}>
     */
    public static function compatibleInitialMaintenanceReleaseProvider(): iterable
    {
        yield 'stable' => ['prerelease' => false];
        yield 'prerelease' => ['prerelease' => true];
    }

    #[DataProvider('compatibleInitialMaintenanceReleaseProvider')]
    public function testInitialMaintenanceVersionCanBeConfigured(bool $prerelease): void
    {
        $config = new class extends Config {
            protected function initialVersionString(): string
            {
                return 'v1.2.0';
            }
        };
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: add export',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => '1.2.x',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([])),
            new Response(200, [], $this->json([['sha' => 'merge1']])),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $input = ['--repository' => 'owner/repo', '--branch' => '1.2.x', '--dry-run' => true];
        if ($prerelease) {
            $input['--prerelease'] = 'rc';
        }
        $tester->execute($input, ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('with tag "v1.2.0'.($prerelease ? '-rc.1' : '').'"', $tester->getDisplay());
        $this->assertCount(4, $history);
    }

    public function testCompatibleMaintenancePrereleaseAdvancesSequence(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'fix: a bug',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => '1.2.x',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([
                ['name' => 'v1.2.3', 'commit' => ['sha' => 'tagSha']],
                ['name' => 'v1.2.4-rc.1', 'commit' => ['sha' => 'rcSha']],
            ])),
            new Response(200, [], $this->json(['status' => 'ahead', 'commits' => [['sha' => 'merge1']]])),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => '1.2.x', '--prerelease' => 'rc', '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('with tag "v1.2.4-rc.2"', $tester->getDisplay());
    }

    public function testVersionBranchValidationCanBeOverridden(): void
    {
        $config = new class extends Config {
            public function validateVersionForBranch(Branch $branch, Version $version): void
            {
                // This configuration uses a custom release-line policy.
            }
        };
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat!: breaking change',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => '1.x',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([['name' => 'v1.2.3', 'commit' => ['sha' => 'tagSha']]])),
            new Response(200, [], $this->json(['status' => 'ahead', 'commits' => [['sha' => 'merge1']]])),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => '1.x', '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('with tag "v2.0.0"', $tester->getDisplay());
    }

    #[TestWith([true, false], 'reachable baseline')]
    #[TestWith([false, false], 'first release on branch')]
    #[TestWith([true, true], 'tag already exists on another branch')]
    public function testMaintenanceReleaseSkipsUnreachableTags(bool $hasReachableTag, bool $hasCollision): void
    {
        $config = new class extends Config {
            protected function initialVersionString(): string
            {
                return 'v1.0.0';
            }
        };
        $tags = [['name' => 'v1.3.0', 'commit' => ['sha' => 'offBranchSha']]];
        if ($hasReachableTag) {
            $tags[] = ['name' => 'v1.2.0', 'commit' => ['sha' => 'tagSha']];
        }
        if ($hasCollision) {
            $tags[] = ['name' => 'v1.2.1', 'commit' => ['sha' => 'offBranchSha']];
        }

        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 2, 'author' => ['login' => 'alice'], 'title' => 'fix: maintenance fix',
                'mergedAt' => '2026-01-02T00:00:00Z', 'baseRefName' => '1.x',
                'mergeCommit' => ['oid' => 'branchSha'],
            ], [
                'number' => 1, 'author' => ['login' => 'bob'], 'title' => 'feat!: older change',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => '1.x',
                'mergeCommit' => ['oid' => 'tagSha'],
            ]]),
            new Response(200, [], $this->json($tags)),
            new Response(200, ['Link' => '</unused>; rel="next"'], $this->json(['status' => 'diverged', 'commits' => [['sha' => 'branchSha']]])),
            new Response(200, [], $this->json($hasReachableTag
                ? ['status' => 'ahead', 'commits' => [['sha' => 'branchSha']]]
                : [['sha' => 'branchSha'], ['sha' => 'tagSha']])),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        if ($hasCollision) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Tag "v1.2.1" already exists in repository "owner/repo".');
        }

        try {
            $tester->execute(
                ['--repository' => 'owner/repo', '--branch' => '1.x', '--dry-run' => !$hasCollision],
                ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE],
            );
        } finally {
            $this->assertCount(5, $history);
            $this->assertSame('/repos/owner/repo/compare/offBranchSha...branchSha?per_page=100', $history[3]['request']->getRequestTarget());
            $this->assertSame($hasReachableTag
                ? '/repos/owner/repo/compare/tagSha...branchSha?per_page=100'
                : '/repos/owner/repo/commits?sha=branchSha&per_page=100', $history[4]['request']->getRequestTarget());
            $this->assertStringContainsString('Skipping tag "v1.3.0": its commit is not reachable', $tester->getDisplay());
        }

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString($hasReachableTag ? 'with tag "v1.2.1"' : 'with tag "v1.0.0"', $tester->getDisplay());
        $this->assertStringContainsString('fix: maintenance fix', $tester->getDisplay());
        if ($hasReachableTag) {
            $this->assertStringNotContainsString('feat!: older change', $tester->getDisplay());
        } else {
            $this->assertStringContainsString('feat!: older change', $tester->getDisplay());
        }
    }

    /**
     * @return iterable<string,array{initialRelease:bool,expectedVersion:string}>
     */
    public static function snapshotReleaseProvider(): iterable
    {
        yield 'first release' => ['initialRelease' => true, 'expectedVersion' => 'v0.1.0'];
        yield 'subsequent release' => ['initialRelease' => false, 'expectedVersion' => 'v1.0.1'];
    }

    #[DataProvider('snapshotReleaseProvider')]
    public function testReleaseUsesPinnedSnapshotWhenBranchMoves(bool $initialRelease, string $expectedVersion): void
    {
        $branchHead = 'snapshotSha';
        $branchLookups = 0;
        $requests = [];
        $commitsUrl = $initialRelease
            ? '/repos/owner/repo/commits?sha=snapshotSha&per_page=100'
            : '/repos/owner/repo/compare/tagsha...snapshotSha?per_page=100';
        $respond = function (RequestInterface $request) use (&$branchHead, &$branchLookups, &$requests, $initialRelease, $expectedVersion, $commitsUrl): Response {
            $url = (string) $request->getUri();
            $requests[] = $url;
            if ('/repos/owner/repo/branches/main' === $url) {
                ++$branchLookups;

                return new Response(200, [], $this->json(['commit' => ['sha' => $branchHead]]));
            }

            if ('/graphql' === $url) {
                // A breaking change merges after the snapshot, but before PRs are fetched.
                $branchHead = 'laterSha';

                return $this->pullRequestsResponse([[
                    'number' => 2, 'author' => ['login' => 'bob'],
                    'title' => 'feat!: later breaking change',
                    'mergedAt' => '2026-01-03T00:00:00Z', 'baseRefName' => 'main',
                    'mergeCommit' => ['oid' => 'laterSha'],
                ], [
                    'number' => 1, 'author' => ['login' => 'alice'],
                    'title' => 'fix: reviewed fix',
                    'mergedAt' => '2026-01-02T00:00:00Z', 'baseRefName' => 'main',
                    'mergeCommit' => ['oid' => 'snapshotSha'],
                ]]);
            }

            if ('/repos/owner/repo/tags?per_page=100' === $url) {
                return new Response(200, [], $this->json($initialRelease ? [] : [['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']]]));
            }

            if ($commitsUrl === $url) {
                return new Response(200, ['Link' => sprintf('<%s&page=2>; rel="next"', $commitsUrl)], $this->json($initialRelease ? [] : ['status' => 'ahead', 'commits' => []]));
            }

            if ($commitsUrl.'&page=2' === $url) {
                $commits = [['sha' => 'snapshotSha']];

                return new Response(200, [], $this->json($initialRelease ? $commits : ['commits' => $commits]));
            }

            if ('/repos/owner/repo/git/tags' === $url) {
                /** @var array{tag:string,object:string,message:string} $payload */
                $payload = json_decode((string) $request->getBody(), true);
                $this->assertSame($expectedVersion, $payload['tag']);
                $this->assertSame('snapshotSha', $payload['object']);
                $this->assertStringContainsString('reviewed fix', $payload['message']);
                $this->assertStringNotContainsString('later breaking change', $payload['message']);

                return new Response(201, [], $this->json(['sha' => 'newTagSha']));
            }

            if ('/repos/owner/repo/git/refs' === $url) {
                return new Response(201);
            }

            if ('/repos/owner/repo/releases' === $url) {
                /** @var array{body:string} $payload */
                $payload = json_decode((string) $request->getBody(), true);
                $this->assertStringContainsString('reviewed fix', $payload['body']);
                $this->assertStringNotContainsString('later breaking change', $payload['body']);

                return new Response(201, [], $this->json([
                    'name' => $expectedVersion, 'tag_name' => $expectedVersion,
                    'html_url' => 'url', 'created_at' => '2026-01-04T00:00:00Z',
                ]));
            }

            $this->fail(sprintf('Unexpected request: %s %s', $request->getMethod(), $url));
        };
        $handler = HandlerStack::create(new MockHandler(array_fill(0, 8, $respond)));
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($this->once())->method('validateRelease')
            ->with(Repository::fromString('owner/repo'), new Branch('main'), Version::fromString($expectedVersion), 'snapshotSha');
        $tester = new CommandTester($this->createCommand(new GuzzleClient(['handler' => $handler]), $config));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertSame('laterSha', $branchHead);
        $this->assertSame(1, $branchLookups);
        $this->assertCount(8, $requests);
        $this->assertSame('/repos/owner/repo/branches/main', $requests[0]);
    }

    public function testSnapshotLookupFailureStopsBeforeFetchingPullRequests(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(new Response(404));
        $tester = new CommandTester($this->createCommand($guzzleClient));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to request branch data from the GitHub API for branch "main"');
        try {
            $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true], ['interactive' => false]);
        } finally {
            $this->assertCount(1, $history);
            $this->assertSame('GET', $history[0]['request']->getMethod());
            $this->assertSame('/repos/owner/repo/branches/main', (string) $history[0]['request']->getUri());
        }
    }

    public function testInitialReleaseWithoutPullRequestsInSnapshotDoesNotWrite(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: later feature',
                'mergedAt' => '2026-01-02T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'laterSha'],
            ], [
                'number' => 2, 'author' => ['login' => 'bob'], 'title' => 'fix: missing merge commit',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
            ]]),
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'snapshotSha']])), // snapshot commits
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No eligible pull requests match the branch snapshot "snapshotSha" on branch "main".');
        try {
            $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true], ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $this->assertSame(['GET', 'POST', 'GET', 'GET'], array_map(static fn (array $transaction): string => $transaction['request']->getMethod(), iterator_to_array($history)));
            $this->assertSame('/graphql', $history[1]['request']->getRequestTarget());
            $this->assertStringContainsString('Skipping pull request #1: its merge commit is not reachable from branch snapshot "snapshotSha".', $tester->getDisplay());
            $this->assertStringContainsString('Skipping pull request #2: GitHub did not provide a merge commit ID.', $tester->getDisplay());
        }
    }

    public function testGroupsTypesCaseInsensitively(): void
    {
        $config = new class extends Config {
            public function pullRequestGroups(): array
            {
                return [...parent::pullRequestGroups(), 'Custom Changes' => ['CUSTOM']];
            }
        };
        $prs = [];
        foreach (['FEAT: uppercase feature', 'Feat: mixed-case feature', 'FIX: uppercase fix', 'custom: custom change'] as $index => $title) {
            $prs[] = [
                'number' => $index + 1,
                'author' => ['login' => 'alice'],
                'title' => $title,
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge'.$index],
            ];
        }
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse($prs), // pull requests
            new Response(200, [], $this->json([['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']]])), // tags
            new Response(200, [], $this->json(['status' => 'ahead', 'commits' => [['sha' => 'merge0'], ['sha' => 'merge1'], ['sha' => 'merge2'], ['sha' => 'merge3']]])), // commits since the tag
        );
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('with tag "v1.1.0"', $display);
        $this->assertMatchesRegularExpression('/## New Features[^#]*uppercase feature[^#]*mixed-case feature/s', $display);
        $this->assertMatchesRegularExpression('/## Bug Fixes[^#]*uppercase fix/s', $display);
        $this->assertMatchesRegularExpression('/## Custom Changes[^#]*custom change/s', $display);
        $this->assertStringNotContainsString('Other Changes', $display);
    }

    public function testReleaseNotesIncludeBreakingChangesAndScopes(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([
                [
                    'number' => 1, 'author' => ['login' => 'alice'],
                    'title' => 'feat(API)!: replace the client',
                    'body' => <<<BODY
                    BREAKING CHANGE: Use `NewClient<T>` instead.
                    Update the configuration.

                    BREAKING-CHANGE: Rename the environment variable.

                    Refs: #42
                    BODY,
                    'mergedAt' => '2024-01-01T00:00:00Z', 'baseRefName' => 'main', 'mergeCommit' => ['oid' => 'merge1'],
                ],
                [
                    'number' => 2, 'author' => ['login' => 'bob'],
                    'title' => 'fix: remove the old option',
                    'body' => 'BREAKING-CHANGE: Use the replacement option.',
                    'mergedAt' => '2024-01-02T00:00:00Z', 'baseRefName' => 'main', 'mergeCommit' => ['oid' => 'merge2'],
                ],
                [
                    'number' => 3, 'author' => ['login' => 'bob'],
                    'title' => 'fix!: remove deprecated behavior',
                    'mergedAt' => '2024-01-03T00:00:00Z', 'baseRefName' => 'main', 'mergeCommit' => ['oid' => 'merge3'],
                ],
                [
                    'number' => 4, 'author' => ['login' => 'bob'],
                    'title' => 'fix(cache): correct expiry',
                    'mergedAt' => '2024-01-04T00:00:00Z', 'baseRefName' => 'main', 'mergeCommit' => ['oid' => 'merge4'],
                ],
            ]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1'], ['sha' => 'merge2'], ['sha' => 'merge3'], ['sha' => 'merge4']])), // snapshot commits
            new Response(201, [], $this->json(['sha' => 'tagSha'])), // tag object creation
            new Response(201), // tag reference creation
            new Response(201, [], $this->json([
                'name' => 'v0.1.0', 'tag_name' => 'v0.1.0',
                'html_url' => 'url', 'created_at' => '2024-01-05T00:00:00Z',
            ])), // release creation
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main'], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        /** @var array{message:string} $tag */
        $tag = json_decode((string) $history[4]['request']->getBody(), true);
        /** @var array{body:string} $release */
        $release = json_decode((string) $history[6]['request']->getBody(), true);
        $releaseNotes = <<<RELEASE_NOTES
        ## New Features 🚀

        * feat(API)!: replace the client by @alice in https://github.com/owner/repo/pull/1

          **BREAKING CHANGE:** Use `NewClient<T>` instead.
          Update the configuration.


          **BREAKING CHANGE:** Rename the environment variable.


        ## Bug Fixes 🐛

        * fix!: remove the old option by @bob in https://github.com/owner/repo/pull/2

          **BREAKING CHANGE:** Use the replacement option.

        * fix!: remove deprecated behavior by @bob in https://github.com/owner/repo/pull/3
        * fix(cache): correct expiry by @bob in https://github.com/owner/repo/pull/4

        ## New Contributors

        * @alice made their first contribution in https://github.com/owner/repo/pull/1
        * @bob made their first contribution in https://github.com/owner/repo/pull/2

        **Full Changelog**: https://github.com/owner/repo/commits/v0.1.0

        <!-- Release generated by Imbo Releaser: https://github.com/imbo/releaser -->

        RELEASE_NOTES;

        $this->assertSame($releaseNotes, $tag['message']);
        $this->assertSame($releaseNotes, $release['body']);
    }

    public function testMissingBranch(): void
    {
        [$guzzleClient] = $this->getGuzzleClient();
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Specify a branch');
        $commandTester->execute(['--repository' => 'owner/repo'], ['interactive' => false]);
    }

    public function testInvalidBranch(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json([
                ['name' => 'main'],
                ['name' => 'v1.x'],
            ])), // branches
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['foo', 'bar', 'baz']); // 3 attempts
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"baz" is not a valid branch');
        $commandTester->execute(['--repository' => 'owner/repo']);
    }

    public function testNoValidBranches(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json([
                ['name' => 'develop'],
            ])), // branches
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No valid branches found in the repository');
        $commandTester->execute(['--repository' => 'owner/repo']);
    }

    public function testCreatesNextPrerelease(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json([
                ['name' => 'main'],
                ['name' => 'develop'],
            ])), // branches
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 123,
                'author' => ['login' => 'johndoe'],
                'mergedAt' => '2024-01-01T00:00:00Z',
                'title' => 'feat: support `Map<K, V>` & "quoted values"',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'nightly', 'commit' => ['sha' => 'nightlySha']],
                ['name' => 'v0.1.0-rc.1', 'commit' => ['sha' => 'releaseCandidateSha']],
                ['name' => 'v0.2.0-rc.1', 'commit' => ['sha' => 'otherReleaseCandidateSha']],
            ])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
            new Response(201, [], $this->json(['sha' => 'tagSha'])), // tag object creation
            new Response(201), // tag reference creation
            new Response(201, [], $this->json([
                'name' => 'release name',
                'tag_name' => 'v1.1.1',
                'html_url' => '<release-url>',
                'created_at' => '2024-01-01T00:00:00Z',
            ])), // release creation
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['yes']); // release confirmation
        $commandTester->execute(['--repository' => 'owner/repo', '--no-edit' => true, '--name' => 'Release 0.1', '--draft' => true, '--prerelease' => 'rc']);
        $this->assertStringContainsString('Only one branch available (main)', $commandTester->getDisplay());
        $this->assertStringContainsString('You are about to create the draft prerelease "Release 0.1" for tag "v0.1.0-rc.2" in repository "owner/repo".', $commandTester->getDisplay());
        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $this->assertCount(8, $history);

        $req = $history[0]['request'];
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/repos/owner/repo/branches', $req->getUri()->getPath());

        $req = $history[1]['request'];
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/repos/owner/repo/branches/main', $req->getUri()->getPath());

        $req = $history[2]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/graphql', $req->getUri()->getPath());

        $req = $history[3]['request'];
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/repos/owner/repo/tags', $req->getUri()->getPath());

        $req = $history[4]['request'];
        $this->assertSame('GET', $req->getMethod());
        $this->assertSame('/repos/owner/repo/commits?sha=branchSha&per_page=100', (string) $req->getUri());

        $releaseNotes = <<<RELEASE_NOTES
        ## New Features 🚀

        * feat: support `Map<K, V>` & "quoted values" by @johndoe in https://github.com/owner/repo/pull/123

        ## New Contributors

        * @johndoe made their first contribution in https://github.com/owner/repo/pull/123

        **Full Changelog**: https://github.com/owner/repo/commits/v0.1.0-rc.2

        <!-- Release generated by Imbo Releaser: https://github.com/imbo/releaser -->

        RELEASE_NOTES;

        $req = $history[5]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/repos/owner/repo/git/tags', $req->getUri()->getPath());
        $this->assertSame('/repos/owner/repo/git/tags', $req->getUri()->getPath());
        $body = $req->getBody()->getContents();
        $this->assertJson($body);
        /** @var array<string,mixed> $data */
        $data = json_decode($body, true);
        $this->assertSame('v0.1.0-rc.2', $data['tag']);
        $this->assertSame('branchSha', $data['object']);
        $this->assertSame('commit', $data['type']);
        $this->assertSame($releaseNotes, $data['message']);

        $req = $history[6]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/repos/owner/repo/git/refs', $req->getUri()->getPath());
        $body = $req->getBody()->getContents();
        $this->assertJson($body);

        /** @var array<string,mixed> $data */
        $data = json_decode($body, true);
        $this->assertSame('refs/tags/v0.1.0-rc.2', $data['ref']);
        $this->assertSame('tagSha', $data['sha']);

        $req = $history[7]['request'];
        $this->assertSame('POST', $req->getMethod());
        $this->assertSame('/repos/owner/repo/releases', $req->getUri()->getPath());
        $body = $req->getBody()->getContents();
        $this->assertJson($body);

        /** @var array<string,mixed> $data */
        $data = json_decode($body, true);
        $this->assertSame('Release 0.1', $data['name']);
        $this->assertSame('v0.1.0-rc.2', $data['tag_name']);
        $this->assertSame($releaseNotes, $data['body']);
        $this->assertFalse($data['generate_release_notes']);
        $this->assertTrue($data['draft']);
        $this->assertTrue($data['prerelease']);
    }

    public function testRejectsPrereleaseWithLeadingZero(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient();
        $commandTester = new CommandTester($this->createCommand($guzzleClient));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid prerelease identifier or number: "01.1"');
        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--prerelease' => '01'], ['interactive' => false]);
        } finally {
            $this->assertCount(0, $history);
        }
    }

    public function testSelectValidRepositoryAndBranch(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json([
                ['name' => 'main'],
                ['name' => 'v1'],
                ['name' => 'v2.x'],
            ])), // branches
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 123,
                'author' => ['login' => 'johndoe'],
                'mergedAt' => '2024-01-01T00:00:00Z',
                'title' => 'feat: add new feature',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
            new Response(201, [], $this->json(['sha' => 'tagSha'])), // tag object creation
            new Response(201), // tag reference creation
            new Response(201, [], $this->json([
                'name' => 'release name',
                'tag_name' => 'v1.1.1',
                'html_url' => '<release-url>',
                'created_at' => '2024-01-01T00:00:00Z',
            ])), // release creation
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['owner/repo', 'main', '']); // Press Enter to accept the default.
        $commandTester->execute(['--no-edit' => true]);
        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
    }

    public function testNoPullRequests(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([]), // pull requests
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No merged pull requests were returned for branch "main" in repository "owner/repo".');
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main']);
    }

    public function testFilterPullRequest(): void
    {
        $config = new class extends Config {
            public function filterPullRequest(ReleasePullRequest $pullRequest): bool
            {
                return false;
            }
        };
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
            ]]), // pull requests
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No eligible pull requests remain');
        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main'], ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $this->assertStringContainsString('Skipping pull request #1: excluded by filterPullRequest() in the configuration.', $commandTester->getDisplay());
        }
    }

    public function testSkipsNonConventionalPullRequestsBeforeFiltering(): void
    {
        $config = new class extends Config {
            public function filterPullRequest(ReleasePullRequest $pullRequest): bool
            {
                return true;
            }
        };
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'New feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
            ]]), // pull requests
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No eligible pull requests remain');
        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main'], ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $this->assertStringContainsString('Skipping pull request #1: its title or body is not a valid Conventional Commit message.', $commandTester->getDisplay());
        }
    }

    public function testNoPullRequestsSinceLastTag(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: old feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'mergeCommit' => ['oid' => 'tagsha'],
                'baseRefName' => 'main',
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json([
                'status' => 'identical',
                'commits' => [],
            ])), // no commits since the tag
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No eligible pull requests match the changes since tag "v1.0.0" on branch "main".');
        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main'], ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);
        } finally {
            $this->assertStringContainsString('Skipping pull request #1: its merge commit is not in the changes since tag "v1.0.0".', $commandTester->getDisplay());
        }
    }

    public function testReleaseMembershipUsesCommitsInsteadOfTimestamps(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([
                [
                    'number' => 3,
                    'author' => ['login' => 'alice'],
                    'title' => 'fix: new fix',
                    'mergedAt' => '2024-01-01T00:00:00Z',
                    'baseRefName' => 'main',
                    'mergeCommit' => ['oid' => 'newFixSha'],
                ],
                [
                    'number' => 2,
                    'author' => ['login' => 'bob'],
                    'title' => 'fix: fix with an earlier timestamp',
                    'mergedAt' => '2023-12-31T23:59:59Z',
                    'baseRefName' => 'main',
                    'mergeCommit' => ['oid' => 'earlierFixSha'],
                ],
                [
                    'number' => 1,
                    'author' => ['login' => 'alice'],
                    'title' => 'feat!: already released breaking change',
                    // GitHub recorded the merge one second after the tagged commit.
                    'mergedAt' => '2024-01-01T00:00:01Z',
                    'baseRefName' => 'main',
                    'mergeCommit' => ['oid' => 'tagsha'],
                ],
            ]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json([
                'base_commit' => ['sha' => 'tagsha', 'commit' => ['committer' => ['date' => '2024-01-01T00:00:00Z']]],
                'status' => 'ahead',
                'commits' => [['sha' => 'earlierFixSha'], ['sha' => 'newFixSha']],
            ])), // commits since the tag
        );
        $commandTester = new CommandTester($this->createCommand($guzzleClient));
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $display = $commandTester->getDisplay();
        $this->assertStringContainsString('with tag "v1.0.1"', $display);
        $this->assertStringContainsString('new fix', $display);
        $this->assertStringContainsString('fix with an earlier timestamp', $display);
        $this->assertStringNotContainsString('already released breaking change', $display);
        $this->assertStringNotContainsString('Skipping pull request', $display);
        $this->assertStringNotContainsString('@alice made their first contribution', $display);
        $this->assertStringContainsString('@bob made their first contribution', $display);
        $this->assertCount(4, $history);
        $this->assertSame('/graphql', $history[1]['request']->getRequestTarget());
        $this->assertSame('/repos/owner/repo/compare/tagsha...branchSha?per_page=100', (string) $history[3]['request']->getUri());
    }

    public function testAlreadyReleasedPullRequestWithLaterMergeTimestampDoesNotCreateRelease(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 84,
                'author' => ['login' => 'alice'],
                'title' => 'feat!: already released change',
                'mergedAt' => '2026-09-11T05:44:09Z',
                'mergeCommit' => ['oid' => 'tagsha'],
                'baseRefName' => 'main',
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json([
                'base_commit' => ['sha' => 'tagsha', 'commit' => ['committer' => ['date' => '2026-09-11T05:44:08Z']]],
                'status' => 'identical',
                'commits' => [],
            ])), // commits since the tag
        );
        $commandTester = new CommandTester($this->createCommand($guzzleClient));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No eligible pull requests match the changes since tag "v1.0.0"');
        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main'], ['interactive' => false]);
        } finally {
            $this->assertCount(4, $history);
            foreach ($history as $transaction) {
                $this->assertSame('/graphql' === $transaction['request']->getRequestTarget() ? 'POST' : 'GET', $transaction['request']->getMethod());
            }
        }
    }

    public function testSkipsPullRequestsWithoutMergeCommitSha(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'alice'],
                'title' => 'feat!: change with null SHA',
                'mergedAt' => '2024-01-02T00:00:00Z',
                'mergeCommit' => null,
                'baseRefName' => 'main',
            ], [
                'number' => 2,
                'author' => ['login' => 'bob'],
                'title' => 'feat: change with missing SHA',
                'mergedAt' => '2024-01-02T00:00:00Z',
                'baseRefName' => 'main',
            ], [
                'number' => 3,
                'author' => ['login' => 'charlie'],
                'title' => 'fix: included fix',
                'mergedAt' => '2024-01-03T00:00:00Z',
                'mergeCommit' => ['oid' => 'fixSha'],
                'baseRefName' => 'main',
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json(['status' => 'ahead', 'commits' => [['sha' => 'fixSha']]])), // commits since the tag
        );
        $commandTester = new CommandTester($this->createCommand($guzzleClient));

        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $display = $commandTester->getDisplay();
        $this->assertStringContainsString('Skipping pull request #1: GitHub did not provide a merge commit ID.', $display);
        $this->assertStringContainsString('Skipping pull request #2: GitHub did not provide a merge commit ID.', $display);
        $this->assertStringContainsString('with tag "v1.0.1"', $display);
        $this->assertStringContainsString('included fix', $display);
        $this->assertStringNotContainsString('change with null SHA', $display);
        $this->assertStringNotContainsString('change with missing SHA', $display);
        $this->assertStringNotContainsString('@alice made their first contribution', $display);
        $this->assertStringNotContainsString('@bob made their first contribution', $display);
        $this->assertStringContainsString('@charlie made their first contribution', $display);
        $this->assertCount(4, $history);
    }

    public function testFilterTag(): void
    {
        $config = new class extends Config {
            public function filterTag(ReleaseTag $tag): bool
            {
                return false;
            }
        };
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagSha']],
            ])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['no']);
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true]);

        $this->assertSame(CreateRelease::ABORTED, $commandTester->getStatusCode());
        $this->assertCount(4, $history);
    }

    public function testFilteredPrereleaseTagStillAdvancesPrereleaseNumber(): void
    {
        $config = new class extends Config {
            public function filterTag(ReleaseTag $tag): bool
            {
                return !$tag->version->isPrerelease();
            }
        };
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v0.1.0-rc.1', 'commit' => ['sha' => 'tagSha']],
            ])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            '--repository' => 'owner/repo',
            '--branch' => 'main',
            '--prerelease' => 'rc',
            '--no-edit' => true,
            '--dry-run' => true,
        ], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('with tag "v0.1.0-rc.2"', $commandTester->getDisplay());
    }

    /**
     * @return iterable<string,array{tag:string,title:string,prerelease:?string,message:string}>
     */
    public static function versionOverflowProvider(): iterable
    {
        yield 'major increment' => ['tag' => 'v'.PHP_INT_MAX.'.0.0', 'title' => 'feat!: breaking change', 'prerelease' => null, 'message' => 'Cannot increment major version component'];
        yield 'minor increment' => ['tag' => 'v1.'.PHP_INT_MAX.'.0', 'title' => 'feat: new feature', 'prerelease' => null, 'message' => 'Cannot increment minor version component'];
        yield 'patch increment' => ['tag' => 'v1.2.'.PHP_INT_MAX, 'title' => 'fix: a bug', 'prerelease' => null, 'message' => 'Cannot increment patch version component'];
        yield 'prerelease increment' => ['tag' => 'v0.1.0-rc.'.PHP_INT_MAX, 'title' => 'fix: a bug', 'prerelease' => 'rc', 'message' => 'Cannot increment prerelease sequence'];
        yield 'oversized prerelease sequence' => ['tag' => 'v0.1.0-rc.'.PHP_INT_MAX.'0', 'title' => 'fix: a bug', 'prerelease' => 'rc', 'message' => 'Prerelease sequence exceeds the maximum supported integer'];
    }

    #[DataProvider('versionOverflowProvider')]
    public function testVersionOverflowStopsBeforeWriting(string $tag, string $title, ?string $prerelease, string $message): void
    {
        $commits = [['sha' => 'merge1']];
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => $title,
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([['name' => $tag, 'commit' => ['sha' => 'tagSha']]])),
            // Prerelease-only histories use snapshot commits; stable tags use a comparison.
            new Response(200, [], $this->json(null === $prerelease ? ['status' => 'ahead', 'commits' => $commits] : $commits)),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));
        $input = ['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true];
        if (null !== $prerelease) {
            $input['--prerelease'] = $prerelease;
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        try {
            $tester->execute($input, ['interactive' => false]);
        } finally {
            $this->assertCount(4, $history);
            foreach ($history as $transaction) {
                $this->assertSame('/graphql' === $transaction['request']->getRequestTarget() ? 'POST' : 'GET', $transaction['request']->getMethod());
            }
        }
    }

    /**
     * @return iterable<string,array{skipValidation:bool}>
     */
    public static function validationBypassProvider(): iterable
    {
        yield 'validation enabled' => ['skipValidation' => false];
        yield 'validation skipped' => ['skipValidation' => true];
    }

    #[DataProvider('validationBypassProvider')]
    public function testRejectsExistingTagExcludedByFilter(bool $skipValidation): void
    {
        $config = new class extends Config {
            public function filterTag(ReleaseTag $tag): bool
            {
                return false;
            }
        };
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([
                ['name' => 'v0.1.0', 'commit' => ['sha' => 'tagSha']],
            ])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Tag "v0.1.0" already exists in repository "owner/repo".');
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true, '--skip-pre-release-checks' => $skipValidation], ['interactive' => false]);
    }

    #[TestWith([TagPrefix::Inherit, '2.3.0', null, '3.0.0'])]
    #[TestWith([TagPrefix::Inherit, 'v2.3.0', null, 'v3.0.0'])]
    #[TestWith([TagPrefix::V, '2.3.0', null, 'v3.0.0'])]
    #[TestWith([TagPrefix::V, '2.3.0', 'rc', 'v3.0.0-rc.2'])]
    #[TestWith([TagPrefix::V, null, null, 'v0.1.0+build.1'])]
    #[TestWith([TagPrefix::None, 'v2.3.0', null, '3.0.0'], 'remove the previous tag prefix')]
    #[TestWith([TagPrefix::None, 'v2.3.0', 'rc', '3.0.0-rc.2'], 'remove the prefix from a prerelease')]
    #[TestWith([TagPrefix::None, null, null, '0.1.0+build.1'], 'remove a custom initial version prefix')]
    public function testAppliesConfiguredTagPrefix(TagPrefix $prefix, ?string $previousTag, ?string $prerelease, string $expected): void
    {
        $tags = null === $previousTag ? [] : [['name' => $previousTag, 'commit' => ['sha' => 'tagSha']]];
        if (null !== $prerelease) {
            $tags[] = ['name' => '3.0.0-rc.1', 'commit' => ['sha' => 'rcSha']];
        }

        $commits = [['sha' => 'mergeSha']];
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'snapshotSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat!: remove the old API',
                'mergedAt' => '2026-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'mergeSha'],
            ]]),
            new Response(200, [], $this->json($tags)),
            new Response(200, [], $this->json(null === $previousTag ? $commits : ['status' => 'ahead', 'commits' => $commits])),
        );
        $config = new class($prefix) extends Config {
            public function __construct(private readonly TagPrefix $prefix)
            {
            }

            public function tagPrefix(): TagPrefix
            {
                return $this->prefix;
            }

            protected function initialVersionString(): string
            {
                return 'release-0.1.0+build.1';
            }
        };
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));
        $input = ['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true];
        if (null !== $prerelease) {
            $input['--prerelease'] = $prerelease;
        }
        $tester->execute($input, ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString(sprintf('"%s" with tag "%s"', $expected, $expected), $tester->getDisplay());
        $this->assertCount(4, $history);
    }

    #[TestWith([TagPrefix::Inherit, 'v1.0.0', 'v1.0.1'])]
    #[TestWith([TagPrefix::V, '1.0.0', 'v1.0.1'])]
    #[TestWith([TagPrefix::None, 'v1.0.0', '1.0.1'])]
    public function testReleaseWithExistingTag(TagPrefix $prefix, string $previousTag, string $expected): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 2,
                'author' => ['login' => 'jane'],
                'title' => 'fix: a bug',
                'mergedAt' => '2024-02-01T00:00:00Z',
                'mergeCommit' => ['oid' => 'fixSha'],
                'baseRefName' => 'main',
            ], [
                'number' => 1,
                'author' => ['login' => 'john'],
                'title' => 'feat: initial',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'mergeCommit' => ['oid' => 'tagsha'],
                'baseRefName' => 'main',
            ]]), // pull requests (descending by date)
            new Response(200, [], $this->json([
                ['name' => $previousTag, 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json([
                'status' => 'ahead',
                'commits' => [['sha' => 'fixSha']],
            ])), // commits since the tag
            new Response(201, [], $this->json(['sha' => 'newTagSha'])), // tag object creation
            new Response(201), // tag reference creation
            new Response(201, [], $this->json([
                'name' => $expected,
                'tag_name' => $expected,
                'html_url' => 'https://github.com/owner/repo/releases/tag/'.$expected,
                'created_at' => '2024-02-02T00:00:00Z',
            ])), // release creation
        );
        $config = new class($prefix) extends Config {
            public function __construct(private readonly TagPrefix $prefix)
            {
            }

            public function tagPrefix(): TagPrefix
            {
                return $this->prefix;
            }
        };
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs(['yes']);
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Release created', $commandTester->getDisplay());
        $this->assertCount(7, $history);

        /** @var array{tag:string} $tagData */
        $tagData = json_decode($history[4]['request']->getBody()->getContents(), true);
        $this->assertSame($expected, $tagData['tag']);
    }

    /**
     * @return iterable<string,array{title:string,initial:bool,knownAuthor:bool,expected:string}>
     */
    public static function missingAuthorReleaseProvider(): iterable
    {
        yield 'breaking change alongside known author' => ['title' => 'feat!: remove the old API', 'initial' => false, 'knownAuthor' => true, 'expected' => 'v2.0.0'];
        yield 'feature' => ['title' => 'feat: add an API', 'initial' => false, 'knownAuthor' => false, 'expected' => 'v1.1.0'];
        yield 'fix' => ['title' => 'fix: correct the API', 'initial' => false, 'knownAuthor' => false, 'expected' => 'v1.0.1'];
        yield 'breaking footer' => ['title' => "fix: change the API\n\nBREAKING CHANGE: migrate to the new API", 'initial' => false, 'knownAuthor' => false, 'expected' => 'v2.0.0'];
        yield 'initial release' => ['title' => 'feat: add an API', 'initial' => true, 'knownAuthor' => false, 'expected' => 'v0.1.0'];
    }

    #[DataProvider('missingAuthorReleaseProvider')]
    public function testMissingAuthorsDoNotExcludeReleaseChanges(string $title, bool $initial, bool $knownAuthor, string $expected): void
    {
        $pullRequests = [[
            'number' => 1, 'author' => null, 'title' => $title,
            'mergedAt' => '2024-03-01T00:00:00Z', 'baseRefName' => 'main',
            'mergeCommit' => ['oid' => 'merge1'],
        ], [
            'number' => 3, 'author' => null, 'title' => 'fix: change on another branch',
            'mergedAt' => '2024-01-01T00:00:00Z', 'baseRefName' => '1.x',
            'mergeCommit' => ['oid' => 'merge3'],
        ]];
        $commits = [['sha' => 'merge1']];
        if ($knownAuthor) {
            $pullRequests[] = [
                'number' => 2, 'author' => ['login' => 'alice'], 'title' => 'fix: correct a typo',
                'mergedAt' => '2024-03-02T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge2'],
            ];
            $commits[] = ['sha' => 'merge2'];
        }
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse($pullRequests),
            new Response(200, [], $this->json($initial ? [] : [['name' => 'v1.0.0', 'commit' => ['sha' => 'tagSha']]])),
            new Response(200, [], $this->json($initial ? $commits : ['status' => 'ahead', 'commits' => $commits])),
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));
        $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false]);

        $display = $tester->getDisplay();
        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('with tag "'.$expected.'"', $display);
        $this->assertStringContainsString('API in https://github.com/owner/repo/pull/1', $display);
        $this->assertStringNotContainsString('by @ in', $display);
        $this->assertStringNotContainsString('change on another branch', $display);
        if ($knownAuthor) {
            $this->assertStringContainsString('fix: correct a typo by @alice', $display);
            $this->assertStringContainsString('## New Contributors'."\n\n".'* @alice made their first contribution in https://github.com/owner/repo/pull/2', $display);
        } else {
            $this->assertStringNotContainsString('## New Contributors', $display);
        }
        $this->assertCount(4, $history);
    }

    public function testNewContributorsAreDeterminedByMergeDate(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                // Created last but merged before the previous release.
                'number' => 3,
                'author' => ['login' => 'alice'],
                'title' => 'fix: earlier contribution',
                'mergedAt' => '2024-01-10T00:00:00Z',
                'mergeCommit' => ['oid' => 'oldAliceSha'],
                'baseRefName' => 'main',
            ], [
                // Created before #3 but merged after the previous release.
                'number' => 2,
                'author' => ['login' => 'alice'],
                'title' => 'fix: later contribution',
                'mergedAt' => '2024-03-01T00:00:00Z',
                'mergeCommit' => ['oid' => 'newAliceSha'],
                'baseRefName' => 'main',
            ], [
                // Created first and merged after the previous release.
                'number' => 1,
                'author' => ['login' => 'bob'],
                'title' => 'fix: new contribution',
                'mergedAt' => '2024-03-02T00:00:00Z',
                'mergeCommit' => ['oid' => 'bobSha'],
                'baseRefName' => 'main',
            ]]), // pull requests (creation date descending)
            new Response(200, [], $this->json([
                ['name' => 'v1.0.0', 'commit' => ['sha' => 'tagsha']],
            ])), // tags
            new Response(200, [], $this->json([
                'status' => 'ahead',
                'commits' => [['sha' => 'newAliceSha'], ['sha' => 'bobSha']],
            ])), // commits since the tag
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            '--repository' => 'owner/repo',
            '--branch' => 'main',
            '--no-edit' => true,
            '--dry-run' => true,
        ], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('@alice made their first contribution', $commandTester->getDisplay());
        $this->assertStringContainsString('@bob made their first contribution', $commandTester->getDisplay());
    }

    public function testPullRequestsOnOtherBranchesDoNotMakeBranchEligibleForRelease(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'alice'],
                'title' => 'feat: maintenance feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => '1.x',
            ]]), // pull requests
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('No merged pull requests were returned for branch "main"');
        try {
            $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--dry-run' => true], ['interactive' => false]);
        } finally {
            $this->assertCount(2, $history);
        }
    }

    public function testNewContributorsIncludeUnfilteredRepositoryHistory(): void
    {
        $pullRequests = [];
        foreach ([
            [8, 'dave', 'fix: second contribution', '2024-03-02', 'main', []],
            [7, 'dave', 'fix: first contribution', '2024-03-01', 'main', []],
            [6, 'carol', 'fix: current contribution', '2024-03-01', 'main', []],
            [5, 'bob', 'fix: current contribution', '2024-03-01', 'main', []],
            [4, 'alice', 'fix: current contribution', '2024-03-01', 'main', []],
            [3, 'carol', 'feat!: earlier contribution on another branch', '2024-01-01', '1.x', []],
            [2, 'bob', 'feat: earlier excluded contribution', '2024-01-01', 'main', [['name' => 'skip-release']]],
            [1, 'alice', 'Not a Conventional Commit', '2024-01-01', 'main', []],
        ] as [$number, $login, $title, $date, $branch, $labels]) {
            $pullRequests[] = [
                'number' => $number,
                'author' => ['login' => $login],
                'title' => $title,
                'mergedAt' => $date.'T00:00:00Z',
                'baseRefName' => $branch,
                'labels' => ['nodes' => $labels, 'pageInfo' => ['hasNextPage' => false]],
                'mergeCommit' => ['oid' => 'merge'.$number],
            ];
        }
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse($pullRequests), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json(array_map(static fn (int $number): array => ['sha' => 'merge'.$number], range(1, 8)))), // snapshot commits
        );
        $tester = new CommandTester($this->createCommand($guzzleClient));
        $tester->execute([
            '--repository' => 'owner/repo',
            '--branch' => 'main',
            '--dry-run' => true,
        ], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $tester->getStatusCode());
        foreach (['alice', 'bob', 'carol'] as $login) {
            $this->assertStringNotContainsString('@'.$login.' made their first contribution', $tester->getDisplay());
        }
        $this->assertStringContainsString('@dave made their first contribution in https://github.com/owner/repo/pull/7', $tester->getDisplay());
        $this->assertStringNotContainsString('earlier contribution on another branch', $tester->getDisplay());
        $this->assertStringNotContainsString('earlier excluded contribution', $tester->getDisplay());
        $this->assertStringContainsString('fix: current contribution by @alice', $tester->getDisplay());
        $this->assertCount(4, $history);
    }

    public function testDryRunDoesNotCreateRelease(): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: preserve `<info>value</info>` and `<error>message</error>`',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $commandTester->execute([
            '--repository' => 'owner/repo',
            '--branch' => 'main',
            '-d' => true,
            '--name' => 'Release 0.1',
        ], ['interactive' => false]);

        $this->assertSame(CreateRelease::SUCCESS, $commandTester->getStatusCode());
        $this->assertStringContainsString('Would create release "Release 0.1" with tag "v0.1.0" in "owner/repo".', $commandTester->getDisplay());
        $this->assertStringContainsString('Release notes:', $commandTester->getDisplay());
        $releaseNotes = <<<RELEASE_NOTES
        ## New Features 🚀

        * feat: preserve `<info>value</info>` and `<error>message</error>` by @user1 in https://github.com/owner/repo/pull/1

        ## New Contributors

        * @user1 made their first contribution in https://github.com/owner/repo/pull/1

        **Full Changelog**: https://github.com/owner/repo/commits/v0.1.0

        <!-- Release generated by Imbo Releaser: https://github.com/imbo/releaser -->

        RELEASE_NOTES;
        $this->assertStringContainsString($releaseNotes, $commandTester->getDisplay());
        $this->assertCount(4, $history);
    }

    /**
     * @return iterable<string,array{failure:Response|Throwable}>
     */
    public static function tagReferenceCreationFailureProvider(): iterable
    {
        yield 'lost response' => ['failure' => new ConnectException('Response connection lost', new Request('POST', '/repos/owner/repo/git/refs'))];
        yield 'server error' => ['failure' => new Response(503)];
        yield 'rejected request' => ['failure' => new Response(422)];
    }

    #[DataProvider('tagReferenceCreationFailureProvider')]
    public function testWarnsToInspectTagsWhenReferenceCreationIsUnconfirmed(Response|Throwable $failure): void
    {
        $config = new class extends Config {
            public function gitHubRepository(): string
            {
                return 'default/repo';
            }

            protected function initialVersionString(): string
            {
                return "-release'&v1.2.3";
            }
        };
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])),
            $this->pullRequestsResponse([[
                'number' => 1, 'author' => ['login' => 'alice'], 'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z', 'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]),
            new Response(200, [], $this->json([])),
            new Response(200, [], $this->json([['sha' => 'merge1']])),
            new Response(201, [], $this->json(['sha' => 'tagSha'])),
            $failure,
        );
        $tester = new CommandTester($this->createCommand($guzzleClient, $config));

        try {
            $tester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true], ['interactive' => false]);
            $this->fail('Expected a tag reference creation error.');
        } catch (RuntimeException $e) {
            $this->assertInstanceOf(TagCreationException::class, $e->getPrevious());
            $this->assertStringContainsString("Tag \"-release'&v1.2.3\" creation in repository \"owner/repo\" could not be confirmed", $e->getMessage());
            $this->assertStringContainsString('The tag may already exist', $e->getMessage());
            $this->assertStringContainsString('GitHub release creation was not attempted', $e->getMessage());
            $this->assertStringContainsString('https://github.com/owner/repo/tags', $e->getMessage());
            $this->assertStringContainsString('https://github.com/owner/repo/releases', $e->getMessage());
            $this->assertStringContainsString('An existing stable tag will be treated as a previous release on retry', $e->getMessage());
            $this->assertStringContainsString('Only if it is an orphaned tag from this attempt', $e->getMessage());
            $this->assertStringContainsString('imbo-releaser release:delete --repository '.escapeshellarg('owner/repo').' --tag-only -- '.escapeshellarg("-release'&v1.2.3"), $e->getMessage());
            $this->assertStringNotContainsString('was created', $e->getMessage());
        }

        $this->assertCount(6, $history);
        $this->assertSame('POST', $history[5]['request']->getMethod());
        $this->assertSame('/repos/owner/repo/git/refs', $history[5]['request']->getRequestTarget());
        $this->assertStringNotContainsString('Release created', $tester->getDisplay());
    }

    /**
     * @return iterable<string,array{failure:Response|Throwable}>
     */
    public static function releaseCreationFailureProvider(): iterable
    {
        yield 'lost response' => ['failure' => new ConnectException('Response connection lost', new Request('POST', '/repos/owner/repo/releases'))];
        yield 'server error' => ['failure' => new Response(503)];
        yield 'rejected request' => ['failure' => new Response(422)];
        yield 'malformed success response' => ['failure' => new Response(201, [], '{')];
        yield 'incomplete success response' => ['failure' => new Response(201, [], '{}')];
    }

    #[DataProvider('releaseCreationFailureProvider')]
    public function testWarnsToInspectReleasesBeforeTagCleanup(Response|Throwable $failure): void
    {
        $config = new class extends Config {
            public function gitHubRepository(): string
            {
                return 'default/repo';
            }

            protected function initialVersionString(): string
            {
                return "-release'&v1.2.3";
            }
        };
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
            new Response(201, [], $this->json(['sha' => 'tagSha'])), // tag object creation
            new Response(201), // tag reference creation
            $failure, // release creation
        );
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);

        try {
            $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true], ['interactive' => false]);
            $this->fail('Expected a release creation error.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('release creation could not be confirmed', $e->getMessage());
            $this->assertStringContainsString('The release may already exist', $e->getMessage());
            $this->assertStringContainsString('Inspect releases, including drafts, before deleting the tag or retrying', $e->getMessage());
            $this->assertStringContainsString("Tag \"-release'&v1.2.3\"", $e->getMessage());
            $this->assertStringContainsString('https://github.com/owner/repo/releases', $e->getMessage());
            $this->assertStringContainsString('imbo-releaser release:list --repository '.escapeshellarg('owner/repo'), $e->getMessage());
        }
        $this->assertCount(7, $history);
        $this->assertSame('POST', $history[6]['request']->getMethod());
        $this->assertSame('/repos/owner/repo/releases', $history[6]['request']->getRequestTarget());
    }

    /**
     * @return iterable<string,array{answers:list<string>}>
     */
    public static function unconfirmedReleaseProvider(): iterable
    {
        yield 'explicit refusal' => ['answers' => ['no']];
        yield 'closed input' => ['answers' => []];
    }

    /**
     * @param list<string> $answers
     */
    #[DataProvider('unconfirmedReleaseProvider')]
    public function testAbortsWithoutConfirmation(array $answers): void
    {
        [$guzzleClient, $history] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $config = $this->createPartialMock(Config::class, ['validateRelease']);
        $config->expects($this->never())->method('validateRelease');
        $command = $this->createCommand($guzzleClient, $config);
        $commandTester = new CommandTester($command);
        $commandTester->setInputs($answers);
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--no-edit' => true]);

        $this->assertSame(CreateRelease::ABORTED, $commandTester->getStatusCode());
        $this->assertStringNotContainsString('Release created', $commandTester->getDisplay());
        $this->assertCount(4, $history);
    }

    public function testInvalidTemplate(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            $this->pullRequestsResponse([[
                'number' => 123,
                'author' => ['login' => 'johndoe'],
                'mergedAt' => '2024-01-01T00:00:00Z',
                'title' => 'feat: add new feature',
                'baseRefName' => 'main',
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The specified template file "invalid-template" does not exist or is not readable.');
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--template' => 'invalid-template']);
    }

    public function testInvalidReleaseNotesTemplate(): void
    {
        [$guzzleClient] = $this->getGuzzleClient(
            new Response(200, [], $this->json(['commit' => ['sha' => 'branchSha']])), // branch snapshot
            $this->pullRequestsResponse([[
                'number' => 1,
                'author' => ['login' => 'user1'],
                'title' => 'feat: new feature',
                'mergedAt' => '2024-01-01T00:00:00Z',
                'baseRefName' => 'main',
                'mergeCommit' => ['oid' => 'merge1'],
            ]]), // pull requests
            new Response(200, [], $this->json([])), // tags
            new Response(200, [], $this->json([['sha' => 'merge1']])), // snapshot commits
        );
        $command = $this->createCommand($guzzleClient);
        $commandTester = new CommandTester($command);
        $template = __DIR__.'/../fixtures/invalid-template.twig';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(sprintf('Failed to render release notes template "%s"', $template));
        $commandTester->execute(['--repository' => 'owner/repo', '--branch' => 'main', '--template' => $template]);
    }

    private function createCommand(GuzzleClient $guzzleClient, ?ConfigInterface $config = null): CreateRelease
    {
        return new CreateRelease(
            new Client($guzzleClient),
            new Resolver($config ?? new Config(), __DIR__),
        );
    }
}
