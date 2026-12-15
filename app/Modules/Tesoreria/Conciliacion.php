<?php

namespace App\Modules\Tesoreria;

use App\Models\User;
use App\Modules\Core\Auditoria\Auditoria;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\AsientoLinea;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Tesoreria\Models\MovimientoBancario;
use App\Support\Importacion\LectorXlsx;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Conciliación bancaria: la cartola del banco (CSV o Excel) se cruza con las
 * líneas contables de la cuenta bancaria. El cruce automático exige el mismo
 * monto y una fecha dentro de la tolerancia del mantenedor; los cargos que no
 * están en la contabilidad (comisiones, intereses) se registran desde aquí.
 */
class Conciliacion
{
    public const ORIGEN = 'movimiento_bancario';

    public function __construct(private Contabilidad $contabilidad, private Parametros $parametros, private Auditoria $auditoria) {}

    /** @return array{filas:int, nuevos:int, repetidos:int, conciliados:int, omitidas:list<string>} */
    public function importarCartola(CuentaBancaria $cuenta, string $ruta, string $nombre, User $user): array
    {
        $filas = str_ends_with(Str::lower($nombre), '.xlsx') ? LectorXlsx::filas($ruta) : $this->csv($ruta);
        [$inicio, $mapa] = $this->encabezados($filas);
        $r = ['filas' => 0, 'nuevos' => 0, 'repetidos' => 0, 'conciliados' => 0, 'omitidas' => []];
        $vistos = [];

        DB::transaction(function () use ($cuenta, $filas, $inicio, $mapa, &$r, &$vistos) {
            for ($i = $inicio; $i < count($filas); $i++) {
                $f = [];
                foreach ($mapa as $col => $campo) {
                    $f[$campo] = $filas[$i][$col] ?? null;
                }
                if (blank($f['fecha'] ?? null)) {
                    continue;
                }
                $r['filas']++;
                $fecha = LectorXlsx::fecha($f['fecha']) ?? LectorXlsx::fecha(substr(trim((string) $f['fecha']), 0, 10));
                $monto = isset($f['monto']) ? self::numero($f['monto']) : (self::numero($f['abono'] ?? 0) - abs(self::numero($f['cargo'] ?? 0)));
                if (! $fecha || $monto === 0) {
                    $r['omitidas'][] = 'Fila '.($i + 1).': sin fecha válida o sin monto.';

                    continue;
                }
                $desc = Str::limit(trim(preg_replace('/\s+/u', ' ', (string) ($f['descripcion'] ?? ''))) ?: 'Sin descripción', 200, '');
                $ref = filled($f['referencia'] ?? null) ? Str::limit(trim((string) $f['referencia']), 60, '') : null;
                $saldo = filled($f['saldo'] ?? null) ? self::numero($f['saldo']) : null;
                $base = "{$fecha}|{$desc}|{$ref}|{$monto}|{$saldo}";
                $vistos[$base] = ($vistos[$base] ?? 0) + 1;   // dos movimientos idénticos el mismo día son distintos
                $huella = hash('sha256', $base.'|'.$vistos[$base]);
                if (MovimientoBancario::where(['cuenta_bancaria_id' => $cuenta->id, 'huella' => $huella])->exists()) {
                    $r['repetidos']++;

                    continue;
                }
                MovimientoBancario::create(['cuenta_bancaria_id' => $cuenta->id, 'fecha' => $fecha, 'descripcion' => $desc, 'referencia' => $ref, 'monto' => $monto, 'saldo' => $saldo, 'huella' => $huella]);
                $r['nuevos']++;
            }
        });
        $r['conciliados'] = $this->automatica($cuenta, $user);

        return $r;
    }

    /** Cruza cada movimiento pendiente con la única línea contable de igual monto dentro de la tolerancia. */
    public function automatica(CuentaBancaria $cuenta, User $user): int
    {
        $n = 0;
        MovimientoBancario::where(['cuenta_bancaria_id' => $cuenta->id, 'estado' => 'pendiente'])->orderBy('fecha')->orderBy('id')
            ->each(function (MovimientoBancario $m) use ($cuenta, $user, &$n) {
                $candidatas = $this->candidatas($m, $cuenta);
                if ($candidatas->count() === 1) {
                    $this->marcar($m, $candidatas->first()->id, $user);
                    $n++;
                }
            });

        return $n;
    }

    /** @return Collection<int, AsientoLinea> líneas de la cuenta bancaria con el mismo monto, aún sin conciliar */
    public function candidatas(MovimientoBancario $m, ?CuentaBancaria $cuenta = null, ?int $dias = null): Collection
    {
        $cuenta ??= $m->cuentaBancaria;
        $dias ??= (int) $this->parametros->valor('conciliacion.dias_tolerancia');
        $f = CarbonImmutable::parse($m->fecha);

        return AsientoLinea::query()->with('asiento:id,numero,fecha,glosa')
            ->where('cuenta_id', $cuenta->cuenta_contable_id)
            ->where($m->monto > 0 ? 'debe' : 'haber', abs($m->monto))
            ->whereHas('asiento', fn ($q) => $q->whereBetween('fecha', [$f->subDays($dias)->toDateString(), $f->addDays($dias)->toDateString()]))
            ->whereNotIn('id', MovimientoBancario::whereNotNull('asiento_linea_id')->select('asiento_linea_id'))
            ->orderBy('id')->get();
    }

    public function conciliar(MovimientoBancario $m, int $lineaId, User $user): MovimientoBancario
    {
        return DB::transaction(function () use ($m, $lineaId, $user) {
            $m = MovimientoBancario::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($m->estado !== 'pendiente') {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento ya está conciliado o ignorado.']);
            }
            $l = AsientoLinea::find($lineaId);
            $cuenta = CuentaBancaria::findOrFail($m->cuenta_bancaria_id);
            if (! $l || $l->cuenta_id !== $cuenta->cuenta_contable_id || ($m->monto > 0 ? $l->debe : $l->haber) !== abs($m->monto)) {
                throw ValidationException::withMessages(['linea' => 'La línea contable no es de esta cuenta bancaria o no tiene el mismo monto.']);
            }
            if (MovimientoBancario::where('asiento_linea_id', $l->id)->exists()) {
                throw ValidationException::withMessages(['linea' => 'Esa línea contable ya está conciliada con otro movimiento.']);
            }

            return $this->marcar($m, $l->id, $user);
        });
    }

    /** Registra en la contabilidad un movimiento que solo está en el banco (comisión, interés, abono) y lo concilia. */
    public function registrarAsiento(MovimientoBancario $m, int $cuentaId, ?int $centroId, string $glosa, User $user): MovimientoBancario
    {
        return DB::transaction(function () use ($m, $cuentaId, $centroId, $glosa, $user) {
            $m = MovimientoBancario::whereKey($m->id)->lockForUpdate()->firstOrFail();
            if ($m->estado !== 'pendiente') {
                throw ValidationException::withMessages(['movimiento' => 'El movimiento ya está conciliado o ignorado.']);
            }
            $cuenta = CuentaBancaria::findOrFail($m->cuenta_bancaria_id);
            $contra = CuentaContable::where('activa', true)->find($cuentaId) ?? throw ValidationException::withMessages(['cuenta_id' => 'Cuenta no válida.']);
            if ($contra->id === $cuenta->cuenta_contable_id) {
                throw ValidationException::withMessages(['cuenta_id' => 'Elige la contrapartida, no la cuenta del banco.']);
            }
            $monto = abs($m->monto);
            $banco = ['cuenta_id' => $cuenta->cuenta_contable_id, 'glosa' => Str::limit($m->descripcion, 200, '')] + ($m->monto > 0 ? ['debe' => $monto] : ['haber' => $monto]);
            $otra = ['cuenta_id' => $contra->id, 'centro_costo_id' => $centroId] + ($m->monto > 0 ? ['haber' => $monto] : ['debe' => $monto]);
            $asiento = $this->contabilidad->registrar($m->fecha->format('Y-m-d'), trim($glosa) ?: $m->descripcion, [$banco, $otra], $user, 'automatico', [self::ORIGEN, $m->id]);
            $linea = $asiento->lineas()->where('cuenta_id', $cuenta->cuenta_contable_id)->firstOrFail();

            return $this->marcar($m, $linea->id, $user);
        });
    }

    public function ignorar(MovimientoBancario $m, User $user): MovimientoBancario
    {
        if ($m->estado !== 'pendiente') {
            throw ValidationException::withMessages(['movimiento' => 'Solo se ignora un movimiento pendiente.']);
        }
        $m->forceFill(['estado' => 'ignorado', 'conciliado_por' => $user->id, 'conciliado_at' => now()])->save();

        return $m;
    }

    public function deshacer(MovimientoBancario $m, User $user): MovimientoBancario
    {
        if ($m->estado === 'pendiente') {
            throw ValidationException::withMessages(['movimiento' => 'El movimiento está pendiente.']);
        }
        $m->forceFill(['estado' => 'pendiente', 'asiento_linea_id' => null, 'conciliado_por' => null, 'conciliado_at' => null])->save();
        $this->auditoria->registrar('conciliacion.deshacer', null, null, ['movimiento' => $m->id, 'por' => $user->id]);

        return $m;
    }

    private function marcar(MovimientoBancario $m, int $lineaId, User $user): MovimientoBancario
    {
        $m->forceFill(['estado' => 'conciliado', 'asiento_linea_id' => $lineaId, 'conciliado_por' => $user->id, 'conciliado_at' => now()])->save();

        return $m;
    }

    /** "1.234.567" → 1234567; "-1.234,50" → -1235; números de Excel tal cual. */
    public static function numero(mixed $v): int
    {
        if (is_int($v) || is_float($v)) {
            return (int) round($v);
        }
        $s = trim((string) $v);
        if ($s === '') {
            return 0;
        }
        $negativo = str_starts_with($s, '-') || (str_starts_with($s, '(') && str_ends_with($s, ')'));
        $s = preg_replace('/[^\d,]/', '', $s);
        $s = str_replace(',', '.', $s);

        return ($negativo ? -1 : 1) * (int) round((float) $s);
    }

    private function encabezados(array $filas): array
    {
        foreach (array_slice($filas, 0, 25, true) as $i => $fila) {
            $mapa = [];
            foreach ($fila as $col => $v) {
                $k = trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $v))));
                $campo = match (true) {
                    in_array($k, ['fecha', 'fecha movimiento', 'fecha contable', 'fecha operacion'], true) => 'fecha',
                    in_array($k, ['descripcion', 'glosa', 'detalle', 'descripcion movimiento', 'concepto'], true) => 'descripcion',
                    in_array($k, ['n documento', 'documento', 'referencia', 'n operacion', 'nro documento', 'numero documento'], true) => 'referencia',
                    in_array($k, ['cargo', 'cargos', 'giros', 'cargos clp', 'debito'], true) => 'cargo',
                    in_array($k, ['abono', 'abonos', 'depositos', 'abonos clp', 'credito'], true) => 'abono',
                    in_array($k, ['monto', 'importe'], true) => 'monto',
                    in_array($k, ['saldo', 'saldo diario', 'saldo contable'], true) => 'saldo',
                    default => null,
                };
                if ($campo && ! in_array($campo, $mapa, true)) {
                    $mapa[$col] = $campo;
                }
            }
            if (in_array('fecha', $mapa, true) && (in_array('monto', $mapa, true) || (in_array('cargo', $mapa, true) && in_array('abono', $mapa, true)))) {
                return [$i + 1, $mapa];
            }
        }

        throw new RuntimeException('No se encontraron las columnas de la cartola: Fecha y Cargos/Abonos (o Monto).');
    }

    private function csv(string $ruta): array
    {
        $texto = (string) file_get_contents($ruta, length: 10 * 1024 * 1024);
        if (! mb_check_encoding($texto, 'UTF-8')) {
            $texto = mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
        }
        $lineas = preg_split('/\r\n|\n|\r/', trim(preg_replace('/^\xEF\xBB\xBF/', '', $texto)));
        // Las cartolas suelen traer líneas de título antes de los encabezados: el separador se mide en la fila de "Fecha".
        $muestra = collect($lineas)->take(25)->first(fn ($l) => stripos(Str::ascii($l), 'fecha') !== false) ?? ($lineas[0] ?? '');
        $sep = substr_count($muestra, ';') >= substr_count($muestra, ',') ? ';' : (substr_count($muestra, "\t") > substr_count($muestra, ',') ? "\t" : ',');

        return array_map(fn ($l) => str_getcsv($l, $sep), $lineas);
    }
}
