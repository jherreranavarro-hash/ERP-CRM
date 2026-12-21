<?php

namespace App\Modules\Acreedores;

use App\Models\User;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Support\Importacion\LectorXlsx;
use App\Support\Rut;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Boletas de honorarios recibidas. La empresa retiene el impuesto (tasa del
 * mantenedor tributario: 15,25 % en 2026) salvo que el emisor lo pague él mismo.
 * Asiento: gasto bruto al centro, retención por pagar y líquido por pagar al prestador.
 */
class Honorarios
{
    public const ORIGEN = 'boleta_honorarios';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria) {}

    /** @return array{tasa:float, retencion:int, liquido:int} */
    public function calcular(int $bruto, string $retiene = 'receptor', ?float $tasa = null): array
    {
        $tasa ??= (float) $this->parametros->valor('tributario.retencion_honorarios_pct');
        $retencion = $retiene === 'receptor' ? (int) round($bruto * $tasa / 100, 0, PHP_ROUND_HALF_UP) : 0;

        return ['tasa' => $tasa, 'retencion' => $retencion, 'liquido' => $bruto - $retencion];
    }

    /** Registra la boleta; bajo el umbral del mantenedor de aprobaciones se contabiliza de inmediato. */
    public function registrar(array $datos, User $user, ?int $retencionInformada = null): BoletaHonorarios
    {
        return DB::transaction(function () use ($datos, $user, $retencionInformada) {
            $c = $this->calcular((int) $datos['monto_bruto'], $datos['retiene'] ?? 'receptor');
            if ($retencionInformada !== null) {
                // Lo que informa el SII manda (boletas de años con otra tasa).
                $c['retencion'] = $retencionInformada;
                $c['liquido'] = (int) $datos['monto_bruto'] - $retencionInformada;
                $c['tasa'] = $datos['monto_bruto'] > 0 ? round($retencionInformada * 100 / $datos['monto_bruto'], 2) : 0;
            }
            $datos['cuenta_id'] = ($datos['cuenta_id'] ?? null) ?: $this->contabilidad->cuenta('honorarios')->id;
            $b = BoletaHonorarios::create($datos + [
                'tasa_retencion' => $c['tasa'], 'retencion' => $c['retencion'], 'liquido' => $c['liquido'],
                'creado_por' => $user->id,
            ]);
            $this->auditoria->registrar('honorarios.registrar', $b, null, ['bruto' => $b->monto_bruto, 'retencion' => $b->retencion]);
            if ($b->monto_bruto <= (int) $this->parametros->valor('aprobaciones.imputacion_monto')) {
                $this->contabilizar($b, $user);
            }

            return $b->fresh();
        });
    }

    public function aprobar(BoletaHonorarios $b, User $user): BoletaHonorarios
    {
        return DB::transaction(function () use ($b, $user) {
            $b = BoletaHonorarios::whereKey($b->id)->lockForUpdate()->firstOrFail();
            if ($b->estado !== 'pendiente') {
                throw ValidationException::withMessages(['boleta' => 'Solo se aprueba una boleta por aprobar.']);
            }
            if ($b->creado_por === $user->id) {
                throw ValidationException::withMessages(['boleta' => 'Quien registra la boleta no puede aprobarla: debe hacerlo otra persona.']);
            }
            $this->contabilizar($b, $user);

            return $b->fresh();
        });
    }

    public function anular(BoletaHonorarios $b, User $user, string $motivo): BoletaHonorarios
    {
        if (trim($motivo) === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo.']);
        }

        return DB::transaction(function () use ($b, $user, $motivo) {
            $b = BoletaHonorarios::whereKey($b->id)->lockForUpdate()->firstOrFail();
            if ($b->estado === 'anulada') {
                throw ValidationException::withMessages(['boleta' => 'La boleta ya está anulada.']);
            }
            if ($b->estado_pago === 'pagada') {
                throw ValidationException::withMessages(['boleta' => 'La boleta ya está pagada: no se puede anular.']);
            }
            if ($b->asiento_id) {
                $this->contabilidad->revertir(Asiento::findOrFail($b->asiento_id), $user, "Anulación de boleta de honorarios: {$motivo}");
            }
            $b->forceFill(['estado' => 'anulada'])->save();
            $this->auditoria->registrar('honorarios.anular', $b, null, ['motivo' => $motivo]);

            return $b;
        });
    }

    /**
     * Carga el informe "Boletas de honorarios electrónicas recibidas" del SII (CSV o .xlsx)
     * o una planilla con las mismas columnas. Idempotente por emisor y número.
     *
     * @return array{filas:int, nuevas:int, existentes:int, anuladas:int, prestadores_nuevos:int, omitidas:list<string>}
     */
    public function importar(string $ruta, string $nombre, User $user, ?int $centroCostoId = null): array
    {
        $filas = str_ends_with(Str::lower($nombre), '.xlsx') ? LectorXlsx::filas($ruta) : $this->csv($ruta);
        $mapa = null;
        $inicio = 0;
        foreach (array_slice($filas, 0, 15, true) as $i => $f) {
            $m = [];
            foreach ($f as $col => $v) {
                $k = trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $v))));
                $campo = match (true) {
                    in_array($k, ['n boleta', 'nro boleta', 'numero', 'n', 'folio', 'numero boleta'], true) => 'numero',
                    in_array($k, ['fecha', 'fecha boleta', 'fecha emision'], true) => 'fecha',
                    $k === 'estado' => 'estado',
                    in_array($k, ['rut emisor', 'rut', 'rut prestador'], true) => 'rut',
                    in_array($k, ['nombre o razon social', 'razon social', 'nombre', 'emisor'], true) => 'nombre',
                    in_array($k, ['brutos', 'bruto', 'monto bruto', 'honorario bruto'], true) => 'bruto',
                    in_array($k, ['retenido', 'retencion', 'monto retenido'], true) => 'retenido',
                    default => null,
                };
                if ($campo && ! in_array($campo, $m, true)) {
                    $m[$col] = $campo;
                }
            }
            if (in_array('numero', $m, true) && in_array('rut', $m, true) && in_array('bruto', $m, true)) {
                [$mapa, $inicio] = [$m, $i + 1];
                break;
            }
        }
        if (! $mapa) {
            throw new RuntimeException('No se encontraron las columnas N° Boleta, Rut Emisor y Brutos.');
        }

        $centroCostoId ??= CentroCosto::where('activo', true)->where('codigo', 'like', '%-GEN')->value('id');
        $r = ['filas' => 0, 'nuevas' => 0, 'existentes' => 0, 'anuladas' => 0, 'prestadores_nuevos' => 0, 'omitidas' => []];
        DB::transaction(function () use ($filas, $mapa, $inicio, $user, $centroCostoId, &$r) {
            for ($i = $inicio; $i < count($filas); $i++) {
                $f = [];
                foreach ($mapa as $col => $campo) {
                    $f[$campo] = is_string($v = $filas[$i][$col] ?? null) ? trim($v) : $v;
                }
                if (($f['rut'] ?? '') === '' || $f['rut'] === null) {
                    continue;
                }
                $r['filas']++;
                $linea = 'Fila '.($i + 1);
                if (Str::upper((string) ($f['estado'] ?? '')) === 'ANULADA' || Str::upper((string) ($f['estado'] ?? '')) === 'NULA') {
                    $r['anuladas']++;

                    continue;
                }
                $rut = Rut::normalizar((string) $f['rut']);
                $numero = (int) preg_replace('/\D/', '', (string) $f['numero']);
                $bruto = (int) preg_replace('/[^\d]/', '', (string) $f['bruto']);
                $fecha = LectorXlsx::fecha($f['fecha'] ?? null) ?? LectorXlsx::fecha(substr((string) ($f['fecha'] ?? ''), 0, 10));
                if (! Rut::valido($rut) || $numero <= 0 || $bruto <= 0 || ! $fecha) {
                    $r['omitidas'][] = "{$linea}: RUT, número, monto o fecha no válidos.";

                    continue;
                }
                $t = Tercero::withTrashed()->where('rut', $rut)->first();
                if (! $t) {
                    $t = Tercero::create(['rut' => $rut, 'razon_social' => Str::limit((string) ($f['nombre'] ?? $rut), 150, ''), 'tipo' => 'honorarios', 'plazo_pago_dias' => 0, 'activo' => true]);
                    $r['prestadores_nuevos']++;
                }
                if (BoletaHonorarios::where(['tercero_id' => $t->id, 'numero' => $numero])->exists()) {
                    $r['existentes']++;

                    continue;
                }
                $retenido = isset($f['retenido']) && $f['retenido'] !== '' && $f['retenido'] !== null ? (int) preg_replace('/[^\d]/', '', (string) $f['retenido']) : null;
                $this->registrar([
                    'tercero_id' => $t->id, 'numero' => $numero, 'fecha' => $fecha, 'monto_bruto' => $bruto,
                    'retiene' => $retenido === 0 ? 'emisor' : 'receptor',
                    'cuenta_id' => $t->cuenta_gasto_id, 'centro_costo_id' => $t->centro_costo_id ?? $centroCostoId, 'origen' => 'planilla',
                ], $user, $retenido);
                $r['nuevas']++;
            }
        });

        return $r;
    }

    private function contabilizar(BoletaHonorarios $b, User $user): void
    {
        $b->loadMissing('tercero');
        $lineas = [
            ['cuenta_id' => $b->cuenta_id, 'centro_costo_id' => $b->centro_costo_id, 'debe' => $b->monto_bruto, 'glosa' => $b->glosa],
            ['cuenta_id' => $this->contabilidad->cuenta('retencion_honorarios')->id, 'haber' => $b->retencion],
            ['cuenta_id' => $this->contabilidad->cuenta('honorarios_por_pagar')->id, 'haber' => $b->liquido, 'glosa' => $b->tercero->rut],
        ];
        $asiento = $this->contabilidad->registrar($b->fecha->format('Y-m-d'), "Boleta de honorarios N° {$b->numero} de {$b->tercero->razon_social}", $lineas, $user, 'automatico', [self::ORIGEN, $b->id]);
        $b->forceFill(['estado' => 'contabilizada', 'aprobado_por' => $user->id, 'aprobado_at' => now(), 'asiento_id' => $asiento->id])->save();
    }

    /** @return list<list<string>> */
    private function csv(string $ruta): array
    {
        $texto = (string) file_get_contents($ruta, length: 10 * 1024 * 1024);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
        }
        $lineas = preg_split('/\r\n|\n|\r/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $texto)));
        $sep = substr_count($lineas[0] ?? '', ';') >= substr_count($lineas[0] ?? '', ',') ? ';' : ',';

        return array_map(fn ($l) => str_getcsv($l, $sep), $lineas);
    }
}
