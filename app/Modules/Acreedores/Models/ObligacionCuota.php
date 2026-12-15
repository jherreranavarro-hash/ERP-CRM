<?php

namespace App\Modules\Acreedores\Models;

use App\Modules\Core\Tenancy\PerteneceAEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ObligacionCuota extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'obligacion_cuotas';

    protected $fillable = ['obligacion_id', 'numero', 'vencimiento', 'capital', 'interes', 'iva', 'total', 'saldo'];

    protected function casts(): array
    {
        return ['vencimiento' => 'date:Y-m-d', 'pagada_el' => 'date:Y-m-d', 'numero' => 'integer', 'capital' => 'integer', 'interes' => 'integer', 'iva' => 'integer', 'total' => 'integer', 'saldo' => 'integer'];
    }

    public function obligacion(): BelongsTo
    {
        return $this->belongsTo(Obligacion::class);
    }
}
