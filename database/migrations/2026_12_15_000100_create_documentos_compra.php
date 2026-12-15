<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de compras: cada documento tributario recibido (factura, factura
 * exenta, nota de crédito o débito, guía) con su estado de pago y la imputación
 * sugerida (categoría, cuenta de gasto y centro de costo). Llega desde la
 * planilla histórica de pagos y, más adelante, desde el RCV y los XML del SII.
 * Un documento se identifica por emisor, tipo y folio dentro de la empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos_compra', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('tercero_id')->constrained('terceros');
            $table->unsignedSmallInteger('tipo_dte');            // 33, 34, 46, 52, 56, 61
            $table->unsignedBigInteger('folio');
            $table->date('fecha_emision')->nullable();
            $table->date('fecha_vencimiento')->nullable();
            $table->bigInteger('monto_neto')->nullable();
            $table->bigInteger('monto_exento')->nullable();
            $table->bigInteger('monto_iva')->nullable();
            $table->bigInteger('monto_total');                     // siempre positivo; la nota de crédito resta por su tipo
            $table->string('estado_pago', 20)->default('pendiente');
            $table->string('medio_pago', 20)->nullable();
            $table->unsignedInteger('nomina')->nullable();          // número de nómina de pago
            $table->string('categoria', 60)->nullable();
            $table->string('tipo_servicio', 40)->nullable();
            $table->foreignId('cuenta_gasto_id')->nullable()->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costo');
            $table->string('observacion', 500)->nullable();
            $table->string('origen', 20)->default('manual');        // planilla, rcv, xml, manual
            $table->timestamps();
            $table->unique(['empresa_id', 'tercero_id', 'tipo_dte', 'folio']);
            $table->index(['empresa_id', 'estado_pago']);
            $table->index(['empresa_id', 'fecha_emision']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE documentos_compra
                ADD CONSTRAINT documentos_compra_estado CHECK (estado_pago IN ('pendiente', 'en_nomina', 'pagado', 'neteado', 'nulo', 'revisar')),
                ADD CONSTRAINT documentos_compra_tipo CHECK (tipo_dte IN (33, 34, 46, 52, 56, 61)),
                ADD CONSTRAINT documentos_compra_monto CHECK (monto_total >= 0),
                ADD CONSTRAINT documentos_compra_origen CHECK (origen IN ('planilla', 'rcv', 'xml', 'manual'));
        SQL);
        Rls::habilitar('documentos_compra');
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos_compra');
    }
};
