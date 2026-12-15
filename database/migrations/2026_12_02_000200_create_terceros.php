<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Terceros: todo RUT al que la empresa le debe. Un mismo RUT puede ser proveedor
 * (emite facturas), acreedor financiero (préstamos, leasing), prestador a
 * honorarios u organismo público (impuestos, cotizaciones). Cada tercero puede
 * traer una imputación por defecto que se sugiere al llegar sus documentos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terceros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('rut', 12);
            $table->string('razon_social', 150);
            $table->string('tipo', 20)->default('proveedor');   // proveedor, acreedor, honorarios, organismo
            $table->string('giro', 150)->nullable();
            $table->string('direccion', 150)->nullable();
            $table->string('comuna', 80)->nullable();
            $table->string('email', 120)->nullable();
            $table->string('telefono', 30)->nullable();
            $table->string('contacto', 100)->nullable();
            $table->unsignedSmallInteger('plazo_pago_dias')->default(30);
            $table->foreignId('cuenta_gasto_id')->nullable()->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costo');
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['empresa_id', 'rut']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE terceros
                ADD CONSTRAINT terceros_tipo CHECK (tipo IN ('proveedor', 'acreedor', 'honorarios', 'organismo'));
        SQL);
        Rls::habilitar('terceros');
    }

    public function down(): void
    {
        Schema::dropIfExists('terceros');
    }
};
