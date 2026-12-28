@php
    use App\Models\Booking;
    use App\Support\Czech;

    [$statusText, $statusClass] = match ($booking->status) {
        Booking::PENDING => ['Čeká na zaplacení zálohy', 'text-amber-700 dark:text-amber-400'],
        Booking::DEPOSIT_PAID => ['Potvrzeno', 'text-fg-success-strong dark:text-green-400'],
        default => ['Zrušeno', 'text-fg-danger-strong dark:text-red-400'],
    };
    $card = 'p-4 sm:p-6 bg-white dark:bg-gray-800 border border-default-medium dark:border-gray-700 rounded-base shadow-xs';
@endphp

<x-public-layout title="Stav rezervace - Chata Děvín" heading="Vaše rezervace">
    @if (session('booking_created'))
        <div role="status" class="p-4 sm:p-6 bg-success-soft dark:bg-green-900/20 border border-success-subtle dark:border-green-800 rounded-base text-heading dark:text-white">
            <p class="font-medium">Rezervaci jsme přijali, děkujeme!</p>
            <p class="mt-1 text-sm">Potvrzení posíláme na Váš e-mail. Pokud do pár minut nedorazí, zkontrolujte složku se spamem. Na tuto stránku se můžete kdykoli vrátit přes odkaz v e-mailu.</p>
        </div>
    @endif

    <section class="{{ $card }}">
        <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
            <dt>Stav</dt>
            <dd class="font-medium {{ $statusClass }}">{{ $statusText }}</dd>
            <dt>Termín</dt>
            <dd class="text-heading dark:text-white">{{ Czech::stay($booking) }}</dd>
            <dt>Hosté</dt>
            <dd class="text-heading dark:text-white">{{ Czech::guests($booking) }}{{ $booking->reserve_whole ? ' (celá chata)' : '' }}</dd>
            <dt>Cena za pobyt</dt>
            <dd class="text-heading dark:text-white">{{ Czech::money($booking->total_price) }}</dd>
            @if ($booking->paid_amount > 0)
                <dt>Zaplaceno</dt>
                <dd class="text-heading dark:text-white">{{ Czech::money($booking->paid_amount) }}</dd>
            @endif
        </dl>

        @if ($booking->status === Booking::DEPOSIT_PAID && $booking->remainingPrice() > 0)
            <p class="mt-4 text-sm">Doplatek {{ Czech::money($booking->remainingPrice()) }} uhradíte v hotovosti správci při příjezdu.</p>
        @endif
    </section>

    @if ($payment)
        <section class="{{ $card }}">
            <h2 class="mb-4 text-lg font-medium text-heading dark:text-white">Zaplaťte zálohu do {{ $booking->payment_due_at->format('j. n. Y') }}</h2>
            <div class="flex flex-col sm:flex-row gap-6 sm:items-center">
                <img src="data:image/png;base64,{{ base64_encode($payment->qrPng()) }}" alt="QR kód pro platbu zálohy" width="200" height="200" class="bg-white rounded-base">
                <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-3 text-sm">
                    <dt>Částka</dt>
                    <dd class="font-medium text-heading dark:text-white">{{ Czech::money($payment->amount) }}</dd>
                    <dt>Číslo účtu</dt>
                    <dd class="font-medium text-heading dark:text-white">{{ $payment->account }}</dd>
                    <dt>Variabilní symbol</dt>
                    <dd class="font-medium text-heading dark:text-white">{{ $payment->variableSymbol }}</dd>
                </dl>
            </div>
            <p class="mt-4 text-sm">QR kód naskenujte v mobilní aplikaci své banky. Rezervace je závazně potvrzená až po připsání platby na účet, což může trvat i několik hodin, přes víkend déle.</p>
        </section>
    @elseif ($booking->remainingDeposit() > 0)
        <section class="{{ $card }} text-sm">Zbývá zaplatit zálohu {{ Czech::money($booking->remainingDeposit()) }}. Platební údaje Vám pošleme e-mailem.</section>
    @endif

    <p class="text-sm text-center">
        @if ($settings->contact_email !== '')
            Dotazy a změny: <a href="mailto:{{ $settings->contact_email }}" class="text-fg-brand dark:text-blue-400 hover:underline">{{ $settings->contact_email }}</a>{{ $settings->contact_phone !== '' ? ', '.$settings->contact_phone : '' }}<br>
        @endif
        <a href="{{ route('home') }}" class="text-fg-brand dark:text-blue-400 hover:underline">Zpět na kalendář</a>
    </p>
</x-public-layout>
