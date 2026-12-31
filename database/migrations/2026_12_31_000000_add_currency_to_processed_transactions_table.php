<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('processed_transactions', function (Blueprint $table) {
            $table->string('currency', 3)->default('CZK')->after('amount');
        });

        // Until now only the note told that a waiting payment is not in crowns.
        DB::table('processed_transactions')->where('status', '!=', 'processed')
            ->whereRaw("notes REGEXP '^Platba je v jiné měně [(][A-Z]{3}[)]'")
            ->update(['currency' => DB::raw("SUBSTRING(notes, LOCATE('(', notes) + 1, 3)")]);
    }

    public function down(): void
    {
        Schema::table('processed_transactions', fn (Blueprint $table) => $table->dropColumn('currency'));
    }
};
