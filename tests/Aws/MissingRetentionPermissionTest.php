<?php

declare(strict_types=1);

/*
 * Real AWS. Credentials lacking s3:PutObjectRetention must make anchoring FAIL
 * LOUDLY, never silently write an unprotected object. Uses a separate, optional
 * restricted credential set (ANCHOR_S3_TEST_NOPERM_*); skips when it is absent.
 *
 * The restricted key first writes a plain object next to the anchor's key. That
 * makes the refusal trustworthy: the key is valid and may write there, so what
 * AWS refuses can only be the retention. A test that only checked "it threw"
 * would pass just as green for an expired key or a wrong bucket.
 */

use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Chronicle\AnchorS3\S3ObjectLockAnchor;

beforeEach(function () {
    if ($reason = awsLockBucketSkipReason()) {
        $this->markTestSkipped($reason);
    }
    if (getenv('ANCHOR_S3_TEST_NOPERM_KEY') === false || getenv('ANCHOR_S3_TEST_NOPERM_KEY') === '') {
        $this->markTestSkipped('skipped: set ANCHOR_S3_TEST_NOPERM_KEY/SECRET to credentials without s3:PutObjectRetention to run this test.');
    }
});

it('fails loudly and writes no deletable object when retention permission is missing', function () {
    $bucket = awsLockBucket();
    $restricted = new S3Client([
        'region' => awsRegion(),
        'version' => 'latest',
        'credentials' => [
            'key' => (string) getenv('ANCHOR_S3_TEST_NOPERM_KEY'),
            'secret' => (string) getenv('ANCHOR_S3_TEST_NOPERM_SECRET'),
        ],
    ]);

    $admin = makeAwsS3Client();

    $controlKey = 'noperm/control-'.bin2hex(random_bytes(6));
    $control = $restricted->putObject(['Bucket' => $bucket, 'Key' => $controlKey, 'Body' => 'control']);
    $admin->deleteObject(['Bucket' => $bucket, 'Key' => $controlKey, 'VersionId' => $control['VersionId']]);

    $checkpoint = makeCheckpoint('01J0S3NOPERM'.bin2hex(random_bytes(6)));
    $expectedKey = 'noperm/'.$checkpoint->id.'.digest';
    $anchor = new S3ObjectLockAnchor(
        ['bucket' => $bucket, 'prefix' => 'noperm', 'mode' => 'GOVERNANCE', 'retain_days' => 1],
        $restricted,
    );

    $thrown = null;
    try {
        $anchor->anchor($checkpoint);
    } catch (Throwable $e) {
        $thrown = $e;
    }

    // Looked up before the assertions: the full-access client also removes
    // whatever it finds, so a failing assertion leaves nothing behind.
    $leftBehind = deletableObjectExistsAt($admin, $bucket, $expectedKey);

    expect($thrown)->toBeInstanceOf(S3Exception::class)
        ->and($thrown->getAwsErrorCode())->toBe('AccessDenied')
        ->and($leftBehind)->toBeFalse(
            'anchoring with insufficient permission left a deletable object at '.$expectedKey.'.'
        );
});
