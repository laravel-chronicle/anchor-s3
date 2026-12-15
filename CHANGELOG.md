# Changelog

All notable changes to `laravel-chronicle/anchor-s3` are documented here.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

---

## [1.2.0] - 2026-12-15

### Security
- `verify()` read the bucket, key and version from the stored anchor row and checked only that one version. Someone who rewrote the ledger with a valid signing key and could write to S3 added a new version (or key, or bucket) holding the new digest and pointed the row at it, and `chronicle:verify --anchors` passed. `verify()` now accepts only the configured bucket and the checkpoint's own key, requires every version of the key to hold the digest under a lock, and requires the first one to have been written within `max_delay_days` (default 7) of the checkpoint. `anchor()` refuses a checkpoint older than `max_delay_days`, whose anchor would never verify. Low severity, [GHSA-qw6r-rhgq-5g5v](https://github.com/laravel-chronicle/anchor-s3/security/advisories/GHSA-qw6r-rhgq-5g5v), #32. **Needs `s3:ListBucketVersions`**: without it every S3 anchor fails verification.
- With Chronicle 1.20, the bucket is checked by checkpoint id instead of the anchor row. A row set to `failed` or `pending`, or deleted, skipped the S3 anchor, and a rewrite passed on the other providers' rows ([GHSA-r6xh-rq3p-q94f](https://github.com/laravel-chronicle/core/security/advisories/GHSA-r6xh-rq3p-q94f), #32).

### Added
- Checks for `chronicle:doctor` (Chronicle 1.18 or later): for each provider on `S3ObjectLockAnchor`, that its bucket can be reached and has versioning and Object Lock on, and the retention it locks anchors with. It warns about a `mode` or `retain_days` the provider does not take. Read calls only; needs `s3:GetBucketVersioning` and `s3:GetBucketObjectLockConfiguration`. Fixes #4.
- `S3ObjectLockAnchor::bucket()`, `mode()` and `retainDays()`, the values the provider uses after its defaults.
- With Chronicle 1.20, `chronicle:verify --anchors` also lists the prefix and fails on an anchor whose checkpoint is gone. One prefix now holds the anchors of one ledger; list checkpoints lost in a database restore in `missing_checkpoints` (#32).
- `max_delay_days` provider setting (default 7): how many days after its checkpoint an anchor may be written and still verify. `S3ObjectLockAnchor::prefix()` and `maxDelayDays()` (#32).
- `chronicle:doctor` checks that anchor versions can be listed (`s3:ListBucketVersions`), and reports `max_delay_days` (#32).
- A `client` provider setting: `Aws\S3\S3Client` options for that provider's client, such as `region`, `credentials` or `endpoint`, over the defaults. `S3ObjectLockAnchor::client()` returns the client. `Chronicle\AnchorS3\S3ClientFactory` builds the clients; bind a subclass to build them yourself. Fixes #30.
- Connect and request timeouts on the default `S3Client`: 2 and 5 seconds, set with `CHRONICLE_S3_ANCHOR_CONNECT_TIMEOUT` and `CHRONICLE_S3_ANCHOR_TIMEOUT` (`0` turns one off). Before, an S3 call that hung blocked its caller with no limit. Fixes #23.

### Changed
- Requires `laravel-chronicle/core` ^1.20 (was ^1.11): `S3ObjectLockAnchor` implements its `IndexedAnchorProvider`, with `verifyStored()` and `anchoredCheckpointIds()` (#32).
- The package no longer binds `Aws\S3\S3Client` for the whole application. Each anchor gets its own client from `S3ClientFactory`, and `chronicle:doctor` checks each bucket with the client of its provider. Before, any code that resolved `S3Client` got the anchor's client and its 5 second timeout, and an `S3Client` bound by another package registered later was used for anchors. **Upgrade:** if your application re-bound `Aws\S3\S3Client` to configure the anchor's client, that binding is no longer used for anchors: move its options to the provider's `client` setting, or bind `S3ClientFactory`. Fixes #30.
- The exception thrown when S3 PutObject returns no ETag or VersionId now names the object key next to the bucket, and says which of the two was missing. It also points at `chronicle:doctor`. Fixes #11.
- `retain_days` now also takes a string of digits, such as a value from `env()`. Before, `'365'` fell back to 3650 days without an error; now new anchors are locked for 365 days. If your config passes `retain_days` as a string, check that it is the retention you want. Anything that is not a whole number above 0 still means 3650. Fixes #24.

### CI
- Unit and LocalStack tests run on every pull request, with one required `CI passed` check (#13). Dependabot auto-merge waits for it (#14).
- The real-AWS tier signs in with GitHub OIDC instead of stored AWS keys (#15). Its missing-permission test proves its key works first, then accepts only `AccessDenied` (#19). It also runs the `chronicle:doctor` check against real S3 (#28), and writes a rewrite as a new version of an anchored key (#32).
- Tests pin the `prefix` and `retain_days` defaults (#20).

---

## [1.1.1] - 2026-10-28

### Fixed
- Include the affected bucket name in the exception message when S3 PutObject returns no ETag or VersionId. Fixes #5, thanks @halyna-tech (#9).

---

## [1.1.0] - 2026-07-15

### Added

- Three-tier test layout via Pest groups (`unit`, `localstack`, `aws`) with Composer scripts `test:unit` (zero-config default, excludes the network tiers), `test:localstack`, `test:aws`, and `test:all`. The default `composer test` still runs lint + types + unit only, so a first contribution needs no Docker, no AWS account, and no network.
- Real-AWS characterization tests documenting that anchoring against a bucket without Object Lock (or without versioning) leaves no deletable object at the target key - the refusal is enforced by AWS at `PutObject`, because the adapter sends retention on the same write. These tests fail loudly if a future change ever decouples retention from the write.
- LocalStack test tier (`composer test:localstack`) backed by a pinned `localstack/localstack:3.8.1` service in `docker-compose.yml`: verifies the S3 request/response conversation - object written to the expected key with the expected digest, Governance retention transmitted and echoed by the API, and error paths (missing bucket, unreachable endpoint) surfacing as thrown exceptions. Every test in the tier carries a header stating LocalStack does not enforce Object Lock, so no test here can be mistaken for validating immutability. The tier skips cleanly with an explanatory message when LocalStack is not reachable.
- Real-AWS test tier (`composer test:aws`) that validates the core immutability claim against live S3 Object Lock: anchoring an object and then asserting the object and its version cannot be deleted without the governance bypass, that Governance retention is recorded and readable, that a tampered checkpoint fails verification while the genuine one still passes, and that credentials lacking `s3:PutObjectRetention` fail loudly instead of writing an unprotected object. The tier is Governance-mode only - the bootstrap fails hard and writes nothing if `ANCHOR_S3_TEST_RETENTION_MODE` is not exactly `GOVERNANCE` - reads its bucket from `ANCHOR_S3_TEST_BUCKET` with no default, and cleans up in a `finally` so a failing assertion still tears the object down.
- CI runs the unit and LocalStack tiers on every push and pull request (including forks - no secrets needed), and the real-AWS tier only on push to `main` and a nightly schedule, gated, so it skips cleanly when AWS secrets are absent rather than producing red checks on external contributions.
- `.env.example` documenting every variable the network tiers read (LocalStack endpoint, AWS credentials/region, the no-default `ANCHOR_S3_TEST_BUCKET`, and the Governance-only `ANCHOR_S3_TEST_RETENTION_MODE`), and an updated `CONTRIBUTING.md` describing the three tiers, when a contributor needs each, the AWS bucket + scoped-IAM + lifecycle setup, and the full Governance-mode warning. `.env` is git-ignored.

### Changed

- **BREAKING (behavioral default): the default Object Lock retention mode is now `GOVERNANCE`, not `COMPLIANCE`.** An anchor configured without an explicit `mode` previously wrote objects under COMPLIANCE retention, which cannot be removed by anyone - including the account root user - until it expires; it now writes under GOVERNANCE retention, which a principal holding `s3:BypassGovernanceRetention` can lift. Any `mode` value other than the exact string `COMPLIANCE` resolves to `GOVERNANCE`, so an unrecognized value or typo fails safe toward the recoverable mode rather than the irreversible one. To keep the previous behavior, set `mode` to `COMPLIANCE` explicitly. Objects already written under COMPLIANCE in 1.0.0 are immutable and unaffected; only the mode applied to new, unconfigured anchors changes.

---

## [1.0.0] - 2026-06-09

### Added

- Package scaffolding: Composer metadata, PHPStan (level 10) + Pest/testbench tooling (`TestCase` booting core + the adapter, with shared `ref()` / `makeMockS3Client()` helpers), and an `AnchorS3ServiceProvider` that binds a default `Aws\S3\S3Client` singleton from environment configuration. Depends on `laravel-chronicle/core` and `aws/aws-sdk-php` only.
- `S3ObjectLockAnchor` implementing `Chronicle\Contracts\AnchorProvider` (`name()` = `s3-object-lock`), with `__construct(array $config, Aws\S3\S3Client $client)` validating a required `bucket` and accepting `prefix` / `mode` (COMPLIANCE default) / `retain_days` (3650 default).
- `S3ObjectLockAnchor::anchor()` writes `CheckpointDigest::for($checkpoint)` to `{prefix}/{checkpoint-id}.digest` via `PutObject` with `ObjectLockMode` + `ObjectLockRetainUntilDate`, returning a receipt whose `reference` is `bucket/key@versionId` and whose `proof` is the object ETag.
- `S3ObjectLockAnchor::verify()` re-reads the exact object version named in the receipt (`GetObject`), confirms the stored bytes equal the recomputed `CheckpointDigest`, confirms Object Lock metadata is present, and confirms the ETag matches the receipt proof. Network errors / missing objects verify as `false`.
- README documenting Object-Lock bucket setup, the minimal IAM action set (no delete), provider registration in `chronicle.anchoring.providers`, and the anchor/verify trust model.

---

### Security

- End-to-end coverage proves an S3-Object-Lock-anchored checkpoint passes `chronicle:verify --anchors` against a mocked S3 client, and (via the unit suite) that a rewritten checkpoint whose recomputed digest no longer matches the immutable object FAILS verification - external WORM storage defeats a full in-database compromise.

[Unreleased]: https://github.com/laravel-chronicle/anchor-s3/compare/1.1.0...HEAD
[1.1.0]: https://github.com/laravel-chronicle/anchor-s3/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/laravel-chronicle/anchor-s3/releases/tag/1.0.0
