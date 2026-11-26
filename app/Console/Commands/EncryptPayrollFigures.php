<?php

namespace App\Console\Commands;

use App\Services\PayrollFigureEncryptor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('avana:encrypt-payroll')]
#[Description('Encrypt any salary figure still stored in plaintext.')]
class EncryptPayrollFigures extends Command
{
    /**
     * The migration encrypts every row once. This re-runs the same pass for
     * anything written in plaintext since — a restored backup, a manual SQL
     * fix. Rows already encrypted are skipped, so it is safe to run any time.
     */
    public function handle(PayrollFigureEncryptor $encryptor): int
    {
        $rewritten = $encryptor->encryptAll();

        $this->info("{$rewritten} baris data gaji dienkripsi.");

        return self::SUCCESS;
    }
}
