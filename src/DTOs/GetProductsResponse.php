<?php

namespace AlwaysOpen\Price2SpyApi\DTOs;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

class GetProductsResponse extends Data
{
    /**
     * The number of products in the whole result, of which $products is one page.
     */
    public readonly int $total;

    /**
     * @param  ?int  $total  defaults to the number of $products, for a response that holds the whole result
     */
    public function __construct(
        #[DataCollectionOf(Product::class)]
        public readonly ?array $products,
        ?int $total = null,
    ) {
        $this->total = $total ?? count($products ?? []);
    }
}
