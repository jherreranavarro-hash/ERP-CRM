<?php

namespace App\Modules\Documentos;

use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use App\Support\Importacion\LectorXlsx;
use App\Support\Rut;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Importa la planilla de pago a proveedores que se llevaba en Excel (una fila por
 * documento recibido: emisor, razón social, documento, folio, fecha, monto, estado
 * y notas). Crea los proveedores que falten, sugiere la imputación según la
 * categoría de la planilla y deja el estado de pago de cada documento.
 * Es idempotente: volver a cargar la misma planilla actualiza, no duplica.
 */
class ImportadorPlanillaPagos
{
    /** Encabezados reconocidos (sin tildes, minúsculas) → campo. */
    private const COLUMNAS = [
        'emisor' => 'rut', 'rut emisor' => 'rut', 'rut proveedor' => 'rut', 'rut' => 'rut',
        'razon social' => 'razon', 'proveedor' => 'razon',
        'documento' => 'tipo', 'tipo documento' => 'tipo', 'tipo doc' => 'tipo',
        'folio' => 'folio',
        'fecha' => 'fecha', 'fecha emision' => 'fecha', 'fecha docto' => 'fecha',
        'monto' => 'monto', 'monto total' => 'monto',
        'estado' => 'estado',
        'pendiente' => 'pendiente',
        'oficina' => 'oficina',
        'tipo servicio' => 'tipo_servicio',
        'n observaciones' => 'observaciones', 'observaciones' => 'observaciones',
        'fecha venc factura' => 'vencimiento', 'fecha vencimiento' => 'vencimiento', 'vencimiento' => 'vencimiento',
        'dato2' => 'categoria', 'categoria' => 'categoria',
        'nomina' => 'marca', 'n nomina' => 'marca',
    ];

    private const TIPOS = [
        'factura electronica' => 33, 'factura' => 33,
        'factura exenta electronica' => 34, 'factura exenta' => 34, 'factura no afecta o exenta electronica' => 34,
        'factura de compra electronica' => 46,
        'guia de despacho electronica' => 52, 'guia de despacho' => 52,
        'nota de debito electronica' => 56, 'nota de debito' => 56,
        'nota de credito electronica' => 61, 'nota de credito' => 61,
    ];

    /** Categoría de la planilla (normalizada) → [etiqueta, clave de cuenta o null si se imputa a mano]. */
    private const CATEGORIAS = [
        'art aseo' => ['Aseo y mantención', 'gastos_generales'],
        'serv aseo' => ['Aseo y mantención', 'gastos_generales'],
        'control plagas' => ['Aseo y mantención', 'gastos_generales'],
        'comisiones' => ['Comisiones bancarias', 'gastos_bancarios'],
        'banco' => ['Comisiones bancarias', 'gastos_bancarios'],
        'autopista' => ['Autopistas', 'gastos_generales'],
        'seguro auto' => ['Seguros', 'gastos_generales'],
        'gruas e incautaciones' => ['Grúas e incautaciones', 'gastos_generales'],
        'gruas' => ['Grúas e incautaciones', 'gastos_generales'],
        'asesoria' => ['Asesorías', 'asesorias'],
        'certificaciones' => ['Certificaciones', 'asesorias'],
        'iso 27000' => ['Certificaciones', 'asesorias'],
        'arriendo' => ['Arriendos', 'arriendos'],
        'art computacion' => ['Computación', 'tecnologia'],
        'activos pc' => ['Computación', 'tecnologia'],
        'activos' => ['Activo fijo e inversiones', null],
        'inversion' => ['Activo fijo e inversiones', null],
        'constructora' => ['Activo fijo e inversiones', null],
        'netea facturas phoenix' => ['Neteo con empresas relacionadas', null],
    ];

    public function __construct(private Contabilidad $contabilidad) {}

    /**
     * @return array{filas:int, documentos_nuevos:int, documentos_actualizados:int, sin_cambios:int, proveedores_nuevos:int, omitidas:list<string>, por_estado:array<string,int>}
     */
    public function importar(string $ruta, ?int $centroCostoId = null, bool $simular = false): array
    {
        $filas = LectorXlsx::filas($ruta);
        [$inicio, $mapa] = $this->encabezados($filas);
        $this->contabilidad->asegurarPlan();
        $cuentas = CuentaContable::whereNotNull('clave')->pluck('id', 'clave');
        $centroCostoId ??= $this->centroUnico();

        $r = ['filas' => 0, 'documentos_nuevos' => 0, 'documentos_actualizados' => 0, 'sin_cambios' => 0, 'proveedores_nuevos' => 0, 'omitidas' => [], 'por_estado' => []];

        DB::beginTransaction();
        try {
            $terceros = [];
            $cuentasPorTercero = [];
            for ($i = $inicio; $i < count($filas); $i++) {
                $f = [];
                foreach ($mapa as $col => $campo) {
                    $v = $filas[$i][$col] ?? null;
                    $f[$campo] = is_string($v) ? trim(preg_replace('/\s+/u', ' ', $v)) : $v;
                }
                if (($f['rut'] ?? null) === null || $f['rut'] === '') {
                    continue;
                }
                $r['filas']++;
                $linea = $i + 1;
                $rut = Rut::normalizar((string) $f['rut']);
                if (! Rut::valido($rut)) {
                    $r['omitidas'][] = "Fila {$linea}: RUT «{$f['rut']}» no válido.";

                    continue;
                }
                if (! is_numeric($f['folio'] ?? null) || (int) $f['folio'] <= 0) {
                    $r['omitidas'][] = "Fila {$linea}: sin folio.";

                    continue;
                }
                if (! is_numeric($f['monto'] ?? null)) {
                    $r['omitidas'][] = "Fila {$linea}: monto no numérico.";

                    continue;
                }

                $notas = [];
                $tipoTexto = self::clave((string) ($f['tipo'] ?? ''));
                $tipo = self::TIPOS[$tipoTexto] ?? null;
                if ($tipo === null) {
                    $tipo = 33;
                    $notas[] = $tipoTexto === '' ? 'Tipo de documento no informado en la planilla: se asumió factura.' : "Tipo «{$f['tipo']}» no reconocido: se asumió factura.";
                }

                $tercero = $terceros[$rut] ??= $this->tercero($rut, (string) ($f['razon'] ?? ''), $r);
                // Si el nombre guardado vino con caracteres dañados ("TECNOL?GICOS") y esta fila lo trae bien, se corrige.
                if (str_contains($tercero->razon_social, '?') && ($f['razon'] ?? '') !== '' && ! str_contains($f['razon'], '?')) {
                    $tercero->update(['razon_social' => Str::limit($f['razon'], 150, '')]);
                }

                [$estado, $medio] = $this->estado($f);
                [$categoria, $claveCuenta] = $this->categoria($f);
                $cuentaId = $claveCuenta ? ($cuentas[$claveCuenta] ?? null) : null;
                if ($cuentaId) {
                    $cuentasPorTercero[$tercero->id][$cuentaId] = ($cuentasPorTercero[$tercero->id][$cuentaId] ?? 0) + 1;
                }

                $marca = $f['marca'] ?? null;
                $nomina = is_int($marca) || (is_string($marca) && ctype_digit($marca)) ? (int) $marca : null;
                if (is_string($marca) && $marca !== '' && $nomina === null) {
                    $notas[] = "Marca: {$marca}";
                }
                foreach (['pendiente' => 'Pago', 'oficina' => 'Oficina', 'observaciones' => 'Obs.'] as $campo => $etiqueta) {
                    $v = $f[$campo] ?? null;
                    if ($v !== null && $v !== '' && ! in_array(Str::upper((string) $v), ['NULA', 'EN PROCESO DE PAGO'], true)) {
                        $notas[] = "{$etiqueta}: {$v}";
                    }
                }

                $fecha = LectorXlsx::fecha($f['fecha'] ?? null);
                if ($fecha === null) {
                    $notas[] = 'Sin fecha de emisión en la planilla.';
                }
                $vencimiento = LectorXlsx::fecha($f['vencimiento'] ?? null)
                    ?? ($fecha ? date('Y-m-d', strtotime($fecha.' +'.$tercero->plazo_pago_dias.' days')) : null);

                $datos = [
                    'fecha_emision' => $fecha,
                    'fecha_vencimiento' => $vencimiento,
                    'monto_total' => abs((int) round((float) $f['monto'])),
                    'estado_pago' => $estado,
                    'medio_pago' => $medio,
                    'nomina' => $nomina,
                    'categoria' => $categoria,
                    'tipo_servicio' => $this->tipoServicio($f['tipo_servicio'] ?? null),
                    'cuenta_gasto_id' => $cuentaId ?? $tercero->cuenta_gasto_id,
                    'centro_costo_id' => $tercero->centro_costo_id ?? $centroCostoId,
                    'observacion' => $notas ? Str::limit(implode(' · ', $notas), 497) : null,
                ];

                $doc = DocumentoCompra::where(['tercero_id' => $tercero->id, 'tipo_dte' => $tipo, 'folio' => (int) $f['folio']])->first();
                if (! $doc) {
                    DocumentoCompra::create($datos + ['tercero_id' => $tercero->id, 'tipo_dte' => $tipo, 'folio' => (int) $f['folio'], 'origen' => 'planilla']);
                    $r['documentos_nuevos']++;
                } elseif ($doc->origen !== 'planilla') {
                    // Lo que llegó del SII manda: la planilla solo aporta el estado de pago.
                    $doc->fill(array_intersect_key($datos, array_flip(['estado_pago', 'medio_pago', 'nomina'])));
                    $doc->isDirty() ? ($doc->save() && $r['documentos_actualizados']++) : $r['sin_cambios']++;
                } else {
                    $doc->fill($datos);
                    $doc->isDirty() ? ($doc->save() && $r['documentos_actualizados']++) : $r['sin_cambios']++;
                }
                $r['por_estado'][$estado] = ($r['por_estado'][$estado] ?? 0) + 1;
            }

            // Imputación por defecto para los proveedores que no la tenían: la cuenta más usada en sus documentos.
            foreach ($terceros as $t) {
                if (! $t->cuenta_gasto_id && ! empty($cuentasPorTercero[$t->id])) {
                    arsort($cuentasPorTercero[$t->id]);
                    $t->update(['cuenta_gasto_id' => array_key_first($cuentasPorTercero[$t->id])]);
                    DocumentoCompra::where('tercero_id', $t->id)->where('origen', 'planilla')->whereNull('cuenta_gasto_id')
                        ->update(['cuenta_gasto_id' => $t->cuenta_gasto_id]);
                }
            }

            $simular ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $r;
    }

    /** Busca la fila de encabezados (la que nombra emisor y folio) y arma el mapa columna → campo. */
    private function encabezados(array $filas): array
    {
        foreach (array_slice($filas, 0, 15, true) as $i => $fila) {
            $mapa = [];
            foreach ($fila as $col => $v) {
                $campo = self::COLUMNAS[self::clave((string) $v)] ?? null;
                if ($campo && ! in_array($campo, $mapa, true)) {
                    $mapa[$col] = $campo;
                }
            }
            if (in_array('rut', $mapa, true) && in_array('folio', $mapa, true) && in_array('monto', $mapa, true)) {
                // La primera columna sin nombre conocido guarda el número de nómina o una marca.
                if (! isset($mapa[0]) && ! in_array('marca', $mapa, true)) {
                    $mapa[0] = 'marca';
                }

                return [$i + 1, $mapa];
            }
        }

        throw new RuntimeException('No se encontró la fila de encabezados: la planilla debe tener columnas Emisor (RUT), Folio y Monto.');
    }

    private function tercero(string $rut, string $razon, array &$r): Tercero
    {
        $t = Tercero::withTrashed()->where('rut', $rut)->first();
        if ($t) {
            return $t;
        }
        $r['proveedores_nuevos']++;

        return Tercero::create([
            'rut' => $rut,
            'razon_social' => Str::limit($razon !== '' ? $razon : $rut, 150, ''),
            'tipo' => 'proveedor',
            'plazo_pago_dias' => 30,
            'activo' => true,
        ]);
    }

    /** @return array{0:string, 1:?string} estado de pago y medio */
    private function estado(array $f): array
    {
        $estado = Str::upper((string) ($f['estado'] ?? ''));
        foreach (['estado', 'pendiente', 'oficina', 'tipo_servicio'] as $c) {
            if (Str::upper((string) ($f[$c] ?? '')) === 'NULA') {
                return ['nulo', null];
            }
        }

        return match (true) {
            $estado === 'NETEADO' => ['neteado', 'compensacion'],
            $estado === 'PAGADO' => ['pagado', 'transferencia'],
            in_array($estado, ['BANCO', 'COMISIONES', 'AUTOPISTA'], true) => ['pagado', 'cargo_automatico'],
            str_starts_with($estado, 'TARJETA') => ['pagado', 'tarjeta'],
            str_starts_with($estado, 'GRUAS') => ['revisar', null],
            str_contains(Str::upper((string) ($f['pendiente'] ?? '')), 'PROCESO DE PAGO') => ['en_nomina', 'transferencia'],
            default => ['pendiente', null],
        };
    }

    /** @return array{0:?string, 1:?string} */
    private function categoria(array $f): array
    {
        foreach (['categoria', 'estado', 'tipo_servicio'] as $c) {
            $k = self::clave((string) ($f[$c] ?? ''));
            if (isset(self::CATEGORIAS[$k])) {
                return self::CATEGORIAS[$k];
            }
        }
        $libre = trim((string) ($f['categoria'] ?? ''));

        return [$libre !== '' ? Str::limit($libre, 60, '') : null, null];
    }

    private function tipoServicio(mixed $v): ?string
    {
        return match (self::clave((string) $v)) {
            'recurrente' => 'Recurrente',
            'esporadico' => 'Esporádico',
            'factura por p s', 'factura por pys' => 'Factura por P&S',
            '', 'no aplica', 'nula', 'gruas' => null,
            default => mb_strlen(trim((string) $v)) > 1 ? Str::limit(trim((string) $v), 40, '') : null,
        };
    }

    private function centroUnico(): ?int
    {
        $ids = CentroCosto::where('activo', true)->limit(2)->pluck('id');

        return $ids->count() === 1 ? $ids->first() : (CentroCosto::where('activo', true)->where('codigo', 'like', '%-GEN')->value('id'));
    }

    /** "Art.Aseo " → "art aseo"; "N° Observaciones" → "n observaciones". */
    private static function clave(string $v): string
    {
        $v = Str::lower(Str::ascii($v));

        return trim(preg_replace('/[^a-z0-9]+/', ' ', $v));
    }
}
