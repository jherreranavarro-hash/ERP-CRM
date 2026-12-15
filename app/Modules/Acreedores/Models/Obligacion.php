<?php

namespace App\Modules\Acreedores\Models;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Préstamo bancario o leasing, con su tabla de cuotas (sistema francés, cuota fija). */
class Obligacion extends Model
{
    use Auditable, PerteneceAEmpresa;

    public const TIPOS = ['prestamo' => 'Préstamo', 'leasing' => 'Leasing'];

    public const ESTADOS = ['borrador' => 'Por aprobar', 'vigente' => 'Vigente', 'pagada' => 'Pagada', 'anulada' => 'Anulada'];

    protected $table = 'obligaciones';

    protected $fillable = ['tercero_id', 'tipo', 'numero_contrato', 'descripcion', 'monto_capital', 'tasa_mensual', 'cuotas', 'fecha_desembolso', 'primera_cuota', 'cuota_fija', 'afecta_iva', 'centro_costo_id', 'creado_por', 'estado'];

    protected function casts(): array
    {
        return ['fecha_desembolso' => 'date:Y-m-d', 'primera_cuota' => 'date:Y-m-d', 'monto_capital' => 'integer', 'cuota_fija' => 'integer', 'cuotas' => 'integer',
            'tasa_mensual' => 'float', 'afecta_iva' => 'boolean', 'aprobado_at' => 'datetime'];
    }

    public function tercero(): BelongsTo
    {
        return $this->belongsTo(Tercero::class)->withTrashed();
    }

    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class);
    }

    public function tablaCuotas(): HasMany
    {
        return $this->hasMany(ObligacionCuota::class)->orderBy('numero');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }
}
