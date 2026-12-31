<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Reads account movements from the Fio API.
 *
 * It uses the /periods/ endpoint, which has no side effects. The /last/ endpoint would move a
 * server-side bookmark on every call, so a crash after the download would lose payments.
 * Fio allows one request per token every 30 seconds.
 */
class FioBankApiClient
{
    private const BASE_URL = 'https://fioapi.fio.cz/v1/rest';

    /** Both the token and the start date are required, see importFrom(). */
    public function isConfigured(): bool
    {
        return filled(config('services.fio_bank.token')) && $this->importFrom() !== null;
    }

    /** Somebody wants the import, but a value is missing or the date is not YYYY-MM-DD, so it never runs. */
    public function isMisconfigured(): bool
    {
        return ! $this->isConfigured()
            && (filled(config('services.fio_bank.token')) || filled(config('services.fio_bank.import_from')));
    }

    /**
     * Payments before this day are never imported. There is no default on purpose: the first run
     * would otherwise add payments again that an admin had already entered by hand.
     */
    public function importFrom(): ?Carbon
    {
        $date = (string) config('services.fio_bank.import_from');

        if (! Carbon::hasFormat($date, 'Y-m-d')) {
            return null;
        }

        $from = Carbon::parse($date)->startOfDay();

        return $from->toDateString() === $date ? $from : null; // February 30 would quietly become March 2
    }

    /**
     * @return list<array<string, mixed>> raw movements, keyed columnN as in the Fio documentation
     *
     * @throws FioBankException
     */
    public function transactions(CarbonInterface $from, CarbonInterface $to): array
    {
        $url = sprintf('%s/periods/%s/%s/%s/transactions.json', self::BASE_URL,
            rawurlencode((string) config('services.fio_bank.token')), $from->toDateString(), $to->toDateString());

        try {
            $response = Http::timeout(20)->withoutRedirecting()->get($url);
        } catch (ConnectionException) {
            // Not chained: the original message contains the URL with the token.
            throw new FioBankException('Banka neodpovídá (chyba spojení).');
        }

        if (! $response->successful()) {
            throw new FioBankException(match ($response->status()) {
                409 => 'Banka odmítla dotaz, protože přišel dřív než 30 sekund po předchozím (HTTP 409).',
                500 => 'Banka vrátila chybu HTTP 500. Nejčastější příčinou je neplatný nebo prošlý token.',
                default => "Banka vrátila chybu HTTP {$response->status()}.",
            });
        }

        $statement = $response->json('accountStatement');

        if (! is_array($statement)) {
            throw new FioBankException('Banka vrátila odpověď v neznámém formátu.');
        }

        return array_values($statement['transactionList']['transaction'] ?? []);
    }
}
