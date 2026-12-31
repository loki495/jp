<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;
use Tests\TestCase;

/*
 * Intent: the Volt page settings.passkeys (/settings/passkeys). It renders the heading, the empty
 * state and the user's own passkeys, is reachable only by signed-in users (route behind auth; the starter kit's User does not
 * implement MustVerifyEmail, so the verified middleware is a no-op here), and a user can
 * only ever delete their own passkey (another user's id is not found and the row stays).
 * ensurePasswordConfirmed() is the page's password-confirmation gate: true when the session's
 * auth.password_confirmed_at is within config auth.password_timeout, otherwise it redirects to
 * password.confirm with settings.passkeys as the intended URL and returns false.
 *
 * ASSUMPTION (Contract names only the methods): the component exposes confirmDelete(int),
 * deletePasskey(), closeDeleteModal() and ensurePasswordConfirmed(): bool; no property name is
 * pinned, so effects are asserted through the database and the rendered HTML.
 */

beforeEach(function (): void {
    /** @var TestCase $this */
    $this->withoutVite(); // @phpstan-ignore method.protected (Pest binds $this to the TestCase at runtime)
});

describe('page', function (): void {
    test('shows the Passkeys heading and the empty state', function (): void {
        $this->actingAs(User::factory()->create())
            ->get(route('settings.passkeys'))
            ->assertOk()
            ->assertSee('Passkeys')
            ->assertSee('No passkeys yet');
    });

    test('lives at /settings/passkeys', function (): void {
        expect(route('settings.passkeys', absolute: false))->toBe('/settings/passkeys');
    });

    test('lists the user\'s own passkeys and drops the empty state', function (): void {
        $user = User::factory()->create();
        insertPasskey($user, ['name' => 'Work laptop']);
        insertPasskey($user, ['name' => 'Phone', 'last_used_at' => now()->subDay()]);

        $this->actingAs($user)
            ->get(route('settings.passkeys'))
            ->assertOk()
            ->assertSee('Work laptop')
            ->assertSee('Phone')
            ->assertDontSee('No passkeys yet');
    });

    test('never lists another user\'s passkeys', function (): void {
        $user = User::factory()->create();
        insertPasskey(User::factory()->create(), ['name' => 'Someone else laptop']);

        $this->actingAs($user)
            ->get(route('settings.passkeys'))
            ->assertOk()
            ->assertDontSee('Someone else laptop')
            ->assertSee('No passkeys yet');
    });

    test('redirects guests to the login page', function (): void {
        $this->get(route('settings.passkeys'))->assertRedirect(route('login'));
    });

    test('is registered behind the auth middleware', function (): void {
        $route = Route::getRoutes()->getByName('settings.passkeys');

        expect($route)->not->toBeNull()
            ->and($route?->gatherMiddleware())->toContain('auth');
    });

    test('shows the registration component\'s Add passkey label', function (): void {
        $this->actingAs(User::factory()->create())
            ->get(route('settings.passkeys'))
            ->assertOk()
            ->assertSee('Add passkey');
    });
});

describe('navigation', function (): void {
    test('the settings layout links to the Passkeys page', function (): void {
        $this->actingAs(User::factory()->create())
            ->get(route('settings.profile'))
            ->assertOk()
            ->assertSee('Passkeys')
            ->assertSee(route('settings.passkeys'), false);
    });

    test('the other settings pages are still reachable', function (): void {
        $this->actingAs(User::factory()->create());

        foreach (['settings.profile', 'settings.password', 'settings.appearance'] as $name) {
            $this->get(route($name))->assertOk();
        }
    });
});

describe('deleting through the confirm modal', function (): void {
    beforeEach(function (): void {
        session(confirmedSession());
    });

    test('deletes the user\'s own passkey', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user, ['name' => 'Work laptop']);
        $kept = insertPasskey($user, ['name' => 'Phone']);

        Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->call('deletePasskey');

        $this->assertDatabaseMissing('passkeys', ['id' => $mine]);
        $this->assertDatabaseHas('passkeys', ['id' => $kept]);
    });

    test('opening the modal alone deletes nothing', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        Volt::test('settings.passkeys')->call('confirmDelete', $mine);

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    test('cancelling the modal deletes nothing', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        $component = Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->call('closeDeleteModal');

        try {
            $component->call('deletePasskey');
        } catch (Throwable) {
            // Nothing is selected after cancelling; a handled refusal is acceptable, a deletion is not.
        }

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    test('cannot open the modal for another user\'s passkey', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $foreign = insertPasskey(User::factory()->create(), ['name' => 'Foreign']);

        $component = Volt::test('settings.passkeys');

        // Not found: the component aborts with a 404, which Livewire turns into the response status.
        $component->call('confirmDelete', $foreign)->assertStatus(404);

        try {
            $component->call('deletePasskey');
        } catch (Throwable) {
            // Nothing valid is selected; the only requirement is that the row stays.
        }

        $this->assertDatabaseHas('passkeys', ['id' => $foreign]);
    });

    test('a missing passkey id is not found and deletes nothing', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        Volt::test('settings.passkeys')->call('confirmDelete', 999999)->assertStatus(404);

        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });
});

describe('deleting without a recent password confirmation', function (): void {
    test('confirmDelete only redirects to password.confirm and leaves the row', function (): void {
        $user = User::factory()->create();
        $this->actingAs($user);

        $mine = insertPasskey($user);

        Volt::test('settings.passkeys')
            ->call('confirmDelete', $mine)
            ->assertRedirect(route('password.confirm'))
            ->assertSet('showDeleteModal', false);

        expect([route('settings.passkeys'), route('settings.passkeys', absolute: false)])
            ->toContain(session('url.intended'));
        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    });

    test('deletePasskey redirects to password.confirm when the confirmation lapsed after opening the modal', function (string $lapse): void {
        $user = User::factory()->create();
        $this->actingAs($user);
        session(confirmedSession());

        $mine = insertPasskey($user);

        $component = Volt::test('settings.passkeys')->call('confirmDelete', $mine);

        if ($lapse === 'forgotten') {
            session()->forget('auth.password_confirmed_at');
        } else {
            session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') - 60]);
        }

        $component->call('deletePasskey')
            ->assertRedirect(route('password.confirm'));

        expect([route('settings.passkeys'), route('settings.passkeys', absolute: false)])
            ->toContain(session('url.intended'));
        $this->assertDatabaseHas('passkeys', ['id' => $mine]);
    })->with(['forgotten', 'expired']);
});

describe('ensurePasswordConfirmed', function (): void {
    test('returns true without redirecting when the password was confirmed recently', function (): void {
        $this->actingAs(User::factory()->create());
        session(confirmedSession());

        Volt::test('settings.passkeys')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(true)
            ->assertNoRedirect();
    });

    test('is still true just inside the password timeout', function (): void {
        $this->actingAs(User::factory()->create());
        session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') + 60]);

        Volt::test('settings.passkeys')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(true)
            ->assertNoRedirect();
    });

    test('returns false and redirects to password.confirm when never confirmed', function (): void {
        $this->actingAs(User::factory()->create());

        Volt::test('settings.passkeys')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));

        expect([route('settings.passkeys'), route('settings.passkeys', absolute: false)])
            ->toContain(session('url.intended'));
    });

    test('returns false and redirects when the confirmation is older than the timeout', function (): void {
        $this->actingAs(User::factory()->create());
        session(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') - 60]);

        Volt::test('settings.passkeys')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));

        expect([route('settings.passkeys'), route('settings.passkeys', absolute: false)])
            ->toContain(session('url.intended'));
    });

    test('honours a shorter configured timeout', function (): void {
        $this->actingAs(User::factory()->create());
        config(['auth.password_timeout' => 60]);
        session(['auth.password_confirmed_at' => time() - 600]);

        Volt::test('settings.passkeys')
            ->call('ensurePasswordConfirmed')
            ->assertReturned(false)
            ->assertRedirect(route('password.confirm'));
    });
});
