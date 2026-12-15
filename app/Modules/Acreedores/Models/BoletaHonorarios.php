<?php

namespace App\Modules\Acreedores\Models;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditable;
use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Boleta de honorarios recibida: la empresa retiene el impuesto y paga el líquido. */
class BoletaHonorarios extends Model
{
    use Auditable, PerteneceAEmpresa;

    public const ESTADOS = ['pendiente' => 'Por aprobar', 'contabilizada' => 'Contabilizada', 'anulada' => 'Anulada'];

    protected $table = 'boletas_honorarios';

    protected $fillable = ['tercero_id', 'numero', 'fecha', 'monto_bruto', 'tasa_retencion', 'retencion', 'liquido', 'retiene', 'cuenta_id', 'centro_costo_id', 'glosa', 'origen', 'creado_por'];

    protected function casts(): array
    {
        return ['fecha' => 'date:Y-m-d', 'numero' => 'integer', 'monto_bruto' => 'integer', 'retencion' => 'integer', 'liquido' => 'integer', 'tasa_retencion' => 'float', 'aprobado_at' => 'datetime'];
    }

    public function tercero(): BelongsTo
    {
        return $this->belongsTo(Tercero::class)->withTrashed();
    }

    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(CuentaContable::class, 'cuenta_id');
    }

    public function centroCosto(): BelongsTo
    {
        return $this->belongsTo(CentroCosto::class);
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }
}
