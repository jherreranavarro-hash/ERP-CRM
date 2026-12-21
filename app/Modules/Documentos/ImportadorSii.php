<?php

namespace App\Modules\Documentos;

use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Support\Importacion\LectorXlsx;
use App\Support\Rut;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Documentos que llegan del SII por carga de archivos:
 *  - RCV: el CSV "Detalle de compras" que se descarga del Registro de Compras y Ventas.
 *  - XML: el EnvioDTE (o DTE suelto) que el proveedor manda por correo.
 * Lo que trae el SII manda en montos y fechas; el estado de pago y la imputación
 * que ya existan se conservan. Los dos son idempotentes por emisor, tipo y folio.
 */
class ImportadorSii
{
    private const COLUMNAS_RCV = [
        'tipo doc' => 'tipo', 'rut proveedor' => 'rut', 'razon social' => 'razon', 'folio' => 'folio',
        'fecha docto' => 'fecha', 'fecha recepcion' => 'recepcion', 'monto exento' => 'exento', 'monto neto' => 'neto',
        'monto iva recuperable' => 'iva', 'monto iva no recuperable' => 'iva_no_rec', 'monto total' => 'total',
    ];

    /** @var array<int, ?int> */
    private array $centroGeneral = [];

    public function __construct(private Tenancy $tenancy) {}

    /** @return array{filas:int, nuevos:int, actualizados:int, sin_cambios:int, proveedores_nuevos:int, omitidas:list<string>} */
    public function importarRcv(string $ruta): array
    {
        $texto = (string) file_get_contents($ruta, length: 20 * 1024 * 1024);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
        }
        $texto = preg_replace('/^\xEF\xBB\xBF/', '', $texto);
        $lineas = preg_split('/\r\n|\n|\r/', trim($texto));
        $sep = substr_count($lineas[0] ?? '', ';') >= substr_count($lineas[0] ?? '', ',') ? ';' : ',';
        $mapa = [];
        foreach (str_getcsv($lineas[0] ?? '', $sep) as $i => $h) {
            if ($campo = self::COLUMNAS_RCV[self::clave($h)] ?? null) {
                $mapa[$i] = $campo;
            }
        }
        foreach (['tipo', 'rut', 'folio', 'total'] as $obligatorio) {
            if (! in_array($obligatorio, $mapa, true)) {
                throw new RuntimeException('El archivo no parece un detalle de compras del RCV: faltan las columnas Tipo Doc, RUT Proveedor, Folio o Monto Total.');
            }
        }

        $r = $this->resumen();

        return $this->transaccion(function () use ($lineas, $sep, $mapa, &$r) {
            foreach (array_slice($lineas, 1) as $n => $linea) {
                if (trim($linea) === '') {
                    continue;
                }
                $celdas = str_getcsv($linea, $sep);
                $f = [];
                foreach ($mapa as $i => $campo) {
                    $f[$campo] = trim((string) ($celdas[$i] ?? ''));
                }
                $r['filas']++;
                $tipo = (int) $f['tipo'];
                $num = fn (string $k) => isset($f[$k]) && $f[$k] !== '' ? (int) preg_replace('/[^\d-]/', '', $f[$k]) : null;
                $this->registrar([
                    'rut' => $f['rut'], 'razon' => $f['razon'] ?? '', 'tipo' => $tipo, 'folio' => $f['folio'],
                    'fecha' => LectorXlsx::fecha(substr($f['fecha'] ?? '', 0, 10)),
                    'recepcion' => LectorXlsx::fecha(substr($f['recepcion'] ?? '', 0, 10)),
                    'neto' => $num('neto') ?? 0, 'exento' => $num('exento') ?? 0, 'iva' => $num('iva') ?? 0, 'iva_no_rec' => $num('iva_no_rec') ?: null,
                    'total' => $num('total'),
                ], 'rcv', 'Fila '.($n + 2), $r);
            }

            return $r;
        });
    }

    /**
     * @param  array<string,string>  $archivos  nombre => contenido XML
     * @return array{filas:int, nuevos:int, actualizados:int, sin_cambios:int, proveedores_nuevos:int, omitidas:list<string>}
     */
    public function importarXml(array $archivos): array
    {
        $empresa = $this->tenancy->empresa();
        $r = $this->resumen();

        return $this->transaccion(function () use ($archivos, $empresa, &$r) {
            foreach ($archivos as $nombre => $contenido) {
                $previo = libxml_use_internal_errors(true);
                // Sin entidades externas ni red: un XML de un tercero no debe poder leer archivos del servidor.
                $xml = str_contains($contenido, '<!DOCTYPE') ? false : simplexml_load_string($contenido, options: LIBXML_NONET | LIBXML_COMPACT);
                libxml_clear_errors();
                libxml_use_internal_errors($previo);
                if ($xml === false) {
                    $r['omitidas'][] = "{$nombre}: no es un XML válido.";

                    continue;
                }
                $documentos = $xml->xpath('//*[local-name()="Documento"]') ?: [];
                if (! $documentos) {
                    $r['omitidas'][] = "{$nombre}: no trae documentos tributarios (DTE).";

                    continue;
                }
                foreach ($documentos as $doc) {
                    $r['filas']++;
                    $v = fn (string $ruta) => trim((string) ($doc->xpath($ruta)[0] ?? ''));
                    $enc = './*[local-name()="Encabezado"]';
                    $tipo = (int) $v("{$enc}/*[local-name()=\"IdDoc\"]/*[local-name()=\"TipoDTE\"]");
                    $folio = $v("{$enc}/*[local-name()=\"IdDoc\"]/*[local-name()=\"Folio\"]");
                    $receptor = Rut::normalizar($v("{$enc}/*[local-name()=\"Receptor\"]/*[local-name()=\"RUTRecep\"]"));
                    $etiqueta = "{$nombre} (tipo {$tipo}, folio {$folio})";
                    if ($receptor !== $empresa->rut) {
                        $r['omitidas'][] = "{$etiqueta}: el receptor es {$receptor}, no {$empresa->rut}.";

                        continue;
                    }
                    $tot = fn (string $c) => ($x = $v("{$enc}/*[local-name()=\"Totales\"]/*[local-name()=\"{$c}\"]")) !== '' ? (int) $x : null;
                    $detalle = [];
                    foreach ($doc->xpath('./*[local-name()="Detalle"]') ?: [] as $d) {
                        $c = fn (string $k) => trim((string) ($d->xpath("./*[local-name()=\"{$k}\"]")[0] ?? ''));
                        $detalle[] = ['nombre' => Str::limit($c('NmbItem'), 120, ''), 'cantidad' => $c('QtyItem') !== '' ? (float) $c('QtyItem') : null,
                            'precio' => $c('PrcItem') !== '' ? (float) $c('PrcItem') : null, 'monto' => (int) $c('MontoItem')];
                        if (count($detalle) >= 200) {
                            break;
                        }
                    }
                    $emisor = "{$enc}/*[local-name()=\"Emisor\"]";
                    $doc = $this->registrar([
                        'rut' => $v("{$emisor}/*[local-name()=\"RUTEmisor\"]"),
                        'razon' => $v("{$emisor}/*[local-name()=\"RznSoc\"]"),
                        'giro' => $v("{$emisor}/*[local-name()=\"GiroEmis\"]"),
                        'tipo' => $tipo, 'folio' => $folio,
                        'fecha' => LectorXlsx::fecha($v("{$enc}/*[local-name()=\"IdDoc\"]/*[local-name()=\"FchEmis\"]")),
                        'vencimiento' => LectorXlsx::fecha($v("{$enc}/*[local-name()=\"IdDoc\"]/*[local-name()=\"FchVenc\"]")),
                        'neto' => $tot('MntNeto') ?? 0, 'exento' => $tot('MntExe') ?? 0, 'iva' => $tot('IVA') ?? 0, 'iva_no_rec' => null, 'total' => $tot('MntTotal'),
                        'detalle' => $detalle,
                    ], 'xml', $etiqueta, $r);
                    if ($doc) {
                        $ruta = sprintf('documentos/xml/%d/%s_%d_%d.xml', $empresa->id, $doc->tercero->rut, $doc->tipo_dte, $doc->folio);
                        Storage::disk('local')->put($ruta, $contenido);
                        $doc->forceFill(['xml_ruta' => $ruta])->saveQuietly();
                    }
                }
            }

            return $r;
        });
    }

    /** Crea o completa un documento con los datos del SII. Devuelve null si la fila no sirve. */
    private function registrar(array $f, string $origen, string $etiqueta, array &$r): ?DocumentoCompra
    {
        $rut = Rut::normalizar($f['rut']);
        if (! Rut::valido($rut)) {
            $r['omitidas'][] = "{$etiqueta}: RUT del emisor «{$f['rut']}» no válido.";

            return null;
        }
        if (! array_key_exists($f['tipo'], DocumentoCompra::TIPOS)) {
            $r['omitidas'][] = "{$etiqueta}: tipo de documento {$f['tipo']} no se registra en compras.";

            return null;
        }
        if (! ctype_digit((string) $f['folio']) || (int) $f['folio'] <= 0 || $f['total'] === null) {
            $r['omitidas'][] = "{$etiqueta}: sin folio o sin monto total.";

            return null;
        }

        $tercero = Tercero::withTrashed()->where('rut', $rut)->first();
        if (! $tercero) {
            $tercero = Tercero::create(['rut' => $rut, 'razon_social' => Str::limit($f['razon'] ?: $rut, 150, ''), 'giro' => ($f['giro'] ?? '') !== '' ? Str::limit($f['giro'], 150, '') : null,
                'tipo' => 'proveedor', 'plazo_pago_dias' => 30, 'activo' => true]);
            $r['proveedores_nuevos']++;
        }

        $datos = array_filter([
            'fecha_emision' => $f['fecha'],
            'fecha_recepcion' => $f['recepcion'] ?? null,
            'monto_neto' => $f['neto'], 'monto_exento' => $f['exento'], 'monto_iva' => $f['iva'], 'iva_no_recuperable' => $f['iva_no_rec'],
            'monto_total' => abs((int) $f['total']),
            'detalle' => $f['detalle'] ?? null,
        ], fn ($v) => $v !== null);
        if ($origen === 'rcv') {
            $datos['en_rcv'] = true;
        }
        if (! empty($f['vencimiento'])) {
            $datos['fecha_vencimiento'] = $f['vencimiento'];
        }

        $doc = DocumentoCompra::where(['tercero_id' => $tercero->id, 'tipo_dte' => $f['tipo'], 'folio' => (int) $f['folio']])->first();
        if (! $doc) {
            $fecha = $datos['fecha_emision'] ?? null;
            $doc = DocumentoCompra::create($datos + [
                'tercero_id' => $tercero->id, 'tipo_dte' => $f['tipo'], 'folio' => (int) $f['folio'], 'origen' => $origen, 'estado_pago' => 'pendiente',
                'fecha_vencimiento' => $datos['fecha_vencimiento'] ?? ($fecha ? date('Y-m-d', strtotime("{$fecha} +{$tercero->plazo_pago_dias} days")) : null),
                'cuenta_gasto_id' => $tercero->cuenta_gasto_id, 'centro_costo_id' => $tercero->centro_costo_id ?? $this->centroGeneral(),
            ]);
            $r['nuevos']++;

            return $doc->setRelation('tercero', $tercero);
        }

        if ($doc->estado_imputacion === 'aprobado' && $doc->monto_total !== $datos['monto_total']) {
            $r['omitidas'][] = "{$etiqueta}: ya está contabilizado por $".number_format($doc->monto_total, 0, ',', '.').' y el SII informa $'.number_format($datos['monto_total'], 0, ',', '.').'. Revísalo a mano.';

            return $doc->setRelation('tercero', $tercero);
        }
        $doc->fill($datos);
        if ($doc->isDirty()) {
            if ($doc->isDirty('monto_total') && $doc->getOriginal('monto_total') !== null) {
                $doc->observacion = Str::limit(trim(($doc->observacion ? $doc->observacion.' · ' : '').'Monto corregido según SII (antes $'.number_format($doc->getOriginal('monto_total'), 0, ',', '.').').'), 497);
            }
            if ($doc->estado_imputacion === 'imputado' && $doc->isDirty(['monto_neto', 'monto_exento', 'monto_iva', 'monto_total'])) {
                // El reparto se hizo sobre otros montos: vuelve a la bandeja.
                $doc->imputaciones()->delete();
                $doc->forceFill(['estado_imputacion' => 'pendiente', 'imputado_por' => null, 'imputado_at' => null]);
            }
            $doc->save();
            $r['actualizados']++;
        } else {
            $r['sin_cambios']++;
        }

        return $doc->setRelation('tercero', $tercero);
    }

    private function centroGeneral(): ?int
    {
        return $this->centroGeneral[$this->tenancy->id()] ??= CentroCosto::where('activo', true)->where('codigo', 'like', '%-GEN')->value('id')
            ?? CentroCosto::where('activo', true)->orderBy('id')->value('id');
    }

    private function resumen(): array
    {
        return ['filas' => 0, 'nuevos' => 0, 'actualizados' => 0, 'sin_cambios' => 0, 'proveedores_nuevos' => 0, 'omitidas' => []];
    }

    private function transaccion(callable $fn): array
    {
        return DB::transaction($fn);
    }

    private static function clave(string $v): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($v))));
    }
}
