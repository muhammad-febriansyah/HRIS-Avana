<?php

use App\Models\Feature;
use App\Models\TenantFeature;
use App\Models\User;
use App\Support\MobileMenu;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    $this->seed(AvanaDemoSeeder::class);
    $this->employee = User::where('email', 'bagus.p@nusantara.co.id')->firstOrFail();

    $this->token = $this->postJson('/api/v1/auth/login', [
        'device_id' => 'pest-device',
        'email' => $this->employee->email,
        'password' => 'password',
    ])->json('access_token');

    $this->callApi = function (string $method, string $path): TestResponse {
        $this->app['auth']->forgetGuards();

        return $this->json($method, '/api/v1/'.$path, [], ['Authorization' => 'Bearer '.$this->token]);
    };
});

function switchFeature(int $tenantId, string $code, bool $enabled): void
{
    TenantFeature::updateOrCreate(
        ['tenant_id' => $tenantId, 'feature_id' => Feature::where('code', $code)->valueOrFail('id')],
        ['is_enabled' => $enabled],
    );
}

dataset('gated endpoints', [
    ['attendance', 'GET', 'me/attendance'],
    ['attendance', 'POST', 'me/attendance/challenge'],
    ['attendance', 'POST', 'me/attendance/clock'],
    ['attendance', 'GET', 'me/attendance/corrections'],
    ['attendance', 'POST', 'me/attendance/corrections'],
    ['attendance', 'GET', 'me/schedule'],
    ['attendance', 'GET', 'me/activities'],
    ['attendance', 'GET', 'me/field-visits'],
    ['attendance', 'POST', 'me/field-visits'],
    ['attendance', 'GET', 'mss/attendance/recap'],
    ['attendance', 'GET', 'mss/shifts'],
    ['attendance', 'POST', 'mss/schedule'],
    ['leave', 'GET', 'me/leave/balances'],
    ['leave', 'GET', 'me/leave-types'],
    ['leave', 'GET', 'me/leave-requests'],
    ['leave', 'POST', 'me/leave-requests'],
    ['leave', 'GET', 'me/permissions'],
    ['leave', 'POST', 'me/permissions'],
    ['overtime', 'GET', 'me/overtime'],
    ['overtime', 'POST', 'me/overtime'],
    ['wfh', 'GET', 'me/wfh'],
    ['wfh', 'POST', 'me/wfh'],
    ['timesheet', 'GET', 'me/timesheets'],
    ['shift_swap', 'GET', 'me/shift-swaps'],
    ['payroll', 'GET', 'me/payslips'],
    ['payroll', 'GET', 'me/tax-forms'],
    ['reimbursement', 'GET', 'me/reimbursements'],
    ['reimbursement', 'POST', 'me/reimbursements'],
    ['reimbursement', 'GET', 'finance/reimbursements'],
    ['cash_advance', 'GET', 'me/cash-advances'],
    ['cash_advance', 'POST', 'me/cash-advances'],
    ['claim', 'GET', 'me/settlements'],
    ['claim', 'POST', 'me/settlements'],
    ['document', 'GET', 'me/documents'],
    ['document', 'POST', 'me/documents'],
    ['announcement', 'GET', 'me/announcements'],
    ['sop', 'GET', 'me/sop'],
    ['social', 'GET', 'me/social/feed'],
    ['meeting_ai', 'GET', 'me/meetings'],
    ['meeting_ai', 'POST', 'me/meetings'],
    ['ai', 'GET', 'me/ai'],
    ['ai', 'POST', 'me/ai/chat'],
    ['ai', 'GET', 'me/ai/tokens'],
    ['onboarding', 'GET', 'me/onboarding'],
    ['offboarding', 'GET', 'me/offboarding'],
]);

it('closes a module the company switched off', function (string $feature, string $method, string $path): void {
    switchFeature($this->employee->tenant_id, $feature, false);

    ($this->callApi)($method, $path)
        ->assertForbidden()
        ->assertJsonPath('message', fn (string $message): bool => str_ends_with($message, 'tidak aktif untuk perusahaan Anda.'));
})->with('gated endpoints');

it('lets the gate through while the module is on', function (string $feature, string $method, string $path): void {
    switchFeature($this->employee->tenant_id, $feature, true);

    // Whatever the endpoint itself answers to an empty request, it is not the gate.
    expect((string) ($this->callApi)($method, $path)->json('message'))
        ->not->toContain('tidak aktif untuk perusahaan Anda.');
})->with('gated endpoints');

it('keeps what the home screen reads open whatever is switched off', function (string $path): void {
    foreach (array_unique([...array_values(MobileMenu::TILE_FEATURES), ...array_values(MobileMenu::TAB_FEATURES)]) as $feature) {
        switchFeature($this->employee->tenant_id, $feature, false);
    }

    ($this->callApi)('GET', $path)->assertOk();
})->with(['auth/me', 'me/profile', 'me/dashboard', 'me/attendance/today', 'me/work-locations', 'me/notifications', 'me/mood']);

it('only closes the module that was switched off', function (): void {
    switchFeature($this->employee->tenant_id, 'cash_advance', false);

    ($this->callApi)('GET', 'me/cash-advances')->assertForbidden();
    ($this->callApi)('GET', 'me/leave-requests')->assertOk();
    ($this->callApi)('GET', 'me/payslips')->assertOk();
});

it('covers every module the phone has a tile or a tab for', function (): void {
    $source = file_get_contents(__FILE__);

    foreach ([...MobileMenu::TILE_FEATURES, ...MobileMenu::TAB_FEATURES] as $key => $feature) {
        // Perasaan is a once-a-day prompt on the home screen, not a module.
        if ($key === 'perasaan') {
            continue;
        }

        expect($source)->toContain("['{$feature}', 'GET', ");
    }
});

it('tells the app which modules are on', function (): void {
    switchFeature($this->employee->tenant_id, 'ai', false);

    expect(($this->callApi)('GET', 'auth/me')->assertOk()->json('data.features'))
        ->toBeArray()
        ->toContain('leave')
        ->not->toContain('ai');
});
