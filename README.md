# price2spy-api

A Laravel client for the [Price2Spy](https://www.price2spy.com/) REST API. It reads your product
catalogue, current pricing data, and competitor URLs, creates products and URLs, and updates
their settings. Responses hydrate into typed
[laravel-data](https://spatie.be/docs/laravel-data) objects.

Price2Spy publishes the API's request and response schemas in its
[Swagger UI](https://api.price2spy.com/rest/swagger-ui.html), with the raw Swagger 2.0 document at
`https://api.price2spy.com/rest/v2/api-docs`.

## Requirements

- PHP 8.3 (8.3.1 or later), 8.4 (8.4.1 or later), or 8.5
- Laravel 10, 11, or 12

## Installation

```bash
composer require always-open/price2spy-api
```

Laravel discovers the package automatically. The service provider registers
`Price2SpyApiClient` as a singleton, and the `Price2SpyApi` facade alias points to it.

## Configuration

Set your API key in `.env`:

```dotenv
PRICE2SPY_API_KEY=your-api-key
```

| Variable | Default | Purpose |
|---|---|---|
| `PRICE2SPY_API_KEY` | none | Your Price2Spy API key, sent as HTTP Basic auth |
| `PRICE2SPY_API_BASE_URL` | `https://api.price2spy.com/rest/v1/` | API base URL |
| `PRICE2SPY_API_TIMEOUT` | `300` | Per-request timeout, in seconds |

To customize the config file, publish it to `config/price2spy-api.php`:

```bash
php artisan vendor:publish --provider="AlwaysOpen\Price2SpyApi\Price2SpyApiServiceProvider" --tag=config
```

## Usage

Call the API through the facade:

```php
use AlwaysOpen\Price2SpyApi\Price2SpyApiFacade;

$products = Price2SpyApiFacade::getProducts()->products;
```

Or inject the client, or build one yourself when you need a different key or timeout. Any
argument you leave out falls back to the config:

```php
use AlwaysOpen\Price2SpyApi\Price2SpyApiClient;

$client = new Price2SpyApiClient(apiKey: 'another-key', timeout: 60);
```

## Client contract

`Price2SpyApiClient` implements `AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient`, an
interface that declares the methods below. The service provider binds the interface to
the same client instance as `Price2SpyApiClient`, so the container can inject it.
[`Price2SpyConnectClient`](#connect-client) implements the interface too; the container doesn't
bind it, so construct it yourself. To keep your code independent of the client class, type
against the interface:

```php
use AlwaysOpen\Price2SpyApi\Contracts\Price2SpyClient;

function catalogueSize(Price2SpyClient $client): int
{
    return count($client->getProducts()->products ?? []);
}
```

`getProducts()`, `getCurrentPricingData()`, and `getUrls()` return the whole result, whichever
client answers. To read the catalogue one request at a time, for example to pace each request
against a rate limit, use [`getProductsPage()`](#getproductspage).

The interface's `getUrls()` takes a Price2Spy product ID only: `getUrls(int $id)`. PHP checks
an argument against the client class, and `Price2SpyApiClient::getUrls()` also accepts a
string, so a string passed through the interface still reaches the API. When you move a call
to the interface, cast the ID to `int`.

## Methods

| Method | Endpoint | Returns |
|---|---|---|
| [`getProducts()`](#getproducts) | `POST /get-products` | `GetProductsResponse` |
| [`getProductsPage()`](#getproductspage) | `POST /get-products` | `GetProductsPageResponse` |
| [`getCurrentPricingData()`](#getcurrentpricingdata) | `POST /get-current-pricing-data` | `CurrentPricingDataResponse` |
| [`updateProduct()`](#updateproduct) | `POST /update-product` | nothing |
| [`insertProduct()`](#insertproduct) | `POST /insert-product` | the new product ID (`int`) |
| [`getUrls()`](#geturls) | `POST /get-urls` | `GetUrlsResponse` |
| [`insertUrl()`](#inserturl) | `POST /insert-url` | the new URL ID (`int`) |
| [`updateUrl()`](#updateurl) | `POST /update-url` | nothing |

### getProducts()

```php
getProducts(bool $active = true, ?int $p2sProductId = null): GetProductsResponse
```

Returns your product catalogue: each product's settings, without its competitor URLs.

- `$active`: sent as Price2Spy's `active` filter. The default, `true`, returns active
  products.
- `$p2sProductId`: when set, returns only the product with this Price2Spy product ID.

```php
// Every active product.
$products = Price2SpyApiFacade::getProducts()->products;

// One product, by its Price2Spy ID.
$product = Price2SpyApiFacade::getProducts(p2sProductId: 550487637)->products[0] ?? null;
```

`products` is a list of `Product` objects, and it's empty when nothing matches.

### getProductsPage()

```php
getProductsPage(bool $active, ?int $p2sProductId, int $page, int $pageSize): GetProductsPageResponse
```

Returns one page of your product catalogue and the `total` number of products in the whole
result. Each call makes one request. Every argument is required, so you can't read a single
page by accident where you meant the whole catalogue.

- `$active` and `$p2sProductId`: the same filters as `getProducts()`.
- `$page`: the page number, from 1.
- `$pageSize`: the most products to ask for, at least 1.

This API does not page. `Price2SpyApiClient` answers page 1 with every matching product, which
can be more than `$pageSize`, and every later page with an empty list. Each response's `total`
is the count of the whole result when that request ran, so it can differ between requests.

Write the loop so it works with a client that pages too: read from page 1, and stop when the
products read number the `total` or a page comes back empty. With `Price2SpyApiClient`, that
loop makes one request.

```php
$products = [];
$page = 1;

do {
    $response = $client->getProductsPage(active: true, p2sProductId: null, page: $page++, pageSize: 500);
    $products = [...$products, ...$response->products];
} while ($response->products !== [] && count($products) < $response->total);
```

A `$page` or `$pageSize` below 1 throws an `InvalidArgumentException` before any request.

### getCurrentPricingData()

```php
getCurrentPricingData(bool $active = true, ?int $p2sProductId = null): CurrentPricingDataResponse
```

Returns products with their competitor URLs. Each URL carries its two most recent price
checks. The parameters work the same as `getProducts()`.

```php
$response = Price2SpyApiFacade::getCurrentPricingData(p2sProductId: 550487637);

foreach ($response->products as $product) {
    foreach ($product->urls as $url) {
        $price = $url->lastMeasurement?->price;

        echo "{$url->siteHumanName}: {$price?->amount} {$price?->currency}\n";
    }
}
```

### updateProduct()

```php
updateProduct(UpdateProductRequest $request): void
```

Updates one product's settings. Only the fields you set are sent; Price2Spy leaves every
other field unchanged. To clear a field, pass an empty string or `0`.

```php
use AlwaysOpen\Price2SpyApi\DTOs\UpdateProductRequest;

// Stop checking a product.
Price2SpyApiFacade::updateProduct(new UpdateProductRequest(productId: 550487637, active: false));

// Check it every 12 hours, and clear its SKU.
Price2SpyApiFacade::updateProduct(new UpdateProductRequest(
    productId: 550487637,
    checkFrequencyType: 'HOURS',
    checkFrequencyInterval: 12,
    sku: '',
));
```

`productId` is required. The optional fields are `active`, `sku`, `internalId`, `productName`,
`brandName`, `categoryName`, `supplierName`, `checkFrequencyType` (`'DAYS'` or `'HOURS'`),
`checkFrequencyInterval`, `targetPrice`, `costPrice`, `comment1`, `comment2`, `customField1`
through `customField10`, and `metadata1Name` through `metadata3Name`.

### insertProduct()

```php
insertProduct(InsertProductRequest $request): int
```

Creates a product and returns its new Price2Spy product ID. Only the fields you set are sent.

```php
use AlwaysOpen\Price2SpyApi\DTOs\InsertProductRequest;

$productId = Price2SpyApiFacade::insertProduct(new InsertProductRequest(
    productName: 'SYSTANE COMPLETE Lubricant Eye Drops 10ml',
    sku: 'SYS-10',
    brandName: 'Systane',
));
```

`productName` is required. The optional fields are the same as `updateProduct()`'s, without
`productId`.

### getUrls()

```php
getUrls(int|string $id, string $idMode = 'ID', string $searchMode = 'EQUAL'): GetUrlsResponse
```

Returns competitor URLs with their check health: whether each is active, how many checks in a
row failed, the last error, and the last two price checks.

- `$id`: the value to search for.
- `$idMode`: which identifier `$id` is matched against: `'ID'`, `'SKU'`, `'INTERNAL_ID'`,
  `'NAME'`, or `'ANY'`.
- `$searchMode`: `'EQUAL'` for an exact match, or `'LIKE'` for a partial one.

```php
$urls = Price2SpyApiFacade::getUrls('SYS-10', idMode: 'SKU')->urls;

foreach ($urls as $url) {
    if ($url->counterFailed > 0) {
        echo "{$url->url}: {$url->lastError}\n";
    }
}
```

`urls` is a list of `ProductUrl` objects, and it's empty when nothing matches.

### insertUrl()

```php
insertUrl(InsertUrlRequest $request): int
```

Adds a competitor URL to a product and returns its new Price2Spy URL ID. Only the fields you
set are sent.

```php
use AlwaysOpen\Price2SpyApi\DTOs\InsertUrlRequest;

$urlId = Price2SpyApiFacade::insertUrl(new InsertUrlRequest(
    productId: $productId,
    url: 'https://www.example.com/p/systane-complete',
));
```

`productId` and `url` are required. The optional fields are `active`, `showInReports`, and
`note1` through `note3`.

### updateUrl()

```php
updateUrl(UpdateUrlRequest $request): void
```

Updates one URL's settings. Only the fields you set are sent; Price2Spy leaves every other
field unchanged.

```php
use AlwaysOpen\Price2SpyApi\DTOs\UpdateUrlRequest;

// Stop checking a URL, and reset its failure count.
Price2SpyApiFacade::updateUrl(new UpdateUrlRequest(urlId: $urlId, active: false, counterFailed: 0));
```

`urlId` is required. The optional fields are `url`, `active`, `showInReports`,
`counterFailed`, and `note1` through `note3`.

## Response objects

All response objects live in `AlwaysOpen\Price2SpyApi\DTOs`. Every property is nullable,
because Price2Spy omits fields that have no value.

- `GetProductsResponse` and `CurrentPricingDataResponse` each have a `products` list of
  `Product` objects.
- `Product` holds a product's settings: `productId`, `productName`, `active`, `sku`,
  `internalId`, `brandName`, `categoryName`, `targetPrice`, `costPrice`, `minPrice`,
  `maxPrice`, `checkFrequencyType`, `checkFrequencyInterval`, `lastChecked`, `nextChecked`,
  `customField1` through `customField3`, and more. On `getCurrentPricingData()`, `urls`
  holds the product's `ProductUrl` objects.
- `GetUrlsResponse` has a `urls` list of `ProductUrl` objects.
- `ProductUrl` is one competitor URL: `urlId`, `url`, `siteHumanName`, `siteCountryISOCode`,
  `active`, `showInReports`, `counterFailed`, `lastChecked`, `lastError`, `lastMeasurement`,
  and `secondToLastMeasurement`.
- `Measurement` is one price check: `dateChecked`, `price`, `available`, `stockStatus`, and
  `isOnPromotion`.
- `Price` is an `amount` and its `currency`.

Dates are the strings Price2Spy returns.

## Connect client

`Price2SpyConnectClient` implements the [client contract](#client-contract) against the
Price2Spy Connect API (`https://connect.price2spy.com/api/v1`), which signs each request with
HMAC-SHA256 in place of the API key. The vendor's OpenAPI document is served at
`https://connect.price2spy.com/api/v1/v3/api-docs`. Price2Spy issues one Client ID and one
Client Secret per account, so construct one client per account:

```php
use AlwaysOpen\Price2SpyApi\Price2SpyConnectClient;

$client = new Price2SpyConnectClient(
    clientId: 'your-client-id',
    clientSecret: 'your-client-secret',
    timeout: 60,
);

$products = $client->getProducts()->products;
```

The client isn't bound in the container and reads no configuration. `baseUrl` defaults to the
Connect API, and `timeout` defaults to 300 seconds.

| Method | Endpoint | Returns |
|---|---|---|
| `getProducts()` | `GET /products`, every page | `GetProductsResponse` |
| `getProductsPage()` | `GET /products`, one page | `GetProductsPageResponse` |
| `getCurrentPricingData()` | `GET /pricing-data/current-pricing-data`, every page | `CurrentPricingDataResponse` |
| `getUrls()` | `GET /urls`, every page | `GetUrlsResponse` |
| `insertProduct()` | `POST /products` | The new product ID |
| `updateProduct()` | `PATCH /products` | Nothing |
| `insertUrl()` | `POST /urls` | The new URL ID |
| `updateUrl()` | `PATCH /urls` | Nothing |

The methods take the same arguments as the client contract declares. The reads return the same
response objects, with the Connect field names mapped onto the same properties. The writes send
only the non-null fields of the request, so a field is never sent as `null`.

It differs from `Price2SpyApiClient` in these ways:

- **Paging:** Connect pages every list. `getProducts()`, `getCurrentPricingData()`, and
  `getUrls()` read every page, one request after another with no wait, and return the whole
  result. When a page can't be read, the read throws and returns nothing. Connect pages by
  offset, so a product added or removed during a read shifts the later pages. When the total
  changes between pages, the read throws a `RuntimeException` and returns nothing; read again.
  To pace the catalogue read against the rate limit, call `getProductsPage()` once per page;
  Connect accepts a page size of at most 500.
- **Dates:** Connect reports dates as UTC instants, such as `2026-12-03T17:24:36Z`. The client
  returns them as reported.
- **Missing fields:** Connect leaves a field with no value out of the response, so its property
  is `null`. A record that was never modified has no `modifiedById`, where `Price2SpyApiClient`
  returns `0`.
- **Errors:** a non-2xx response throws a `RuntimeException` whose code is the HTTP status and
  whose message carries the error's message, its error ID, and its field errors. A list
  response without an `items` list of objects and an integer `total` throws a
  `MalformedResponseException`.
- **Created IDs:** Connect answers a create with the created record. `insertProduct()` returns
  its `productId`, and `insertUrl()` returns its `urlId`. A 2xx response without a positive ID
  throws a `CreatedIdUnknownException`: the item was created, so don't create it again.
- **Updates that set nothing:** Connect answers `400` to an update that carries only the ID. Set
  at least one field.
- **Partial updates:** an update changes only the fields you set, as it does with
  `Price2SpyApiClient`. The Connect OpenAPI document marks `productName` and `active` as
  required on `PATCH /products`, and `url` as required on `PATCH /urls`, but the Connect API
  doesn't enforce all of that. It answers `200` to a product update that sends the ID and
  `active` without `productName`, and to a URL update that sends the ID and `active` without
  `url`. After each of those updates, the product and its URLs read back unchanged. The client
  sends the request as given and fills nothing in.
- **`active` on a product update:** `updateProduct()` throws an `InvalidArgumentException` and
  sends nothing when the request doesn't set `active`. What Connect does with a product update
  that leaves `active` out isn't established, and reading the missing value as `false` would
  switch the product off with a `200`. Send the product's current `active` state with the
  fields you change. `updateUrl()` has no such rule: the OpenAPI document doesn't mark `active`
  as required on `PATCH /urls`.
- **Retries:** a read or an update that hits a transport failure is sent again up to 3 times,
  2 seconds apart, so it's attempted up to 4 times in total. Each attempt is signed again with
  the current time. With the default 300-second timeout, a request that times out on every
  attempt takes about 20 minutes to throw; pass a shorter `timeout` to fail sooner. A create is
  sent once, because a repeated create could add a duplicate. A non-2xx response isn't retried,
  a `429` included.

The Client Secret and the request signature never appear in an exception message.

## Errors and retries

Every method throws a `RuntimeException` for these failures:

| Failure | Exception | Code |
|---|---|---|
| Non-2xx response | `RuntimeException`, with the response body in its message | The HTTP status |
| Transport failure, such as a timeout or a refused connection | `RuntimeException`, with the `ConnectionException` as its previous exception | `0` |
| 2xx response whose body isn't the expected list, from a read method | `MalformedResponseException` | The HTTP status |
| 2xx response whose body isn't a positive integer ID, from `insertProduct()` or `insertUrl()` | `CreatedIdUnknownException`, a `MalformedResponseException` | The HTTP status |

`MalformedResponseException` extends `RuntimeException`, so catching `RuntimeException`
catches all of them.

`CreatedIdUnknownException` isn't a failed create. Price2Spy answered 2xx, so the product or
URL exists; only its new ID is missing. Don't retry the create, or you'll end up with a
duplicate. Catch it before any `RuntimeException` handler that retries, and look the item up
as described below to learn its ID.

The shape check covers the list, not each field's type. When a product in a 2xx response has a
field of an unexpected type, hydration fails and laravel-data's exception reaches you
unchanged.

With `Price2SpyApiClient`, a request that hits a transport failure is attempted up to 3 times
in total, 2 seconds apart, before the exception is thrown; `Price2SpyConnectClient` attempts it
up to 4 times, as [Connect client](#connect-client) describes. `insertProduct()` and `insertUrl()` are the exception: they're
attempted once, because a create that timed out may have been applied, and repeating it could
create a duplicate. A non-2xx response isn't retried.

For `updateProduct()`, code `0` means the outcome is unknown, not that the update was skipped:
a request that timed out may still have been applied. Before you treat it as a failure,
re-read the product with `getProducts(p2sProductId: ...)`. Retrying is safe, because every
field sets an absolute value. The same holds for `updateUrl()`; re-read the URL with
`getUrls()`.

For `insertProduct()` and `insertUrl()`, code `0` also leaves the outcome unknown. Before you
create the item again, look for it, or you may end up with a duplicate:

- **`insertProduct()`:** `getProducts()` filters only by `active` and `p2sProductId`, and you
  don't have the new product's ID, so read the catalog and match on a field you sent, such as
  `sku` or `internalId`. Read with `active: false` too if you created the product inactive.
  A new product has no URLs yet, so `getUrls()` can't find it.
- **`insertUrl()`:** call `getCurrentPricingData(p2sProductId: $productId)` and look for your
  `url` in the product's `urls`. Each match carries its `urlId`.

## Testing

```bash
composer test
```

## License

MIT
