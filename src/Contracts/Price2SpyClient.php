<?php

namespace AlwaysOpen\Price2SpyApi\Contracts;

use AlwaysOpen\Price2SpyApi\DTOs\CurrentPricingDataResponse;
use AlwaysOpen\Price2SpyApi\DTOs\GetProductsResponse;
use AlwaysOpen\Price2SpyApi\DTOs\GetUrlsResponse;
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;
use AlwaysOpen\Price2SpyApi\Exceptions\CreatedIdUnknownException;
use AlwaysOpen\Price2SpyApi\Exceptions\MalformedResponseException;
use RuntimeException;

/**
 * The calls every Price2Spy client answers. Type against this contract to stay independent
 * of which Price2Spy API a client talks to.
 *
 * Every call throws a RuntimeException on a non-2xx response or a transport failure, and
 * every read throws a MalformedResponseException when a 2xx body is not the response it
 * expects.
 */
interface Price2SpyClient
{
    /**
     * The products with their URLs and each URL's latest measurements.
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getCurrentPricingData(bool $active = true, ?int $p2sProductId = null): CurrentPricingDataResponse;

    /**
     * One page of the products, with the total of the whole result. A client whose API
     * does not page answers every page with the whole result.
     *
     * @param  int  $page  the page number, from 1
     *
     * @throws RuntimeException
     * @throws MalformedResponseException
     */
    public function getProducts(
        bool $active = true,
        ?int $p2sProductId = null,
        int $page = 1,
        int $pageSize = 100,
    ): GetProductsResponse;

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
