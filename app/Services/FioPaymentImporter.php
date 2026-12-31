<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ProcessedTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Downloads recent account movements and credits incoming payments to bookings. */
final class FioPaymentImporter
{
    /** Every run looks this far back, so an outage of a few weeks heals itself. */
    private const LOOKBACK_DAYS = 30;

    public const MATCHED = 'matched';

    public const UNMATCHED = 'unmatched';

    public const ALREADY_RECORDED = 'already_recorded';

    public const IGNORED = 'ignored';

    public const FAILED = 'failed';

    public function __construct(
        private readonly FioBankApiClient $client,
        private readonly BookingPayments $payments,
    ) {}

    /**
     * @param  bool  $dryRun  only report what would happen
     * @return list<array{outcome: string, id: string, amount: int, variable_symbol: string, paid_on: ?Carbon, booking_id: ?int, reason: ?string}>
     *
     * @throws FioBankException
     */
    public function run(bool $dryRun = false): array
    {
        $from = today()->subDays(self::LOOKBACK_DAYS)->max($this->client->importFrom());

        if ($from->isFuture()) {
            return [];
        }

        return array_map(
            fn (array $movement) => $this->process($movement, $dryRun),
            $this->client->transactions($from, today()),
        );
    }

    private function process(array $movement, bool $dryRun): array
    {
        $value = fn (int $column) => $movement["column{$column}"]['value'] ?? null;

        $result = [
            'outcome' => self::IGNORED,
            'id' => (string) $value(22),
            'amount' => (int) floor((float) $value(1)), // whole crowns, never more than was received
            'variable_symbol' => trim((string) $value(5)),
            'paid_on' => $this->date($value(0)),
            'booking_id' => null,
            'reason' => null,
        ];

        if ($result['id'] === '') {
            return ['outcome' => self::FAILED, 'reason' => 'Pohyb nemá ID.'] + $result;
        }

        if ($result['amount'] <= 0) {
            return ['reason' => 'Odchozí platba.'] + $result; // not stored: it is none of this app's business
        }

        if (ProcessedTransaction::where('transaction_id', $result['id'])->exists()) {
            return ['outcome' => self::ALREADY_RECORDED] + $result;
        }

        $currency = strtoupper((string) ($value(14) ?? 'CZK'));
        $booking = Booking::findByVariableSymbol($result['variable_symbol']);
        $result['booking_id'] = $booking?->id;

        $problem = match (true) {
            $currency !== 'CZK' => "Platba je v jiné měně ({$currency}).",
            $result['variable_symbol'] === '' => 'Platba nemá variabilní symbol.',
            $booking === null => 'Žádná rezervace nemá tento variabilní symbol.',
            default => null,
        };

        $result = ['outcome' => $problem ? self::UNMATCHED : self::MATCHED, 'reason' => $problem] + $result;

        if ($dryRun) {
            return $result;
        }

        try {
            if ($problem) {
                ProcessedTransaction::create([
                    'transaction_id' => $result['id'],
                    'variable_symbol' => $result['variable_symbol'],
                    'amount' => $result['amount'],
                    'currency' => $currency,
                    'paid_on' => $result['paid_on'],
                    'status' => ProcessedTransaction::UNMATCHED,
                    'notes' => $problem,
                ]);
            } else {
                $this->payments->credit($booking, $result['amount'], $result['id'], $result['paid_on'], 'Připsáno automaticky z Fio banky.');
            }
        } catch (UniqueConstraintViolationException) {
            return ['outcome' => self::ALREADY_RECORDED] + $result; // another run was faster
        } catch (Throwable $e) {
            // One bad payment must not block the others. Nothing was saved, so the next run retries it.
            Log::channel('bookings')->error('Fio payment could not be recorded', [
                'transaction_id' => $result['id'],
                'booking_id' => $booking?->id,
                'exception' => $e::class,
            ]);

            return ['outcome' => self::FAILED, 'reason' => class_basename($e)] + $result;
        }

        return $result;
    }

    /** Fio's JSON has dates either as "2026-08-25+0200" or as milliseconds since 1970. */
    private function date(mixed $value): ?Carbon
    {
        if (is_numeric($value)) {
            return Carbon::createFromTimestampMs($value, config('app.timezone'))->startOfDay();
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value, $match) ? Carbon::parse($match[0]) : null;
    }
}
