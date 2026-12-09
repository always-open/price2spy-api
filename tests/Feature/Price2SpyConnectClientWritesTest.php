<?php

namespace AlwaysOpen\Price2SpyApi\Tests\Feature;

use AlwaysOpen\Price2SpyApi\Connect\ConnectTransport;
use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;
use AlwaysOpen\Price2SpyApi\Exceptions\CreatedIdUnknownException;
use AlwaysOpen\Price2SpyApi\Price2SpyConnectClient;
use AlwaysOpen\Price2SpyApi\Tests\BaseTest;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class Price2SpyConnectClientWritesTest extends BaseTest
{
    private const BASE = 'https://connect.test/api/v1';

    private const SECRET = 'test-client-secret-9f2c';

    private const DATE = 1791878400;

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake(syncWithCarbon: true);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::DATE));
    }

    public function test_the_client_implements_the_client_contract()
    {
        $this->assertInstanceOf(Price2SpyClient::class, $this->client());
    }

    public function test_a_create_is_signed_with_the_vendors_published_test_value()
    {
        $this->fakeResponses(fn () => Http::response(['productId' => 501], 201));

        (new Price2SpyConnectClient('my-client-id', 'my-client-secret', 'https://api.example.com/api/v1', 30))
            ->insertProduct(new InsertProductRequest(productName: 'Blue kettle', sku: 'KET-001'));

        $this->assertCount(1, $this->sent);
        $this->assertSame('{"productName":"Blue kettle","sku":"KET-001"}', $this->sent[0]->body());
        $this->assertSame(['HmacSHA256 my-client-id:b5KtT1gYjSqlkwZlildOEzS4Tmocqci/Kb8ny8x2w5M='], $this->sent[0]->header('Authorization'));
    }

    public function test_insert_product_posts_the_set_fields_and_returns_the_created_products_id()
    {
        $this->fakeResponses(fn () => Http::response(['productId' => 501, 'productName' => 'Blue kettle', 'active' => false], 201));

        $id = $this->client()->insertProduct(new InsertProductRequest(productName: 'Blue kettle', active: false, targetPrice: 19.5));

        $this->assertSame(501, $id);
        $this->assertSentOnce('POST', self::BASE.'/products', '{"productName":"Blue kettle","active":false,"targetPrice":19.5}');
    }

    public function test_insert_url_posts_the_set_fields_and_returns_the_created_urls_id()
    {
        $this->fakeResponses(fn () => Http::response(['urlId' => 9001, 'productId' => 501, 'url' => 'https://shop.example/kettle'], 201));

        $id = $this->client()->insertUrl(new InsertUrlRequest(productId: 501, url: 'https://shop.example/kettle', showInReports: true));

        $this->assertSame(9001, $id);
        $this->assertSentOnce('POST', self::BASE.'/urls', json_encode(['productId' => 501, 'url' => 'https://shop.example/kettle', 'showInReports' => true]));
    }

    public function test_update_product_patches_exactly_the_set_fields()
    {
        $this->fakeResponses(fn () => Http::response(['productId' => 501, 'active' => false], 200));

        $this->client()->updateProduct(new UpdateProductRequest(productId: 501, active: false, sku: ''));

        $this->assertSentOnce('PATCH', self::BASE.'/products', '{"productId":501,"active":false,"sku":""}');
    }

    public function test_update_product_without_an_active_state_is_rejected_before_any_request()
    {
        Http::fake();

        try {
            $this->client()->updateProduct(new UpdateProductRequest(productId: 501, targetPrice: 10.0));
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('active', $e->getMessage());
            Http::assertNothingSent();
        }
    }

    public function test_update_url_without_an_active_state_is_sent()
    {
        $this->fakeResponses(fn () => Http::response(['urlId' => 9001], 200));

        $this->client()->updateUrl(new UpdateUrlRequest(urlId: 9001, showInReports: false));

        $this->assertSentOnce('PATCH', self::BASE.'/urls', '{"urlId":9001,"showInReports":false}');
    }

    public function test_update_url_patches_exactly_the_set_fields()
    {
        $this->fakeResponses(fn () => Http::response(['urlId' => 9001, 'active' => true], 200));

        $this->client()->updateUrl(new UpdateUrlRequest(urlId: 9001, active: true, counterFailed: 0));

        $this->assertSentOnce('PATCH', self::BASE.'/urls', '{"urlId":9001,"active":true,"counterFailed":0}');
    }

    #[DataProvider('writeCalls')]
    public function test_no_write_sends_a_null_value(Closure $write)
    {
        $this->fakeResponses(fn () => Http::response(['productId' => 501, 'urlId' => 9001], 200));

        $write($this->client());

        $this->assertCount(1, $this->sent);
        $body = json_decode($this->sent[0]->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertNotEmpty($body);
        $this->assertNotContains(null, $body);
        $this->assertStringNotContainsString('null', $this->sent[0]->body());
    }

    #[DataProvider('writes')]
    public function test_a_write_is_signed_over_the_exact_bytes_it_sends(Closure $write, string $method, string $path)
    {
        $this->fakeResponses(fn () => Http::response(['productId' => 501, 'urlId' => 9001], 200));

        $write($this->client());

        $this->assertCount(1, $this->sent);
        $this->assertSame($method, $this->sent[0]->method());
        $this->assertSame(['application/json'], $this->sent[0]->header('Content-Type'));
        $this->assertSame([(string) self::DATE], $this->sent[0]->header('X-P2S-Date'));
        $this->assertNotSame('', $this->sent[0]->body());

        $signed = implode("\n", [$method, 'connect.test', 'application/json', "/api/v1/{$path}", self::DATE, $this->sent[0]->body()]);

        $this->assertSame(
            ['HmacSHA256 client-1:'.base64_encode(hash_hmac('sha256', $signed, self::SECRET, true))],
            $this->sent[0]->header('Authorization'),
        );
    }

    #[DataProvider('creates')]
    public function test_a_create_is_sent_once_when_its_first_attempt_fails(Closure $create)
    {
        $this->fakeResponses(
            fn () => throw new ConnectionException('Connection reset'),
            fn () => Http::response(['productId' => 501, 'urlId' => 9001], 201),
        );

        try {
            $create($this->client());
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }

        $this->assertCount(1, $this->sent);
        Sleep::assertNeverSlept();
    }

    #[DataProvider('updates')]
    public function test_an_update_is_sent_again_after_a_transport_failure(Closure $update)
    {
        $this->fakeResponses(
            fn () => throw new ConnectionException('Connection reset'),
            fn () => Http::response(['productId' => 501, 'urlId' => 9001], 200),
        );

        $update($this->client());

        $this->assertCount(2, $this->sent);
        $this->assertSame($this->sent[0]->body(), $this->sent[1]->body());
    }

    #[DataProvider('updates')]
    public function test_an_update_whose_transport_keeps_failing_throws_code_zero_with_the_cause_chained(Closure $update)
    {
        $this->fakeResponses(fn () => throw new ConnectionException('Connection reset'));

        try {
            $update($this->client());
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }

        $this->assertCount(1 + ConnectTransport::RETRIES, $this->sent);
    }

    #[DataProvider('createsWithoutAnId')]
    public function test_a_create_answered_2xx_without_a_positive_id_throws_the_created_id_unknown_exception(Closure $create, string $body)
    {
        $this->fakeResponses(fn () => Http::response($body, 201, ['Content-Type' => 'application/json']));

        try {
            $create($this->client());
            $this->fail('Expected a CreatedIdUnknownException.');
        } catch (CreatedIdUnknownException $e) {
            $this->assertSame(201, $e->getCode());
        }

        $this->assertCount(1, $this->sent);
    }

    #[DataProvider('writesByStatus')]
    public function test_a_non_2xx_answer_to_a_write_throws_its_status_and_error_details(Closure $write, int $status)
    {
        $this->fakeResponses(fn () => Http::response([
            'statusCode' => $status,
            'message' => 'The request could not be served',
            'errorId' => 'err-4471',
            'fieldErrors' => [['field' => 'productName', 'message' => 'must not be blank']],
        ], $status));

        try {
            $write($this->client());
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(CreatedIdUnknownException::class, $e);
            $this->assertSame($status, $e->getCode());
            $this->assertStringContainsString('The request could not be served', $e->getMessage());
            $this->assertStringContainsString('err-4471', $e->getMessage());
            $this->assertStringContainsString('productName: must not be blank', $e->getMessage());
        }

        $this->assertCount(1, $this->sent);
    }

    #[DataProvider('writeCalls')]
    public function test_no_failure_message_of_a_write_holds_the_client_secret_or_a_signature(Closure $write)
    {
        $messages = [];

        foreach ([
            fn () => Http::response(['statusCode' => 401, 'message' => 'Signature mismatch'], 401),
            fn () => Http::response('not json', 500),
            fn () => Http::response('{}', 201),
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ] as $answer) {
            $this->fakeResponses($answer);

            try {
                $write($this->client());
            } catch (RuntimeException $e) {
                $messages[] = $e->getMessage().' '.$e->getPrevious()?->getMessage();
            }
        }

        $this->assertGreaterThanOrEqual(3, count($messages));
        $this->assertNotEmpty($this->sent);

        foreach ($messages as $message) {
            $this->assertStringNotContainsString(self::SECRET, $message);

            foreach ($this->sent as $request) {
                $signature = explode(':', $request->header('Authorization')[0], 2)[1];

                $this->assertNotSame('', $signature);
                $this->assertStringNotContainsString($signature, $message);
            }
        }
    }

    /**
     * @return array<string, array{0: Closure, 1: string, 2: string}>
     */
    public static function writes(): array
    {
        return [
            'insertProduct' => [
                fn (Price2SpyConnectClient $client) => $client->insertProduct(new InsertProductRequest(productName: 'Blue kettle', sku: 'KET-001')),
                'POST',
                'products',
            ],
            'insertUrl' => [
                fn (Price2SpyConnectClient $client) => $client->insertUrl(new InsertUrlRequest(productId: 501, url: 'https://shop.example/kettle?colour=blue')),
                'POST',
                'urls',
            ],
            'updateProduct' => [
                fn (Price2SpyConnectClient $client) => $client->updateProduct(new UpdateProductRequest(productId: 501, productName: 'Théière bleue', active: true)),
                'PATCH',
                'products',
            ],
            'updateUrl' => [
                fn (Price2SpyConnectClient $client) => $client->updateUrl(new UpdateUrlRequest(urlId: 9001, showInReports: false)),
                'PATCH',
                'urls',
            ],
        ];
    }

    /**
     * @return array<string, array{0: Closure}>
     */
    public static function writeCalls(): array
    {
        return array_map(fn (array $write) => [$write[0]], self::writes());
    }

    /**
     * @return array<string, array{0: Closure}>
     */
    public static function creates(): array
    {
        return array_intersect_key(self::writeCalls(), ['insertProduct' => true, 'insertUrl' => true]);
    }

    /**
     * @return array<string, array{0: Closure}>
     */
    public static function updates(): array
    {
        return array_intersect_key(self::writeCalls(), ['updateProduct' => true, 'updateUrl' => true]);
    }

    /**
     * @return array<string, array{0: Closure, 1: string}>
     */
    public static function createsWithoutAnId(): array
    {
        $cases = [];

        foreach (self::creates() as $name => [$create]) {
            $key = $name === 'insertProduct' ? 'productId' : 'urlId';

            foreach ([
                'an empty object' => '{}',
                'a zero id' => "{\"{$key}\":0}",
                'a negative id' => "{\"{$key}\":-4}",
                'a string id' => "{\"{$key}\":\"501\"}",
                'a null id' => "{\"{$key}\":null}",
                'a bare integer' => '501',
                'the other record\'s id' => $name === 'insertProduct' ? '{"urlId":9001}' : '{"productId":501}',
                'a body that is not JSON' => 'Created',
                'an empty body' => '',
            ] as $case => $body) {
                $cases["{$name} answered {$case}"] = [$create, $body];
            }
        }

        return $cases;
    }

    /**
     * @return array<string, array{0: Closure, 1: int}>
     */
    public static function writesByStatus(): array
    {
        $cases = [];

        foreach (self::writes() as $name => [$write]) {
            foreach ([400, 401, 404, 429, 500] as $status) {
                $cases["{$name} answered {$status}"] = [$write, $status];
            }
        }

        return $cases;
    }

    private function client(): Price2SpyConnectClient
    {
        return new Price2SpyConnectClient('client-1', self::SECRET, self::BASE, 30);
    }

    private function assertSentOnce(string $method, string $url, string $body): void
    {
        $this->assertCount(1, $this->sent);
        $this->assertSame($method, $this->sent[0]->method());
        $this->assertSame($url, $this->sent[0]->url());
        $this->assertSame($body, $this->sent[0]->body());
    }

    /**
     * Answer each request with the next of $answers, repeating the last one, and record
     * every request sent, a failed one included.
     */
    private function fakeResponses(callable ...$answers): void
    {
        $this->refreshApplication();
        Http::preventStrayRequests();

        $next = 0;

        Http::fake(function (Request $request) use ($answers, &$next) {
            $this->sent[] = $request;

            return $answers[min($next++, count($answers) - 1)]();
        });
    }
}
