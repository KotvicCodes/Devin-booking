<?php

namespace App\Models;

use App\Support\Czech;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProcessedTransaction extends Model
{
    public const PROCESSED = 'processed'; // credited to a booking

    public const UNMATCHED = 'unmatched'; // waits for an admin

    public const SKIPPED = 'skipped'; // does not belong to any booking

    public const STATUS_LABELS = [
        self::PROCESSED => 'Připsáno',
        self::UNMATCHED => 'Nespárováno',
        self::SKIPPED => 'Nesouvisí',
    ];

    protected $fillable = [
        'transaction_id',
        'booking_id',
        'variable_symbol',
        'amount',
        'currency',
        'paid_on',
        'status',
        'notes',
    ];

    // Mirrors the column default
    protected $attributes = [
        'currency' => 'CZK',
    ];

    protected $casts = [
        'amount' => 'integer',
        'paid_on' => 'date',
    ];

    /** False for a payment whose value in crowns is not known yet. */
    public function isInCrowns(): bool
    {
        return $this->currency === 'CZK';
    }

    public function formattedAmount(): string
    {
        return $this->isInCrowns() ? Czech::money($this->amount) : "{$this->amount}\u{00A0}{$this->currency}";
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
