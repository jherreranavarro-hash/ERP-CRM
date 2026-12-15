<?php

namespace App\Modules\Documentos\Models;

use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una línea del reparto de un documento: cuánto va a qué cuenta y a qué centro de costo. */
class ImputacionDocumento extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'documento_compra_imputaciones';

    protected $fillable = ['documento_compra_id', 'cuenta_id', 'centro_costo_id', 'monto', 'glosa'];

    protected function casts(): array
    {
        return ['monto' => 'integer'];
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }

    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class);
    }
}
