<?php

namespace App\Modules\Documentos\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Documento tributario recibido de un proveedor, con su estado de pago e imputación. */
class DocumentoCompra extends Model
{
    use Auditable, PerteneceAEmpresa;

    public const TIPOS = [
        33 => 'Factura',
        34 => 'Factura exenta',
        46 => 'Factura de compra',
        52 => 'Guía de despacho',
        56 => 'Nota de débito',
        61 => 'Nota de crédito',
    ];

    public const ESTADOS = [
        'pendiente' => 'Pendiente',
        'en_nomina' => 'En nómina de pago',
        'pagado' => 'Pagado',
        'neteado' => 'Neteado',
        'nulo' => 'Nulo',
        'revisar' => 'Por revisar',
    ];

    public const MEDIOS = [
        'transferencia' => 'Transferencia',
        'cargo_automatico' => 'Cargo automático',
        'tarjeta' => 'Tarjeta',
        'compensacion' => 'Compensación',
    ];

    protected $table = 'documentos_compra';

    protected $fillable = ['tercero_id', 'tipo_dte', 'folio', 'fecha_emision', 'fecha_vencimiento', 'monto_neto', 'monto_exento', 'monto_iva', 'monto_total',
        'estado_pago', 'medio_pago', 'nomina', 'categoria', 'tipo_servicio', 'cuenta_gasto_id', 'centro_costo_id', 'observacion', 'origen'];

    protected function casts(): array
    {
        return ['fecha_emision' => 'date:Y-m-d', 'fecha_vencimiento' => 'date:Y-m-d', 'tipo_dte' => 'integer', 'folio' => 'integer', 'monto_total' => 'integer', 'nomina' => 'integer'];
    }

    /** La nota de crédito resta de lo adeudado al proveedor. */
    public function signo(): int
    {
        return $this->tipo_dte === 61 ? -1 : 1;
    }

    public function tercero(): BelongsTo
    {
        return $this->belongsTo(Tercero::class)->withTrashed();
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
