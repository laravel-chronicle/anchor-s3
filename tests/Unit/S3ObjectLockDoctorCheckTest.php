<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\Exception\CredentialsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Chronicle\AnchorS3\S3ClientFactory;
use Chronicle\AnchorS3\S3ObjectLockAnchor;
use Chronicle\AnchorS3\S3ObjectLockDoctorCheck;
use Chronicle\Doctor\DoctorResult;
use Chronicle\Doctor\DoctorStatus;
use Illuminate\Support\Facades\Artisan;

/**
 * Binds an S3Client that answers with the given responses, in order, and
 * records the name and bucket of every call.
 *
 * @param  list<Result|callable>  $responses
 * @return ArrayObject<int, string>
 */
function s3DoctorAnswers(array $responses): ArrayObject
{
    $asked = new ArrayObject;
    $mock = new MockHandler($responses);

    useS3Client(new S3Client([
        'region' => 'us-east-1',
        'version' => 'latest',
        'retries' => 0,
        'credentials' => ['key' => 'AKIAIOSFODNN7EXAMPLE', 'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY'],
        'handler' => function (CommandInterface $cmd, $request) use ($mock, $asked) {
            $asked[] = $cmd->getName().':'.$cmd['Bucket'];

            return $mock($cmd, $request);
        },
    ]));

    return $asked;
}

/**
 * @param  array<string, mixed>  $extra
 */
function s3DoctorUse(array $extra = [], string $name = 's3-object-lock'): void
{
    config([
        'chronicle.anchoring.enabled' => true,
        "chronicle.anchoring.providers.$name" => $extra + [
            'provider' => S3ObjectLockAnchor::class,
            'bucket' => 'worm-bucket',
        ],
    ]);
}

function s3DoctorVersioning(?string $status = 'Enabled'): Result
{
    return new Result($status === null ? [] : ['Status' => $status]);
}

function s3DoctorObjectLock(): Result
{
    return new Result(['ObjectLockConfiguration' => ['ObjectLockEnabled' => 'Enabled']]);
}

/**
 * The error S3 sends for a bucket that has no Object Lock.
 */
function s3DoctorError(string $code, string $message = 'error'): callable
{
    return fn (CommandInterface $cmd) => new S3Exception($message, $cmd, ['code' => $code]);
}

/**
 * @return list<DoctorResult>
 */
function s3Doctor(): array
{
    return iterator_to_array(app(S3ObjectLockDoctorCheck::class)->run(), false);
}

/**
 * @param  list<DoctorResult>  $results
 * @return list<DoctorStatus>
 */
function s3DoctorStatuses(array $results): array
{
    return array_map(fn (DoctorResult $r) => $r->status, $results);
}

it('is grouped under S3 Object Lock', function () {
    expect(app(S3ObjectLockDoctorCheck::class)->group())->toBe('S3 Object Lock');
});

it('is tagged for chronicle:doctor', function () {
    $checks = iterator_to_array(app()->tagged('chronicle.doctor'), false);

    expect(array_map(fn (object $check) => $check::class, $checks))->toContain(S3ObjectLockDoctorCheck::class);
});

it('reports nothing while anchoring is off', function () {
    s3DoctorUse();
    config(['chronicle.anchoring.enabled' => false]);
    $asked = s3DoctorAnswers([]);

    expect(s3Doctor())->toBe([])
        ->and($asked->getArrayCopy())->toBe([]);
});

it('reports nothing when no provider is on S3ObjectLockAnchor', function () {
    config([
        'chronicle.anchoring.enabled' => true,
        'chronicle.anchoring.providers' => ['rfc3161' => ['provider' => 'Chronicle\\Anchoring\\Rfc3161Anchor', 'url' => 'https://tsa.example']],
    ]);
    $asked = s3DoctorAnswers([]);

    expect(s3Doctor())->toBe([])
        ->and($asked->getArrayCopy())->toBe([]);
});

it('leaves a provider that cannot be loaded to the Anchoring check', function () {
    // No bucket: the constructor throws, and Chronicle's own check names it.
    s3DoctorUse(['bucket' => null]);
    $asked = s3DoctorAnswers([]);

    expect(s3Doctor())->toBe([])
        ->and($asked->getArrayCopy())->toBe([]);
});

it('passes a reachable bucket with versioning and Object Lock on, with read calls only', function () {
    s3DoctorUse();
    $asked = s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock()]);

    $results = s3Doctor();

    expect($asked->getArrayCopy())->toBe(['GetBucketVersioning:worm-bucket', 'GetObjectLockConfiguration:worm-bucket'])
        ->and(s3DoctorStatuses($results))->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok])
        ->and($results[0]->message)->toBe('Bucket worm-bucket (s3-object-lock) can be reached')
        ->and($results[1]->message)->toBe('Versioning is on for worm-bucket')
        ->and($results[2]->message)->toBe('Object Lock is on for worm-bucket')
        ->and($results[3]->message)->toBe('s3-object-lock locks anchors in GOVERNANCE mode for 3650 days');
});

it('fails a bucket with versioning and Object Lock off', function (?string $status, string $message) {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorVersioning($status), s3DoctorError('ObjectLockConfigurationNotFoundError')]);

    $results = s3Doctor();

    expect(s3DoctorStatuses($results))->toBe([DoctorStatus::Ok, DoctorStatus::Failure, DoctorStatus::Failure, DoctorStatus::Ok])
        ->and($results[1]->message)->toBe($message)
        ->and($results[1]->fix)->toContain('put-bucket-versioning --bucket worm-bucket')
        ->and($results[2]->message)->toBe('Object Lock is off for worm-bucket')
        ->and($results[2]->fix)->toContain('put-object-lock-configuration --bucket worm-bucket');
})->with([
    'never turned on' => [null, 'Versioning is off for worm-bucket'],
    'suspended' => ['Suspended', 'Versioning is suspended for worm-bucket'],
]);

it('fails a versioned bucket without Object Lock', function () {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorError('ObjectLockConfigurationNotFoundError')]);

    expect(s3DoctorStatuses(s3Doctor()))->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Failure, DoctorStatus::Ok]);
});

it('fails Object Lock when the configuration does not say Enabled', function () {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorVersioning(), new Result(['ObjectLockConfiguration' => []])]);

    expect(s3Doctor()[2]->message)->toBe('Object Lock is off for worm-bucket');
});

it('fails a bucket that does not exist, and skips the rest of its checks', function () {
    s3DoctorUse();
    $asked = s3DoctorAnswers([s3DoctorError('NoSuchBucket')]);

    $results = s3Doctor();

    expect($asked->getArrayCopy())->toBe(['GetBucketVersioning:worm-bucket'])
        ->and(s3DoctorStatuses($results))->toBe([DoctorStatus::Failure, DoctorStatus::Skipped, DoctorStatus::Ok])
        ->and($results[0]->message)->toBe('Bucket worm-bucket (s3-object-lock) does not exist')
        ->and($results[0]->fix)->toContain('AWS_DEFAULT_REGION');
});

it('fails a bucket that cannot be reached, with the AWS error code only', function () {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorError('AccessDenied', 'User: arn:aws:iam::111122223333:role/app is not authorized to perform: s3:GetBucketVersioning')]);

    $results = s3Doctor();

    expect($results[0]->status)->toBe(DoctorStatus::Failure)
        ->and($results[0]->message)->toBe("Bucket worm-bucket (s3-object-lock) can't be reached (AccessDenied)")
        ->and($results[0]->fix)->toContain('s3:GetBucketVersioning')
        ->and($results[1]->status)->toBe(DoctorStatus::Skipped);
});

it('names a connection error when AWS sends no error code', function () {
    s3DoctorUse();
    s3DoctorAnswers([fn (CommandInterface $cmd) => new S3Exception('cURL error 7: Failed to connect', $cmd, ['connection_error' => true])]);

    [$result] = s3Doctor();

    expect($result->status)->toBe(DoctorStatus::Failure)
        ->and($result->message)->toContain('connection error')->not->toContain('cURL');
});

it('fails cleanly when no AWS credentials are found', function () {
    s3DoctorUse();
    s3DoctorAnswers([fn () => new CredentialsException('Error retrieving credentials for arn:aws:iam::111122223333:role/app')]);

    [$result] = s3Doctor();

    expect($result->status)->toBe(DoctorStatus::Failure)
        ->and($result->message)->toContain('no AWS credentials')->not->toContain('role/app');
});

it('fails a bucket on any other error, with the class of the error only', function () {
    s3DoctorUse();
    s3DoctorAnswers([fn () => new RuntimeException('something about arn:aws:iam::111122223333:role/app')]);

    $results = s3Doctor();

    expect(s3DoctorStatuses($results))->toBe([DoctorStatus::Failure, DoctorStatus::Skipped, DoctorStatus::Ok])
        ->and($results[0]->message)->toBe("Bucket worm-bucket (s3-object-lock) can't be reached (RuntimeException)");
});

it('fails Object Lock when its configuration cannot be read', function () {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorError('AccessDenied', 'User: arn:aws:iam::111122223333:role/app is not authorized')]);

    $results = s3Doctor();

    expect($results[2]->status)->toBe(DoctorStatus::Failure)
        ->and($results[2]->message)->toBe("Object Lock of worm-bucket can't be read (AccessDenied)")
        ->and($results[2]->fix)->toContain('s3:GetBucketObjectLockConfiguration');
});

it('reports the retention the provider locks anchors with', function (array $config, string $message) {
    s3DoctorUse($config);
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock()]);

    $result = s3Doctor()[3];

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->message)->toBe($message);
})->with([
    'the defaults' => [[], 's3-object-lock locks anchors in GOVERNANCE mode for 3650 days'],
    'GOVERNANCE' => [['mode' => 'GOVERNANCE', 'retain_days' => 30], 's3-object-lock locks anchors in GOVERNANCE mode for 30 days'],
    'COMPLIANCE' => [['mode' => 'COMPLIANCE', 'retain_days' => 3650], 's3-object-lock locks anchors in COMPLIANCE mode for 3650 days'],
    'an empty mode' => [['mode' => ''], 's3-object-lock locks anchors in GOVERNANCE mode for 3650 days'],
    'retain_days from env()' => [['retain_days' => '365'], 's3-object-lock locks anchors in GOVERNANCE mode for 365 days'],
    'an empty retain_days' => [['retain_days' => ''], 's3-object-lock locks anchors in GOVERNANCE mode for 3650 days'],
]);

it('warns about a mode the provider does not take', function () {
    // 'compliance' is not the exact token: GOVERNANCE is used, not COMPLIANCE.
    s3DoctorUse(['mode' => 'compliance']);
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock()]);

    $result = s3Doctor()[3];

    expect($result->status)->toBe(DoctorStatus::Warning)
        ->and($result->message)->toBe("s3-object-lock locks anchors in GOVERNANCE mode for 3650 days: its mode 'compliance' is not GOVERNANCE or COMPLIANCE")
        ->and($result->fix)->toContain('in capitals');
});

it('warns about a retain_days the provider does not take', function (mixed $days, string $shown) {
    s3DoctorUse(['retain_days' => $days]);
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock()]);

    $result = s3Doctor()[3];

    expect($result->status)->toBe(DoctorStatus::Warning)
        ->and($result->message)->toBe("s3-object-lock locks anchors in GOVERNANCE mode for 3650 days: its retain_days $shown is not a whole number above 0")
        ->and($result->fix)->toBe('Set retain_days to a whole number of days, such as 3650.');
})->with([
    'text' => ['ten years', "'ten years'"],
    'a decimal string' => ['36.5', "'36.5'"],
    'zero' => [0, '0'],
]);

it('checks every provider on the adapter, a subclass or a leading backslash included', function () {
    $subclass = new class(['bucket' => 'x'], makeMockS3Client()) extends S3ObjectLockAnchor {};
    s3DoctorUse(['provider' => '\\'.S3ObjectLockAnchor::class]);
    s3DoctorUse(['provider' => $subclass::class, 'bucket' => 'other-bucket'], 'second');
    $asked = s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock(), s3DoctorVersioning(), s3DoctorObjectLock()]);

    $results = s3Doctor();

    expect($asked->getArrayCopy())->toBe([
        'GetBucketVersioning:worm-bucket', 'GetObjectLockConfiguration:worm-bucket',
        'GetBucketVersioning:other-bucket', 'GetObjectLockConfiguration:other-bucket',
    ])
        ->and($results)->toHaveCount(8)
        ->and($results[4]->message)->toBe('Bucket other-bucket (second) can be reached');
});

it('shows its results in chronicle:doctor', function () {
    s3DoctorUse();
    s3DoctorAnswers([s3DoctorVersioning(), s3DoctorError('ObjectLockConfigurationNotFoundError')]);

    Artisan::call('chronicle:doctor');
    $output = Artisan::output();

    expect($output)->toContain('S3 Object Lock')
        ->toContain('Versioning is on for worm-bucket')
        ->toContain('Object Lock is off for worm-bucket')
        ->toContain('put-object-lock-configuration');
});

it('leaves a bad timeout to the Anchoring check, which names it', function () {
    s3DoctorUse();
    config()->set('chronicle-anchor-s3.timeout', 'five');
    app()->forgetInstance(S3ClientFactory::class);

    expect(s3Doctor())->toBe([]);

    Artisan::call('chronicle:doctor');

    expect(Artisan::output())->toContain('chronicle-anchor-s3.timeout must be a number of seconds');
});

it('checks each bucket with the client of its provider, not an S3Client the application binds', function () {
    // An S3Client bound for something else is never asked (#30).
    s3DoctorUse();
    $asked = s3DoctorAnswers([s3DoctorVersioning(), s3DoctorObjectLock(), new Result([])]);
    app()->instance(S3Client::class, new S3Client([
        'region' => 'us-east-1',
        'version' => 'latest',
        'credentials' => ['key' => 'k', 'secret' => 's'],
        'handler' => fn () => throw new RuntimeException('The application client must not be used.'),
    ]));

    expect(s3DoctorStatuses(s3Doctor()))->toBe([DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok, DoctorStatus::Ok])
        ->and($asked->getArrayCopy())->toBe(['GetBucketVersioning:worm-bucket', 'GetObjectLockConfiguration:worm-bucket']);
});
