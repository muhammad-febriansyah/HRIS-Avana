<?php

use App\Services\PayrollFigureEncryptor;
use App\Support\PayrollCipher;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Encrypt every salary figure at rest under the payroll key.
 *
 * The money columns become text — a ciphertext is far longer than the number
 * it protects — and every existing row is encrypted in place. The payslip's
 * tax method moves out of the (now encrypted) snapshot into a plain column of
 * its own, because the payroll and PPh 21 screens filter on it and a filter
 * cannot reach inside ciphertext. The method name is not sensitive.
 *
 * Refuses to start without PAYROLL_ENCRYPTION_KEY: half a deploy that
 * widened the columns and then failed to encrypt them would be worse than
 * none.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! PayrollCipher::isConfigured()) {
            throw new RuntimeException(
                'PAYROLL_ENCRYPTION_KEY is not set. Run `php artisan avana:payroll-key`, back the key up off this server, then migrate again.'
            );
        }

        Schema::table('payroll_run_items', function (Blueprint $table): void {
            $table->string('tax_method', 40)->nullable()->after('status');
            $table->index(['payroll_run_id', 'tax_method']);
        });

        foreach (PayrollFigureEncryptor::COLUMNS as $tableName => $columns) {
            Schema::table($tableName, function (Blueprint $table) use ($columns): void {
                foreach ($columns['decimal'] as $column) {
                    $table->text($column)->nullable()->default(null)->change();
                }

                foreach ($columns['json'] as $column) {
                    $table->longText($column)->nullable()->change();
                }
            });
        }

        (new PayrollFigureEncryptor)->encryptAll();
    }

    public function down(): void
    {
        (new PayrollFigureEncryptor)->decryptAll();

        $nullable = ['employee_salary_components.previous_amount'];

        // NOT NULL comes back, so a figure stored as null reads as zero again.
        foreach (PayrollFigureEncryptor::COLUMNS as $tableName => $columns) {
            foreach ($columns['decimal'] as $column) {
                if (! in_array("{$tableName}.{$column}", $nullable, true)) {
                    DB::table($tableName)->whereNull($column)->update([$column => 0]);
                }
            }
        }

        foreach (PayrollFigureEncryptor::COLUMNS as $tableName => $columns) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $columns, $nullable): void {
                foreach ($columns['decimal'] as $column) {
                    $definition = $table->decimal($column, 15, 2);

                    in_array("{$tableName}.{$column}", $nullable, true)
                        ? $definition->nullable()->change()
                        : $definition->default(0)->change();
                }

                foreach ($columns['json'] as $column) {
                    $table->json($column)->nullable()->change();
                }
            });
        }

        Schema::table('payroll_run_items', function (Blueprint $table): void {
            $table->dropIndex(['payroll_run_id', 'tax_method']);
            $table->dropColumn('tax_method');
        });
    }
};
