<?php

namespace App\Modules\Finanzas\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Línea de negocio con resultado propio dentro de una empresa (RUT). */
class UnidadNegocio extends Model
{
    use Auditable, PerteneceAEmpresa;

    protected $table = 'unidades_negocio';

    protected $fillable = ['codigo', 'nombre', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function centros(): HasMany
    {
        return $this->hasMany(CentroCosto::class);
    }
}
