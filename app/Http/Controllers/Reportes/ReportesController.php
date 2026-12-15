<?php

namespace App\Http\Controllers\Reportes;

use App\Http\Controllers\Controller;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Modules\Reportes\Models\Presupuesto;
use App\Modules\Reportes\Reportes;
use App\Support\Exportacion\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Reportes: resultado por unidad, presupuesto contra real, antigüedad de deuda y cuadratura con el RCV. */
class ReportesController extends Controller
{
    public function resultado(Request $request, Reportes $reportes)
    {
        $hasta = $request->date('hasta')?->toDateString() ?? now()->toDateString();
        $desde = $request->date('desde')?->toDateString() ?? CarbonImmutable::parse($hasta)->startOfYear()->toDateString();
        $unidad = $request->integer('unidad') ?: null;
        $r = $reportes->resultadoPorUnidad($desde, $hasta, $unidad);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('reportes.resultado-por-unidad.exportar'), 403);
            $enc = array_merge(['Código', 'Cuenta', 'Tipo'], array_map(fn ($c) => $c['codigo'], $r['columnas']), ['Total']);
            $filas = collect($r['filas'])->map(fn ($f) => array_merge([$f['codigo'], $f['nombre'], $f['tipo']], array_map(fn ($c) => $f['celdas'][(string) ($c['id'] ?? 0)] ?? 0, $r['columnas']), [$f['total']]));

            return Csv::descargar("resultado-por-unidad-{$desde}-{$hasta}", $enc, $filas);
        }

        return Inertia::render('Reportes/ResultadoUnidad', $r + [
            'filtros' => ['desde' => $desde, 'hasta' => $hasta, 'unidad' => $unidad],
            'unidades' => UnidadNegocio::orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function presupuesto(Request $request, Reportes $reportes)
    {
        $anio = $request->integer('anio') ?: (int) now()->year;
        $mes = min(12, max(1, $request->integer('mes') ?: ($anio === (int) now()->year ? (int) now()->month : 12)));
        $centro = $request->integer('centro') ?: null;
        $filas = $reportes->presupuestoVsReal($anio, $mes, $centro);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('reportes.presupuesto.exportar'), 403);

            return Csv::descargar("presupuesto-{$anio}-{$mes}", ['Cuenta', 'Centro', 'Presupuesto', 'Real', 'Diferencia', '% ejecutado'],
                $filas->map(fn ($f) => [$f['cuenta'], $f['centro'], $f['presupuesto'], $f['real'], $f['diferencia'], $f['porcentaje']]));
        }
        $suma = fn (string $tipo, string $campo) => (int) $filas->where('tipo', $tipo)->sum($campo);

        return Inertia::render('Reportes/Presupuesto', [
            'filas' => $filas,
            'totales' => ['gasto' => ['presupuesto' => $suma('gasto', 'presupuesto'), 'real' => $suma('gasto', 'real')], 'ingreso' => ['presupuesto' => $suma('ingreso', 'presupuesto'), 'real' => $suma('ingreso', 'real')]],
            'filtros' => ['anio' => $anio, 'mes' => $mes, 'centro' => $centro],
            'cuentas' => CuentaContable::where('activa', true)->whereIn('tipo', ['ingreso', 'gasto'])->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'tipo']),
            'centros' => CentroCosto::where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function guardarPresupuesto(Request $request)
    {
        $empresa = app(Tenancy::class)->id();
        $d = $request->validate([
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'cuenta_id' => ['required', 'integer', Rule::exists('cuentas_contables', 'id')->where('empresa_id', $empresa)->whereIn('tipo', ['ingreso', 'gasto'])],
            'centro_costo_id' => ['required', 'integer', Rule::exists('centros_costo', 'id')->where('empresa_id', $empresa)],
            'montos' => ['required', 'array', 'size:12'],
            'montos.*' => ['required', 'integer', 'min:0', 'max:100000000000'],
        ]);
        $p = Presupuesto::updateOrCreate(['anio' => $d['anio'], 'cuenta_id' => $d['cuenta_id'], 'centro_costo_id' => $d['centro_costo_id']],
            ['montos' => array_map('intval', array_values($d['montos'])), 'editado_por' => $request->user()->id]);

        return back()->with('exito', 'Presupuesto guardado: $'.number_format($p->acumulado(), 0, ',', '.').' en el año.');
    }

    public function eliminarPresupuesto(Presupuesto $presupuesto)
    {
        $presupuesto->delete();

        return back()->with('exito', 'Línea de presupuesto eliminada.');
    }

    public function antiguedad(Request $request, Reportes $reportes)
    {
        $corte = $request->date('corte')?->toDateString() ?? now()->toDateString();
        $filas = $reportes->antiguedad($corte);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('reportes.antiguedad-de-deuda.exportar'), 403);

            return Csv::descargar("antiguedad-deuda-{$corte}", array_merge(['RUT', 'Acreedor', 'Documentos'], array_values(Reportes::TRAMOS), ['Total']),
                $filas->map(fn ($f) => array_merge([$f['rut'], $f['nombre'], $f['documentos']], array_map(fn ($t) => $f[$t], array_keys(Reportes::TRAMOS)), [$f['total']])));
        }
        $totales = ['total' => (int) $filas->sum('total')];
        foreach (array_keys(Reportes::TRAMOS) as $t) {
            $totales[$t] = (int) $filas->sum($t);
        }

        return Inertia::render('Reportes/Antiguedad', ['filas' => $filas, 'totales' => $totales, 'tramos' => Reportes::TRAMOS, 'corte' => $corte]);
    }

    public function cuadratura(Request $request, Reportes $reportes)
    {
        $mes = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->input('mes')) ? $request->input('mes') : now()->subMonthNoOverflow()->format('Y-m');
        $r = $reportes->cuadraturaRcv($mes);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('reportes.cuadratura-rcv.exportar'), 403);
            $filas = collect($r['rcv_sin_contabilizar'])->map(fn ($f) => ['En el RCV sin contabilizar'] + [1 => $f['tipo'], $f['folio'], $f['rut'], $f['razon_social'], $f['total']])
                ->merge(collect($r['fuera_del_rcv'])->map(fn ($f) => ['Fuera del RCV'] + [1 => $f['tipo'], $f['folio'], $f['rut'], $f['razon_social'], $f['total']]));

            return Csv::descargar("cuadratura-rcv-{$mes}", ['Situación', 'Tipo', 'Folio', 'RUT', 'Razón social', 'Total'], $filas);
        }

        return Inertia::render('Reportes/CuadraturaRcv', $r + ['mes' => $mes]);
    }
}
