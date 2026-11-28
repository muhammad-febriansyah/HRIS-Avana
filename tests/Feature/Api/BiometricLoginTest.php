<?php

use App\Models\AttendancePolicy;
use App\Models\BiometricCredential;
use App\Models\User;
use Database\Seeders\AvanaDemoSeeder;

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    $this->user = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail();

    $this->token = $this->postJson('/api/v1/auth/login', [
        'device_id' => 'phone-bagus',
        'email' => 'bagus.p@nusantara.co.id',
        'password' => 'password',
    ])->json('access_token');

    $this->enrol = function (string $deviceId = 'phone-bagus'): array {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', 'Bearer '.$this->token)
            ->postJson('/api/v1/me/biometric', ['device_id' => $deviceId, 'device_name' => 'Pixel 8'])
            ->assertCreated()
            ->json('data');
    };

    $this->biometricLogin = function (array $credential, string $deviceId = 'phone-bagus') {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');

        return $this->withHeaders(['Authorization' => ''])->postJson('/api/v1/auth/biometric', [
            'credential_id' => $credential['credential_id'],
            'secret' => $credential['secret'],
            'device_id' => $deviceId,
        ]);
    };
});

it('enrols the phone and keeps only a hash of the secret', function (): void {
    $credential = ($this->enrol)();

    expect($credential['secret'])->toHaveLength(64);

    $row = BiometricCredential::findOrFail($credential['credential_id']);
    expect($row->user_id)->toBe($this->user->id);
    expect($row->secret_hash)->not->toBe($credential['secret']);
    expect($row->secret_hash)->toBe(hash('sha256', $credential['secret']));
});

it('signs in with the enrolled secret', function (): void {
    $credential = ($this->enrol)();

    ($this->biometricLogin)($credential)
        ->assertOk()
        ->assertJsonStructure(['access_token', 'user' => ['email']])
        ->assertJsonPath('user.email', 'bagus.p@nusantara.co.id');

    expect(BiometricCredential::findOrFail($credential['credential_id'])->last_used_at)->not->toBeNull();
});

it('refuses a wrong secret or another phone', function (): void {
    $credential = ($this->enrol)();

    ($this->biometricLogin)([...$credential, 'secret' => str_repeat('x', 64)])
        ->assertUnauthorized()
        ->assertJsonPath('biometric_revoked', true);

    ($this->biometricLogin)($credential, 'someone-elses-phone')->assertUnauthorized();
});

it('retires the credential when the account token version moves', function (): void {
    $credential = ($this->enrol)();

    // Password change, "keluar dari semua perangkat", admin revoke — all bump it.
    $this->user->increment('token_version');

    ($this->biometricLogin)($credential)->assertUnauthorized();

    expect(BiometricCredential::find($credential['credential_id']))->toBeNull();
});

it('refuses a deactivated account', function (): void {
    $credential = ($this->enrol)();

    $this->user->update(['status' => 'inactive']);

    ($this->biometricLogin)($credential)->assertForbidden();
});

it('still honours device binding', function (): void {
    AttendancePolicy::resolve($this->user->tenant_id)->fill(['device_binding_enabled' => true])->save();

    // The password login in beforeEach bound the account to phone-bagus. A
    // credential enrolled for another phone cannot claim the account's slot.
    $credential = ($this->enrol)('phone-other');

    ($this->biometricLogin)($credential, 'phone-other')->assertForbidden();
});

it('replaces the old secret when the phone enrols again', function (): void {
    $first = ($this->enrol)();
    $second = ($this->enrol)();

    expect($second['credential_id'])->toBe($first['credential_id']);

    ($this->biometricLogin)($first)->assertUnauthorized();
    ($this->biometricLogin)($second)->assertOk();
});

it('turns fingerprint sign-in off for this phone', function (): void {
    $credential = ($this->enrol)();

    $this->app['auth']->forgetGuards();
    $this->withHeader('Authorization', 'Bearer '.$this->token)
        ->deleteJson('/api/v1/me/biometric', ['device_id' => 'phone-bagus'])
        ->assertOk();

    expect(BiometricCredential::count())->toBe(0);
    ($this->biometricLogin)($credential)->assertUnauthorized();
});

it('needs a session to enrol', function (): void {
    $this->app['auth']->forgetGuards();
    $this->app->forgetInstance('tymon.jwt.auth');
    $this->app->forgetInstance('tymon.jwt');

    $this->postJson('/api/v1/me/biometric', ['device_id' => 'phone-bagus'])->assertUnauthorized();
});
