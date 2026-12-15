<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\S3\S3Client;
use InvalidArgumentException;

/**
 * Builds the S3 client of each S3ObjectLockAnchor provider: the defaults of
 * the chronicle-anchor-s3 config (region and timeouts), with the provider's
 * 'client' options over them.
 *
 * Only anchors use these clients: the package does not bind Aws\S3\S3Client
 * for the application. To build the clients yourself, bind this class to a
 * subclass whose make() returns your client.
 */
class S3ClientFactory
{
    /** @var array<string, S3Client> */
    private array $clients = [];

    /**
     * The client for these options. A client is reused for the same options
     * while they are plain values; options holding objects or closures, such
     * as a credentials provider, get a new one.
     *
     * @param  array<string, mixed>  $options  any S3Client constructor options
     */
    public function make(array $options = []): S3Client
    {
        $key = self::key($options);

        if ($key !== null && isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        $client = new S3Client(array_replace_recursive($this->defaults(), $options));

        if ($key !== null) {
            $this->clients[$key] = $client;
        }

        return $client;
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        /** @var string $region */
        $region = config('chronicle-anchor-s3.region', 'us-east-1');

        return [
            'region' => $region,
            'version' => 'latest',
            'http' => [
                'connect_timeout' => self::seconds('connect_timeout', 2.0),
                'timeout' => self::seconds('timeout', 5.0),
            ],
        ];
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

    /**
     * A key for options of plain values only, else null.
     *
     * @param  array<mixed>  $options
     */
    private static function key(array $options): ?string
    {
        $plain = true;

        array_walk_recursive($options, function (mixed $value) use (&$plain): void {
            $plain = $plain && ($value === null || is_scalar($value));
        });

        if (! $plain) {
            return null;
        }

        ksort($options);

        return json_encode($options, JSON_THROW_ON_ERROR);
    }
}
