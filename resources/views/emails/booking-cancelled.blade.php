@extends('emails.layout')

@section('heading', 'Vaše rezervace byla zrušena')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>Vaše rezervace chaty Děvín byla zrušena.</p>

    @include('emails.components.booking-summary')

    @if ($booking->paid_amount > 0)
        <p>Ohledně vrácení zaplacené částky se Vám ozveme.</p>
    @endif
@endsection
