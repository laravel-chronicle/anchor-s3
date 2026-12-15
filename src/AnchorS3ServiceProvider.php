<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\S3\S3Client;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registers S3ObjectLockAnchor with its own S3 client, built by
 * S3ClientFactory from the chronicle-anchor-s3 config and the provider's
 * 'client' options. Aws\S3\S3Client is not bound for the application: other
 * code that resolves it does not get the anchor's client, and an S3Client
 * bound by the application or another package is not used for anchors.
 *
 * AnchorManager resolves a provider with makeWith(..., ['config' => ...]); a
 * before-resolving callback reads the 'client' options from that config.
 *
 * Environment variables:
 *   AWS_DEFAULT_REGION    - S3 region (e.g. 'eu-west-1'), unless the provider
 *                           sets client.region
 *   CHRONICLE_S3_ANCHOR_CONNECT_TIMEOUT, CHRONICLE_S3_ANCHOR_TIMEOUT - seconds
 *                           to wait for a connection (default 2) and for a
 *                           whole request (default 5); 0 turns one off
 *   AWS_ACCESS_KEY_ID     - AWS credentials (omit when using EC2/ECS IAM roles)
 *   AWS_SECRET_ACCESS_KEY
 */
class AnchorS3ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chronicle-anchor-s3.php', 'chronicle-anchor-s3');

        $this->app->singleton(S3ClientFactory::class);

        // For S3ObjectLockAnchor and any subclass: its S3Client comes from the
        // factory, with the 'client' options of the config it is built with.
        $this->app->beforeResolving(S3ObjectLockAnchor::class, function (string $abstract, array $parameters, Container $app): void {
            $config = $parameters['config'] ?? [];
            $options = is_array($config) ? ($config['client'] ?? []) : [];

            if (! is_array($options)) {
                throw new InvalidArgumentException('The client of an S3ObjectLockAnchor provider must be an array of S3Client options.');
            }

            /** @var array<string, mixed> $options */
            $app->when($abstract)
                ->needs(S3Client::class)
                ->give(fn (Container $app): S3Client => $app->make(S3ClientFactory::class)->make($options));
        });

        // chronicle:doctor (core 1.18+) runs every check with this tag. On an
        // older core nothing reads the tag, so this package does not need 1.18.
        $this->app->tag([S3ObjectLockDoctorCheck::class], 'chronicle.doctor');
    }
}
