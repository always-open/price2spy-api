<?php

namespace AlwaysOpen\Price2SpyApi\Tests\Feature;

use AlwaysOpen\Price2SpyApi\Connect\ConnectTransport;
use AlwaysOpen\Price2SpyApi\Tests\BaseTest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class ConnectTransportTest extends BaseTest
{
    /** The inputs of the signature test values Price2Spy publishes in its integration guide. */
    private const VENDOR_BASE = 'https://api.example.com/api/v1';

    private const VENDOR_SECRET = 'my-client-secret';

    private const VENDOR_DATE = 1791878400;

    private const SECRET = 'test-client-secret-9f2c';

    /** @var list<Request> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake(syncWithCarbon: true);
        Carbon::setTestNow(Carbon::createFromTimestamp(self::VENDOR_DATE));
    }

    public function test_a_get_is_signed_with_the_vendors_published_test_value()
    {
        $this->fakeResponses(fn () => Http::response('{}', 200));

        (new ConnectTransport(self::VENDOR_BASE, 'my-client-id', self::VENDOR_SECRET, 30))
            ->get('products', ['page' => 1, 'size' => 20]);

        $this->assertCount(1, $this->sent);
        $this->assertSame('GET', $this->sent[0]->method());
        $this->assertSame(self::VENDOR_BASE.'/products?page=1&size=20', $this->sent[0]->url());
        $this->assertSame(['HmacSHA256 my-client-id:B/o+cDZ1wt7CE/u/Ub3WJu/UeWn7YRQOgmv9klR1FUI='], $this->sent[0]->header('Authorization'));
        $this->assertSame(['1791878400'], $this->sent[0]->header('X-P2S-Date'));
        $this->assertFalse($this->sent[0]->hasHeader('Content-Type'));
    }

    public function test_a_post_is_signed_with_the_vendors_published_test_value()
    {
        $this->fakeResponses(fn () => Http::response('{}', 201));

        (new ConnectTransport(self::VENDOR_BASE, 'my-client-id', self::VENDOR_SECRET, 30))
            ->send('POST', 'products', ['productName' => 'Blue kettle', 'sku' => 'KET-001'], retry: false);

        $this->assertCount(1, $this->sent);
        $this->assertSame('POST', $this->sent[0]->method());
        $this->assertSame('{"productName":"Blue kettle","sku":"KET-001"}', $this->sent[0]->body());
        $this->assertSame(['application/json'], $this->sent[0]->header('Content-Type'));
        $this->assertSame(['HmacSHA256 my-client-id:b5KtT1gYjSqlkwZlildOEzS4Tmocqci/Kb8ny8x2w5M='], $this->sent[0]->header('Authorization'));
    }

    public function test_a_boolean_query_value_is_sent_as_true_or_false()
    {
        $this->fakeResponses(fn () => Http::response('{}', 200));

        $this->transport()->get('products', ['active' => false, 'productId' => 7]);

        $this->assertSame('https://connect.test/api/v1/products?active=false&productId=7', $this->sent[0]->url());
    }

    public function test_a_retried_request_carries_a_later_date_and_a_different_signature()
    {
        $this->fakeResponses(
            fn () => throw new ConnectionException('Connection refused'),
            fn () => Http::response('{"ok":true}', 200),
        );

        $response = $this->transport()->get('products', ['page' => 1]);

        $this->assertTrue($response->json('ok'));
        $this->assertCount(2, $this->sent);
        $this->assertSame((string) self::VENDOR_DATE, $this->sent[0]->header('X-P2S-Date')[0]);
        $this->assertSame((string) (self::VENDOR_DATE + 2), $this->sent[1]->header('X-P2S-Date')[0]);
        $this->assertNotSame($this->sent[0]->header('Authorization')[0], $this->sent[1]->header('Authorization')[0]);
        Sleep::assertSleptTimes(1);
    }

    public function test_a_transport_failure_that_outlasts_the_retries_throws_code_zero_with_the_cause_chained()
    {
        $this->fakeResponses(fn () => throw new ConnectionException('Connection refused'));

        try {
            $this->transport()->get('products');
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }

        $this->assertCount(4, $this->sent);
        Sleep::assertSequence([
            Sleep::for(2)->seconds(),
            Sleep::for(2)->seconds(),
            Sleep::for(2)->seconds(),
        ]);
    }

    public function test_a_retried_send_stops_after_the_same_number_of_attempts()
    {
        $this->fakeResponses(fn () => throw new ConnectionException('Connection refused'));

        try {
            $this->transport()->send('PATCH', 'products', ['productId' => 1, 'active' => false], retry: true);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
        }

        $this->assertCount(4, $this->sent);
    }

    public function test_a_send_without_retry_is_attempted_once_on_a_transport_failure()
    {
        $this->fakeResponses(fn () => throw new ConnectionException('Connection refused'));

        try {
            $this->transport()->send('POST', 'products', ['productName' => 'Blue kettle'], retry: false);
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(0, $e->getCode());
            $this->assertInstanceOf(ConnectionException::class, $e->getPrevious());
        }

        $this->assertCount(1, $this->sent);
        Sleep::assertNeverSlept();
    }

    #[DataProvider('failureStatuses')]
    public function test_a_non_2xx_status_throws_its_status_and_error_details_and_is_attempted_once(int $status)
    {
        $this->fakeResponses(fn () => Http::response([
            'statusCode' => $status,
            'message' => 'The request could not be served',
            'errorId' => 'err-4471',
            'fieldErrors' => [
                ['field' => 'productName', 'message' => 'must not be blank'],
                ['field' => 'size', 'message' => 'must be at most 500'],
            ],
        ], $status));

        try {
            $this->transport()->get('products');
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame($status, $e->getCode());
            $this->assertStringContainsString('The request could not be served', $e->getMessage());
            $this->assertStringContainsString('err-4471', $e->getMessage());
            $this->assertStringContainsString('productName: must not be blank', $e->getMessage());
            $this->assertStringContainsString('size: must be at most 500', $e->getMessage());
        }

        $this->assertCount(1, $this->sent);
        Sleep::assertNeverSlept();
    }

    public static function failureStatuses(): array
    {
        return [
            '400' => [400],
            '401' => [401],
            '404' => [404],
            '429' => [429],
            '500' => [500],
        ];
    }

    public function test_a_failure_body_that_is_not_an_error_object_is_quoted()
    {
        $this->fakeResponses(fn () => Http::response('<html>Bad Gateway</html>', 502));

        try {
            $this->transport()->get('products');
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(502, $e->getCode());
            $this->assertStringContainsString('<html>Bad Gateway</html>', $e->getMessage());
        }
    }

    public function test_no_failure_message_holds_the_client_secret_or_a_signature()
    {
        $messages = [];

        foreach ([
            fn () => Http::response(['statusCode' => 401, 'message' => 'Signature mismatch'], 401),
            fn () => Http::response('not json', 500),
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
        ] as $answer) {
            $this->fakeResponses($answer);

            try {
                $this->transport()->send('PATCH', 'urls', ['urlId' => 1, 'active' => true], retry: true);
                $this->fail('Expected a RuntimeException.');
            } catch (RuntimeException $e) {
                $messages[] = $e->getMessage().' '.$e->getPrevious()?->getMessage();
            }
        }

        $this->assertCount(3, $messages);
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

    private function transport(): ConnectTransport
    {
        return new ConnectTransport('https://connect.test/api/v1', 'client-1', self::SECRET, 30);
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
