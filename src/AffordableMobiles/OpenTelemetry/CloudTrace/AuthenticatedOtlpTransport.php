<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\Cache\MemoryCacheItemPool;
use Google\Auth\FetchAuthTokenInterface;
use Nyholm\Psr7\Factory\Psr17Factory;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\SDK\Common\Export\Http\PsrTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Psr18Client;

/**
 * Lazily authenticates OTLP/HTTP requests against Google Cloud's Telemetry API
 * (`telemetry.googleapis.com`) using Application Default Credentials and an isolated
 * Symfony `Psr18Client` so unsampled requests make zero network calls and sampled
 * flushes bypass application-level Guzzle instrumentation hooks while reusing TLS sockets.
 *
 * @implements TransportInterface<'application/x-protobuf'>
 */
class AuthenticatedOtlpTransport implements TransportInterface
{
    private const MAX_ERROR_BODY_BYTES = 1024;
    private const TOKEN_EXPIRY_BUFFER  = 60;

    private readonly \Closure $credentialsFactory;
    private readonly ?\Closure $transportBuilder;

    private ?FetchAuthTokenInterface $credentials = null;
    private ?TransportInterface $cachedTransport  = null;
    private ?string $cachedAccessToken            = null;
    private int $cachedTokenExpiresAt             = 0;
    private ?\Throwable $lastHttpError            = null;
    private ?\Throwable $lastError                = null;

    public function __construct(
        private readonly string $endpoint = Variables::DEFAULT_OTLP_ENDPOINT,
        private readonly float $timeout = 10.0,
        ?\Closure $credentialsFactory = null,
        ?\Closure $transportBuilder = null,
    ) {
        $authTimeout = min(5.0, $this->timeout > 0.0 ? $this->timeout : 5.0);

        $this->credentialsFactory = $credentialsFactory ?? static function () use ($authTimeout): FetchAuthTokenInterface {
            $psr18Client = new Psr18Client(HttpClient::create(['timeout' => $authTimeout]));
            $httpHandler = static fn (RequestInterface $request): ResponseInterface => $psr18Client->sendRequest($request);

            return ApplicationDefaultCredentials::getCredentials(
                [Variables::TRACE_APPEND_SCOPE],
                $httpHandler,
                null,
                new MemoryCacheItemPool(),
            );
        };

        $this->transportBuilder = $transportBuilder;
    }

    public function contentType(): string
    {
        return ContentTypes::PROTOBUF;
    }

    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->lastError     = null;
        $this->lastHttpError = null;

        try {
            $token = $this->fetchAccessToken();

            if (null !== $this->transportBuilder) {
                $headers = [
                    'Authorization' => 'Bearer '.$token,
                ];

                /** @var TransportInterface $transport */
                $transport = ($this->transportBuilder)(
                    $this->endpoint,
                    ContentTypes::PROTOBUF,
                    $headers,
                    $this->timeout,
                );
            } else {
                $transport = $this->getOrCreateDefaultTransport();
            }

            return $transport
                ->send($payload, $cancellation)
                ->catch(function (\Throwable $throwable): never {
                    $enriched        = $this->lastHttpError ?? $throwable;
                    $this->lastError = $enriched;

                    throw $enriched;
                })
            ;
        } catch (\Throwable $throwable) {
            $enriched        = $this->lastHttpError ?? $throwable;
            $this->lastError = $enriched;

            return new ErrorFuture($enriched);
        }
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->cachedTransport?->shutdown($cancellation) ?? true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->cachedTransport?->forceFlush($cancellation) ?? true;
    }

    public function getLastError(): ?\Throwable
    {
        return $this->lastError;
    }

    private function getOrCreateDefaultTransport(): TransportInterface
    {
        if (null !== $this->cachedTransport) {
            return $this->cachedTransport;
        }

        $effectiveTimeout = $this->timeout > 0.0 ? $this->timeout : 10.0;
        $innerClient      = new Psr18Client(HttpClient::create(['timeout' => $effectiveTimeout]));
        $psr17Factory     = new Psr17Factory();

        $decoratingClient = new class($innerClient, fn (): string => $this->fetchAccessToken(), function (int $status, ResponseInterface $response, RequestInterface $request): void {
            $this->recordHttpError($status, $response, $request);
        }) implements ClientInterface {
            public function __construct(
                private readonly ClientInterface $delegate,
                private readonly \Closure $tokenProvider,
                private readonly \Closure $onHttpError,
            ) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                /** @var string $token */
                $token         = ($this->tokenProvider)();
                $authenticated = $request->withHeader('Authorization', 'Bearer '.$token);
                $response      = $this->delegate->sendRequest($authenticated);
                $status        = $response->getStatusCode();

                if ($status >= 400) {
                    ($this->onHttpError)($status, $response, $authenticated);
                }

                return $response;
            }
        };

        $reflection = new \ReflectionClass(PsrTransportFactory::class);
        $paramCount = $reflection->getConstructor()?->getNumberOfParameters() ?? 3;

        $factory = $paramCount >= 4
            ? new PsrTransportFactory($decoratingClient, $psr17Factory, $psr17Factory, new NullLogger())
            : new PsrTransportFactory($decoratingClient, $psr17Factory, $psr17Factory);

        $this->cachedTransport = $factory->create(
            $this->endpoint,
            ContentTypes::PROTOBUF,
            [],
            null,
            $effectiveTimeout,
            100,
            1,
        );

        return $this->cachedTransport;
    }

    private function recordHttpError(int $status, ResponseInterface $response, RequestInterface $request): void
    {
        if (401 === $status) {
            $this->cachedAccessToken    = null;
            $this->cachedTokenExpiresAt = 0;
        }

        $bodySnippet = '';

        try {
            $body = $response->getBody();
            if ($body->isReadable()) {
                if ($body->isSeekable()) {
                    $body->rewind();
                }

                $raw = $body->read(self::MAX_ERROR_BODY_BYTES);
                if ($body->isSeekable()) {
                    $body->rewind();
                }

                $bodySnippet = trim($raw);
                if (\strlen($bodySnippet) > self::MAX_ERROR_BODY_BYTES) {
                    $bodySnippet = \function_exists('mb_strcut')
                        ? mb_strcut($bodySnippet, 0, self::MAX_ERROR_BODY_BYTES, 'UTF-8')
                        : substr($bodySnippet, 0, self::MAX_ERROR_BODY_BYTES);
                }
            }
        } catch (\Throwable) {
        }

        $detail = '' !== $bodySnippet
            ? \sprintf('OTLP HTTP %d %s from %s: %s', $status, $response->getReasonPhrase(), (string) $request->getUri(), $bodySnippet)
            : \sprintf('OTLP HTTP %d %s from %s', $status, $response->getReasonPhrase(), (string) $request->getUri());

        $this->lastHttpError = new \RuntimeException($detail, $status);
    }

    private function fetchAccessToken(): string
    {
        $now = time();
        if (null !== $this->cachedAccessToken && $now < $this->cachedTokenExpiresAt) {
            return $this->cachedAccessToken;
        }

        if (null === $this->credentials) {
            /** @var FetchAuthTokenInterface $credentials */
            $credentials       = ($this->credentialsFactory)();
            $this->credentials = $credentials;
        }

        $authToken = $this->credentials->fetchAuthToken();
        $token     = $authToken['access_token'] ?? null;

        if (!\is_string($token) || '' === $token) {
            throw new \RuntimeException('Failed to obtain a valid OAuth2 access_token from Application Default Credentials.');
        }

        if (isset($authToken['expires_at']) && is_numeric($authToken['expires_at'])) {
            $expiresAt = (int) $authToken['expires_at'] - self::TOKEN_EXPIRY_BUFFER;
        } elseif (isset($authToken['expires_in']) && is_numeric($authToken['expires_in'])) {
            $expiresAt = $now + (int) $authToken['expires_in'] - self::TOKEN_EXPIRY_BUFFER;
        } else {
            $expiresAt = $now + 300;
        }

        $this->cachedAccessToken    = $token;
        $this->cachedTokenExpiresAt = $expiresAt > $now ? $expiresAt : ($now + 1);

        return $token;
    }
}
