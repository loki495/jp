<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passkeys\Support\WebAuthn;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(Tests\TestCase::class)
    ->use(Illuminate\Foundation\Testing\RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something(): void
{
    // ..
}

/**
 * Insert a passkey row for a user straight into the `passkeys` table.
 *
 * Written against the table shape the laravel/passkeys migration defines (user_id, name,
 * credential_id unique, credential json, last_used_at, timestamps) and not against the
 * Passkey model or a factory. The default credential column is a serialized webauthn
 * CredentialRecord the package can load (see validCredentialRecordJson), so verification
 * reaches the real signature/ceremony rejection path instead of failing while loading it.
 *
 * @param  array<string, mixed>  $overrides
 * @return int the new passkey id
 */
function insertPasskey(User $user, array $overrides = []): int
{
    $row = array_merge([
        'user_id' => $user->id,
        'name' => 'Passkey '.Str::random(8),
        'credential_id' => Str::random(43),
        'credential' => null,
        'last_used_at' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    $row['credential'] ??= validCredentialRecordJson((string) $row['credential_id']);

    return (int) DB::table('passkeys')->insertGetId($row);
}

/**
 * A serialized webauthn CredentialRecord that the package can deserialize. The public key is not a
 * real COSE key, so any assertion checked against it is rejected, which is what the tests need.
 */
function validCredentialRecordJson(string $credentialId): string
{
    return WebAuthn::toJson(new CredentialRecord(
        publicKeyCredentialId: $credentialId,
        type: 'public-key',
        transports: [],
        attestationType: 'none',
        trustPath: new EmptyTrustPath,
        aaguid: Uuid::fromString('00000000-0000-0000-0000-000000000000'),
        credentialPublicKey: 'not-a-real-cose-key',
        userHandle: 'test-user-handle',
        counter: 0,
    ));
}

/**
 * Session data that marks the password as recently confirmed (the password.confirm middleware).
 *
 * @return array<string, int>
 */
function confirmedSession(): array
{
    return ['auth.password_confirmed_at' => time()];
}

/**
 * A structurally valid but cryptographically forged WebAuthn assertion body.
 *
 * @return array<string, mixed>
 */
function forgedPasskeyAssertion(?string $credentialId = null): array
{
    $credentialId ??= rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

    return [
        'credential' => [
            'id' => $credentialId,
            'rawId' => $credentialId,
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => rtrim(strtr(base64_encode('{"type":"webauthn.get","challenge":"AAAA","origin":"https://evil.example.test"}'), '+/', '-_'), '='),
                'authenticatorData' => rtrim(strtr(base64_encode(str_repeat("\0", 37)), '+/', '-_'), '='),
                'signature' => rtrim(strtr(base64_encode('not-a-real-signature'), '+/', '-_'), '='),
                'userHandle' => null,
            ],
        ],
    ];
}
