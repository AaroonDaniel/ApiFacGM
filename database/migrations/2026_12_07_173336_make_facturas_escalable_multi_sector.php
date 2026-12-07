<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->dropUnique('facturas_dosificacion_numero_unica');
            $table->unique(
                ['emiid', 'facsuc', 'facpdv', 'facdocsec', 'facnro'],
                'facturas_dosificacion_sector_numero_unica'
            );
            $table->json('facdatosextra')->nullable()->after('facfchingreso');
        });

        Schema::table('factura_detalles', function (Blueprint $table) {
            $table->json('facdetextra')->nullable()->after('facdetdethuesp');
        });
    }

    public function down(): void
    {
        Schema::table('factura_detalles', function (Blueprint $table) {
            $table->dropColumn('facdetextra');
        });

        Schema::table('facturas', function (Blueprint $table) {
            $table->dropUnique('facturas_dosificacion_sector_numero_unica');
            $table->unique(
                ['emiid', 'facsuc', 'facpdv', 'facnro'],
                'facturas_dosificacion_numero_unica'
            );
            $table->dropColumn('facdatosextra');
        });
    }
};