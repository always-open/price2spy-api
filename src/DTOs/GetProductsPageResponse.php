<?php

namespace AlwaysOpen\Price2SpyApi\DTOs;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class GetProductsPageResponse extends Data
{
    /**
     * @param  array<int, Product>  $products  the products of this page
     * @param  int  $total  the number of products in the whole result, across every page, when this request ran
     */
    public function __construct(
        #[DataCollectionOf(Product::class)]
        public readonly array $products,
        public readonly int $total,
    ) {}
}
