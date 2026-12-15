# Chronicle S3 Object Lock Anchor

[![Tests](https://github.com/laravel-chronicle/anchor-s3/actions/workflows/run-tests.yml/badge.svg)](https://github.com/laravel-chronicle/anchor-s3/actions/workflows/run-tests.yml)
[![PHPStan](https://github.com/laravel-chronicle/anchor-s3/actions/workflows/phpstan.yml/badge.svg)](https://github.com/laravel-chronicle/anchor-s3/actions/workflows/phpstan.yml)
[![Latest Version](https://img.shields.io/packagist/v/laravel-chronicle/anchor-s3.svg)](https://packagist.org/packages/laravel-chronicle/anchor-s3)
[![Total Downloads](https://img.shields.io/packagist/dt/laravel-chronicle/anchor-s3.svg)](https://packagist.org/packages/laravel-chronicle/anchor-s3)
[![License](https://img.shields.io/packagist/l/laravel-chronicle/anchor-s3.svg)](LICENSE)

An [S3 Object Lock](https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-lock.html) (WORM) anchoring adapter for [`laravel-chronicle/core`](https://github.com/laravel-chronicle/core).

It writes each checkpoint's digest - `sha256(id . chain_hash . created_at)` - to a **locked, versioned** S3 object in an independent trust domain. Even an attacker who rewrites the ledger and re-signs every checkpoint with a valid key still cannot alter the locked object, so `chronicle:verify --anchors` fails on the tampered checkpoint. The proof lives somewhere your application cannot reach, and therefore cannot quietly rewrite.

## Installation

```bash
composer require laravel-chronicle/anchor-s3
```

The package auto-registers `AnchorS3ServiceProvider`. Each provider on `S3ObjectLockAnchor` gets its own `Aws\S3\S3Client`, from `AWS_DEFAULT_REGION` and the standard AWS credential chain, with the provider's `client` options over them (see [Registration](#registration)). The package does not bind `Aws\S3\S3Client` for your application: other code that resolves it doesn't get the anchor's client, and an `S3Client` your application or another package binds is not used for anchors.

The client waits at most 2 seconds for a connection to S3 and 5 seconds for a whole request. Without a limit, an S3 call that hangs would block a queue worker, `chronicle:verify --anchors` or `chronicle:doctor`. Change them with:

```dotenv
CHRONICLE_S3_ANCHOR_CONNECT_TIMEOUT=2
CHRONICLE_S3_ANCHOR_TIMEOUT=5
```

- Decimals are fine. `0` turns a timeout off. An empty value means the default. Anything else, a negative number included, stops the client from being built, and `chronicle:doctor` names the setting.
- The SDK retries a failed call, so one call can take a few times the timeout.
- To build the clients yourself, bind `Chronicle\AnchorS3\S3ClientFactory` in your `AppServiceProvider` to a subclass whose `make()` returns your client. The timeouts then come from your client.

## Choosing a retention mode

Object Lock has two retention modes, and the choice has consequences that are easy to underestimate. Read this before you create a bucket.

- **GOVERNANCE** - a principal holding `s3:BypassGovernanceRetention` can shorten or remove retention. This is the mode to start with, and the only mode you should use while you are evaluating the package or running anything you might want to clean up.
- **COMPLIANCE** - retention cannot be shortened or removed by *anyone*, including the AWS account root user, until it expires. This is what a regulated, production deployment wants: it is the mode that makes the WORM guarantee absolute. It is also, for exactly that reason, a mode you must not point at a test or throwaway bucket. An object written with a ten-year COMPLIANCE retention is billable and undeletable for ten years, with no support path that reverses it.

**Start with GOVERNANCE and short retention. Move to COMPLIANCE deliberately, once you know the bucket is the one you mean.** Note that the adapter defaults to `GOVERNANCE` when `mode` is unset or unrecognized.

## Bucket setup (one-time)

Object Lock requires a **versioned** bucket created with Object Lock enabled. The example below uses GOVERNANCE, which is the right choice for getting started:

```bash
aws s3api create-bucket \
  --bucket my-chronicle-anchors \
  --object-lock-enabled-for-bucket \
  --region eu-west-1 \
  --create-bucket-configuration LocationConstraint=eu-west-1
```

You can set a default retention rule on the bucket, but the adapter applies per-object retention on every write, so this is optional. If you do set one for a production bucket in COMPLIANCE mode, be certain the bucket is the one you intend:

```bash
# Production only. COMPLIANCE retention on these objects cannot be removed by anyone
# until it expires. Do not run this against a bucket you might want to delete.
aws s3api put-object-lock-configuration \
  --bucket my-chronicle-anchors \
  --object-lock-configuration '{"ObjectLockEnabled":"Enabled","Rule":{"DefaultRetention":{"Mode":"COMPLIANCE","Days":3650}}}'
```

## Registration

Enable anchoring and register the provider in your published `config/chronicle.php`:

```php
'anchoring' => [
    'enabled' => true,
    'providers' => [
        's3-object-lock' => [
            'provider' => \Chronicle\AnchorS3\S3ObjectLockAnchor::class,
            'bucket' => env('CHRONICLE_S3_ANCHOR_BUCKET'),
            'prefix' => 'chronicle/anchors',   // optional (default 'chronicle/anchors')
            'mode' => 'GOVERNANCE',            // 'GOVERNANCE' or 'COMPLIANCE'; unset defaults to GOVERNANCE
            'retain_days' => env('CHRONICLE_S3_ANCHOR_RETAIN_DAYS', 3650), // optional; defaults to 3650
            'client' => [                      // optional: any Aws\S3\S3Client option
                'region' => env('CHRONICLE_S3_ANCHOR_REGION', 'eu-central-1'),
            ],
        ],
    ],
],
```

`retain_days` takes an int or a string of digits, so a value from `env()` works (anchor-s3 1.2.0 or later; before, a string fell back to 3650 days). Anything else, such as `0` or `36.5`, means the default.

`client` (anchor-s3 1.2.0 or later) takes any `Aws\S3\S3Client` constructor option, over the defaults: `region` for a bucket in another region than `AWS_DEFAULT_REGION`, `credentials` for an account of its own, `endpoint` for an S3-compatible store, or `http` timeouts. Providers with the same plain options share a client.

New checkpoints are then anchored automatically. You can also anchor on demand and attest stored anchors with the Chronicle Artisan commands - see the [documentation](https://laravel-chronicle.dev/docs/artisan-commands) for the current command set, since those commands live in the core package.

## Checking the setup

With Chronicle 1.18 or later, `php artisan chronicle:doctor` also checks each provider on `S3ObjectLockAnchor`, under the heading "S3 Object Lock":

```text
S3 Object Lock
  ✓ Bucket my-chronicle-anchors (s3-object-lock) can be reached
  ✓ Versioning is on for my-chronicle-anchors
  ✗ Object Lock is off for my-chronicle-anchors
    Once versioning is on, turn it on: aws s3api put-object-lock-configuration --bucket my-chronicle-anchors --object-lock-configuration '{"ObjectLockEnabled":"Enabled"}'.
  ✓ s3-object-lock locks anchors in GOVERNANCE mode for 3650 days
```

- **Reachable** - the bucket exists and the credentials can read it. If not, the two checks after it are skipped.
- **Versioning** and **Object Lock** - both must be on, or S3 refuses the anchor.
- **Retention** - the mode and days the provider locks anchors with. It warns when `mode` or `retain_days` is set to a value the provider does not take, and so falls back to the default: a lowercase `compliance`, or a `retain_days` that is not a whole number above 0.

It makes two read calls per bucket and writes nothing, so it can run in a deploy script. It checks nothing while anchoring is off.

## Required IAM actions

On the anchor bucket (both the bucket ARN and `arn:aws:s3:::my-chronicle-anchors/*`):

| Action                  | Used by    | Why                                    |
|-------------------------|------------|----------------------------------------|
| `s3:PutObject`          | `anchor()` | Write the digest object                |
| `s3:PutObjectRetention` | `anchor()` | Apply per-object Object Lock retention |
| `s3:GetObject`          | `verify()` | Re-read the exact object version       |
| `s3:GetObjectVersion`   | `verify()` | Read by `VersionId`                    |
| `s3:GetObjectRetention` | `verify()` | Confirm lock metadata is present       |

For `chronicle:doctor`, also on the bucket ARN:

| Action                                | Why                          |
|---------------------------------------|------------------------------|
| `s3:GetBucketVersioning`              | Check that versioning is on  |
| `s3:GetBucketObjectLockConfiguration` | Check that Object Lock is on |

Grant **no** `s3:DeleteObject*`. Anchors are write-once by design, and withholding delete permission is a second layer of defense behind the lock itself.

## How it works

- `anchor()` issues a single `PutObject` carrying the digest plus `ObjectLockMode` and `ObjectLockRetainUntilDate`. The receipt records `reference = "bucket/key@versionId"` and `proof = ETag`.
- `verify()` reads that exact version and passes only if the stored bytes equal the recomputed digest, lock metadata is present, and the ETag matches the receipt.

Because the retention headers travel on the same `PutObject` that writes the object, S3 rejects the write outright against a bucket without Object Lock - so a misconfigured bucket fails loudly and leaves nothing behind, rather than silently storing a deletable object that could be mistaken for a real anchor.

`verify()` performs one S3 read; it is deliberately **not** offline, unlike the core RFC 3161 anchor. That single network read is the price of an independent, account-isolated trust domain, and it is the point of this adapter.

## Testing

The suite has three tiers. Only the first runs by default, and it needs nothing installed beyond the package's own dev dependencies.

```bash
composer test:unit       # unit tier: mocked S3, no Docker, no AWS, no network
composer test:localstack # LocalStack tier: needs Docker
composer test:aws        # real-AWS tier: opt-in, needs an AWS account
composer test:types      # PHPStan level 10
```

- **Unit** - verifies the adapter forms the right requests and handles responses and errors. This is what a first-time contributor runs; `composer install && composer test:unit` should be green with no further setup.
- **LocalStack** - runs the adapter against a real S3 API surface to catch request-shape and SDK regressions. Bring it up with `docker compose up -d localstack`. Note that LocalStack emulates the Object Lock *API* but does not *enforce* immutability, so this tier proves the conversation is correct, not that objects are actually locked.
- **Real AWS** - the only tier that proves the core guarantee: it anchors an object and confirms the object cannot be deleted. It is **GOVERNANCE-only by hard rule** - the suite refuses to run if the configured retention mode is anything else, precisely so a test can never create a COMPLIANCE object. See [CONTRIBUTING.md](CONTRIBUTING.md) for the bucket and IAM setup it expects.

## License

MIT. See [LICENSE](LICENSE)
