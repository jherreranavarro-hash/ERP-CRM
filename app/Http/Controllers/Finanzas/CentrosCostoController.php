<?php

namespace App\Http\Controllers\Finanzas;

use App\Http\Controllers\Controller;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Support\Exportacion\Csv;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Finanzas → Unidades de negocio y centros de costo: mantenedor y resultado
 * (ingresos y gastos) por centro y por unidad en un período.
 */
class CentrosCostoController extends Controller
{
    public function index(Request $request)
    {
        $desde = CarbonImmutable::parse($request->input('desde', now()->startOfMonth()->toDateString()))->toDateString();
        $hasta = CarbonImmutable::parse($request->input('hasta', now()->toDateString()))->toDateString();

        // Ingresos y gastos por centro (las líneas sin centro quedan en "Sin asignar").
        $filas = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')
            ->where('l.empresa_id', app(Tenancy::class)->id())->whereBetween('a.fecha', [$desde, $hasta])->whereIn('c.tipo', ['ingreso', 'gasto'])
            ->groupBy('l.centro_costo_id', 'c.tipo')->selectRaw('l.centro_costo_id, c.tipo, sum(l.haber - l.debe) as neto')->get();
        $montos = function (?int $id) use ($filas) {
            $ingresos = (int) $filas->where('centro_costo_id', $id)->where('tipo', 'ingreso')->sum('neto');
            $gastos = (int) -$filas->where('centro_costo_id', $id)->where('tipo', 'gasto')->sum('neto');

            return ['ingresos' => $ingresos, 'gastos' => $gastos, 'resultado' => $ingresos - $gastos];
        };

        $unidades = UnidadNegocio::with(['centros' => fn ($q) => $q->orderBy('codigo')])->orderBy('codigo')->get()->map(function (UnidadNegocio $u) use ($montos) {
            $centros = $u->centros->map(fn (CentroCosto $c) => $c->only(['id', 'codigo', 'nombre', 'responsable', 'unidad_negocio_id', 'activo']) + $montos($c->id));

            return $u->only(['id', 'codigo', 'nombre', 'activa']) + [
                'centros' => $centros->values(),
                'ingresos' => $centros->sum('ingresos'), 'gastos' => $centros->sum('gastos'), 'resultado' => $centros->sum('resultado'),
            ];
        });
        $sinAsignar = $montos(null);

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('finanzas.centro-de-costos.exportar'), 403);
            $filasCsv = $unidades->flatMap(fn ($u) => collect($u['centros'])->map(fn ($c) => [$u['codigo'], $u['nombre'], $c['codigo'], $c['nombre'], $c['ingresos'], $c['gastos'], $c['resultado']]))
                ->push(['', '', '', 'Sin asignar', $sinAsignar['ingresos'], $sinAsignar['gastos'], $sinAsignar['resultado']]);

            return Csv::descargar("centros-de-costo-{$desde}-{$hasta}", ['Unidad', 'Nombre unidad', 'Centro', 'Nombre centro', 'Ingresos', 'Gastos', 'Resultado'], $filasCsv);
        }

        return Inertia::render('Finanzas/CentrosCosto', [
            'unidades' => $unidades->values(),
            'sinAsignar' => $sinAsignar,
            'filtros' => ['desde' => $desde, 'hasta' => $hasta],
        ]);
    }

    public function storeUnidad(Request $request)
    {
        UnidadNegocio::create($this->validarUnidad($request));

        return back()->with('exito', 'Unidad de negocio creada.');
    }

    public function updateUnidad(Request $request, UnidadNegocio $unidad)
    {
        $d = $this->validarUnidad($request, $unidad);
        if (! ($d['activa'] ?? true) && $unidad->centros()->where('activo', true)->exists()) {
            return back()->withErrors(['activa' => 'Desactiva primero sus centros de costo.']);
        }
        $unidad->update($d);

        return back()->with('exito', 'Unidad de negocio actualizada.');
    }

    public function store(Request $request)
    {
        CentroCosto::create($this->validar($request));

        return back()->with('exito', 'Centro de costo creado.');
    }

    public function update(Request $request, CentroCosto $centro)
    {
        $d = $this->validar($request, $centro);
        // Con movimientos, el centro no cambia de unidad: alteraría el resultado de períodos pasados.
        if ((int) $d['unidad_negocio_id'] !== $centro->unidad_negocio_id && DB::table('asiento_lineas')->where('centro_costo_id', $centro->id)->exists()) {
            return back()->withErrors(['unidad_negocio_id' => 'El centro ya tiene movimientos: no puede cambiar de unidad. Crea uno nuevo.']);
        }
        $centro->update($d);

        return back()->with('exito', 'Centro de costo actualizado.');
    }

    private function validarUnidad(Request $request, ?UnidadNegocio $u = null): array
    {
        $request->merge(['codigo' => mb_strtoupper(trim((string) $request->input('codigo')))]);

        return $request->validate([
            'codigo' => ['required', 'string', 'max:10', 'regex:/^[A-Z0-9]+$/', Rule::unique('unidades_negocio')->where('empresa_id', app(Tenancy::class)->id())->ignore($u?->id)],
            'nombre' => ['required', 'string', 'max:100'],
            'activa' => ['boolean'],
        ], ['codigo.regex' => 'El código usa solo letras y números, sin espacios (ej. SRV).']);
    }

    private function validar(Request $request, ?CentroCosto $c = null): array
    {
        $empresa = app(Tenancy::class)->id();
        $request->merge(['codigo' => mb_strtoupper(trim((string) $request->input('codigo')))]);
        $d = $request->validate([
            'unidad_negocio_id' => ['required', 'integer', Rule::exists('unidades_negocio', 'id')->where('empresa_id', $empresa)->where('activa', true)],
            'codigo' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', Rule::unique('centros_costo')->where('empresa_id', $empresa)->ignore($c?->id)],
            'nombre' => ['required', 'string', 'max:100'],
            'responsable' => ['nullable', 'string', 'max:100'],
            'activo' => ['boolean'],
        ], ['codigo.regex' => 'El código usa letras, números y guiones (ej. SRV-OPS).']);
        // El código lleva el prefijo de su unidad, para que no se confundan entre unidades.
        $prefijo = UnidadNegocio::find($d['unidad_negocio_id'])->codigo.'-';
        if (! str_starts_with($d['codigo'], $prefijo)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['codigo' => "El código debe empezar con {$prefijo} (prefijo de la unidad)."]);
        }

        return $d;
    }
}
