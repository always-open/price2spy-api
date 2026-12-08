<?php

namespace AlwaysOpen\Price2SpyApi\Connect;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;
use SensitiveParameter;

/**
 * Sends signed requests to the Price2Spy Connect API and turns every failure into a
 * RuntimeException.
 *
 * Each attempt is signed when it is sent, so a retried request carries its own date and
 * signature. Only a transport failure is retried; an HTTP status never is, a 429 included.
 * The Client Secret and the signature appear in no exception message.
 */
class ConnectTransport
{
    /** How many times a request is sent again after a transport failure. */
    public const RETRIES = 3;

    /** The wait before each retry. */
    public const RETRY_WAIT_SECONDS = 2;

    private const CONTENT_TYPE = 'application/json';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $clientId,
        #[SensitiveParameter] private readonly string $clientSecret,
        private readonly int $timeout,
    ) {}

    /**
     * GET $path with $query and return the 2xx response. Retried on a transport failure.
     *
     * @param  array<string, bool|int|string>  $query  sent in the order given
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->request('GET', $this->url($path, $query), null, retry: true);
    }

    /**
     * Send $payload as a JSON body to $path and return the 2xx response.
     *
     * Pass $retry as false for a create: a create is not idempotent, so replaying it after
     * a lost response could create a duplicate.
     *
     * @param  'POST'|'PATCH'|'DELETE'  $method
     * @param  array<string, mixed>  $payload
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     */
    public function send(string $method, string $path, array $payload, bool $retry): Response
    {
        return $this->request(strtoupper($method), $this->url($path), json_encode($payload, JSON_THROW_ON_ERROR), $retry);
    }

    private function request(string $method, string $url, ?string $body, bool $retry): Response
    {
        $attempts = $retry ? 1 + self::RETRIES : 1;

        for ($attempt = 1; ; $attempt++) {
            try {
                $response = $this->attempt($method, $url, $body);

                break;
            } catch (ConnectionException $e) {
                if ($attempt >= $attempts) {
                    throw new RuntimeException('Price2Spy Connect request failed: '.$e->getMessage(), 0, $e);
                }

                Sleep::for(self::RETRY_WAIT_SECONDS)->seconds();
            }
        }

        if (! $response->successful()) {
            throw new RuntimeException($this->failureMessage($response), $response->status());
        }

        return $response;
    }

    /**
     * @throws ConnectionException
     */
    private function attempt(string $method, string $url, ?string $body): Response
    {
        $date = (string) Carbon::now()->getTimestamp();

        $request = Http::timeout($this->timeout)->withHeaders([
            'Authorization' => "HmacSHA256 {$this->clientId}:".$this->signature($method, $url, $date, $body),
            'X-P2S-Date' => $date,
        ]);

        if ($body !== null) {
            $request = $request->withBody($body, self::CONTENT_TYPE);
        }

        return $request->send($method, $url);
    }

    /**
     * The Base64 HMAC-SHA256 of the request, keyed with the Client Secret. The signed string
     * is the method, the bare host, the content type when a body is sent, the path with its
     * query string exactly as sent, the date, and the body, joined by newlines.
     */
    private function signature(string $method, string $url, string $date, ?string $body): string
    {
        $parts = parse_url($url);
        $resource = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        $fields = $body === null
            ? [$method, $parts['host'] ?? '', $resource, $date, '']
            : [$method, $parts['host'] ?? '', self::CONTENT_TYPE, $resource, $date, $body];

        return base64_encode(hash_hmac('sha256', implode("\n", $fields), $this->clientSecret, true));
    }

    /**
     * @param  array<string, bool|int|string>  $query
     */
    private function url(string $path, array $query = []): string
    {
        $url = rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');

        if ($query === []) {
            return $url;
        }

        $query = array_map(fn ($value) => is_bool($value) ? ($value ? 'true' : 'false') : $value, $query);

        return $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The message for a non-2xx response: the error's message, its error id when it has
     * one, and its field errors when it has any. A body that is not an error object is
     * quoted instead.
     */
    private function failureMessage(Response $response): string
    {
        $error = $response->json();

        $message = is_array($error) && is_string($error['message'] ?? null)
            ? $error['message']
            : mb_strimwidth($response->body(), 0, 500, '...');

        $text = "Price2Spy Connect request failed with HTTP {$response->status()}: {$message}";

        if (is_array($error) && is_scalar($error['errorId'] ?? null)) {
            $text .= " (error id {$error['errorId']})";
        }

        $fieldErrors = [];

        foreach (is_array($error) && is_array($error['fieldErrors'] ?? null) ? $error['fieldErrors'] : [] as $fieldError) {
            if (is_array($fieldError) && is_string($fieldError['field'] ?? null) && is_string($fieldError['message'] ?? null)) {
                $fieldErrors[] = "{$fieldError['field']}: {$fieldError['message']}";
            }
        }

        return $fieldErrors === [] ? $text : $text.' ['.implode('; ', $fieldErrors).']';
    }
}
