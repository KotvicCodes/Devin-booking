<?php

namespace App\Models;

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
        'paid_on',
        'status',
        'notes',
    ];

    protected $casts = [
        'amount' => 'integer',
        'paid_on' => 'date',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }
}
