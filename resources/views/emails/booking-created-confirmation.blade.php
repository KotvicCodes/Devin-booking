@extends('emails.layout')

@section('heading', 'Děkujeme za rezervaci')

@section('content')
    <p>Dobrý den, {{ $booking->customer_name }},</p>

    @if ($booking->status === \App\Models\Booking::PENDING)
        <p>Vaši rezervaci chaty Děvín jsme přijali. Termín Vám držíme, potvrzený bude po zaplacení zálohy.</p>
    @else
        <p>Vaše rezervace chaty Děvín je potvrzená.</p>
    @endif

    @include('emails.components.booking-summary')

    <p>Těšíme se na Vaši návštěvu!</p>
@endsection
