<?php

namespace App\Http\Controllers\Tesoreria;

use App\Http\Controllers\Controller;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Tesoreria\Models\NominaPago;
use App\Modules\Tesoreria\Nominas;
use App\Modules\Tesoreria\Vencimientos;
use App\Support\Exportacion\Csv;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Tesorería: cuentas bancarias, vencimientos y nóminas de pago. */
class TesoreriaController extends Controller
{
    // ───────────── Cuentas bancarias ─────────────

    public function cuentas(Contabilidad $conta)
    {
        $saldos = $conta->saldos(null, now()->toDateString())->keyBy('cuenta_id');

        return Inertia::render('Tesoreria/CuentasBancarias', [
            'cuentas' => CuentaBancaria::with('cuentaContable:id,codigo,nombre')->orderBy('banco')->get()->map(fn (CuentaBancaria $c) => $c->only(['id', 'banco', 'numero', 'nombre', 'tipo', 'cuenta_contable_id', 'activa']) + [
                'cuenta' => $c->cuentaContable ? "{$c->cuentaContable->codigo} {$c->cuentaContable->nombre}" : null,
                'saldo_libro' => (int) ($saldos[$c->cuenta_contable_id]->saldo ?? 0),
            ]),
            'tipos' => CuentaBancaria::TIPOS,
            'cuentasContables' => CuentaContable::where('activa', true)->where('tipo', 'activo')->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'clave']),
        ]);
    }

    public function guardarCuenta(Request $request, ?CuentaBancaria $cuenta = null)
    {
        $empresa = app(Tenancy::class)->id();
        $d = $request->validate([
            'banco' => ['required', 'string', 'max:60'],
            'numero' => ['required', 'string', 'max:30', Rule::unique('cuentas_bancarias')->where('empresa_id', $empresa)->where('banco', $request->input('banco'))->ignore($cuenta?->id)],
            'nombre' => ['required', 'string', 'max:100'],
            'tipo' => ['required', Rule::in(array_keys(CuentaBancaria::TIPOS))],
            'cuenta_contable_id' => ['required', 'integer', Rule::exists('cuentas_contables', 'id')->where('empresa_id', $empresa)->where('tipo', 'activo')],
            'activa' => ['boolean'],
        ]);
        $cuenta ? $cuenta->update($d) : CuentaBancaria::create($d);

        return back()->with('exito', $cuenta ? 'Cuenta bancaria actualizada.' : 'Cuenta bancaria creada.');
    }

    // ───────────── Vencimientos ─────────────

    public function vencimientos(Request $request, Vencimientos $vencimientos)
    {
        $tipo = in_array($request->input('tipo'), ['documento', 'honorarios', 'cuota', 'impuesto'], true) ? $request->input('tipo') : null;
        $hasta = $request->date('hasta')?->format('Y-m-d');
        $filas = $vencimientos->listar($hasta, $tipo);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('tesoreria.vencimientos.exportar'), 403);

            return Csv::descargar('vencimientos', ['Vence', 'Acreedor', 'RUT', 'Detalle', 'Monto', 'Nota'], $filas->map(fn ($f) => [$f['vence'], $f['acreedor'], $f['rut'], $f['detalle'], $f['monto'], $f['nota']]));
        }

        $hoy = now()->toDateString();
        $semana = now()->addDays(7)->toDateString();
        $mes = now()->addDays(30)->toDateString();
        $suma = fn (callable $f) => (int) $filas->filter($f)->sum('monto');

        return Inertia::render('Tesoreria/Vencimientos', [
            'filas' => $filas,
            'resumen' => [
                'vencido' => $suma(fn ($f) => $f['vence'] && $f['vence'] < $hoy),
                'semana' => $suma(fn ($f) => $f['vence'] >= $hoy && $f['vence'] <= $semana),
                'mes' => $suma(fn ($f) => $f['vence'] > $semana && $f['vence'] <= $mes),
                'total' => (int) $filas->sum('monto'),
            ],
            'historicos' => DocumentoCompra::whereIn('estado_pago', ['pagado', 'neteado'])->where('estado_imputacion', 'aprobado')->whereNull('pago_asiento_id')->count(),
            'filtros' => ['tipo' => $tipo, 'hasta' => $hasta],
            'cuentasBancarias' => CuentaBancaria::where('activa', true)->orderBy('banco')->get(['id', 'banco', 'numero', 'nombre']),
            'hoy' => $hoy,
        ]);
    }

    public function historicos(Request $request, Nominas $nominas)
    {
        $d = $request->validate(['cuenta_bancaria_id' => ['required', 'integer', Rule::exists('cuentas_bancarias', 'id')->where('empresa_id', app(Tenancy::class)->id())->where('activa', true)]]);
        $r = $nominas->contabilizarPagosHistoricos($d['cuenta_bancaria_id'], $request->user());

        return back()->with('exito', "{$r['documentos']} pagos de la planilla contabilizados por $".number_format($r['total'], 0, ',', '.').'.');
    }

    // ───────────── Nóminas de pago ─────────────

    public function nominas(Request $request)
    {
        return Inertia::render('Tesoreria/Nominas', [
            'nominas' => NominaPago::with(['cuentaBancaria:id,banco,numero', 'creador:id,name', 'aprobador:id,name'])->withCount(['items' => fn ($q) => $q->where('activo', true)])
                ->when($request->input('estado'), fn ($q, $e) => $q->where('estado', $e))
                ->orderByDesc('numero')->paginate(30)->withQueryString()->through(fn (NominaPago $n) => [
                    'id' => $n->id, 'numero' => $n->numero, 'fecha_pago' => $n->fecha_pago->format('Y-m-d'), 'glosa' => $n->glosa, 'total' => $n->total, 'estado' => $n->estado,
                    'items' => $n->items_count, 'cuenta' => $n->cuentaBancaria ? "{$n->cuentaBancaria->banco} {$n->cuentaBancaria->numero}" : null,
                    'creador' => $n->creador?->name, 'aprobador' => $n->aprobador?->name,
                ]),
            'estados' => NominaPago::ESTADOS,
            'filtros' => $request->only('estado'),
        ]);
    }

    public function crearNomina(Request $request, Nominas $nominas)
    {
        $d = $request->validate([
            'cuenta_bancaria_id' => ['required', 'integer'],
            'fecha_pago' => ['required', 'date', 'after_or_equal:today'],
            'glosa' => ['nullable', 'string', 'max:200'],
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.tipo' => ['required', Rule::in(['documento_compra', 'boleta_honorarios'])],
            'items.*.id' => ['required', 'integer'],
        ]);
        $n = $nominas->crear($d['cuenta_bancaria_id'], $d['fecha_pago'], $d['glosa'] ?? null, $d['items'], $request->user());

        return redirect("/tesoreria/nominas/{$n->id}")->with('exito', "Nómina N° {$n->numero} creada por $".number_format($n->total, 0, ',', '.').'.');
    }

    public function nomina(Request $request, NominaPago $nomina)
    {
        $n = $nomina->load(['cuentaBancaria', 'creador:id,name', 'aprobador:id,name', 'items' => fn ($q) => $q->with('tercero:id,rut,razon_social')->orderBy('tercero_id')]);
        $docs = DocumentoCompra::whereIn('id', $n->items->where('origen_tipo', 'documento_compra')->pluck('origen_id'))->get()->keyBy('id');
        $boletas = \App\Modules\Acreedores\Models\BoletaHonorarios::whereIn('id', $n->items->where('origen_tipo', 'boleta_honorarios')->pluck('origen_id'))->get()->keyBy('id');

        return Inertia::render('Tesoreria/Nomina', [
            'nomina' => [
                'id' => $n->id, 'numero' => $n->numero, 'fecha_pago' => $n->fecha_pago->format('Y-m-d'), 'glosa' => $n->glosa, 'total' => $n->total, 'estado' => $n->estado,
                'cuenta' => "{$n->cuentaBancaria->banco} {$n->cuentaBancaria->numero} ({$n->cuentaBancaria->nombre})",
                'creador' => $n->creador?->name, 'aprobador' => $n->aprobador?->name, 'creado_por_mi' => $n->creado_por === $request->user()->id, 'asiento_id' => $n->asiento_id,
            ],
            'items' => $n->items->where('activo', $n->estado !== 'anulada')->values()->map(fn ($it) => [
                'id' => $it->id, 'rut' => $it->tercero?->rut, 'acreedor' => $it->tercero?->razon_social, 'monto' => $it->monto,
                'detalle' => $it->origen_tipo === 'documento_compra'
                    ? (($d = $docs[$it->origen_id] ?? null) ? DocumentoCompra::TIPOS[$d->tipo_dte]." N° {$d->folio}" : 'Documento')
                    : (($b = $boletas[$it->origen_id] ?? null) ? "Boleta de honorarios N° {$b->numero}" : 'Boleta'),
                'url' => $it->origen_tipo === 'documento_compra' ? "/documentos/compras/{$it->origen_id}" : '/acreedores/honorarios',
            ]),
            'estados' => NominaPago::ESTADOS,
            'umbral' => (int) app(\App\Modules\Core\Parametros\Parametros::class)->valor('aprobaciones.pago_proveedor_monto'),
        ]);
    }

    public function aprobarNomina(Request $request, NominaPago $nomina, Nominas $nominas)
    {
        $nominas->aprobar($nomina, $request->user());

        return back()->with('exito', 'Nómina aprobada. Descarga el archivo para el banco y márcala pagada cuando el banco la ejecute.');
    }

    public function pagarNomina(Request $request, NominaPago $nomina, Nominas $nominas)
    {
        $d = $request->validate(['fecha' => ['required', 'date', 'before_or_equal:today']]);
        $nominas->pagar($nomina, $d['fecha'], $request->user());

        return back()->with('exito', 'Nómina pagada y contabilizada.');
    }

    public function anularNomina(Request $request, NominaPago $nomina, Nominas $nominas)
    {
        $nominas->anular($nomina, $request->user());

        return back()->with('exito', 'Nómina anulada: sus documentos vuelven a pendientes.');
    }

    /** Archivo genérico para la carga masiva de transferencias: un pago por beneficiario. */
    public function archivoBanco(NominaPago $nomina)
    {
        abort_unless(in_array($nomina->estado, ['aprobada', 'pagada'], true), 403, 'La nómina debe estar aprobada.');
        $filas = $nomina->items()->where('activo', true)->with('tercero:id,rut,razon_social,email')->get()
            ->groupBy('tercero_id')->map(fn ($g) => [$g->first()->tercero?->rut, $g->first()->tercero?->razon_social, $g->sum('monto'), $g->first()->tercero?->email, "Nomina {$nomina->numero}"])->values();

        return Csv::descargar("nomina-{$nomina->numero}-banco", ['RUT beneficiario', 'Nombre', 'Monto', 'Correo', 'Glosa'], $filas);
    }
}
