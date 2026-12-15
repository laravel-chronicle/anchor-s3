<?php

declare(strict_types=1);

/*
 * Real AWS. The attack of GHSA-qw6r-rhgq-5g5v against a real Object Lock
 * bucket: Object Lock keeps the anchored version, but S3 accepts a new
 * version of the same key. An attacker who rewrote the checkpoint writes its
 * new digest as that new version, under a lock as anchor() would, and points
 * the anchor row at it. verify() must fail it, because the first version of
 * the key still holds the original digest. The genuine checkpoint fails too
 * from then on: a second digest under its key means the key was written to.
 *
 * SAFETY: both versions are GOVERNANCE, one day, and removed in `finally`
 * with the governance bypass.
 */

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\AnchorS3\S3ObjectLockAnchor;

beforeEach(function () {
    if ($reason = awsLockBucketSkipReason()) {
        $this->markTestSkipped($reason);
    }
});

it('fails a rewrite anchored as a new version of the same key', function () {
    $s3 = makeAwsS3Client();
    $bucket = awsLockBucket();

    $original = makeCheckpoint('01J0S3NEWVER'.bin2hex(random_bytes(6)));
    $original->created_at = now()->startOfSecond();
    $anchor = new S3ObjectLockAnchor(
        ['bucket' => $bucket, 'prefix' => 'newversion', 'mode' => 'GOVERNANCE', 'retain_days' => 1],
        $s3,
    );
    $receipt = $anchor->anchor($original);
    [$bucketKey, $firstVersion] = explode('@', (string) $receipt->reference, 2);
    $key = substr($bucketKey, strlen($bucket) + 1);
    $secondVersion = null;

    try {
        expect($anchor->verify($original, $receipt))->toBeTrue();

        $rewritten = makeCheckpoint($original->id);
        $rewritten->chain_hash = str_repeat('b', 64);
        $rewritten->created_at = $original->created_at;

        $put = $s3->putObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'Body' => CheckpointDigest::for($rewritten),
            'ContentType' => 'text/plain',
            'ObjectLockMode' => 'GOVERNANCE',
            'ObjectLockRetainUntilDate' => now()->addDay()->format(DATE_ATOM),
        ]);
        $secondVersion = (string) $put['VersionId'];

        $forged = new AnchorReceipt('s3-object-lock', "$bucket/$key@$secondVersion", (string) $put['ETag'], now()->toImmutable());

        expect($anchor->verify($rewritten, $forged))->toBeFalse()
            ->and($anchor->verify($original, $receipt))->toBeFalse()
            // Chronicle 1.20 checks the bucket by checkpoint id, without a row.
            ->and($anchor->verifyStored($rewritten))->toBeFalse();
    } finally {
        bypassDeleteObjectVersion($s3, $bucket, $key, $firstVersion);
        if ($secondVersion !== null) {
            bypassDeleteObjectVersion($s3, $bucket, $key, $secondVersion);
        }
    }
});
