<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\S3\S3Client;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\AnchorProvider;
use DateTimeInterface;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Anchors a checkpoint by writing its digest to an S3 Object Lock (WORM) object
 * in an independent trust domain. anchor() PutObjects the digest under a
 * COMPLIANCE/GOVERNANCE retention, to <prefix>/<checkpoint id>.digest;
 * verify() checks every version of that key, and when the first one was
 * written. A rewritten + re-signed checkpoint that keeps its id (which passes
 * offline verification) still FAILS --anchors, because the first version holds
 * the original digest and Object Lock keeps it.
 *
 * Config keys (in chronicle.anchoring.providers.<name>):
 *    bucket       - Object-Lock-enabled bucket (required)
 *    prefix       - key prefix (optional, default 'chronicle/anchors')
 *    mode         - 'GOVERNANCE' (default) or 'COMPLIANCE'
 *    retain_days  - retention in days, an int or a string of digits such as
 *                   a value from env() (optional, default 3650)
 *    max_delay_days - how many days after its checkpoint an anchor may be
 *                   written and still verify (optional, default 7)
 */
class S3ObjectLockAnchor implements AnchorProvider
{
    /** How many days after its checkpoint an anchor may be written, by default. */
    public const DEFAULT_MAX_DELAY_DAYS = 7;

    /**
     * How much earlier than its checkpoint an anchor may be dated. S3 takes
     * requests from clocks up to 15 minutes off, and the PHP SDK does not
     * correct for it, so the app's clock can be that far ahead of S3's.
     */
    protected const CLOCK_SKEW_SECONDS = 900;

    /** A digest is 64 bytes: read one more, to tell a longer body apart. */
    protected const READ_RANGE = 'bytes=0-64';

    /** More versions than this under one key, and the anchor fails. Retries leave a few. */
    protected const MAX_VERSIONS = 10;

    protected string $bucket;

    protected string $prefix;

    /** @var 'COMPLIANCE'|'GOVERNANCE' */
    protected string $mode;

    protected int $retainDays;

    protected int $maxDelayDays;

    protected S3Client $s3;

    /**
     * @param  array{bucket?: string|null, prefix?: string|null, mode?: string|null, retain_days?: int|string|null, max_delay_days?: int|string|null}  $config
     */
    public function __construct(array $config, S3Client $client)
    {
        $bucket = $config['bucket'] ?? null;

        if (! is_string($bucket) || $bucket === '') {
            throw new InvalidArgumentException(
                'Missing bucket for S3ObjectLockAnchor - provide an Object-Lock-enabled bucket name.'
            );
        }

        $prefix = $config['prefix'] ?? null;
        $mode = $config['mode'] ?? null;
        $retain = $config['retain_days'] ?? null;

        $this->bucket = $bucket;
        $this->prefix = is_string($prefix) && $prefix !== '' ? trim($prefix, '/') : 'chronicle/anchors';
        $this->mode = $mode === 'COMPLIANCE' ? 'COMPLIANCE' : 'GOVERNANCE';
        $this->retainDays = self::parseDays($retain) ?? 3650;
        $this->maxDelayDays = self::parseDays($config['max_delay_days'] ?? null) ?? self::DEFAULT_MAX_DELAY_DAYS;
        $this->s3 = $client;
    }

    public function name(): string
    {
        return 's3-object-lock';
    }

    /**
     * The bucket anchors are written to.
     */
    public function bucket(): string
    {
        return $this->bucket;
    }

    /**
     * The retention mode anchors are locked in, after the default.
     *
     * @return 'COMPLIANCE'|'GOVERNANCE'
     */
    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * The key prefix anchors are written under.
     */
    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * How many days after its checkpoint an anchor may be written and still
     * verify, after the default.
     */
    public function maxDelayDays(): int
    {
        return $this->maxDelayDays;
    }

    /**
     * How many days anchors are locked for, after the default.
     */
    public function retainDays(): int
    {
        return $this->retainDays;
    }

    /**
     * The days a retain_days or max_delay_days value asks for: a whole number above 0, as an int
     * or as a string of digits, the way env() returns it. Null for anything
     * else, which means the default.
     *
     * @internal Also used by S3ObjectLockDoctorCheck, to warn about a value it does not take.
     */
    public static function parseDays(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
        // An anchor written after the window is locked and never verifies, so
        // it would look like tampering. Refuse it: the anchor row stays failed.
        if (now()->getTimestamp() > $checkpoint->created_at->getTimestamp() + $this->maxDelayDays * 86_400) {
            throw new RuntimeException("Checkpoint $checkpoint->id was created more than $this->maxDelayDays days ago, so an anchor written now would not verify (max_delay_days). If anchoring was down longer than that, raise max_delay_days and run chronicle:anchor:retry again.");
        }

        $digest = CheckpointDigest::for($checkpoint);
        $key = $this->objectKey($checkpoint);
        $retainUntil = now()->addDays($this->retainDays)->toImmutable();

        $result = $this->s3->putObject([
            'Bucket' => $this->bucket,
            'Key' => $key,
            'Body' => $digest,
            'ContentType' => 'text/plain',
            'ObjectLockMode' => $this->mode,
            'ObjectLockRetainUntilDate' => $retainUntil->format(DATE_ATOM),
        ]);

        $etag = $result['ETag'] ?? null;
        $versionId = $result['VersionId'] ?? null;

        if (! is_string($etag) || ! is_string($versionId)) {
            // PutObject succeeded, so the object is in the bucket: name its key.
            // A missing VersionId almost always means versioning is off; a missing
            // ETag points at the store or a proxy, so say which one it was.
            $missing = implode(' and no ', array_keys(array_filter(
                ['ETag' => $etag, 'VersionId' => $versionId],
                fn (mixed $value): bool => ! is_string($value),
            )));

            throw new RuntimeException("S3 PutObject to '$this->bucket/$key' returned no $missing (is Object Lock + versioning enabled on the bucket?). Run php artisan chronicle:doctor (Chronicle 1.18 or later) to check the bucket.");
        }

        return new AnchorReceipt(
            provider: $this->name(),
            reference: "$this->bucket/$key@$versionId",
            proof: $etag,
            anchoredAt: now()->toImmutable(),
        );
    }

    /**
     * Passes only when the receipt names a version of the checkpoint's own key
     * in the configured bucket, every version of that key holds the
     * checkpoint's digest under a lock, and the first one was written within
     * max_delay_days of the checkpoint (GHSA-qw6r-rhgq-5g5v).
     *
     * Object Lock keeps every version, but does not stop new ones: someone who
     * rewrites the ledger and can write to the bucket adds a version holding
     * the new digest. The first version still holds the original digest.
     *
     * IAM: s3:ListBucketVersions on the bucket, s3:GetObject and
     * s3:GetObjectVersion on its objects. Without them it fails.
     */
    public function verify(Checkpoint $checkpoint, AnchorReceipt $receipt): bool
    {
        if ($receipt->reference === null) {
            return false;
        }

        $at = strrpos($receipt->reference, '@');
        if ($at === false) {
            return false;
        }

        $bucketKey = substr($receipt->reference, 0, $at);
        $versionId = substr($receipt->reference, $at + 1);
        $key = $this->objectKey($checkpoint);

        // Only the configured bucket and the checkpoint's own key: the stored
        // reference can be rewritten too.
        if ($bucketKey !== "$this->bucket/$key" || $versionId === '') {
            return false;
        }

        $versions = $this->versionsOf($key);

        if ($versions === null || ! isset($versions[$versionId])) {
            return false;
        }

        $created = $checkpoint->created_at->getTimestamp();
        $first = min($versions);

        if ($first < $created - self::CLOCK_SKEW_SECONDS || $first > $created + $this->maxDelayDays * 86_400) {
            return false;
        }

        $digest = CheckpointDigest::for($checkpoint);

        foreach (array_keys($versions) as $id) {
            $etag = $this->lockedDigestEtag($key, (string) $id, $digest);

            if ($etag === null) {
                return false;
            }

            if ($id === $versionId && $receipt->proof !== null && ! hash_equals($receipt->proof, $etag)) {
                return false;
            }
        }

        return true;
    }

    /**
     * When each version of the key was written, by version id. Null when they
     * can't be listed, or when there are more than an anchor can have.
     *
     * @return array<string, int>|null
     */
    protected function versionsOf(string $key): ?array
    {
        $versions = [];

        try {
            $pages = $this->s3->getPaginator('ListObjectVersions', ['Bucket' => $this->bucket, 'Prefix' => $key]);

            foreach ($pages as $page) {
                /** @var mixed $listed */
                $listed = $page['Versions'] ?? [];

                foreach (is_array($listed) ? $listed : [] as $version) {
                    if (! is_array($version)) {
                        return null;
                    }

                    // The prefix also matches longer keys. S3 lists keys in
                    // byte order, so the exact key comes first: the first
                    // other key ends its versions.
                    if (($version['Key'] ?? null) !== $key) {
                        return $versions;
                    }

                    $id = $version['VersionId'] ?? null;
                    $modified = $version['LastModified'] ?? null;

                    if (! is_string($id) || ! $modified instanceof DateTimeInterface) {
                        return null;
                    }

                    $versions[$id] = $modified->getTimestamp();

                    if (count($versions) > self::MAX_VERSIONS) {
                        return null;
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return $versions;
    }

    /**
     * The ETag of a version that holds the digest under a lock, else null.
     */
    protected function lockedDigestEtag(string $key, string $versionId, string $digest): ?string
    {
        try {
            $result = $this->s3->getObject([
                'Bucket' => $this->bucket,
                'Key' => $key,
                'VersionId' => $versionId,
                // Not the whole body: a huge version may have been written here.
                'Range' => self::READ_RANGE,
            ]);
        } catch (Throwable) {
            return null;
        }

        $body = $result['Body'];
        $stored = $body instanceof StreamInterface ? (string) $body : (is_string($body) ? $body : '');

        if (! hash_equals($digest, $stored)) {
            return null;
        }

        $mode = $result['ObjectLockMode'] ?? null;
        $retainUntil = $result['ObjectLockRetainUntilDate'] ?? null;
        $etag = $result['ETag'] ?? null;

        if (! is_string($mode) || $mode === '' || $retainUntil === null || ! is_string($etag)) {
            return null;
        }

        return $etag;
    }

    protected function objectKey(Checkpoint $checkpoint): string
    {
        return $this->prefix.'/'.$checkpoint->id.'.digest';
    }
}
