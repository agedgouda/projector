<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\Features;
use Laravel\Passkeys\Passkey;

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function fakeCredential(): array
{
    return [
        'id' => 'abc',
        'rawId' => 'abc',
        'type' => 'public-key',
        'response' => ['clientDataJSON' => 'not-real'],
    ];
}

function createPasskeyFor(User $user, string $name = 'MacBook'): Passkey
{
    return $user->passkeys()->create([
        'name' => $name,
        'credential_id' => fake()->uuid(),
        'credential' => ['publicKeyCredentialId' => 'x'],
    ]);
}

it('has the passkeys feature enabled', function () {
    expect(Features::enabled(Features::passkeys()))->toBeTrue()
        ->and(new User)->toBeInstanceOf(PasskeyUser::class);
});

it('renders the passkeys settings page with the user\'s passkeys only', function () {
    $user = User::factory()->create();
    createPasskeyFor($user, 'Work MacBook');
    createPasskeyFor(User::factory()->create(), 'Someone else');

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('passkeys.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/Passkeys')
            ->has('passkeys', 1)
            ->where('passkeys.0.name', 'Work MacBook')
        );
});

it('requires password confirmation for the passkeys settings page', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('passkeys.index'))
        ->assertRedirect(route('password.confirm'));
});

it('redirects guests away from the passkeys settings page', function () {
    $this->get(route('passkeys.index'))->assertRedirect(route('login', ['expired' => 1]));
});

it('returns login options to guests and stores the challenge in the session', function () {
    $this->getJson(route('passkey.login-options'))
        ->assertSuccessful()
        ->assertJsonStructure(['options' => ['challenge']])
        ->assertSessionHas('passkey.verification_options');
});

it('does not offer login options to authenticated users', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('passkey.login-options'))
        ->assertRedirect();
});

it('rejects a passkey login without a pending challenge', function () {
    $this->postJson(route('passkey.login'), ['credential' => fakeCredential()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('credential');

    $this->assertGuest();
});

it('rejects a passkey login with a malformed credential', function () {
    $this->getJson(route('passkey.login-options'))->assertSuccessful();

    $this->postJson(route('passkey.login'), ['credential' => ['id' => 'abc']])
        ->assertUnprocessable();

    $this->assertGuest();
});

it('returns registration options including the user entity once the password is confirmed', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->getJson(route('passkey.registration-options'))
        ->assertSuccessful()
        ->assertJsonPath('options.user.name', $user->email)
        ->assertSessionHas('passkey.registration_options');
});

it('requires password confirmation before registering a passkey', function () {
    $this->actingAs(User::factory()->create())
        ->getJson(route('passkey.registration-options'))
        ->assertStatus(423);
});

it('requires a name when registering a passkey', function () {
    $this->actingAs(User::factory()->create())
        ->withSession(['auth.password_confirmed_at' => time()])
        ->postJson(route('passkey.store'), ['credential' => fakeCredential()])
        ->assertJsonValidationErrors('name');
});

it('lets a user delete their own passkey', function () {
    $user = User::factory()->create();
    $passkey = createPasskeyFor($user);

    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('passkey.destroy', $passkey))
        ->assertRedirect();

    expect(Passkey::query()->whereKey($passkey->id)->exists())->toBeFalse();
});

it('forbids deleting another user\'s passkey', function () {
    $passkey = createPasskeyFor(User::factory()->create());

    $this->actingAs(User::factory()->create())
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete(route('passkey.destroy', $passkey))
        ->assertForbidden();

    expect(Passkey::query()->whereKey($passkey->id)->exists())->toBeTrue();
});
