<?php declare(strict_types=1);

namespace ImboReleaser\GitHub\Middleware;

use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\TokenResolver;
use Psr\Http\Message\RequestInterface;

use function sprintf;

final readonly class TokenAuthentication
{
    public const string API_ORIGIN = 'https://api.github.com';

    public function __construct(private TokenResolver $tokenResolver)
    {
    }

    public function __invoke(RequestInterface $request): RequestInterface
    {
        // Redirects and pagination links can replace the client's base URI.
        $uri = $request->getUri();
        if (self::API_ORIGIN !== $uri->getScheme().'://'.$uri->getAuthority()) {
            throw new RuntimeException(sprintf('Refusing to send a GitHub API request outside %s.', self::API_ORIGIN));
        }

        $token = $this->tokenResolver->getGitHubToken();
        if (null === $token) {
            throw new RuntimeException('Failed to resolve the required GitHub API token. Please make sure to set the "GITHUB_TOKEN" environment variable or authenticate using the GitHub CLI.');
        }

        return $request->withHeader('Authorization', sprintf('Bearer %s', $token));
    }
}
