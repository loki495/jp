<?php

declare(strict_types=1);

use App\Http\Middleware\AutoLoginForTrustedRequests;
use App\Http\Middleware\UseStaticAssetsForRemoteHost;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/*
 * Intent: jp sits behind Traefik / a Cloudflare tunnel, so WebAuthn needs the forwarded https scheme
 * and host to be honored, but only from trusted proxies. Trusted by default: 127.0.0.1 and
 * 172.16.0.0/12 (the Docker bridge range). Everything else, including a public client address, must
 * have its X-Forwarded-* headers ignored (this also protects the AutoLoginForTrustedRequests LAN
 * check, which reads $request->ip()). TRUSTED_PROXIES is a comma list (whitespace trimmed, empty
 * entries dropped) and the default is never '*'.
 *
 * ASSUMPTION: a blank TRUSTED_PROXIES (only whitespace and commas) trusts no proxy (empty list)
 * rather than falling back to the default; the Contract does not state this explicitly.
 * The parsing tests boot bootstrap/app.php in a child process with a controlled environment, so
 * they do not depend on .env.
 */

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite(); // @phpstan-ignore method.protected (Pest binds $this to the TestCase at runtime)

    Route::middleware('web')->get('/__proxy-probe', fn () => response()->json([
        'secure' => request()->isSecure(),
        'scheme' => request()->getScheme(),
        'host' => request()->getHost(),
        'ip' => request()->ip(),
        'url' => url('/settings/passkeys'),
    ]));
});

$forwarded = [
    'X-Forwarded-Proto' => 'https',
    'X-Forwarded-Host' => 'jp.example.test',
    'X-Forwarded-Port' => '443',
    'X-Forwarded-For' => '198.51.100.7',
];

describe('forwarded headers', function () use ($forwarded): void {
    test('are honored from the local proxy 127.0.0.1', function () use ($forwarded): void {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk()
            ->assertJson([
                'secure' => true,
                'scheme' => 'https',
                'host' => 'jp.example.test',
                'ip' => '198.51.100.7',
                'url' => 'https://jp.example.test/settings/passkeys',
            ]);
    });

    test('are honored from a docker bridge proxy in 172.16.0.0/12', function (string $proxy) use ($forwarded): void {
        $this->withServerVariables(['REMOTE_ADDR' => $proxy])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk()
            ->assertJson(['secure' => true, 'host' => 'jp.example.test', 'ip' => '198.51.100.7']);
    })->with(['172.18.0.17', '172.16.0.1', '172.31.255.254']);

    test('are ignored from a public client address', function () use ($forwarded): void {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk();

        expect($response->json('secure'))->toBeFalse()
            ->and($response->json('scheme'))->toBe('http')
            ->and($response->json('host'))->not->toBe('jp.example.test')
            ->and($response->json('ip'))->toBe('203.0.113.9')
            ->and($response->json('url'))->not->toContain('jp.example.test');
    });

    test('are ignored from addresses just outside 172.16.0.0/12', function (string $client) use ($forwarded): void {
        $response = $this->withServerVariables(['REMOTE_ADDR' => $client])
            ->getJson('/__proxy-probe', $forwarded)
            ->assertOk();

        expect($response->json('secure'))->toBeFalse()
            ->and($response->json('ip'))->toBe($client);
    })->with(['172.15.255.255', '172.32.0.1', '10.0.0.5', '192.168.1.6']);

    test('a spoofed forwarded host from a public client never reaches generated urls', function (): void {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/__proxy-probe', [
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'evil.example.test',
            ])
            ->assertOk();

        expect(json_encode($response->json()))->not->toContain('evil.example.test');
    });

    test('the login page links stay on the real host for an untrusted client', function (): void {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->get(route('login'), ['X-Forwarded-Host' => 'evil.example.test', 'X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertDontSee('evil.example.test', false);
    });
});

describe('TRUSTED_PROXIES parsing', function (): void {
    /**
     * Boot bootstrap/app.php in a child process with a controlled environment and return the
     * proxies the TrustProxies middleware is configured to always trust.
     *
     * @param  array<string, string>  $env
     */
    function trustedProxiesFor(array $env): mixed
    {
        $script = <<<'PHP'
            require getenv('JP_BASE').'/vendor/autoload.php';
            $app = require getenv('JP_BASE').'/bootstrap/app.php';
            $app->make(Illuminate\Contracts\Http\Kernel::class);
            echo json_encode((new ReflectionProperty(Illuminate\Http\Middleware\TrustProxies::class, 'alwaysTrustProxies'))->getValue());
            PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            base_path(),
            ['JP_BASE' => base_path(), 'PATH' => (string) getenv('PATH'), 'APP_ENV' => 'testing'] + $env,
        );

        expect($process)->not->toBeFalse();

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exit = proc_close($process);

        expect($exit)->toBe(0, $stderr);

        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }

    test('defaults to loopback and the docker bridge range when unset', function (): void {
        expect(trustedProxiesFor([]))->toBe(['127.0.0.1', '172.16.0.0/12']);
    });

    test('never defaults to trusting every proxy', function (): void {
        $proxies = trustedProxiesFor([]);

        expect($proxies)->not->toBe('*')
            ->and($proxies)->not->toContain('*');
    });

    test('parses a comma separated list and trims whitespace', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => ' 10.0.0.5 , 192.168.0.0/16 ']))
            ->toBe(['10.0.0.5', '192.168.0.0/16']);
    });

    test('drops empty entries', function (): void {
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => '10.0.0.5,,192.168.0.0/16,']))
            ->toBe(['10.0.0.5', '192.168.0.0/16']);
    });

    test('a blank value trusts no proxy', function (string $blank): void {
        // proc_open drops empty env entries, so blank values are passed as whitespace only.
        expect(trustedProxiesFor(['TRUSTED_PROXIES' => $blank]))->toBe([]);
    })->with([' ', '   ', ' , ,']);

    test('the running application keeps the always-trusted list out of wildcard mode', function (): void {
        $property = new ReflectionProperty(TrustProxies::class, 'alwaysTrustProxies');

        $proxies = $property->getValue();

        expect($proxies)->toBeArray()
            ->and(in_array('*', $proxies, true))->toBeFalse();
    });
});

describe('configuration files', function (): void {
    test('.env.example documents TRUSTED_PROXIES', function (): void {
        expect(file_get_contents(base_path('.env.example')))->toContain('TRUSTED_PROXIES=');
    });

    test('.env defines TRUSTED_PROXIES', function (): void {
        if (! is_file(base_path('.env'))) {
            $this->markTestSkipped('No .env file present.');
        }

        expect(file_get_contents(base_path('.env')))->toContain('TRUSTED_PROXIES=');
    });
});

describe('middleware registration', function (): void {
    test('keeps the static asset and auto-login middleware in the web group', function (): void {
        $groups = app('router')->getMiddlewareGroups();

        expect($groups['web'])
            ->toContain(UseStaticAssetsForRemoteHost::class)
            ->toContain(AutoLoginForTrustedRequests::class);
    });
});
