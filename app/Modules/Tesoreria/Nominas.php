<?php

namespace App\Modules\Tesoreria;

use App\Models\User;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Tesoreria\Models\NominaPago;
use App\Modules\Tesoreria\Models\NominaPagoItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Nóminas de pago: se arman con documentos y boletas ya contabilizados, se
 * aprueban (sobre el umbral del mantenedor, por otra persona), se exportan para
 * el banco y, una vez pagadas, generan el asiento contra la cuenta bancaria.
 */
class Nominas
{
    public const ORIGEN = 'nomina_pago';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria) {}

    /**
     * @param  list<array{tipo:string, id:int}>  $items
     */
    public function crear(int $cuentaBancariaId, string $fechaPago, ?string $glosa, array $items, User $user): NominaPago
    {
        if (! $items) {
            throw ValidationException::withMessages(['items' => 'Elige al menos un documento o boleta.']);
        }

        return DB::transaction(function () use ($cuentaBancariaId, $fechaPago, $glosa, $items, $user) {
            $cuenta = CuentaBancaria::where('activa', true)->find($cuentaBancariaId)
                ?? throw ValidationException::withMessages(['cuenta_bancaria_id' => 'Cuenta bancaria no válida o inactiva.']);
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['nominas:'.$cuenta->empresa_id]);
            $n = NominaPago::create(['numero' => (int) NominaPago::max('numero') + 1, 'cuenta_bancaria_id' => $cuenta->id, 'fecha_pago' => $fechaPago,
                'glosa' => $glosa, 'creado_por' => $user->id, 'estado' => 'borrador']);

            $total = 0;
            $porTercero = [];
            foreach ($items as $i => ['tipo' => $tipo, 'id' => $id]) {
                [$terceroId, $monto] = $this->pagable($tipo, (int) $id, $i);
                $n->items()->create(['tercero_id' => $terceroId, 'origen_tipo' => $tipo, 'origen_id' => (int) $id, 'monto' => $monto]);
                $porTercero[$terceroId] = ($porTercero[$terceroId] ?? 0) + $monto;
                $total += $monto;
                if ($tipo === 'documento_compra') {
                    DocumentoCompra::whereKey($id)->update(['estado_pago' => 'en_nomina', 'nomina' => $n->numero]);
                }
            }
            foreach ($porTercero as $tid => $suma) {
                if ($suma <= 0) {
                    throw ValidationException::withMessages(['items' => 'Las notas de crédito de un proveedor no pueden superar sus facturas en la nómina.']);
                }
            }
            $n->forceFill(['total' => $total])->save();
            $this->auditoria->registrar('nomina.crear', $n, null, ['numero' => $n->numero, 'total' => $total, 'items' => count($items)]);

            return $n;
        });
    }

    public function aprobar(NominaPago $n, User $user): NominaPago
    {
        return DB::transaction(function () use ($n, $user) {
            $n = NominaPago::whereKey($n->id)->lockForUpdate()->firstOrFail();
            if ($n->estado !== 'borrador') {
                throw ValidationException::withMessages(['nomina' => 'Solo se aprueba una nómina por aprobar.']);
            }
            if ($n->creado_por === $user->id && $n->total > (int) $this->parametros->valor('aprobaciones.pago_proveedor_monto')) {
                throw ValidationException::withMessages(['nomina' => 'La nómina supera el monto del mantenedor de aprobaciones: debe aprobarla otra persona.']);
            }
            $n->forceFill(['estado' => 'aprobada', 'aprobado_por' => $user->id, 'aprobado_at' => now()])->save();
            $this->auditoria->registrar('nomina.aprobar', $n, null, ['numero' => $n->numero]);

            return $n;
        });
    }

    /** El banco ya ejecutó los pagos: se contabiliza y los documentos quedan pagados. */
    public function pagar(NominaPago $n, string $fecha, User $user): NominaPago
    {
        return DB::transaction(function () use ($n, $fecha, $user) {
            $n = NominaPago::whereKey($n->id)->with(['items.tercero', 'cuentaBancaria'])->lockForUpdate()->firstOrFail();
            if ($n->estado !== 'aprobada') {
                throw ValidationException::withMessages(['nomina' => 'Solo se marca pagada una nómina aprobada.']);
            }
            $proveedores = $this->contabilidad->cuenta('proveedores')->id;
            $honorarios = $this->contabilidad->cuenta('honorarios_por_pagar')->id;
            $lineas = [];
            foreach ($n->items->where('activo', true) as $it) {
                $cuenta = $it->origen_tipo === 'boleta_honorarios' ? $honorarios : $proveedores;
                $lineas[] = ['cuenta_id' => $cuenta, 'glosa' => $it->tercero?->rut] + ($it->monto >= 0 ? ['debe' => $it->monto, 'haber' => 0] : ['debe' => 0, 'haber' => -$it->monto]);
            }
            $lineas[] = ['cuenta_id' => $n->cuentaBancaria->cuenta_contable_id, 'haber' => $n->total, 'glosa' => "Nómina {$n->numero}"];
            $asiento = $this->contabilidad->registrar($fecha, "Nómina de pago N° {$n->numero}".($n->glosa ? ": {$n->glosa}" : ''), $lineas, $user, 'automatico', [self::ORIGEN, $n->id]);

            foreach ($n->items->where('activo', true) as $it) {
                if ($it->origen_tipo === 'documento_compra') {
                    DocumentoCompra::whereKey($it->origen_id)->update(['estado_pago' => 'pagado', 'medio_pago' => 'transferencia', 'pago_asiento_id' => $asiento->id, 'pagado_el' => $fecha]);
                } else {
                    BoletaHonorarios::whereKey($it->origen_id)->update(['estado_pago' => 'pagada', 'pago_asiento_id' => $asiento->id, 'pagada_el' => $fecha]);
                }
            }
            $n->forceFill(['estado' => 'pagada', 'pagado_por' => $user->id, 'pagada_at' => now(), 'asiento_id' => $asiento->id])->save();
            $this->auditoria->registrar('nomina.pagar', $n, null, ['numero' => $n->numero, 'asiento' => $asiento->numero]);

            return $n;
        });
    }

    /** Antes de pagarse, una nómina se anula y sus documentos vuelven a pendientes. */
    public function anular(NominaPago $n, User $user): NominaPago
    {
        return DB::transaction(function () use ($n, $user) {
            $n = NominaPago::whereKey($n->id)->with('items')->lockForUpdate()->firstOrFail();
            if (! in_array($n->estado, ['borrador', 'aprobada'], true)) {
                throw ValidationException::withMessages(['nomina' => 'Una nómina pagada no se anula: reversa su asiento y registra el ajuste.']);
            }
            $docs = $n->items->where('origen_tipo', 'documento_compra')->pluck('origen_id');
            DocumentoCompra::whereIn('id', $docs)->where('estado_pago', 'en_nomina')->update(['estado_pago' => 'pendiente', 'nomina' => null]);
            NominaPagoItem::where('nomina_pago_id', $n->id)->update(['activo' => false]);
            $n->forceFill(['estado' => 'anulada'])->save();
            $this->auditoria->registrar('nomina.anular', $n, null, ['numero' => $n->numero, 'por' => $user->id]);

            return $n;
        });
    }

    /**
     * Pagos que la planilla marcó como hechos pero que no tienen asiento: se
     * contabilizan contra la cuenta bancaria elegida, en la fecha de vencimiento
     * (o de emisión) del documento. Solo documentos ya contabilizados.
     *
     * @return array{documentos:int, total:int}
     */
    public function contabilizarPagosHistoricos(int $cuentaBancariaId, User $user): array
    {
        $cuenta = CuentaBancaria::where('activa', true)->findOrFail($cuentaBancariaId);
        $proveedores = $this->contabilidad->cuenta('proveedores')->id;
        $r = ['documentos' => 0, 'total' => 0];
        DocumentoCompra::with('tercero')->whereIn('estado_pago', ['pagado', 'neteado'])->where('estado_imputacion', 'aprobado')->whereNull('pago_asiento_id')
            ->orderBy('id')->each(function (DocumentoCompra $d) use ($cuenta, $proveedores, $user, &$r) {
                $monto = $d->monto_total;
                $nc = $d->tipo_dte === 61;
                $fecha = ($d->fecha_vencimiento ?? $d->fecha_emision ?? now())->format('Y-m-d');
                DB::transaction(function () use ($d, $cuenta, $proveedores, $user, $monto, $nc, $fecha) {
                    $tipo = DocumentoCompra::TIPOS[$d->tipo_dte];
                    $contra = $d->estado_pago === 'neteado' ? $this->contabilidad->cuenta('relacionadas_cobrar')->id : $cuenta->cuenta_contable_id;
                    $asiento = $this->contabilidad->registrar($fecha, ($d->estado_pago === 'neteado' ? 'Neteo' : 'Pago')." histórico de {$tipo} N° {$d->folio} de {$d->tercero?->razon_social}", [
                        ['cuenta_id' => $proveedores, 'glosa' => $d->tercero?->rut] + ($nc ? ['debe' => 0, 'haber' => $monto] : ['debe' => $monto, 'haber' => 0]),
                        ['cuenta_id' => $contra] + ($nc ? ['debe' => $monto, 'haber' => 0] : ['debe' => 0, 'haber' => $monto]),
                    ], $user, 'automatico', ['pago_historico', $d->id]);
                    $d->forceFill(['pago_asiento_id' => $asiento->id, 'pagado_el' => $fecha])->save();
                });
                $r['documentos']++;
                $r['total'] += $nc ? -$monto : $monto;
            });

        return $r;
    }

    /** @return array{0:int, 1:int} [tercero_id, monto con signo] */
    private function pagable(string $tipo, int $id, int $i): array
    {
        if ($tipo === 'documento_compra') {
            $d = DocumentoCompra::lockForUpdate()->find($id);
            if (! $d || ($d->estado_imputacion !== 'aprobado' && ! $d->historico()) || ! in_array($d->estado_pago, ['pendiente', 'revisar', 'en_nomina'], true) || $d->estado_sii === 'reclamado') {
                throw ValidationException::withMessages(["items.{$i}" => 'Un documento debe estar contabilizado y pendiente de pago para ir en una nómina'.($d ? " (folio {$d->folio})." : '.')]);
            }
            // "En nómina" de la planilla histórica se puede pagar aquí; una nómina vigente del sistema, no.
            if (NominaPagoItem::where(['origen_tipo' => 'documento_compra', 'origen_id' => $id, 'activo' => true])->exists()) {
                throw ValidationException::withMessages(["items.{$i}" => "El folio {$d->folio} ya está en otra nómina."]);
            }

            return [$d->tercero_id, $d->signo() * $d->monto_total];
        }
        if ($tipo === 'boleta_honorarios') {
            $b = BoletaHonorarios::lockForUpdate()->find($id);
            if (! $b || $b->estado !== 'contabilizada' || $b->estado_pago !== 'pendiente') {
                throw ValidationException::withMessages(["items.{$i}" => 'Una boleta debe estar contabilizada y pendiente de pago'.($b ? " (N° {$b->numero})." : '.')]);
            }
            if (NominaPagoItem::where(['origen_tipo' => 'boleta_honorarios', 'origen_id' => $id, 'activo' => true])->exists()) {
                throw ValidationException::withMessages(["items.{$i}" => "La boleta N° {$b->numero} ya está en otra nómina."]);
            }

            return [$b->tercero_id, $b->liquido];
        }
        throw ValidationException::withMessages(["items.{$i}" => 'Tipo de pago no válido.']);
    }
}
