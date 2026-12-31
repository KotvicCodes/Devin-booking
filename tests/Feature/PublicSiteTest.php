<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Settings\GeneralSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PublicSiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_home_page_renders_booking_form(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSeeLivewire('booking-form');
    }

    public function test_availability_api_returns_rules_and_active_future_bookings_only(): void
    {
        $active = $this->makeBooking(['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)]);
        $this->makeBooking(['start_date' => today()->addDays(20), 'end_date' => today()->addDays(22)], status: 'cancelled');
        $this->makeBooking(['start_date' => today()->subDays(10), 'end_date' => today()->subDays(8)]);

        $response = $this->getJson('/api/availability')->assertOk();

        $response->assertJsonStructure([
            'cabin_rules' => ['bed_capacity', 'prices' => ['graduate', 'student', 'child', 'external', 'dog', 'wood'], 'deposit_percentage', 'pending_window'],
            'bookings' => [['customer_name', 'start_date', 'end_date', 'reserved_beds', 'reserve_whole', 'status']],
        ]);
        $this->assertSame([$active->start_date->toDateString()], array_column($response->json('bookings'), 'start_date'));
        $this->assertArrayNotHasKey('bank_account_number', $response->json('cabin_rules'));
    }

    public function test_public_api_shows_a_name_only_with_consent_and_nothing_else_personal(): void
    {
        $dates = ['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)];
        $this->makeBooking($dates + ['customer_name' => 'Souhlas Udělen', 'show_name_publicly' => true]);
        $this->makeBooking($dates + ['customer_name' => 'Bez Souhlasu', 'customer_phone' => '777123456', 'customer_notes' => 'soukromé']);

        $response = $this->getJson('/api/availability')->assertOk();

        $this->assertSame(['Souhlas Udělen', null], array_column($response->json('bookings'), 'customer_name'));
        foreach (['Bez Souhlasu', 'guest@example.com', '777123456', 'soukrom'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_status_page_needs_the_signed_link_and_shows_no_contact_details(): void
    {
        app(GeneralSettings::class)->fill(['bank_account_number' => '19-2000145399', 'bank_code' => '0800'])->save();
        $booking = $this->makeBooking(['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)]);
        $other = $this->makeBooking(['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)]);

        $this->get("/rezervace/{$booking->id}")->assertForbidden();
        $this->get('/rezervace/999999')->assertForbidden(); // the same answer, so it does not tell which bookings exist
        $this->get(str_replace("/rezervace/{$booking->id}", "/rezervace/{$other->id}", $booking->statusUrl()))->assertForbidden();

        $this->get($booking->statusUrl())->assertOk()
            ->assertSee(['19-2000145399/0800', $booking->variable_symbol, 'data:image/png;base64,'], false)
            ->assertDontSee(['Test Guest', 'guest@example.com'])
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $url = $booking->statusUrl();
        $this->travelTo($booking->end_date->copy()->addDays(3));
        $this->get($url)->assertForbidden();
    }

    public function test_forwarded_link_works_and_an_expired_one_says_so_in_czech(): void
    {
        $booking = $this->makeBooking(['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)]);
        $url = $booking->statusUrl();

        $this->get($url.'&fbclid=abc&utm_source=newsletter')->assertOk();
        $this->get($url.'&booking=5')->assertForbidden();

        $this->travelTo($booking->end_date->copy()->addDays(3));
        $this->get($url)->assertForbidden()->assertSee('Odkaz už neplatí')->assertDontSee('Invalid signature');
    }

    public function test_pages_refuse_third_party_content(): void
    {
        $response = $this->get('/')->assertOk()->assertHeader('X-Frame-Options', 'DENY');

        $this->assertStringContainsString("default-src 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertDoesNotMatchRegularExpression('#(?:src|href)="https?://(?!localhost)#', $response->getContent());
    }

    public function test_client_address_comes_from_a_trusted_proxy_only(): void
    {
        Route::get('/_ip', fn () => request()->ip());

        TrustProxies::at([]);
        $this->get('/_ip', ['X-Forwarded-For' => '203.0.113.9'])->assertContent('127.0.0.1');
        TrustProxies::at('*');
        $this->get('/_ip', ['X-Forwarded-For' => '203.0.113.9'])->assertContent('203.0.113.9');
        TrustProxies::at([]);
    }

    public function test_address_and_browser_of_visitors_are_not_stored(): void
    {
        config(['session.driver' => 'database']);
        $visitor = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Recognisable Browser'];
        $url = $this->makeBooking(['start_date' => today()->addDays(10), 'end_date' => today()->addDays(12)])->statusUrl();

        $this->withServerVariables($visitor)->get($url)->assertOk();

        $session = DB::table('sessions')->first();
        $this->assertNotNull($session);
        $this->assertSame([null, null], [$session->ip_address, $session->user_agent]);

        // A session from before the upgrade loses them with the next request.
        DB::table('sessions')->update(['ip_address' => '203.0.113.9', 'user_agent' => 'Recognisable Browser']);
        $this->withCredentials()->withCookie(config('session.cookie'), $session->id)->get($url)->assertOk();
        $this->assertSame([[null, null]], DB::table('sessions')->get()->map(fn ($row) => [$row->ip_address, $row->user_agent])->all());

        // Rate limits end up in the same database.
        foreach (['availability', 'booking-status'] as $limiter) {
            $limit = RateLimiter::limiter($limiter)(Request::create('/', server: $visitor));
            $this->assertSame(hash_hmac('sha256', '203.0.113.9', config('app.key')), $limit->key);
        }
    }

    private function makeBooking(array $attributes, string $status = 'pending'): Booking
    {
        $booking = Booking::create($attributes + [
            'customer_name' => 'Test Guest',
            'customer_email' => 'guest@example.com',
            'graduate_count' => 2,
        ]);

        if ($status !== $booking->status) {
            $booking->updateQuietly(['status' => $status]);
        }

        return $booking;
    }
}
