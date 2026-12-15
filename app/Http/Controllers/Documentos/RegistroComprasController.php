<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\ImportadorPlanillaPagos;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Support\Exportacion\Csv;
use App\Support\Rut;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Documentos → Registro de compras: todo documento recibido de proveedores con su
 * estado de pago e imputación sugerida. Se alimenta por carga de la planilla de
 * pagos (y en la fase 2 por el RCV y los XML del SII).
 */
class RegistroComprasController extends Controller
{
    /** Estados que todavía son deuda con el proveedor. */
    private const ADEUDADOS = ['pendiente', 'en_nomina', 'revisar'];

    public function index(Request $request)
    {
        $q = $this->filtrar(DocumentoCompra::query()->with(['tercero:id,rut,razon_social', 'cuentaGasto:id,codigo,nombre', 'centroCosto:id,codigo']), $request)
            ->orderByDesc('fecha_emision')->orderByDesc('id');

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('documentos.registro-de-compras.exportar'), 403);

            return Csv::descargar('registro-de-compras', ['RUT', 'Razón social', 'Tipo', 'Folio', 'Emisión', 'Vencimiento', 'Monto', 'Estado de pago', 'Medio', 'Nómina', 'Categoría', 'Tipo de servicio', 'Cuenta', 'Centro de costo', 'Observación'],
                $q->get()->map(fn (DocumentoCompra $d) => [$d->tercero?->rut, $d->tercero?->razon_social, DocumentoCompra::TIPOS[$d->tipo_dte], $d->folio,
                    $d->fecha_emision?->format('Y-m-d'), $d->fecha_vencimiento?->format('Y-m-d'), $d->signo() * $d->monto_total, DocumentoCompra::ESTADOS[$d->estado_pago],
                    $d->medio_pago ? DocumentoCompra::MEDIOS[$d->medio_pago] : null, $d->nomina, $d->categoria, $d->tipo_servicio, $d->cuentaGasto?->codigo, $d->centroCosto?->codigo, $d->observacion]));
        }

        $base = $this->filtrar(DocumentoCompra::query(), $request);
        $suma = fn (array $estados) => (int) (clone $base)->whereIn('estado_pago', $estados)
            ->sum(DB::raw('CASE WHEN tipo_dte = 61 THEN -monto_total ELSE monto_total END'));

        return Inertia::render('Documentos/RegistroCompras', [
            'documentos' => $q->paginate(30)->withQueryString()->through(fn (DocumentoCompra $d) => [
                'id' => $d->id,
                'rut' => $d->tercero?->rut,
                'razon_social' => $d->tercero?->razon_social,
                'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte],
                'es_nota_credito' => $d->tipo_dte === 61,
                'folio' => $d->folio,
                'fecha_emision' => $d->fecha_emision?->format('Y-m-d'),
                'fecha_vencimiento' => $d->fecha_vencimiento?->format('Y-m-d'),
                'monto' => $d->signo() * $d->monto_total,
                'estado_pago' => $d->estado_pago,
                'medio_pago' => $d->medio_pago ? DocumentoCompra::MEDIOS[$d->medio_pago] : null,
                'nomina' => $d->nomina,
                'categoria' => $d->categoria,
                'tipo_servicio' => $d->tipo_servicio,
                'cuenta' => $d->cuentaGasto ? "{$d->cuentaGasto->codigo} {$d->cuentaGasto->nombre}" : null,
                'centro' => $d->centroCosto?->codigo,
                'observacion' => $d->observacion,
            ]),
            'resumen' => [
                'adeudado' => $suma(self::ADEUDADOS),
                'en_nomina' => $suma(['en_nomina']),
                'pagado' => $suma(['pagado', 'neteado']),
                'por_revisar' => (clone $base)->where('estado_pago', 'revisar')->count(),
                'sin_imputar' => (clone $base)->whereNotIn('estado_pago', ['nulo'])->whereNull('cuenta_gasto_id')->count(),
            ],
            'filtros' => $request->only('buscar', 'estado', 'categoria', 'tipo', 'desde', 'hasta', 'sin_imputar'),
            'estados' => DocumentoCompra::ESTADOS,
            'tipos' => DocumentoCompra::TIPOS,
            'categorias' => DocumentoCompra::whereNotNull('categoria')->distinct()->orderBy('categoria')->pluck('categoria'),
            'centros' => CentroCosto::where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
        ]);
    }

    /** Carga la planilla de pago a proveedores (.xlsx) en la empresa activa. */
    public function importar(Request $request, ImportadorPlanillaPagos $importador)
    {
        $empresa = app(Tenancy::class)->id();
        $datos = $request->validate([
            'archivo' => ['required', 'file', 'max:10240', 'mimes:xlsx'],
            'centro_costo_id' => ['nullable', 'integer', Rule::exists('centros_costo', 'id')->where('empresa_id', $empresa)->where('activo', true)],
        ]);

        try {
            $r = $importador->importar($datos['archivo']->getRealPath(), $datos['centro_costo_id'] ?? null);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }

        $mensaje = "Planilla cargada: {$r['documentos_nuevos']} documentos nuevos, {$r['documentos_actualizados']} actualizados, {$r['sin_cambios']} sin cambios"
            .($r['proveedores_nuevos'] ? " y {$r['proveedores_nuevos']} proveedores nuevos" : '').'.';

        $respuesta = back()->with('exito', $mensaje);
        if ($r['omitidas']) {
            $respuesta->with('aviso', count($r['omitidas']).' filas omitidas: '.implode(' ', array_slice($r['omitidas'], 0, 5)).(count($r['omitidas']) > 5 ? ' …' : ''));
        }

        return $respuesta;
    }

    private function filtrar(Builder $q, Request $request): Builder
    {
        if ($b = $request->string('buscar')->trim()->value()) {
            $rut = Rut::normalizar($b);
            $q->where(function ($q) use ($b, $rut) {
                $q->whereHas('tercero', fn ($t) => $t->where('razon_social', 'ilike', "%{$b}%")
                    ->when($rut && preg_match('/\d/', $rut), fn ($t) => $t->orWhere('rut', 'ilike', "%{$rut}%")));
                if (ctype_digit($b) && strlen($b) <= 18) {
                    $q->orWhere('folio', (int) $b);
                }
            });
        }

        return $q
            ->when($request->input('estado'), fn ($q, $e) => $q->where('estado_pago', $e))
            ->when($request->input('categoria'), fn ($q, $c) => $q->where('categoria', $c))
            ->when($request->input('tipo'), fn ($q, $t) => $q->where('tipo_dte', (int) $t))
            ->when($request->date('desde'), fn ($q, $d) => $q->where('fecha_emision', '>=', $d->format('Y-m-d')))
            ->when($request->date('hasta'), fn ($q, $d) => $q->where('fecha_emision', '<=', $d->format('Y-m-d')))
            ->when($request->boolean('sin_imputar'), fn ($q) => $q->whereNull('cuenta_gasto_id')->where('estado_pago', '!=', 'nulo'));
    }
}
