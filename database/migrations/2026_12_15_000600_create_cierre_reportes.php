<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 5, cierre y reportes: cierre mensual (verificaciones, centralización de
 * impuestos y bloqueo del período), presupuesto por cuenta y centro de costo,
 * y asiento del pago del F29.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cierres_mensuales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->char('periodo', 7);                                   // AAAA-MM
            $table->string('estado', 10)->default('abierto');             // abierto, cerrado
            $table->jsonb('verificaciones')->nullable();                  // foto de las verificaciones al cerrar
            $table->jsonb('centralizacion')->nullable();                  // montos centralizados
            $table->foreignId('centralizacion_asiento_id')->nullable()->constrained('asientos');
            $table->foreignId('centralizado_por')->nullable()->constrained('users');
            $table->timestamp('centralizado_at')->nullable();
            $table->foreignId('cerrado_por')->nullable()->constrained('users');
            $table->timestamp('cerrado_at')->nullable();
            $table->foreignId('reabierto_por')->nullable()->constrained('users');
            $table->timestamp('reabierto_at')->nullable();
            $table->string('motivo_reapertura', 200)->nullable();
            $table->timestamps();
            $table->unique(['empresa_id', 'periodo']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE cierres_mensuales
                ADD CONSTRAINT cierres_periodo CHECK (periodo ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                ADD CONSTRAINT cierres_estado CHECK (estado IN ('abierto', 'cerrado')),
                -- Cuatro ojos: quien centraliza no cierra.
                ADD CONSTRAINT cierres_cuatro_ojos CHECK (estado <> 'cerrado' OR cerrado_por IS DISTINCT FROM centralizado_por);
        SQL);
        Rls::habilitar('cierres_mensuales');

        Schema::create('presupuestos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->smallInteger('anio');
            $table->foreignId('cuenta_id')->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->constrained('centros_costo');
            $table->jsonb('montos');                                      // 12 montos, enero a diciembre
            $table->foreignId('editado_por')->constrained('users');
            $table->timestamps();
            $table->unique(['empresa_id', 'anio', 'cuenta_id', 'centro_costo_id']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE presupuestos
                ADD CONSTRAINT presupuestos_anio CHECK (anio BETWEEN 2000 AND 2100),
                ADD CONSTRAINT presupuestos_montos CHECK (jsonb_typeof(montos) = 'array' AND jsonb_array_length(montos) = 12);
        SQL);
        Rls::habilitar('presupuestos');

        Schema::table('obligaciones_fiscales', function (Blueprint $table) {
            $table->foreignId('pago_asiento_id')->nullable()->constrained('asientos');
        });
    }

    public function down(): void
    {
        Schema::table('obligaciones_fiscales', fn (Blueprint $t) => $t->dropConstrainedForeignId('pago_asiento_id'));
        Schema::dropIfExists('presupuestos');
        Schema::dropIfExists('cierres_mensuales');
    }
};
