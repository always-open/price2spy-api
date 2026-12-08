<?php

namespace AlwaysOpen\Price2SpyApi\Tests\Feature;

use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsPageResponse;
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;
use AlwaysOpen\Price2SpyApi\Price2SpyApiClient;
use AlwaysOpen\Price2SpyApi\Tests\BaseTest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

class Price2SpyClientContractTest extends BaseTest
{
    private const BASE = 'https://api.price2spy.com/rest/v1/';

    public function test_the_contract_declares_the_seven_calls_and_the_paged_products_read()
    {
        $methods = get_class_methods(Price2SpyClient::class);
        sort($methods);

        $this->assertSame([
            'getCurrentPricingData',
            'getProducts',
            'getProductsPage',
            'getUrls',
            'insertProduct',
            'insertUrl',
            'updateProduct',
            'updateUrl',
        ], $methods);
    }

    public function test_the_legacy_client_implements_the_contract()
    {
        $this->assertInstanceOf(Price2SpyClient::class, new Price2SpyApiClient);
    }

    public function test_the_container_resolves_the_contract_to_the_bound_client()
    {
        $this->assertSame($this->app->make(Price2SpyApiClient::class), $this->app->make(Price2SpyClient::class));
    }

    public function test_the_contract_url_read_takes_a_product_id_and_nothing_else()
    {
        $this->assertSame(
            ['id' => 'int'],
            $this->parameterTypes(Price2SpyClient::class, 'getUrls'),
        );
    }

    public function test_the_contract_products_read_takes_the_filters_and_no_paging()
    {
        $this->assertSame(
            ['active' => 'bool', 'p2sProductId' => '?int'],
            $this->parameterTypes(Price2SpyClient::class, 'getProducts'),
        );
    }

    public function test_the_contract_paged_products_read_requires_every_argument()
    {
        $parameters = (new ReflectionMethod(Price2SpyClient::class, 'getProductsPage'))->getParameters();

        $this->assertSame(
            ['active' => 'bool', 'p2sProductId' => '?int', 'page' => 'int', 'pageSize' => 'int'],
            $this->parameterTypes(Price2SpyClient::class, 'getProductsPage'),
        );
        $this->assertSame([], array_filter($parameters, fn (ReflectionParameter $parameter) => $parameter->isOptional()));
    }

    public function test_the_first_products_page_holds_the_whole_result_and_its_total()
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $page = $this->contract()->getProductsPage(true, null, 1, 1);

        $this->assertInstanceOf(GetProductsPageResponse::class, $page);
        $this->assertCount(2, $page->products);
        $this->assertSame(550487637, $page->products[0]->productId);
        $this->assertSame(2, $page->total);
        $this->assertSentBody('get-products', '{"active":true}');
    }

    public function test_a_later_products_page_is_empty_and_keeps_the_total()
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $page = $this->contract()->getProductsPage(false, 550487637, 2, 1);

        $this->assertSame([], $page->products);
        $this->assertSame(2, $page->total);
        $this->assertSentBody('get-products', '{"active":false,"productId":550487637}');
    }

    public function test_paging_until_the_total_is_read_reads_each_product_once_in_one_request()
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $ids = [];
        $page = 1;

        do {
            $response = $this->contract()->getProductsPage(true, null, $page++, 1);
            $ids = [...$ids, ...array_map(fn ($product) => $product->productId, $response->products)];
        } while ($response->products !== [] && count($ids) < $response->total);

        $this->assertCount(2, $ids);
        $this->assertSame($ids, array_unique($ids));
        Http::assertSentCount(1);
    }

    #[DataProvider('pagesBeforeTheFirst')]
    public function test_a_page_number_or_size_below_one_is_rejected_before_any_request(int $page, int $pageSize)
    {
        Http::fake();

        try {
            $this->contract()->getProductsPage(true, null, $page, $pageSize);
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

    public function test_the_products_read_returns_the_whole_result_through_the_contract()
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $this->assertCount(2, $this->contract()->getProducts()->products);
        $this->assertSentBody('get-products', '{"active":true}');
    }

    public function test_get_current_pricing_data_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([
            self::BASE.'get-current-pricing-data' => Http::response($this->getFixtureJsonContent('current_pricing_data.json'), 200),
        ]);

        $this->contract()->getCurrentPricingData(false, 550487637);

        $this->assertSentBody('get-current-pricing-data', '{"active":false,"productId":550487637}');
    }

    public function test_get_products_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $this->contract()->getProducts(false, 550487637);

        $this->assertSentBody('get-products', '{"active":false,"productId":550487637}');
    }

    public function test_get_urls_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([
            self::BASE.'get-urls' => Http::response($this->getFixtureJsonContent('get_urls.json'), 200),
        ]);

        $this->contract()->getUrls(550487637);

        $this->assertSentBody('get-urls', '{"id":"550487637","idMode":"ID","searchMode":"EQUAL"}');
    }

    public function test_insert_product_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([self::BASE.'insert-product' => Http::response('551000123', 201)]);

        $this->contract()->insertProduct(new InsertProductRequest(productName: 'Eye Drops 10ml', active: false));

        $this->assertSentBody('insert-product', '{"productName":"Eye Drops 10ml","active":false}');
    }

    public function test_update_product_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([self::BASE.'update-product' => Http::response('{}', 200)]);

        $this->contract()->updateProduct(new UpdateProductRequest(productId: 550487637, active: false));

        $this->assertSentBody('update-product', '{"productId":550487637,"active":false}');
    }

    public function test_insert_url_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([self::BASE.'insert-url' => Http::response('900003', 201)]);

        $this->contract()->insertUrl(new InsertUrlRequest(productId: 550487637, url: 'https://example.com/p/300'));

        $this->assertSentBody('insert-url', '{"productId":550487637,"url":"https:\/\/example.com\/p\/300"}');
    }

    public function test_update_url_sends_the_legacy_payload_through_the_contract()
    {
        Http::fake([self::BASE.'update-url' => Http::response('{}', 200)]);

        $this->contract()->updateUrl(new UpdateUrlRequest(urlId: 900002, active: false));

        $this->assertSentBody('update-url', '{"urlId":900002,"active":false}');
    }

    private function contract(): Price2SpyClient
    {
        return new Price2SpyApiClient;
    }

    private function assertSentBody(string $endpoint, string $body): void
    {
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request->url() === self::BASE.$endpoint
            && $request->body() === $body);
    }

    /**
     * @param  class-string  $class
     * @return array<string, string>
     */
    private function parameterTypes(string $class, string $method): array
    {
        $types = [];

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $types[$parameter->getName()] = $this->typeOf($parameter);
        }

        return $types;
    }

    private function typeOf(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();

        $this->assertInstanceOf(ReflectionNamedType::class, $type);

        return ($type->allowsNull() ? '?' : '').$type->getName();
    }
}
