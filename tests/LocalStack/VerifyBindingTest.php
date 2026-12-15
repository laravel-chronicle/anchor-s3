<?php

declare(strict_types=1);

/*
 * LocalStack tier. verify() against a real S3 API surface: it lists the
 * versions of the checkpoint's key and reads each. LocalStack keeps versions
 * and their LastModified like S3; it enforces no lock, which nothing here
 * relies on. The enforced lock is asserted only in tests/Aws.
 */

use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\AnchorS3\S3ObjectLockAnchor;

it('verifies an anchor, and fails a rewrite anchored as a new version of its key', function () {
    $s3 = makeLocalStackClient();
    $bucket = createLocalStackLockBucket($s3);

    try {
        $original = makeCheckpoint();
        $original->created_at = now()->startOfSecond();
        $anchor = new S3ObjectLockAnchor(['bucket' => $bucket, 'prefix' => 'anchors', 'mode' => 'GOVERNANCE', 'retain_days' => 1], $s3);
        $receipt = $anchor->anchor($original);

        expect($anchor->verify($original, $receipt))->toBeTrue();

        $rewritten = makeCheckpoint($original->id);
        $rewritten->chain_hash = str_repeat('b', 64);
        $rewritten->created_at = $original->created_at;
        $key = "anchors/$original->id.digest";
        $put = $s3->putObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'Body' => CheckpointDigest::for($rewritten),
            'ObjectLockMode' => 'GOVERNANCE',
            'ObjectLockRetainUntilDate' => now()->addDay()->format(DATE_ATOM),
        ]);
        $forged = new AnchorReceipt('s3-object-lock', "$bucket/$key@{$put['VersionId']}", (string) $put['ETag'], now()->toImmutable());

        expect($anchor->verify($rewritten, $forged))->toBeFalse()
            ->and($anchor->verify($original, $receipt))->toBeFalse();
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});

it('writes no anchor for a checkpoint created more than max_delay_days ago', function () {
    $s3 = makeLocalStackClient();
    $bucket = createLocalStackLockBucket($s3);

    try {
        $checkpoint = makeCheckpoint();
        $checkpoint->created_at = now()->subDays(8);
        $anchor = new S3ObjectLockAnchor(['bucket' => $bucket, 'prefix' => 'anchors', 'mode' => 'GOVERNANCE', 'retain_days' => 1], $s3);

        expect(fn () => $anchor->anchor($checkpoint))->toThrow(RuntimeException::class, 'would not verify')
            ->and($s3->listObjectVersions(['Bucket' => $bucket])['Versions'] ?? [])->toBe([]);
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});
