<?php

namespace App\Modules\Finanzas\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** RUT al que la empresa le debe: proveedor, acreedor, prestador a honorarios u organismo. */
class Tercero extends Model
{
    use Auditable, PerteneceAEmpresa, SoftDeletes;

    public const TIPOS = [
        'proveedor' => 'Proveedor',
        'acreedor' => 'Acreedor financiero',
        'honorarios' => 'Honorarios',
        'organismo' => 'Organismo público',
    ];

    protected $table = 'terceros';

    protected $fillable = ['rut', 'razon_social', 'tipo', 'giro', 'direccion', 'comuna', 'email', 'telefono', 'contacto', 'plazo_pago_dias', 'cuenta_gasto_id', 'centro_costo_id', 'activo'];

    protected function casts(): array
    {
        return ['activo' => 'boolean', 'plazo_pago_dias' => 'integer'];
    }

    public function cuentaGasto(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_gasto_id');
    }

    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class);
    }
}
