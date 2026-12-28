@extends('emails.layout')

@section('heading', 'Vaše rezervace se změnila')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>upravili jsme Vaši rezervaci chaty Děvín. Takhle vypadá teď:</p>

    @include('emails.components.booking-summary')

    <p>Pokud něco nesouhlasí, dejte nám prosím vědět.</p>
@endsection
