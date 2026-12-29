<?php

namespace App\Console\Commands;

use App\Services\FioBankApiClient;
use App\Services\FioBankException;
use App\Services\FioPaymentImporter;
use App\Support\AdminAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessFioBankPayments extends Command
{
    public const LAST_SUCCESS_KEY = 'fio-import:last-success';

    protected $signature = 'bookings:process-fio-payments {--dry-run : Show what would happen without saving anything}';

    protected $description = 'Imports incoming payments from Fio Bank and credits them to bookings by variable symbol';

    private const LABELS = [
        FioPaymentImporter::MATCHED => 'k připsání',
        FioPaymentImporter::UNMATCHED => 'nespárováno',
        FioPaymentImporter::ALREADY_RECORDED => 'už zapsáno',
        FioPaymentImporter::IGNORED => 'přeskočeno',
        FioPaymentImporter::FAILED => 'chyba',
    ];

    public function handle(FioBankApiClient $client, FioPaymentImporter $importer): int
    {
        if (! $client->isConfigured()) {
            $this->warn('Import plateb je vypnutý. Nastavte FIO_BANK_API_TOKEN a FIO_BANK_IMPORT_FROM (RRRR-MM-DD).');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        try {
            $results = $importer->run($dryRun);
        } catch (FioBankException $e) {
            $this->error($e->getMessage());
            Log::channel('bookings')->error('Fio import failed', ['reason' => $e->getMessage()]);

            if (! $dryRun) {
                AdminAlert::send('Import plateb z Fio banky selhal', [
                    $e->getMessage(),
                    'Import se opakuje každých 10 minut a chybějící platby si dohledá sám. Pokud potíže trvají, zkontrolujte token ve Fio bankovnictví.',
                ], onceKey: 'fio-import');
            }

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->table(['Výsledek', 'ID platby', 'Částka', 'VS', 'Datum', 'Rezervace', 'Důvod'], array_map(fn (array $r) => [
                self::LABELS[$r['outcome']], $r['id'], $r['amount'], $r['variable_symbol'], $r['paid_on']?->format('d.m.Y'), $r['booking_id'], $r['reason'],
            ], array_filter($results, fn (array $r) => $r['outcome'] !== FioPaymentImporter::IGNORED)));
            $this->info('Zkušební běh: nic nebylo uloženo.');

            return self::SUCCESS;
        }

        $counts = array_count_values(array_column($results, 'outcome')) + array_fill_keys(array_keys(self::LABELS), 0);
        $this->info("Připsáno: {$counts[FioPaymentImporter::MATCHED]}, nespárováno: {$counts[FioPaymentImporter::UNMATCHED]}, chyby: {$counts[FioPaymentImporter::FAILED]}.");
        Log::channel('bookings')->info('Fio import finished', $counts);

        // Each payment is reported once, because the next run finds it already recorded.
        if ($counts[FioPaymentImporter::UNMATCHED] > 0) {
            AdminAlert::send('Nové platby čekají na přiřazení', [
                "Počet plateb, které se nepodařilo přiřadit k rezervaci: {$counts[FioPaymentImporter::UNMATCHED]}.",
                'Přiřaďte je v administraci v části Přijaté platby. Do té doby je rezervace nezaplacená a po konci lhůty se zruší.',
            ]);
        }

        if ($counts[FioPaymentImporter::FAILED] > 0) {
            AdminAlert::send('Některé platby z Fio banky se nepodařilo zapsat', [
                "Počet plateb: {$counts[FioPaymentImporter::FAILED]}.",
                'Podrobnosti jsou v logu bookings. Import je zkusí zapsat znovu při dalším běhu.',
            ], onceKey: 'fio-payments');

            return self::FAILURE;
        }

        Cache::forever(self::LAST_SUCCESS_KEY, now()->timestamp);

        return self::SUCCESS;
    }
}
