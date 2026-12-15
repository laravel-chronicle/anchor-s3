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

anchor-s3 1.2 needs Chronicle 1.20 or later.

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
            'max_delay_days' => 7,             // optional; see "How it works"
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
  ✓ The anchor versions in my-chronicle-anchors can be listed
  ✓ s3-object-lock locks anchors in GOVERNANCE mode for 3650 days, and verifies anchors written up to 7 days after their checkpoint
```

- **Reachable** - the bucket exists and the credentials can read it. If not, the three checks after it are skipped.
- **Versioning** and **Object Lock** - both must be on, or S3 refuses the anchor.
- **Listing** - the credentials may list object versions, which `verify()` needs (`s3:ListBucketVersions`).
- **Retention** - the mode and days the provider locks anchors with, and its `max_delay_days`. It warns when `mode`, `retain_days` or `max_delay_days` is set to a value the provider does not take, and so falls back to the default: a lowercase `compliance`, or a number of days that is not a whole number above 0.

It makes three read calls per bucket and writes nothing, so it can run in a deploy script. It checks nothing while anchoring is off.

## Required IAM actions

On the anchor bucket (both the bucket ARN and `arn:aws:s3:::my-chronicle-anchors/*`):

| Action                  | Used by    | Why                                    |
|-------------------------|------------|----------------------------------------|
| `s3:PutObject`          | `anchor()` | Write the digest object                |
| `s3:PutObjectRetention` | `anchor()` | Apply per-object Object Lock retention |
| `s3:GetObject`          | `verify()` | Re-read the exact object version       |
| `s3:GetObjectVersion`   | `verify()` | Read by `VersionId`                    |
| `s3:GetObjectRetention` | `verify()` | Confirm lock metadata is present       |
| `s3:ListBucketVersions` | `verify()` | Find every version of the anchor's key (bucket ARN) |

`s3:ListBucketVersions` is needed since 1.2.0. Without it every S3 anchor fails verification.

For `chronicle:doctor`, also on the bucket ARN:

| Action                                | Why                          |
|---------------------------------------|------------------------------|
| `s3:GetBucketVersioning`              | Check that versioning is on  |
| `s3:GetBucketObjectLockConfiguration` | Check that Object Lock is on |

Grant **no** `s3:DeleteObject*`. Anchors are write-once by design, and withholding delete permission is a second layer of defense behind the lock itself.

## How it works

- `anchor()` issues a single `PutObject` carrying the digest plus `ObjectLockMode` and `ObjectLockRetainUntilDate`. The receipt records `reference = "bucket/key@versionId"` and `proof = ETag`.
- `verify()` passes only if:
  - the receipt names the configured bucket and the checkpoint's own key, `<prefix>/<checkpoint id>.digest`,
  - every version of that key holds the recomputed digest under a lock, and the receipt names one of them, with a matching ETag,
  - the first version was written no earlier than 15 minutes before the checkpoint's `created_at` (S3 takes requests from clocks up to 15 minutes off), and no later than `max_delay_days` (default 7) after it.

Object Lock keeps every version of a key, but it doesn't stop new ones. Someone who rewrites the ledger, re-signs it and can write to the bucket could add a version holding the new digest and point the anchor at it. The first version still holds the original digest, so the anchor fails. Checking only the receipt's version was not enough before 1.2.0 ([GHSA-qw6r-rhgq-5g5v](https://github.com/laravel-chronicle/anchor-s3/security/advisories/GHSA-qw6r-rhgq-5g5v)).

The time window ties each anchor to its checkpoint's date: an anchor only counts if it was written within `max_delay_days` of the checkpoint's `created_at`.

`anchor()` refuses a checkpoint older than `max_delay_days`, because the anchor would be locked and never verify. The anchor row then stays `failed`. If anchoring was down longer than the window, raise `max_delay_days` and run `chronicle:anchor:retry` again.

### The bucket is the record

Chronicle checks this provider from the bucket, not from its anchor rows:

- For each checkpoint, `chronicle:verify --anchors` looks up `<prefix>/<checkpoint id>.digest` and runs the checks above on it. A row set to `failed` or deleted changes nothing. A key with no version means the checkpoint was never anchored to S3, for example while S3 was down; Object Lock keeps every version, so that can't be faked.
- It also lists every anchor under the prefix, and fails with `anchor_without_checkpoint` on one whose checkpoint is gone. Chronicle never deletes checkpoints, so that means one was deleted outside it.

So:

- One prefix holds the anchors of one ledger. Give staging and production their own prefix or bucket.
- Keep `bucket` and `prefix` of a provider as they are. Anchors under an old bucket or prefix are not found: their checkpoints count as never anchored to S3.
- After restoring the database from a backup, the checkpoints made since the backup are gone, and their anchors are not. Check that they are the ones you expect, then list them in the provider's config:

```php
's3-object-lock' => [
    // ...
    'missing_checkpoints' => ['01JF...', '01JG...'],
],
```

The config is outside the database, so someone who can only write to the database can't add to it.

Because the retention headers travel on the same `PutObject` that writes the object, S3 rejects the write outright against a bucket without Object Lock - so a misconfigured bucket fails loudly and leaves nothing behind, rather than silently storing a deletable object that could be mistaken for a real anchor.

`verify()` makes one S3 list call and one read of the first 65 bytes per version of the key, usually one, and `chronicle:verify --anchors` lists the prefix once, one call per 1000 anchors; it is deliberately **not** offline, unlike the core RFC 3161 anchor. That network round trip is the price of an independent, account-isolated trust domain, and it is the point of this adapter.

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
