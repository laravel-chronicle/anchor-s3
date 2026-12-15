<?php

declare(strict_types=1);

/*
 * verify() is bound to the configured bucket, the checkpoint's own key and the
 * first version written under that key (GHSA-qw6r-rhgq-5g5v).
 *
 * Object Lock keeps every version of a key, but it does not stop new ones. An
 * attacker who rewrites the ledger, re-signs it and can write to S3 adds a new
 * version (or a new key, or uses another bucket) holding the new digest, and
 * points the anchor row at it. The first version under the checkpoint's key
 * still holds the original digest, and was written when the checkpoint was.
 */

use Aws\Api\DateTimeResult;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Chronicle\Anchoring\AnchorReceipt;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\AnchorS3\S3ObjectLockAnchor;
use Chronicle\Checkpoints\Checkpoint;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Carbon;

/**
 * The checkpoint every test here anchors. Created at 1_700_000_000.
 */
function bindingCheckpoint(string $chainHash = 'a'): Checkpoint
{
    $cp = new Checkpoint;
    $cp->id = '01J0S3ANCHORTESTCHECKPOINT0';
    $cp->chain_hash = str_repeat($chainHash, 64);
    $cp->created_at = Carbon::createFromTimestamp(1_700_000_000);

    return $cp;
}

/**
 * A version under the checkpoint's key.
 *
 * @return array{body: string, at: int, lock: bool, etag: string, readable: bool}
 */
function bindingVersion(string $body, int $at = 1_700_000_060, bool $lock = true, string $etag = '"etag-abc"', bool $readable = true): array
{
    return ['body' => $body, 'at' => $at, 'lock' => $lock, 'etag' => $etag, 'readable' => $readable];
}

/**
 * An S3Client that holds the given versions of keys in worm-bucket, answers
 * ListObjectVersions and GetObject from them, and records every call.
 *
 * @param  array<string, array<string, array{body: string, at: int, lock: bool, etag: string, readable: bool}>>  $keys  versions by id, by key
 * @return array{0: S3Client, 1: ArrayObject<int, string>}
 */
function bindingS3(array $keys): array
{
    $calls = new ArrayObject;

    $client = new S3Client([
        'region' => 'us-east-1',
        'version' => 'latest',
        'retries' => 0,
        'credentials' => ['key' => 'AKIAIOSFODNN7EXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'handler' => function (CommandInterface $cmd, $request) use ($keys, $calls) {
            $calls[] = $cmd->getName().':'.$cmd['Bucket'].'/'.($cmd['Key'] ?? $cmd['Prefix'] ?? '').(isset($cmd['VersionId']) ? '@'.$cmd['VersionId'] : '');
            $mock = new MockHandler;

            if ($cmd['Bucket'] !== 'worm-bucket') {
                $mock->append(new S3Exception('no', $cmd, ['code' => 'NoSuchBucket']));
            } elseif ($cmd->getName() === 'ListObjectVersions') {
                // S3 lists keys in byte order.
                ksort($keys, SORT_STRING);
                $versions = [];
                foreach ($keys as $key => $byId) {
                    if (! str_starts_with($key, (string) $cmd['Prefix'])) {
                        continue;
                    }
                    foreach ($byId as $id => $v) {
                        $versions[] = ['Key' => $key, 'VersionId' => $id, 'LastModified' => DateTimeResult::fromEpoch($v['at']), 'ETag' => $v['etag']];
                    }
                }
                $mock->append(new Result(['Versions' => $versions, 'IsTruncated' => false]));
            } elseif ($cmd->getName() === 'GetObject' && ($keys[$cmd['Key']][$cmd['VersionId']]['readable'] ?? false)) {
                $v = $keys[$cmd['Key']][$cmd['VersionId']];
                $mock->append(new Result([
                    'Body' => Utils::streamFor($v['body']),
                    'ETag' => $v['etag'],
                    'LastModified' => DateTimeResult::fromEpoch($v['at']),
                ] + ($v['lock'] ? ['ObjectLockMode' => 'GOVERNANCE', 'ObjectLockRetainUntilDate' => new DateTimeResult('+10 years')] : [])));
            } else {
                $mock->append(new S3Exception('no', $cmd, ['code' => 'NoSuchKey']));
            }

            return $mock($cmd, $request);
        },
    ]);

    return [$client, $calls];
}

function bindingReceipt(string $reference, ?string $proof = '"etag-abc"'): AnchorReceipt
{
    return new AnchorReceipt('s3-object-lock', $reference, $proof, now()->toImmutable());
}

/**
 * @param  array<string, mixed>  $config
 */
function bindingAnchor(S3Client $s3, array $config = []): S3ObjectLockAnchor
{
    return new S3ObjectLockAnchor($config + ['bucket' => 'worm-bucket', 'prefix' => 'anchors'], $s3);
}

const BINDING_KEY = 'anchors/01J0S3ANCHORTESTCHECKPOINT0.digest';

it('passes the first version of the checkpoint key, written right after the checkpoint', function () {
    $cp = bindingCheckpoint();
    [$s3, $calls] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp))]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeTrue()
        ->and($calls->getArrayCopy())->toBe([
            'ListObjectVersions:worm-bucket/'.BINDING_KEY,
            'GetObject:worm-bucket/'.BINDING_KEY.'@ver-1',
        ]);
});

it('fails a rewrite anchored as a newer version of the same key', function () {
    // The attack of GHSA-qw6r-rhgq-5g5v: the original locked version stays,
    // the attacker adds a version with the rewritten checkpoint's digest and
    // points the anchor row at it.
    $original = bindingCheckpoint('a');
    $rewritten = bindingCheckpoint('b');
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion(CheckpointDigest::for($original)),
        'ver-2' => bindingVersion(CheckpointDigest::for($rewritten), at: 1_700_000_120, etag: '"etag-new"'),
    ]]);

    $anchor = bindingAnchor($s3);

    expect($anchor->verify($rewritten, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-2', '"etag-new"')))->toBeFalse();
});

it('fails a rewrite that also moves created_at, as a newer version of the same key', function () {
    // Moving created_at to the time of the new version does not help: the
    // first version still holds the original digest.
    $original = bindingCheckpoint('a');
    $rewritten = bindingCheckpoint('b');
    $rewritten->created_at = Carbon::createFromTimestamp(1_800_000_000);
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion(CheckpointDigest::for($original)),
        'ver-2' => bindingVersion(CheckpointDigest::for($rewritten), at: 1_800_000_060, etag: '"etag-new"'),
    ]]);

    expect(bindingAnchor($s3)->verify($rewritten, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-2', '"etag-new"')))->toBeFalse();
});

it('passes a key with two versions of the same digest, as a retry leaves', function () {
    // A PutObject that wrote but timed out, then a retry: both versions hold
    // the digest. The receipt names the second.
    $cp = bindingCheckpoint();
    $digest = CheckpointDigest::for($cp);
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion($digest, etag: '"etag-1"'),
        'ver-2' => bindingVersion($digest, at: 1_700_003_600, etag: '"etag-2"'),
    ]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-2', '"etag-2"')))->toBeTrue();
});

it('fails a key with a version that holds another digest, also when the receipt names the first', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion(CheckpointDigest::for($cp)),
        'ver-2' => bindingVersion(str_repeat('f', 64), at: 1_700_000_120),
    ]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails a version without lock metadata', function () {
    $cp = bindingCheckpoint();
    $digest = CheckpointDigest::for($cp);
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion($digest, lock: false),
        'ver-2' => bindingVersion($digest, at: 1_700_000_120),
    ]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-2')))->toBeFalse();
});

it('fails a reference to another bucket, without calling S3', function () {
    $cp = bindingCheckpoint();
    [$s3, $calls] = bindingS3([]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('attacker-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse()
        ->and($calls->getArrayCopy())->toBe([]);
});

it('fails a reference to another key, without calling S3', function (string $key) {
    $cp = bindingCheckpoint();
    [$s3, $calls] = bindingS3([$key => ['ver-1' => bindingVersion(CheckpointDigest::for($cp))]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt("worm-bucket/$key@ver-1")))->toBeFalse()
        ->and($calls->getArrayCopy())->toBe([]);
})->with([
    'another checkpoint id' => ['anchors/01J0S3OTHERCHECKPOINT000000.digest'],
    'another prefix' => ['elsewhere/01J0S3ANCHORTESTCHECKPOINT0.digest'],
    'a longer key with the same start' => ['anchors/01J0S3ANCHORTESTCHECKPOINT0.digest.extra'],
]);

it('ignores versions of other keys that share the prefix', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([
        BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp))],
        BINDING_KEY.'.extra' => ['ver-9' => bindingVersion(str_repeat('f', 64), at: 1_600_000_000)],
    ]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeTrue();
});

it('stops listing at the first longer key: the exact key comes first', function () {
    // Many longer keys under the same prefix would otherwise be paged through.
    $cp = bindingCheckpoint();
    $digest = CheckpointDigest::for($cp);
    $client = makeMockS3Client([
        new Result([
            'Versions' => [
                ['Key' => BINDING_KEY, 'VersionId' => 'ver-1', 'LastModified' => DateTimeResult::fromEpoch(1_700_000_060)],
                ['Key' => BINDING_KEY.'.extra', 'VersionId' => 'ver-9', 'LastModified' => DateTimeResult::fromEpoch(1_700_000_060)],
            ],
            'IsTruncated' => true,
            'NextKeyMarker' => BINDING_KEY.'.extra',
            'NextVersionIdMarker' => 'ver-9',
        ]),
        // No second page is asked for: this answers the GetObject.
        new Result([
            'Body' => Utils::streamFor($digest),
            'ETag' => '"etag-abc"',
            'ObjectLockMode' => 'GOVERNANCE',
            'ObjectLockRetainUntilDate' => new DateTimeResult('+10 years'),
        ]),
    ]);

    expect(bindingAnchor($client)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeTrue();
});

it('reads only the first 65 bytes of each version', function () {
    // A digest is 64 bytes. A huge version written under the key is not downloaded.
    $cp = bindingCheckpoint();
    $range = null;
    $client = makeMockS3Client([
        new Result(['Versions' => [['Key' => BINDING_KEY, 'VersionId' => 'ver-1', 'LastModified' => DateTimeResult::fromEpoch(1_700_000_060)]]]),
        function (CommandInterface $cmd) use (&$range, $cp): Result {
            $range = $cmd['Range'];

            return new Result([
                'Body' => Utils::streamFor(CheckpointDigest::for($cp)),
                'ETag' => '"etag-abc"',
                'ObjectLockMode' => 'GOVERNANCE',
                'ObjectLockRetainUntilDate' => new DateTimeResult('+10 years'),
            ]);
        },
    ]);

    expect(bindingAnchor($client)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeTrue()
        ->and($range)->toBe('bytes=0-64');
});

it('fails a version longer than a digest that starts with it', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp).'x')]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails a receipt for a key with no version at all', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails a receipt that names a version the key does not have', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp))]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-7')))->toBeFalse();
});

it('checks when the first version was written', function (int $at, bool $valid) {
    $cp = bindingCheckpoint(); // created at 1_700_000_000
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), at: $at)]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBe($valid);
})->with([
    'a second after the checkpoint' => [1_700_000_001, true],
    // S3 takes requests from clocks up to 15 minutes off, so the app's clock
    // can date the checkpoint that much later than S3 dates the anchor.
    '15 minutes before it (clock skew)' => [1_700_000_000 - 900, true],
    'more than 15 minutes before it' => [1_700_000_000 - 901, false],
    '7 days after it' => [1_700_000_000 + 7 * 86_400, true],
    'more than 7 days after it' => [1_700_000_000 + 7 * 86_400 + 1, false],
]);

it('takes the maximum delay from max_delay_days', function (mixed $days, int $at, bool $valid) {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), at: $at)]]);

    $anchor = bindingAnchor($s3, ['max_delay_days' => $days]);

    expect($anchor->maxDelayDays())->toBe(is_int($days) && $days > 0 ? $days : (is_string($days) && ctype_digit($days) && (int) $days > 0 ? (int) $days : 7))
        ->and($anchor->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBe($valid);
})->with([
    '1 day, within' => [1, 1_700_000_000 + 86_400, true],
    '1 day, after' => [1, 1_700_000_000 + 86_400 + 1, false],
    'a string from env()' => ['30', 1_700_000_000 + 20 * 86_400, true],
    'zero means the default' => [0, 1_700_000_000 + 8 * 86_400, false],
]);

it('fails closed when the versions cannot be listed', function () {
    // Without s3:ListBucketVersions there is no way to find the first version.
    $cp = bindingCheckpoint();
    $client = makeMockS3Client([
        fn (CommandInterface $cmd) => new S3Exception('denied', $cmd, ['code' => 'AccessDenied']),
    ]);

    expect(bindingAnchor($client)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails a key with more versions than an anchor can have', function () {
    // Retries leave a few versions at most. Many means someone writes to the
    // key, and reading them all would make verification slow.
    $cp = bindingCheckpoint();
    $digest = CheckpointDigest::for($cp);
    $versions = [];
    for ($i = 1; $i <= 11; $i++) {
        $versions["ver-$i"] = bindingVersion($digest, at: 1_700_000_000 + $i);
    }
    [$s3, $calls] = bindingS3([BINDING_KEY => $versions]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse()
        ->and($calls->getArrayCopy())->toHaveCount(1);
});

it('fails a version that holds another digest', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(str_repeat('f', 64))]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails the only version when it has no lock metadata', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), lock: false)]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails a listed version that cannot be read', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), readable: false)]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse();
});

it('fails when the ETag proof does not match the named version', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), etag: '"tampered-etag"')]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1')))->toBeFalse()
        ->and(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-1', null)))->toBeTrue();
});

it('takes the time of the first version, not of a later retry', function () {
    $cp = bindingCheckpoint();
    $digest = CheckpointDigest::for($cp);
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-2' => bindingVersion($digest, at: 1_700_000_000 + 8 * 86_400, etag: '"etag-2"'),
        'ver-1' => bindingVersion($digest, etag: '"etag-1"'),
    ]]);

    expect(bindingAnchor($s3)->verify($cp, bindingReceipt('worm-bucket/'.BINDING_KEY.'@ver-2', '"etag-2"')))->toBeTrue();
});

/*
 * The record (IndexedAnchorProvider, Chronicle 1.20): core checks the bucket
 * by checkpoint id, without the anchor row (GHSA-r6xh-rq3p-q94f), and lists
 * it to find anchors whose checkpoint is gone (GHSA-r247-2phq-4cgj).
 */

it('verifies the stored anchor of a checkpoint without a receipt', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp))]]);

    expect(bindingAnchor($s3)->verifyStored($cp))->toBeTrue();
});

it('says the bucket holds no anchor for a checkpoint whose key has no version', function () {
    $cp = bindingCheckpoint();
    [$s3, $calls] = bindingS3([BINDING_KEY.'.extra' => ['ver-9' => bindingVersion(str_repeat('f', 64))]]);

    expect(bindingAnchor($s3)->verifyStored($cp))->toBeNull()
        ->and($calls->getArrayCopy())->toBe(['ListObjectVersions:worm-bucket/'.BINDING_KEY]);
});

it('fails the stored anchor of a rewritten checkpoint', function () {
    $cp = bindingCheckpoint();
    $rewritten = bindingCheckpoint('b');
    [$s3] = bindingS3([BINDING_KEY => [
        'ver-1' => bindingVersion(CheckpointDigest::for($cp)),
        'ver-2' => bindingVersion(CheckpointDigest::for($rewritten), at: 1_700_000_120),
    ]]);

    expect(bindingAnchor($s3)->verifyStored($rewritten))->toBeFalse()
        ->and(bindingAnchor($s3)->verifyStored($cp))->toBeFalse();
});

it('fails the stored anchor when the versions cannot be listed: that is not an absence', function () {
    $cp = bindingCheckpoint();
    $client = makeMockS3Client([
        fn (CommandInterface $cmd) => new S3Exception('denied', $cmd, ['code' => 'AccessDenied']),
    ]);

    expect(bindingAnchor($client)->verifyStored($cp))->toBeFalse();
});

it('fails a stored anchor written after max_delay_days', function () {
    $cp = bindingCheckpoint();
    [$s3] = bindingS3([BINDING_KEY => ['ver-1' => bindingVersion(CheckpointDigest::for($cp), at: 1_700_000_000 + 8 * 86_400)]]);

    expect(bindingAnchor($s3)->verifyStored($cp))->toBeFalse();
});

it('lists the checkpoint ids the bucket holds anchors for, once each, over every page', function () {
    $at = DateTimeResult::fromEpoch(1_700_000_060);
    $prefix = null;
    $client = makeMockS3Client([
        function (CommandInterface $cmd) use (&$prefix, $at): Result {
            $prefix = $cmd['Prefix'];

            return new Result([
                'Versions' => [
                    ['Key' => 'anchors/01AAA.digest', 'VersionId' => 'v2', 'LastModified' => $at],
                    ['Key' => 'anchors/01AAA.digest', 'VersionId' => 'v1', 'LastModified' => $at],
                    ['Key' => 'anchors/01BBB.digest', 'VersionId' => 'v1', 'LastModified' => $at],
                ],
                'IsTruncated' => true,
                'NextKeyMarker' => 'anchors/01BBB.digest',
                'NextVersionIdMarker' => 'v1',
            ]);
        },
        new Result([
            'Versions' => [
                ['Key' => 'anchors/01CCC.digest', 'VersionId' => 'v1', 'LastModified' => $at],
                // Not an anchor of this provider: skipped.
                ['Key' => 'anchors/nested/01DDD.digest', 'VersionId' => 'v1', 'LastModified' => $at],
                ['Key' => 'anchors/01EEE.txt', 'VersionId' => 'v1', 'LastModified' => $at],
                ['Key' => 'anchors/.digest', 'VersionId' => 'v1', 'LastModified' => $at],
            ],
            'DeleteMarkers' => [['Key' => 'anchors/01FFF.digest', 'VersionId' => 'd1']],
            'IsTruncated' => false,
        ]),
    ]);

    expect(iterator_to_array(bindingAnchor($client)->anchoredCheckpointIds(), false))->toBe(['01AAA', '01BBB', '01CCC'])
        ->and($prefix)->toBe('anchors/');
});

it('throws when the bucket cannot be listed', function () {
    $client = makeMockS3Client([
        fn (CommandInterface $cmd) => new S3Exception('denied', $cmd, ['code' => 'AccessDenied']),
    ]);

    expect(fn () => iterator_to_array(bindingAnchor($client)->anchoredCheckpointIds()))->toThrow(S3Exception::class);
});
