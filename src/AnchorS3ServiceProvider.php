<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\S3\S3Client;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

/**
 * Registers a default S3Client singleton resolved from environment variables.
 * S3ObjectLockAnchor receives this client via the container (AnchorManager
 * resolves the provider with makeWith(..., ['config' => ...]) and autowires the
 * S3Client argument).
 *
 * Environment variables:
 *   AWS_DEFAULT_REGION    - S3 region (e.g. 'eu-west-1')
 *   CHRONICLE_S3_ANCHOR_CONNECT_TIMEOUT, CHRONICLE_S3_ANCHOR_TIMEOUT - seconds
 *                           to wait for a connection (default 2) and for a
 *                           whole request (default 5); 0 turns one off
 *   AWS_ACCESS_KEY_ID     - AWS credentials (omit when using EC2/ECS IAM roles)
 *   AWS_SECRET_ACCESS_KEY
 *
 * To override (custom credentials/endpoint), re-bind Aws\S3\S3Client in your
 * application's AppServiceProvider.
 */
class AnchorS3ServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/chronicle-anchor-s3.php', 'chronicle-anchor-s3');

        $this->app->singleton(S3Client::class, function (): S3Client {
            /** @var string $region */
            $region = config('chronicle-anchor-s3.region', 'us-east-1');

            return new S3Client([
                'region' => $region,
                'version' => 'latest',
                'http' => [
                    'connect_timeout' => self::seconds('connect_timeout', 2.0),
                    'timeout' => self::seconds('timeout', 5.0),
                ],
            ]);
        });

        // chronicle:doctor (core 1.18+) runs every check with this tag. On an
        // older core nothing reads the tag, so this package does not need 1.18.
        $this->app->tag([S3ObjectLockDoctorCheck::class], 'chronicle.doctor');
    }

    /**
     * A timeout from the chronicle-anchor-s3 config, in seconds. Empty means
     * the default, 0 means no timeout.
     */
    private static function seconds(string $key, float $default): float
    {
        /** @var mixed $value */
        $value = config("chronicle-anchor-s3.$key");

        if ($value === null || $value === '') {
            return $default;
        }

        if (! is_numeric($value) || (float) $value < 0) {
            throw new InvalidArgumentException(
                "chronicle-anchor-s3.$key must be a number of seconds, 0 or more."
            );
        }

        return (float) $value;
    }
}
