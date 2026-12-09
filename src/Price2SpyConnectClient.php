<?php

namespace AlwaysOpen\Price2SpyApi;

use AlwaysOpen\Price2SpyApi\Connect\ConnectTransport;
use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;
use AlwaysOpen\Price2SpyApi\DTOs\CurrentPricingDataResponse;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsPageResponse;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsResponse;
use AlwaysOpen\Price2SpyApi\DTOs\GetUrlsResponse;
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;
use AlwaysOpen\Price2SpyApi\Exceptions\CreatedIdUnknownException;
use AlwaysOpen\Price2SpyApi\Exceptions\MalformedResponseException;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

/**
 * The Price2Spy client contract, answered by the Price2Spy Connect API
 * (https://connect.price2spy.com/api/v1) with HMAC-signed requests.
 *
 * The reads return the same DTO types as Price2SpyApiClient, with the Connect field names
 * mapped onto the DTO property names. Timestamps keep the form Connect reports them in: UTC
 * instants such as 2026-12-03T17:24:36Z. The writes take the same request DTOs and send
 * only their non-null fields.
 *
 * Price2Spy issues one Client ID and Client Secret per account, so construct one client
 * per account.
 */
class Price2SpyConnectClient implements Price2SpyClient
{
    public const DEFAULT_BASE_URL = 'https://connect.price2spy.com/api/v1';

    private const DEFAULT_TIMEOUT = 300;

    /** The largest page the current pricing data read accepts. */
    private const PRICING_PAGE_SIZE = 50;

    /** The largest page the products read and the URLs read accept. */
    private const LIST_PAGE_SIZE = 500;

    private const PRODUCT_FIELDS = [
        'nextCheck' => 'nextChecked',
        'lastChanged' => 'lastChange',
    ];

    private const PRICING_PRODUCT_FIELDS = [
        'dateLastMeasurement' => 'lastChecked',
        'nextCheck' => 'nextChecked',
        'dateLastChange' => 'lastChange',
    ];

    private const PRICING_URL_FIELDS = [
        'currentMeasurement' => 'lastMeasurement',
        'previousMeasurement' => 'secondToLastMeasurement',
        'siteCountryIsoCode' => 'siteCountryISOCode',
    ];

    private readonly ConnectTransport $transport;

    public function __construct(
        string $clientId,
        #[SensitiveParameter] string $clientSecret,
        ?string $baseUrl = null,
        ?int $timeout = null,
    ) {
        $this->transport = new ConnectTransport(
            $baseUrl ?? self::DEFAULT_BASE_URL,
            $clientId,
            $clientSecret,
            $timeout ?? self::DEFAULT_TIMEOUT,
        );
    }

    /**
     * Every product matching the filters, with its URLs and each URL's latest measurements.
     * Reads every page; a page that cannot be read fails the whole read, and so does a list
     * whose total changes while its pages are read.
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws MalformedResponseException when a 2xx body is not a pricing response
     */
    public function getCurrentPricingData(bool $active = true, ?int $p2sProductId = null): CurrentPricingDataResponse
    {
        $products = $this->everyPage(
            'pricing-data/current-pricing-data',
            $this->productFilters($active, $p2sProductId),
            self::PRICING_PAGE_SIZE,
            'pricing',
        );

        return CurrentPricingDataResponse::from([
            'products' => array_map(fn (array $product) => $this->pricingProduct($product), $products),
        ]);
    }

    /**
     * Every product matching the filters. Reads every page, one request after another
     * with no wait between them; a page that cannot be read fails the whole read, and so
     * does a list whose total changes while its pages are read. To pace the requests, read
     * with getProductsPage().
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws MalformedResponseException when a 2xx body is not a products response
     */
    public function getProducts(bool $active = true, ?int $p2sProductId = null): GetProductsResponse
    {
        $products = $this->everyPage(
            'products',
            $this->productFilters($active, $p2sProductId),
            self::LIST_PAGE_SIZE,
            'products',
        );

        return GetProductsResponse::from([
            'products' => array_map(fn (array $product) => $this->renamed($product, self::PRODUCT_FIELDS), $products),
        ]);
    }

    /**
     * One page of the products matching the filters, with the total of the whole result.
     * Each call makes one request. Price2Spy accepts a page size of at most 500.
     *
     * @param  int  $page  the page number, from 1
     * @param  int  $pageSize  the most products to ask for, at least 1
     *
     * @throws InvalidArgumentException when $page or $pageSize is below 1
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws MalformedResponseException when a 2xx body is not a products response
     */
    public function getProductsPage(bool $active, ?int $p2sProductId, int $page, int $pageSize): GetProductsPageResponse
    {
        if ($page < 1 || $pageSize < 1) {
            throw new InvalidArgumentException("The page number and page size start at 1; got page {$page} and page size {$pageSize}.");
        }

        [$products, $total] = $this->page('products', $this->productFilters($active, $p2sProductId), $page, $pageSize, 'products');

        return GetProductsPageResponse::from([
            'products' => array_map(fn (array $product) => $this->renamed($product, self::PRODUCT_FIELDS), $products),
            'total' => $total,
        ]);
    }

    /**
     * The URLs of the product with Price2Spy product id $id, each with its check health
     * and latest measurements. Reads every page; a page that cannot be read fails the
     * whole read, and so does a list whose total changes while its pages are read.
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws MalformedResponseException when a 2xx body is not a urls response
     */
    public function getUrls(int $id): GetUrlsResponse
    {
        return GetUrlsResponse::from([
            'urls' => $this->everyPage('urls', ['productId' => $id], self::LIST_PAGE_SIZE, 'urls'),
        ]);
    }

    /**
     * Create a product and return its new Price2Spy product id. Only the request's
     * non-null fields are sent. Never retried: a create is not idempotent, so replaying
     * it after a lost response could create a duplicate.
     *
     * A transport failure (code 0) leaves the outcome unknown: the product may have been
     * created, so look it up with getProducts() before creating it again.
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws CreatedIdUnknownException when a 2xx body carries no positive `productId`;
     *                                   the product was created, so do not retry
     */
    public function insertProduct(InsertProductRequest $request): int
    {
        return $this->newId($this->transport->send('POST', 'products', $request->toArray(), retry: false), 'productId', 'product');
    }

    /**
     * Update one product's settings. Only the request's non-null fields are sent; Price2Spy
     * leaves the rest unchanged, and rejects a request that sets nothing beside the product
     * id with a 400. Nothing is read from the 2xx body.
     *
     * The request must set `active`. The vendor's OpenAPI document marks it required on
     * this endpoint, and what Connect does with an update that leaves it out is not
     * established: it could read the missing value as false and switch the product off
     * with a 200. Such a request is rejected here and nothing is sent.
     *
     * A transport failure is retried, since sending the same values again changes nothing
     * more. One that outlasts the retries (code 0) leaves the outcome unknown, so re-read
     * the product with getProducts() before treating the update as not applied.
     *
     * @throws InvalidArgumentException when the request does not set `active`
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     */
    public function updateProduct(UpdateProductRequest $request): void
    {
        if ($request->active === null) {
            throw new InvalidArgumentException(
                "A Price2Spy Connect product update must set active; product {$request->productId} was not updated. Send the product's current active state with the fields to change."
            );
        }

        $this->transport->send('PATCH', 'products', $request->toArray(), retry: true);
    }

    /**
     * Add a URL to a product and return its new Price2Spy URL id. Only the request's
     * non-null fields are sent. Never retried, for the same reason as insertProduct(); after
     * a transport failure (code 0), look the URL up with getUrls() before adding it again.
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     * @throws CreatedIdUnknownException when a 2xx body carries no positive `urlId`; the
     *                                   URL was created, so do not retry
     */
    public function insertUrl(InsertUrlRequest $request): int
    {
        return $this->newId($this->transport->send('POST', 'urls', $request->toArray(), retry: false), 'urlId', 'url');
    }

    /**
     * Update one URL's settings. Only the request's non-null fields are sent; Price2Spy
     * leaves the rest unchanged, and rejects a request that sets nothing beside the URL id
     * with a 400. Nothing is read from the 2xx body. Retried on a transport failure, as
     * updateProduct() is.
     *
     * @throws RuntimeException on a non-2xx response (the HTTP status is the code) or a
     *                          transport failure (code 0, the cause chained as previous)
     */
    public function updateUrl(UpdateUrlRequest $request): void
    {
        $this->transport->send('PATCH', 'urls', $request->toArray(), retry: true);
    }

    /**
     * The id of the record a create answered with: a positive integer under $key. The
     * vendor's OpenAPI document (https://connect.price2spy.com/api/v1/v3/api-docs) declares
     * that POST /products and POST /urls answer the created object, whose id is under
     * `productId` or `urlId`, as in the GET /products and GET /urls items.
     *
     * @throws CreatedIdUnknownException
     */
    private function newId(Response $response, string $key, string $kind): int
    {
        $record = $response->json();
        $id = is_array($record) ? ($record[$key] ?? null) : null;

        if (is_int($id) && $id > 0) {
            return $id;
        }

        throw new CreatedIdUnknownException(
            "Price2Spy Connect did not return a new id for the created {$kind}; the {$kind} was created, so do not retry: ".mb_strimwidth($response->body(), 0, 500, '...'),
            $response->status(),
        );
    }

    /**
     * @return array<string, bool|int>
     */
    private function productFilters(bool $active, ?int $p2sProductId): array
    {
        return $p2sProductId === null
            ? ['active' => $active]
            : ['active' => $active, 'productId' => $p2sProductId];
    }

    /**
     * The items of every page of a list, read from page 1 until the items read number the
     * total or a page comes back empty.
     *
     * Connect pages by offset, so a record added or removed while the pages are read shifts
     * the later pages: a record would be skipped or read twice. A total that differs from
     * the first page's shows the list moved, and the read fails rather than return a list
     * with a record missing.
     *
     * @param  array<string, bool|int>  $filters
     * @return list<array<string, mixed>>
     *
     * @throws RuntimeException on a failed page, or when the total changes between pages
     * @throws MalformedResponseException
     */
    private function everyPage(string $path, array $filters, int $pageSize, string $kind): array
    {
        $all = [];
        $page = 1;
        $firstTotal = null;

        do {
            [$items, $total] = $this->page($path, $filters, $page++, $pageSize, $kind);
            $firstTotal ??= $total;

            if ($total !== $firstTotal) {
                throw new RuntimeException(
                    "The Price2Spy Connect {$kind} list changed while it was read: its total went from {$firstTotal} to {$total}. Read it again."
                );
            }

            $all = [...$all, ...$items];
        } while ($items !== [] && count($all) < $total);

        return $all;
    }

    /**
     * The items of one page of a list and the total of the whole list. Only a body with a
     * list of objects under `items` and an integer `total` is a $kind response.
     *
     * @param  array<string, bool|int>  $filters
     * @return array{0: list<array<string, mixed>>, 1: int}
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    private function page(string $path, array $filters, int $page, int $pageSize, string $kind): array
    {
        $response = $this->transport->get($path, [...$filters, 'page' => $page, 'size' => $pageSize]);

        $items = $response->json('items');
        $total = $response->json('total');

        if ($this->isListOfObjects($items) && is_int($total)) {
            return [$items, $total];
        }

        throw $this->malformed($response, $kind);
    }

    /**
     * A product of the current pricing data read, with its fields and its URLs' fields
     * under the DTO property names.
     *
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private function pricingProduct(array $product): array
    {
        $product = $this->renamed($product, self::PRICING_PRODUCT_FIELDS);

        $product['urls'] = array_map(
            fn ($url) => is_array($url) ? $this->renamed($url, self::PRICING_URL_FIELDS) : $url,
            is_array($product['urls'] ?? null) ? $product['urls'] : [],
        );

        return $product;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $names  the Connect field name => the DTO property name
     * @return array<string, mixed>
     */
    private function renamed(array $item, array $names): array
    {
        foreach ($names as $from => $to) {
            if (array_key_exists($from, $item)) {
                $item[$to] = $item[$from];
                unset($item[$from]);
            }
        }

        return $item;
    }

    private function isListOfObjects(mixed $items): bool
    {
        return is_array($items)
            && array_is_list($items)
            && array_filter($items, fn ($item) => ! is_array($item) || ($item !== [] && array_is_list($item))) === [];
    }

    private function malformed(Response $response, string $kind): MalformedResponseException
    {
        return new MalformedResponseException(
            "Price2Spy Connect returned a malformed {$kind} response: ".mb_strimwidth($response->body(), 0, 500, '...'),
            $response->status(),
        );
    }
}
