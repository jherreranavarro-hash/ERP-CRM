<?php

namespace App\Modules\Reportes\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Presupuesto anual de una cuenta en un centro de costo: doce montos, enero a diciembre. */
class Presupuesto extends Model
{
    use Auditable, PerteneceAEmpresa;

    protected $fillable = ['anio', 'cuenta_id', 'centro_costo_id', 'montos', 'editado_por'];

    protected function casts(): array
    {
        return ['anio' => 'integer', 'montos' => 'array'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }

    public function centro(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class, 'centro_costo_id');
    }

    /** Suma de los meses 1..$hasta. */
    public function acumulado(int $hasta = 12): int
    {
        return (int) array_sum(array_slice(array_map('intval', $this->montos), 0, $hasta));
    }
}
