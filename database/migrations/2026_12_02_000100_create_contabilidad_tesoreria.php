<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contabilidad base. Cada empresa (RUT) tiene unidades de negocio, y cada centro
 * de costo pertenece a una sola unidad. Plan de cuentas, asientos de partida
 * doble (la base de datos exige que cuadren y los hace inmutables: se corrigen
 * con un reverso) y cuentas bancarias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuentas_contables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('codigo', 20);
            $table->string('nombre', 100);
            $table->string('tipo', 12);                       // activo, pasivo, patrimonio, ingreso, gasto
            $table->string('clave', 30)->nullable();          // uso en asientos automáticos (banco, proveedores, IVA crédito...)
            $table->boolean('exige_centro_costo')->default(false);   // gastos: toda línea lleva centro de costo
            $table->boolean('activa')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'codigo']);
        });

        Schema::create('unidades_negocio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('codigo', 10);                     // prefijo de sus centros de costo (SRV, SAL, PYS, PHG)
            $table->string('nombre', 100);
            $table->boolean('activa')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'id']);             // destino de la FK compuesta de centros_costo
        });

        Schema::create('centros_costo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedBigInteger('unidad_negocio_id');
            $table->string('codigo', 20);
            $table->string('nombre', 100);
            $table->string('responsable', 100)->nullable();
            // La unidad debe ser de la misma empresa que el centro.
            $table->foreign(['empresa_id', 'unidad_negocio_id'])->references(['empresa_id', 'id'])->on('unidades_negocio');
            $table->boolean('activo')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'codigo']);
        });

        Schema::create('asientos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->unsignedInteger('numero');
            $table->date('fecha');
            $table->string('glosa', 200);
            $table->string('tipo', 12);                       // manual, automatico, reverso
            $table->string('origen_tipo', 40)->nullable();
            $table->unsignedBigInteger('origen_id')->nullable();
            $table->foreignId('revierte_id')->nullable()->constrained('asientos');
            $table->bigInteger('total');
            $table->foreignId('creado_por')->constrained('users');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['empresa_id', 'numero']);
            $table->index(['empresa_id', 'fecha']);
        });

        Schema::create('asiento_lineas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->foreignId('asiento_id')->constrained('asientos');
            $table->foreignId('cuenta_id')->constrained('cuentas_contables');
            $table->foreignId('centro_costo_id')->nullable()->constrained('centros_costo');
            $table->bigInteger('debe')->default(0);
            $table->bigInteger('haber')->default(0);
            $table->string('glosa', 200)->nullable();
            $table->index(['empresa_id', 'cuenta_id']);
        });

        Schema::create('cuentas_bancarias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas');
            $table->string('banco', 60);
            $table->string('numero', 30);
            $table->string('nombre', 100);
            $table->foreignId('cuenta_contable_id')->constrained('cuentas_contables');
            $table->boolean('activa')->default(true);
            $table->timestamps();
            $table->unique(['empresa_id', 'banco', 'numero']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION solo_insercion() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION '% es de solo inserción', TG_TABLE_NAME;
            END $$;

            ALTER TABLE cuentas_contables
                ADD CONSTRAINT cc_tipo CHECK (tipo IN ('activo', 'pasivo', 'patrimonio', 'ingreso', 'gasto'));
            CREATE UNIQUE INDEX cuentas_contables_clave ON cuentas_contables (empresa_id, clave) WHERE clave IS NOT NULL;

            ALTER TABLE asientos
                ADD CONSTRAINT asientos_tipo CHECK (tipo IN ('manual', 'automatico', 'reverso')),
                ADD CONSTRAINT asientos_total CHECK (total > 0),
                ADD CONSTRAINT asientos_reverso CHECK ((tipo = 'reverso') = (revierte_id IS NOT NULL));
            -- Un documento genera un solo asiento automático, y un asiento se revierte una vez.
            CREATE UNIQUE INDEX asientos_origen ON asientos (empresa_id, origen_tipo, origen_id) WHERE tipo = 'automatico';
            CREATE UNIQUE INDEX asientos_revierte ON asientos (revierte_id) WHERE revierte_id IS NOT NULL;

            ALTER TABLE asiento_lineas
                ADD CONSTRAINT asiento_lineas_monto CHECK (debe >= 0 AND haber >= 0 AND (debe > 0) <> (haber > 0));

            -- Partida doble: al cerrar la transacción cada asiento cuadra, tiene dos líneas o más y su total coincide.
            CREATE OR REPLACE FUNCTION asiento_cuadra() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                a_id bigint;
                d bigint; h bigint; n int; t bigint;
            BEGIN
                IF TG_TABLE_NAME = 'asientos' THEN a_id := NEW.id; ELSE a_id := NEW.asiento_id; END IF;
                SELECT COALESCE(sum(debe), 0), COALESCE(sum(haber), 0), count(*) INTO d, h, n FROM asiento_lineas WHERE asiento_id = a_id;
                SELECT total INTO t FROM asientos WHERE id = a_id;
                IF n < 2 OR d <> h OR d <> t THEN
                    RAISE EXCEPTION 'El asiento % no cuadra (debe %, haber %, total %, % líneas)', a_id, d, h, t, n;
                END IF;
                RETURN NULL;
            END $$;
            CREATE CONSTRAINT TRIGGER asientos_cuadran AFTER INSERT ON asientos
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION asiento_cuadra();
            CREATE CONSTRAINT TRIGGER asiento_lineas_cuadran AFTER INSERT ON asiento_lineas
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION asiento_cuadra();

            -- Lo contabilizado no se edita ni se borra: se revierte con otro asiento.
            CREATE TRIGGER asientos_inmutables BEFORE UPDATE OR DELETE ON asientos FOR EACH ROW EXECUTE FUNCTION solo_insercion();
            CREATE TRIGGER asiento_lineas_inmutables BEFORE UPDATE OR DELETE ON asiento_lineas FOR EACH ROW EXECUTE FUNCTION solo_insercion();

        SQL);

        foreach (['unidades_negocio', 'cuentas_contables', 'centros_costo', 'asientos', 'asiento_lineas', 'cuentas_bancarias'] as $t) {
            Rls::habilitar($t);
        }
    }

    public function down(): void
    {
        foreach (['cuentas_bancarias', 'asiento_lineas', 'asientos', 'centros_costo', 'cuentas_contables', 'unidades_negocio'] as $t) {
            Schema::dropIfExists($t);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS asiento_cuadra(); DROP FUNCTION IF EXISTS solo_insercion();');
    }
};
