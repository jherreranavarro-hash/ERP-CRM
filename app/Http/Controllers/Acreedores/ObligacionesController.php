<?php

namespace App\Http\Controllers\Acreedores;

use App\Http\Controllers\Controller;
use App\Modules\Acreedores\Models\Obligacion;
use App\Modules\Acreedores\Models\ObligacionCuota;
use App\Modules\Acreedores\Obligaciones;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/** Acreedores → Préstamos y leasing. */
class ObligacionesController extends Controller
{
    public function index(Request $request)
    {
        $obligaciones = Obligacion::with(['tercero:id,rut,razon_social', 'centroCosto:id,codigo'])
            ->withSum(['tablaCuotas as saldo_capital' => fn ($q) => $q->where('estado', 'pendiente')], 'capital')
            ->withMin(['tablaCuotas as proximo_vencimiento' => fn ($q) => $q->where('estado', 'pendiente')], 'vencimiento')
            ->when($request->input('estado'), fn ($q, $e) => $q->where('estado', $e))
            ->orderByRaw("CASE estado WHEN 'borrador' THEN 0 WHEN 'vigente' THEN 1 ELSE 2 END")->orderBy('primera_cuota')
            ->get();

        return Inertia::render('Acreedores/Obligaciones', [
            'obligaciones' => $obligaciones->map(fn (Obligacion $o) => [
                'id' => $o->id, 'tipo' => $o->tipo, 'numero_contrato' => $o->numero_contrato, 'descripcion' => $o->descripcion,
                'acreedor' => $o->tercero?->razon_social, 'rut' => $o->tercero?->rut, 'centro' => $o->centroCosto?->codigo,
                'monto_capital' => $o->monto_capital, 'tasa_mensual' => $o->tasa_mensual, 'cuotas' => $o->cuotas, 'cuota_fija' => $o->cuota_fija,
                'saldo_capital' => (int) $o->saldo_capital, 'proximo_vencimiento' => $o->proximo_vencimiento, 'estado' => $o->estado,
            ]),
            'resumen' => [
                'saldo' => (int) ObligacionCuota::whereHas('obligacion', fn ($q) => $q->where('estado', 'vigente'))->where('estado', 'pendiente')->sum('capital'),
                'vence_30' => (int) ObligacionCuota::whereHas('obligacion', fn ($q) => $q->where('estado', 'vigente'))->where('estado', 'pendiente')
                    ->where('vencimiento', '<=', now()->addDays(30)->toDateString())->sum('total'),
                'por_aprobar' => Obligacion::where('estado', 'borrador')->count(),
            ],
            'filtros' => $request->only('estado'),
            'tipos' => Obligacion::TIPOS,
            'estados' => Obligacion::ESTADOS,
            'acreedores' => Tercero::where('activo', true)->whereIn('tipo', ['acreedor', 'proveedor'])->orderByRaw("tipo = 'acreedor' DESC")->orderBy('razon_social')->get(['id', 'rut', 'razon_social', 'tipo']),
            'centros' => CentroCosto::where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    /** Vista previa de la tabla de cuotas (sin guardar). */
    public function simular(Request $request, Obligaciones $servicio)
    {
        $d = $this->validar($request, simular: true);

        return response()->json($servicio->tabla((int) $d['monto_capital'], (float) $d['tasa_mensual'], (int) $d['cuotas'], $d['primera_cuota'], $d['tipo'] === 'leasing'));
    }

    public function store(Request $request, Obligaciones $servicio)
    {
        $o = $servicio->crear($this->validar($request), $request->user());

        return redirect("/acreedores/obligaciones/{$o->id}")->with('exito', 'Obligación registrada. Otra persona debe aprobarla para que quede vigente y se contabilice.');
    }

    public function show(Request $request, Obligacion $obligacion)
    {
        $o = $obligacion->load(['tercero', 'centroCosto:id,codigo,nombre', 'tablaCuotas', 'creador:id,name', 'aprobador:id,name']);

        return Inertia::render('Acreedores/Obligacion', [
            'obligacion' => [
                'id' => $o->id, 'tipo' => $o->tipo, 'numero_contrato' => $o->numero_contrato, 'descripcion' => $o->descripcion,
                'acreedor' => $o->tercero?->razon_social, 'rut' => $o->tercero?->rut, 'centro' => $o->centroCosto ? "{$o->centroCosto->codigo} {$o->centroCosto->nombre}" : null,
                'monto_capital' => $o->monto_capital, 'tasa_mensual' => $o->tasa_mensual, 'cuotas' => $o->cuotas, 'cuota_fija' => $o->cuota_fija, 'afecta_iva' => $o->afecta_iva,
                'fecha_desembolso' => $o->fecha_desembolso->format('Y-m-d'), 'estado' => $o->estado,
                'creador' => $o->creador?->name, 'aprobador' => $o->aprobador?->name, 'aprobado_at' => $o->aprobado_at?->toIso8601String(),
                'creado_por_mi' => $o->creado_por === $request->user()->id, 'asiento_id' => $o->asiento_id,
            ],
            'cuotas' => $o->tablaCuotas->map(fn (ObligacionCuota $c) => $c->only(['id', 'numero', 'capital', 'interes', 'iva', 'total', 'saldo', 'estado', 'asiento_id']) + [
                'vencimiento' => $c->vencimiento->format('Y-m-d'), 'pagada_el' => $c->pagada_el?->format('Y-m-d'),
            ]),
            'estados' => Obligacion::ESTADOS,
            'tipos' => Obligacion::TIPOS,
        ]);
    }

    public function aprobar(Request $request, Obligacion $obligacion, Obligaciones $servicio)
    {
        $servicio->aprobar($obligacion, $request->user());

        return back()->with('exito', 'Obligación aprobada y contabilizada.');
    }

    public function anular(Request $request, Obligacion $obligacion, Obligaciones $servicio)
    {
        $servicio->anular($obligacion, $request->user());

        return back()->with('exito', 'Obligación anulada.');
    }

    public function pagarCuota(Request $request, ObligacionCuota $cuota, Obligaciones $servicio)
    {
        $d = $request->validate(['fecha' => ['required', 'date', 'before_or_equal:today']]);
        $c = $servicio->pagarCuota($cuota, $d['fecha'], $request->user());

        return back()->with('exito', "Cuota N° {$c->numero} pagada y contabilizada.");
    }

    public function reversarCuota(Request $request, ObligacionCuota $cuota, Obligaciones $servicio)
    {
        $c = $servicio->reversarCuota($cuota, $request->user(), (string) $request->input('motivo'));

        return back()->with('exito', "Pago de la cuota N° {$c->numero} reversado.");
    }

    private function validar(Request $request, bool $simular = false): array
    {
        $empresa = app(Tenancy::class)->id();

        return $request->validate(($simular ? [] : [
            'tercero_id' => ['required', 'integer', Rule::exists('terceros', 'id')->where('empresa_id', $empresa)->whereNull('deleted_at')],
            'numero_contrato' => ['required', 'string', 'max:40', Rule::unique('obligaciones')->where('empresa_id', $empresa)->where('tercero_id', $request->integer('tercero_id'))],
            'descripcion' => ['nullable', 'string', 'max:200'],
            'fecha_desembolso' => ['required', 'date'],
            'centro_costo_id' => ['required', 'integer', Rule::exists('centros_costo', 'id')->where('empresa_id', $empresa)->where('activo', true)],
        ]) + [
            'tipo' => ['required', Rule::in(array_keys(Obligacion::TIPOS))],
            'monto_capital' => ['required', 'integer', 'min:1', 'max:100000000000'],
            'tasa_mensual' => ['required', 'numeric', 'min:0', 'max:10'],
            'cuotas' => ['required', 'integer', 'min:1', 'max:360'],
            'primera_cuota' => array_merge(['required', 'date'], $simular ? [] : ['after_or_equal:fecha_desembolso']),
        ]);
    }
}
