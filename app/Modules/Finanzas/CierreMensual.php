<?php

namespace App\Modules\Finanzas;

use App\Models\User;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Acreedores\Models\ObligacionCuota;
use App\Modules\Acreedores\Models\ObligacionFiscal;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CierreMensual as Cierre;
use App\Modules\Tesoreria\Models\MovimientoBancario;
use App\Modules\Tesoreria\Models\NominaPago;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cierre de un mes contable: verificaciones (lo que bloquea y lo que conviene
 * revisar), centralización de impuestos (IVA, remanente, retenciones y PPM contra
 * Impuestos por pagar) y bloqueo del período. Cuatro ojos: quien centraliza no cierra.
 */
class CierreMensual
{
    public const ORIGEN = 'cierre_mensual';

    public const ORIGEN_SALDO_INICIAL = 'saldo_inicial';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria, private Tenancy $tenancy) {}

    /** @return array{0:string, 1:string} primer y último día del período AAAA-MM */
    public static function rango(string $periodo): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodo)) {
            throw ValidationException::withMessages(['periodo' => 'Período no válido (AAAA-MM).']);
        }
        $d = CarbonImmutable::parse("{$periodo}-01");

        return [$d->toDateString(), $d->endOfMonth()->toDateString()];
    }

    public function cierre(string $periodo): Cierre
    {
        self::rango($periodo);

        return Cierre::firstOrCreate(['periodo' => $periodo], ['estado' => 'abierto']);
    }

    public function cerrado(string $periodo): bool
    {
        $cierre = $this->contabilidad->cierreHasta();

        return $cierre !== null && self::rango($periodo)[1] <= $cierre;
    }

    /**
     * Montos a centralizar del mes. Excluye la propia centralización (y sus reversos).
     *
     * @return array{iva_debito:int, iva_credito:int, remanente_anterior:int, iva_a_pagar:int, remanente_siguiente:int, retencion_honorarios:int, ppm:int, total:int}
     */
    public function centralizacion(string $periodo): array
    {
        [$desde, $hasta] = self::rango($periodo);
        $mov = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')
            ->where('l.empresa_id', $this->tenancy->id())->whereBetween('a.fecha', [$desde, $hasta])
            ->whereIn('c.clave', ['iva_credito', 'iva_debito', 'retencion_honorarios'])
            ->whereRaw("coalesce(a.origen_tipo, '') <> ?", [self::ORIGEN])
            ->groupBy('c.clave')->selectRaw('c.clave, sum(l.debe) - sum(l.haber) as neto')->pluck('neto', 'clave');
        $remanente = (int) DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')
            ->where('l.empresa_id', $this->tenancy->id())->where('a.fecha', '<', $desde)->where('l.cuenta_id', $this->contabilidad->cuenta('iva_remanente')->id)
            ->selectRaw('coalesce(sum(l.debe) - sum(l.haber), 0) as s')->value('s');
        $f29 = ObligacionFiscal::where(['tipo' => 'f29', 'periodo' => $periodo])->first();

        $credito = (int) ($mov['iva_credito'] ?? 0);
        $debito = -(int) ($mov['iva_debito'] ?? 0);
        $retencion = -(int) ($mov['retencion_honorarios'] ?? 0);
        $remanente = max($remanente, 0);
        $ppm = (int) ($f29?->detalle['ppm'] ?? 0);
        $neto = $debito - $credito - $remanente;
        $ivaPagar = max($neto, 0);

        return [
            'iva_debito' => $debito, 'iva_credito' => $credito, 'remanente_anterior' => $remanente,
            'iva_a_pagar' => $ivaPagar, 'remanente_siguiente' => max(-$neto, 0),
            'retencion_honorarios' => $retencion, 'ppm' => $ppm, 'total' => $ivaPagar + $retencion + $ppm,
        ];
    }

    /** @return list<array{clave:string, bien:string, titulo:string, cantidad:int, bloquea:bool, url:?string, ayuda:string}> */
    public function verificaciones(string $periodo): array
    {
        [$desde, $hasta] = self::rango($periodo);
        $c = Cierre::where('periodo', $periodo)->first();
        $delMes = fn () => DocumentoCompra::desdeInicio()->where('estado_pago', '!=', 'nulo')->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
            ->whereRaw('coalesce(fecha_recepcion, fecha_emision) between ? and ?', [$desde, $hasta]);
        $cierreHasta = $this->contabilidad->cierreHasta();
        // Hay movimientos o documentos (desde el inicio) antes de este mes, y ese tramo no está cerrado.
        $hayAntes = Asiento::where('fecha', '<', $desde)->exists()
            || DocumentoCompra::desdeInicio()->where('estado_pago', '!=', 'nulo')->where('tipo_dte', '!=', 52)->whereRaw('coalesce(fecha_recepcion, fecha_emision) < ?', [$desde])->exists();
        $anteriorAbierto = $hayAntes && ($cierreHasta === null || $cierreHasta < CarbonImmutable::parse($desde)->subDay()->toDateString());
        $inicio = $this->contabilidad->inicio();
        $saldoPendiente = $inicio && substr($inicio, 0, 7) === $periodo && ($m = $this->saldoInicialMonto()) !== 0 && $m !== $this->saldoInicialVigente();
        $centr = $this->centralizacion($periodo);
        $hayMontos = (bool) array_filter($centr);
        $vigente = $c?->centralizado_at && $c->centralizacion == $centr && (! $hayMontos || $this->asientoVigente($c) !== null);
        $f29 = ObligacionFiscal::where(['tipo' => 'f29', 'periodo' => $periodo])->first();

        $v = [
            ['clave' => 'anterior', 'bien' => 'El mes anterior está cerrado', 'titulo' => 'El mes anterior está abierto', 'cantidad' => (int) $anteriorAbierto, 'bloquea' => true, 'url' => null,
                'ayuda' => 'Los meses se cierran en orden.'],
            ['clave' => 'saldo_inicial', 'bien' => 'Saldo inicial de proveedores cargado', 'titulo' => 'Falta cargar (o actualizar) el saldo inicial de proveedores', 'cantidad' => (int) $saldoPendiente, 'bloquea' => true,
                'url' => null, 'ayuda' => 'Lo que se debía a proveedores por documentos anteriores al inicio entra como saldo de apertura.'],
            ['clave' => 'sin_imputar', 'bien' => 'Todos los documentos del mes están imputados', 'titulo' => 'Documentos del mes sin imputar', 'cantidad' => $delMes()->where('estado_imputacion', 'pendiente')->count(), 'bloquea' => true,
                'url' => '/documentos/por-imputar', 'ayuda' => 'Todo documento recibido en el mes debe quedar contabilizado.'],
            ['clave' => 'por_aprobar', 'bien' => 'No hay imputaciones por aprobar', 'titulo' => 'Imputaciones por aprobar', 'cantidad' => $delMes()->where('estado_imputacion', 'imputado')->count(), 'bloquea' => true,
                'url' => '/documentos/por-imputar', 'ayuda' => 'Superan el monto de aprobación y esperan a otra persona.'],
            ['clave' => 'boletas', 'bien' => 'No hay boletas de honorarios por aprobar', 'titulo' => 'Boletas de honorarios por aprobar', 'cantidad' => BoletaHonorarios::where('estado', 'pendiente')->whereBetween('fecha', [$desde, $hasta])->count(), 'bloquea' => true,
                'url' => '/acreedores/honorarios', 'ayuda' => 'Sin aprobar no tienen asiento ni retención.'],
            ['clave' => 'centralizacion', 'bien' => 'Impuestos centralizados', 'titulo' => 'Impuestos sin centralizar o con cambios desde la centralización', 'cantidad' => (int) ! $vigente, 'bloquea' => true, 'url' => null,
                'ayuda' => 'Centraliza el mes: el IVA, la retención y el PPM pasan a Impuestos por pagar.'],
            ['clave' => 'cartola', 'bien' => 'Movimientos del banco conciliados', 'titulo' => 'Movimientos del banco sin conciliar', 'cantidad' => MovimientoBancario::where('estado', 'pendiente')->whereBetween('fecha', [$desde, $hasta])->count(), 'bloquea' => false,
                'url' => '/tesoreria/conciliacion', 'ayuda' => 'Carga la cartola del mes y concilia lo pendiente.'],
            ['clave' => 'nominas', 'bien' => 'No hay nóminas aprobadas sin pagar', 'titulo' => 'Nóminas aprobadas sin marcar pagadas', 'cantidad' => NominaPago::where('estado', 'aprobada')->where('fecha_pago', '<=', $hasta)->count(), 'bloquea' => false,
                'url' => '/tesoreria/nominas', 'ayuda' => 'Si el banco ya las pagó, márcalas pagadas con su fecha.'],
            ['clave' => 'cuotas', 'bien' => 'No hay cuotas vencidas sin pagar', 'titulo' => 'Cuotas de préstamos o leasing vencidas sin pagar', 'cantidad' => ObligacionCuota::where('estado', 'pendiente')->where('vencimiento', '<=', $hasta)
                ->whereHas('obligacion', fn ($q) => $q->where('estado', 'vigente'))->count(), 'bloquea' => false, 'url' => '/acreedores/obligaciones', 'ayuda' => 'Registra su pago para que el interés quede en el mes.'],
            ['clave' => 'fuera_rcv', 'bien' => 'Todos los documentos del mes están en el RCV', 'titulo' => 'Documentos del mes que no están en el RCV', 'cantidad' => $delMes()->where('en_rcv', false)->count(), 'bloquea' => false,
                'url' => "/reportes/cuadratura-rcv?mes={$periodo}", 'ayuda' => 'Carga el RCV del mes; si siguen fuera, revísalos con el proveedor.'],
            ['clave' => 'f29', 'bien' => 'El F29 coincide con lo centralizado', 'titulo' => $f29 ? 'El F29 guardado no coincide con lo centralizado' : 'Falta guardar la propuesta de F29', 'bloquea' => false, 'url' => "/acreedores/impuestos?periodo={$periodo}",
                'cantidad' => (int) (! $f29 || (int) $f29->monto !== $centr['total']), 'ayuda' => 'Diferencias típicas: IVA débito de ventas no registradas en este sistema o remanente distinto.'],
        ];

        return $v;
    }

    /** Deuda con proveedores por documentos anteriores al inicio (pendientes, o pagados con nóminas de este sistema). */
    public function saldoInicialMonto(): int
    {
        return (int) DocumentoCompra::historicos()->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
            ->where(fn ($q) => $q->whereIn('estado_pago', ['pendiente', 'en_nomina', 'revisar'])
                ->orWhereIn('id', DB::table('nomina_pago_items')->where(['origen_tipo' => 'documento_compra', 'activo' => true])->select('origen_id')))
            ->selectRaw('coalesce(sum(case when tipo_dte = 61 then -monto_total else monto_total end), 0) as s')->value('s');
    }

    /** Monto del saldo inicial contabilizado (null si no hay). */
    public function saldoInicialVigente(): ?int
    {
        $a = Asiento::where(['tipo' => 'automatico', 'origen_tipo' => self::ORIGEN_SALDO_INICIAL, 'origen_id' => $this->tenancy->id()])->orderByDesc('origen_version')->first();

        return $a && ! Asiento::where('revierte_id', $a->id)->exists() ? (int) $a->total : null;
    }

    /**
     * Asiento de apertura con la deuda a proveedores por documentos anteriores al inicio:
     * Saldos de apertura por conciliar contra Proveedores, fechado el día de inicio.
     */
    public function cargarSaldoInicial(User $user): ?Asiento
    {
        $inicio = $this->contabilidad->inicio() ?? throw ValidationException::withMessages(['saldo' => 'Primero define el inicio de la contabilidad en Parámetros (Contabilidad y tesorería).']);
        if ($this->cerrado(substr($inicio, 0, 7))) {
            throw ValidationException::withMessages(['saldo' => 'El mes de inicio ya está cerrado: reábrelo para cambiar el saldo inicial.']);
        }

        return DB::transaction(function () use ($inicio, $user) {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['saldo_inicial:'.$this->tenancy->id()]);
            $monto = $this->saldoInicialMonto();
            $previo = Asiento::where(['tipo' => 'automatico', 'origen_tipo' => self::ORIGEN_SALDO_INICIAL, 'origen_id' => $this->tenancy->id()])->orderByDesc('origen_version')->first();
            if ($previo && ! Asiento::where('revierte_id', $previo->id)->exists()) {
                $this->contabilidad->revertir($previo, $user, 'Actualizar el saldo inicial', $inicio);
            }
            $a = $this->contabilidad->automatico(self::ORIGEN_SALDO_INICIAL, $this->tenancy->id(), $inicio, 'Saldo inicial de proveedores (documentos anteriores al '.CarbonImmutable::parse($inicio)->format('d-m-Y').')', [
                ['apertura', max($monto, 0), max(-$monto, 0)],
                ['proveedores', max(-$monto, 0), max($monto, 0)],
            ], $user);
            $this->auditoria->registrar('cierre.saldo_inicial', $a, null, ['monto' => $monto, 'inicio' => $inicio]);

            return $a;
        });
    }

    private function asientoVigente(?Cierre $c): ?int
    {
        if (! $c?->centralizacion_asiento_id) {
            return null;
        }

        return Asiento::where('revierte_id', $c->centralizacion_asiento_id)->exists() ? null : $c->centralizacion_asiento_id;
    }

    /** Registra (o recalcula) la centralización del mes. */
    public function centralizar(string $periodo, User $user): Cierre
    {
        [, $hasta] = self::rango($periodo);
        if ($this->cerrado($periodo)) {
            throw ValidationException::withMessages(['periodo' => 'El período está cerrado: reábrelo para recalcular.']);
        }

        return DB::transaction(function () use ($periodo, $hasta, $user) {
            $c = $this->cierre($periodo);
            $c = Cierre::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $m = $this->centralizacion($periodo);
            $actual = $this->asientoVigente($c);
            if ($actual) {
                $this->contabilidad->revertir(Asiento::findOrFail($actual), $user, 'Recalcular la centralización', $hasta);
            }
            $asiento = $this->contabilidad->automatico(self::ORIGEN, $c->id, $hasta, "Centralización de impuestos {$periodo}", [
                ['iva_debito', $m['iva_debito'], 0],
                ['iva_credito', 0, $m['iva_credito']],
                ['iva_remanente', 0, $m['remanente_anterior']],
                ['iva_remanente', $m['remanente_siguiente'], 0],
                ['retencion_honorarios', $m['retencion_honorarios'], 0],
                ['ppm', $m['ppm'], 0],
                ['impuestos_por_pagar', 0, $m['total']],
            ], $user);
            $c->forceFill(['centralizacion' => $m, 'centralizacion_asiento_id' => $asiento?->id, 'centralizado_por' => $user->id, 'centralizado_at' => now()])->save();
            $this->auditoria->registrar('cierre.centralizar', $c, null, ['periodo' => $periodo, 'montos' => $m, 'asiento' => $asiento?->numero]);

            return $c;
        });
    }

    public function cerrar(string $periodo, User $user): Cierre
    {
        [, $hasta] = self::rango($periodo);

        return DB::transaction(function () use ($periodo, $hasta, $user) {
            $c = Cierre::where('periodo', $periodo)->lockForUpdate()->first();
            if ($this->cerrado($periodo) || $c?->estado === 'cerrado') {
                throw ValidationException::withMessages(['periodo' => 'El período ya está cerrado.']);
            }
            $v = $this->verificaciones($periodo);
            $pendientes = array_filter($v, fn ($x) => $x['bloquea'] && $x['cantidad'] > 0);
            if ($pendientes) {
                throw ValidationException::withMessages(['periodo' => 'Falta: '.implode('; ', array_map(fn ($x) => mb_strtolower($x['titulo']), $pendientes)).'.']);
            }
            if ($c->centralizado_por === $user->id) {
                throw ValidationException::withMessages(['periodo' => 'Quien centraliza no cierra: debe cerrarlo otra persona.']);
            }
            $c->forceFill(['estado' => 'cerrado', 'verificaciones' => $v, 'cerrado_por' => $user->id, 'cerrado_at' => now()])->save();
            $this->parametros->fijarPorProceso('contabilidad.cierre_hasta', $hasta, "Cierre mensual {$periodo}", $user);
            $this->auditoria->registrar('cierre.cerrar', $c, null, ['periodo' => $periodo]);

            return $c;
        });
    }

    public function reabrir(string $periodo, User $user, string $motivo): Cierre
    {
        [$desde, $hasta] = self::rango($periodo);
        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la reapertura.']);
        }
        if ($this->contabilidad->cierreDeclarado() !== $hasta) {
            throw ValidationException::withMessages(['periodo' => 'Solo se reabre el último mes cerrado.']);
        }

        return DB::transaction(function () use ($periodo, $desde, $user, $motivo) {
            $c = $this->cierre($periodo);
            $anterior = CarbonImmutable::parse($desde)->subDay();
            $previoCerrado = Cierre::where(['periodo' => $anterior->format('Y-m'), 'estado' => 'cerrado'])->exists();
            $c->forceFill(['estado' => 'abierto', 'reabierto_por' => $user->id, 'reabierto_at' => now(), 'motivo_reapertura' => mb_substr(trim($motivo), 0, 200)])->save();
            $this->parametros->fijarPorProceso('contabilidad.cierre_hasta', $previoCerrado ? $anterior->toDateString() : '', "Reapertura {$periodo}: ".trim($motivo), $user);
            $this->auditoria->registrar('cierre.reabrir', $c, null, ['periodo' => $periodo], $motivo);

            return $c;
        });
    }
}
