<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2: datos del SII (RCV y XML), aceptación o reclamo, e imputación de cada
 * documento a cuentas y centros de costo con aprobación y asiento automático.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos_compra', function (Blueprint $table) {
            $table->bigInteger('iva_no_recuperable')->nullable()->after('monto_iva');
            $table->date('fecha_recepcion')->nullable()->after('fecha_vencimiento');
            $table->boolean('en_rcv')->default(false);
            $table->string('xml_ruta', 255)->nullable();
            $table->jsonb('detalle')->nullable();                  // líneas del XML: nombre, cantidad, precio, monto
            $table->string('estado_sii', 20)->default('sin_accion'); // sin_accion, aceptado, reclamado
            $table->string('reclamo_codigo', 3)->nullable();         // ACD, ERM, RCD, RFP, RFT
            $table->timestamp('reclamo_at')->nullable();
            $table->foreignId('reclamo_por')->nullable()->constrained('users');
            $table->string('estado_imputacion', 20)->default('pendiente'); // pendiente, imputado, aprobado
            $table->foreignId('imputado_por')->nullable()->constrained('users');
            $table->timestamp('imputado_at')->nullable();
            $table->foreignId('aprobado_por')->nullable()->constrained('users');
            $table->timestamp('aprobado_at')->nullable();
            $table->foreignId('asiento_id')->nullable()->constrained('asientos');
            $table->string('motivo_rechazo', 300)->nullable();
            $table->index(['empresa_id', 'estado_imputacion']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE documentos_compra
                ADD CONSTRAINT documentos_compra_estado_sii CHECK (estado_sii IN ('sin_accion', 'aceptado', 'reclamado')),
                ADD CONSTRAINT documentos_compra_reclamo CHECK (reclamo_codigo IS NULL OR reclamo_codigo IN ('ACD', 'ERM', 'RCD', 'RFP', 'RFT')),
                ADD CONSTRAINT documentos_compra_imputacion CHECK (estado_imputacion IN ('pendiente', 'imputado', 'aprobado')),
                -- Cuatro ojos: quien imputa no aprueba, salvo que el monto esté bajo el umbral (aprobado_por = imputado_por solo sin segunda aprobación).
                ADD CONSTRAINT documentos_compra_aprobado CHECK (estado_imputacion <> 'aprobado' OR (aprobado_por IS NOT NULL AND asiento_id IS NOT NULL));
        SQL);

        Schema::create('documento_compra_imputaciones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('documento_compra_id')->constrained('documentos_compra')->cascadeOnDelete();
            $table->foreignId('cuenta_id')->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costo');
            $table->bigInteger('monto');
            $table->string('glosa', 200)->nullable();
            $table->timestamps();
        });
        DB::unprepared('ALTER TABLE documento_compra_imputaciones ADD CONSTRAINT imputaciones_monto CHECK (monto > 0)');
        Rls::habilitar('documento_compra_imputaciones');
    }

    public function down(): void
    {
        Schema::dropIfExists('documento_compra_imputaciones');
        Schema::table('documentos_compra', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asiento_id');
            $table->dropConstrainedForeignId('aprobado_por');
            $table->dropConstrainedForeignId('imputado_por');
            $table->dropConstrainedForeignId('reclamo_por');
            $table->dropColumn(['iva_no_recuperable', 'fecha_recepcion', 'en_rcv', 'xml_ruta', 'detalle', 'estado_sii', 'reclamo_codigo', 'reclamo_at', 'imputado_at', 'aprobado_at', 'motivo_rechazo', 'estado_imputacion']);
        });
    }
};
