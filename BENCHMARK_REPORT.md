# Benchmark Report and Performance Analysis: HttpClient

[English](BENCHMARK_REPORT.md) | [Português (Brasil)](BENCHMARK_REPORT.pt-BR.md)

> **Tool:** `php benchmark.php` — 8 scenarios comparing **Omegaalfa HttpClient**
> (streams + Fibers + `omegaalfa/async-loop`) vs **Guzzle 7** (cURL extension via `curl_multi`).
> Environment: PHP 8.5.4 (CLI), WSL2/Linux, local test servers with
> `PHP_CLI_SERVER_WORKERS=16` on `127.0.0.1`. Iterations: 500 (batch of 25, warmup 50).
>
> **Important methodological note:** `HttpClient` **does not use cURL** — transport
> uses non-blocking sockets (`stream_socket_client` + `stream_select`) and its own
> connection pool. Every mention of cURL in this analysis refers to the Guzzle benchmark baseline
> (which uses `CurlFactory`/`curl_multi`) and configuration opportunities on that side.

> **Updated on 31/10/2026:** sections 2.1–2.4 and 6 preserve historical metrics.
> Sections 1, 3–5 and 7–10 describe the current code, fixes and methodology;
> section 8 preserves the before/after comparison. Results from individual runs are indicative, not
> a guarantee of improvement or regression.

## 1. Executive Summary — current state

The benchmark compares six local HTTP scenarios and adds two local TLS scenarios
(direct handshake and HTTPS through a CONNECT proxy). It also checks a representative
matrix of HTTP behavior. The client completed the scenarios without failures, using
10 MB of cumulative peak memory. Section 10 records the run after integration of the Public
Suffix List and the RFC 3986 resolver; section 8 preserves the historical comparison.

The current code waits for socket readiness through `Omegaalfa\\Loop\\Loop`, provided by
`omegaalfa/async-loop`, performs the TCP connection and
TLS handshake without blocking the Fiber, limits HTTP/SSE headers and applies the
redirect, form, timeout and cookie isolation fixes described in section 9. Each comparison
column in section 8 comes from a single run;
small variations do not demonstrate a statistically significant improvement or regression.

**Conclusion:** the common path without `baseUrl` still returns without additional parsing; the PSL
is loaded on demand only when a cookie domain attribute needs validation.
DNS is still resolved through the system and may block.

## 2. Collected Metrics (`php benchmark.php`)

> Runs 2.1–2.4 below are records of earlier versions/methodologies. For
> results from the current code and script, use section 8; the old numbers should not
> be treated as a direct baseline.

### 2.4 Draining ready Fibers — interpreted mode, without JIT

Executed with `php benchmark.php` on PHP 8.5.4, without OPcache or JIT flags. The final run completed 1.500 requests without failures and reported peak memory of 8–10 MB. The loop now drains all Fibers signaled by a selection before selecting again. If work is ready, the next select is non-blocking; if only Fibers suspended on sockets remain, the loop waits until readiness or the next timer/deadline. The transport attempts non-blocking I/O directly before suspending the Fiber. Descriptor sets are indexed by resource ID; `stream_select` still requires mutable input arrays.

“Before” is the measurement immediately preceding this fix; “After” is the final run. Both use `php benchmark.php` without JIT. There is variation between runs, especially in short scenarios. Batches report duration/P95 per batch.

| Scenario | Before: RPS | After: RPS | Δ RPS | Before: P95 | After: P95 | Δ P95 |
|---|---:|---:|---:|---:|---:|---:|
| Small serial | 1.457,03 | 1.229,93 | −15,6% | 0,7437 ms | 1,2495 ms | +68,0% |
| Small batch | 2.194,21 | 1.877,26 | −14,4% | 11,9708 ms | 14,9618 ms | +25,0% |
| Latency 10 ms | 91,41 | 91,50 | +0,1% | 11,0545 ms | 11,2218 ms | +1,5% |
| Payload 100 KB | 1.109,52 | 1.252,40 | +12,9% | 1,0628 ms | 0,8660 ms | −18,5% |
| Slow 150 ms | 6,62 | 6,61 | −0,2% | 151,2766 ms | 151,5570 ms | +0,2% |
| Batch + latency | 456,24 | 770,19 | +68,8% | 60,2408 ms | 32,7089 ms | −45,7% |

The batch with latency recovered from 456 to 770 req/s and P95 from 60,24 to 32,71 ms, close to the historical 776 req/s. The strict throughput target above 776 req/s was not reached in this run; the result is 0,8% below it. The small batch throughput improvement (+13,5%) was not reproduced in this run either, so the short measurements should be read in light of the observed variation.

### 2.1 Reference run — Run 1 (baseline: Xdebug loaded, OPcache CLI off)

| Scenario | Client | Throughput | Mean | P95 | P99 | Peak memory |
|---|---|---|---|---|---|---|
| Small serial (500 req) | **Omegaalfa** | **1.654 req/s** | **0,605 ms** | **0,666 ms** | 1,044 ms | 8,00 MB |
| | Guzzle | 1.269 req/s | 0,788 ms | 0,851 ms | 0,916 ms | 8,00 MB |
| Small batch (20 × 25 req) | Omegaalfa | 2.077 req/s | 12,04 ms/batch | 12,86 ms | 13,61 ms | 8,00 MB |
| | **Guzzle** | **2.416 req/s** | **10,35 ms/batch** | 11,57 ms | 13,20 ms | 8,00 MB |
| Latency 10ms (500 req) | **Omegaalfa** | **93,6 req/s** | **10,68 ms** | **10,78 ms** | **11,15 ms** | 8,00 MB |
| | Guzzle | 90,9 req/s | 11,00 ms | 11,14 ms | 11,25 ms | 8,00 MB |
| Payload 100KB (200 req) | **Omegaalfa** | **1.340 req/s** | **0,746 ms** | **0,823 ms** | **0,920 ms** | 8,00 MB |
| | Guzzle | 1.074 req/s | 0,931 ms | 1,009 ms | 1,106 ms | 8,00 MB |
| Slow 150ms (100 req) | **Omegaalfa** | **6,63 req/s** | **150,89 ms** | **150,96 ms** | **151,23 ms** | 8,00 MB |
| | Guzzle | 6,61 req/s | 151,33 ms | 151,50 ms | 151,57 ms | 8,00 MB |
| Batch + latency (8 × 25 req) | **Omegaalfa** | **776 req/s** | **32,20 ms/batch** | **32,53 ms** | **32,53 ms** | 8,00 MB |
| | Guzzle | 532 req/s | 47,03 ms/batch | 67,35 ms | 67,35 ms | 8,00 MB |

- **Total execution time:** 44 s (runs 1 and 2); 43 s (run 3).
- **Peak memory:** 8,00 MB (real, `memory_get_peak_usage(true)`) in **all**
  scenarios and clients — including the concurrent 100KB batch (≈ 2,5 MB in flight).
- **Transfer:** 37 KB (serial), 20,5 MB (large payload scenario), with no errors in
  any run (1.500 successful requests per run, 0 failures).

### 2.2 Statistical consistency (Run 1 vs Run 2, same configuration)

| Scenario (Omegaalfa mean) | Run 1 | Run 2 | Δ |
|---|---|---|---|
| Small serial | 0,605 ms | 0,598 ms | 1,2% |
| Small batch (per batch) | 12,04 ms | 12,01 ms | 0,2% |
| Latency 10ms | 10,68 ms | 10,67 ms | 0,1% |
| Payload 100KB | 0,746 ms | 0,758 ms | 1,6% |
| Slow 150ms | 150,89 ms | 150,87 ms | 0,01% |
| Batch + latency (per batch) | 32,20 ms | 32,49 ms | 0,9% |

Omegaalfa measurements varied **≤1,6% between runs** — excellent reproducibility.
Guzzle varied more in the pure batch scenario (10,35 vs 11,24 ms/batch, Δ 8,6%), reflecting
`curl_multi` scheduling under short batches.

### 2.3 PHP configuration impact (Run 3: Xdebug off + `opcache.enable_cli=1` + tracing JIT)

| Scenario (Omegaalfa) | Baseline | Production config. | Improvement |
|---|---|---|---|
| Small serial | 0,605 ms (1.654 req/s) | 0,552 ms (1.811 req/s) | **+9,5%** |
| Small batch (per batch) | 12,04 ms (2.077 req/s) | 9,41 ms (2.657 req/s) | **+28%** |
| Payload 100KB | 0,746 ms (1.340 req/s) | 0,683 ms (1.465 req/s) | **+9,3%** |
| Latency 10ms / Slow 150ms | 10,68 / 150,89 ms | 10,67 / 150,82 ms | ~0% (I/O-bound) |

With the production configuration, Omegaalfa wins **all 6 scenarios**
(small batch flips from −16,3% to +0,8%). The effect is asymmetric: since Omegaalfa is
100% PHP (vs cURL's C path), it benefits **more** from OPcache/JIT than
Guzzle — the fair comparison between the libraries is run 3.

## 3. Interpreting the current results

The six-scenario HTTP table in section 8 compares a run before the fixes with
a run of the final code. In this additional round, batch + latency reached 766,48
req/s, with batch P95 of 32,9036 ms. The two new TLS scenarios also appear in section 8.
Since each number represents a single run, small differences should not be attributed
to the code without repeating the test and comparing medians.

The default benchmark uses local servers; it measures TLS directly and through CONNECT, but does not
simulate remote DNS, packet loss or the limits of a real server. The optional remote mode
is configurable through the environment and measures these factors end to end, without isolating DNS.
Reported memory usage is the cumulative process peak, rather than a per-client memory measurement.

## 4. Fixes included in this revision

- The `omegaalfa/async-loop` package, used by `Omegaalfa\\Loop\\Loop`, waits for read/write readiness
  without consuming bytes ahead of time; the transport has no polling fallback.
- HTTPS connections use non-blocking TCP and a TLS handshake that cooperates with the event loop.
  This path was validated by local HTTPS tests, including through a CONNECT proxy.
- HTTP headers have limits of 64 KiB and 100 lines; SSE lines have a limit of 64 KiB.
- Redirects resolve relative references, clear the separate query from the original request
  and preserve HEAD. Forms accept media type parameters; POST/PUT/PATCH methods
  without content send Content-Length: 0.
- Derived clients isolate the CookieJar; invalid timeouts are rejected. The SSE parser
  discards incomplete events at EOF and does not dispatch blocks without a data field.
- CI runs PHP file linting, PHPStan and CS Fixer; Composer declares ext-openssl.

## 5. Limitations and recommendations for future measurements

- PHP DNS resolution can still block before the TCP connection.
- The static Public Suffix List needs to be updated in releases; the list is not downloaded
  during requests. In multi-tenant environments, also isolate cookie jars.
- The I/O loop is provided by `omegaalfa/async-loop` and exposes `Task`; the shared
  loop is obtained through `Loop::get()`.
- For performance conclusions, run the benchmark at least three times on an idle machine
  and compare medians. Default TLS uses loopback; to measure DNS and the external network,
  configure remote mode. These results depend on the environment and do not directly predict
  production latency.

## 6. Metrics from an earlier revision — historical (PHP without JIT)

After the fixes for HTTP framing, TLS connection isolation in the pool, redirects,
total timeouts and headers, the benchmark was executed with `php benchmark.php`
(PHP 8.5.4; `opcache.enable_cli=Off`, `opcache.jit=disable`). “Before” is a complete run performed before the
changes; “After” is the median of three complete subsequent runs. Short
scenarios vary with local server load, so small percentages
do not demonstrate a regression or improvement on their own.

| Scenario | Before RPS | After RPS | Δ RPS | Before P95 (ms) | After P95 (ms) | Δ P95 |
|---|---:|---:|---:|---:|---:|---:|
| Small serial | 1,405.42 | 1,519.39 | +8.1% | 1.1280 | 0.7347 | -34.9% |
| Small batch | 2,194.49 | 1,946.19 | -11.3% | 15.1850 | 14.1653 | -6.7% |
| Latency 10 ms | 91.14 | 91.70 | +0.6% | 11.5988 | 11.0790 | -4.5% |
| Payload 100 KB | 1,202.52 | 1,232.27 | +2.5% | 0.9669 | 0.9319 | -3.6% |
| Slow endpoint 150 ms | 6.58 | 6.61 | +0.5% | 157.6369 | 151.4719 | -3.9% |
| Batch + latency | 765.87 | 769.50 | +0.5% | 34.5434 | 32.9312 | -4.7% |

Small batch throughput was 11.3% below this baseline run,
while P95 improved by 6.7%. This scenario showed substantial variation before and
after: the first baseline run measured 1,854 req/s and the three subsequent runs
ranged from 1,915 to 2,016 req/s. Therefore, the data does not isolate a regression
caused by the code, but it also does not establish exact parity in this case;
repeating on a dedicated machine is recommended before using this scenario as
a release criterion. In the other five scenarios, throughput remained essentially
stable or improved. Observed peak memory was 8 MB before and 8–10 MB after,
with PHP allocator variation in the payload scenarios.

## 7. Current script methodology

`benchmark.php` was adjusted to validate the presence of `ext-curl` and display the
PHP version, OPcache/JIT, cURL and server worker count. Both
clients use the same timeouts, keep-alive, redirect limit and negotiation
without compression. Warmup includes serial calls and a concurrent wave.

Serial measurements alternate which client runs first; batches also
alternate order and start the timer before creating Tasks/promises. The default
is to collect 100 batch samples. P95/P99 and the mean for concurrent scenarios are
times per batch, not per request. Throughput counts only successful responses;
any failure invalidates the run. The memory value remains the cumulative
process peak and should not be interpreted as an isolated peak per client.

Usage: `php benchmark.php [iterations] [batchSize] [warmup] [serverWorkers] [batchSamples]`.
Run at least three times and compare medians. The earlier tables were
produced by earlier versions of the methodology, except section 8, which uses the current
script. Do not directly compare historical tables 2.1–2.4 and 6 with section 8.

## 8. Compatibility, security and TLS fixes — single-run comparison

The default benchmark reports eight performance measurements: the six HTTP scenarios below,
plus **local direct TLS** and **TLS through a CONNECT proxy** (each request establishes a
new connection). The process summary includes all eight and fails if any have errors.
Separately, the matrix checks relative redirects, HEAD without a body, 204, chunked framing,
forms with charset and `Set-Cookie` persistence; these are functional checks, not throughput
metrics.

Executed on 31/10/2026 with `php benchmark.php`, PHP 8.5.4, OPcache CLI off,
JIT disabled, 500 iterations, 100 batch samples, 16 workers and 50 warmups.
“Before” was measured before this revision's fixes; “After” after them, with the
same parameters. Each column comes from a single run. Serial times and
batch percentiles are sensitive to local load, so this table serves as
a performance regression smoke test, not a statistical conclusion.

| Scenario | Before RPS | After RPS | Δ RPS | Before P95 (ms) | After P95 (ms) | Δ P95 |
|---|---:|---:|---:|---:|---:|---:|
| Small serial | 1,532.01 | 1,484.47 | −3.1% | 0.7195 | 0.7645 | +6.3% |
| Small batch | 1,953.03 | 1,863.27 | −4.6% | 15.0849 | 15.8142 | +4.8% |
| Latency 10 ms | 91.90 | 91.76 | −0.2% | 11.0189 | 11.0182 | 0.0% |
| Payload 100 KB | 1,183.89 | 1,222.87 | +3.3% | 0.9999 | 0.9057 | −9.4% |
| Slow endpoint 150 ms | 6.61 | 6.61 | 0.0% | 151.4587 | 151.4378 | 0.0% |
| Batch + latency | 765.75 | 767.62 | +0.2% | 33.0180 | 32.8286 | −0.6% |

All responses in the eight performance scenarios were successful and the cumulative process
peak was 10 MB. The small serial path varied more than the other scenarios;
since the change did not rewrite the event loop or the common read path, repeat
at least three times on an idle machine before attributing this difference to the patch.
The six HTTP scenarios above come from the earlier comparison. In the run for this update
(PHP 8.5.4, without OPcache CLI/JIT, 500 iterations and 100 batch samples), the TLS scenarios
were executed with 25 requests per client, a new connection per request and a local
self-signed certificate. Times include the handshake and, in the second case, the CONNECT proxy.

| Local TLS scenario | Client | RPS | P95 latency |
|---|---|---:|---:|
| Direct TLS | HttpClient | 473.58 | 2.2352 ms |
| Direct TLS | Guzzle | 431.18 | 2.5217 ms |
| TLS via CONNECT | HttpClient | 380.35 | 2.7910 ms |
| TLS via CONNECT | Guzzle | 311.44 | 3.2113 ms |

All TLS requests in this round succeeded. The sample of 25 is suitable as
a check and local reference, but is small for robust conclusions; repeat before
publishing performance comparisons. DNS resolution remains synchronous.

### Optional remote endpoint

To include a real end-to-end measurement, set `HTTPCLIENT_BENCHMARK_URL` to
an HTTP(S) URL. Optionally use `HTTPCLIENT_BENCHMARK_PROXY` for an HTTP proxy or HTTPS
CONNECT, `HTTPCLIENT_BENCHMARK_REMOTE_REQUESTS` for the total requests per client and
`HTTPCLIENT_BENCHMARK_REMOTE_CONCURRENCY` for the batch size. The script reports serial
and batch modes separately. This run includes DNS, connection, TLS (for HTTPS),
proxy and remote server; the diagnostic DNS query is separate and may be cached, so
it neither isolates nor represents the actual resolver time. By default, the external network
is not accessed, to keep measurements repeatable. The six matrix checks are representative, not an
exhaustive validation of all protocol extensions and edge cases.

## 9. Technical state and outstanding items after the fixes

### Applied

- `Omegaalfa\\Loop\\Loop`, provided by `omegaalfa/async-loop`, registers read/write waits and
  uses blocking `stream_select` when no tasks are ready. The default path does not perform
  cooperative polling or depend on changes in `vendor/`.
- The asynchronous API uses `Task` (`await`, `awaitAll`, `awaitAny`, `race` and `awaitSettled`);
  calls that wait for I/O outside a Fiber are driven by the shared loop.
- HTTPS connections are opened as non-blocking TCP; the TLS handshake waits for socket
  readability before retrying. Local tests cover direct HTTPS and HTTPS through CONNECT.
- Responses exceeding 64 KiB/100 header lines are rejected; SSE lines exceeding
  64 KiB are also rejected. SSE events without a blank-line terminator at EOF are discarded.
- Redirects resolve relative references, do not reapply the original request's `query`
  and preserve the `HEAD` method. Forms accept media type parameters and empty POST/PUT/PATCH
  requests send `Content-Length: 0`.
- Cookies received with `Domain` are validated against the bundled Public Suffix List,
  including private and wildcard rules. `withBaseUrl()` resolves references according to RFC 3986.
- Derived clients isolate the `CookieJar`; API timeouts must be positive and finite.
  `composer.json` declares `ext-openssl`, and CI runs actual PHP linting, PHPStan and CS Fixer.

### Remaining limitations

- PHP DNS resolution can still block before the TCP connection.
- The bundled Public Suffix List is a snapshot and does not update itself; update the file
  in periodic releases. Multi-tenant applications should also isolate their cookie jars.
- `Loop` is a singleton obtained with `Loop::get()` and can be injected into `AsyncHttpClient`;
  its implementation comes from the `omegaalfa/async-loop` dependency.
- Performance numbers come from one round per state. For release decisions
  based on small differences, run at least three times on an idle machine and compare
  medians; remote DNS and real proxies depend on the environment and are only measured when
  configured through environment variables.

## 10. Performance check after PSL and RFC 3986 resolution

Executed with `php benchmark.php` on PHP 8.5.4, without OPcache CLI or JIT, 500 iterations,
100 batches and 50 warmups. All responses in the eight scenarios were successful; the reported
cumulative peak was 10 MB. This round is a check after the changes, not a
controlled before/after comparison: results may vary with local load.

| Scenario | HttpClient RPS | HttpClient P95 |
|---|---:|---:|
| Small serial | 1,460.52 | 0.7690 ms |
| Small batch | 1,941.89 | 14.6116 ms per batch |
| Latency 10 ms | 91.71 | 11.0926 ms |
| Payload 100 KB | 1,222.69 | 0.9725 ms |
| Slow endpoint 150 ms | 6.61 | 151.4904 ms |
| Batch + latency | 767.66 | 32.9323 ms per batch |
| Local direct TLS | 461.36 | 2.4054 ms |
| TLS via CONNECT | 364.23 | 3.2265 ms |

The resolver returns immediately when there is no `baseUrl`; URI parsing only occurs
when that option is configured. The PSL is loaded on demand and reused within the
process, so the first response with a `Domain` attribute incurs the initialization cost.
The default benchmark does not measure this cold path or cross-domain cookies in isolation.


## 11. Migration to the separate loop package

Starting with this revision, the client uses `Omegaalfa\\Loop\\Loop` and `Task`,
provided by `omegaalfa/async-loop`; there is no longer a loop implementation in
`src/Loop` in this repository. The asynchronous API returns `Task` instead of `Future`,
and consumers must update the corresponding types/imports. This public type
change may require a major version.

### Measurement without JIT after migration

Executed with `php -dxdebug.mode=off benchmark.php`, PHP 8.5.4, OPcache CLI off,
JIT disabled, 500 iterations, 100 batch samples, 16 workers and 50 warmups. The
“Before” baseline is section 10 (code immediately before migration); “After” is this run.
These were single runs on different dates/under different load conditions, so the comparison
is indicative, not a statistical conclusion. All scenarios completed without errors;
there were 6.300 successful HTTP performance responses in HttpClient and cumulative peak memory of
8–10 MB.

| Scenario | Before RPS | After RPS | Δ RPS | Before P95 (ms) | After P95 (ms) | Δ P95 |
|---|---:|---:|---:|---:|---:|---:|
| Small serial | 1.460,52 | 1.449,01 | −0,8% | 0,7690 | 0,8100 | +5,3% |
| Small batch | 1.941,89 | 2.428,96 | +25,1% | 14,6116 | 11,4506 | −21,6% |
| Latency 10 ms | 91,71 | 92,31 | +0,7% | 11,0926 | 10,9775 | −1,0% |
| Payload 100 KB | 1.222,69 | 1.292,17 | +5,7% | 0,9725 | 0,8688 | −10,7% |
| Slow endpoint 150 ms | 6,61 | 6,61 | 0,0% | 151,4904 | 151,4090 | −0,1% |
| Batch + latency | 767,66 | 483,83 | −37,0% | 32,9323 | 69,0427 | +109,7% |

The result confirms that the separate loop package passes the functional scenarios and preserves or improves
five of the six throughputs in this round, but also reveals a significant regression in
“Batch + latency”. The small batch improvement does not compensate for this use case. The loop
migration should not be advertised as having no performance loss until this scenario has been
investigated and measured in multiple controlled runs.

### Investigating the concurrency regression

In new runs without Xdebug, the “Batch + latency” scenario ranged from 480 to 485 req/s,
with P95 between 69 and 70 ms, while the pre-migration run recorded in section 10 achieved
768 req/s and P95 of 32,93 ms. The small batch varied more between rounds, but did not show the
same consistent drop. Disabling Xdebug and OPcache/JIT did not remove the difference.

Two hypotheses were tested: aggregating `awaitAll()` waits into a single Task and
reusing stream arrays in `StreamSelectDriver`. Results for the batch with latency
remained at approximately 485 and 481 req/s, respectively, with no measurable improvement;
both experimental changes were reverted. This points to scheduling cost/order in the
new Loop, rather than array reconstruction or multiple entries into
`Loop::run()`, as the main cause. Confirmation requires profiling by phase (Task startup,
connect, readiness and reading), comparing both schedulers under the same server and the same
load; until then, this regression remains open.
