<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use Chronicle\AnchorS3\S3ClientFactory;
use Chronicle\AnchorS3\S3ObjectLockAnchor;

/**
 * The anchor of a provider, built the way Chronicle's AnchorManager builds it.
 *
 * @param  array<string, mixed>  $config
 */
function builtAnchor(array $config = []): S3ObjectLockAnchor
{
    /** @var S3ObjectLockAnchor */
    return app()->makeWith(S3ObjectLockAnchor::class, ['config' => $config + ['provider' => S3ObjectLockAnchor::class, 'bucket' => 'b']]);
}

/**
 * The HTTP options every command of the anchor's client is sent with.
 *
 * @param  array<string, mixed>  $config
 * @return array<string, mixed>
 */
function s3HttpOptions(array $config = []): array
{
    app()->forgetInstance(S3ClientFactory::class);

    return builtAnchor($config)->client()->getCommand('GetObject', ['Bucket' => 'b', 'Key' => 'k'])['@http'];
}

it('does not bind Aws\S3\S3Client for the whole application', function () {
    // Other code that resolves S3Client must not get the anchor's client and
    // its timeouts (#30).
    expect(app()->bound(S3Client::class))->toBeFalse();
});

it('builds the anchor with its own client, whatever S3Client the application binds', function () {
    // Another package binding S3Client must not decide which account and
    // endpoint anchors are written to.
    $other = new S3Client(['region' => 'ap-south-1', 'version' => 'latest']);
    app()->instance(S3Client::class, $other);

    expect(builtAnchor()->client())->not->toBe($other)
        ->and(builtAnchor()->client()->getRegion())->toBe('us-east-1');
});

it('builds the client in the configured region', function () {
    config()->set('chronicle-anchor-s3.region', 'eu-west-1');
    app()->forgetInstance(S3ClientFactory::class);

    expect(builtAnchor()->client()->getRegion())->toBe('eu-west-1');
});

it('takes client options from the provider config, over the defaults', function () {
    $anchor = builtAnchor(['client' => ['region' => 'eu-central-1', 'http' => ['timeout' => 30]]]);

    expect($anchor->client()->getRegion())->toBe('eu-central-1')
        ->and(s3HttpOptions(['client' => ['http' => ['timeout' => 30]]]))->toBe(['connect_timeout' => 2.0, 'timeout' => 30]);
});

it('gives each provider the client of its options, and reuses one for the same options', function () {
    $factory = app(S3ClientFactory::class);

    expect($factory->make())->toBe($factory->make())
        ->and($factory->make(['region' => 'eu-central-1']))->toBe($factory->make(['region' => 'eu-central-1']))
        ->and($factory->make(['region' => 'eu-central-1']))->not->toBe($factory->make());
});

it('builds a new client for options it can not compare, such as a credentials provider', function () {
    $factory = app(S3ClientFactory::class);
    $credentials = fn () => null;

    expect($factory->make(['credentials' => $credentials]))->not->toBe($factory->make(['credentials' => $credentials]));
});

it('refuses client options that are not an array', function () {
    builtAnchor(['client' => 'eu-central-1']);
})->throws(InvalidArgumentException::class, 'client');

it('builds the client with a 2 second connect and 5 second request timeout by default', function () {
    expect(s3HttpOptions())->toBe(['connect_timeout' => 2.0, 'timeout' => 5.0]);
});

it('passes configured timeouts through, also as strings from the environment', function () {
    config()->set('chronicle-anchor-s3.connect_timeout', '0.5');
    config()->set('chronicle-anchor-s3.timeout', 10);

    expect(s3HttpOptions())->toBe(['connect_timeout' => 0.5, 'timeout' => 10.0]);
});

it('lets 0 turn a timeout off', function () {
    config()->set('chronicle-anchor-s3.timeout', '0');

    expect(s3HttpOptions()['timeout'])->toBe(0.0);
});

it('refuses a timeout that is not a number of seconds', function (string $key, mixed $value) {
    config()->set("chronicle-anchor-s3.$key", $value);
    app()->forgetInstance(S3ClientFactory::class);

    expect(fn () => builtAnchor())
        ->toThrow(InvalidArgumentException::class, "chronicle-anchor-s3.$key");
})->with([
    'text' => ['timeout', 'five'],
    'negative' => ['connect_timeout', -1],
    'array' => ['timeout', [[5]]],
]);

it('falls back to the default timeouts for empty values', function () {
    config()->set('chronicle-anchor-s3.connect_timeout', '');
    config()->set('chronicle-anchor-s3.timeout', null);

    expect(s3HttpOptions())->toBe(['connect_timeout' => 2.0, 'timeout' => 5.0]);
});

it('gives a subclass of the anchor its own client too', function () {
    $subclass = new class(['bucket' => 'b'], new S3Client(['region' => 'us-east-1', 'version' => 'latest'])) extends S3ObjectLockAnchor {};
    app()->instance(S3Client::class, new S3Client(['region' => 'ap-south-1', 'version' => 'latest']));

    /** @var S3ObjectLockAnchor $anchor */
    $anchor = app()->makeWith($subclass::class, ['config' => ['bucket' => 'b', 'client' => ['region' => 'eu-north-1']]]);

    expect($anchor->client()->getRegion())->toBe('eu-north-1');
});
