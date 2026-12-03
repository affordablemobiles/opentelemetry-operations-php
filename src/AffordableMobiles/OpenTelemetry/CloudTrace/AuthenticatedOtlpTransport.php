<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use Google\Auth\ApplicationDefaultCredentials;
use Google\Auth\FetchAuthTokenInterface;
use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;

/**
 * Lazily authenticates OTLP/HTTP requests against Google Cloud's Telemetry API
 * (`telemetry.googleapis.com`) using Application Default Credentials so unsampled
 * requests never contact the metadata server or OAuth token endpoints.
 *
 * @implements TransportInterface<'application/x-protobuf'>
 */
class AuthenticatedOtlpTransport implements TransportInterface
{
    private readonly \Closure $credentialsFactory;
    private readonly \Closure $transportBuilder;
    private ?FetchAuthTokenInterface $credentials = null;
    private ?\Throwable $lastError                = null;

    public function __construct(
        private readonly string $endpoint = Variables::DEFAULT_OTLP_ENDPOINT,
        private readonly float $timeout = 10.0,
        ?\Closure $credentialsFactory = null,
        ?\Closure $transportBuilder = null,
    ) {
        $this->credentialsFactory = $credentialsFactory ?? static fn (): FetchAuthTokenInterface => ApplicationDefaultCredentials::getCredentials([
            Variables::TRACE_APPEND_SCOPE,
        ]);

        $this->transportBuilder = $transportBuilder ?? static fn (
            string $endpoint,
            string $contentType,
            array $headers,
            float $timeout,
        ): TransportInterface => (new OtlpHttpTransportFactory())->create(
            $endpoint,
            $contentType,
            $headers,
            null,
            $timeout,
            100,
            1,
        );
    }

    public function contentType(): string
    {
        return ContentTypes::PROTOBUF;
    }

    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->lastError = null;

        try {
            $token = $this->fetchAccessToken();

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

            return $transport
                ->send($payload, $cancellation)
                ->catch(function (\Throwable $throwable): never {
                    $this->lastError = $throwable;

                    throw $throwable;
                })
            ;
        } catch (\Throwable $throwable) {
            $this->lastError = $throwable;

            return new ErrorFuture($throwable);
        }
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function getLastError(): ?\Throwable
    {
        return $this->lastError;
    }

    private function fetchAccessToken(): string
    {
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

        return $token;
    }
}
