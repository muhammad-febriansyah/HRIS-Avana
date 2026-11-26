<?php

namespace App\Console\Commands;

use App\Support\PayrollCipher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('avana:payroll-key {--show : Print a fresh key instead of writing it to .env}')]
#[Description('Generate the key that encrypts salary figures (PAYROLL_ENCRYPTION_KEY).')]
class GeneratePayrollKey extends Command
{
    /**
     * Never overwrites a key that is already set: every stored salary is
     * encrypted under it, and replacing it would make them all unreadable.
     * Rotation goes through PAYROLL_ENCRYPTION_PREVIOUS_KEYS instead.
     */
    public function handle(): int
    {
        $key = PayrollCipher::generateKey();

        if ($this->option('show')) {
            $this->line($key);

            return self::SUCCESS;
        }

        if (PayrollCipher::isConfigured()) {
            $this->error('PAYROLL_ENCRYPTION_KEY sudah terisi. Kunci lama tidak ditimpa: semua data gaji terenkripsi dengan kunci itu.');

            return self::FAILURE;
        }

        $path = $this->laravel->environmentFilePath();

        if (! is_file($path) || ! is_writable($path)) {
            $this->error("Tidak bisa menulis {$path}. Jalankan dengan --show lalu isi PAYROLL_ENCRYPTION_KEY secara manual.");

            return self::FAILURE;
        }

        $contents = (string) file_get_contents($path);
        $line = "PAYROLL_ENCRYPTION_KEY={$key}";

        $contents = preg_match('/^PAYROLL_ENCRYPTION_KEY=.*$/m', $contents) === 1
            ? (string) preg_replace('/^PAYROLL_ENCRYPTION_KEY=.*$/m', $line, $contents)
            : rtrim($contents)."\n\n".$line."\n";

        file_put_contents($path, $contents);

        $this->info('PAYROLL_ENCRYPTION_KEY ditulis ke .env.');
        $this->warn('Simpan salinan kunci ini di luar server (mis. password manager tim). Tanpa kunci ini data gaji tidak bisa dibuka.');

        return self::SUCCESS;
    }
}
