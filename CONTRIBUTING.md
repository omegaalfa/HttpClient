# Contributing

English (official) · [Português brasileiro](CONTRIBUTING.pt-BR.md)

## Language and documentation

English is the official and default language for repository documentation and
contributions. Public guides have complete Brazilian Portuguese counterparts
using the `.pt-BR.md` suffix. Update both versions when changing a documented
contract. Keep examples, signatures, metrics, and technical references aligned.
Maintain `CHANGELOG.md` in English only. Internal audit reports remain local
under the ignored `docs/audit/` directory.

## Development setup

Use PHP 8.4+ with `ext-intl`, `ext-openssl`, and `ext-sockets`. Gzip requires
`ext-zlib`; coverage requires Xdebug or PCOV. Consult `composer.json` for all
development platform requirements. The change and verification requirements
below describe the contribution contracts.

```bash
composer install
composer quality
composer test-coverage
composer quality:mutation
```

The supported test matrix is PHP 8.4, 8.5, and 8.6. New production syntax must
remain compatible with PHP 8.4. The loop is provided by `omegaalfa/async-loop`;
do not recreate it or modify `vendor/`.

## Changes and verification

Keep patches focused. Reproduce a behavior defect with a deterministic local
test before correcting it. Preserve public parameter names, exception contracts,
non-blocking I/O, resource cleanup, and task observation. Avoid external network
dependencies or fixed ports in tests.

Required gates are PHPStan MAX with zero errors in `src/` and `tests/`, PHPUnit
on PHP 8.4/8.5/8.6, line coverage ≥90% for release (95% remains the quality
objective), MSI and Covered MSI ≥90%, Composer validation/audit/platform checks,
lint, and CS Fixer. Investigate mutation errors and timeouts explicitly; do not
hide failures with ignores, exclusions, or suppression baselines.

Use Conventional Commit subjects such as `fix(http): reject truncated bodies`.
Describe the behavior changed and the validation performed in pull requests.
Report vulnerabilities using [SECURITY.md](SECURITY.md).

## Benchmarks

Use the existing [benchmark methodology](BENCHMARK_REPORT.md) and
`benchmark.php`. Compare equivalent PHP versions, hardware, servers, payloads,
warm-up, and concurrency. Preserve raw measurement provenance and distinguish
historical measurements from current results. Do not infer performance gains
without comparable evidence.
