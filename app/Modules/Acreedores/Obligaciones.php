<?php

namespace App\Modules\Acreedores;

use App\Models\User;
use App\Modules\Acreedores\Models\Obligacion;
use App\Modules\Acreedores\Models\ObligacionCuota;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Préstamos y leasing. La tabla de cuotas sale del sistema francés (cuota fija);
 * el alta la aprueba otra persona y genera el asiento del desembolso, y cada cuota
 * pagada genera el suyo (capital, interés al centro de costo e IVA del leasing).
 */
class Obligaciones
{
    public const ORIGEN = 'obligacion';

    public const ORIGEN_CUOTA = 'obligacion_cuota';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria) {}

    /**
     * Tabla de amortización con cuota fija. La última cuota ajusta el redondeo.
     *
     * @return list<array{numero:int, vencimiento:string, capital:int, interes:int, iva:int, total:int, saldo:int}>
     */
    public function tabla(int $capital, float $tasaMensualPct, int $cuotas, string $primera, bool $afectaIva): array
    {
        $i = $tasaMensualPct / 100;
        $cuota = $i > 0 ? (int) round($capital * $i / (1 - (1 + $i) ** -$cuotas)) : (int) round($capital / $cuotas);
        $tasaIva = (float) $this->parametros->valor('tributario.tasa_iva') / 100;
        $saldo = $capital;
        $inicio = CarbonImmutable::parse($primera);
        $filas = [];
        for ($n = 1; $n <= $cuotas; $n++) {
            $interes = (int) round($saldo * $i);
            $amortiza = $n === $cuotas ? $saldo : min($saldo, $cuota - $interes);
            $saldo -= $amortiza;
            $iva = $afectaIva ? (int) round(($amortiza + $interes) * $tasaIva) : 0;
            $filas[] = [
                'numero' => $n,
                'vencimiento' => $inicio->addMonthsNoOverflow($n - 1)->toDateString(),
                'capital' => $amortiza, 'interes' => $interes, 'iva' => $iva, 'total' => $amortiza + $interes + $iva, 'saldo' => $saldo,
            ];
        }

        return $filas;
    }

    public function crear(array $datos, User $user): Obligacion
    {
        return DB::transaction(function () use ($datos, $user) {
            $tabla = $this->tabla((int) $datos['monto_capital'], (float) $datos['tasa_mensual'], (int) $datos['cuotas'], $datos['primera_cuota'], $datos['tipo'] === 'leasing');
            $o = Obligacion::create($datos + [
                'afecta_iva' => $datos['tipo'] === 'leasing',
                'estado' => 'borrador',
                'cuota_fija' => $tabla[0]['capital'] + $tabla[0]['interes'],
                'creado_por' => $user->id,
            ]);
            foreach ($tabla as $f) {
                $o->tablaCuotas()->create($f);
            }
            $this->auditoria->registrar('obligacion.crear', $o, null, ['capital' => $o->monto_capital, 'cuotas' => $o->cuotas]);

            return $o;
        });
    }

    /** Aprobación por otra persona: queda vigente y se registra el desembolso (préstamo) o el activo (leasing). */
    public function aprobar(Obligacion $o, User $user): Obligacion
    {
        return DB::transaction(function () use ($o, $user) {
            $o = Obligacion::whereKey($o->id)->with('tercero')->lockForUpdate()->firstOrFail();
            if ($o->estado !== 'borrador') {
                throw ValidationException::withMessages(['obligacion' => 'Solo se aprueba una obligación por aprobar.']);
            }
            if ($o->creado_por === $user->id) {
                throw ValidationException::withMessages(['obligacion' => 'Quien registra la obligación no puede aprobarla: debe hacerlo otra persona.']);
            }
            [$debe, $haber, $texto] = $o->tipo === 'leasing'
                ? ['activo_fijo', 'leasing_por_pagar', 'Leasing']
                : ['banco', 'prestamos_por_pagar', 'Préstamo'];
            $asiento = $this->contabilidad->registrar($o->fecha_desembolso->format('Y-m-d'), "{$texto} {$o->numero_contrato} de {$o->tercero->razon_social}", [
                ['cuenta_id' => $this->contabilidad->cuenta($debe)->id, 'debe' => $o->monto_capital],
                ['cuenta_id' => $this->contabilidad->cuenta($haber)->id, 'haber' => $o->monto_capital, 'glosa' => $o->tercero->rut],
            ], $user, 'automatico', [self::ORIGEN, $o->id]);
            $o->forceFill(['estado' => 'vigente', 'aprobado_por' => $user->id, 'aprobado_at' => now(), 'asiento_id' => $asiento->id])->save();
            $this->auditoria->registrar('obligacion.aprobar', $o, null, ['asiento' => $asiento->numero]);

            return $o;
        });
    }

    /** Solo una obligación por aprobar se anula; una vigente se cierra pagando sus cuotas. */
    public function anular(Obligacion $o, User $user): Obligacion
    {
        if ($o->estado !== 'borrador') {
            throw ValidationException::withMessages(['obligacion' => 'Solo se anula una obligación que aún no se aprueba.']);
        }
        $o->forceFill(['estado' => 'anulada'])->save();
        $this->auditoria->registrar('obligacion.anular', $o, null, ['por' => $user->id]);

        return $o;
    }

    /** Paga la siguiente cuota pendiente (en orden). */
    public function pagarCuota(ObligacionCuota $cuota, string $fecha, User $user): ObligacionCuota
    {
        return DB::transaction(function () use ($cuota, $fecha, $user) {
            $c = ObligacionCuota::whereKey($cuota->id)->lockForUpdate()->firstOrFail();
            $o = Obligacion::whereKey($c->obligacion_id)->with('tercero')->lockForUpdate()->firstOrFail();
            if ($o->estado !== 'vigente') {
                throw ValidationException::withMessages(['cuota' => 'La obligación no está vigente.']);
            }
            if ($c->estado === 'pagada') {
                throw ValidationException::withMessages(['cuota' => 'La cuota ya está pagada.']);
            }
            $anterior = ObligacionCuota::where('obligacion_id', $o->id)->where('estado', 'pendiente')->orderBy('numero')->value('numero');
            if ($anterior !== $c->numero) {
                throw ValidationException::withMessages(['cuota' => "Paga primero la cuota N° {$anterior}."]);
            }
            $pasivo = $o->tipo === 'leasing' ? 'leasing_por_pagar' : 'prestamos_por_pagar';
            $lineas = [
                ['cuenta_id' => $this->contabilidad->cuenta($pasivo)->id, 'debe' => $c->capital, 'glosa' => $o->tercero->rut],
                ['cuenta_id' => $this->contabilidad->cuenta('intereses')->id, 'debe' => $c->interes, 'centro_costo_id' => $o->centro_costo_id],
                ['cuenta_id' => $this->contabilidad->cuenta('iva_credito')->id, 'debe' => $c->iva],
                ['cuenta_id' => $this->contabilidad->cuenta('banco')->id, 'haber' => $c->total],
            ];
            $asiento = $this->contabilidad->registrar($fecha, "Cuota {$c->numero}/{$o->cuotas} {$o->numero_contrato} de {$o->tercero->razon_social}", $lineas, $user, 'automatico', [self::ORIGEN_CUOTA, $c->id]);
            $c->forceFill(['estado' => 'pagada', 'pagada_el' => $fecha, 'asiento_id' => $asiento->id])->save();
            if (! ObligacionCuota::where('obligacion_id', $o->id)->where('estado', 'pendiente')->exists()) {
                $o->forceFill(['estado' => 'pagada'])->save();
            }
            $this->auditoria->registrar('obligacion.pagar_cuota', $o, null, ['cuota' => $c->numero, 'total' => $c->total, 'asiento' => $asiento->numero]);

            return $c;
        });
    }

    /** Reversa el pago de la última cuota pagada (por un error de registro). */
    public function reversarCuota(ObligacionCuota $cuota, User $user, string $motivo): ObligacionCuota
    {
        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo.']);
        }

        return DB::transaction(function () use ($cuota, $user, $motivo) {
            $c = ObligacionCuota::whereKey($cuota->id)->lockForUpdate()->firstOrFail();
            $ultima = ObligacionCuota::where('obligacion_id', $c->obligacion_id)->where('estado', 'pagada')->max('numero');
            if ($c->estado !== 'pagada' || $ultima !== $c->numero) {
                throw ValidationException::withMessages(['cuota' => 'Solo se reversa la última cuota pagada.']);
            }
            $this->contabilidad->revertir(Asiento::findOrFail($c->asiento_id), $user, $motivo);
            $c->forceFill(['estado' => 'pendiente', 'pagada_el' => null, 'asiento_id' => null])->save();
            Obligacion::whereKey($c->obligacion_id)->where('estado', 'pagada')->update(['estado' => 'vigente']);

            return $c;
        });
    }
}
