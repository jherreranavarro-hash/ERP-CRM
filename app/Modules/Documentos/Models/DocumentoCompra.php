<?php

namespace App\Modules\Documentos\Models;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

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

    public const IMPUTACION = [
        'pendiente' => 'Por imputar',
        'imputado' => 'Por aprobar',
        'aprobado' => 'Contabilizado',
    ];

    /** Respuestas al SII dentro del plazo de 8 días desde la recepción (Ley 19.983). */
    public const RECLAMOS = [
        'ACD' => 'Acepta el contenido del documento',
        'ERM' => 'Otorga recibo de mercaderías o servicios',
        'RCD' => 'Reclama el contenido del documento',
        'RFP' => 'Reclama falta parcial de mercaderías',
        'RFT' => 'Reclama falta total de mercaderías',
    ];

    public const PLAZO_RECLAMO_DIAS = 8;

    protected $fillable = ['tercero_id', 'tipo_dte', 'folio', 'fecha_emision', 'fecha_vencimiento', 'fecha_recepcion', 'monto_neto', 'monto_exento', 'monto_iva', 'iva_no_recuperable', 'monto_total',
        'estado_pago', 'medio_pago', 'nomina', 'categoria', 'tipo_servicio', 'cuenta_gasto_id', 'centro_costo_id', 'observacion', 'origen', 'en_rcv', 'xml_ruta', 'detalle'];

    protected function casts(): array
    {
        return ['fecha_emision' => 'date:Y-m-d', 'fecha_vencimiento' => 'date:Y-m-d', 'fecha_recepcion' => 'date:Y-m-d', 'tipo_dte' => 'integer', 'folio' => 'integer',
            'monto_total' => 'integer', 'monto_neto' => 'integer', 'monto_exento' => 'integer', 'monto_iva' => 'integer', 'iva_no_recuperable' => 'integer', 'nomina' => 'integer',
            'en_rcv' => 'boolean', 'detalle' => 'array', 'reclamo_at' => 'datetime', 'imputado_at' => 'datetime', 'aprobado_at' => 'datetime'];
    }

    /** ¿Los montos de IVA vienen del SII o se estiman desde el total? */
    public function montosEstimados(): bool
    {
        return $this->monto_neto === null && $this->monto_exento === null && $this->monto_iva === null;
    }

    /** IVA crédito fiscal (recuperable). Sin datos del SII, se estima 19 % incluido en facturas afectas. */
    public function ivaCredito(): int
    {
        if (! $this->montosEstimados()) {
            return (int) $this->monto_iva;
        }

        return in_array($this->tipo_dte, [33, 46, 56, 61], true) ? $this->monto_total - (int) round($this->monto_total / 1.19) : 0;
    }

    /** Lo que va a gasto (o activo): todo menos el IVA recuperable. */
    public function costo(): int
    {
        return $this->monto_total - $this->ivaCredito();
    }

    /** ¿Se puede imputar? Los nulos, reclamados y guías no generan gasto. */
    public function imputable(): bool
    {
        return $this->estado_pago !== 'nulo' && $this->estado_sii !== 'reclamado' && $this->tipo_dte !== 52 && $this->monto_total > 0;
    }

    /**
     * Recibido antes del inicio de la contabilidad en este sistema: no se imputa aquí
     * (ya está en los libros anteriores); su deuda entra con el saldo inicial y se paga igual.
     */
    public function historico(): bool
    {
        $inicio = app(Contabilidad::class)->inicio();
        $fecha = $this->fecha_recepcion ?? $this->fecha_emision;

        return $inicio !== null && $fecha !== null && $fecha->format('Y-m-d') < $inicio;
    }

    /** Solo los documentos desde el inicio de la contabilidad (todos si no hay inicio). */
    public function scopeDesdeInicio(Builder $q): Builder
    {
        $inicio = app(Contabilidad::class)->inicio();

        return $inicio ? $q->whereRaw('coalesce(fecha_recepcion, fecha_emision) >= ?', [$inicio]) : $q;
    }

    /** Solo los anteriores al inicio (ninguno si no hay inicio). */
    public function scopeHistoricos(Builder $q): Builder
    {
        $inicio = app(Contabilidad::class)->inicio();

        return $inicio ? $q->whereRaw('coalesce(fecha_recepcion, fecha_emision) < ?', [$inicio]) : $q->whereRaw('false');
    }

    public function plazoReclamo(): ?string
    {
        return $this->fecha_recepcion?->copy()->addDays(self::PLAZO_RECLAMO_DIAS)->format('Y-m-d');
    }

    public function imputaciones(): HasMany
    {
        return $this->hasMany(ImputacionDocumento::class, 'documento_compra_id');
    }

    public function imputador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imputado_por');
    }

    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    public function asiento(): BelongsTo
    {
        return $this->belongsTo(Asiento::class);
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
