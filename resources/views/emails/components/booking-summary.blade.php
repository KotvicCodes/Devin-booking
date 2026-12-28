@php
    use App\Models\Booking;
    use App\Support\Czech;

    $payment = \App\Services\PaymentInstructions::for($booking);
    [$statusText, $statusColor] = match ($booking->status) {
        Booking::PENDING => ['Čeká na zaplacení zálohy', '#b45309'],
        Booking::DEPOSIT_PAID => ['Potvrzeno', '#047857'],
        default => ['Zrušeno', '#b91c1c'],
    };
    $rows = array_filter([
        'Termín' => Czech::stay($booking),
        'Hosté' => Czech::guests($booking).($booking->reserve_whole ? ' (celá chata)' : ''),
        'Cena za pobyt' => Czech::money($booking->total_price),
        'Záloha' => $booking->deposit_amount > 0 ? Czech::money($booking->deposit_amount) : null,
        'Zaplaceno' => $booking->paid_amount > 0 ? Czech::money($booking->paid_amount) : null,
        'Variabilní symbol' => $booking->variable_symbol,
    ]);
@endphp

<table role="presentation" style="width: 100%; margin: 20px 0; border-collapse: collapse; background-color: #f9fafb; border-radius: 8px;">
    <tr>
        <td style="padding: 12px 8px 6px 16px; color: #4b5563; vertical-align: top;">Stav</td>
        <td style="padding: 12px 16px 6px 8px; font-weight: bold; color: {{ $statusColor }};">{{ $statusText }}</td>
    </tr>
    @foreach ($rows as $label => $value)
        <tr>
            <td style="padding: 6px 8px {{ $loop->last ? 12 : 6 }}px 16px; color: #4b5563; vertical-align: top; white-space: nowrap;">{{ $label }}</td>
            <td style="padding: 6px 16px {{ $loop->last ? 12 : 6 }}px 8px;">{{ $value }}</td>
        </tr>
    @endforeach
</table>

@if ($payment)
    <div style="margin: 20px 0; padding: 16px; border: 2px solid #1a56db; border-radius: 8px;">
        <p style="margin: 0 0 8px; font-size: 17px; font-weight: bold; color: #111827;">Zaplaťte zálohu do {{ $booking->payment_due_at->format('j. n. Y') }}</p>
        <p style="margin: 0;">
            Částka: <strong>{{ Czech::money($payment->amount) }}</strong><br>
            Číslo účtu: <strong>{{ $payment->account }}</strong><br>
            Variabilní symbol: <strong>{{ $payment->variableSymbol }}</strong>
        </p>
        <p style="margin: 12px 0 0;">
            <img src="{{ $message->embedData($payment->qrPng(), 'qr-platba.png') }}" alt="QR kód pro platbu zálohy" width="180" height="180" style="display: block; background-color: #ffffff;">
            <span style="font-size: 13px; color: #4b5563;">Naskenujte v mobilní aplikaci své banky.</span>
        </p>
        <p style="margin: 12px 0 0; font-size: 13px; color: #4b5563;">
            Rezervace je závazně potvrzená až po připsání platby na účet. Běžný převod může trvat i několik hodin, přes víkend déle.
        </p>
    </div>
@elseif ($booking->remainingDeposit() > 0)
    <p>Zbývá zaplatit zálohu <strong>{{ Czech::money($booking->remainingDeposit()) }}</strong>. Platební údaje Vám pošleme v samostatné zprávě.</p>
@endif

@if ($booking->status !== Booking::CANCELLED && ! $booking->hasEnded())
    <p><a href="{{ $booking->statusUrl() }}" style="color: #1a56db;">Zobrazit aktuální stav rezervace</a></p>
@endif
