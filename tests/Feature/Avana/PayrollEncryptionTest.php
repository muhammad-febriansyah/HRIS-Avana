<?php

use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\PayrollComponent;
use App\Models\PayrollPeriod;
use App\Models\PayrollRun;
use App\Models\PayrollRunItem;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PayrollCipher;
use Database\Seeders\AvanaDemoSeeder;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/**
 * Salary figures are encrypted at rest under their own key: the database
 * holds ciphertext, the application reads plain figures, and SQL that would
 * silently misread ciphertext is either answered in PHP or refused.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(AvanaDemoSeeder::class);

    $this->admin = User::where('email', 'rina.a@nusantara.co.id')->firstOrFail();
    $this->tenant = Tenant::findOrFail($this->admin->tenant_id);
    $this->period = PayrollPeriod::forTenant($this->tenant->id)->orderByDesc('start_date')->firstOrFail();
    $this->employees = Employee::forTenant($this->tenant->id)->orderBy('id')->limit(3)->get();
});

/** A run with one payslip per given net figure. */
function runWithNets(object $ctx, array $nets): PayrollRun
{
    $run = PayrollRun::create([
        'tenant_id' => $ctx->tenant->id,
        'payroll_period_id' => $ctx->period->id,
        'status' => 'calculated',
        'total_gross' => 0,
        'total_net' => 0,
    ]);

    foreach (array_values($nets) as $index => $net) {
        PayrollRunItem::create([
            'tenant_id' => $ctx->tenant->id,
            'payroll_run_id' => $run->id,
            'payroll_period_id' => $ctx->period->id,
            'employee_id' => $ctx->employees[$index]->id,
            'gross_salary' => $net + 500_000,
            'pph21_total' => 125_000.5,
            'net_salary' => $net,
            'calculation_snapshot' => ['tax' => ['method' => $index === 0 ? 'ter' : 'annual'], 'amount' => 20000],
        ]);
    }

    return $run;
}

it('stores salary figures as ciphertext and reads them back unchanged', function (): void {
    $run = runWithNets($this, [7_500_000.25]);
    $item = PayrollRunItem::where('payroll_run_id', $run->id)->firstOrFail();

    $raw = DB::table('payroll_run_items')->where('id', $item->id)->first();

    expect(PayrollCipher::looksEncrypted($raw->net_salary))->toBeTrue()
        ->and(PayrollCipher::looksEncrypted($raw->gross_salary))->toBeTrue()
        ->and(PayrollCipher::looksEncrypted($raw->calculation_snapshot))->toBeTrue()
        ->and($raw->net_salary)->not->toContain('7500000')
        ->and($item->fresh()->net_salary)->toBe('7500000.25')
        ->and($item->fresh()->pph21_total)->toBe('125000.50')
        // The snapshot decodes exactly as the old `array` cast did.
        ->and($item->fresh()->calculation_snapshot['amount'])->toBe(20000)
        // The filterable tax method is copied out in the clear.
        ->and($raw->tax_method)->toBe('ter');
});

it('encrypts with a key of its own, not APP_KEY', function (): void {
    $run = runWithNets($this, [1_000_000]);
    $raw = DB::table('payroll_run_items')->where('payroll_run_id', $run->id)->value('net_salary');

    expect(fn () => decrypt($raw, false))->toThrow(DecryptException::class);
});

it('reads a figure written before encryption as-is', function (): void {
    $run = runWithNets($this, [1_000_000]);
    $itemId = PayrollRunItem::where('payroll_run_id', $run->id)->value('id');

    DB::table('payroll_run_items')->where('id', $itemId)->update(['net_salary' => '4321.5', 'calculation_snapshot' => '{"tax":{"method":"ter"}}']);

    $item = PayrollRunItem::findOrFail($itemId);

    expect($item->net_salary)->toBe('4321.50')
        ->and($item->calculation_snapshot)->toBe(['tax' => ['method' => 'ter']]);
});

it('refuses ciphertext from another key instead of guessing a figure', function (): void {
    $run = runWithNets($this, [1_000_000]);
    $itemId = PayrollRunItem::where('payroll_run_id', $run->id)->value('id');

    $foreign = (new Encrypter(Encrypter::generateKey('AES-256-CBC'), 'AES-256-CBC'))->encryptString('999.00');
    DB::table('payroll_run_items')->where('id', $itemId)->update(['net_salary' => $foreign]);

    expect(fn () => PayrollRunItem::findOrFail($itemId)->net_salary)->toThrow(DecryptException::class);
});

it('does not mark a figure dirty when the same value is assigned again', function (): void {
    $run = runWithNets($this, [3_000_000]);
    $item = PayrollRunItem::where('payroll_run_id', $run->id)->firstOrFail();

    $item->net_salary = 3_000_000;

    expect($item->isDirty('net_salary'))->toBeFalse();

    $item->net_salary = 3_000_001;

    expect($item->isDirty('net_salary'))->toBeTrue();
});

it('aggregates encrypted figures in PHP with the same results SQL gave', function (): void {
    $run = runWithNets($this, [1_000_000.10, 2_500_000.20, 4_000_000.30]);
    $items = PayrollRunItem::where('payroll_run_id', $run->id);

    expect((clone $items)->sum('net_salary'))->toBe('7500000.60')
        ->and((float) (clone $items)->avg('net_salary'))->toEqualWithDelta(2_500_000.2, 0.001)
        ->and((clone $items)->min('net_salary'))->toBe('1000000.10')
        ->and((clone $items)->max('net_salary'))->toBe('4000000.30')
        // Through a relation too.
        ->and($run->items()->sum('net_salary'))->toBe('7500000.60')
        // A plain column still goes to SQL.
        ->and((int) (clone $items)->sum('employee_id'))->toBe($this->employees->sum('id'));
});

it('refuses to filter or sort on an encrypted figure in SQL', function (string $query): void {
    $builder = match ($query) {
        'where' => PayrollRunItem::where('net_salary', '>', 0),
        'nested where' => PayrollRunItem::where(fn ($q) => $q->where('net_salary', '>', 0)),
        'orderBy' => PayrollRunItem::orderByDesc('net_salary'),
        'json path' => PayrollRunItem::where('calculation_snapshot->tax->method', 'ter'),
        'qualified' => PayrollRunItem::orderBy('payroll_run_items.pph21_total'),
        'salary component' => EmployeeSalaryComponent::where('amount', '>', 0),
    };

    expect(fn () => $builder->get())->toThrow(LogicException::class, 'encrypted');
})->with(['where', 'nested where', 'orderBy', 'json path', 'qualified', 'salary component']);

it('still allows null checks on encrypted figures', function (): void {
    expect(EmployeeSalaryComponent::whereNull('previous_amount')->count())->toBeInt();
});

it('pages and filters by a decrypted figure in the right order', function (): void {
    $run = runWithNets($this, [2_000_000, 0, 9_000_000]);

    $page = PayrollRunItem::where('payroll_run_id', $run->id)
        ->paginateByFigure('net_salary', 10, keep: fn (float $net): bool => $net > 0);

    expect($page->total())->toBe(2)
        ->and(collect($page->items())->map(fn (PayrollRunItem $item): string => $item->net_salary)->all())
        ->toBe(['9000000.00', '2000000.00']);
});

it('keeps the audit trail of run totals encrypted', function (): void {
    $run = runWithNets($this, [1_000_000]);

    actingAs($this->admin);
    $run->update(['total_net' => 8_250_000]);
    $run->update(['total_net' => 9_000_000]);

    $log = AuditLog::where('auditable_type', $run->getMorphClass())
        ->where('auditable_id', $run->id)
        ->where('action', 'updated')
        ->latest('id')
        ->firstOrFail();

    expect(PayrollCipher::looksEncrypted($log->old_values['total_net']))->toBeTrue()
        ->and(PayrollCipher::looksEncrypted($log->new_values['total_net']))->toBeTrue()
        ->and(json_encode($log->old_values))->not->toContain('8250000');
});

it('encrypts plaintext rows left behind, and is safe to run twice', function (): void {
    $run = runWithNets($this, [1_000_000]);
    $itemId = PayrollRunItem::where('payroll_run_id', $run->id)->value('id');
    $component = PayrollComponent::forTenant($this->tenant->id)->firstOrFail();

    DB::table('payroll_run_items')->where('id', $itemId)->update([
        'net_salary' => '1234.50',
        'calculation_snapshot' => '{"tax":{"method":"gross_up"}}',
        'tax_method' => null,
    ]);
    $componentId = DB::table('employee_salary_components')->insertGetId([
        'tenant_id' => $this->tenant->id,
        'employee_id' => $this->employees[0]->id,
        'payroll_component_id' => $component->id,
        'amount' => '5000000',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('avana:encrypt-payroll')->assertSuccessful();

    $raw = DB::table('payroll_run_items')->where('id', $itemId)->first();
    $amount = DB::table('employee_salary_components')->where('id', $componentId)->value('amount');

    expect(PayrollCipher::looksEncrypted($raw->net_salary))->toBeTrue()
        ->and(PayrollCipher::looksEncrypted($raw->calculation_snapshot))->toBeTrue()
        ->and($raw->tax_method)->toBe('gross_up')
        ->and(PayrollCipher::looksEncrypted($amount))->toBeTrue()
        ->and(PayrollRunItem::findOrFail($itemId)->net_salary)->toBe('1234.50')
        ->and(EmployeeSalaryComponent::findOrFail($componentId)->amount)->toBe('5000000.00');

    $this->artisan('avana:encrypt-payroll')->expectsOutputToContain('0 baris')->assertSuccessful();
});

it('refuses to generate a key over one that is already set', function (): void {
    $this->artisan('avana:payroll-key')->assertFailed();
});
