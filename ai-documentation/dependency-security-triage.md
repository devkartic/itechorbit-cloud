# Dependency security triage — 23 December 2026

## Remediation result

Compatible updates are now applied in `composer.lock` and `package-lock.json`. Final Composer and npm audits report **zero known advisories**. Composer resolution changed 70 package identities/versions, including one newly required dependency; no existing package crossed a major version. Vite remains within its existing major constraint. The initial findings below are retained as audit history. This is not a guarantee against undisclosed vulnerabilities. See [verification](production-readiness-review.md).

`composer audit --locked --format=json` reports 116 advisories affecting 19 locked packages: 115 advisories across 18 runtime packages and one advisory for development-only Pint. Registry matches identify affected versions; exploitability in this application is not established. No package versions or lockfiles were changed.

| Package | Locked version | Scope | Advisory severities |
| --- | --- | --- | --- |
| guzzlehttp/guzzle | 8.3.1 | runtime | high: 1, low: 3, medium: 2 |
| laravel/fortify | v1.41.0 | runtime | low: 1, medium: 1 |
| laravel/framework | v13.39.0 | runtime | high: 1, low: 3, medium: 24 |
| laravel/pint | v1.32.1 | development | medium: 1 |
| league/commonmark | 2.10.4 | runtime | low: 1, medium: 3 |
| nesbot/carbon | 3.15.1 | runtime | medium: 2 |
| predis/predis | v3.7.0 | runtime | low: 2 |
| smalot/pdfparser | v2.13.1 | runtime | high: 2 |
| spomky-labs/cbor-php | 3.4.2 | runtime | high: 1 |
| spomky-labs/pki-framework | 1.6.3 | runtime | high: 5, medium: 7 |
| symfony/error-handler | v7.4.20 | runtime | medium: 1 |
| symfony/http-foundation | v7.4.21 | runtime | high: 3, low: 2, medium: 8 |
| symfony/http-kernel | v7.4.21 | runtime | high: 2, low: 1, medium: 5 |
| symfony/mailer | v7.4.19 | runtime | low: 1, medium: 3 |
| symfony/mime | v7.4.22 | runtime | high: 3, low: 1, medium: 1 |
| symfony/routing | v7.4.21 | runtime | low: 1, medium: 5 |
| symfony/serializer | v7.4.21 | runtime | high: 7, medium: 4 |
| vlucas/phpdotenv | v5.8.0 | runtime | low: 2 |
| web-auth/webauthn-lib | 5.3.9 | runtime | high: 1, low: 2, medium: 3 |

## Remediation order

1. PDF ingestion: review both PDF-parser high-severity advisories against the extractor process. Existing 2 MiB input cap, 96 MiB process memory cap, 15-second wall timeout and restricted process environment reduce exposure but do not replace patched dependencies.
2. Public HTTP and authentication: prioritize Laravel/Fortify, Symfony HTTP foundation/kernel/routing and Guzzle. Inspect advisory prerequisites against proxy configuration, authentication routes and outbound crawling. Do not infer that every affected library feature is reachable.
3. WebAuthn/PKI/CBOR, serializer, MIME/mail and Markdown: inspect the enabled call paths and upstream fixed versions before remediation. Presence in the runtime dependency tree does not prove feature use.
4. Carbon, Redis client, dotenv and development Pint: include in compatible update planning; keep production and development risk separate.

For each update, inspect upstream release notes and fixed constraints, run a targeted Composer dry-run with dependencies, reject major-version changes, then validate lock/platform requirements, authentication/MFA, tenant isolation, PDF ingestion, outbound crawling and the guarded MariaDB suite. No upgrade is included in this triage increment. Composer itself also reported that the installed CLI is missing security fixes; update the local tool separately through its managed installation path.

## High-severity upstream references
- **guzzlehttp/guzzle**: [Proxy request header used as the HTTP proxy on CLI application servers in guzzlehttp/guzzle](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw) — affected: `>=7.0.0,<7.19.1|>=8.0.0,<8.8.1`.
- **laravel/framework**: [Numeric validation can exhaust resources via extreme exponent input](https://github.com/laravel/framework/security/advisories/GHSA-c25c-x5r7-2v5m) — affected: `<12.74.0|>=13.0.0,<13.44.1`.
- **smalot/pdfparser**: [Denial of service: endless recursion in Form::getText() with a self-invoking form XObject](https://github.com/smalot/pdfparser/security/advisories/GHSA-2fjp-6r8q-fg35) — affected: `<=2.14.0`.
- **smalot/pdfparser**: [Quadratic-time denial of service in PDFObject::formatContent()](https://github.com/smalot/pdfparser/security/advisories/GHSA-4w9h-57gf-h3px) — affected: `<2.14.0`.
- **spomky-labs/cbor-php**: [Multi-dimensional array tags (40, 1040) let a few kilobytes exhaust memory, inside decode() through a map key](https://github.com/Spomky-Labs/cbor-php/security/advisories/GHSA-38w6-mw8w-m6fx) — affected: `>=3.4.0,<3.4.3`.
- **spomky-labs/pki-framework**: [Distinguished name comparison is still defeated by TeletexString, by attribute types without a matching rule, and by gaps in the RFC 4518 mapping](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-xmjr-hx87-4x33) — affected: `>=1.0.0,<1.6.4`.
- **spomky-labs/pki-framework**: [Path building compares names before checking signatures, at a cost of seconds for a few kilobytes of unsigned certificates](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-73xv-r2ch-g9rg) — affected: `>=1.0.0,<1.6.4`.
- **spomky-labs/pki-framework**: [Name constraints are still evaded by URIs whose host other parsers read differently, and by wildcard dNSNames under an excluded subtree](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-7mch-3x43-w5pp) — affected: `>=1.0.0,<1.6.4`.
- **spomky-labs/pki-framework**: [Decoding and re-encoding ASN.1 numbers is still super-linear, so a few kilobytes of unauthenticated certificate cost tens of seconds of CPU](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-6g3r-wqc4-gmgg) — affected: `>=1.0.0,<1.6.4`.
- **spomky-labs/pki-framework**: [PEM parsing still backtracks super-linearly on runs of line breaks, so 10 KB of text costs about 3 s of CPU below the stock backtrack limit](https://github.com/Spomky-Labs/pki-framework/security/advisories/GHSA-q69f-pmfg-rrcf) — affected: `>=1.0.0,<1.6.4`.
- **symfony/http-foundation**: [CVE-2026-149628: Parameter Names That PHP Reads Differently Let Clients Change URIs Signed by UriSigner](https://symfony.com/cve-2026-149628) — affected: `>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/http-foundation**: [CVE-2026-151726: PdoSessionHandler Drops the TLS Options of PostgreSQL URLs, Sending the Password in Clear to an Attacker on the Network Path](https://symfony.com/cve-2026-151726) — affected: `>=3.4.5,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/http-foundation**: [CVE-2026-149603: Crafted Multipart Requests Make FileBag Create Uploaded Files That Point to Any Server File](https://symfony.com/cve-2026-149603) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/http-kernel**: [CVE-2026-149617: HttpCache Processes ESI Tags Found in CDATA Sections, Letting Clients Exhaust the Server or Inject Markup](https://symfony.com/cve-2026-149617) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/http-kernel**: [CVE-2026-133743: Inline Fragments Let Untrusted Forwarded Headers Change the URLs of asset() and absolute_url(): Incomplete Fix for CVE-2026-123339](https://symfony.com/cve-2026-133743) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.57|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.51|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.24|>=8.0.0,<8.1.0|>=8.1.0,<8.1.12`.
- **symfony/mime**: [CVE-2026-149606: Long Runs of White Space in Email Headers Make Mime Take Quadratic Time](https://symfony.com/cve-2026-149606) — affected: `>=5.4.45,<5.4.59|>=6.4.13,<6.4.53|>=7.1.6,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/mime**: [CVE-2026-149604: Invalid UTF-8 in an Email Header Makes Mime Exhaust the Memory of the Process](https://symfony.com/cve-2026-149604) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/mime**: [CVE-2026-149605: Crafted Display Names Make Mime Backtrack for Seconds When Rendering an Email](https://symfony.com/cve-2026-149605) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/serializer**: [CVE-2026-151725: Nested Union Types Make the Serializer Denormalize the Same Values Again, in Exponential Time](https://symfony.com/cve-2026-151725) — affected: `>=5.4.7,<5.4.59|>=6.0.7,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/serializer**: [CVE-2026-149611: XmlEncoder Lets libxml Process Document Types Before Refusing Them, Exhausting Memory Outside memory_limit or CPU Time](https://symfony.com/cve-2026-149611) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/serializer**: [CVE-2026-149609: Overlapping Flat and Nested CSV Headers Make CsvEncoder Allocate a Large String for Each Row](https://symfony.com/cve-2026-149609) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.59|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/serializer**: [CVE-2026-149614: Collecting Denormalization Errors Makes the Serializer Denormalize Constructor Arguments Again, in Exponential Time](https://symfony.com/cve-2026-149614) — affected: `>=5.4.23,<5.4.59|>=6.2.10,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.53|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.27|>=8.0.0,<8.1.0|>=8.1.0,<8.1.15|>=8.2.0,<8.2.2`.
- **symfony/serializer**: [CVE-2026-133761: CsvEncoder Nests Rows Once per Key Separator of a Header, Letting a Small CSV Payload Crash PHP](https://symfony.com/cve-2026-133761) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.57|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.51|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.24|>=8.0.0,<8.1.0|>=8.1.0,<8.1.12`.
- **symfony/serializer**: [DataUriNormalizer Opens Data URIs With a Non-Lowercase Scheme as Local Files, Letting a Client Read Any Server File](https://github.com/symfony/symfony/security/advisories/GHSA-pxj9-jh84-vhm5) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.56|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.50|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.23|>=8.0.0,<8.1.0|>=8.1.0,<8.1.11`.
- **symfony/serializer**: [CVE-2026-118515: The Serializer Builds UploadedFile Objects From Request Data, Letting a Client Point an Upload at Any Server File](https://symfony.com/cve-2026-118515) — affected: `>=2.0.0,<3.0.0|>=3.0.0,<4.0.0|>=4.0.0,<5.0.0|>=5.0.0,<5.1.0|>=5.1.0,<5.2.0|>=5.2.0,<5.3.0|>=5.3.0,<5.4.0|>=5.4.0,<5.4.56|>=6.0.0,<6.1.0|>=6.1.0,<6.2.0|>=6.2.0,<6.3.0|>=6.3.0,<6.4.0|>=6.4.0,<6.4.50|>=7.0.0,<7.1.0|>=7.1.0,<7.2.0|>=7.2.0,<7.3.0|>=7.3.0,<7.4.0|>=7.4.0,<7.4.23|>=8.0.0,<8.1.0|>=8.1.0,<8.1.11`.
- **web-auth/webauthn-lib**: [Attestation certificates sent as PEM text allow forged packed/TPM attestations and an unauthenticated denial of service](https://github.com/web-auth/webauthn-framework/security/advisories/GHSA-c9p6-r72h-rp3x) — affected: `>=4.0.0,<5.3.13`.


```mermaid
flowchart LR
    Lock[Locked dependency versions] --> Audit[Registry advisory matches]
    Audit --> Scope[Runtime or development classification]
    Scope --> Reach[Review application call paths and prerequisites]
    Reach --> Plan[Compatible update dry run and release review]
    Plan --> Tests[Isolated workflow regression tests]
    Tests --> Review[Review before production deployment]
```
