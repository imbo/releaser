<?php declare(strict_types=1);

namespace ImboReleaser\Config;

use ImboReleaser\Config;
use ImboReleaser\ConfigInterface;
use ImboReleaser\Exception\InvalidArgumentException;
use Symfony\Component\Filesystem\Path;
use Throwable;

use function sprintf;

use const DIRECTORY_SEPARATOR;

final class Resolver
{
    public const string LOCAL_CONFIG_FILE = '.imbo-releaser.php';
    public const string SHARED_CONFIG_FILE = '.imbo-releaser.dist.php';

    private ?ConfigInterface $config = null;
    private ?string $configFilePath = null;
    private readonly string $cwd;

    /**
     * @param ?string $cwd The current working directory used to resolve relative config files. Defaults to the process working directory.
     */
    public function __construct(private readonly ConfigInterface $defaultConfig = new Config(), ?string $cwd = null)
    {
        $this->cwd = $cwd ?? getcwd() ?: '';
    }

    /**
     * Get the configuration to use for the release process.
     *
     * Repeated calls to this method will return the same configuration instance, unless a new
     * configuration file path is provided.
     *
     * @throws InvalidArgumentException if an invalid configuration file path is provided
     */
    public function getConfig(?string $configFilePath = null): ConfigInterface
    {
        if (null !== $configFilePath && '' !== $configFilePath) {
            $file = $this->loadConfigFile($configFilePath);
            if (null === $file) {
                throw new InvalidArgumentException(sprintf('Config file "%s" is not readable, or does not return a valid configuration', $configFilePath));
            }

            [$this->config, $this->configFilePath] = $file;

            return $this->config;
        }

        if (null !== $this->config) {
            return $this->config;
        }

        foreach ([self::LOCAL_CONFIG_FILE, self::SHARED_CONFIG_FILE] as $candidate) {
            $file = $this->loadConfigFile($candidate);
            if (null !== $file) {
                [$this->config, $this->configFilePath] = $file;
                break;
            }
        }

        $this->config ??= $this->defaultConfig;

        return $this->config;
    }

    public function configFilePath(): ?string
    {
        return $this->configFilePath;
    }

    /**
     * @return ?array{0:ConfigInterface,1:string}
     */
    private function loadConfigFile(string $file): ?array
    {
        if (!Path::isAbsolute($file)) {
            $file = $this->cwd.DIRECTORY_SEPARATOR.$file;
        }

        if (!file_exists($file) || !is_readable($file)) {
            return null;
        }

        try {
            $config = require $file;
        } catch (Throwable $e) {
            throw new InvalidArgumentException(sprintf('Config file "%s" could not be loaded: %s', $file, $e->getMessage()), previous: $e);
        }

        if (!$config instanceof ConfigInterface) {
            throw new InvalidArgumentException(sprintf('Config file "%s" does not return a valid configuration', $file));
        }

        return [$config, $file];
    }
}
