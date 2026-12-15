<?php

namespace App\Modules\Acreedores\Models;

use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;

/** Impuesto o cotización por período: F29, cotizaciones previsionales, F22, patente, contribuciones. */
class ObligacionFiscal extends Model
{
    use Auditable, PerteneceAEmpresa;

    public const TIPOS = [
        'f29' => 'F29 (IVA, retenciones y PPM)',
        'cotizaciones' => 'Cotizaciones previsionales',
        'f22' => 'F22 (renta anual)',
        'patente' => 'Patente municipal',
        'contribuciones' => 'Contribuciones',
        'otro' => 'Otro',
    ];

    protected $table = 'obligaciones_fiscales';

    protected $fillable = ['tipo', 'periodo', 'descripcion', 'monto', 'vencimiento', 'detalle', 'creado_por'];

    protected function casts(): array
    {
        return ['vencimiento' => 'date:Y-m-d', 'pagado_el' => 'date:Y-m-d', 'monto' => 'integer', 'detalle' => 'array'];
    }
}
