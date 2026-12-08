<?php

namespace AlwaysOpen\Price2SpyApi\Tests\Feature;

use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsPageResponse;
use AlwaysOpen\Price2SpyApi\Exceptions\MalformedResponseException;
use AlwaysOpen\Price2SpyApi\Price2SpyApiClient;
use AlwaysOpen\Price2SpyApi\Price2SpyConnectClient;
use AlwaysOpen\Price2SpyApi\Tests\BaseTest;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

class Price2SpyConnectClientTest extends BaseTest
{
    private const BASE = 'https://connect.test/api/v1';

    private const LEGACY_BASE = 'https://api.price2spy.com/rest/v1/';

    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
    }

    public function test_the_base_url_defaults_to_the_connect_api()
    {
        Http::fake(['*' => Http::response($this->envelope([], 0), 200)]);

        (new Price2SpyConnectClient('client-1', 'secret-1'))->getProductsPage(true, null, 1, 10);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://connect.price2spy.com/api/v1/products?active=true&page=1&size=10');
    }

    public function test_every_public_method_is_a_call_of_the_client_contract()
    {
        $methods = array_map(
            fn (ReflectionMethod $method) => $method->getName(),
            array_filter(
                (new ReflectionClass(Price2SpyConnectClient::class))->getMethods(ReflectionMethod::IS_PUBLIC),
                fn (ReflectionMethod $method) => ! $method->isConstructor(),
            ),
        );

        $this->assertNotEmpty($methods);
        $this->assertSame([], array_values(array_diff($methods, get_class_methods(Price2SpyClient::class))));
    }

    public function test_current_pricing_data_returns_the_products_of_every_page()
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['productId' => 1]], 3))
            ->push($this->envelope([['productId' => 2]], 3))
            ->push($this->envelope([['productId' => 3]], 3))]);

        $response = $this->client()->getCurrentPricingData(false, 77);

        $this->assertSame([1, 2, 3], array_map(fn ($product) => $product->productId, $response->products));
        $this->assertSentUrls([
            self::BASE.'/pricing-data/current-pricing-data?active=false&productId=77&page=1&size=50',
            self::BASE.'/pricing-data/current-pricing-data?active=false&productId=77&page=2&size=50',
            self::BASE.'/pricing-data/current-pricing-data?active=false&productId=77&page=3&size=50',
        ]);
    }

    public function test_urls_returns_the_urls_of_every_page()
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['urlId' => 11]], 3))
            ->push($this->envelope([['urlId' => 12]], 3))
            ->push($this->envelope([['urlId' => 13]], 3))]);

        $response = $this->client()->getUrls(77);

        $this->assertSame([11, 12, 13], array_map(fn ($url) => $url->urlId, $response->urls));
        $this->assertSentUrls([
            self::BASE.'/urls?productId=77&page=1&size=500',
            self::BASE.'/urls?productId=77&page=2&size=500',
            self::BASE.'/urls?productId=77&page=3&size=500',
        ]);
    }

    public function test_products_returns_the_products_of_every_page()
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['productId' => 1]], 3))
            ->push($this->envelope([['productId' => 2]], 3))
            ->push($this->envelope([['productId' => 3]], 3))]);

        $response = $this->client()->getProducts();

        $this->assertSame([1, 2, 3], array_map(fn ($product) => $product->productId, $response->products));
        $this->assertSentUrls([
            self::BASE.'/products?active=true&page=1&size=500',
            self::BASE.'/products?active=true&page=2&size=500',
            self::BASE.'/products?active=true&page=3&size=500',
        ]);
    }

    public function test_a_walked_read_stops_at_an_empty_page_when_the_total_is_never_reached()
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['urlId' => 11]], 5))
            ->push($this->envelope([], 5))]);

        $this->assertCount(1, $this->client()->getUrls(77)->urls);
        Http::assertSentCount(2);
    }

    #[DataProvider('walkedReads')]
    public function test_a_walked_read_throws_with_no_partial_list_when_its_second_page_fails(Closure $read)
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['productId' => 1, 'urlId' => 11]], 3))
            ->push(['statusCode' => 500, 'message' => 'Unexpected error', 'errorId' => 'err-1'], 500)
            ->push($this->envelope([['productId' => 3, 'urlId' => 13]], 3))]);

        $result = null;

        try {
            $result = $read($this->client());
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertSame(500, $e->getCode());
        }

        $this->assertNull($result);
        Http::assertSentCount(2);
    }

    #[DataProvider('walkedReads')]
    public function test_a_walked_read_throws_with_no_partial_list_when_the_total_changes_between_pages(Closure $read)
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->envelope([['productId' => 1, 'urlId' => 11]], 3))
            ->push($this->envelope([['productId' => 3, 'urlId' => 13]], 2))]);

        $result = null;

        try {
            $result = $read($this->client());
            $this->fail('Expected a RuntimeException.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('changed while it was read', $e->getMessage());
        }

        $this->assertNull($result);
        Http::assertSentCount(2);
    }

    public static function walkedReads(): array
    {
        return [
            'current pricing data' => [fn (Price2SpyConnectClient $client) => $client->getCurrentPricingData()],
            'urls' => [fn (Price2SpyConnectClient $client) => $client->getUrls(77)],
            'products' => [fn (Price2SpyConnectClient $client) => $client->getProducts()],
        ];
    }

    public function test_the_first_products_page_is_one_request_with_the_callers_page_and_size()
    {
        Http::fake(['*' => Http::response($this->envelope([['productId' => 1], ['productId' => 2]], 7), 200)]);

        $page = $this->client()->getProductsPage(true, null, 1, 2);

        $this->assertInstanceOf(GetProductsPageResponse::class, $page);
        $this->assertSame([1, 2], array_map(fn ($product) => $product->productId, $page->products));
        $this->assertSame(7, $page->total);
        $this->assertSentUrls([self::BASE.'/products?active=true&page=1&size=2']);
    }

    public function test_a_later_products_page_is_one_request_with_the_callers_page_and_size()
    {
        Http::fake(['*' => Http::response($this->envelope([['productId' => 7]], 7), 200)]);

        $page = $this->client()->getProductsPage(false, 7, 4, 2);

        $this->assertSame([7], array_map(fn ($product) => $product->productId, $page->products));
        $this->assertSame(7, $page->total);
        $this->assertSentUrls([self::BASE.'/products?active=false&productId=7&page=4&size=2']);
    }

    #[DataProvider('pagesBeforeTheFirst')]
    public function test_a_page_number_or_size_below_one_is_rejected_before_any_request(int $page, int $pageSize)
    {
        Http::fake();

        try {
            $this->client()->getProductsPage(true, null, $page, $pageSize);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function pagesBeforeTheFirst(): array
    {
        return [
            'page zero' => [0, 100],
            'page size zero' => [1, 0],
        ];
    }

    #[DataProvider('malformedLists')]
    public function test_a_malformed_list_answer_throws_the_malformed_response_exception(string $body, Closure $read)
    {
        Http::fake(['*' => Http::response($body, 200)]);

        $this->expectException(MalformedResponseException::class);

        $read($this->client());
    }

    public static function malformedLists(): array
    {
        $bodies = [
            'no items' => '{"page":1,"size":50,"total":0,"totalPages":0}',
            'a non-object item' => '{"items":[{"productId":1},"oops"],"page":1,"size":50,"total":2,"totalPages":1}',
            'items that is not a list' => '{"items":{"productId":1},"page":1,"size":50,"total":1,"totalPages":1}',
            'no total' => '{"items":[{"productId":1}],"page":1,"size":50}',
        ];

        $reads = [
            'current pricing data' => fn (Price2SpyConnectClient $client) => $client->getCurrentPricingData(),
            'products' => fn (Price2SpyConnectClient $client) => $client->getProducts(),
            'products page' => fn (Price2SpyConnectClient $client) => $client->getProductsPage(true, null, 1, 10),
            'urls' => fn (Price2SpyConnectClient $client) => $client->getUrls(77),
        ];

        $cases = [];

        foreach ($bodies as $shape => $body) {
            foreach ($reads as $name => $read) {
                $cases["{$name}: {$shape}"] = [$body, $read];
            }
        }

        return $cases;
    }

    public function test_products_carry_the_same_values_as_the_legacy_clients_products()
    {
        $this->fakeBothApis('get-products', 'get_products.json', 'products', 'connect/get_products.json');

        $legacy = (new Price2SpyApiClient)->getProducts();
        $connect = $this->client()->getProducts();

        $this->assertNotNull($connect->products[0]->nextChecked);
        $this->assertNotNull($connect->products[0]->lastChange);
        $this->assertNotNull($connect->products[0]->minPrice?->amount);
        $this->assertSame($this->comparable($legacy->toArray()), $this->comparable($connect->toArray()));
    }

    public function test_a_products_page_carries_the_same_values_as_the_legacy_clients_products()
    {
        $this->fakeBothApis('get-products', 'get_products.json', 'products', 'connect/get_products.json');

        $legacy = (new Price2SpyApiClient)->getProductsPage(true, null, 1, 500);
        $connect = $this->client()->getProductsPage(true, null, 1, 500);

        $this->assertSame($this->comparable($legacy->toArray()), $this->comparable($connect->toArray()));
    }

    public function test_urls_carry_the_same_values_as_the_legacy_clients_urls()
    {
        $this->fakeBothApis('get-urls', 'get_urls.json', 'urls', 'connect/get_urls.json');

        $legacy = (new Price2SpyApiClient)->getUrls(550487637);
        $connect = $this->client()->getUrls(550487637);

        $this->assertNotNull($connect->urls[0]->siteCountryISOCode);
        $this->assertNotNull($connect->urls[0]->lastMeasurement?->price?->amount);
        $this->assertSame($this->comparable($legacy->toArray()), $this->comparable($connect->toArray()));
    }

    public function test_current_pricing_data_carries_the_same_values_as_the_legacy_clients()
    {
        $this->fakeBothApis('get-current-pricing-data', 'current_pricing_data.json', 'pricing-data/current-pricing-data', 'connect/current_pricing_data.json');

        $legacy = (new Price2SpyApiClient)->getCurrentPricingData();
        $connect = $this->client()->getCurrentPricingData();

        $product = $connect->products[0];

        $this->assertNotNull($product->lastChecked);
        $this->assertNotNull($product->nextChecked);
        $this->assertNotNull($product->lastChange);
        $this->assertNotNull($product->urls[0]->siteCountryISOCode);
        $this->assertNotNull($product->urls[0]->lastMeasurement?->dateChecked);
        $this->assertNotNull($product->urls[1]->secondToLastMeasurement?->price?->amount);
        $this->assertSame($this->comparable($legacy->toArray()), $this->comparable($connect->toArray()));
    }

    public function test_a_timestamp_keeps_the_form_connect_reports()
    {
        Http::fake(['*' => Http::response($this->getFixtureJsonContent('connect/get_products.json'), 200)]);

        $this->assertSame('2026-04-01T04:42:11Z', $this->client()->getProducts()->products[0]->lastChecked);
    }

    private function client(): Price2SpyConnectClient
    {
        return new Price2SpyConnectClient('client-1', 'secret-1', self::BASE, 30);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function envelope(array $items, int $total): array
    {
        return ['items' => $items, 'page' => 1, 'size' => 1, 'total' => $total, 'totalPages' => $total];
    }

    private function fakeBothApis(string $legacyCall, string $legacyFixture, string $connectPath, string $connectFixture): void
    {
        Http::fake([
            self::LEGACY_BASE.$legacyCall => Http::response($this->getFixtureJsonContent($legacyFixture), 200),
            self::BASE.'/'.$connectPath.'*' => Http::response($this->getFixtureJsonContent($connectFixture), 200),
        ]);
    }

    /**
     * @param  list<string>  $urls
     */
    private function assertSentUrls(array $urls): void
    {
        $this->assertSame($urls, Http::recorded()->map(fn (array $pair) => $pair[0]->url())->all());
        $this->assertSame(['GET'], Http::recorded()->map(fn (array $pair) => $pair[0]->method())->unique()->values()->all());
    }

    /**
     * DTO values with every timestamp as its UTC instant, so a legacy value without an
     * offset and the Connect value with one compare as the moment they both name.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function comparable(array $values): array
    {
        array_walk_recursive($values, function (&$value) {
            if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}Z?$/', $value) === 1) {
                $value = Carbon::parse($value, 'UTC')->utc()->toIso8601String();
            }
        });

        return $values;
    }
}
