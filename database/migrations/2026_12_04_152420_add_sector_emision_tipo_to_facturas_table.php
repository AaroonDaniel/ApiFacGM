<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->unsignedSmallInteger('facdocsec')->default(1);
            $table->unsignedSmallInteger('facemision')->default(1);
            $table->unsignedSmallInteger('factipfac')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->dropColumn(['facdocsec', 'facemision', 'factipfac']);
        });
    }
};