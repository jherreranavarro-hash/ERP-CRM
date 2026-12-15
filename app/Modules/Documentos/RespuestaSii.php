<?php

namespace App\Modules\Documentos;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Documentos\Sii\ClienteSii;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Aceptar o reclamar un documento recibido dentro de los 8 días desde su
 * recepción en el SII. Pasado el plazo, el SII lo da por aceptado.
 */
class RespuestaSii
{
    public function __construct(private ClienteSii $sii, private Auditoria $auditoria) {}

    public function responder(DocumentoCompra $d, string $codigo, User $user): DocumentoCompra
    {
        if (! array_key_exists($codigo, DocumentoCompra::RECLAMOS)) {
            throw ValidationException::withMessages(['codigo' => 'Acción no válida.']);
        }

        return DB::transaction(function () use ($d, $codigo, $user) {
            $d = DocumentoCompra::whereKey($d->id)->with('tercero')->lockForUpdate()->firstOrFail();
            if (! $d->fecha_recepcion) {
                throw ValidationException::withMessages(['codigo' => 'El documento no tiene fecha de recepción en el SII: carga el RCV del mes.']);
            }
            if (now()->toDateString() > $d->plazoReclamo()) {
                throw ValidationException::withMessages(['codigo' => 'Venció el plazo de 8 días para responder: el SII lo dio por aceptado.']);
            }
            if ($d->estado_sii !== 'sin_accion') {
                throw ValidationException::withMessages(['codigo' => 'El documento ya tiene una respuesta registrada en el SII.']);
            }
            $reclamo = in_array($codigo, ['RCD', 'RFP', 'RFT'], true);
            if ($reclamo && $d->estado_imputacion === 'aprobado') {
                throw ValidationException::withMessages(['codigo' => 'El documento ya está contabilizado: anula la contabilización antes de reclamarlo.']);
            }
            $id = $this->sii->registrarAccion($d->tercero->rut, $d->tipo_dte, $d->folio, $codigo);
            $d->forceFill(['estado_sii' => $reclamo ? 'reclamado' : 'aceptado', 'reclamo_codigo' => $codigo, 'reclamo_at' => now(), 'reclamo_por' => $user->id])->save();
            if ($reclamo && $d->estado_imputacion === 'imputado') {
                $d->imputaciones()->delete();
                $d->forceFill(['estado_imputacion' => 'pendiente', 'imputado_por' => null, 'imputado_at' => null])->save();
            }
            $this->auditoria->registrar('documento_compra.respuesta_sii', $d, null, ['codigo' => $codigo, 'sii' => $id]);

            return $d;
        });
    }
}
