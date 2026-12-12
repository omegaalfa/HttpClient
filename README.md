<p align="center">
  <img src="docs/assets/omegaalfa-httpclient-banner.svg" alt="Omegaalfa HttpClient" width="100%">
</p>

<p align="center">
  <a href="https://packagist.org/packages/omegaalfa/http-client"><img src="https://img.shields.io/packagist/v/omegaalfa/http-client?style=flat-square&color=0ea5a4" alt="Latest stable version"></a>
  <a href="https://packagist.org/packages/omegaalfa/http-client"><img src="https://img.shields.io/packagist/dm/omegaalfa/http-client?style=flat-square&color=0ea5a4" alt="Monthly downloads"></a>
  <a href="https://github.com/omegaalfa/HttpClient/actions/workflows/ci.yaml"><img src="https://github.com/omegaalfa/HttpClient/actions/workflows/ci.yaml/badge.svg" alt="CI status"></a>
  <a href="https://github.com/omegaalfa/HttpClient/blob/main/LICENSE"><img src="https://img.shields.io/github/license/omegaalfa/HttpClient?style=flat-square&color=0ea5a4" alt="MIT license"></a>
  <a href="https://www.php.net/releases/8.4/en.php"><img src="https://img.shields.io/badge/PHP-8.4%2B-777bb4?style=flat-square&logo=php&logoColor=white" alt="PHP 8.4 or newer"></a>
</p>

<p align="center">
  Asynchronous HTTP client for PHP, built on Fibers, non-blocking streams and <code>omegaalfa/async-loop</code>.
</p>

<p align="center">
  <a href="#installation">Install</a> ·
  <a href="#quick-start">Get started</a> ·
  <a href="docs/USE_CASES.md">Use cases</a> ·
  <a href="#api-at-a-glance">API</a> ·
  <a href="#testing-and-development">Development</a>
</p>

<p align="center">
  <a href="README.md" lang="en">English</a> ·
  <a href="README.pt-BR.md" lang="pt-BR">Português (Brasil)</a>
</p>

English is the official language of this project. A complete
[Brazilian Portuguese translation](README.pt-BR.md) is also available.

## Overview

`omegaalfa/http-client` provides a fluent, asynchronous HTTP API for PHP 8.4+.
Each request returns a `Task`; applications can await an operation,
combine multiple tasks or consume the response as bytes arrive.

The default transport uses non-blocking TCP/TLS over PHP streams. Cooperative
scheduling is provided by [`omegaalfa/async-loop`](https://github.com/omegaalfa/async-loop),
a separate dependency of this package.

### Capabilities verified in the source code

- HTTP methods `GET`, `HEAD`, `POST`, `PUT`, `PATCH`, `DELETE` and `request()`;
- query strings, headers, JSON, `application/x-www-form-urlencoded` and multipart;
- cookies with `CookieJar` and Public Suffix List validation;
- Bearer and Basic authentication, HTTP proxies and HTTPS tunneling via CONNECT;
- relative redirects following RFC 3986, with credentials removed across origins;
- configurable retries for idempotent methods, timeouts and 5xx responses;
- optional per-origin keep-alive connection pooling;
- buffered responses, incremental streaming and Server-Sent Events;
- injectable transport and `MockTransport` for tests without network access.

## Installation

Requirements: PHP `>= 8.4`, `ext-intl`, `ext-sockets` and `ext-openssl`. Support
for gzip responses requires `ext-zlib`; when the extension is unavailable, a
gzip response fails explicitly instead of being treated as plain text.

```bash
composer require omegaalfa/http-client
```

Composer also installs `omegaalfa/async-loop` and
`jeremykendall/php-domain-parser`.

## Quick start

```php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use function Omegaalfa\HttpClient\Http\await;

$client = new AsyncHttpClient();
$response = await($client->get('https://jsonplaceholder.typicode.com/todos/1'));

echo $response->status() . PHP_EOL;
print_r($response->json());
```

HTTP `4xx` and `5xx` responses remain normal responses. Connection,
timeout, protocol or parsing failures throw domain exceptions.

## Execution model

```mermaid
flowchart LR
    A[AsyncHttpClient] --> B[Task]
    B --> C[SocketTransport]
    C --> D[TCP / TLS non-blocking]
    D --> E[Omegaalfa Loop]
    E -->|Fiber suspends until I/O| C
    C --> F[Response]
    C --> G[StreamResponse / SseStream]
```

PHP code remains in a single process and does not run CPU work in parallel.
Concurrency is useful when multiple operations spend time waiting for network
I/O or timers. Outside a `Task`, `await()` drives the loop until the operation
finishes; inside a `Task`, it suspends only the current Fiber.

## Common usage

### Fluent configuration

Each `with*()` method returns a new `AsyncHttpClient`; the original configuration
remains unchanged.

```php
$client = (new AsyncHttpClient())
    ->withBaseUrl('https://api.example.com/v1/')
    ->withUserAgent('MeuSistema/2.3')
    ->withHeader('X-Request-Source', 'api')
    ->withBearerToken($token)
    ->withRetries(2)
    ->withRetryDelay(150)
    ->withExponentialBackoff()
    ->withFollowRedirects(3)
    ->withKeepAlive();

$response = await($client->get('users', ['active' => true]));
```

### JSON and forms

Body arrays are serialized as JSON by default. For URL-encoded forms,
set `Content-Type` explicitly.

```php
$created = await($client->post('/users', [
    'name' => 'Ada Lovelace',
    'role' => 'admin',
]));

$form = await($client->post(
    '/oauth/token',
    ['grant_type' => 'client_credentials'],
    ['Content-Type' => 'application/x-www-form-urlencoded']
));
```

### Multipart

```php
use Omegaalfa\HttpClient\Http\MultipartBuilder;

$form = MultipartBuilder::make()
    ->field('title', 'Relatório')
    ->file('document', __DIR__ . '/report.pdf', 'report.pdf', 'application/pdf');

$response = await($client->post('/documents', multipart: $form));
```

## Concurrency

Create the Tasks before awaiting them so they can progress cooperatively.

```php
use function Omegaalfa\HttpClient\Http\awaitAll;

$responses = awaitAll([
    'profile' => $client->get('/profile'),
    'orders' => $client->get('/orders'),
    'recommendations' => $client->get('/recommendations'),
]);

echo $responses['profile']->status();
```

`awaitAll()` preserves keys, waits for the tasks and propagates the first failure
in input order. `awaitSettled()` collects outcomes without interrupting the group.
`awaitAny()` returns the key and value of the first settled result; `race()`
returns only the winning value. Losing tasks are not canceled
automatically.

```php
use function Omegaalfa\HttpClient\Http\{awaitAny, awaitSettled, race};

$winner = awaitAny([
    'cache' => $client->get('/cache'),
    'origin' => $client->get('/origin'),
]);

$results = awaitSettled([
    'primary' => $client->get('/primary'),
    'fallback' => $client->get('/fallback'),
]);
```

The client also exposes `concurrent()`, `parallel()`, `awaitAny()`, `race()` and
`settled()` as methods that return a `Task`.

## Streaming and SSE

Use streaming when the body is large or processing can begin
before the response ends.

```php
use function Omegaalfa\HttpClient\Http\await;

$stream = await($client->streamGet('https://example.com/archive.bin'));

$handle = fopen(__DIR__ . '/archive.bin', 'wb');
try {
    while (($chunk = $stream->readChunk()) !== null) {
        fwrite($handle, $chunk);
    }
} finally {
    fclose($handle);
    $stream->close();
}
```

`StreamResponse::readChunk()` returns a string, or `null` at the end. `consume()`
buffers the rest of the stream. If the response is abandoned before the end,
call `close()` to release the socket. `Content-Encoding: gzip` is also decompressed
incrementally when streaming; invalid or truncated payloads throw
`ConnectionException`. Decompressed output is limited to 64 MiB by default and
can be adjusted with `RequestOptions::withMaxDecompressedBytes()`.

Responses are also limited to 64 MiB of encoded body data by default. Use
`RequestOptions::withMaxResponseBytes()` to select a per-request limit. Chunked
responses reject size lines over 1 KiB, chunks over 16 MiB, trailer lines over
8 KiB, or more than 100 trailers. These limits apply to buffered and streaming
responses; invalid framing, truncation, CRC failures, concatenated gzip members,
residual gzip data, and decompression limit violations close the connection and
throw `ConnectionException`.

Query parameters are placed before any URL fragment; fragments are never sent
in the HTTP request-target. Request framing is owned by the client, so a
caller-supplied `Transfer-Encoding` header is rejected to prevent ambiguous
`Transfer-Encoding`/`Content-Length` requests.

For SSE:

```php
$events = await($client->streamSseGet('https://example.com/events'));

try {
    foreach ($events as $event) {
        echo $event->data() . PHP_EOL;
        if ($event->done()) {
            break;
        }
    }
} finally {
    $events->close();
}
```

`requireDone: true` requires the configured detector to recognize the end of the stream.
For markers such as `data: [DONE]`, use
`AsyncHttpClient::doneMarkerCompletionDetector()`.
SSE line endings may be `LF`, `CRLF`, or `CR`; call the package function
`await()` to observe the task and rethrow its original failure.

## API at a glance

### HTTP methods

| Group | Methods |
| --- | --- |
| Full response | `get`, `head`, `post`, `put`, `patch`, `delete`, `request` |
| Streaming | `streamGet`, `streamPost`, `streamPut`, `streamPatch`, `streamDelete`, `streamRequest` |
| SSE | `streamSseGet`, `streamSsePost`, `streamSseRequest` |
| Concurrency | `concurrent`, `parallel`, `awaitAny`, `race`, `settled` |

All HTTP methods return `Omegaalfa\Loop\Task`.

### Fluent options

| Area | Methods |
| --- | --- |
| URL and headers | `withBaseUrl`, `withHeader`, `withHeaders`, `withUserAgent` |
| Cookies and authentication | `withCookie`, `withCookies`, `withBearerToken`, `withBasicAuth` |
| Payload | `withJson`, `withCompression` |
| Network | `withProxy`, `withVerifySSL`, `withKeepAlive` |
| Retry | `withRetries`, `withRetryDelay`, `withExponentialBackoff` |
| Redirects | `withFollowRedirects`, `withAllowInsecureRedirects`, `withSensitiveHeaders` |
| Timeout | `withTimeout`, `connectTimeout`, `readTimeout`, `writeTimeout`, `totalTimeout` |

Key defaults: retries disabled, TLS verified, keep-alive and compression
disabled, up to three redirects, connection timeout of 10 s, read timeout of 30 s,
write timeout of 30 s and total operation timeout of 60 s.

Retry delays use `RetryJitter::None` by default, preserving the configured fixed
or exponential delay. Opt in to `RetryJitter::Full` for a random delay from
`0` to the calculated cap, or `RetryJitter::Equal` for a delay from half the
cap to the cap. The cap is `retryDelayMs` or `retryDelayMs * 2^(attempt-1)`
when exponential backoff is enabled.

`Retry-After` support is opt-in with `withRespectRetryAfter()`. For responses
that already participate in the retry policy, currently `503`, integer values
are interpreted as seconds and IMF-fixdate values as HTTP dates. The delay is
limited by `withMaxRetryAfterMs()` and the total request deadline. Invalid
values use the normal jitter/backoff calculation, and jitter is not applied to
a valid `Retry-After` instruction. `429` is not retried by the existing policy.

Negative values passed to `withRetries()`, `withRetryDelay()` or
`withFollowRedirects()` are currently normalized to `0`. This clamp is
deprecated: a future major version will throw `InvalidArgumentException` for
negative values. Use zero or a positive value explicitly.

### Buffered response

`Response` provides `status()`, `headers()`, `body()`, `text()`, `json()`,
`successful()`, `failed()`, `redirected()`, `cookies()` and `save($path)`.

### Supporting components

- `Headers`: case-insensitive collection with multiple values;
- `RequestOptions`: request configuration; the `with*()` methods return copies,
  but its public properties remain mutable for backward compatibility and should
  not be changed after construction;
- `MultipartBuilder`: multipart fields and files;
- `TransportInterface`: injectable transport boundary;
- `SocketTransport`: TCP/TLS, proxies, redirects and HTTP/1.1 framing;
- `ConnectionPool`: reusable idle connections;
- `Testing\MockTransport`: queued responses and request inspection;
- `CookieJar`: cookie storage, selection and validation;
- `HttpException`, `ConnectionException` and `TimeoutException`: domain errors.

For log-safe exception context, use `HttpException::safeContext()`:

```php
try {
    $response = await($client->get('/account'));
} catch (HttpException $exception) {
    error_log((string) json_encode($exception->safeContext(), JSON_THROW_ON_ERROR));
}
```

The context includes request metadata, status, body size and headers, while
redacting `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`,
`X-Api-Key` and configured sensitive headers. Request and response bodies are
never included. `request()` and `response()` still return the complete objects;
do not serialize those accessors into logs.

## Security and known limitations

- TLS verifies certificates and hostnames by default; keep this option enabled in production.
- Cross-origin redirects remove `Authorization`, `Proxy-Authorization`, `Cookie` and configured sensitive headers.
- HTTP proxies support URL credentials such as `http://user:password@proxy:8080`; credentials are sent only to the proxy.
- HTTPS → HTTP redirects are blocked by default.
- HTTP framing is strictly validated; headers exceeding 64 KiB or 100 lines are rejected.
- SSE lines are limited to 64 KiB and incomplete events at EOF are discarded.
- Automatic retries cover connection failures, timeouts and 5xx responses only for GET, HEAD, OPTIONS, PUT and DELETE.
- DNS queries are synchronous and may block during slow resolution.
- The client does not implement SSRF protection; validate user-supplied URLs and redirects in the application.
- There is no native support for HTTP/2, HTTP/3 or WebSocket.
- Incremental gzip decompression has a configurable output limit to
  prevent unbounded growth caused by highly compressed payloads.
- The Public Suffix List snapshot in `resources/public_suffix_list.dat` needs periodic updates.

## Benchmarks

The figures below are historical records from [`BENCHMARK_REPORT.md`](BENCHMARK_REPORT.md),
obtained on a local server, PHP 8.5.4, without JIT. They are not a promise of
real-world network performance and should not be compared without repeating the methodology.

| Scenario | RPS | P95 |
| --- | ---: | ---: |
| Small serial requests | 1.460,52 | 0,7690 ms |
| Small batch | 1.941,89 | 14,6116 ms/lote |
| 10 ms latency | 91,71 | 11,0926 ms |
| 100 KB payload | 1.222,69 | 0,9725 ms |
| Slow 150 ms endpoint | 6,61 | 151,4904 ms |
| Batch with latency | 767,66 | 32,9323 ms/lote |
| Direct local TLS | 461,36 | 2,4054 ms |
| TLS via CONNECT | 364,23 | 3,2265 ms |

The report also records a historical regression in the “Batch with latency” scenario
after the loop was separated. For current conclusions, repeat the benchmark under
controlled conditions and compare medians, P95/P99 and memory.

## Testing and development

```bash
composer install
composer test
composer quality
composer quality:mutation
```

Useful commands:

```bash
composer test-coverage
composer test-verbose
composer test-filter -- NomeDoTeste
composer test-stop-on-failure
```

`composer quality:mutation` uses Infection and fails if either MSI or Covered MSI
is below 90%; it requires `pcov` or `xdebug`. CI runs the gates defined in
`.github/workflows/`.

To test consumers without network access, inject `Testing\MockTransport`:

```php
use Omegaalfa\HttpClient\Http\AsyncHttpClient;
use Omegaalfa\HttpClient\Http\Headers;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\Testing\MockTransport;
use function Omegaalfa\HttpClient\Http\await;

$transport = new MockTransport([
    new Response(200, new Headers(), '{"ok":true}'),
]);

$client = new AsyncHttpClient(transport: $transport);
$response = await($client->get('https://api.example.test/status'));
```

See [use cases](docs/USE_CASES.md) for detailed workflows and
[`BENCHMARK_REPORT.md`](BENCHMARK_REPORT.md) for the full methodology.
For vulnerability reporting, see the [security policy](SECURITY.md).
For contribution guidelines, see [contributing](CONTRIBUTING.md).

## License

MIT. The Public Suffix List file distributed in
`resources/public_suffix_list.dat` is licensed under Mozilla Public License 2.0;
see the file header for the applicable terms.
