<?php

namespace App\Http\Controllers\Documentos;

use App\Http\Controllers\Controller;
use App\Modules\Documentos\ImportadorSii;
use App\Modules\Documentos\Imputacion;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Documentos\RespuestaSii;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Ficha de un documento de compra (montos, respuesta al SII, detalle del XML e
 * imputación) y carga de archivos del SII: RCV y XML.
 */
class DocumentosController extends Controller
{
    public function show(Request $request, DocumentoCompra $documento, Imputacion $imputacion)
    {
        $d = $documento->load(['tercero', 'imputaciones.cuenta:id,codigo,nombre', 'imputaciones.centroCosto:id,codigo,nombre', 'imputador:id,name', 'aprobador:id,name', 'asiento:id,numero']);
        $u = $request->user();

        return Inertia::render('Documentos/Documento', [
            'documento' => [
                'id' => $d->id,
                'tipo' => DocumentoCompra::TIPOS[$d->tipo_dte], 'tipo_dte' => $d->tipo_dte, 'folio' => $d->folio,
                'tercero' => ['id' => $d->tercero?->id, 'rut' => $d->tercero?->rut, 'razon_social' => $d->tercero?->razon_social, 'giro' => $d->tercero?->giro],
                'fecha_emision' => $d->fecha_emision?->format('Y-m-d'), 'fecha_vencimiento' => $d->fecha_vencimiento?->format('Y-m-d'), 'fecha_recepcion' => $d->fecha_recepcion?->format('Y-m-d'),
                'monto_neto' => $d->monto_neto, 'monto_exento' => $d->monto_exento, 'monto_iva' => $d->monto_iva, 'iva_no_recuperable' => $d->iva_no_recuperable, 'monto_total' => $d->monto_total,
                'iva_credito' => $d->ivaCredito(), 'costo' => $d->costo(), 'montos_estimados' => $d->montosEstimados(),
                'estado_pago' => $d->estado_pago, 'medio_pago' => $d->medio_pago ? DocumentoCompra::MEDIOS[$d->medio_pago] : null, 'nomina' => $d->nomina,
                'categoria' => $d->categoria, 'tipo_servicio' => $d->tipo_servicio, 'observacion' => $d->observacion, 'origen' => $d->origen, 'en_rcv' => $d->en_rcv,
                'tiene_xml' => (bool) $d->xml_ruta, 'detalle' => $d->detalle ?? [],
                'estado_sii' => $d->estado_sii, 'reclamo_codigo' => $d->reclamo_codigo, 'reclamo_at' => $d->reclamo_at?->toIso8601String(), 'plazo_reclamo' => $d->plazoReclamo(),
                'puede_responder' => $d->estado_sii === 'sin_accion' && $d->fecha_recepcion && now()->toDateString() <= $d->plazoReclamo(),
                'estado_imputacion' => $d->estado_imputacion, 'imputable' => $d->imputable(), 'historico' => $d->historico() && $d->estado_imputacion === 'pendiente', 'motivo_rechazo' => $d->motivo_rechazo,
                'imputador' => $d->imputador?->name, 'imputado_at' => $d->imputado_at?->toIso8601String(), 'imputado_por_mi' => $d->imputado_por === $u->id,
                'aprobador' => $d->aprobador?->name, 'aprobado_at' => $d->aprobado_at?->toIso8601String(),
                'asiento' => $d->asiento ? ['id' => $d->asiento->id, 'numero' => $d->asiento->numero] : null,
            ],
            'lineas' => $imputacion->sugerencia($d),
            'cuentas' => CuentaContable::where('activa', true)->whereIn('tipo', ['gasto', 'activo'])->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'tipo', 'exige_centro_costo']),
            'centros' => CentroCosto::with('unidad:id,codigo')->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad_negocio_id'])
                ->map(fn ($c) => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'unidad' => $c->unidad?->codigo]),
            'estados' => DocumentoCompra::ESTADOS,
            'reclamos' => DocumentoCompra::RECLAMOS,
            'imputaciones' => DocumentoCompra::IMPUTACION,
        ]);
    }

    public function xml(DocumentoCompra $documento)
    {
        abort_unless($documento->xml_ruta && \Storage::disk('local')->exists($documento->xml_ruta), 404);

        return \Storage::disk('local')->download($documento->xml_ruta, basename($documento->xml_ruta), ['Content-Type' => 'application/xml']);
    }

    public function imputar(Request $request, DocumentoCompra $documento, Imputacion $imputacion)
    {
        $datos = $request->validate([
            'lineas' => ['required', 'array', 'min:1', 'max:50'],
            'lineas.*.cuenta_id' => ['required', 'integer'],
            'lineas.*.centro_costo_id' => ['nullable', 'integer'],
            'lineas.*.monto' => ['required', 'integer', 'min:0'],
            'lineas.*.glosa' => ['nullable', 'string', 'max:200'],
        ]);
        $d = $imputacion->imputar($documento, $datos['lineas'], $request->user());

        return back()->with('exito', $d->estado_imputacion === 'aprobado'
            ? 'Documento imputado y contabilizado.'
            : 'Documento imputado. Como supera el monto del mantenedor de aprobaciones, queda esperando la aprobación de otra persona.');
    }

    public function aprobar(Request $request, DocumentoCompra $documento, Imputacion $imputacion)
    {
        $imputacion->aprobar($documento, $request->user());

        return back()->with('exito', 'Imputación aprobada y contabilizada.');
    }

    public function rechazar(Request $request, DocumentoCompra $documento, Imputacion $imputacion)
    {
        $imputacion->rechazar($documento, $request->user(), (string) $request->input('motivo'));

        return back()->with('exito', 'Reparto rechazado: el documento vuelve a la bandeja por imputar.');
    }

    public function anular(Request $request, DocumentoCompra $documento, Imputacion $imputacion)
    {
        $imputacion->anular($documento, $request->user(), (string) $request->input('motivo'));

        return back()->with('exito', 'Contabilización anulada con un asiento de reverso. El documento vuelve a la bandeja.');
    }

    public function responder(Request $request, DocumentoCompra $documento, RespuestaSii $sii)
    {
        $datos = $request->validate(['codigo' => ['required', Rule::in(array_keys(DocumentoCompra::RECLAMOS))]]);
        $sii->responder($documento, $datos['codigo'], $request->user());

        return back()->with('exito', 'Respuesta registrada en el SII: '.DocumentoCompra::RECLAMOS[$datos['codigo']].'.');
    }

    /** RCV: CSV "Detalle de compras" descargado del SII. */
    public function importarRcv(Request $request, ImportadorSii $importador)
    {
        $request->validate(['archivo' => ['required', 'file', 'max:20480', 'mimes:csv,txt']]);
        try {
            $r = $importador->importarRcv($request->file('archivo')->getRealPath());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }

        return $this->resultado($r, 'RCV cargado');
    }

    /** XML de facturas recibidas (EnvioDTE o DTE), varios a la vez. */
    public function importarXml(Request $request, ImportadorSii $importador)
    {
        $request->validate(['archivos' => ['required', 'array', 'min:1', 'max:100'], 'archivos.*' => ['file', 'max:5120', 'mimes:xml']]);
        $contenidos = [];
        foreach ($request->file('archivos') as $f) {
            $contenidos[$f->getClientOriginalName()] = (string) file_get_contents($f->getRealPath());
        }

        return $this->resultado($importador->importarXml($contenidos), 'XML cargados');
    }

    private function resultado(array $r, string $titulo)
    {
        $respuesta = back()->with('exito', "{$titulo}: {$r['nuevos']} documentos nuevos, {$r['actualizados']} actualizados, {$r['sin_cambios']} sin cambios"
            .($r['proveedores_nuevos'] ? " y {$r['proveedores_nuevos']} proveedores nuevos" : '').'.');
        if ($r['omitidas']) {
            $respuesta->with('aviso', count($r['omitidas']).' omitidos: '.implode(' ', array_slice($r['omitidas'], 0, 5)).(count($r['omitidas']) > 5 ? ' …' : ''));
        }

        return $respuesta;
    }
}
