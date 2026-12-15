<?php

namespace App\Http\Controllers\Acreedores;

use App\Http\Controllers\Controller;
use App\Modules\Acreedores\Honorarios;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use App\Support\Exportacion\Csv;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Acreedores → Boletas de honorarios. */
class HonorariosController extends Controller
{
    public function index(Request $request)
    {
        $mes = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('mes')) ? $request->input('mes') : null;
        $q = BoletaHonorarios::with(['tercero:id,rut,razon_social', 'cuenta:id,codigo,nombre', 'centroCosto:id,codigo', 'creador:id,name'])
            ->when($mes, fn ($q) => $q->whereRaw("to_char(fecha, 'YYYY-MM') = ?", [$mes]))
            ->when($request->input('estado'), fn ($q, $e) => $q->where('estado', $e))
            ->when($request->string('buscar')->trim()->value(), fn ($q, $b) => $q->whereHas('tercero', fn ($t) => $t->where('razon_social', 'ilike', "%{$b}%")->orWhere('rut', 'ilike', "%{$b}%")))
            ->orderByDesc('fecha')->orderByDesc('id');

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('acreedores.honorarios.exportar'), 403);

            return Csv::descargar('boletas-de-honorarios', ['N°', 'Fecha', 'RUT', 'Prestador', 'Bruto', 'Tasa', 'Retención', 'Líquido', 'Retiene', 'Cuenta', 'Centro', 'Estado'],
                $q->get()->map(fn (BoletaHonorarios $b) => [$b->numero, $b->fecha->format('Y-m-d'), $b->tercero?->rut, $b->tercero?->razon_social, $b->monto_bruto, $b->tasa_retencion,
                    $b->retencion, $b->liquido, $b->retiene, $b->cuenta?->codigo, $b->centroCosto?->codigo, BoletaHonorarios::ESTADOS[$b->estado]]));
        }

        $totales = (clone $q)->where('estado', 'contabilizada')->reorder()->toBase()->selectRaw('coalesce(sum(monto_bruto),0) bruto, coalesce(sum(retencion),0) retencion, coalesce(sum(liquido),0) liquido')->first();

        return Inertia::render('Acreedores/Honorarios', [
            'boletas' => $q->paginate(30)->withQueryString()->through(fn (BoletaHonorarios $b) => [
                'id' => $b->id, 'numero' => $b->numero, 'fecha' => $b->fecha->format('Y-m-d'), 'rut' => $b->tercero?->rut, 'prestador' => $b->tercero?->razon_social,
                'monto_bruto' => $b->monto_bruto, 'tasa_retencion' => $b->tasa_retencion, 'retencion' => $b->retencion, 'liquido' => $b->liquido, 'retiene' => $b->retiene,
                'cuenta' => $b->cuenta ? "{$b->cuenta->codigo} {$b->cuenta->nombre}" : null, 'centro' => $b->centroCosto?->codigo,
                'estado' => $b->estado, 'creador' => $b->creador?->name, 'creado_por_mi' => $b->creado_por === $request->user()->id, 'asiento_id' => $b->asiento_id,
            ]),
            'totales' => ['bruto' => (int) $totales->bruto, 'retencion' => (int) $totales->retencion, 'liquido' => (int) $totales->liquido],
            'filtros' => $request->only('mes', 'estado', 'buscar'),
            'estados' => BoletaHonorarios::ESTADOS,
            'tasa' => (float) app(Parametros::class)->valor('tributario.retencion_honorarios_pct'),
            'prestadores' => Tercero::where('activo', true)->orderByRaw("tipo = 'honorarios' DESC")->orderBy('razon_social')->get(['id', 'rut', 'razon_social', 'tipo', 'cuenta_gasto_id', 'centro_costo_id']),
            'cuentas' => CuentaContable::where('activa', true)->where('tipo', 'gasto')->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'clave']),
            'centros' => CentroCosto::where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    public function store(Request $request, Honorarios $servicio)
    {
        $empresa = app(Tenancy::class)->id();
        $d = $request->validate([
            'tercero_id' => ['required', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresa)->whereNull('deleted_at')],
            'numero' => ['required', 'integer', 'min:1', Rule::unique('boletas_honorarios')->where('empresa_id', $empresa)->where('tercero_id', $request->integer('tercero_id'))],
            'fecha' => ['required', 'date', 'before_or_equal:today'],
            'monto_bruto' => ['required', 'integer', 'min:1', 'max:10000000000'],
            'retiene' => ['required', Rule::in(['receptor', 'emisor'])],
            'cuenta_id' => ['required', 'integer', Rule::exists('cuentas_contables', 'id')->where('empresa_id', $empresa)->where('tipo', 'gasto')->where('activa', true)],
            'centro_costo_id' => ['required', 'integer', Rule::exists('centros_costo', 'id')->where('empresa_id', $empresa)->where('activo', true)],
            'glosa' => ['nullable', 'string', 'max:200'],
        ]);
        $b = $servicio->registrar($d, $request->user());

        return back()->with('exito', $b->estado === 'contabilizada' ? 'Boleta registrada y contabilizada.' : 'Boleta registrada: supera el monto del mantenedor de aprobaciones y espera la aprobación de otra persona.');
    }

    public function aprobar(Request $request, BoletaHonorarios $boleta, Honorarios $servicio)
    {
        $servicio->aprobar($boleta, $request->user());

        return back()->with('exito', 'Boleta aprobada y contabilizada.');
    }

    public function anular(Request $request, BoletaHonorarios $boleta, Honorarios $servicio)
    {
        $servicio->anular($boleta, $request->user(), (string) $request->input('motivo'));

        return back()->with('exito', 'Boleta anulada.');
    }

    public function importar(Request $request, Honorarios $servicio)
    {
        $request->validate(['archivo' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx']]);
        $f = $request->file('archivo');
        try {
            $r = $servicio->importar($f->getRealPath(), $f->getClientOriginalName(), $request->user());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
        $respuesta = back()->with('exito', "Boletas cargadas: {$r['nuevas']} nuevas, {$r['existentes']} ya estaban, {$r['anuladas']} anuladas en el SII"
            .($r['prestadores_nuevos'] ? " y {$r['prestadores_nuevos']} prestadores nuevos" : '').'.');
        if ($r['omitidas']) {
            $respuesta->with('aviso', count($r['omitidas']).' filas omitidas: '.implode(' ', array_slice($r['omitidas'], 0, 5)));
        }

        return $respuesta;
    }
}
