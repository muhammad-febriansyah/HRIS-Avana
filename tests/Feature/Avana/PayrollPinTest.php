<?php

use App\Jobs\SendBrandedNotificationJob;
use App\Models\Notification;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Support\PayrollPin;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/**
 * The optional Payroll PIN: off by default; once a tenant admin turns it on,
 * every Payroll screen asks for the user's PIN once per sitting.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
});

function enablePayrollPin(object $ctx, ?string $pin = '482915'): void
{
    $ctx->tenant->forceFill(['payroll_pin_enabled' => true])->save();

    if ($pin !== null) {
        $ctx->admin->forceFill(['payroll_pin' => $pin, 'payroll_pin_set_at' => now()])->save();
    }
}

it('leaves payroll open while the tenant has not turned the PIN on', function (): void {
    actingAs($this->admin)
        ->get('/avana/payroll')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('avana/payroll/index', false)
            ->where('payrollPin', null));
});

it('shows the PIN screen in place of every payroll page while locked', function (string $url): void {
    enablePayrollPin($this);

    actingAs($this->admin)
        ->get($url)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('avana/payroll-pin/locked', false)
            ->where('payrollPin.locked', true)
            ->where('payrollPin.hasPin', true));
})->with([
    '/avana/payroll',
    '/avana/payroll/dashboard',
    '/avana/payroll/master-gaji',
    '/avana/payroll/komponen',
    '/avana/payroll/pph21-report',
    '/avana/struktur-upah',
]);

it('refuses a payroll action while locked without touching anything', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)
        ->postJson('/avana/payroll/run')
        ->assertStatus(423)
        ->assertJson(['payroll_pin_required' => true]);

    actingAs($this->admin)
        ->post('/avana/payroll/run', [], ['X-Inertia' => 'true'])
        ->assertStatus(423);
});

it('does not lock screens outside the Payroll menu', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)
        ->get('/avana/kasbon')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('payrollPin.locked', true));
});

it('opens every payroll screen with one correct PIN', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])
        ->assertOk()
        ->assertJson(['ok' => true]);

    actingAs($this->admin)
        ->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page
            ->component('avana/payroll/index', false)
            ->where('payrollPin.locked', false));

    actingAs($this->admin)
        ->get('/avana/payroll/master-gaji')
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll-master-gaji/index', false));

    expect(UserActivityLog::where('event', 'payroll_pin_unlocked')->where('user_id', $this->admin->id)->exists())->toBeTrue();
});

it('locks again after the idle window', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])->assertOk();

    $this->travel(PayrollPin::idleMinutes() - 1)->minutes();
    actingAs($this->admin)->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll/index', false));

    // Activity pushed the deadline out; only a full idle window locks it.
    $this->travel(PayrollPin::idleMinutes() + 1)->minutes();
    actingAs($this->admin)->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll-pin/locked', false));
});

it('locks when asked to', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])->assertOk();
    actingAs($this->admin)->postJson('/avana/payroll-pin/lock')->assertOk();

    actingAs($this->admin)->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll-pin/locked', false));
});

it('counts wrong PINs and freezes the PIN at the limit', function (): void {
    enablePayrollPin($this);
    $limit = PayrollPin::maxAttempts();

    for ($attempt = 1; $attempt < $limit; $attempt++) {
        actingAs($this->admin)
            ->postJson('/avana/payroll-pin/unlock', ['pin' => '111222'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['pin' => 'Sisa '.($limit - $attempt)]);
    }

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/unlock', ['pin' => '111222'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pin' => 'dikunci']);

    // Frozen: even the right PIN is refused until the window passes.
    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['pin' => 'dikunci']);

    expect(Notification::where('user_id', $this->admin->id)->where('title', 'like', '%PIN Payroll%')->exists())->toBeTrue();

    $this->travel(PayrollPin::lockoutMinutes() + 1)->minutes();

    actingAs($this->admin)->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])->assertOk();
});

it('lets a user create their first PIN with their password', function (): void {
    enablePayrollPin($this, pin: null);

    actingAs($this->admin)->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->where('payrollPin.hasPin', false));

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/setup', ['pin' => '739104', 'pin_confirmation' => '739104', 'password' => 'salah'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('password');

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/setup', ['pin' => '739104', 'pin_confirmation' => '739104', 'password' => 'password'])
        ->assertOk();

    $this->admin->refresh();

    expect(Hash::check('739104', $this->admin->payroll_pin))->toBeTrue()
        // Hashed, never stored as typed, and never sent to the browser.
        ->and($this->admin->getRawOriginal('payroll_pin'))->not->toBe('739104')
        ->and($this->admin->toArray())->not->toHaveKey('payroll_pin');

    actingAs($this->admin)->get('/avana/payroll')
        ->assertInertia(fn (Assert $page) => $page->component('avana/payroll/index', false));
});

it('rejects a PIN that is too easy to guess', function (string $pin): void {
    enablePayrollPin($this, pin: null);

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/setup', ['pin' => $pin, 'pin_confirmation' => $pin, 'password' => 'password'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('pin');
})->with(['123456', '654321', '000000', '12345', '12a456']);

it('resets a forgotten PIN with the password and an emailed code', function (): void {
    Queue::fake();
    enablePayrollPin($this);

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/forgot', ['password' => 'password'])
        ->assertOk()
        ->assertJsonPath('ok', true);

    Queue::assertPushed(SendBrandedNotificationJob::class);

    // The real code went out by email; plant a known one in its place.
    Cache::put('payroll-pin:reset:'.$this->admin->id, ['hash' => Hash::make('556677'), 'attempts' => 0], now()->addMinutes(10));

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/reset', ['code' => '000000', 'pin' => '902817', 'pin_confirmation' => '902817'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');

    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/reset', ['code' => '556677', 'pin' => '902817', 'pin_confirmation' => '902817'])
        ->assertOk();

    expect(Hash::check('902817', $this->admin->fresh()->payroll_pin))->toBeTrue();

    // Single use.
    actingAs($this->admin)
        ->postJson('/avana/payroll-pin/reset', ['code' => '556677', 'pin' => '902817', 'pin_confirmation' => '902817'])
        ->assertStatus(422);
});

it('changes the PIN only with the current one', function (): void {
    enablePayrollPin($this);

    actingAs($this->admin)
        ->putJson('/avana/payroll-pin', ['current_pin' => '000111', 'pin' => '640218', 'pin_confirmation' => '640218'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('current_pin');

    actingAs($this->admin)
        ->putJson('/avana/payroll-pin', ['current_pin' => '482915', 'pin' => '640218', 'pin_confirmation' => '640218'])
        ->assertOk();

    expect(Hash::check('640218', $this->admin->fresh()->payroll_pin))->toBeTrue();
});

it('hides the PIN endpoints from a tenant that has the PIN off', function (): void {
    actingAs($this->admin)->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])->assertNotFound();
});

it('lets a tenant admin switch the PIN on and off from Keamanan Akun', function (): void {
    actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get('/settings/security')
        ->assertInertia(fn (Assert $page) => $page
            ->where('payrollPinSettings.own', null)
            ->where('payrollPinSettings.company.enabled', false)
            ->has('payrollPinSettings.company.users'));

    actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put('/settings/security/pin-payroll', ['enabled' => true])
        ->assertRedirect();

    expect($this->tenant->fresh()->payroll_pin_enabled)->toBeTrue()
        ->and(UserActivityLog::where('event', 'payroll_pin_enabled')->exists())->toBeTrue();

    // The page's own props must not shadow the shared lock state the popup
    // reads — that let a click from this page skip the popup.
    actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get('/settings/security')
        ->assertInertia(fn (Assert $page) => $page
            ->where('payrollPin.locked', true)
            ->where('payrollPinSettings.company.enabled', true)
            ->where('payrollPinSettings.own.hasPin', false));

    actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put('/settings/security/pin-payroll', ['enabled' => false])
        ->assertRedirect();

    expect($this->tenant->fresh()->payroll_pin_enabled)->toBeFalse();
});

it('asks for the password before the PIN switch can be touched', function (): void {
    actingAs($this->admin)
        ->put('/settings/security/pin-payroll', ['enabled' => false])
        ->assertRedirect(route('password.confirm'));
});

it('keeps the PIN switch away from everyone but the tenant admin', function (): void {
    $employee = User::where('tenant_id', $this->tenant->id)
        ->whereDoesntHave('roles', fn ($role) => $role->whereIn('code', ['admin_tenant_hr', 'super_admin']))
        ->firstOrFail();

    actingAs($employee)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put('/settings/security/pin-payroll', ['enabled' => true])
        ->assertForbidden();

    expect($this->tenant->fresh()->payroll_pin_enabled)->toBeFalse();
});

it('lets the tenant admin reset a colleague\'s PIN, but not another tenant\'s', function (): void {
    enablePayrollPin($this);
    $colleague = User::where('tenant_id', $this->tenant->id)->whereKeyNot($this->admin->id)->firstOrFail();
    $colleague->forceFill(['payroll_pin' => '384756'])->save();

    actingAs($this->admin)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete('/settings/security/pin-payroll/'.$colleague->id)
        ->assertRedirect();

    expect($colleague->fresh()->payroll_pin)->toBeNull();

    $outsider = User::where('tenant_id', '!=', $this->tenant->id)->whereNotNull('tenant_id')->first();

    if ($outsider !== null) {
        actingAs($this->admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete('/settings/security/pin-payroll/'.$outsider->id)
            ->assertNotFound();
    }
});

it('masks the payroll total on the main dashboard while locked', function (): void {
    enablePayrollPin($this);

    $payrollKpi = fn (Assert $page) => $page->where('kpis.3.value', PayrollPin::MASK);

    actingAs($this->admin)
        ->get('/dashboard')
        ->assertOk()
        ->assertInertia($payrollKpi);

    actingAs($this->admin)->postJson('/avana/payroll-pin/unlock', ['pin' => '482915'])->assertOk();

    actingAs($this->admin)
        ->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('kpis.3.value', fn (string $value): bool => $value !== PayrollPin::MASK));
});
