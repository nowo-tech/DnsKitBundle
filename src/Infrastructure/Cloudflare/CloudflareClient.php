<?php

declare(strict_types=1);

namespace Nowo\DnsKitBundle\Infrastructure\Cloudflare;

use JsonException;
use Nowo\DnsKitBundle\Domain\Exception\DnsKitException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderResponseException;
use Nowo\DnsKitBundle\Domain\Exception\DnsProviderUnavailableException;
use Nowo\DnsKitBundle\Domain\Exception\DnsRateLimitedException;
use Nowo\DnsKitBundle\Domain\Port\DnsKitSettingsProviderInterface;
use Nowo\DnsKitBundle\Domain\Settings\DnsKitSettings;
use Nowo\DnsKitBundle\Domain\Value\DnsApiToken;
use Nowo\OutboundUrlGuardBundle\Exception\UnsafeOutboundUrlException;
use Nowo\OutboundUrlGuardBundle\Guard\OutboundUrlGuard;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function count;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function min;
use function preg_match;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

/**
 * The only HTTP edge of the kit (contract section 14). Every call goes to the constant {@see self::BASE_URL} (no
 * configuration, database or request value can change it), through OutboundUrlGuard with private addresses never
 * allowed (the resolved public address is pinned), without redirects (a 3xx is a failure), with the idle timeout and
 * the total duration cap of the settings, TLS verification on, and a streamed body capped at
 * `outbound.max_response_bytes`. JSON is decoded with a depth of 16 and the envelope checked key by key; the
 * provider's messages are never read.
 *
 * Retries (rule 5): in the console and Messenger only ({@see Backoff}), a 5xx or transport failure is retried after
 * 2 s then 8 s, and a 429 after its `Retry-After` when it is at most `outbound.max_backoff_seconds`, up to
 * `outbound.retries` times. A web request never waits. The token goes into the `Authorization` header of one request
 * and nowhere else; the bundle's HTTP client has no logger and is not traced by the profiler. Stateless.
 *
 * @internal
 */
final readonly class CloudflareClient
{
    /** The only base URL the kit calls. */
    public const BASE_URL = 'https://api.cloudflare.com/client/v4/';

    /** The User-Agent of the kit's requests. */
    public const USER_AGENT = 'nowo-dns-kit/0.1';

    /** Waits before the first and later transient retries, seconds. */
    private const TRANSIENT_WAITS = [2, 8];

    /** JSON depth limit. */
    private const DEPTH = 16;

    /**
     * Wires the client.
     */
    public function __construct(
        private HttpClientInterface $http,
        private OutboundUrlGuard $guard,
        private DnsKitSettingsProviderInterface $settings,
        private Backoff $backoff = new Backoff(),
    ) {
    }

    /**
     * One API call, retried as described above.
     *
     * @param string $path relative to {@see self::BASE_URL}, built from validated ids only
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     *
     * @throws DnsKitException
     */
    public function call(#[SensitiveParameter] DnsApiToken $token, string $method, string $path, array $query = [], ?array $json = null): CloudflareAnswer
    {
        $settings = $this->settings->settings();
        if (!$settings->outboundEnabled) {
            throw new DnsProviderUnavailableException(DnsProviderUnavailableException::OUTBOUND_DISABLED);
        }

        for ($attempt = 0;; ++$attempt) {
            $retry = $this->backoff->canWait() && $attempt < $settings->retries;

            try {
                return $this->once($token, $method, $path, $query, $json, $settings);
            } catch (DnsRateLimitedException $e) {
                $wait = $e->retryAfterSeconds ?? 1;
                if (!$retry || $wait > $settings->maxBackoffSeconds) {
                    throw $e;
                }
            } catch (DnsProviderUnavailableException $e) {
                if (!$retry || ($e->reason !== DnsProviderUnavailableException::SERVER && $e->reason !== DnsProviderUnavailableException::TRANSPORT)) {
                    throw $e;
                }
                $wait = min($settings->maxBackoffSeconds, self::TRANSIENT_WAITS[$attempt] ?? 8);
            }
            $this->backoff->wait($wait);
        }
    }

    /**
     * One request.
     *
     * @param array<string, scalar> $query
     * @param array<string, mixed>|null $json
     *
     * @throws DnsKitException
     */
    private function once(#[SensitiveParameter] DnsApiToken $token, string $method, string $path, array $query, ?array $json, DnsKitSettings $settings): CloudflareAnswer
    {
        $url = self::BASE_URL . $path;

        try {
            $pin = $this->guard->httpClientOptions($url, false, true);
        } catch (UnsafeOutboundUrlException) {
            throw new DnsProviderUnavailableException(DnsProviderUnavailableException::GUARD_REFUSED);
        }

        $options = $pin + [
            'headers'       => ['Authorization' => 'Bearer ' . $token->reveal(), 'Accept' => 'application/json', 'User-Agent' => self::USER_AGENT],
            'max_redirects' => 0,
            'timeout'       => (float) $settings->timeout,
            'max_duration'  => (float) $settings->maxDuration,
            'verify_peer'   => true,
            'verify_host'   => true,
            'buffer'        => false,
        ];
        if ($query !== []) {
            $options['query'] = $query;
        }
        if ($json !== null) {
            $options['json'] = $json;
        }

        $status = 0;

        try {
            $response = $this->http->request($method, $url, $options);
            $status   = $response->getStatusCode();
            $body     = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > $settings->maxResponseBytes) {
                    $response->cancel();

                    throw new DnsProviderResponseException([], $status, DnsProviderResponseException::BODY_TOO_LARGE);
                }
            }
            $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
        } catch (TransportExceptionInterface) {
            throw new DnsProviderUnavailableException(DnsProviderUnavailableException::TRANSPORT, $status);
        }

        if ($status >= 300 && $status < 400) {
            throw new DnsProviderUnavailableException(DnsProviderUnavailableException::REDIRECT, $status);
        }
        $retry = is_string($retryAfter) && preg_match('/\A[0-9]{1,5}\z/D', trim($retryAfter)) === 1 ? (int) trim($retryAfter) : null;

        try {
            $data = json_decode($body, true, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $status >= 400 ? CloudflareErrorMapper::map($status, [], $retry) : new DnsProviderResponseException([], $status, DnsProviderResponseException::ENVELOPE_INVALID);
        }
        if (!is_array($data)) {
            throw $status >= 400 ? CloudflareErrorMapper::map($status, [], $retry) : new DnsProviderResponseException([], $status, DnsProviderResponseException::ENVELOPE_INVALID);
        }
        $codes = $this->codes($data['errors'] ?? null);
        if ($status < 200 || $status >= 300 || ($data['success'] ?? null) !== true) {
            throw CloudflareErrorMapper::map($status, $codes, $retry);
        }

        return new CloudflareAnswer($data['result'] ?? null, is_array($data['result_info'] ?? null) ? $data['result_info'] : [], $status);
    }

    /**
     * The numeric codes of the envelope's `errors` (at most 10; messages ignored).
     *
     * @return list<int>
     */
    private function codes(mixed $errors): array
    {
        $codes = [];
        if (!is_array($errors)) {
            return $codes;
        }
        foreach ($errors as $error) {
            if (is_array($error) && is_int($error['code'] ?? null) && count($codes) < 10) {
                $codes[] = $error['code'];
            }
        }

        return $codes;
    }
}
