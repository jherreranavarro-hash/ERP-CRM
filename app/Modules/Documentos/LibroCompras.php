<?php

namespace App\Modules\Documentos;

use App\Modules\Documentos\Models\DocumentoCompra;
use Illuminate\Support\Collection;

/**
 * Libro de compras de un mes: período por fecha de recepción en el SII (o de
 * emisión si aún no está en el RCV). Las notas de crédito restan; quedan fuera
 * los nulos, los reclamados y las guías.
 */
class LibroCompras
{
    /** @return Collection<int, array<string, mixed>> */
    public function filas(string $mes): Collection
    {
        return DocumentoCompra::query()->with('tercero:id,rut,razon_social')
            ->where('estado_pago', '!=', 'nulo')->where('estado_sii', '!=', 'reclamado')->where('tipo_dte', '!=', 52)
            ->whereRaw("to_char(coalesce(fecha_recepcion, fecha_emision), 'YYYY-MM') = ?", [$mes])
            ->orderBy('tipo_dte')->orderBy('fecha_emision')->orderBy('folio')
            ->get()->map(function (DocumentoCompra $d) {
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
            })->values();
    }
}
