<?php

namespace App\Modules\Documentos;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Imputación de documentos de compra: reparto del costo entre cuentas y centros,
 * aprobación con cuatro ojos sobre el umbral del mantenedor de aprobaciones y
 * asiento automático (gasto por centro + IVA crédito contra proveedores).
 */
class Imputacion
{
    public const ORIGEN = 'documento_compra';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria) {}

    /**
     * Reparto sugerido: el que ya tiene; si no, el último del mismo proveedor en proporción;
     * si no, la cuenta y el centro por defecto del documento o del proveedor.
     *
     * @return list<array{cuenta_id:int, centro_costo_id:?int, monto:int, glosa:?string}>
     */
    public function sugerencia(DocumentoCompra $d): array
    {
        if ($d->relationLoaded('imputaciones') ? $d->imputaciones->isNotEmpty() : $d->imputaciones()->exists()) {
            return $d->imputaciones->map(fn ($l) => ['cuenta_id' => $l->cuenta_id, 'centro_costo_id' => $l->centro_costo_id, 'monto' => $l->monto, 'glosa' => $l->glosa])->values()->all();
        }
        $costo = $d->costo();
        if ($costo <= 0) {
            return [];
        }

        $anterior = DocumentoCompra::where('tercero_id', $d->tercero_id)->where('estado_imputacion', 'aprobado')->where('id', '!=', $d->id)
            ->orderByDesc('aprobado_at')->with('imputaciones')->first();
        if ($anterior && $anterior->imputaciones->isNotEmpty()) {
            $total = max(1, $anterior->imputaciones->sum('monto'));
            $lineas = [];
            $asignado = 0;
            foreach ($anterior->imputaciones->values() as $i => $l) {
                $monto = $i === $anterior->imputaciones->count() - 1 ? $costo - $asignado : (int) round($costo * $l->monto / $total);
                $asignado += $monto;
                if ($monto > 0) {
                    $lineas[] = ['cuenta_id' => $l->cuenta_id, 'centro_costo_id' => $l->centro_costo_id, 'monto' => $monto, 'glosa' => null];
                }
            }

            return $lineas;
        }

        $tercero = $d->tercero;
        $cuenta = $d->cuenta_gasto_id ?? $tercero?->cuenta_gasto_id;
        $centro = $tercero?->centro_costo_id ?? $d->centro_costo_id;

        return $cuenta ? [['cuenta_id' => $cuenta, 'centro_costo_id' => $centro, 'monto' => $costo, 'glosa' => null]] : [];
    }

    /** Guarda el reparto. Bajo el umbral de aprobación se contabiliza de inmediato. */
    public function imputar(DocumentoCompra $d, array $lineas, User $user): DocumentoCompra
    {
        return DB::transaction(function () use ($d, $lineas, $user) {
            $d = DocumentoCompra::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if (! $d->imputable()) {
                throw ValidationException::withMessages(['documento' => 'Este documento no se imputa: está nulo, reclamado o es una guía.']);
            }
            if ($d->historico()) {
                throw ValidationException::withMessages(['documento' => 'Documento anterior al inicio de la contabilidad en este sistema: no se imputa (su deuda entra con el saldo inicial de proveedores) y se paga igual desde Tesorería.']);
            }
            if ($d->estado_imputacion === 'aprobado') {
                throw ValidationException::withMessages(['documento' => 'El documento ya está contabilizado. Anula la contabilización para cambiar el reparto.']);
            }
            $lineas = $this->validar($d, $lineas);

            $d->imputaciones()->delete();
            foreach ($lineas as $l) {
                $d->imputaciones()->create($l);
            }
            $d->forceFill(['estado_imputacion' => 'imputado', 'imputado_por' => $user->id, 'imputado_at' => now(), 'motivo_rechazo' => null,
                'cuenta_gasto_id' => $lineas[0]['cuenta_id'], 'centro_costo_id' => $lineas[0]['centro_costo_id']])->save();
            $this->auditoria->registrar('documento_compra.imputar', $d, null, ['lineas' => $lineas]);

            if ($d->monto_total <= (int) $this->parametros->valor('aprobaciones.imputacion_monto')) {
                $this->contabilizar($d, $user);
            }

            return $d->fresh();
        });
    }

    /** Segunda aprobación: quien imputó no puede aprobar. */
    public function aprobar(DocumentoCompra $d, User $user): DocumentoCompra
    {
        return DB::transaction(function () use ($d, $user) {
            $d = DocumentoCompra::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->estado_imputacion !== 'imputado') {
                throw ValidationException::withMessages(['documento' => 'Solo se aprueba un documento imputado y pendiente de aprobación.']);
            }
            if ($d->imputado_por === $user->id) {
                throw ValidationException::withMessages(['documento' => 'Quien imputa un documento no puede aprobarlo: debe hacerlo otra persona.']);
            }
            $this->contabilizar($d, $user);

            return $d->fresh();
        });
    }

    public function rechazar(DocumentoCompra $d, User $user, string $motivo): DocumentoCompra
    {
        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica por qué se rechaza el reparto.']);
        }

        return DB::transaction(function () use ($d, $user, $motivo) {
            $d = DocumentoCompra::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->estado_imputacion !== 'imputado') {
                throw ValidationException::withMessages(['documento' => 'Solo se rechaza un reparto pendiente de aprobación.']);
            }
            $d->forceFill(['estado_imputacion' => 'pendiente', 'imputado_por' => null, 'imputado_at' => null, 'motivo_rechazo' => mb_substr(trim($motivo), 0, 300)])->save();
            $this->auditoria->registrar('documento_compra.rechazar_imputacion', $d, null, ['motivo' => $motivo, 'por' => $user->id]);

            return $d;
        });
    }

    /** Revierte el asiento y devuelve el documento a la bandeja con su reparto como sugerencia. */
    public function anular(DocumentoCompra $d, User $user, string $motivo): DocumentoCompra
    {
        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo de la anulación.']);
        }

        return DB::transaction(function () use ($d, $user, $motivo) {
            $d = DocumentoCompra::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->estado_imputacion !== 'aprobado' || ! $d->asiento_id) {
                throw ValidationException::withMessages(['documento' => 'El documento no está contabilizado.']);
            }
            $this->contabilidad->revertir(Asiento::findOrFail($d->asiento_id), $user, "Anulación de la imputación: {$motivo}");
            $d->forceFill(['estado_imputacion' => 'pendiente', 'asiento_id' => null, 'aprobado_por' => null, 'aprobado_at' => null, 'imputado_por' => null, 'imputado_at' => null])->save();
            $this->auditoria->registrar('documento_compra.anular_imputacion', $d, null, ['motivo' => $motivo]);

            return $d;
        });
    }

    /**
     * Imputa en bloque con la sugerencia de cada documento.
     *
     * @param  list<int>  $ids
     * @return array{imputados:int, contabilizados:int, sin_sugerencia:int}
     */
    public function imputarConSugerencia(array $ids, User $user): array
    {
        $r = ['imputados' => 0, 'contabilizados' => 0, 'sin_sugerencia' => 0];
        DocumentoCompra::whereIn('id', $ids)->desdeInicio()->where('estado_imputacion', 'pendiente')->with('tercero')->orderBy('id')->each(function (DocumentoCompra $d) use ($user, &$r) {
            if (! $d->imputable() || ! ($lineas = $this->sugerencia($d))) {
                $r['sin_sugerencia']++;

                return;
            }
            try {
                $d = $this->imputar($d, $lineas, $user);
            } catch (ValidationException) {
                $r['sin_sugerencia']++;

                return;
            }
            $r['imputados']++;
            $d->estado_imputacion === 'aprobado' && $r['contabilizados']++;
        });

        return $r;
    }

    /** Asiento: gasto por línea (con su centro) + IVA crédito al debe, proveedores al haber. La nota de crédito al revés. */
    private function contabilizar(DocumentoCompra $d, User $user): void
    {
        $d->loadMissing(['imputaciones', 'tercero']);
        $nc = $d->tipo_dte === 61;
        $lado = fn (int $monto, bool $alDebe) => ($alDebe xor $nc) ? ['debe' => $monto, 'haber' => 0] : ['debe' => 0, 'haber' => $monto];
        $lineas = [];
        foreach ($d->imputaciones as $l) {
            $lineas[] = ['cuenta_id' => $l->cuenta_id, 'centro_costo_id' => $l->centro_costo_id, 'glosa' => $l->glosa] + $lado($l->monto, true);
        }
        if ($iva = $d->ivaCredito()) {
            $lineas[] = ['cuenta_id' => $this->contabilidad->cuenta('iva_credito')->id] + $lado($iva, true);
        }
        $lineas[] = ['cuenta_id' => $this->contabilidad->cuenta('proveedores')->id, 'glosa' => $d->tercero?->rut] + $lado($d->monto_total, false);

        $tipo = DocumentoCompra::TIPOS[$d->tipo_dte];
        $glosa = "{$tipo} N° {$d->folio} de ".($d->tercero?->razon_social ?? 'proveedor').($d->montosEstimados() ? ' (IVA estimado)' : '');
        $asiento = $this->contabilidad->registrar(($d->fecha_recepcion ?? $d->fecha_emision ?? now())->format('Y-m-d'), $glosa, $lineas, $user, 'automatico', [self::ORIGEN, $d->id]);

        $d->forceFill(['estado_imputacion' => 'aprobado', 'aprobado_por' => $user->id, 'aprobado_at' => now(), 'asiento_id' => $asiento->id])->save();
        $this->auditoria->registrar('documento_compra.contabilizar', $d, null, ['asiento' => $asiento->numero, 'total' => $d->monto_total]);
    }

    /** @return list<array{cuenta_id:int, centro_costo_id:?int, monto:int, glosa:?string}> */
    private function validar(DocumentoCompra $d, array $lineas): array
    {
        $lineas = array_values(array_filter($lineas, fn ($l) => (int) ($l['monto'] ?? 0) !== 0));
        if (! $lineas) {
            throw ValidationException::withMessages(['lineas' => 'Agrega al menos una línea con monto.']);
        }
        if (count($lineas) > 50) {
            throw ValidationException::withMessages(['lineas' => 'Un documento admite hasta 50 líneas de reparto.']);
        }
        $cuentas = CuentaContable::whereIn('id', array_map('intval', array_column($lineas, 'cuenta_id')))->where('activa', true)->get()->keyBy('id');
        $centros = CentroCosto::whereIn('id', array_filter(array_map('intval', array_column($lineas, 'centro_costo_id'))))->where('activo', true)->pluck('id')->all();
        $suma = 0;
        $limpias = [];
        foreach ($lineas as $i => $l) {
            $n = $i + 1;
            $monto = (int) $l['monto'];
            $cuenta = $cuentas[(int) ($l['cuenta_id'] ?? 0)] ?? null;
            $centro = ! empty($l['centro_costo_id']) ? (int) $l['centro_costo_id'] : null;
            if (! $cuenta || ! in_array($cuenta->tipo, ['gasto', 'activo'], true)) {
                throw ValidationException::withMessages(["lineas.{$i}.cuenta_id" => "Línea {$n}: elige una cuenta de gasto o de activo vigente."]);
            }
            if ($monto < 0) {
                throw ValidationException::withMessages(["lineas.{$i}.monto" => "Línea {$n}: el monto va en positivo."]);
            }
            if ($centro !== null && ! in_array($centro, $centros, true)) {
                throw ValidationException::withMessages(["lineas.{$i}.centro_costo_id" => "Línea {$n}: centro de costo no válido o inactivo."]);
            }
            if ($cuenta->exige_centro_costo && $centro === null) {
                throw ValidationException::withMessages(["lineas.{$i}.centro_costo_id" => "Línea {$n}: la cuenta {$cuenta->codigo} exige centro de costo."]);
            }
            $suma += $monto;
            $limpias[] = ['cuenta_id' => $cuenta->id, 'centro_costo_id' => $centro, 'monto' => $monto, 'glosa' => isset($l['glosa']) && trim((string) $l['glosa']) !== '' ? mb_substr(trim($l['glosa']), 0, 200) : null];
        }
        if ($suma !== $d->costo()) {
            throw ValidationException::withMessages(['lineas' => 'El reparto suma $'.number_format($suma, 0, ',', '.').' y el costo del documento (total menos IVA crédito) es $'.number_format($d->costo(), 0, ',', '.').'.']);
        }

        return $limpias;
    }
}
