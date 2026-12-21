<?php

namespace App\Modules\Tesoreria\Models;

use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NominaPagoItem extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'nomina_pago_items';

    protected $fillable = ['nomina_pago_id', 'tercero_id', 'origen_tipo', 'origen_id', 'monto', 'activo'];

    protected function casts(): array
    {
        return ['monto' => 'integer', 'origen_id' => 'integer', 'activo' => 'boolean'];
    }

    public function tercero(): BelongsTo
    {
        return $this->belongsTo(Tercero::class)->withTrashed();
    }

    public function nomina(): BelongsTo
    {
        return $this->belongsTo(NominaPago::class, 'nomina_pago_id');
    }
}
