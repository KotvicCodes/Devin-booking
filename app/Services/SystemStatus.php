<?php

namespace App\Services;

use App\Console\Commands\ProcessFioBankPayments;
use App\Models\ProcessedTransaction;
use App\Settings\GeneralSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Facts shown on the health page and checked every morning by app:check-health. */
final class SystemStatus
{
    /** Backups run once a day. */
    private const BACKUP_MAX_AGE_HOURS = 30;

    public const SCHEDULER_KEY = 'scheduler:last-run';

    public function __construct(private readonly FioBankApiClient $fio, private readonly GeneralSettings $settings) {}

    /** @return list<string> problems an admin should solve; empty when all is well */
    public function problems(): array
    {
        $backup = $this->lastBackupAt();
        $scheduler = $this->schedulerLastRunAt();
        $oldestJob = DB::table('jobs')->min('available_at'); // not created_at: a retry may wait on purpose

        return array_values(array_filter([
            $backup === null ? 'Nebyla nalezena žádná záloha databáze.' : null,
            $backup?->lt(now()->subHours(self::BACKUP_MAX_AGE_HOURS)) ? 'Poslední záloha databáze je starší než jeden den.' : null,
            $scheduler === null || $scheduler->lt(now()->subMinutes(10)) ? 'Plánovač úloh neběží, nechodí upomínky ani platby z banky.' : null,
            $oldestJob !== null && $oldestJob < now()->subMinutes(15)->timestamp ? 'Fronta stojí, e-maily hostům se neodesílají.' : null,
            $this->failedJobs() > 0 ? "Selhané úlohy: {$this->failedJobs()}. Některé e-maily hostům nejspíš neodešly." : null,
            $this->fio->isMisconfigured() ? 'Import plateb z Fio banky neběží. V souboru .env chybí FIO_BANK_API_TOKEN, nebo FIO_BANK_IMPORT_FROM není datum ve tvaru RRRR-MM-DD.' : null,
            $this->fioIsStale() ? 'Import plateb z Fio banky přes 24 hodin neproběhl.' : null,
            $this->unmatchedPayments() > 0 ? "Platby čekající na přiřazení: {$this->unmatchedPayments()}. Najdete je v části Přijaté platby." : null,
            PaymentInstructions::accountIsConfigured() ? null : 'V Obecném nastavení chybí platné číslo účtu, hosté nedostávají platební údaje.',
            $this->settings->contact_email === '' ? 'V Obecném nastavení chybí kontaktní e-mail pro hosty.' : null,
        ]));
    }

    public function lastBackupAt(): ?Carbon
    {
        $times = array_filter(array_map('filemtime', glob(rtrim((string) config('app.backup_path'), '/').'/*.sql.gz') ?: []));

        return $times ? Carbon::createFromTimestamp(max($times), config('app.timezone')) : null;
    }

    public function schedulerLastRunAt(): ?Carbon
    {
        $time = Cache::get(self::SCHEDULER_KEY);

        return $time ? Carbon::createFromTimestamp($time, config('app.timezone')) : null;
    }

    public function pendingJobs(): int
    {
        return DB::table('jobs')->count();
    }

    public function failedJobs(): int
    {
        return DB::table('failed_jobs')->count();
    }

    public function fioIsConfigured(): bool
    {
        return $this->fio->isConfigured();
    }

    public function fioLastSuccessAt(): ?Carbon
    {
        $time = Cache::get(ProcessFioBankPayments::LAST_SUCCESS_KEY);

        return $time ? Carbon::createFromTimestamp($time, config('app.timezone')) : null;
    }

    private function fioIsStale(): bool
    {
        // Right after the setup there is no successful run yet, which is fine.
        return $this->fioIsConfigured() && ($this->fioLastSuccessAt()?->lt(now()->subDay()) ?? false);
    }

    public function unmatchedPayments(): int
    {
        return ProcessedTransaction::where('status', ProcessedTransaction::UNMATCHED)->count();
    }

    /**
     * Time and place of the latest logged errors. The messages stay in the log, because they can
     * contain guest data.
     *
     * @return list<array{time: string, type: string}>
     */
    public function recentErrors(int $limit = 5): array
    {
        $files = glob(storage_path('logs/laravel*.log')) ?: [];
        sort($files);
        $errors = [];

        foreach (array_slice(array_reverse($files), 0, 3) as $file) {
            // The end of the file is enough and keeps the page fast with a large log.
            $tail = (string) file_get_contents($file, offset: max(0, filesize($file) - 512 * 1024));
            preg_match_all('/^\[(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\] \w+\.(?:ERROR|CRITICAL|ALERT|EMERGENCY): (.*)$/m', $tail, $lines, PREG_SET_ORDER);

            foreach (array_reverse($lines) as [, $time, $text]) {
                preg_match('/\(([\w\\\\]+)\(code: [^)]*\): .* at ([^\s()]+\.php:\d+)\)/', $text, $match);
                $errors[] = [
                    'time' => Carbon::parse($time)->format('j. n. Y H:i'),
                    'type' => $match ? class_basename($match[1]).' ('.str_replace(base_path().'/', '', $match[2]).')' : 'Podrobnosti jsou v logu',
                ];

                if (count($errors) === $limit) {
                    return $errors;
                }
            }
        }

        return $errors;
    }
}
