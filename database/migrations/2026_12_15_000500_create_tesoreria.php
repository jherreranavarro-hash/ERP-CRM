<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 4, tesorería: nóminas de pago a proveedores y prestadores, y conciliación
 * de la cartola del banco con los movimientos contables de cada cuenta bancaria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas_bancarias', function (Blueprint $table) {
            $table->string('tipo', 15)->default('corriente');   // corriente, vista, ahorro
        });

        Schema::create('nominas_pago', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedInteger('numero');
            $table->foreignId('cuenta_bancaria_id')->constrained('cuentas_bancarias');
            $table->date('fecha_pago');
            $table->string('glosa', 200)->nullable();
            $table->bigInteger('total')->default(0);
            $table->string('estado', 10)->default('borrador');     // borrador, aprobada, pagada, anulada
            $table->foreignId('creado_por')->constrained('users');
            $table->foreignId('aprobado_por')->nullable()->constrained('users');
            $table->timestamp('aprobado_at')->nullable();
            $table->foreignId('pagado_por')->nullable()->constrained('users');
            $table->timestamp('pagada_at')->nullable();
            $table->foreignId('asiento_id')->nullable()->constrained('asientos');
            $table->timestamps();
            $table->unique(['empresa_id', 'numero']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE nominas_pago
                ADD CONSTRAINT nominas_estado CHECK (estado IN ('borrador', 'aprobada', 'pagada', 'anulada')),
                ADD CONSTRAINT nominas_pagada CHECK (estado <> 'pagada' OR (asiento_id IS NOT NULL AND aprobado_por IS NOT NULL));
        SQL);
        Rls::habilitar('nominas_pago');

        Schema::create('nomina_pago_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('nomina_pago_id')->constrained('nominas_pago')->cascadeOnDelete();
            $table->foreignId('tercero_id')->constrained('terceros');
            $table->string('origen_tipo', 30);                     // documento_compra, boleta_honorarios
            $table->unsignedBigInteger('origen_id');
            $table->bigInteger('monto');                           // la nota de crédito va en negativo
            $table->boolean('activo')->default(true);              // false al anular la nómina
            $table->timestamps();
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE nomina_pago_items ADD CONSTRAINT items_origen CHECK (origen_tipo IN ('documento_compra', 'boleta_honorarios'));
            -- Un documento o boleta está a lo más en una nómina vigente.
            CREATE UNIQUE INDEX items_una_nomina ON nomina_pago_items (empresa_id, origen_tipo, origen_id) WHERE activo;
        SQL);
        Rls::habilitar('nomina_pago_items');

        Schema::table('documentos_compra', function (Blueprint $table) {
            $table->foreignId('pago_asiento_id')->nullable()->constrained('asientos');
            $table->date('pagado_el')->nullable();
        });
        Schema::table('boletas_honorarios', function (Blueprint $table) {
            $table->foreignId('pago_asiento_id')->nullable()->constrained('asientos');
            $table->date('pagada_el')->nullable();
        });

        Schema::create('movimientos_bancarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('cuenta_bancaria_id')->constrained('cuentas_bancarias');
            $table->date('fecha');
            $table->string('descripcion', 200);
            $table->string('referencia', 60)->nullable();
            $table->bigInteger('monto');                            // abono positivo, cargo negativo
            $table->bigInteger('saldo')->nullable();
            $table->char('huella', 64);                             // evita cargar dos veces el mismo movimiento
            $table->string('estado', 10)->default('pendiente');     // pendiente, conciliado, ignorado
            $table->foreignId('asiento_linea_id')->nullable()->constrained('asiento_lineas');
            $table->foreignId('conciliado_por')->nullable()->constrained('users');
            $table->timestamp('conciliado_at')->nullable();
            $table->timestamps();
            $table->unique(['cuenta_bancaria_id', 'huella']);
            $table->index(['empresa_id', 'cuenta_bancaria_id', 'estado']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE movimientos_bancarios
                ADD CONSTRAINT movimientos_estado CHECK (estado IN ('pendiente', 'conciliado', 'ignorado')),
                ADD CONSTRAINT movimientos_monto CHECK (monto <> 0),
                ADD CONSTRAINT movimientos_conciliado CHECK (estado <> 'conciliado' OR asiento_linea_id IS NOT NULL);
            -- Una línea contable se concilia con un solo movimiento del banco.
            CREATE UNIQUE INDEX movimientos_linea_unica ON movimientos_bancarios (asiento_linea_id) WHERE asiento_linea_id IS NOT NULL;
        SQL);
        Rls::habilitar('movimientos_bancarios');
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_bancarios');
        Schema::table('boletas_honorarios', fn (Blueprint $t) => [$t->dropConstrainedForeignId('pago_asiento_id'), $t->dropColumn('pagada_el')]);
        Schema::table('documentos_compra', fn (Blueprint $t) => [$t->dropConstrainedForeignId('pago_asiento_id'), $t->dropColumn('pagado_el')]);
        Schema::dropIfExists('nomina_pago_items');
        Schema::dropIfExists('nominas_pago');
        Schema::table('cuentas_bancarias', fn (Blueprint $t) => $t->dropColumn('tipo'));
    }
};
