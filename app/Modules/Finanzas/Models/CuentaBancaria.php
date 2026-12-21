<?php

namespace App\Modules\Finanzas\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CuentaBancaria extends Model
{
    use Auditable, PerteneceAEmpresa;

    protected $table = 'cuentas_bancarias';

    public const TIPOS = ['corriente' => 'Cuenta corriente', 'vista' => 'Cuenta vista', 'ahorro' => 'Cuenta de ahorro'];

    protected $fillable = ['banco', 'numero', 'nombre', 'tipo', 'cuenta_contable_id', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function cuentaContable(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class);
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(\App\Modules\Tesoreria\Models\MovimientoBancario::class);
    }
}
