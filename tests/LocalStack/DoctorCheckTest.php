<?php

declare(strict_types=1);

/*
 * LocalStack tier. The doctor check against a real S3 API surface: the
 * responses and error codes of GetBucketVersioning and
 * GetObjectLockConfiguration. LocalStack reports the bucket configuration the
 * way S3 does; it enforces nothing, and this check reads only.
 */

use Aws\S3\S3Client;
use Chronicle\AnchorS3\S3ObjectLockAnchor;
use Chronicle\AnchorS3\S3ObjectLockDoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\DoctorStatus;

/**
 * @return list<DoctorResult>
 */
function localStackDoctor(string $bucket): array
{
    app()->instance(S3Client::class, makeLocalStackClient());
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => [
            's3-object-lock' => ['provider' => S3ObjectLockAnchor::class, 'bucket' => $bucket],
        ],
    ]);

    return iterator_to_array(app(S3ObjectLockDoctorCheck::class)->run(), false);
}

it('passes a bucket created with Object Lock', function () {
    $s3 = makeLocalStackClient();
    $bucket = createLocalStackLockBucket($s3);

    try {
        $results = localStackDoctor($bucket);

        expect(array_map(fn (DoctorResult $r) => $r->status, $results))
            ->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok]);
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});

it('fails a plain bucket: versioning and Object Lock off', function () {
    $s3 = makeLocalStackClient();
    $bucket = 'anchor-ls-plain-'.bin2hex(random_bytes(8));
    $s3->createBucket(['Bucket' => $bucket]);
    $s3->waitUntil('BucketExists', ['Bucket' => $bucket]);

    try {
        $results = localStackDoctor($bucket);

        expect(array_map(fn (DoctorResult $r) => $r->status, $results))
            ->toBe([DoctorStatus::Ok, DoctorStatus::Failure, DoctorStatus::Failure, DoctorStatus::Ok, DoctorStatus::Ok])
            ->and($results[1]->message)->toBe("Versioning is off for $bucket")
            ->and($results[2]->message)->toBe("Object Lock is off for $bucket");
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});

it('fails a bucket that does not exist', function () {
    $bucket = 'anchor-ls-missing-'.bin2hex(random_bytes(8));

    $results = localStackDoctor($bucket);

    expect($results[0]->status)->toBe(DoctorStatus::Failure)
        ->and($results[0]->message)->toBe("Bucket $bucket (s3-object-lock) does not exist")
        ->and($results[1]->status)->toBe(DoctorStatus::Skipped);
});
