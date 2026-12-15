<?php

namespace App\Modules\Tesoreria\Models;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CuentaBancaria;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lote de pagos a proveedores y prestadores desde una cuenta bancaria. */
class NominaPago extends Model
{
    use Auditable, PerteneceAEmpresa;

    public const ESTADOS = ['borrador' => 'Por aprobar', 'aprobada' => 'Aprobada, por pagar', 'pagada' => 'Pagada', 'anulada' => 'Anulada'];

    protected $table = 'nominas_pago';

    protected $fillable = ['numero', 'cuenta_bancaria_id', 'fecha_pago', 'glosa', 'total', 'creado_por', 'estado'];

    protected function casts(): array
    {
        return ['fecha_pago' => 'date:Y-m-d', 'total' => 'integer', 'numero' => 'integer', 'aprobado_at' => 'datetime', 'pagada_at' => 'datetime'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(NominaPagoItem::class);
    }

    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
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
