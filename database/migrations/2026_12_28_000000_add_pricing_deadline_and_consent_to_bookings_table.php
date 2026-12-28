<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Payments are matched by variable symbol, so two bookings must never share one.
        $duplicates = DB::table('bookings')->whereNotNull('variable_symbol')
            ->groupBy('variable_symbol')->havingRaw('COUNT(*) > 1')->selectRaw('MIN(id) AS id')->pluck('id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Bookings share a variable symbol (first booking IDs: '.$duplicates->implode(', ').'). Give each booking its own symbol, then run the migration again.');
        }

        Schema::table('bookings', function (Blueprint $table) {
            // Set when an admin typed the amount; automatic amounts follow dates and guests.
            $table->boolean('price_is_manual')->default(false)->after('total_price');
            $table->boolean('deposit_is_manual')->default(false)->after('deposit_amount');

            // Fixed when the booking is made, so changing the setting never shortens a promised deadline.
            $table->timestamp('payment_due_at')->nullable()->after('variable_symbol');

            // Consents given on the public form. Bookings entered by an admin have none.
            $table->boolean('show_name_publicly')->default(false)->after('customer_phone');
            $table->timestamp('consented_at')->nullable()->after('show_name_publicly');

            $table->unique('variable_symbol');
            $table->index(['status', 'end_date']);
        });

        // Existing bookings keep the behaviour they have today.
        DB::table('bookings')->update(['show_name_publicly' => true]);

        $window = json_decode((string) DB::table('settings')
            ->where(['group' => 'pricing', 'name' => 'pending_window'])->value('payload')) ?? 14;

        DB::table('bookings')->select(['id', 'created_at', 'updated_at'])->orderBy('id')->each(function (object $booking) use ($window) {
            DB::table('bookings')->where('id', $booking->id)->update([
                'payment_due_at' => Carbon::parse($booking->created_at)->addDays((int) $window)->endOfDay()->startOfSecond(),
                'updated_at' => $booking->updated_at,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropUnique(['variable_symbol']);
            $table->dropIndex(['status', 'end_date']);
            $table->dropColumn(['price_is_manual', 'deposit_is_manual', 'payment_due_at', 'show_name_publicly', 'consented_at']);
        });
    }
};
