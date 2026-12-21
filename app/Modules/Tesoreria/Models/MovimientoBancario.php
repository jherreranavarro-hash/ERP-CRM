<?php

namespace App\Modules\Tesoreria\Models;

use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\AsientoLinea;
use App\Modules\Finanzas\Models\CuentaBancaria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea de la cartola del banco: abono positivo, cargo negativo. */
class MovimientoBancario extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'movimientos_bancarios';

    protected $fillable = ['cuenta_bancaria_id', 'fecha', 'descripcion', 'referencia', 'monto', 'saldo', 'huella'];

    protected function casts(): array
    {
        return ['fecha' => 'date:Y-m-d', 'monto' => 'integer', 'saldo' => 'integer', 'conciliado_at' => 'datetime'];
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    public function linea(): BelongsTo
    {
        return $this->belongsTo(AsientoLinea::class, 'asiento_linea_id');
    }
}
