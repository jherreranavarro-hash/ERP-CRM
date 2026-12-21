<?php

namespace App\Modules\Reportes;

use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\LibroCompras;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\CierreMensual;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Reportes\Models\Presupuesto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Reportes de gestión, siempre calculados desde asientos y documentos. */
class Reportes
{
    public const TRAMOS = ['por_vencer' => 'Por vencer', 'd1_30' => '1 a 30 días', 'd31_60' => '31 a 60 días', 'd61_90' => '61 a 90 días', 'd91' => 'Más de 90 días'];

    public function __construct(private Tenancy $tenancy, private Contabilidad $contabilidad, private LibroCompras $libro) {}

    /**
     * Ingresos y gastos del período por cuenta y unidad de negocio (o por centro de una unidad).
     * El signo es el natural: ingresos y gastos en positivo; resultado = ingresos − gastos.
     *
     * @return array{columnas: list<array{id:?int, codigo:string, nombre:string}>, filas: list<array<string, mixed>>, totales: array<string, int>}
     */
    public function resultadoPorUnidad(string $desde, string $hasta, ?int $unidadId = null): array
    {
        $porCentro = $unidadId !== null;
        $q = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')
            ->leftJoin('centros_costo as cc', 'cc.id', '=', 'l.centro_costo_id')->leftJoin('unidades_negocio as u', 'u.id', '=', 'cc.unidad_negocio_id')
            ->where('l.empresa_id', $this->tenancy->id())->whereBetween('a.fecha', [$desde, $hasta])->whereIn('c.tipo', ['ingreso', 'gasto'])
            ->when($porCentro, fn ($q) => $q->where('u.id', $unidadId))
            ->groupBy('c.id', 'c.codigo', 'c.nombre', 'c.tipo')
            ->selectRaw('c.id as cuenta_id, c.codigo, c.nombre, c.tipo, sum(l.debe) as debe, sum(l.haber) as haber');
        $porCentro ? $q->groupBy('cc.id', 'cc.codigo', 'cc.nombre')->selectRaw('cc.id as col_id, cc.codigo as col_codigo, cc.nombre as col_nombre')
            : $q->groupBy('u.id', 'u.codigo', 'u.nombre')->selectRaw('u.id as col_id, u.codigo as col_codigo, u.nombre as col_nombre');
        $datos = $q->get();

        $columnas = $datos->map(fn ($r) => ['id' => $r->col_id, 'codigo' => $r->col_codigo ?? 'S/C', 'nombre' => $r->col_nombre ?? 'Sin centro de costo'])
            ->unique('id')->sortBy('codigo')->values()->all();
        $filas = $datos->groupBy('cuenta_id')->map(function ($g) {
            $p = $g->first();
            $celdas = [];
            foreach ($g as $r) {
                $v = $p->tipo === 'ingreso' ? $r->haber - $r->debe : $r->debe - $r->haber;
                $celdas[(string) ($r->col_id ?? 0)] = (int) $v;
            }

            return ['cuenta_id' => $p->cuenta_id, 'codigo' => $p->codigo, 'nombre' => $p->nombre, 'tipo' => $p->tipo, 'celdas' => $celdas, 'total' => array_sum($celdas)];
        })->sortBy([['tipo', 'desc'], ['codigo', 'asc']])->values();

        $totales = [];
        foreach ($columnas as $col) {
            $k = (string) ($col['id'] ?? 0);
            $ing = (int) $filas->where('tipo', 'ingreso')->sum(fn ($f) => $f['celdas'][$k] ?? 0);
            $gas = (int) $filas->where('tipo', 'gasto')->sum(fn ($f) => $f['celdas'][$k] ?? 0);
            $totales[$k] = ['ingresos' => $ing, 'gastos' => $gas, 'resultado' => $ing - $gas];
        }
        $ing = (int) $filas->where('tipo', 'ingreso')->sum('total');
        $gas = (int) $filas->where('tipo', 'gasto')->sum('total');
        $totales['total'] = ['ingresos' => $ing, 'gastos' => $gas, 'resultado' => $ing - $gas];

        return ['columnas' => $columnas, 'filas' => $filas->all(), 'totales' => $totales];
    }

    /**
     * Presupuesto contra real del año, acumulado hasta el mes indicado, por cuenta y centro.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function presupuestoVsReal(int $anio, int $hastaMes, ?int $centroId = null): Collection
    {
        $desde = sprintf('%04d-01-01', $anio);
        $hasta = CarbonImmutable::create($anio, $hastaMes, 1)->endOfMonth()->toDateString();
        $real = DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')->join('cuentas_contables as c', 'c.id', '=', 'l.cuenta_id')
            ->where('l.empresa_id', $this->tenancy->id())->whereBetween('a.fecha', [$desde, $hasta])->whereIn('c.tipo', ['ingreso', 'gasto'])
            ->when($centroId, fn ($q) => $q->where('l.centro_costo_id', $centroId))
            ->groupBy('l.cuenta_id', 'l.centro_costo_id', 'c.tipo')
            ->selectRaw('l.cuenta_id, l.centro_costo_id, c.tipo, sum(l.debe) as debe, sum(l.haber) as haber')->get()
            ->keyBy(fn ($r) => "{$r->cuenta_id}:".($r->centro_costo_id ?? 0));
        $pres = Presupuesto::where('anio', $anio)->when($centroId, fn ($q) => $q->where('centro_costo_id', $centroId))->get()
            ->keyBy(fn ($p) => "{$p->cuenta_id}:{$p->centro_costo_id}");

        $cuentas = DB::table('cuentas_contables')->where('empresa_id', $this->tenancy->id())->get(['id', 'codigo', 'nombre', 'tipo'])->keyBy('id');
        $centros = DB::table('centros_costo')->where('empresa_id', $this->tenancy->id())->get(['id', 'codigo', 'nombre'])->keyBy('id');

        return $pres->keys()->merge($real->keys())->unique()->map(function (string $k) use ($real, $pres, $hastaMes, $cuentas, $centros) {
            [$cuentaId, $centroId] = array_map('intval', explode(':', $k));
            $r = $real[$k] ?? null;
            $c = $cuentas[$cuentaId];
            $montoReal = $r ? (int) ($c->tipo === 'ingreso' ? $r->haber - $r->debe : $r->debe - $r->haber) : 0;
            $p = $pres[$k] ?? null;
            $montoPres = $p ? $p->acumulado($hastaMes) : 0;
            $dif = $montoReal - $montoPres;

            return [
                'clave' => $k, 'cuenta_id' => $cuentaId, 'cuenta' => "{$c->codigo} {$c->nombre}", 'tipo' => $c->tipo, 'codigo' => $c->codigo,
                'centro_costo_id' => $centroId ?: null, 'centro' => $centroId ? "{$centros[$centroId]->codigo} {$centros[$centroId]->nombre}" : 'Sin centro',
                'presupuesto' => $montoPres, 'real' => $montoReal, 'diferencia' => $dif,
                'porcentaje' => $montoPres ? round($montoReal * 100 / $montoPres, 1) : null,
                // Un gasto sobre lo presupuestado (o un ingreso bajo) es desfavorable.
                'desfavorable' => $c->tipo === 'gasto' ? $dif > 0 : $dif < 0,
                'presupuesto_id' => $p?->id, 'montos' => $p?->montos,
            ];
        })->sortBy([['tipo', 'desc'], ['codigo', 'asc'], ['centro', 'asc']])->values();
    }

    /**
     * Deuda con proveedores y prestadores por antigüedad desde el vencimiento (o emisión) a la fecha de corte.
     *
     * @return Collection<int, array<string, mixed>> una fila por acreedor
     */
    public function antiguedad(string $corte): Collection
    {
        $c = CarbonImmutable::parse($corte);
        $tramo = function (?string $vence) use ($c): string {
            $dias = $vence ? (int) CarbonImmutable::parse($vence)->diffInDays($c, false) : 0;

            return match (true) { $dias <= 0 => 'por_vencer', $dias <= 30 => 'd1_30', $dias <= 60 => 'd31_60', $dias <= 90 => 'd61_90', default => 'd91' };
        };
        $items = collect();
        DocumentoCompra::with('tercero:id,rut,razon_social')->whereIn('estado_pago', ['pendiente', 'en_nomina', 'revisar'])
            ->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)->where('fecha_emision', '<=', $corte)
            ->get()->each(fn (DocumentoCompra $d) => $items->push(['tercero_id' => $d->tercero_id, 'rut' => $d->tercero?->rut, 'nombre' => $d->tercero?->razon_social,
                'tramo' => $tramo(($d->fecha_vencimiento ?? $d->fecha_emision)?->format('Y-m-d')), 'monto' => $d->signo() * $d->monto_total]));
        BoletaHonorarios::with('tercero:id,rut,razon_social')->where('estado', 'contabilizada')->where('estado_pago', 'pendiente')->where('fecha', '<=', $corte)
            ->get()->each(fn (BoletaHonorarios $b) => $items->push(['tercero_id' => $b->tercero_id, 'rut' => $b->tercero?->rut, 'nombre' => $b->tercero?->razon_social,
                'tramo' => $tramo($b->fecha->format('Y-m-d')), 'monto' => $b->liquido]));

        return $items->groupBy('tercero_id')->map(function ($g) {
            $f = ['tercero_id' => $g->first()['tercero_id'], 'rut' => $g->first()['rut'], 'nombre' => $g->first()['nombre'], 'documentos' => $g->count()];
            foreach (array_keys(self::TRAMOS) as $t) {
                $f[$t] = (int) $g->where('tramo', $t)->sum('monto');
            }
            $f['total'] = (int) $g->sum('monto');

            return $f;
        })->sortByDesc('total')->values();
    }

    /**
     * Cuadratura del libro de compras (base RCV) con la contabilidad del mes.
     *
     * @return array<string, mixed>
     */
    public function cuadraturaRcv(string $mes): array
    {
        [$desde, $hasta] = CierreMensual::rango($mes);
        $libro = $this->libro->filas($mes);
        $ivaContable = (int) DB::table('asiento_lineas as l')->join('asientos as a', 'a.id', '=', 'l.asiento_id')
            ->where('l.empresa_id', $this->tenancy->id())->whereBetween('a.fecha', [$desde, $hasta])
            ->where('l.cuenta_id', $this->contabilidad->cuenta('iva_credito')->id)->whereRaw("coalesce(a.origen_tipo, '') <> ?", [CierreMensual::ORIGEN])
            ->selectRaw('coalesce(sum(l.debe) - sum(l.haber), 0) as s')->value('s');
        $docs = DocumentoCompra::with('tercero:id,rut,razon_social')->whereIn('id', $libro->pluck('id'))->get()->keyBy('id');
        $fila = fn (DocumentoCompra $d) => ['id' => $d->id, 'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte], 'folio' => $d->folio, 'fecha' => $d->fecha_emision?->format('Y-m-d'),
            'rut' => $d->tercero?->rut, 'razon_social' => $d->tercero?->razon_social, 'total' => $d->signo() * $d->monto_total, 'estado_imputacion' => $d->estado_imputacion];
        $ivaLibroContabilizado = (int) $libro->filter(fn ($f) => ($docs[$f['id']]->estado_imputacion ?? null) === 'aprobado')->sum('iva');

        return [
            'resumen' => [
                'documentos' => $libro->count(), 'en_rcv' => $libro->where('en_rcv', true)->count(),
                'neto' => (int) $libro->sum('neto'), 'iva_libro' => (int) $libro->sum('iva'), 'total' => (int) $libro->sum('total'),
                'iva_libro_contabilizado' => $ivaLibroContabilizado, 'iva_contable' => $ivaContable, 'diferencia_iva' => $ivaContable - $ivaLibroContabilizado,
                'iva_estimado' => $libro->where('estimado', true)->count(),
            ],
            'rcv_sin_contabilizar' => $docs->filter(fn ($d) => $d->en_rcv && $d->estado_imputacion !== 'aprobado')->values()->map($fila)->all(),
            'fuera_del_rcv' => $docs->filter(fn ($d) => ! $d->en_rcv)->values()->map($fila)->all(),
        ];
    }
}
