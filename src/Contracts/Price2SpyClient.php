<?php

namespace AlwaysOpen\Price2SpyApi\Contracts;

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
use InvalidArgumentException;
use RuntimeException;

/**
 * The calls every Price2Spy client answers: the seven Price2Spy calls, and a paged form of
 * the products read. Type against this contract to stay independent of which Price2Spy API
 * a client talks to.
 *
 * Every call throws a RuntimeException on a non-2xx response or a transport failure, and
 * every read throws a MalformedResponseException when a 2xx body is not the response it
 * expects.
 */
interface Price2SpyClient
{
    /**
     * Every product matching the filters, with its URLs and each URL's latest measurements.
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getCurrentPricingData(bool $active = true, ?int $p2sProductId = null): CurrentPricingDataResponse;

    /**
     * Every product matching the filters. A client whose API pages reads every page before
     * it returns, so the result is always the whole one.
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getProducts(bool $active = true, ?int $p2sProductId = null): GetProductsResponse;

    /**
     * One page of the products matching the filters, with the total of the whole result.
     * Each call makes one request, so a caller that paces its requests can pace each page.
     *
     * The total is the count of the whole result when this request ran, so it can differ
     * between requests. Read pages from 1, and stop when the products read number at least
     * the latest total or a page comes back empty. A loop that stops on the total alone may
     * never end. A client whose API does not page answers page 1 with the whole result,
     * which can hold more than $pageSize products, and every later page with none.
     *
     * @param  int  $page  the page number, from 1
     * @param  int  $pageSize  the most products to ask for, at least 1
     *
     * @throws InvalidArgumentException when $page or $pageSize is below 1
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getProductsPage(bool $active, ?int $p2sProductId, int $page, int $pageSize): GetProductsPageResponse;

    /**
     * The URLs of the product with Price2Spy product id $id, each with its check health
     * and latest measurements.
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getUrls(int $id): GetUrlsResponse;

    /**
     * Create a product and return its new Price2Spy product id.
     *
     * @throws RuntimeException
     * @throws CreatedIdUnknownException when the product was created but its id is unknown;
     *                                   do not retry
     */
    public function insertProduct(InsertProductRequest $request): int;

    /**
     * Update one product's settings. Only the request's non-null fields change.
     *
     * Set `active` on every request, to the product's current state when it is not the
     * field being changed: Price2SpyConnectClient rejects a request without it.
     *
     * @throws InvalidArgumentException from Price2SpyConnectClient when the request does
     *                                  not set `active`
     * @throws RuntimeException
     */
    public function updateProduct(UpdateProductRequest $request): void;

    /**
     * Add a URL to a product and return its new Price2Spy URL id.
     *
     * @throws RuntimeException
     * @throws CreatedIdUnknownException when the URL was created but its id is unknown;
     *                                   do not retry
     */
    public function insertUrl(InsertUrlRequest $request): int;

    /**
     * Update one URL's settings. Only the request's non-null fields change.
     *
     * @throws RuntimeException
     */
    public function updateUrl(UpdateUrlRequest $request): void;
}
