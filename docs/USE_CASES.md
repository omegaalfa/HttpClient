# Omegaalfa HttpClient use cases

English | [Português (Brasil)](USE_CASES.pt-BR.md)

This guide shows how to solve common tasks with `AsyncHttpClient`. It
complements the [README reference and examples](../README.md) with more
complete workflows: querying an API, handling errors, fetching pages, limiting
concurrency, downloading files, following events, and testing without a network.

## Before you begin

Install the library and load the Composer autoloader:

```sh
composer require omegaalfa/http-client
```

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';
```

The first example is a complete file. The remaining examples are snippets to
use after the autoloader: assume that `$client` was created as in the first
example and that `$api` was configured in section 2. The `use` statements show
the relevant imports; when copying several snippets into the same file, gather
the imports at the beginning, immediately after `require`.

## Which method should I use?

| What you need to do | Recommended method |
|---|---|
| Make a request and receive the entire body | `get()`, `post()`, or another HTTP method + `await()` |
| Wait for multiple requests and preserve their keys | `awaitAll()` |
| Continue even if some requests fail | `awaitSettled()` |
| Use the first available result | `awaitAny()` or `race()` |
| Limit how many requests are active at the same time | `Semaphore` + Tasks |
| Process a large body incrementally | `streamGet()` and `readChunk()` |
| Read an SSE event response | `streamSseGet()` or `streamSsePost()` |
| Test your code without opening a connection | `MockTransport` |

`AsyncHttpClient` performs cooperative I/O with Fibers using the
`omegaalfa/async-loop` package. It does not run CPU-bound PHP code in parallel.
When a Task waits for the network or a timer, the shared Loop can advance another Task.

## 1. Query an API and handle the result

HTTP methods return a `Task`. Use `await()` to receive the response. An HTTP
response such as 404 or 500 **is not an exception on its own**; check the status
with `successful()` or `failed()`.

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\ConnectionException;
use Omegaalfa\HttpClient\Http\Exceptions\TimeoutException;
use function Omegaalfa\HttpClient\Http\await;

$client = new AsyncHttpClient();

try {
    $response = await($client->get(
        'https://jsonplaceholder.typicode.com/todos/1'
    ));

    if ($response->failed()) {
        fprintf(STDERR, "A API respondeu HTTP %d\n", $response->status());
        exit(1);
    }

    $todo = $response->json();
    echo $todo['title'] . PHP_EOL;
} catch (TimeoutException|ConnectionException $error) {
    fprintf(STDERR, "Não foi possível obter a resposta: %s\n", $error->getMessage());
    exit(1);
}
```

`Response::json()` decodes JSON and throws `JsonException` if the body is not
valid JSON. Use `text()` for text or `body()` to obtain the body bytes.

## 2. Create a reusable client for your API

Use a base URL and common options to avoid repeating the address, authentication,
and headers in every call. Fluent options return a new client; the original
client's configuration is unchanged.

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$token = getenv('API_TOKEN');
if ($token === false || $token === '') {
    throw new RuntimeException('Defina a variável de ambiente API_TOKEN.');
}

$api = (new AsyncHttpClient())
    ->withBaseUrl('https://api.example.com/v1/')
    ->withBearerToken($token)
    ->withUserAgent('MinhaAplicacao/1.0')
    ->withHeader('Accept', 'application/json')
    ->withKeepAlive(true)
    ->connectTimeout(2.0)
    ->readTimeout(5.0)
    ->totalTimeout(8.0);

// Como a URL não começa com “/”, ela é resolvida abaixo de /v1/.
$response = await($api->get('customers/42'));
```

Store tokens in environment variables or a secrets manager. Do not put them in
source code, error messages, or logs.

## 3. Send JSON, a form, or a file

An array passed as the body is serialized as JSON by default:

```php
$response = await($api->post('orders', body: [
    'customer_id' => 42,
    'items' => [
        ['sku' => 'BOOK-1', 'quantity' => 2],
    ],
]));

if ($response->successful()) {
    echo 'Pedido criado: ' . $response->json()['id'] . PHP_EOL;
}
```

To send `application/x-www-form-urlencoded`, set the `Content-Type`:

```php
$tokenResponse = await($api->post(
    'oauth/token',
    body: ['grant_type' => 'client_credentials', 'scope' => 'orders:read'],
    headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
));
```

For multipart, use `MultipartBuilder`. The file is copied in chunks to a
temporary buffer and does not need to be loaded entirely into a PHP string:

```php
use Omegaalfa\HttpClient\Http\MultipartBuilder;

$form = MultipartBuilder::make()
    ->field('description', 'Relatório mensal')
    ->file('document', __DIR__ . '/report.pdf', 'report.pdf', 'application/pdf');

$response = await($api->post('reports', multipart: $form));
```

## 4. Fetch multiple pieces of information together

Start all Tasks before awaiting them. This lets the requests advance
concurrently instead of waiting for them one at a time.

```php
use function Omegaalfa\HttpClient\Http\awaitAll;

$responses = awaitAll([
    'profile' => $api->get('customers/42'),
    'orders' => $api->get('customers/42/orders'),
    'recommendations' => $api->get('customers/42/recommendations'),
]);

$dashboard = [
    'profile' => $responses['profile']->json(),
    'orders' => $responses['orders']->json(),
    'recommendations' => $responses['recommendations']->json(),
];
```

`awaitAll()` preserves the input keys and order. If a Task fails, it waits for
the others to observe all results and propagates the first exception in key
order. The other Tasks are not canceled automatically.

## 5. Gather results when some calls may fail

Use `awaitSettled()` when you want to examine each result without interrupting
the group at the first exception. HTTP 4xx/5xx errors arrive as normal responses;
the `rejected` state represents failures such as timeouts or connection failures.

```php
use function Omegaalfa\HttpClient\Http\awaitSettled;

$results = awaitSettled([
    'customer' => $api->get('customers/42'),
    'orders' => $api->get('customers/42/orders'),
    'alerts' => $api->get('customers/42/alerts'),
]);

foreach ($results as $name => $result) {
    if ($result['state'] === 'rejected') {
        error_log($name . ' falhou: ' . $result['reason']->getMessage());
        continue;
    }

    $response = $result['value'];
    if ($response->failed()) {
        error_log($name . ' respondeu HTTP ' . $response->status());
        continue;
    }

    echo $name . ' carregado' . PHP_EOL;
}
```

To work only with the first completed response, see `awaitAny()` and `race()`
in the README. These functions also do not automatically cancel the remaining
requests.

## 6. Iterate through a collection's pages

Pagination is naturally sequential when the current page tells you which page
comes next. The `query` argument builds the URL parameters:

```php
$allItems = [];
$page = 1;

do {
    $response = await($api->get('products', [
        'page' => $page,
        'per_page' => 100,
    ]));

    if ($response->failed()) {
        throw new RuntimeException('A API respondeu HTTP ' . $response->status());
    }

    $payload = $response->json();
    array_push($allItems, ...$payload['items']);
    $page = $payload['next_page'] ?? null;
} while ($page !== null);

echo count($allItems) . ' produtos carregados' . PHP_EOL;
```

If the API provides a list of independent page URLs, you can create a Task for
each URL and gather them with `awaitAll()`. For many pages, use the concurrency
limit from the next section.

## 7. Limit the number of simultaneous requests

Sending thousands of Tasks at once can put pressure on the API or consume many
file descriptors. `Semaphore` limits how many operations enter the concurrent
section. In this example, at most six HTTP calls are active at a time:

```php
use Omegaalfa\Loop\Semaphore;
use function Omegaalfa\HttpClient\Http\awaitAll;
use function Omegaalfa\Loop\async;

$limit = new Semaphore(6);
$urls = [
    'https://api.example.com/items/1',
    'https://api.example.com/items/2',
    'https://api.example.com/items/3',
    // ...mais URLs
];

$tasks = [];
foreach ($urls as $url) {
    $tasks[] = async(static function () use ($limit, $api, $url) {
        return $limit->withPermit(static function () use ($api, $url) {
            return $api->get($url)->await();
        });
    });
}

$responses = awaitAll($tasks);
```

The internal `finally` in `Semaphore` releases the slot even if the operation
throws an exception. A failed Task still causes `awaitAll()` to propagate the
failure; use `awaitSettled()` if you need to collect failures individually.

## 8. Download a large file without keeping everything in memory

`get()` materializes the entire body as a string. For large files, use
`streamGet()` and write each chunk directly to the file:

```php
$stream = await($api->streamGet('https://downloads.example.com/archive.zip'));
if ($stream->status() < 200 || $stream->status() >= 300) {
    $status = $stream->status();
    $stream->close();
    throw new RuntimeException('Download falhou com HTTP ' . $status);
}

$destination = fopen(__DIR__ . '/archive.zip', 'wb');
if ($destination === false) {
    $stream->close();
    throw new RuntimeException('Não foi possível criar o arquivo de destino.');
}

try {
    while (($chunk = $stream->readChunk(64 * 1024)) !== null) {
        $offset = 0;
        while ($offset < strlen($chunk)) {
            $written = fwrite($destination, substr($chunk, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Falha ao gravar o arquivo baixado.');
            }
            $offset += $written;
        }
    }
} finally {
    fclose($destination);
    $stream->close();
}
```

Stop reading or close the stream if you decide to abandon the download.
`consume()` is simpler, but joins all chunks into a string and therefore uses
memory proportional to the body size.

## 9. Consume an SSE event API

SSE keeps a connection open and delivers messages over time. Use
`streamSseGet()` or `streamSsePost()` and process events as they arrive:

```php
$events = await($api->streamSseGet('https://api.example.com/events'));

try {
    foreach ($events as $event) {
        echo '[' . ($event->event() ?? 'message') . '] ';
        echo $event->data() . PHP_EOL;

        if ($event->done()) {
            break;
        }
    }
} finally {
    $events->close();
}
```

For APIs that end with `data: [DONE]`, explicitly require the marker:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;

$events = await($api->streamSsePost(
    'https://api.example.com/generate',
    body: ['prompt' => 'Explique Fibers em uma frase.'],
    requireDone: true,
    completionDetector: AsyncHttpClient::doneMarkerCompletionDetector(),
));
```

Without `requireDone: true`, a normal connection close ends the stream without
requiring a special event. If you exit a `foreach` before the end, the stream
is closed.

## 10. Configure timeouts and retries

Timeouts are expressed in seconds. `totalTimeout` limits the total duration of
the operation, including connection, reading, redirects, and attempts.
`withRetries(n)` sets additional attempts; for example, `withRetries(2)` can
make up to three attempts in total.

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Exceptions\HttpException;
use function Omegaalfa\HttpClient\Http\await;

$resilientClient = (new AsyncHttpClient())
    ->connectTimeout(2.0)
    ->readTimeout(4.0)
    ->writeTimeout(4.0)
    ->totalTimeout(9.0)
    ->withRetries(2)
    ->withRetryDelay(200)
    ->withExponentialBackoff();

try {
    $response = await($resilientClient->get('https://api.example.com/status'));
    if ($response->failed()) {
        throw new RuntimeException('Resposta HTTP ' . $response->status());
    }
} catch (HttpException $error) {
    // Inclui ConnectionException e TimeoutException.
    error_log($error->getMessage());
}
```

The client automatically retries GET, HEAD, OPTIONS, PUT, and DELETE after
connection failures, timeouts, or 5xx responses. POST and PATCH are not retried
automatically, to avoid duplicating operations that may cause side effects on
the server. If a POST is safe to retry, implement an idempotency key according
to your API's contract.

## 11. Maintain cookies between calls

A client maintains a `CookieJar` to receive cookies and send them on subsequent
calls that match the domain, path, and HTTPS requirements. You can also add a
cookie manually:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$sessionClient = (new AsyncHttpClient())
    ->withBaseUrl('https://shop.example.com')
    ->withCookie('locale', 'pt-BR', 'shop.example.com');

$firstPage = await($sessionClient->get('/login'));
$accountPage = await($sessionClient->get('/account'));
```

Clients derived through fluent options receive independent cookie storage.
For a shared session, reuse the same client instance.

## 12. Test your code without accessing the network

Inject `MockTransport` into the client. The response queue makes the test
predictable and lets you inspect the generated request:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use function Omegaalfa\HttpClient\Http\await;

$transport = new MockTransport([
    new Response(
        201,
        new Headers(['Content-Type' => 'application/json']),
        '{"id":123,"state":"created"}'
    ),
]);
$client = new AsyncHttpClient(transport: $transport);

$response = await($client->post(
    'https://api.example.com/orders',
    body: ['sku' => 'BOOK-1']
));

assert($response->status() === 201);
assert($response->json()['id'] === 123);
assert($transport->lastRequest()?->method === 'POST');
assert($transport->lastRequest()?->headers->get('Content-Type') === 'application/json');
```

You can also put an exception in the mock queue to test connection failures,
or use `MockTransport::stream()` to exercise streaming code.

## Frequently asked questions

### Why is `await()` still necessary?

`$client->get()` creates and schedules a Task. `await()` waits for that Task to
finish and returns the `Response`. For concurrency, create the Tasks first and
await them together with `awaitAll()`; do not wait for each call inside the
same loop that creates them.

### Does HTTP 404 throw an exception?

No. HTTP is a valid protocol response. Check `status()`, `successful()`, or
`failed()`. Exceptions are used for failures such as connection failures,
timeouts, malformed responses, or invalid JSON when calling `json()`.

### Does the client use one thread per request?

No. Tasks use Fibers within the same PHP process. Concurrency helps mainly
when waiting for I/O; CPU-intensive code or blocking functions still occupy
the process.

### What is the difference between `get()` and `streamGet()`?

`get()` returns a `Response` whose entire body is held in memory. `streamGet()`
returns a `StreamResponse` for reading the body in chunks. Both paths
decompress `Content-Encoding: gzip` incrementally, respecting the output limit
configured by `RequestOptions::withMaxDecompressedBytes()`.

### Do I need to close a streaming response?

When you consume the response to the end, it is closed automatically. If you
stop early, call `close()` on `StreamResponse` or `SseStream` to release the
connection.

## See also

- [README and API reference](../README.md)
- [`omegaalfa/async-loop` documentation](https://github.com/omegaalfa/async-loop)
- [Benchmark report](../BENCHMARK_REPORT.md)
