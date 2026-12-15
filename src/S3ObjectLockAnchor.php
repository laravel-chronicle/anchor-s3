<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\S3\S3Client;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Contracts\AnchorProvider;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Anchors a checkpoint by writing its digest to an S3 Object Lock (WORM) object
 * in an independent trust domain. anchor() PutObjects the digest under a
 * COMPLIANCE/GOVERNANCE retention; verify() re-reads that exact object version
 * and confirms the stored bytes equal the recomputed digest AND that lock
 * metadata is present - so a rewritten + re-signed checkpoint (which passes
 * offline verification) still FAILS --anchors, because its recomputed digest no
 * longer matches the immutable object.
 *
 * Config keys (in chronicle.anchoring.providers.<name>):
 *    bucket       - Object-Lock-enabled bucket (required)
 *    prefix       - key prefix (optional, default 'chronicle/anchors')
 *    mode         - 'GOVERNANCE' (default) or 'COMPLIANCE'
 *    retain_days  - retention in days, an int or a string of digits such as
 *                   a value from env() (optional, default 3650)
 */
class S3ObjectLockAnchor implements AnchorProvider
{
    protected string $bucket;

    protected string $prefix;

    /** @var 'COMPLIANCE'|'GOVERNANCE' */
    protected string $mode;

    protected int $retainDays;

    protected S3Client $s3;

    /**
     * @param  array{bucket?: string|null, prefix?: string|null, mode?: string|null, retain_days?: int|string|null}  $config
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
        $this->retainDays = self::parseRetainDays($retain) ?? 3650;
        $this->s3 = $client;
    }

    public function name(): string
    {
        return 's3-object-lock';
    }

    /**
     * The S3 client the provider reads and writes with.
     */
    public function client(): S3Client
    {
        return $this->s3;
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
     * How many days anchors are locked for, after the default.
     */
    public function retainDays(): int
    {
        return $this->retainDays;
    }

    /**
     * The days a retain_days value asks for: a whole number above 0, as an int
     * or as a string of digits, the way env() returns it. Null for anything
     * else, which means the default.
     *
     * @internal Also used by S3ObjectLockDoctorCheck, to warn about a value it does not take.
     */
    public static function parseRetainDays(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : null;
    }

    public function anchor(Checkpoint $checkpoint): AnchorReceipt
    {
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

        $slash = strpos($bucketKey, '/');
        if ($slash === false || $versionId === '') {
            return false;
        }

        $bucket = substr($bucketKey, 0, $slash);
        $key = substr($bucketKey, $slash + 1);

        try {
            $result = $this->s3->getObject([
                'Bucket' => $bucket,
                'Key' => $key,
                'VersionId' => $versionId,
            ]);
        } catch (Throwable) {
            return false;
        }

        $body = $result['Body'];
        $stored = $body instanceof StreamInterface ? (string) $body : (is_string($body) ? $body : '');

        if (! hash_equals(CheckpointDigest::for($checkpoint), $stored)) {
            return false;
        }

        $mode = $result['ObjectLockMode'] ?? null;
        $retainUntil = $result['ObjectLockRetainUntilDate'] ?? null;

        if (! is_string($mode) || $mode === '' || $retainUntil === null) {
            return false;
        }

        if ($receipt->proof !== null) {
            $etag = $result['ETag'] ?? null;
            if (! is_string($etag) || ! hash_equals($receipt->proof, $etag)) {
                return false;
            }
        }

        return true;
    }

    protected function objectKey(Checkpoint $checkpoint): string
    {
        return $this->prefix.'/'.$checkpoint->id.'.digest';
    }
}
