<?php

namespace App\Modules\Tesoreria;

use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Acreedores\Models\ObligacionCuota;
use App\Modules\Acreedores\Models\ObligacionFiscal;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Tesoreria\Models\NominaPagoItem;
use Illuminate\Support\Collection;

/**
 * Todo lo que la empresa debe, con su fecha: facturas de proveedores, líquidos
 * de boletas de honorarios, cuotas de préstamos y leasing, impuestos y cotizaciones.
 */
class Vencimientos
{
    /** @return Collection<int, array<string, mixed>> */
    public function listar(?string $hasta = null, ?string $tipo = null): Collection
    {
        $enNomina = NominaPagoItem::where('activo', true)->get(['origen_tipo', 'origen_id'])->groupBy('origen_tipo')->map->pluck('origen_id')->map->flip();
        $filas = collect();

        if (! $tipo || $tipo === 'documento') {
            DocumentoCompra::with('tercero:id,rut,razon_social')->whereIn('estado_pago', ['pendiente', 'en_nomina', 'revisar'])
                ->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
                ->when($hasta, fn ($q) => $q->where(fn ($q) => $q->where('fecha_vencimiento', '<=', $hasta)->orWhereNull('fecha_vencimiento')))
                ->get()->each(function (DocumentoCompra $d) use ($filas, $enNomina) {
                    $h = $d->historico();   // anterior al inicio: su deuda está en el saldo inicial
                    $nomina = isset($enNomina['documento_compra'][$d->id]);
                    $filas->push([
                        'clave' => "documento_compra:{$d->id}", 'tipo' => 'documento', 'origen_tipo' => 'documento_compra', 'id' => $d->id,
                        'vence' => $d->fecha_vencimiento?->format('Y-m-d') ?? $d->fecha_emision?->format('Y-m-d'),
                        'acreedor' => $d->tercero?->razon_social, 'rut' => $d->tercero?->rut, 'tercero_id' => $d->tercero_id,
                        'detalle' => DocumentoCompra::TIPOS[$d->tipo_dte]." N° {$d->folio}", 'monto' => $d->signo() * $d->monto_total,
                        'url' => "/documentos/compras/{$d->id}",
                        'pagable' => ($h || $d->estado_imputacion === 'aprobado') && ! $nomina,
                        'nota' => match (true) {
                            $nomina => 'En una nómina',
                            ! $h && $d->estado_imputacion !== 'aprobado' => 'Falta contabilizar',
                            $d->estado_pago === 'en_nomina' => 'En nómina de la planilla',
                            $h => 'Saldo inicial',
                            default => null,
                        },
                    ]);
                });
        }
        if (! $tipo || $tipo === 'honorarios') {
            BoletaHonorarios::with('tercero:id,rut,razon_social')->where('estado', 'contabilizada')->where('estado_pago', 'pendiente')
                ->when($hasta, fn ($q) => $q->where('fecha', '<=', $hasta))
                ->get()->each(fn (BoletaHonorarios $b) => $filas->push([
                    'clave' => "boleta_honorarios:{$b->id}", 'tipo' => 'honorarios', 'origen_tipo' => 'boleta_honorarios', 'id' => $b->id,
                    'vence' => $b->fecha->format('Y-m-d'), 'acreedor' => $b->tercero?->razon_social, 'rut' => $b->tercero?->rut, 'tercero_id' => $b->tercero_id,
                    'detalle' => "Boleta de honorarios N° {$b->numero} (líquido)", 'monto' => $b->liquido, 'url' => '/acreedores/honorarios',
                    'pagable' => ! isset($enNomina['boleta_honorarios'][$b->id]), 'nota' => isset($enNomina['boleta_honorarios'][$b->id]) ? 'En una nómina' : null,
                ]));
        }
        if (! $tipo || $tipo === 'cuota') {
            ObligacionCuota::with('obligacion.tercero:id,rut,razon_social')->where('estado', 'pendiente')
                ->whereHas('obligacion', fn ($q) => $q->where('estado', 'vigente'))
                ->when($hasta, fn ($q) => $q->where('vencimiento', '<=', $hasta))
                ->get()->each(fn (ObligacionCuota $c) => $filas->push([
                    'clave' => "cuota:{$c->id}", 'tipo' => 'cuota', 'origen_tipo' => 'cuota', 'id' => $c->id,
                    'vence' => $c->vencimiento->format('Y-m-d'), 'acreedor' => $c->obligacion->tercero?->razon_social, 'rut' => $c->obligacion->tercero?->rut, 'tercero_id' => $c->obligacion->tercero_id,
                    'detalle' => "Cuota {$c->numero}/{$c->obligacion->cuotas} {$c->obligacion->numero_contrato}", 'monto' => $c->total,
                    'url' => "/acreedores/obligaciones/{$c->obligacion_id}", 'pagable' => false, 'nota' => 'Se paga desde la obligación',
                ]));
        }
        if (! $tipo || $tipo === 'impuesto') {
            ObligacionFiscal::where('estado', 'pendiente')->when($hasta, fn ($q) => $q->where('vencimiento', '<=', $hasta))
                ->get()->each(fn (ObligacionFiscal $f) => $filas->push([
                    'clave' => "impuesto:{$f->id}", 'tipo' => 'impuesto', 'origen_tipo' => 'impuesto', 'id' => $f->id,
                    'vence' => $f->vencimiento->format('Y-m-d'), 'acreedor' => ObligacionFiscal::TIPOS[$f->tipo], 'rut' => null, 'tercero_id' => null,
                    'detalle' => "Período {$f->periodo}", 'monto' => $f->monto, 'url' => '/acreedores/impuestos', 'pagable' => false, 'nota' => null,
                ]));
        }

        return $filas->sortBy([['vence', 'asc'], ['acreedor', 'asc']])->values();
    }
}
