<?php declare(strict_types=1);

namespace ImboReleaser\GitHub\Middleware;

use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function str_starts_with;
use function stripos;

final readonly class Retry
{
    private const int DEFAULT_MAX_RETRIES = 3;
    private const int DEFAULT_BASE_DELAY_MS = 1_000;
    private const int MAX_DELAY_MS = 60_000;
    private const string HTTP_DATE_FORMAT = 'D, d M Y H:i:s \G\M\T';

    public function __construct(private int $maxRetries = self::DEFAULT_MAX_RETRIES, private int $baseDelayMs = self::DEFAULT_BASE_DELAY_MS)
    {
    }

    public function decide(int $retries, RequestInterface $request, ?ResponseInterface $response, mixed $exception): bool
    {
        if ($retries >= $this->maxRetries) {
            return false;
        }

        return $this->isGraphQLRequest($request)
            ? $this->decideGraphQL($retries, $request, $response, $exception)
            : $this->decideRest($retries, $request, $response, $exception);
    }

    public function delay(int $retries, ?ResponseInterface $response, ?RequestInterface $request = null): int
    {
        if (null === $response) {
            return $this->backoff($retries);
        }

        $rateLimited = null !== $request && $this->isGraphQLRequest($request)
            ? $this->isGraphQLRateLimit($response)
            : $this->isHttpRateLimit($response);

        $delay = $this->responseDelay($retries, $response, $rateLimited);
        if ($delay > self::MAX_DELAY_MS) {
            throw new RuntimeException('Required retry delay exceeds one minute. Try again later.');
        }

        return (int) $delay;
    }

    private function decideRest(int $retries, RequestInterface $request, ?ResponseInterface $response, mixed $exception): bool
    {
        return 'GET' === $request->getMethod() && $this->retryRead($retries, $response, $exception, $this->isHttpRateLimit($response));
    }

    private function retryRead(int $retries, ?ResponseInterface $response, mixed $exception, bool $rateLimited): bool
    {
        if ($exception instanceof ConnectException) {
            return true;
        }

        if (null === $response) {
            return false;
        }

        if ($this->responseDelay($retries + 1, $response, $rateLimited) > self::MAX_DELAY_MS) {
            return false;
        }

        $status = $response->getStatusCode();

        return $rateLimited || ($status >= 500 && $status <= 504);
    }

    private function decideGraphQL(int $retries, RequestInterface $request, ?ResponseInterface $response, mixed $exception): bool
    {
        return $this->isGraphQLQuery($request)
            ? $this->retryRead($retries, $response, $exception, $this->isGraphQLRateLimit($response))
            : false;
    }

    /**
     * @see https://docs.github.com/en/rest/using-the-rest-api/best-practices-for-using-the-rest-api#handle-rate-limit-errors-appropriately
     * @see https://docs.github.com/en/graphql/overview/rate-limits-and-query-limits-for-the-graphql-api#exceeding-the-rate-limit
     */
    private function responseDelay(int $retries, ResponseInterface $response, bool $rateLimited): float
    {
        $retryAfter = $response->getHeaderLine('Retry-After');
        if (1 === preg_match('/^[0-9]+$/D', $retryAfter)) {
            return (float) $retryAfter * 1_000;
        }

        $date = DateTimeImmutable::createFromFormat(self::HTTP_DATE_FORMAT, $retryAfter, new DateTimeZone('UTC'));
        if (false !== $date && $date->format(self::HTTP_DATE_FORMAT) === $retryAfter) {
            return max(0, $date->getTimestamp() - time()) * 1_000;
        }

        $resetTimestamp = $response->getHeaderLine('X-RateLimit-Reset');
        if ('0' === $response->getHeaderLine('X-RateLimit-Remaining') && 1 === preg_match('/^[0-9]+$/D', $resetTimestamp)) {
            return max(0, (float) $resetTimestamp - time()) * 1_000;
        }

        if ($rateLimited) {
            return self::MAX_DELAY_MS * (2 ** max(0, $retries - 1));
        }

        return $this->backoff($retries);
    }

    private function backoff(int $retries): int
    {
        return (int) min($this->baseDelayMs * (2 ** $retries), self::MAX_DELAY_MS);
    }

    private function isGraphQLRequest(RequestInterface $request): bool
    {
        return '/graphql' === $request->getUri()->getPath();
    }

    private function isGraphQLQuery(RequestInterface $request): bool
    {
        if ('POST' !== $request->getMethod()) {
            return false;
        }

        // Only retry a single explicit query, never a mutation selected by operationName.
        $body = json_decode((string) $request->getBody(), true);
        if (!is_array($body)) {
            return false;
        }

        $query = $body['query'] ?? null;

        return is_string($query) && str_starts_with($query, 'query ') && !isset($body['operationName']);
    }

    private function isHttpRateLimit(?ResponseInterface $response): bool
    {
        if (null === $response) {
            return false;
        }

        $status = $response->getStatusCode();

        return 429 === $status || (403 === $status && ($response->hasHeader('Retry-After') || '0' === $response->getHeaderLine('X-RateLimit-Remaining')));
    }

    private function isGraphQLRateLimit(?ResponseInterface $response): bool
    {
        if ($this->isHttpRateLimit($response)) {
            return true;
        }

        if (null === $response || !in_array($response->getStatusCode(), [200, 403], true)) {
            return false;
        }

        $body = $response->getBody();
        if (!$body->isSeekable()) {
            return false;
        }

        $position = $body->tell();
        try {
            $data = json_decode((string) $body, true);
        } finally {
            $body->seek($position);
        }

        $errors = is_array($data) ? ($data['errors'] ?? null) : null;
        if (is_array($errors)) {
            foreach ($errors as $error) {
                if (is_array($error) && 'RATE_LIMITED' === ($error['type'] ?? null)) {
                    return true;
                }

                $message = is_array($error) ? ($error['message'] ?? null) : null;
                if (is_string($message) && false !== stripos($message, 'secondary rate limit')) {
                    return true;
                }
            }
        }

        // GitHub can return a top-level message for a secondary-limit HTTP 403.
        $message = is_array($data) ? ($data['message'] ?? null) : null;

        return 403 === $response->getStatusCode() && is_string($message) && false !== stripos($message, 'secondary rate limit');
    }
}
