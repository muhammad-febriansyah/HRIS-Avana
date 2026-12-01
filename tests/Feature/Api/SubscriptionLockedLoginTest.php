<?php

use App\Models\BiometricCredential;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserDevice;
use App\Support\SubscriptionStatus;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);

    $this->employee = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail();
    $this->employee->update(['password' => 'rahasia-uji-1']);
    $this->tenant = Tenant::findOrFail($this->employee->tenant_id);

    // No live subscription row to override the tenant's own date.
    Subscription::forTenant($this->tenant->id)->update(['status' => 'cancelled']);
});

/**
 * Each call stands for a request of its own: no guard and no memoised term
 * carried over from the one before.
 *
 * @param  array<string, mixed>  $data
 */
function lockedApi(string $method, string $path, array $data = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    SubscriptionStatus::forget();

    return test()->json($method, '/api/v1/'.$path, $data, $token !== null ? ['Authorization' => 'Bearer '.$token] : []);
}

function lockedLogin(string $password = 'rahasia-uji-1'): TestResponse
{
    return lockedApi('POST', 'auth/login', [
        'email' => test()->employee->email,
        'password' => $password,
        'device_id' => 'hp-uji',
    ]);
}

function endTermOn(string $date): void
{
    test()->tenant->update(['end_date' => $date]);
    SubscriptionStatus::forget();
}

it('refuses the sign-in of a lapsed company and says why', function (): void {
    endTermOn(now()->subWeek()->toDateString());

    lockedLogin()
        ->assertForbidden()
        ->assertJson([
            'locked' => true,
            'code' => 'subscription_expired',
            'reason' => 'expired',
            'message' => 'Masa langganan AvanaHR perusahaan Anda berakhir pada '
                .now()->subWeek()->locale('id')->translatedFormat('d F Y')
                .'. Hubungi admin perusahaan untuk memperpanjang.',
        ])
        ->assertJsonMissingPath('access_token')
        ->assertJsonMissingPath('user');

    // A refused sign-in must not claim the account's device slot.
    expect(UserDevice::where('user_id', $this->employee->id)->exists())->toBeFalse();
});

it('does not reveal the term to somebody without the password', function (): void {
    endTermOn(now()->subWeek()->toDateString());

    lockedLogin('salah')->assertUnprocessable()->assertJsonMissingPath('code');
});

it('still signs in on the last day of the term', function (): void {
    endTermOn(now()->toDateString());

    lockedLogin()->assertOk()->assertJsonStructure(['access_token', 'user']);
});

it('ends a session that was open when the term ran out', function (): void {
    endTermOn(now()->addMonth()->toDateString());
    $token = lockedLogin()->json('access_token');

    lockedApi('GET', 'auth/me', token: $token)->assertOk();
    lockedApi('GET', 'me/profile', token: $token)->assertOk();

    endTermOn(now()->subDay()->toDateString());

    lockedApi('GET', 'me/profile', token: $token)->assertStatus(402);
    lockedApi('GET', 'auth/me', token: $token)->assertForbidden()->assertJson(['code' => 'subscription_expired']);
    lockedApi('POST', 'auth/refresh', token: $token)
        ->assertForbidden()
        ->assertJsonMissingPath('access_token');
});

it('lets the account back in once the company renews', function (): void {
    endTermOn(now()->subDay()->toDateString());
    lockedLogin()->assertForbidden();

    endTermOn(now()->addMonth()->toDateString());
    $token = lockedLogin()->assertOk()->json('access_token');

    lockedApi('GET', 'me/profile', token: $token)->assertOk();
});

it('refuses a fingerprint sign-in but keeps the credential for after the renewal', function (): void {
    endTermOn(now()->addMonth()->toDateString());
    $token = lockedLogin()->json('access_token');
    $enrolled = lockedApi('POST', 'me/biometric', ['device_id' => 'hp-uji'], $token)->assertSuccessful()->json();
    $credential = $enrolled['data'] ?? $enrolled;

    $signIn = fn (): TestResponse => lockedApi('POST', 'auth/biometric', [
        'credential_id' => $credential['credential_id'] ?? $credential['id'],
        'secret' => $credential['secret'],
        'device_id' => 'hp-uji',
    ]);

    endTermOn(now()->subDay()->toDateString());
    $signIn()->assertForbidden()->assertJson(['code' => 'subscription_expired']);

    expect(BiometricCredential::where('user_id', $this->employee->id)->exists())->toBeTrue();

    endTermOn(now()->addMonth()->toDateString());
    $signIn()->assertOk();
});

it('never locks a super admin account', function (): void {
    endTermOn(now()->subWeek()->toDateString());
    $this->employee->roles()->attach(Role::where('code', 'super_admin')->firstOrFail());

    lockedLogin()->assertOk();
});

it('refuses before and after the second factor', function (): void {
    $this->employee->forceFill(Arr::only(
        User::factory()->withTwoFactor()->raw(),
        ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'],
    ))->save();

    endTermOn(now()->addMonth()->toDateString());
    $challenge = lockedLogin()->assertOk()->json('challenge_token');

    endTermOn(now()->subDay()->toDateString());

    lockedLogin()->assertForbidden()->assertJsonMissingPath('challenge_token');

    lockedApi('POST', 'auth/two-factor', [
        'challenge_token' => $challenge,
        'code' => (new Google2FA)->getCurrentOtp(
            Fortify::currentEncrypter()->decrypt($this->employee->fresh()->two_factor_secret),
        ),
    ])->assertForbidden()->assertJson(['code' => 'subscription_expired'])->assertJsonMissingPath('access_token');
});

it('shuts a switched-off company out, whatever its term says', function (string $status): void {
    endTermOn(now()->addMonth()->toDateString());
    $token = lockedLogin()->assertOk()->json('access_token');

    $this->tenant->update(['status' => $status]);

    $refusal = [
        'locked' => true,
        'code' => 'subscription_expired',
        'reason' => 'deactivated',
        'message' => 'Akun AvanaHR perusahaan Anda sedang tidak aktif. Hubungi admin perusahaan Anda.',
    ];

    lockedLogin()->assertForbidden()->assertJson($refusal)->assertJsonMissingPath('access_token');
    lockedApi('GET', 'auth/me', token: $token)->assertForbidden()->assertJson($refusal);
    lockedApi('GET', 'me/profile', token: $token)->assertStatus(402)->assertJson(['code' => 'subscription_expired', 'reason' => 'deactivated']);
    lockedApi('POST', 'me/attendance/clock', ['type' => 'in'], $token)->assertStatus(402);
    lockedApi('POST', 'auth/refresh', token: $token)->assertForbidden()->assertJsonMissingPath('access_token');

    $this->tenant->update(['status' => 'active']);
    lockedLogin()->assertOk();
})->with(['inactive', 'suspended']);

it('leaves a trial company alone', function (): void {
    endTermOn(now()->addMonth()->toDateString());
    $this->tenant->update(['status' => 'trial']);

    lockedLogin()->assertOk();
});
