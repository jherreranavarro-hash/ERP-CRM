<?php

namespace App\Http\Controllers\Acreedores;

use App\Http\Controllers\Controller;
use App\Modules\Acreedores\Impuestos;
use App\Modules\Acreedores\Models\ObligacionFiscal;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Acreedores → Impuestos y cotizaciones. */
class ImpuestosController extends Controller
{
    public function index(Request $request, Impuestos $impuestos)
    {
        $periodo = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('periodo')) ? $request->input('periodo') : now()->subMonthNoOverflow()->format('Y-m');
        $f29 = ObligacionFiscal::where(['tipo' => 'f29', 'periodo' => $periodo])->first();
        $debito = $request->has('iva_debito') ? max(0, $request->integer('iva_debito')) : (int) ($f29?->detalle['iva_debito'] ?? 0);
        $base = $request->has('base_ppm') ? max(0, $request->integer('base_ppm')) : (int) ($f29?->detalle['base_ppm'] ?? 0);
        $remanente = $request->has('remanente_anterior') ? max(0, $request->integer('remanente_anterior')) : (int) ($f29?->detalle['remanente_anterior'] ?? 0);

        return Inertia::render('Acreedores/Impuestos', [
            'obligaciones' => ObligacionFiscal::orderByRaw("CASE estado WHEN 'pendiente' THEN 0 ELSE 1 END")->orderBy('vencimiento')->limit(200)->get()
                ->map(fn (ObligacionFiscal $f) => $f->only(['id', 'tipo', 'periodo', 'descripcion', 'monto', 'estado']) + [
                    'vencimiento' => $f->vencimiento->format('Y-m-d'), 'pagado_el' => $f->pagado_el?->format('Y-m-d'),
                    'vencida' => $f->estado === 'pendiente' && $f->vencimiento->isPast() && ! $f->vencimiento->isToday(),
                ]),
            'periodo' => $periodo,
            'propuesta' => $impuestos->propuestaF29($periodo, $debito, $base, $remanente),
            'f29' => $f29 ? ['id' => $f29->id, 'estado' => $f29->estado, 'monto' => $f29->monto] : null,
            'vencimiento_f29' => $impuestos->vencimientoSugerido('f29', $periodo),
            'vencimiento_cotizaciones' => $impuestos->vencimientoSugerido('cotizaciones', $periodo),
            'tipos' => ObligacionFiscal::TIPOS,
            'cuentasBancarias' => \App\Modules\Finanzas\Models\CuentaBancaria::where('activa', true)->orderBy('banco')->get(['id', 'banco', 'numero', 'nombre']),
        ]);
    }

    public function f29(Request $request, Impuestos $impuestos)
    {
        $d = $request->validate([
            'periodo' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'iva_debito' => ['required', 'integer', 'min:0'],
            'base_ppm' => ['required', 'integer', 'min:0'],
            'remanente_anterior' => ['required', 'integer', 'min:0'],
        ]);
        $f = $impuestos->guardarF29($d['periodo'], $d['iva_debito'], $d['base_ppm'], $d['remanente_anterior'], $request->user());

        return back()->with('exito', "F29 de {$d['periodo']} guardado por $".number_format($f->monto, 0, ',', '.').'.');
    }

    public function store(Request $request, Impuestos $impuestos)
    {
        $d = $request->validate([
            'tipo' => ['required', Rule::in(array_diff(array_keys(ObligacionFiscal::TIPOS), ['f29']))],
            'periodo' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'descripcion' => ['nullable', 'string', 'max:200'],
            'monto' => ['required', 'integer', 'min:0', 'max:100000000000'],
            'vencimiento' => ['nullable', 'date'],
        ]);
        if ($d['tipo'] === 'cotizaciones' && ObligacionFiscal::where(['tipo' => 'cotizaciones', 'periodo' => $d['periodo']])->exists()) {
            throw ValidationException::withMessages(['periodo' => "Ya hay cotizaciones registradas para {$d['periodo']}."]);
        }
        ObligacionFiscal::create($d + ['vencimiento' => $d['vencimiento'] ?? $impuestos->vencimientoSugerido($d['tipo'], $d['periodo']), 'creado_por' => $request->user()->id]);

        return back()->with('exito', 'Obligación registrada.');
    }

    public function pagar(Request $request, ObligacionFiscal $obligacion, Impuestos $impuestos)
    {
        $d = $request->validate(['fecha' => ['required', 'date', 'before_or_equal:today'], 'cuenta_bancaria_id' => ['nullable', 'integer']]);
        $impuestos->pagar($obligacion, $d['fecha'], $request->user(), $d['cuenta_bancaria_id'] ?? null);

        return back()->with('exito', 'Marcado como pagado.');
    }

    public function destroy(ObligacionFiscal $obligacion)
    {
        if ($obligacion->estado === 'pagado') {
            throw ValidationException::withMessages(['obligacion' => 'Una obligación pagada no se elimina.']);
        }
        $obligacion->delete();

        return back()->with('exito', 'Obligación eliminada.');
    }
}
