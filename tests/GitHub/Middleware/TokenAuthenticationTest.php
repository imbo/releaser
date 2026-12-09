<?php declare(strict_types=1);

namespace ImboReleaser\GitHub\Middleware;

use GuzzleHttp\Client as GuzzleHttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use ImboReleaser\Exception\RuntimeException;
use ImboReleaser\GitHub\Client;
use ImboReleaser\GitHub\Repository;
use ImboReleaser\GitHub\TokenResolver;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(TokenAuthentication::class)]
class TokenAuthenticationTest extends TestCase
{
    #[TestWith(['https://api.github.com/repos/owner/repo'])]
    #[TestWith(['https://API.GITHUB.COM:443/repos/owner/repo'])]
    public function testAddsAuthorizationHeader(string $url): void
    {
        $middleware = new TokenAuthentication($this->tokenResolver('token'));
        $request = new Request('GET', $url, ['Accept' => 'application/json']);

        $request = $middleware($request);

        $this->assertSame('Bearer token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/json', $request->getHeaderLine('Accept'));
    }

    public function testThrowsWhenTokenCannotBeResolved(): void
    {
        $middleware = new TokenAuthentication($this->tokenResolver(null));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to resolve the required GitHub API token.');
        $middleware(new Request('GET', 'https://api.github.com/repos/owner/repo'));
    }

    #[TestWith(['/repos/owner/repo'])]
    #[TestWith(['http://api.github.com/repos/owner/repo'])]
    #[TestWith(['https://api.github.com:8443/repos/owner/repo'])]
    #[TestWith(['https://github.com/repos/owner/repo'])]
    public function testRejectsRequestsOutsideTheApiOriginBeforeResolvingAToken(string $url): void
    {
        $resolver = $this->createMock(TokenResolver::class);
        $resolver->expects($this->never())->method('getGitHubToken');
        $middleware = new TokenAuthentication($resolver);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to send a GitHub API request outside https://api.github.com.');
        $middleware(new Request('GET', $url));
    }

    /**
     * @param array<string, string> $headers
     */
    #[TestWith([302, ['Location' => 'https://example.invalid/branches']])]
    #[TestWith([200, ['Link' => '<https://example.invalid/branches>; rel="next"']])]
    public function testRejectsCrossOriginRedirectsAndPaginationBeforeSendingTheRequest(int $status, array $headers): void
    {
        $handler = new MockHandler([new Response($status, $headers, '[]'), new Response(200, [], '[]')]);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::mapRequest(new TokenAuthentication($this->tokenResolver('token'))));
        $client = new Client(new GuzzleHttpClient(['handler' => $stack, 'base_uri' => TokenAuthentication::API_ORIGIN]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Refusing to send a GitHub API request outside https://api.github.com.');

        try {
            iterator_to_array($client->getBranches(Repository::fromString('owner/repo')));
        } finally {
            $this->assertCount(1, $handler);
        }
    }

    private function tokenResolver(?string $token): TokenResolver
    {
        return new class($token) extends TokenResolver {
            public function __construct(private readonly ?string $token)
            {
            }

            public function getGitHubToken(): ?string
            {
                return $this->token;
            }
        };
    }
}
