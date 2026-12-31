<?php

namespace App\Models;

use App\Settings\GeneralSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

class Booking extends Model
{
    public const PENDING = 'pending';

    public const DEPOSIT_PAID = 'deposit_paid';

    public const CANCELLED = 'cancelled';

    public const STATUS_LABELS = [
        self::PENDING => 'Nezaplaceno',
        self::DEPOSIT_PAID => 'Záloha zaplacena',
        self::CANCELLED => 'Zrušeno',
    ];

    /** Everything the automatic price depends on, apart from the price list. */
    private const PRICE_INPUTS = [
        'start_date', 'end_date', 'graduate_count', 'student_count', 'child_count', 'external_count', 'dog_count',
    ];

    // Protects against mass assignment vulnerabilities by specifying exactly which columns can be written to
    protected $fillable = [
        'start_date',
        'end_date',
        'status',
        'customer_name',
        'customer_email',
        'show_name_publicly',
        'consented_at',
        'paid_amount',
        'deposit_amount',
        'customer_phone',
        'graduate_count',
        'student_count',
        'child_count',
        'external_count',
        'dog_count',
        'total_price',
        'admin_notes',
        'customer_notes',
        'variable_symbol',
        'payment_due_at',
        'reserve_whole',
        'send_confirmation_email',
        'enforce_payment_deadline',
        'last_warning_at',
    ];

    // Mirrors the column defaults, so a new instance behaves the same before and after it is reloaded
    protected $attributes = [
        'status' => self::PENDING,
        'graduate_count' => 0,
        'student_count' => 0,
        'child_count' => 0,
        'external_count' => 0,
        'dog_count' => 0,
        'paid_amount' => 0,
        'reserve_whole' => false,
        'price_is_manual' => false,
        'deposit_is_manual' => false,
        'show_name_publicly' => false,
        'send_confirmation_email' => true,
        'enforce_payment_deadline' => true,
    ];

    // Instructs Laravel to cast specific database columns into native PHP data types
    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'reserve_whole' => 'boolean',

        'enforce_payment_deadline' => 'boolean',
        'send_confirmation_email' => 'boolean',
        'show_name_publicly' => 'boolean',
        'consented_at' => 'datetime',

        'graduate_count' => 'integer',
        'student_count' => 'integer',
        'child_count' => 'integer',
        'external_count' => 'integer',
        'dog_count' => 'integer',

        'total_price' => 'integer',
        'price_is_manual' => 'boolean',
        'deposit_amount' => 'integer',
        'deposit_is_manual' => 'boolean',
        'paid_amount' => 'integer',

        'payment_due_at' => 'datetime',
        'last_warning_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Booking $booking) {
            $settings = app(GeneralSettings::class);

            foreach (['graduate_count', 'student_count', 'child_count', 'external_count', 'dog_count', 'paid_amount'] as $column) {
                $booking->{$column} ??= 0;
            }

            // Generated even for free bookings, for tracking purposes
            if (blank($booking->variable_symbol)) {
                $booking->variable_symbol = static::newVariableSymbol();
            }

            $booking->applyPrice($settings);
            $booking->applyDeposit($settings);
            $booking->applyStatus();
            $booking->applyDeadline($settings);

            // Finished stays are history: editing them must not trigger e-mails or cancellation.
            if ($booking->hasEnded() || blank($booking->customer_email)) {
                $booking->send_confirmation_email = false;
                $booking->enforce_payment_deadline = false;
            }

            if ($booking->total_price <= 0) {
                $booking->enforce_payment_deadline = false;
            }
        });

        // The money was still received, so it goes back to the payments waiting for an admin.
        // Finished stays are settled; deleting them is housekeeping.
        static::deleting(function (Booking $booking) {
            if (! $booking->hasEnded()) {
                ProcessedTransaction::where('booking_id', $booking->id)
                    ->where('status', ProcessedTransaction::PROCESSED)
                    ->update(['status' => ProcessedTransaction::UNMATCHED, 'notes' => "Rezervace č. {$booking->id} byla smazána."]);
            }
        });
    }

    /** Bookings that occupy beds. */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [self::PENDING, self::DEPOSIT_PAID]);
    }

    /** Finds a booking by a bank's variable symbol; banks may add or drop leading zeros. */
    public static function findByVariableSymbol(string $symbol): ?self
    {
        $symbol = ltrim(trim($symbol), '0');

        return $symbol === '' ? null : static::query()
            ->whereRaw("TRIM(LEADING '0' FROM variable_symbol) = ?", [$symbol])->first();
    }

    /** People who need a bed. Dogs affect the price, not the capacity. */
    public function guestCount(): int
    {
        return $this->graduate_count + $this->student_count + $this->child_count + $this->external_count;
    }

    public function nights(): int
    {
        return (int) $this->start_date->diffInDays($this->end_date);
    }

    public function hasEnded(): bool
    {
        return $this->end_date !== null && $this->end_date->copy()->endOfDay()->isPast();
    }

    public function remainingDeposit(): int
    {
        return $this->status === self::PENDING ? max(0, $this->deposit_amount - $this->paid_amount) : 0;
    }

    public function remainingPrice(): int
    {
        return max(0, $this->total_price - $this->paid_amount);
    }

    /** Private link for the guest. It works until the stay is over. */
    public function statusUrl(): string
    {
        return url(URL::temporarySignedRoute('booking.status', $this->end_date->copy()->addDay()->endOfDay(), ['booking' => $this->id], absolute: false));
    }

    private static function newVariableSymbol(): string
    {
        do {
            $symbol = date('ym').random_int(1000, 9999);
        } while (static::where('variable_symbol', $symbol)->exists());

        return $symbol;
    }

    /**
     * An amount typed by an admin wins. Otherwise the price is calculated when the booking is
     * created and again when its dates or guests change, never just because the price list did.
     */
    private function applyPrice(GeneralSettings $settings): void
    {
        if ($this->total_price === null) {
            $this->total_price = $this->automaticPrice($settings);
            $this->price_is_manual = false;
        } elseif ($this->isDirty('total_price')) {
            $this->price_is_manual = $this->total_price !== $this->automaticPrice($settings);
        } elseif (! $this->price_is_manual && $this->isDirty(self::PRICE_INPUTS)) {
            $this->total_price = $this->automaticPrice($settings);
        }
    }

    private function automaticPrice(GeneralSettings $settings): int
    {
        if ($this->nights() < 1) {
            throw new InvalidArgumentException('A booking must last at least one night.');
        }

        $perNight = $this->graduate_count * $settings->graduate_price
            + $this->student_count * $settings->student_price
            + $this->child_count * $settings->child_price
            + $this->external_count * $settings->external_price
            + $this->dog_count * $settings->dog_price
            + $settings->wood_price;

        return $perNight * $this->nights();
    }

    /** Same rules as the price, except that a confirmed booking keeps the deposit it was confirmed with. */
    private function applyDeposit(GeneralSettings $settings): void
    {
        $automatic = (int) round($this->total_price * $settings->deposit_percentage / 100);

        if ($this->deposit_amount === null) {
            $this->deposit_amount = $automatic;
            $this->deposit_is_manual = false;
        } elseif ($this->isDirty('deposit_amount')) {
            $this->deposit_is_manual = $this->deposit_amount !== $automatic;
        } elseif ($this->wasFree()) {
            $this->deposit_amount = $automatic; // a deposit set by hand was lost when the stay became free
            $this->deposit_is_manual = false;
        } elseif (! $this->deposit_is_manual && $this->isDirty('total_price') && $this->status !== self::DEPOSIT_PAID) {
            $this->deposit_amount = $automatic;
        }

        $this->deposit_amount = min($this->deposit_amount, max(0, $this->total_price));
    }

    private function applyStatus(): void
    {
        // Only a person can bring a cancelled booking back; its beds may be taken by now.
        if ($this->status === self::CANCELLED) {
            return;
        }

        if ($this->paid_amount >= $this->deposit_amount) {
            $this->status = self::DEPOSIT_PAID; // also free bookings and bookings without a deposit
        } elseif ($this->exists && ! $this->isDirty('status') && $this->paid_amount < (int) $this->getOriginal('paid_amount')) {
            $this->status = self::PENDING; // a payment was corrected or returned
        } elseif ($this->wasFree() && ! $this->isDirty('status')) {
            $this->status = self::PENDING; // confirmed only because there was nothing to pay
        }
    }

    /** A free booking that has just got a price. */
    private function wasFree(): bool
    {
        return $this->exists && (int) $this->getOriginal('total_price') === 0 && $this->total_price > 0;
    }

    private function applyDeadline(GeneralSettings $settings): void
    {
        // Brought back from cancellation, or its payment turned out to belong elsewhere
        $reopened = in_array($this->getOriginal('status'), [self::CANCELLED, self::DEPOSIT_PAID], true) && $this->status === self::PENDING;

        // Only the day matters; the guest has until its end.
        $due = $this->payment_due_at?->copy()->endOfDay()->startOfSecond();

        if ($due === null || ($reopened && $due->isPast())) {
            $due = now()->addDays($settings->pending_window)->endOfDay()->startOfSecond();
        }

        // A deposit due after the arrival would make no sense to the guest, no matter which of the two moved.
        if ($this->isDirty('start_date') || $due->toDateString() !== $this->getOriginal('payment_due_at')?->toDateString()) {
            $due = $due->min($this->start_date->max(today())->copy()->endOfDay()->startOfSecond());
        }

        $this->payment_due_at = $due;

        if ($this->isDirty('payment_due_at') && ! $this->isDirty('last_warning_at')) {
            $this->last_warning_at = null;
        }
    }
}
