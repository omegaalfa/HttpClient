# Phase 1 roadmap

[English](ROADMAP.md) | [Português (Brasil)](ROADMAP.pt-BR.md)

Phase 1 changes only quality configuration, audit infrastructure and
documentation. Production behavior is not corrected before approval.

## P0 — release blockers

1. Decide and implement the streaming `Content-Encoding` contract; add a gzip
   regression test covering initial and fragmented bytes.
2. Run a clean Composer install and the complete socket/TLS/proxy suite on PHP
   8.4, 8.5 and 8.6.

### P0 acceptance criteria

- A regression test proves that materialized and streamed gzip responses expose
  identical plain bytes for single-read and fragmented-read bodies.
- `composer install` in an empty directory succeeds without modifying package
  source, and PHPUnit reports zero failures/errors on all three PHP versions.
- The final CI records a successful PHP 8.4 job; local unavailability is not
  accepted as evidence of compatibility.

## P1 — quality gates

1. Reduce PHPStan MAX errors in `src/` and `tests/` without ignores or baseline
   suppression.
2. Keep meaningful line coverage at or above the release gate of 90%,
   prioritizing transport failures, streaming, redirects, pooling and
   cancellation. The future quality objective remains 95%.
3. Keep MSI and Covered MSI at or above 90%; investigate Infection errors,
   timeouts and survivors instead of weakening tests or mutators.
4. Keep Composer validate, audit, platform, lint and CS Fixer required in CI.

### P1 acceptance criteria

- PHPStan MAX reports zero diagnostics in both `src/` and `tests/`, with no
  ignores, baseline file or path exclusion introduced to obtain the result.
- PHPUnit line coverage is at least 90% using the project coverage command and
  the report includes transport, streaming, redirect, pooling and cancellation
  paths. Coverage ≥95% remains the future quality objective.
- Infection exits zero with global MSI ≥90% and Covered MSI ≥90%; all errors and
  timeouts are either eliminated or have an approved, reproducible explanation.
- Composer validate, audit, platform, lint and CS Fixer each exit zero in CI.

## Release readiness criteria

The release decision is `READY` only when the release gate above is green on
PHP 8.4, 8.5 and 8.6, the required Composer checks pass, and the complete
Infection run has no untriaged errors or timeouts. Mutation survivors may remain
only when their behavior and residual risk are recorded; MSI and Covered MSI
must still be at least 90%. The 95% coverage objective is tracked separately
from the minimum release gate.

## P2 — security and resilience

Keep the IPv4/IPv6, proxy CONNECT, redirect-policy and resource-retention
fixtures. Document SSRF destination policy as an application responsibility.

### P2 acceptance criteria

- IPv4, IPv6, HTTP proxy, CONNECT proxy, redirect credential policy and resource
  retention tests pass deterministically without external network access.
- Security review records no reproducible CRLF, framing ambiguity, TLS downgrade
  or cross-origin credential leak in the covered cases.

## P3 — performance

Run the reproducible benchmark protocol from [the benchmark report](../BENCHMARK_REPORT.md)
and publish only measurements captured under equivalent conditions.

### P3 acceptance criteria

- Benchmarks run on PHP 8.4, 8.5 and 8.6 with the same server, payloads,
  warm-up, concurrency and network conditions.
- Each report includes median, p95, p99, throughput, peak memory, connection
  reuse and error rate for materialized, streaming and keep-alive modes.
- No performance claim is published unless the raw command, environment and
  dataset are reproducible by another maintainer.

## Future 2.0 compatibility

- Reassess `RequestOptions` mutability and introduce a deeply immutable or
  readonly-compatible contract only with an explicit migration plan. Until then,
  public properties remain mutable for backward compatibility.
- Replace the silent clamping of negative values in `withRetries()`,
  `withRetryDelay()` and `withFollowRedirects()` with `InvalidArgumentException`
  in the next major version. Acceptance requires exception tests and a
  corresponding breaking-change entry in `CHANGELOG.md`.
