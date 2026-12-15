<?php

declare(strict_types=1);

use Aws\S3\S3Client;

it('binds a default S3Client resolved from the configured region', function () {
    // Drop any previously resolved singleton so the provider's factory closure
    // actually runs against the config we set here.
    app()->forgetInstance(S3Client::class);
    config()->set('chronicle-anchor-s3.region', 'eu-west-1');

    $client = app(S3Client::class);

    expect($client)->toBeInstanceOf(S3Client::class)
        ->and($client->getRegion())->toBe('eu-west-1');
});

/**
 * The HTTP options every command of the default client is sent with.
 *
 * @return array<string, mixed>
 */
function s3HttpOptions(): array
{
    app()->forgetInstance(S3Client::class);

    return app(S3Client::class)->getCommand('GetObject', ['Bucket' => 'b', 'Key' => 'k'])['@http'];
}

it('builds the S3Client with a 2 second connect and 5 second request timeout by default', function () {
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
    app()->forgetInstance(S3Client::class);

    expect(fn () => app(S3Client::class))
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
