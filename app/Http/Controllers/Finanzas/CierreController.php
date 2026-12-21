<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Modules\Finanzas\CierreMensual;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CierreMensual as Cierre;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Contabilidad → Cierre mensual. */
class CierreController extends Controller
{
    public function index(Request $request, CierreMensual $cierres, Contabilidad $conta)
    {
        $hasta = $conta->cierreHasta();
        $inicio = $conta->inicio();
        // Por defecto, el primer mes abierto (o el mes pasado si nunca se ha cerrado).
        $sugerido = $hasta ? CarbonImmutable::parse($hasta)->addDay()->format('Y-m') : now()->subMonthNoOverflow()->format('Y-m');
        $periodo = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->input('periodo')) ? $request->input('periodo') : $sugerido;
        $c = Cierre::with(['centralizador:id,name', 'cerrador:id,name', 'reabridor:id,name'])->where('periodo', $periodo)->first();
        $cerrado = $cierres->cerrado($periodo);

        return Inertia::render('Finanzas/Cierre', [
            'periodo' => $periodo,
            'cerrado' => $cerrado,
            'cierre_hasta' => $hasta,
            'inicio' => $inicio,
            'saldo_inicial' => $inicio && substr($inicio, 0, 7) === $periodo ? ['monto' => $cierres->saldoInicialMonto(), 'vigente' => $cierres->saldoInicialVigente()] : null,
            'verificaciones' => $cerrado && $c?->verificaciones ? $c->verificaciones : $cierres->verificaciones($periodo),
            'centralizacion' => $cerrado && $c?->centralizacion ? $c->centralizacion : $cierres->centralizacion($periodo),
            'cierre' => $c ? [
                'centralizado_por' => $c->centralizador?->name, 'centralizado_at' => $c->centralizado_at?->toIso8601String(), 'centralizado_por_mi' => $c->centralizado_por === $request->user()->id,
                'asiento_id' => $c->centralizacion_asiento_id, 'centralizacion' => $c->centralizacion,
                'cerrado_por' => $c->cerrador?->name, 'cerrado_at' => $c->cerrado_at?->toIso8601String(),
                'reabierto_por' => $c->reabridor?->name, 'reabierto_at' => $c->reabierto_at?->toIso8601String(), 'motivo_reapertura' => $c->motivo_reapertura,
            ] : null,
            'historial' => Cierre::with('cerrador:id,name')->orderByDesc('periodo')->limit(24)->get()->map(fn (Cierre $x) => [
                'periodo' => $x->periodo, 'estado' => $x->estado, 'cerrado_por' => $x->cerrador?->name, 'cerrado_at' => $x->cerrado_at?->toIso8601String(), 'reabierto' => $x->reabierto_at !== null,
            ]),
        ]);
    }

    public function centralizar(Request $request, CierreMensual $cierres)
    {
        $c = $cierres->centralizar($this->periodo($request), $request->user());

        return back()->with('exito', $c->centralizacion_asiento_id ? 'Impuestos centralizados.' : 'El mes no tiene impuestos que centralizar: queda listo para cerrar.');
    }

    public function saldoInicial(Request $request, CierreMensual $cierres)
    {
        $a = $cierres->cargarSaldoInicial($request->user());

        return back()->with('exito', $a ? 'Saldo inicial de proveedores contabilizado por $'.number_format($a->total, 0, ',', '.').'.' : 'No hay deuda anterior al inicio: no se registró saldo inicial.');
    }

    public function cerrar(Request $request, CierreMensual $cierres)
    {
        $p = $this->periodo($request);
        $cierres->cerrar($p, $request->user());

        return back()->with('exito', "Período {$p} cerrado: ya no se registran asientos manuales con fecha de ese mes.");
    }

    public function reabrir(Request $request, CierreMensual $cierres)
    {
        $d = $request->validate(['motivo' => ['required', 'string', 'max:200']]);
        $p = $this->periodo($request);
        $cierres->reabrir($p, $request->user(), $d['motivo']);

        return back()->with('exito', "Período {$p} reabierto.");
    }

    private function periodo(Request $request): string
    {
        return $request->validate(['periodo' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']])['periodo'];
    }
}
