@extends('emails.layout')

@section('heading', 'Záloha ještě není celá')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>děkujeme za platbu. Zatím jsme přijali <strong>{{ \App\Support\Czech::money($booking->paid_amount) }}</strong>, do celé zálohy ještě chybí <strong>{{ \App\Support\Czech::money($booking->remainingDeposit()) }}</strong>.</p>

    @include('emails.components.booking-summary')

    <p>Po doplacení Vám přijde potvrzení rezervace.</p>
@endsection
