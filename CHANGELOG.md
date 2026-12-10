# Changelog

## [Unreleased]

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

Release status and quality metrics remain in the local readiness report. This
entry does not declare a published version. The changelog is maintained in English.
