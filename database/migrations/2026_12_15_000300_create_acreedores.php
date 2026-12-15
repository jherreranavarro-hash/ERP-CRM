<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 3, acreedores: préstamos y leasing con su tabla de cuotas, boletas de
 * honorarios con retención, e impuestos y cotizaciones por período.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('obligaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('tercero_id')->constrained('terceros');
            $table->string('tipo', 10);                           // prestamo, leasing
            $table->string('numero_contrato', 40);
            $table->string('descripcion', 200)->nullable();
            $table->bigInteger('monto_capital');
            $table->decimal('tasa_mensual', 8, 5);                // % mensual
            $table->unsignedSmallInteger('cuotas');
            $table->date('fecha_desembolso');
            $table->date('primera_cuota');
            $table->bigInteger('cuota_fija');
            $table->boolean('afecta_iva')->default(false);         // leasing: la cuota lleva IVA
            $table->foreignId('centro_costo_id')->constrained('centros_costo'); // centro de los intereses
            $table->string('estado', 10)->default('borrador');     // borrador, vigente, pagada, anulada
            $table->foreignId('creado_por')->constrained('users');
            $table->foreignId('aprobado_por')->nullable()->constrained('users');
            $table->timestamp('aprobado_at')->nullable();
            $table->foreignId('asiento_id')->nullable()->constrained('asientos');
            $table->timestamps();
            $table->unique(['empresa_id', 'tercero_id', 'numero_contrato']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE obligaciones
                ADD CONSTRAINT obligaciones_tipo CHECK (tipo IN ('prestamo', 'leasing')),
                ADD CONSTRAINT obligaciones_estado CHECK (estado IN ('borrador', 'vigente', 'pagada', 'anulada')),
                ADD CONSTRAINT obligaciones_montos CHECK (monto_capital > 0 AND cuotas > 0 AND tasa_mensual >= 0 AND cuota_fija > 0),
                ADD CONSTRAINT obligaciones_cuatro_ojos CHECK (aprobado_por IS NULL OR aprobado_por <> creado_por);
        SQL);
        Rls::habilitar('obligaciones');

        Schema::create('obligacion_cuotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('obligacion_id')->constrained('obligaciones')->cascadeOnDelete();
            $table->unsignedSmallInteger('numero');
            $table->date('vencimiento');
            $table->bigInteger('capital');
            $table->bigInteger('interes');
            $table->bigInteger('iva')->default(0);
            $table->bigInteger('total');
            $table->bigInteger('saldo');                            // capital adeudado después de esta cuota
            $table->string('estado', 10)->default('pendiente');     // pendiente, pagada
            $table->date('pagada_el')->nullable();
            $table->foreignId('asiento_id')->nullable()->constrained('asientos');
            $table->timestamps();
            $table->unique(['obligacion_id', 'numero']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE obligacion_cuotas
                ADD CONSTRAINT cuotas_estado CHECK (estado IN ('pendiente', 'pagada')),
                ADD CONSTRAINT cuotas_montos CHECK (capital >= 0 AND interes >= 0 AND iva >= 0 AND total = capital + interes + iva AND saldo >= 0);
        SQL);
        Rls::habilitar('obligacion_cuotas');

        Schema::create('boletas_honorarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('tercero_id')->constrained('terceros');
            $table->unsignedBigInteger('numero');
            $table->date('fecha');
            $table->bigInteger('monto_bruto');
            $table->decimal('tasa_retencion', 5, 2);
            $table->bigInteger('retencion');
            $table->bigInteger('liquido');
            $table->string('retiene', 10)->default('receptor');     // receptor (la empresa) o emisor
            $table->foreignId('cuenta_id')->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costo');
            $table->string('glosa', 200)->nullable();
            $table->string('estado', 15)->default('pendiente');     // pendiente, contabilizada, anulada
            $table->string('estado_pago', 10)->default('pendiente'); // pendiente, pagada
            $table->string('origen', 10)->default('manual');
            $table->foreignId('creado_por')->constrained('users');
            $table->foreignId('aprobado_por')->nullable()->constrained('users');
            $table->timestamp('aprobado_at')->nullable();
            $table->foreignId('asiento_id')->nullable()->constrained('asientos');
            $table->timestamps();
            $table->unique(['empresa_id', 'tercero_id', 'numero']);
            $table->index(['empresa_id', 'fecha']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE boletas_honorarios
                ADD CONSTRAINT boletas_estado CHECK (estado IN ('pendiente', 'contabilizada', 'anulada')),
                ADD CONSTRAINT boletas_pago CHECK (estado_pago IN ('pendiente', 'pagada')),
                ADD CONSTRAINT boletas_retiene CHECK (retiene IN ('receptor', 'emisor')),
                ADD CONSTRAINT boletas_origen CHECK (origen IN ('manual', 'planilla')),
                ADD CONSTRAINT boletas_montos CHECK (monto_bruto > 0 AND retencion >= 0 AND liquido = monto_bruto - retencion);
        SQL);
        Rls::habilitar('boletas_honorarios');

        Schema::create('obligaciones_fiscales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('tipo', 15);                             // f29, cotizaciones, f22, patente, contribuciones, otro
            $table->char('periodo', 7);                             // AAAA-MM
            $table->string('descripcion', 200)->nullable();
            $table->bigInteger('monto');
            $table->date('vencimiento');
            $table->string('estado', 10)->default('pendiente');     // pendiente, pagado
            $table->date('pagado_el')->nullable();
            $table->jsonb('detalle')->nullable();
            $table->foreignId('creado_por')->constrained('users');
            $table->timestamps();
            $table->index(['empresa_id', 'vencimiento']);
        });
        DB::unprepared(<<<'SQL'
            ALTER TABLE obligaciones_fiscales
                ADD CONSTRAINT fiscales_tipo CHECK (tipo IN ('f29', 'cotizaciones', 'f22', 'patente', 'contribuciones', 'otro')),
                ADD CONSTRAINT fiscales_estado CHECK (estado IN ('pendiente', 'pagado')),
                ADD CONSTRAINT fiscales_periodo CHECK (periodo ~ '^\d{4}-(0[1-9]|1[0-2])$'),
                ADD CONSTRAINT fiscales_monto CHECK (monto >= 0);
            CREATE UNIQUE INDEX fiscales_unico_mensual ON obligaciones_fiscales (empresa_id, tipo, periodo) WHERE tipo IN ('f29', 'cotizaciones');
        SQL);
        Rls::habilitar('obligaciones_fiscales');
    }

    public function down(): void
    {
        Schema::dropIfExists('obligaciones_fiscales');
        Schema::dropIfExists('boletas_honorarios');
        Schema::dropIfExists('obligacion_cuotas');
        Schema::dropIfExists('obligaciones');
    }
};
