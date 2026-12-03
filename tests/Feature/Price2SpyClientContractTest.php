<?php

namespace AlwaysOpen\Price2SpyApi\Tests\Feature;

use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsResponse;
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;
use AlwaysOpen\Price2SpyApi\Price2SpyApiClient;
use AlwaysOpen\Price2SpyApi\Tests\BaseTest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

class Price2SpyClientContractTest extends BaseTest
{
    private const BASE = 'https://api.price2spy.com/rest/v1/';

    public function test_the_contract_declares_exactly_the_seven_calls()
    {
        $methods = get_class_methods(Price2SpyClient::class);
        sort($methods);

        $this->assertSame([
            'getCurrentPricingData',
            'getProducts',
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

    public function test_the_contract_url_read_takes_a_product_id_and_nothing_else()
    {
        $this->assertSame(
            ['id' => 'int'],
            $this->parameterTypes(Price2SpyClient::class, 'getUrls'),
        );
    }

    public function test_the_contract_products_read_takes_a_page_number_and_a_page_size()
    {
        $this->assertSame(
            ['active' => 'bool', 'p2sProductId' => '?int', 'page' => 'int', 'pageSize' => 'int'],
            $this->parameterTypes(Price2SpyClient::class, 'getProducts'),
        );
    }

    #[DataProvider('pageRequests')]
    public function test_the_legacy_products_read_answers_any_page_with_the_whole_result(int $page, int $pageSize)
    {
        Http::fake([
            self::BASE.'get-products' => Http::response($this->getFixtureJsonContent('get_products.json'), 200),
        ]);

        $response = $this->contract()->getProducts(page: $page, pageSize: $pageSize);

        $this->assertCount(2, $response->products);
        $this->assertSame(2, $response->total);
        $this->assertSentBody('get-products', '{"active":true}');
    }

    public static function pageRequests(): array
    {
        return [
            'first page' => [1, 1],
            'later page' => [3, 1],
        ];
    }

    public function test_a_products_response_built_without_a_total_counts_its_products()
    {
        $this->assertSame(2, (new GetProductsResponse([[], []]))->total);
        $this->assertSame(0, (new GetProductsResponse(null))->total);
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
