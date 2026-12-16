<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // Anúncio do Airbnb de onde a reserva veio. O hóspede pode ser colocado
            // em outro kit (apartment_id); o anúncio continua o mesmo.
            $table->foreignId('listing_apartment_id')->nullable()->after('apartment_id')
                ->constrained('apartments')->nullOnDelete();
        });

        DB::table('bookings')->where('platform', 'airbnb')->whereNotNull('external_uid')
            ->update(['listing_apartment_id' => DB::raw('apartment_id')]);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('listing_apartment_id');
        });
    }
};
