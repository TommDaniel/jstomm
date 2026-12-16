<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('apartments', function (Blueprint $table) {
            // Número do kit como a Vó fala ("kit 202"). Usado pela Alexa e pelo painel.
            $table->string('code', 20)->nullable()->after('name');
            // Valor mensal de referência, para sugerir no lançamento e calcular potencial.
            $table->decimal('reference_rent', 10, 2)->nullable()->after('code');
            $table->unique(['user_id', 'code']);
        });

        // Até aqui o número do kit era digitado no campo "endereço" (101, 202…).
        DB::table('apartments')->orderBy('id')->each(function ($apt) {
            $address = trim((string) $apt->address);
            if (preg_match('/^\d{2,4}$/', $address)) {
                DB::table('apartments')->where('id', $apt->id)->update(['code' => $address]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('apartments', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'code']);
            $table->dropColumn(['code', 'reference_rent']);
        });
    }
};
