<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Cada línea del presupuesto es de un ejercicio fiscal; lo importado hasta ahora es el presupuesto 2026. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presupuesto 2024', function (Blueprint $table) {
            $table->unsignedSmallInteger('ejercicio')->nullable()->index('presupuesto_ejercicio_index');
        });
        DB::table('presupuesto 2024')->update(['ejercicio' => 2026]);
    }

    public function down(): void
    {
        Schema::table('presupuesto 2024', function (Blueprint $table) {
            $table->dropIndex('presupuesto_ejercicio_index');
            $table->dropColumn('ejercicio');
        });
    }
};
