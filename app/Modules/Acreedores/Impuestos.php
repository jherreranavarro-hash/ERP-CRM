<?php

namespace App\Modules\Acreedores;

use App\Models\User;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Acreedores\Models\ObligacionFiscal;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Documentos\LibroCompras;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Impuestos y cotizaciones por período. La propuesta de F29 toma el IVA crédito
 * del libro de compras y la retención de las boletas de honorarios contabilizadas;
 * el débito y la base del PPM se ingresan (las ventas no se llevan en este ERP).
 * La centralización contable del IVA se hace en el cierre mensual (fase 5).
 */
class Impuestos
{
    public function __construct(private Parametros $parametros, private LibroCompras $libro, private Auditoria $auditoria) {}

    public function vencimientoSugerido(string $tipo, string $periodo): string
    {
        $dia = match ($tipo) {
            'f29' => (int) $this->parametros->valor('tributario.dia_vencimiento_f29'),
            'cotizaciones' => (int) $this->parametros->valor('tributario.dia_vencimiento_cotizaciones'),
            default => 30,
        };
        $siguiente = CarbonImmutable::parse("{$periodo}-01")->addMonthNoOverflow();

        return $siguiente->setDay(min($dia, $siguiente->daysInMonth))->toDateString();
    }

    /** @return array{iva_credito:int, iva_debito:int, remanente_anterior:int, retencion_honorarios:int, base_ppm:int, tasa_ppm:float, ppm:int, iva_a_pagar:int, remanente_siguiente:int, total:int, documentos:int, boletas:int, iva_estimado:int} */
    public function propuestaF29(string $periodo, int $ivaDebito = 0, int $basePpm = 0, int $remanenteAnterior = 0): array
    {
        $libro = $this->libro->filas($periodo);
        $credito = (int) $libro->sum('iva');
        $boletas = BoletaHonorarios::where('estado', 'contabilizada')->whereRaw("to_char(fecha, 'YYYY-MM') = ?", [$periodo]);
        $retencion = (int) (clone $boletas)->sum('retencion');
        $tasaPpm = (float) $this->parametros->valor('tributario.ppm_pct');
        $ppm = (int) round($basePpm * $tasaPpm / 100, 0, PHP_ROUND_HALF_UP);
        $neto = $ivaDebito - $credito - $remanenteAnterior;
        $ivaPagar = max($neto, 0);

        return [
            'iva_debito' => $ivaDebito, 'iva_credito' => $credito, 'remanente_anterior' => $remanenteAnterior,
            'iva_a_pagar' => $ivaPagar, 'remanente_siguiente' => max(-$neto, 0),
            'retencion_honorarios' => $retencion, 'base_ppm' => $basePpm, 'tasa_ppm' => $tasaPpm, 'ppm' => $ppm,
            'total' => $ivaPagar + $retencion + $ppm,
            'documentos' => $libro->count(), 'boletas' => (clone $boletas)->count(), 'iva_estimado' => $libro->where('estimado', true)->count(),
        ];
    }

    /** Crea o actualiza el F29 del período con la propuesta (mientras no esté pagado). */
    public function guardarF29(string $periodo, int $ivaDebito, int $basePpm, int $remanenteAnterior, User $user): ObligacionFiscal
    {
        return DB::transaction(function () use ($periodo, $ivaDebito, $basePpm, $remanenteAnterior, $user) {
            $p = $this->propuestaF29($periodo, $ivaDebito, $basePpm, $remanenteAnterior);
            $f = ObligacionFiscal::where(['tipo' => 'f29', 'periodo' => $periodo])->lockForUpdate()->first();
            if ($f?->estado === 'pagado') {
                throw ValidationException::withMessages(['periodo' => "El F29 de {$periodo} ya está pagado."]);
            }
            $datos = ['monto' => $p['total'], 'detalle' => $p, 'descripcion' => 'Propuesta calculada desde el libro de compras y las boletas de honorarios'];
            if ($f) {
                $f->update($datos);
            } else {
                $f = ObligacionFiscal::create($datos + ['tipo' => 'f29', 'periodo' => $periodo, 'vencimiento' => $this->vencimientoSugerido('f29', $periodo), 'creado_por' => $user->id]);
            }
            $this->auditoria->registrar('impuestos.f29', $f, null, ['periodo' => $periodo, 'total' => $p['total']]);

            return $f;
        });
    }

    public function pagar(ObligacionFiscal $f, string $fecha, User $user): ObligacionFiscal
    {
        if ($f->estado === 'pagado') {
            throw ValidationException::withMessages(['obligacion' => 'Ya está pagado.']);
        }
        $f->forceFill(['estado' => 'pagado', 'pagado_el' => $fecha])->save();
        $this->auditoria->registrar('impuestos.pagar', $f, null, ['fecha' => $fecha, 'por' => $user->id]);

        return $f;
    }
}
