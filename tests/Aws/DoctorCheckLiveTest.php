<?php

declare(strict_types=1);

/*
 * Real AWS. The chronicle:doctor check against real S3 answers, which the unit
 * tier mocks and LocalStack only imitates:
 *
 * - GetBucketVersioning on a bucket that never had versioning sends no Status.
 * - GetObjectLockConfiguration on a bucket without Object Lock fails with
 *   ObjectLockConfigurationNotFoundError.
 *
 * The check relies on both. If S3 ever answers differently, it would report a
 * working bucket as broken, or a broken one as working.
 *
 * SAFETY: the check only reads, so nothing is written. The throwaway buckets
 * never get Object Lock, and are removed in `finally`.
 */

use Aws\S3\S3Client;
use Chronicle\AnchorS3\S3ObjectLockAnchor;
use Chronicle\AnchorS3\S3ObjectLockDoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\DoctorStatus;

beforeEach(function () {
    if ($reason = awsLockBucketSkipReason()) {
        $this->markTestSkipped($reason);
    }
});

/**
 * The results of the check for one provider on $bucket.
 *
 * @return list<DoctorResult>
 */
function awsDoctor(S3Client $s3, string $bucket): array
{
    app()->instance(S3Client::class, $s3);
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => [
            's3-object-lock' => ['provider' => S3ObjectLockAnchor::class, 'bucket' => $bucket],
        ],
    ]);

    return iterator_to_array(app(S3ObjectLockDoctorCheck::class)->run(), false);
}

/**
 * @param  list<DoctorResult>  $results
 * @return list<DoctorStatus>
 */
function awsDoctorStatuses(array $results): array
{
    return array_map(fn (DoctorResult $r) => $r->status, $results);
}

it('passes the Object Lock bucket of the test setup', function () {
    $results = awsDoctor(makeAwsS3Client(), awsLockBucket());

    expect(awsDoctorStatuses($results))->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok]);
});

it('fails a plain bucket: versioning and Object Lock off', function () {
    $s3 = makeAwsS3Client();
    $bucket = createTestBucket($s3);

    try {
        $results = awsDoctor($s3, $bucket);

        expect(awsDoctorStatuses($results))->toBe([DoctorStatus::Ok, DoctorStatus::Failure, DoctorStatus::Failure, DoctorStatus::Ok, DoctorStatus::Ok])
            ->and($results[1]->message)->toBe("Versioning is off for $bucket")
            ->and($results[2]->message)->toBe("Object Lock is off for $bucket");
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});

it('fails a versioned bucket without Object Lock, on the Object Lock check only', function () {
    // Only the error code of GetObjectLockConfiguration decides this case.
    $s3 = makeAwsS3Client();
    $bucket = createTestBucket($s3);

    try {
        $s3->putBucketVersioning(['Bucket' => $bucket, 'VersioningConfiguration' => ['Status' => 'Enabled']]);

        $results = awsDoctor($s3, $bucket);

        expect(awsDoctorStatuses($results))->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Failure, DoctorStatus::Ok, DoctorStatus::Ok])
            ->and($results[2]->message)->toBe("Object Lock is off for $bucket");
    } finally {
        deleteBucketRecursive($s3, $bucket);
    }
});
