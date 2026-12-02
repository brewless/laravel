<?php

declare(strict_types=1);

use Brewless\Laravel\Queue\JobSignature;
use Brewless\Laravel\Tests\TestCase;

uses(TestCase::class);

/**
 * The vectors this package, the Rust crate and the Go module share. All three
 * derive the signing key from the application key and the environment the
 * same way; the Rust crate and the Go module sign an envelope of their own,
 * this package signs the job's payload with that key.
 *
 * @return array<string, array{string, string, string}>
 */
function sharedDerivations(): array
{
    /** @var array{derivations: list<array{application_key: string, environment: string, signing_key: string}>} $vectors */
    $vectors = json_decode((string) file_get_contents(__DIR__.'/../fixtures/signatures.json'), true, flags: JSON_THROW_ON_ERROR);
    $cases = [];

    foreach ($vectors['derivations'] as $derivation) {
        $cases[$derivation['application_key'].' '.($derivation['environment'] ?: '(none)')] = [$derivation['application_key'], $derivation['environment'], $derivation['signing_key']];
    }

    return $cases;
}

test('the signing key is derived as in the Rust crate and the Go module', function (string $applicationKey, string $environment, string $signingKey): void {
    config(['app.key' => $applicationKey, 'app.previous_keys' => [], 'brewless.ops.job_environment' => $environment]);

    $payload = ['uuid' => 'a1', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'data' => ['command' => 'x'], JobSignature::SIGNED_AT => 1764630000];

    expect(JobSignature::key())->toBe($signingKey)
        ->and(JobSignature::holdsForApplication([...$payload, JobSignature::KEY => JobSignature::sign($payload, $signingKey)]))->toBeTrue();
})->with(sharedDerivations());
