<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adapta o modelo à planilha da Vó:
 *  - imóveis agrupados por endereço (Kitnets, Edif. Fernanda, Andradas 853…);
 *  - recebimento ligado ao imóvel (a locação é opcional: Airbnb e diárias
 *    entram como um valor por mês), separado em aluguel e extras.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apartments', function (Blueprint $table) {
            $table->string('property', 60)->default('Kitnets')->after('user_id');
        });
        Schema::table('apartments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'code']);
            $table->unique(['user_id', 'property', 'code']);
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('apartment_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            // aluguel | extras (limpeza, água, luz…)
            $table->string('category', 20)->default('aluguel')->after('amount');
            // Mês a que o valor se refere (a planilha só tem o mês).
            $table->date('reference_month')->nullable()->after('paid_at');
            // painel | alexa | planilha
            $table->string('source', 20)->nullable()->after('period_label');
            $table->string('notes', 255)->nullable()->after('source');
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('booking_id')->nullable()->change();
        });

        DB::table('payments')->orderBy('id')->each(function ($p) {
            $aptId = DB::table('bookings')->where('id', $p->booking_id)->value('apartment_id');
            DB::table('payments')->where('id', $p->id)->update(['apartment_id' => $aptId]);
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('apartment_id');
            $table->dropColumn(['category', 'reference_month', 'source', 'notes']);
        });
        Schema::table('apartments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'property', 'code']);
            $table->unique(['user_id', 'code']);
            $table->dropColumn('property');
        });
    }
};
