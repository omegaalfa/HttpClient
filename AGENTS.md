# Engineering instructions — omegaalfa/http-client

[English](AGENTS.md) | [Português (Brasil)](AGENTS.pt-BR.md)

These rules describe this library's actual contracts. They exist to
preserve the separation between the HTTP client and the external loop and to prevent
a quality fix from silently changing public semantics.

## Scope and compatibility

- The package is `omegaalfa/http-client` and declares PHP `^8.4`.
- All production code must remain parseable and executable on PHP 8.4;
  features exclusive to PHP 8.5 or 8.6 must not enter files loaded
  by the package without an explicit compatibility decision.
- Modern features allowed when they improve an existing contract include
  union/intersection types, `readonly` properties, `final`, `Fiber` only through
  loop integration, and monotonic APIs such as `hrtime()`.
- Do not use property hooks, the pipe operator, PHP 8.5 URI APIs or PHP 8.6 I/O
  APIs as though they were compatible with the minimum version.
- `ext-openssl` and `ext-sockets` are production requirements. Do not turn
  optional extensions into requirements without changing the distribution decision and
  documentation.

## Architecture and public API

- `AsyncHttpClient` is the public facade. Its HTTP and streaming methods
  return `Omegaalfa\\Loop\\Task`, provided by
  `omegaalfa/async-loop`; do not recreate `Loop`, `Task` or loop functions in this
  repository.
- `SocketTransport` implements `TransportInterface` for TCP/TLS, HTTP proxy and
  CONNECT, redirects, retries, framing and pooling. `MockTransport` is the
  testing seam, not a second production transport.
- `Request`, `RequestOptions`, `Headers`, `Response`, `StreamResponse`,
  `CookieJar`, `MultipartBuilder` and `ConnectionPool` are observable contracts.
  Preserve types, exceptions, execution order, public parameter names and
  copy/cloning behavior.
- Do not add aliases or compatibility for removed APIs without a documented
  migration decision. The official loop dependency is
  `omegaalfa/async-loop` with the `Omegaalfa\\Loop` namespace.
- Avoid new global state. Options must be cloned when the existing API
  promises a variant, and headers/cookies must not leak between instances.

## Fibers, loop and concurrency

- Fibers provide cooperative suspension; they are not CPU parallelism. The client
  must wait for socket readiness through the loop, never block the Fiber with
  `sleep()`, busy polling or an indefinite read.
- Use only the public operations of `omegaalfa/async-loop` already consumed by
  the code: `Loop`, `Task`, channels and read/write waiting. Validate task
  failures with `await`, `awaitAll`, `awaitAny`, `race` or `awaitSettled`.
- Every `Task` created for a public operation must be observed, awaited or
  canceled according to the contract. Do not hide asynchronous failures, discard
  losing tasks without checking their error policy or call internal APIs
  of the loop package.
- Concurrency must preserve the keys and order promised by `awaitAll`; `race`
  and `awaitAny` must document that losing tasks are not automatically
  canceled unless the contract is explicitly changed.

## I/O, sockets and TLS

- Sockets must remain nonblocking after opening. Partial reads and
  writes are normal: repeat until progress, EOF or error, respecting
  monotonic deadlines.
- Keep connection, read, write and total timeouts separate. Retries and
  redirects must consume the same total deadline and never restart an
  unlimited window.
- TLS must verify the peer and hostname by default. Any insecure option must be
  explicit, tested and documented; do not disable verification to simplify
  fixtures.
- HTTP proxies and CONNECT tunnels must validate the proxy response before
  starting TLS or sending request data. Do not include origin credentials at
  another destination.

## HTTP framing, parsing and streaming

- Reject control characters in the method, request-target, header names and
  values. Never concatenate unvalidated input into an HTTP line.
- Preserve rejection of ambiguous framing: conflicting `Content-Length`,
  `Content-Length` improperly combined with `Transfer-Encoding`, invalid chunk
  size, truncated body and excessive headers.
- `ChunkedDecoder` must remain incremental and validate trailers/boundaries without
  materializing an arbitrarily large response.
- `Response` materializes the body; `StreamResponse` delivers chunks and closes or
  returns the socket to the pool only when the body has been consumed successfully.
- `Content-Encoding` negotiation and decoding must be consistent
  between materialized and streaming responses. Gzip is decoded incrementally
  with a configurable output limit (`RequestOptions::withMaxDecompressedBytes()`);
  invalid, truncated or over-limit payloads must fail and close the
  resource.
- Multipart must write in segments and validate paths/metadata without executing
  commands or trusting filenames as safe input.

## Pool, keep-alive and resources

- Reuse sockets only with a key that distinguishes origin, port, proxy and
  TLS policy. Never mix secure/insecure connections or distinct destinations.
- `keepAlive` is opt-in. On detecting `Connection: close`, an error, timeout,
  incomplete body or cancellation, close the socket and remove it from the pool.
- `StreamResponse::close()` and `__destruct()` must be idempotent. Do not retain
  resources, multipart files, sockets or tasks after completion/cancellation.
- Pool tests must verify reuse, disposal, remote EOF, exceptions and
  resource counts; do not depend on an external server.

## Security and immutability

- The client is a general-purpose library and does not provide an SSRF allowlist by default.
  Consumers that accept external URLs must apply destination policy,
  resolution/IP checks and redirect revalidation.
- HTTPS→HTTP redirects remain blocked by default. When changing origins,
  remove Authorization, proxy authorization, Cookie and configured sensitive
  headers.
- Do not use `@` to hide new failures. Exceptions must preserve their cause when
  it is part of the diagnosis; do not expose secrets in messages/logs.
- Prefer immutable or cloned objects for options and headers. `readonly` does not
  make internal structures deeply immutable; review aliases of arrays,
  streams and objects before claiming isolation.

## Tests and evidence

- Tests must be deterministic, local and independent of the internet, external
  DNS or fixed ports. Use local fixtures for HTTP, HTTPS and CONNECT.
- Every framing, timeout, cancellation, pool, redirect, cookie,
  compression or concurrency fix requires minimal regression and boundary tests.
- Do not suppress PHPStan, PHPUnit, Infection or CS Fixer. Do not create a baseline to
  turn known debt into success; fix the root cause.
- Mutation testing must use `--min-msi=90` and `--min-covered-msi=90`. Survivors,
  errors and timeouts require explicit triage.
- Benchmarks must use `hrtime()`, warm-up, multiple samples, median/p95/p99,
  memory, throughput, connection reuse and error rate. Comparisons are only
  valid with the same PHP, hardware, server, payload and concurrency.

## Quality gates and completion

A change is ready only when all applicable gates pass:

- For release, PHPUnit and line coverage ≥90%. The future quality target
  remains ≥95%; it must not be reached through exclusions or tests without
  semantic value.
- Global MSI and Covered MSI ≥90%.
- PHPStan `level: max` with no diagnostics in `src/` and `tests/`.
- `composer validate --strict`, `composer audit`, `composer check-platform-reqs`,
  lint and CS Fixer with exit code zero.
- Green CI matrix on PHP 8.4, 8.5 and 8.6.
- The Docker used for each version must contain the required extensions and be
  reproducible; the project's PHP 8.5 image is part of this verification.
- TLS, proxy, framing, streaming, pool, cancellation and redirect tests
  reproduce the documented contracts.
- Infection errors and timeouts require individual triage. A mutation report
  with these diagnostics is not `READY` until there is a reproducible
  cause, an approved decision and documented residual risk.
- Documentation, changelog and roadmap describe any contract change.

During an audit phase, record the baseline before editing configuration
and do not fix production code before the corresponding roadmap is approved.

## Engineering discipline (Karpathy rules)
1. **Think before coding:** State assumptions, point out edge cases or ambiguities before changing any file.
2. **Keep it simple:** Write the minimum code needed to solve the problem clearly, without speculative abstractions or over-engineering.
3. **Change only what was requested:** Make surgical changes. Do not refactor, reformat or change sections unrelated to the task.
4. **Prove it works:** Validate every change by running tests, verification commands or static analysis before finishing.
