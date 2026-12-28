<?php

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\ProcessedTransaction;
use App\Models\User;
use App\Settings\GeneralSettings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/** Made-up data for trying the app out. It has a known admin password, so it never runs in production. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data must not be added to production. Use app:create-admin for the first account.');
        }

        Mail::fake(); // example bookings must not send e-mails

        User::firstOrCreate(['email' => 'admin@example.com'], ['name' => 'Demo Admin', 'password' => 'demo-password-123', 'is_super_admin' => true]);
        User::firstOrCreate(['email' => 'spravce@example.com'], ['name' => 'Demo Správce', 'password' => 'demo-password-123', 'can_view_bookings' => true]);

        app(GeneralSettings::class)->fill([
            'bank_account_number' => '19-2000145399', // example number from the Czech banking standard
            'bank_code' => '0800',
            'contact_email' => 'chata@example.com',
            'contact_phone' => '+420 123 456 789',
        ])->save();

        if (Booking::exists()) {
            return;
        }

        $booking = fn (int $from, int $nights, string $name, array $more = []) => Booking::create($more + [
            'start_date' => today()->addDays($from),
            'end_date' => today()->addDays($from + $nights),
            'customer_name' => $name,
            'customer_email' => 'host'.abs($from).'@example.com',
            'customer_phone' => '+420 700 000 0'.str_pad((string) (abs($from) % 100), 2, '0', STR_PAD_LEFT),
            'show_name_publicly' => true,
            'consented_at' => now(),
            'graduate_count' => 4,
        ]);

        $booking(-20, 2, 'Petr Minulý', ['paid_amount' => 6800]);
        $booking(-1, 3, 'Alena Přítomná', ['student_count' => 8, 'paid_amount' => 2700]);
        $booking(5, 2, 'Třída 3. B', ['student_count' => 24, 'external_count' => 2, 'paid_amount' => 3000]);
        $booking(12, 3, 'Karel Čekající', ['child_count' => 3, 'dog_count' => 1]);
        $booking(12, 2, 'Eva Souběžná', ['external_count' => 6, 'paid_amount' => 500]);
        $booking(26, 4, 'Údržba', ['reserve_whole' => true, 'total_price' => 0, 'customer_email' => null, 'customer_phone' => null, 'show_name_publicly' => false]);
        $booking(40, 2, 'Jan Zrušený', ['status' => Booking::CANCELLED]);
        $booking(60, 2, 'Lucie Budoucí', ['graduate_count' => 10]);

        ProcessedTransaction::create(['transaction_id' => 'DEMO-1', 'variable_symbol' => '', 'amount' => 1360, 'paid_on' => today(), 'status' => ProcessedTransaction::UNMATCHED, 'notes' => 'Platba nemá variabilní symbol.']);
    }
}
