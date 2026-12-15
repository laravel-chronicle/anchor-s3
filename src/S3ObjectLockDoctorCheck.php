<?php

declare(strict_types=1);

namespace Chronicle\AnchorS3;

use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Aws\S3\S3Client;
use Chronicle\Contracts\DoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * The checks of `chronicle:doctor` (core 1.18+) for each anchor provider on
 * S3ObjectLockAnchor: the bucket can be reached, versioning and Object Lock
 * are on, and the retention the provider locks anchors with.
 *
 * Three read calls for each bucket: GetBucketVersioning,
 * GetObjectLockConfiguration and ListObjectVersions. It writes nothing: an object it wrote under
 * Object Lock could not be deleted again.
 *
 * Nothing is checked while anchoring is off. A provider that can't be loaded,
 * a missing bucket for one, is left to the Anchoring check of Chronicle.
 *
 * IAM: s3:GetBucketVersioning, s3:GetBucketObjectLockConfiguration and
 * s3:ListBucketVersions on the bucket.
 */
final class S3ObjectLockDoctorCheck implements DoctorCheck
{
    public function __construct(
        private readonly Container $container,
    ) {
        //
    }

    public function group(): string
    {
        return 'S3 Object Lock';
    }

    public function run(): iterable
    {
        /** @var mixed $anchoring */
        $anchoring = Config::get('chronicle.anchoring');

        // The same test as AnchorManager::enabled().
        if (! is_array($anchoring) || ! (bool) ($anchoring['enabled'] ?? false)) {
            return;
        }

        $providers = $anchoring['providers'] ?? [];

        foreach (is_array($providers) ? $providers : [] as $name => $config) {
            if (! is_array($config) || ($anchor = $this->anchor($config)) === null) {
                continue;
            }

            yield from $this->bucket((string) $name, $anchor);
            yield $this->retention((string) $name, $config, $anchor);
        }
    }

    /**
     * The provider as AnchorManager builds it, or null when it is not on
     * S3ObjectLockAnchor or can't be built.
     *
     * @param  array<mixed>  $config
     */
    private function anchor(array $config): ?S3ObjectLockAnchor
    {
        $class = $config['provider'] ?? null;

        if (! is_string($class) || ! is_a(ltrim($class, '\\'), S3ObjectLockAnchor::class, true)) {
            return null;
        }

        try {
            $anchor = $this->container->makeWith(ltrim($class, '\\'), ['config' => $config]);
        } catch (Throwable) {
            // The Anchoring check of Chronicle reports it, with the reason.
            return null;
        }

        return $anchor instanceof S3ObjectLockAnchor ? $anchor : null;
    }

    /**
     * Whether the bucket can be reached, has versioning and Object Lock on,
     * and its anchor versions can be listed.
     *
     * @return iterable<DoctorResult>
     */
    private function bucket(string $name, S3ObjectLockAnchor $anchor): iterable
    {
        $bucket = $anchor->bucket();
        $prefix = $anchor->prefix();
        $label = "Bucket $bucket ($name)";

        try {
            $s3 = $anchor->client();
            $versioning = $s3->getBucketVersioning(['Bucket' => $bucket]);
        } catch (Throwable $e) {
            yield $this->unreachable($label, $e);
            yield DoctorResult::skipped("Versioning, Object Lock and listing of $bucket: not checked, because the bucket can't be read");

            return;
        }

        yield DoctorResult::ok("$label can be reached");

        $status = $versioning['Status'] ?? null;

        yield $status === 'Enabled'
            ? DoctorResult::ok("Versioning is on for $bucket")
            : DoctorResult::failure(
                $status === 'Suspended' ? "Versioning is suspended for $bucket" : "Versioning is off for $bucket",
                "Turn it on: aws s3api put-bucket-versioning --bucket $bucket --versioning-configuration Status=Enabled.",
            );

        yield $this->objectLock($s3, $bucket);
        yield $this->listing($s3, $bucket, $prefix);
    }

    /**
     * Whether the versions of anchors can be listed: verify() needs it to find
     * the first version of each anchor's key.
     */
    private function listing(S3Client $s3, string $bucket, string $prefix): DoctorResult
    {
        try {
            $s3->listObjectVersions(['Bucket' => $bucket, 'Prefix' => "$prefix/", 'MaxKeys' => 1]);
        } catch (Throwable $e) {
            return DoctorResult::failure(
                "The anchor versions in $bucket can't be listed (".self::code($e).')',
                'Allow s3:ListBucketVersions on the bucket: chronicle:verify --anchors needs it to find the first version of each anchor.',
            );
        }

        return DoctorResult::ok("The anchor versions in $bucket can be listed");
    }

    private function objectLock(S3Client $s3, string $bucket): DoctorResult
    {
        $off = DoctorResult::failure(
            "Object Lock is off for $bucket",
            "Once versioning is on, turn it on: aws s3api put-object-lock-configuration --bucket $bucket --object-lock-configuration '{\"ObjectLockEnabled\":\"Enabled\"}'.",
        );

        try {
            $result = $s3->getObjectLockConfiguration(['Bucket' => $bucket]);
        } catch (Throwable $e) {
            if ($e instanceof AwsException && $e->getAwsErrorCode() === 'ObjectLockConfigurationNotFoundError') {
                return $off;
            }

            return DoctorResult::failure(
                "Object Lock of $bucket can't be read (".self::code($e).')',
                'Check that the IAM principal may call s3:GetBucketObjectLockConfiguration on the bucket.',
            );
        }

        /** @var mixed $configuration */
        $configuration = $result['ObjectLockConfiguration'] ?? null;
        $enabled = is_array($configuration) ? ($configuration['ObjectLockEnabled'] ?? null) : null;

        return $enabled === 'Enabled' ? DoctorResult::ok("Object Lock is on for $bucket") : $off;
    }

    private function unreachable(string $label, Throwable $e): DoctorResult
    {
        // Only the error code: AWS messages can name the IAM principal.
        return match (true) {
            $e instanceof CredentialsException => DoctorResult::failure(
                "$label can't be reached: no AWS credentials were found",
                'Give the application credentials through the AWS credential chain: environment, profile or IAM role.',
            ),
            $e instanceof AwsException && $e->getAwsErrorCode() === 'NoSuchBucket' => DoctorResult::failure(
                "$label does not exist",
                'Check the bucket name, and the region of the S3 client (client.region of the provider, or AWS_DEFAULT_REGION).',
            ),
            $e instanceof AwsException => DoctorResult::failure(
                "$label can't be reached (".self::code($e).')',
                'Check the bucket name, the region (client.region of the provider, or AWS_DEFAULT_REGION), and that the IAM principal may call s3:GetBucketVersioning on the bucket.',
            ),
            default => DoctorResult::failure(
                "$label can't be reached (".class_basename($e).')',
                'Check the bucket name, and the region of the S3 client (client.region of the provider, or AWS_DEFAULT_REGION).',
            ),
        };
    }

    /**
     * The retention the provider locks anchors with, and a warning when the
     * config asks for another one that it does not take.
     *
     * @param  array<mixed>  $config
     */
    private function retention(string $name, array $config, S3ObjectLockAnchor $anchor): DoctorResult
    {
        $mode = $anchor->mode();
        $days = $anchor->retainDays();
        $delay = $anchor->maxDelayDays();
        $locks = "$name locks anchors in $mode mode for $days days, and verifies anchors written up to $delay days after their checkpoint";

        /** @var mixed $setMode */
        $setMode = $config['mode'] ?? null;

        if ($setMode !== null && $setMode !== '' && $setMode !== $mode) {
            return DoctorResult::warning(
                "$locks: its mode ".self::show($setMode).' is not GOVERNANCE or COMPLIANCE',
                'Set mode to GOVERNANCE or COMPLIANCE, in capitals.',
            );
        }

        /** @var mixed $setDays */
        $setDays = $config['retain_days'] ?? null;

        if ($setDays !== null && $setDays !== '' && S3ObjectLockAnchor::parseDays($setDays) === null) {
            return DoctorResult::warning(
                "$locks: its retain_days ".self::show($setDays).' is not a whole number above 0',
                'Set retain_days to a whole number of days, such as 3650.',
            );
        }

        /** @var mixed $setDelay */
        $setDelay = $config['max_delay_days'] ?? null;

        if ($setDelay !== null && $setDelay !== '' && S3ObjectLockAnchor::parseDays($setDelay) === null) {
            return DoctorResult::warning(
                "$locks: its max_delay_days ".self::show($setDelay).' is not a whole number above 0',
                'Set max_delay_days to a whole number of days, such as 7.',
            );
        }

        return DoctorResult::ok($locks);
    }

    private static function code(Throwable $e): string
    {
        if (! $e instanceof AwsException) {
            return 'unknown error';
        }

        return $e->getAwsErrorCode() ?? ($e->isConnectionError() ? 'connection error' : 'unknown error');
    }

    private static function show(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
