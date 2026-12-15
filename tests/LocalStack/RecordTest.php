<?php

declare(strict_types=1);

/*
 * LocalStack tier. chronicle:verify --anchors checks the bucket by checkpoint
 * id, not the anchor rows (GHSA-r6xh-rq3p-q94f), and fails on an anchor whose
 * checkpoint is gone (GHSA-r247-2phq-4cgj). Real versions and listings; the
 * lock itself is not enforced by LocalStack and nothing here relies on it.
 */

use Aws\S3\S3Client;
use Chronicle\Anchoring\CheckpointAnchor;
use Chronicle\Anchoring\CheckpointDigest;
use Chronicle\Anchoring\NullAnchor;
use Chronicle\AnchorS3\S3ObjectLockAnchor;
use Chronicle\Checkpoints\Checkpoint;
use Chronicle\Checkpoints\CheckpointCreator;
use Chronicle\Facades\Chronicle;
use Chronicle\Verification\AnchorVerifier;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->s3 = makeLocalStackClient();
    $this->bucket = createLocalStackLockBucket($this->s3);
    $this->app->instance(S3Client::class, $this->s3);
    $this->useEloquentDriver();
    config([
        'queue.default' => 'sync',
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => [
            's3' => ['provider' => S3ObjectLockAnchor::class, 'bucket' => $this->bucket, 'prefix' => 'anchors', 'mode' => 'GOVERNANCE', 'retain_days' => 1],
            'null' => ['provider' => NullAnchor::class],
        ],
    ]);
});

afterEach(function () {
    deleteBucketRecursive($this->s3, $this->bucket);
});

function recordCheckpoint(string $action): Checkpoint
{
    Chronicle::record()->actor(ref('a'))->action($action)->subject(ref('s'))->commit();

    return app(CheckpointCreator::class)->create();
}

it('passes --anchors with every anchor in the bucket', function () {
    recordCheckpoint('record.one');
    recordCheckpoint('record.two');

    expect(Artisan::call('chronicle:verify', ['--checkpoints-only' => true, '--anchors' => true]))->toBe(0);
});

it('fails a rewritten checkpoint from the bucket, after its S3 row was set to failed or deleted', function (string $change) {
    $checkpoint = recordCheckpoint('record.one');

    DB::table('chronicle_checkpoints')->where('id', $checkpoint->id)->update(['chain_hash' => str_repeat('b', 64)]);
    $rewritten = Checkpoint::query()->findOrFail($checkpoint->id);
    $digest = CheckpointDigest::for($rewritten);
    CheckpointAnchor::query()->where('checkpoint_id', $checkpoint->id)->where('provider', 'null')->update(['proof' => $digest, 'reference' => $digest]);

    $row = CheckpointAnchor::query()->where('checkpoint_id', $checkpoint->id)->where('provider', 's3');
    $change === 'deleted' ? $row->delete() : $row->update(['status' => 'failed']);

    expect(app(AnchorVerifier::class)->checkpointHasValidAnchor($rewritten))->toBeFalse();
})->with(['set to failed', 'deleted']);

it('fails --anchors when a checkpoint was deleted and another made in its place', function () {
    $old = recordCheckpoint('record.one');
    Checkpoint::query()->whereKey($old->id)->delete();
    recordCheckpoint('record.two');

    expect(Artisan::call('chronicle:verify', ['--anchors' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('Type: anchor_without_checkpoint', "Checkpoint: $old->id", 'Provider: s3');
});

it('passes a deleted checkpoint named in missing_checkpoints', function () {
    $old = recordCheckpoint('record.one');
    Checkpoint::query()->whereKey($old->id)->delete();
    recordCheckpoint('record.two');
    config(['chronicle.anchoring.providers.s3.missing_checkpoints' => [$old->id]]);

    expect(Artisan::call('chronicle:verify', ['--anchors' => true]))->toBe(0);
});
