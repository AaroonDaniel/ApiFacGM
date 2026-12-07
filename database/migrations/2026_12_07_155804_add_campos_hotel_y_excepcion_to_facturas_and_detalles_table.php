<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->integer('faccanthuesp')->nullable()->after('factipfac');
            $table->integer('faccanthab')->nullable()->after('faccanthuesp');
            $table->integer('faccantmay')->nullable()->after('faccanthab');
            $table->integer('faccantmen')->nullable()->after('faccantmay');
            $table->dateTime('facfchingreso')->nullable()->after('faccantmen');
            $table->unsignedTinyInteger('faccodexc')->default(0)->after('facdesc');
        });

        Schema::table('factura_detalles', function (Blueprint $table) {
            $table->integer('facdettipohab')->nullable()->after('facdetsub');
            $table->text('facdetdethuesp')->nullable()->after('facdettipohab');
        });
    }

    public function down(): void
    {
        Schema::table('factura_detalles', function (Blueprint $table) {
            $table->dropColumn(['facdettipohab', 'facdetdethuesp']);
        });

        Schema::table('facturas', function (Blueprint $table) {
            $table->dropColumn([
                'faccanthuesp',
                'faccanthab',
                'faccantmay',
                'faccantmen',
                'facfchingreso',
                'faccodexc',
            ]);
        });
    }
};