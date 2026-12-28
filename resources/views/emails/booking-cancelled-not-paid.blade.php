@extends('emails.layout')

@section('heading', 'Vaše rezervace byla zrušena')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>Vaši rezervaci chaty Děvín jsme automaticky zrušili, protože jsme do {{ $booking->payment_due_at->format('j. n. Y') }} nedostali celou zálohu.</p>

    @include('emails.components.booking-summary')

    @if ($booking->paid_amount > 0)
        <p>Ohledně vrácení zaplacené částky se Vám ozveme.</p>
    @endif

    <p>Pokud máte o pobyt stále zájem, vytvořte si prosím <a href="{{ route('home') }}" style="color: #1a56db;">novou rezervaci</a>. Jestli jste platbu už odeslali, napište nám.</p>
@endsection
