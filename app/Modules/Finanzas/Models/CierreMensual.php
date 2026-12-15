<?php

namespace App\Modules\Finanzas\Models;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Estado del cierre de un mes contable de la empresa. */
class CierreMensual extends Model
{
    use Auditable, PerteneceAEmpresa;

    protected $table = 'cierres_mensuales';

    protected $fillable = ['periodo', 'estado'];

    protected function casts(): array
    {
        return ['verificaciones' => 'array', 'centralizacion' => 'array', 'centralizado_at' => 'datetime', 'cerrado_at' => 'datetime', 'reabierto_at' => 'datetime'];
    }

    public function centralizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'centralizado_por');
    }

    public function cerrador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function reabridor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reabierto_por');
    }
}
