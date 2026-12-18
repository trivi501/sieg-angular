<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El taller aprueba la solicitud del área y agenda el día en que debe llevar el vehículo (estado "aprobado"), o la
 * revoca con un motivo ("no_procede"). Con la solicitud aprobada ya se cotiza y se hacen requisición y orden de compra,
 * aunque el vehículo no haya llegado. Nuevo tipo "revisión" con su resultado (sin hallazgos / con hallazgo) y fotos de
 * la unidad (placa visible y daño). Solo agrega columnas y una tabla: no toca lo capturado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            $t->dateTime('fecha_programada')->nullable()->after('fecha_solicitud');
            $t->timestamp('aprobado_at')->nullable()->after('fecha_programada');
            $t->foreignId('aprobo_user_id')->nullable()->after('aprobado_at');
            $t->foreign('aprobo_user_id', 'vm_aprobo_user_fk')->references('id')->on('users')->nullOnDelete();
            $t->text('no_procede_motivo')->nullable()->after('estado');
            $t->timestamp('no_procede_at')->nullable()->after('no_procede_motivo');
            $t->foreignId('no_procede_user_id')->nullable()->after('no_procede_at');
            $t->foreign('no_procede_user_id', 'vm_no_procede_user_fk')->references('id')->on('users')->nullOnDelete();
            $t->string('revision_resultado', 20)->nullable()->after('diagnostica');
            $t->text('hallazgo')->nullable()->after('revision_resultado');
            $t->timestamp('hallazgo_at')->nullable()->after('hallazgo');
        });

        Schema::create('vehiculo_mantenimiento_fotos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('vehiculo_mantenimiento_id');
            $t->foreign('vehiculo_mantenimiento_id', 'vm_fotos_mantenimiento_fk')->references('id')->on('vehiculo_mantenimientos')->cascadeOnDelete();
            $t->string('tipo', 10); // placa, dano, otra
            $t->string('momento', 12); // solicitud (la sube el área) o recepcion (el taller)
            $t->string('archivo_path');
            $t->string('archivo_nombre');
            $t->foreignId('user_id')->nullable();
            $t->foreign('user_id', 'vm_fotos_user_fk')->references('id')->on('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehiculo_mantenimiento_fotos');
        Schema::table('vehiculo_mantenimientos', function (Blueprint $t) {
            $t->dropForeign('vm_aprobo_user_fk');
            $t->dropForeign('vm_no_procede_user_fk');
            $t->dropColumn(['fecha_programada', 'aprobado_at', 'aprobo_user_id', 'no_procede_motivo', 'no_procede_at', 'no_procede_user_id',
                'revision_resultado', 'hallazgo', 'hallazgo_at']);
        });
    }
};
