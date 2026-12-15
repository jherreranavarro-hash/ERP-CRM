<?php

namespace App\Http\Controllers\Tesoreria;

use App\Http\Controllers\Controller;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Tesoreria\Conciliacion;
use App\Modules\Tesoreria\Models\MovimientoBancario;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Tesorería → Conciliación bancaria. */
class ConciliacionController extends Controller
{
    public function index(Request $request, Conciliacion $conciliacion, Contabilidad $conta)
    {
        $cuentas = CuentaBancaria::where('activa', true)->orderBy('banco')->get(['id', 'banco', 'numero', 'nombre', 'cuenta_contable_id']);
        $cuenta = $cuentas->firstWhere('id', $request->integer('cuenta')) ?? $cuentas->first();
        $vista = in_array($request->input('vista'), ['pendiente', 'conciliado', 'ignorado'], true) ? $request->input('vista') : 'pendiente';

        $movs = $cuenta ? MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->where('estado', $vista)
            ->with('linea.asiento:id,numero,fecha,glosa')->orderByDesc('fecha')->orderByDesc('id')->paginate(40)->withQueryString() : null;

        return Inertia::render('Tesoreria/Conciliacion', [
            'cuentas' => $cuentas->map(fn ($c) => ['id' => $c->id, 'nombre' => "{$c->banco} {$c->numero} · {$c->nombre}"]),
            'cuenta' => $cuenta?->id,
            'vista' => $vista,
            'movimientos' => $movs?->through(fn (MovimientoBancario $m) => [
                'id' => $m->id, 'fecha' => $m->fecha->format('Y-m-d'), 'descripcion' => $m->descripcion, 'referencia' => $m->referencia, 'monto' => $m->monto, 'saldo' => $m->saldo,
                'asiento' => $m->linea?->asiento ? ['id' => $m->linea->asiento->id, 'numero' => $m->linea->asiento->numero, 'glosa' => $m->linea->asiento->glosa] : null,
                'candidatas' => $vista === 'pendiente' ? $conciliacion->candidatas($m, $cuenta, 31)->take(5)->map(fn ($l) => [
                    'id' => $l->id, 'asiento' => $l->asiento->numero, 'asiento_id' => $l->asiento_id, 'fecha' => $l->asiento->fecha->format('Y-m-d'), 'glosa' => $l->asiento->glosa,
                ])->values() : [],
            ]),
            'resumen' => $cuenta ? [
                'saldo_libro' => (int) ($conta->saldos(null, now()->toDateString())->firstWhere('cuenta_id', $cuenta->cuenta_contable_id)->saldo ?? 0),
                'saldo_banco' => MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->whereNotNull('saldo')->orderByDesc('fecha')->orderByDesc('id')->value('saldo'),
                'pendientes' => MovimientoBancario::where(['cuenta_bancaria_id' => $cuenta->id, 'estado' => 'pendiente'])->count(),
                'conciliados' => MovimientoBancario::where(['cuenta_bancaria_id' => $cuenta->id, 'estado' => 'conciliado'])->count(),
            ] : null,
            'contrapartidas' => CuentaContable::where('activa', true)->whereIn('tipo', ['gasto', 'ingreso', 'activo', 'pasivo'])->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'tipo', 'exige_centro_costo']),
            'centros' => CentroCosto::where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function importar(Request $request, Conciliacion $conciliacion)
    {
        $d = $request->validate(['cuenta_bancaria_id' => ['required', 'integer'], 'archivo' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx']]);
        $cuenta = CuentaBancaria::where('activa', true)->findOrFail($d['cuenta_bancaria_id']);
        try {
            $r = $conciliacion->importarCartola($cuenta, $request->file('archivo')->getRealPath(), $request->file('archivo')->getClientOriginalName(), $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
        $respuesta = back()->with('exito', "Cartola cargada: {$r['nuevos']} movimientos nuevos, {$r['repetidos']} ya estaban y {$r['conciliados']} conciliados automáticamente.");
        if ($r['omitidas']) {
            $respuesta->with('aviso', count($r['omitidas']).' filas omitidas: '.implode(' ', array_slice($r['omitidas'], 0, 5)));
        }

        return $respuesta;
    }

    public function automatica(Request $request, Conciliacion $conciliacion)
    {
        $cuenta = CuentaBancaria::findOrFail($request->integer('cuenta_bancaria_id'));
        $n = $conciliacion->automatica($cuenta, $request->user());

        return back()->with('exito', "{$n} movimientos conciliados automáticamente.");
    }

    public function conciliar(Request $request, MovimientoBancario $movimiento, Conciliacion $conciliacion)
    {
        $conciliacion->conciliar($movimiento, $request->integer('linea_id'), $request->user());

        return back()->with('exito', 'Movimiento conciliado.');
    }

    public function registrar(Request $request, MovimientoBancario $movimiento, Conciliacion $conciliacion)
    {
        $d = $request->validate(['cuenta_id' => ['required', 'integer'], 'centro_costo_id' => ['nullable', 'integer'], 'glosa' => ['nullable', 'string', 'max:200']]);
        $conciliacion->registrarAsiento($movimiento, $d['cuenta_id'], $d['centro_costo_id'] ?? null, (string) ($d['glosa'] ?? ''), $request->user());

        return back()->with('exito', 'Asiento registrado y movimiento conciliado.');
    }

    public function ignorar(Request $request, MovimientoBancario $movimiento, Conciliacion $conciliacion)
    {
        $conciliacion->ignorar($movimiento, $request->user());

        return back()->with('exito', 'Movimiento ignorado.');
    }

    public function deshacer(Request $request, MovimientoBancario $movimiento, Conciliacion $conciliacion)
    {
        $conciliacion->deshacer($movimiento, $request->user());

        return back()->with('exito', 'Conciliación deshecha.');
    }
}
