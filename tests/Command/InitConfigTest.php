<?php declare(strict_types=1);

namespace ImboReleaser\Command;

use ImboReleaser\Config\Resolver;
use ImboReleaser\Exception\InvalidArgumentException;
use ImboReleaser\Exception\RuntimeException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

use const PHP_BINARY;

#[CoversClass(InitConfig::class)]
class InitConfigTest extends TestCase
{
    private string $directory;
    private string $file;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/imbo-releaser-'.bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($this->directory);
        $this->file = $this->directory.'/'.Resolver::SHARED_CONFIG_FILE;
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    public function testGeneratesConfigOutsideGitAndAllowsLeavingBranchUnset(): void
    {
        $tester = new CommandTester(new InitConfig($this->directory));
        $tester->setInputs(['invalid-repo', 'owner/repo', '', '', 'y']);

        $this->assertSame(InitConfig::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('Preview of '.Resolver::SHARED_CONFIG_FILE, $tester->getDisplay());
        $this->assertStringContainsString('Review the generated configuration before using it to create a release.', $tester->getDisplay());
        $this->assertStringContainsString('https://github.com/imbo/releaser/blob/main/docs/configuration.md', $tester->getDisplay());
        $this->assertStringContainsString('return \'owner/repo\';', $tester->getDisplay());
        $config = (new Resolver(cwd: $this->directory))->getConfig();
        $this->assertSame('owner/repo', $config->gitHubRepository());
        $this->assertNull($config->branch());
        $this->assertSame('v0.1.0', (string) $config->initialVersion());
    }

    #[TestWith(['https://github.com/example/sample.git'])]
    #[TestWith(['git@github.com:example/sample.git'])]
    #[TestWith(['ssh://git@github.com/example/sample.git'])]
    public function testSuggestsGitHubOrigin(string $origin): void
    {
        (new Process(['git', 'init'], $this->directory))->mustRun();
        (new Process(['git', 'remote', 'add', 'origin', $origin], $this->directory))->mustRun();
        $tester = new CommandTester(new InitConfig($this->directory));
        $tester->setInputs(['', 'main', 'v1.0.0', 'y']);

        $this->assertSame(InitConfig::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('[example/sample]', $tester->getDisplay());
        $config = (new Resolver(cwd: $this->directory))->getConfig();
        $this->assertSame('example/sample', $config->gitHubRepository());
        $this->assertSame('main', $config->branch());
        $this->assertSame('v1.0.0', (string) $config->initialVersion());
    }

    public function testGeneratesWithoutPromptsAndPreservesLiteralValues(): void
    {
        $tester = new CommandTester(new InitConfig($this->directory));
        $this->assertSame(InitConfig::SUCCESS, $tester->execute([
            '--repository' => 'owner/repo',
            '--branch' => "release/team's-branch",
            '--initial-version' => 'release-v1.0.0+build.1',
        ], ['interactive' => false]));

        $config = (new Resolver(cwd: $this->directory))->getConfig();
        $this->assertSame("release/team's-branch", $config->branch());
        $this->assertSame('release-v1.0.0+build.1', (string) $config->initialVersion());
    }

    /** @param list<string> $answers */
    #[TestWith([['owner/repo', '', '', 'n']])]
    #[TestWith([['owner/repo', '', '']])]
    #[TestWith([['owner/repo']])]
    public function testDoesNotWriteWithoutConfirmation(array $answers): void
    {
        $tester = new CommandTester(new InitConfig($this->directory));
        $tester->setInputs($answers);

        $this->assertSame(BaseCommand::ABORTED, $tester->execute([]));
        $this->assertFileDoesNotExist($this->file);
    }

    public function testDoesNotOverwriteExistingConfig(): void
    {
        file_put_contents($this->file, 'existing configuration');
        $tester = new CommandTester(new InitConfig($this->directory));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(Resolver::SHARED_CONFIG_FILE.' already exists');

        try {
            $tester->execute(['--repository' => 'owner/repo'], ['interactive' => false]);
        } finally {
            $this->assertSame('existing configuration', file_get_contents($this->file));
        }
    }

    public function testWarnsAboutLocalConfigWithoutLoadingIt(): void
    {
        $localConfig = $this->directory.'/'.Resolver::LOCAL_CONFIG_FILE;
        file_put_contents($localConfig, '<?php throw new \LogicException();');
        $tester = new CommandTester(new InitConfig($this->directory));

        $this->assertSame(InitConfig::SUCCESS, $tester->execute(['--repository' => 'owner/repo'], ['interactive' => false]));
        $this->assertStringContainsString(Resolver::LOCAL_CONFIG_FILE.' takes precedence', $tester->getDisplay());
        $this->assertFileExists($this->file);
    }

    public function testInteractiveInitWritesToCurrentDirectoryWithoutADestinationPrompt(): void
    {
        $process = new Process(
            [PHP_BINARY, __DIR__.'/../../imbo-releaser', 'init', '--repository=owner/repo', '--branch=main', '--initial-version=v1.0.0'],
            $this->directory,
            input: "y\n",
        );
        $process->mustRun();

        $this->assertStringNotContainsString('Where should this configuration be saved?', $process->getErrorOutput());
        $this->assertStringContainsString('Write this configuration?', $process->getErrorOutput());
        $this->assertFileExists($this->file);
    }

    /** @param array<string, string> $options */
    #[TestWith([[], 'owner/repo format'])]
    #[TestWith([['--repository' => 'https://github.com/owner/repo'], 'owner/repo format'])]
    #[TestWith([['--repository' => 'owner/repo', '--branch' => ''], 'non-empty branch name'])]
    #[TestWith([['--repository' => 'owner/repo', '--branch' => 'feature with spaces'], 'without whitespace'])]
    #[TestWith([['--repository' => 'owner/repo', '--initial-version' => '1.0'], 'Invalid version string'])]
    #[TestWith([['--repository' => 'owner/repo', '--initial-version' => '1.0.0-rc.1'], 'stable initial version'])]
    public function testRejectsInvalidOptions(array $options, string $message): void
    {
        $tester = new CommandTester(new InitConfig($this->directory));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionCode(InitConfig::INVALID);
        $this->expectExceptionMessage($message);

        try {
            $tester->execute($options, ['interactive' => false]);
        } finally {
            $this->assertFileDoesNotExist($this->file);
        }
    }
}
