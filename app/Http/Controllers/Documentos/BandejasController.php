<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Documentos\Imputacion;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Support\Exportacion\Csv;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Bandeja por imputar, respuestas al SII y libro de compras. */
class BandejasController extends Controller
{
    public function porImputar(Request $request, Imputacion $imputacion)
    {
        $vista = in_array($request->input('vista'), ['pendiente', 'imputado', 'aprobado'], true) ? $request->input('vista') : 'pendiente';
        $q = DocumentoCompra::query()->with(['tercero:id,rut,razon_social,cuenta_gasto_id,centro_costo_id', 'imputador:id,name', 'imputaciones.cuenta:id,codigo,nombre', 'imputaciones.centroCosto:id,codigo'])
            ->where('estado_imputacion', $vista)
            ->where('estado_pago', '!=', 'nulo')->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
            ->when($request->string('buscar')->trim()->value(), fn ($q, $b) => $q->where(fn ($q) => $q->whereHas('tercero', fn ($t) => $t->where('razon_social', 'ilike', "%{$b}%")->orWhere('rut', 'ilike', "%{$b}%"))
                ->when(ctype_digit($b) && strlen($b) <= 18, fn ($q) => $q->orWhere('folio', (int) $b))))
            ->when($request->input('categoria'), fn ($q, $c) => $q->where('categoria', $c))
            ->when($request->input('mes'), fn ($q, $m) => preg_match('/^\d{4}-\d{2}$/', $m) ? $q->whereRaw("to_char(fecha_emision, 'YYYY-MM') = ?", [$m]) : $q)
            ->orderByDesc('fecha_emision')->orderByDesc('id');

        $contar = fn (string $estado) => DocumentoCompra::where('estado_imputacion', $estado)->where('estado_pago', '!=', 'nulo')->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)->count();
        $cuentas = CuentaContable::get(['id', 'codigo', 'nombre'])->keyBy('id');
        $centros = CentroCosto::pluck('codigo', 'id');
        $yo = $request->user()->id;

        return Inertia::render('Documentos/PorImputar', [
            'documentos' => $q->paginate(30)->withQueryString()->through(function (DocumentoCompra $d) use ($imputacion, $cuentas, $centros, $yo) {
                $lineas = $d->estado_imputacion === 'pendiente' ? $imputacion->sugerencia($d) : $d->imputaciones->map(fn ($l) => ['cuenta_id' => $l->cuenta_id, 'centro_costo_id' => $l->centro_costo_id, 'monto' => $l->monto])->all();

                return [
                    'id' => $d->id, 'rut' => $d->tercero?->rut, 'razon_social' => $d->tercero?->razon_social,
                    'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte], 'folio' => $d->folio, 'fecha_emision' => $d->fecha_emision?->format('Y-m-d'),
                    'monto_total' => ($d->tipo_dte === 61 ? -1 : 1) * $d->monto_total, 'costo' => $d->costo(), 'montos_estimados' => $d->montosEstimados(),
                    'categoria' => $d->categoria, 'motivo_rechazo' => $d->motivo_rechazo, 'imputador' => $d->imputador?->name,
                    'imputado_por_mi' => $d->imputado_por === $yo,
                    'reparto' => collect($lineas)->map(fn ($l) => [
                        'cuenta' => ($c = $cuentas[$l['cuenta_id']] ?? null) ? "{$c->codigo} {$c->nombre}" : '—',
                        'centro' => $l['centro_costo_id'] ? ($centros[$l['centro_costo_id']] ?? null) : null,
                        'monto' => $l['monto'],
                    ])->all(),
                    'sugerido' => $d->estado_imputacion === 'pendiente' && $lineas !== [],
                ];
            }),
            'conteo' => ['pendiente' => $contar('pendiente'), 'imputado' => $contar('imputado'), 'aprobado' => $contar('aprobado')],
            'vista' => $vista,
            'filtros' => $request->only('buscar', 'categoria', 'mes'),
            'categorias' => DocumentoCompra::whereNotNull('categoria')->distinct()->orderBy('categoria')->pluck('categoria'),
            'umbral' => (int) app(Parametros::class)->valor('aprobaciones.imputacion_monto'),
        ]);
    }

    /** Imputa en bloque los documentos elegidos con su sugerencia. */
    public function masivo(Request $request, Imputacion $imputacion)
    {
        $datos = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer']]);
        $r = $imputacion->imputarConSugerencia($datos['ids'], $request->user());
        $porAprobar = $r['imputados'] - $r['contabilizados'];

        return back()->with('exito', "{$r['imputados']} documentos imputados: {$r['contabilizados']} contabilizados"
            .($porAprobar ? " y {$porAprobar} esperando aprobación" : '').'.'
            .($r['sin_sugerencia'] ? " {$r['sin_sugerencia']} sin sugerencia quedaron en la bandeja." : ''));
    }

    public function reclamos(Request $request)
    {
        $q = DocumentoCompra::query()->with('tercero:id,rut,razon_social')->whereNotNull('fecha_recepcion');
        $vista = $request->input('vista') === 'respondidos' ? 'respondidos' : 'en_plazo';
        $vista === 'en_plazo'
            ? $q->where('estado_sii', 'sin_accion')->where('fecha_recepcion', '>=', now()->subDays(DocumentoCompra::PLAZO_RECLAMO_DIAS)->toDateString())->orderBy('fecha_recepcion')
            : $q->where('estado_sii', '!=', 'sin_accion')->orderByDesc('reclamo_at');

        return Inertia::render('Documentos/Reclamos', [
            'documentos' => $q->paginate(30)->withQueryString()->through(fn (DocumentoCompra $d) => [
                'id' => $d->id, 'rut' => $d->tercero?->rut, 'razon_social' => $d->tercero?->razon_social,
                'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte], 'folio' => $d->folio, 'monto_total' => $d->monto_total,
                'fecha_recepcion' => $d->fecha_recepcion?->format('Y-m-d'), 'plazo' => $d->plazoReclamo(),
                'dias' => now()->startOfDay()->diffInDays($d->fecha_recepcion->copy()->addDays(DocumentoCompra::PLAZO_RECLAMO_DIAS), false),
                'estado_sii' => $d->estado_sii, 'reclamo_codigo' => $d->reclamo_codigo, 'reclamo_at' => $d->reclamo_at?->toIso8601String(),
            ]),
            'vista' => $vista,
            'reclamos' => DocumentoCompra::RECLAMOS,
        ]);
    }

    /** Libro de compras del mes (período por fecha de recepción en el SII o, si no la hay, de emisión). */
    public function libro(Request $request)
    {
        $mes = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('mes')) ? $request->input('mes') : now()->format('Y-m');
        $q = DocumentoCompra::query()->with('tercero:id,rut,razon_social')
            ->where('estado_pago', '!=', 'nulo')->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
            ->whereRaw("to_char(coalesce(fecha_recepcion, fecha_emision), 'YYYY-MM') = ?", [$mes])
            ->orderBy('tipo_dte')->orderBy('fecha_emision')->orderBy('folio');
        $filas = $q->get()->map(function (DocumentoCompra $d) {
            $s = $d->signo();
            $est = $d->montosEstimados();

            return [
                'id' => $d->id, 'tipo_dte' => $d->tipo_dte, 'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte], 'folio' => $d->folio,
                'fecha' => $d->fecha_emision?->format('Y-m-d'), 'rut' => $d->tercero?->rut, 'razon_social' => $d->tercero?->razon_social,
                'exento' => $s * ($est ? ($d->ivaCredito() ? 0 : $d->monto_total) : (int) $d->monto_exento),
                'neto' => $s * ($est ? ($d->ivaCredito() ? $d->costo() : 0) : (int) $d->monto_neto),
                'iva' => $s * $d->ivaCredito(),
                'iva_no_recuperable' => $s * (int) $d->iva_no_recuperable,
                'total' => $s * $d->monto_total,
                'estimado' => $est, 'en_rcv' => $d->en_rcv,
            ];
        });

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('documentos.libro-de-compras.exportar'), 403);

            return Csv::descargar("libro-de-compras-{$mes}", ['Tipo', 'Folio', 'Fecha', 'RUT', 'Razón social', 'Exento', 'Neto', 'IVA recuperable', 'IVA no recuperable', 'Total', 'IVA estimado', 'En RCV'],
                $filas->map(fn ($f) => [$f['tipo'], $f['folio'], $f['fecha'], $f['rut'], $f['razon_social'], $f['exento'], $f['neto'], $f['iva'], $f['iva_no_recuperable'], $f['total'], $f['estimado'], $f['en_rcv']]));
        }

        $resumen = $filas->groupBy('tipo_dte')->map(fn ($g, $t) => [
            'tipo' => DocumentoCompra::TIPOS[$t], 'cantidad' => $g->count(),
            'exento' => $g->sum('exento'), 'neto' => $g->sum('neto'), 'iva' => $g->sum('iva'), 'iva_no_recuperable' => $g->sum('iva_no_recuperable'), 'total' => $g->sum('total'),
        ])->values();

        return Inertia::render('Documentos/LibroCompras', [
            'mes' => $mes,
            'filas' => $filas->values(),
            'resumen' => $resumen,
            'totales' => ['exento' => $filas->sum('exento'), 'neto' => $filas->sum('neto'), 'iva' => $filas->sum('iva'), 'iva_no_recuperable' => $filas->sum('iva_no_recuperable'), 'total' => $filas->sum('total')],
            'estimados' => $filas->where('estimado', true)->count(),
            'fuera_de_rcv' => $filas->where('en_rcv', false)->count(),
        ]);
    }
}
