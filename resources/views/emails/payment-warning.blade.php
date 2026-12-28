@extends('emails.layout')

@section('heading', 'Připomínáme zálohu za rezervaci')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>Vaše rezervace chaty Děvín stále čeká na zaplacení zálohy. Prosíme o platbu do <strong>{{ $booking->payment_due_at->format('j. n. Y') }}</strong>.</p>

    @include('emails.components.booking-summary')

    <p>Bez zaplacené zálohy se rezervace po tomto datu automaticky zruší a termín se uvolní dalším zájemcům. Pokud jste platbu už odeslali, tuto zprávu prosím ignorujte.</p>
@endsection
