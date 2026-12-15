<?php

namespace App\Modules\Finanzas\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Destino del gasto dentro de una unidad de negocio. */
class CentroCosto extends Model
{
    use Auditable, PerteneceAEmpresa;

    protected $table = 'centros_costo';

    protected $fillable = ['unidad_negocio_id', 'codigo', 'nombre', 'responsable', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function unidad(): BelongsTo
    {
        return $this->belongsTo(UnidadNegocio::class, 'unidad_negocio_id');
    }
}
