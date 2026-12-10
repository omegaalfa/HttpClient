# Security

English (official) · [Português brasileiro](SECURITY.pt-BR.md)

## Reporting a vulnerability

Send a private report to the maintainer contact listed in `composer.json`:
`webdesenvolver.agenda@gmail.com`. Do not publish credentials, private keys,
personal data, or an uncoordinated exploit in a public issue.

Include the package version or commit, PHP version and extensions, affected
API, a minimal local reproduction, expected and actual behavior, and the
security impact. Remove secrets from requests, responses, and logs. A local
HTTP/TLS fixture is preferred over a third-party target.

No response deadline, remediation deadline, or supported security backport
schedule is currently promised. Include the exact affected version so the
maintainer can assess it.

## Security contracts and application responsibilities

- PHP 8.4+ is required. Keep dependencies and the bundled Public Suffix List
  (`resources/public_suffix_list.dat`) current.
- TLS verifies certificates and hostnames by default. Disabling verification
  must be an explicit application decision.
- HTTPS-to-HTTP redirects are blocked by default. Cross-origin redirects strip
  authorization, proxy authorization, cookies, and configured sensitive headers.
- HTTP framing rejects ambiguous content lengths, invalid chunks, and excessive
  headers. Gzip output defaults to a 64 MiB decompression limit configurable
  through `RequestOptions::withMaxDecompressedBytes()`.
- The client does not provide an SSRF allowlist. Applications accepting external
  URLs must validate destinations, resolved IP addresses, proxies, and redirects.
- DNS resolution is synchronous. Fibers do not make arbitrary blocking code
  non-blocking.
- Close abandoned `StreamResponse` and `SseStream` instances to release sockets.

See the [API and limitations](README.md) and [contribution guide](CONTRIBUTING.md).
