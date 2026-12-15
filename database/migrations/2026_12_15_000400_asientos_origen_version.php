<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un origen (documento, cuota, boleta) puede volver a contabilizarse después de
 * revertir su asiento: cada nueva contabilización lleva la versión siguiente.
 * Sigue sin poder tener dos asientos vigentes a la vez (lo controla Contabilidad).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE asientos ADD COLUMN origen_version smallint NOT NULL DEFAULT 1;
            DROP INDEX asientos_origen;
            CREATE UNIQUE INDEX asientos_origen ON asientos (empresa_id, origen_tipo, origen_id, origen_version) WHERE tipo = 'automatico';
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX asientos_origen;
            CREATE UNIQUE INDEX asientos_origen ON asientos (empresa_id, origen_tipo, origen_id) WHERE tipo = 'automatico';
            ALTER TABLE asientos DROP COLUMN origen_version;
        SQL);
    }
};
