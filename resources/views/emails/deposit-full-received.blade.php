@extends('emails.layout')

@section('heading', 'Záloha dorazila, rezervace je potvrzená')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    <p>zálohu jsme přijali a Vaše rezervace chaty Děvín je tím potvrzená.</p>

    @include('emails.components.booking-summary')

    @if ($booking->remainingPrice() > 0)
        <p>Doplatek <strong>{{ \App\Support\Czech::money($booking->remainingPrice()) }}</strong> uhradíte v hotovosti správci při příjezdu na chatu.</p>
    @endif

    <p>Těšíme se na Vaši návštěvu!</p>
@endsection
