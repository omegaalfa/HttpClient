# Changelog

## [Unreleased]

- Redacted SSE payloads from JSON decoding exception messages while preserving
  the original `JsonException` as the previous exception.
- Deprecated the silent normalization of negative retry and redirect options to
  zero; a future major version is planned to reject them with
  `InvalidArgumentException`.
- Added `HttpException::safeContext()` for redacted, log-safe exception context
  without request or response bodies.
- Added opt-in `RetryJitter::Full` and `RetryJitter::Equal` strategies while
  preserving `RetryJitter::None` as the default.
- Added opt-in `Retry-After` handling for existing `503` retries, bounded by the
  configured maximum and total deadline.
- Corrected the roadmap and documented the current mutable `RequestOptions`
  contract in English and Brazilian Portuguese.
- Hardened response framing and gzip decoding with bounded incremental output,
  64 MiB response/decompressed defaults, chunked line/chunk/trailer limits, and
  strict rejection of invalid residual or truncated data.
- Rejected caller-controlled `Transfer-Encoding`, normalized sensitive redirect
  headers case-insensitively, prevented multipart content-type header injection,
  and fixed query placement around URL fragments.
- Applied RFC-style default cookie paths and removed expired cookies instead of
  retaining them in the jar.
- Documented PHP 8.4+, `ext-intl`, `ext-openssl`, `ext-sockets`, and the
  conditional `ext-zlib` requirement for gzip.
- Expanded deterministic coverage for HTTP framing, streaming, gzip, redirects,
  cookies, retries, connection pooling, and transport failures.
- Added PHP 8.5 Docker infrastructure for reproducible validation of the
  supported version matrix.
- Completed release preparation; detailed audit reports remain local internal
  documentation.
- Established English as the official repository language, with complete
  Brazilian Portuguese translations of public documentation.

Release status and quality metrics remain in the local readiness report. These
notes remain under `Unreleased` until a version is published.
