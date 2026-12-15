<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Acreedores\Honorarios;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Imputacion;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Modules\Tesoreria\Conciliacion;
use App\Modules\Tesoreria\Models\MovimientoBancario;
use App\Modules\Tesoreria\Models\NominaPago;
use App\Modules\Tesoreria\Nominas;
use App\Modules\Tesoreria\Vencimientos;
use App\Support\Rut;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fase 4: tesorería (vencimientos, nóminas de pago, conciliación bancaria). Datos ficticios. */
class TesoreriaTest extends TestCase
{
    private Empresa $empresa;

    private User $tesorero;

    private User $otro;

    private CentroCosto $centro;

    private CuentaBancaria $cuenta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa(['rut' => '76086428-5']);
        $this->tesorero = $this->usuario($this->empresa, 'Tesorero');
        $this->otro = $this->usuario($this->empresa, 'Contador');
        $this->en(function () {
            $c = app(Contabilidad::class);
            $c->asegurarPlan();
            $u = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
            $this->centro = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-GEN', 'nombre' => 'General']);
            $this->cuenta = CuentaBancaria::create(['banco' => 'Banco Ficticio', 'numero' => '000123', 'nombre' => 'Pago proveedores', 'tipo' => 'corriente', 'cuenta_contable_id' => $c->cuenta('banco')->id, 'activa' => true]);
        });
    }

    private function en(callable $fn): mixed
    {
        return app(Tenancy::class)->como($this->empresa, $fn);
    }

    private function falla(callable $fn, string $texto): void
    {
        try {
            $fn();
            $this->fail('Debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($texto, implode(' ', $e->validator->errors()->all()));
        }
    }

    private function saldo(string $clave): int
    {
        return $this->en(fn () => (int) (app(Contabilidad::class)->saldos(null, '2030-12-31')->firstWhere('codigo', app(Contabilidad::class)->cuenta($clave)->codigo)->saldo ?? 0));
    }

    private function tercero(string $cuerpo, string $tipo = 'proveedor'): Tercero
    {
        return $this->en(fn () => Tercero::firstOrCreate(['rut' => $cuerpo.'-'.Rut::dv($cuerpo)], ['razon_social' => "Tercero {$cuerpo}", 'tipo' => $tipo, 'plazo_pago_dias' => 30]));
    }

    /** Documento contabilizado (bajo el umbral se aprueba al imputar). */
    private function documento(int $neto, int $tipo = 33, string $rut = '76555555', bool $contabilizar = true, array $extra = []): DocumentoCompra
    {
        $t = $this->tercero($rut);

        return $this->en(function () use ($neto, $tipo, $t, $contabilizar, $extra) {
            $iva = (int) round($neto * 0.19);
            $d = DocumentoCompra::create(array_merge(['tercero_id' => $t->id, 'tipo_dte' => $tipo, 'folio' => random_int(1, 999999), 'fecha_emision' => '2026-12-01', 'fecha_vencimiento' => '2026-12-31',
                'monto_neto' => $neto, 'monto_exento' => 0, 'monto_iva' => $iva, 'monto_total' => $neto + $iva, 'origen' => 'rcv', 'en_rcv' => true], $extra));
            if ($contabilizar) {
                $d = app(Imputacion::class)->imputar($d, [['cuenta_id' => app(Contabilidad::class)->cuenta('gastos_generales')->id, 'centro_costo_id' => $this->centro->id, 'monto' => $neto]], $this->otro);
                if ($d->estado_imputacion !== 'aprobado') {
                    $d = app(Imputacion::class)->aprobar($d, $this->tesorero);   // sobre el umbral aprueba otra persona
                }
            }

            return $d->fresh();
        });
    }

    private function boleta(int $bruto): BoletaHonorarios
    {
        $t = $this->tercero('12345678', 'honorarios');

        return $this->en(fn () => app(Honorarios::class)->registrar(['tercero_id' => $t->id, 'numero' => random_int(1, 9999), 'fecha' => '2026-12-02', 'monto_bruto' => $bruto, 'retiene' => 'receptor',
            'cuenta_id' => app(Contabilidad::class)->cuenta('honorarios')->id, 'centro_costo_id' => $this->centro->id], $this->otro));
    }

    public function test_nomina_descuenta_notas_de_credito_exige_cuatro_ojos_y_contabiliza_el_pago(): void
    {
        $f1 = $this->documento(1000000);                // 1.190.000
        $f2 = $this->documento(3000000);                // 3.570.000
        $nc = $this->documento(100000, 61);             //   119.000 a favor
        $b = $this->boleta(100000);                     // líquido 84.750
        $sinContabilizar = $this->documento(50000, contabilizar: false);
        $this->assertSame('contabilizada', $b->estado);
        $this->assertSame(4641000, $this->saldo('proveedores'));
        $nom = app(Nominas::class);

        $this->en(function () use ($nom, $sinContabilizar, $nc, $f1) {
            $this->falla(fn () => $nom->crear($this->cuenta->id, '2026-12-20', null, [['tipo' => 'documento_compra', 'id' => $sinContabilizar->id]], $this->tesorero), 'contabiliz');
            $this->falla(fn () => $nom->crear($this->cuenta->id, '2026-12-20', null, [['tipo' => 'documento_compra', 'id' => $nc->id]], $this->tesorero), 'notas de crédito');
            $this->assertSame(0, NominaPago::count(), 'Una nómina rechazada no deja rastro.');
            $this->assertSame('pendiente', $f1->fresh()->estado_pago);
        });

        $n = $this->en(fn () => $nom->crear($this->cuenta->id, '2026-12-20', 'Proveedores diciembre', [
            ['tipo' => 'documento_compra', 'id' => $f1->id], ['tipo' => 'documento_compra', 'id' => $f2->id],
            ['tipo' => 'documento_compra', 'id' => $nc->id], ['tipo' => 'boleta_honorarios', 'id' => $b->id],
        ], $this->tesorero));
        $this->assertSame(1190000 + 3570000 - 119000 + 84750, $n->total);
        $this->assertSame('en_nomina', $this->en(fn () => $f1->fresh()->estado_pago));

        $this->en(function () use ($nom, $n, $f1) {
            // Un documento no puede estar en dos nóminas activas.
            $this->falla(fn () => $nom->crear($this->cuenta->id, '2026-12-20', null, [['tipo' => 'documento_compra', 'id' => $f1->id]], $this->tesorero), 'nómina');
            // No se paga sin aprobar, y sobre el umbral (5.000.000 no se supera aquí) aprueba quien la armó.
            $this->falla(fn () => $nom->pagar($n, '2026-12-20', $this->tesorero), 'aprobada');
            $nom->aprobar($n, $this->tesorero);
            $nom->pagar($n->fresh(), now()->toDateString(), $this->tesorero);
            $n->refresh();
            $this->assertSame('pagada', $n->estado);
            $a = Asiento::findOrFail($n->asiento_id);
            $this->assertSame(['automatico', 'nomina_pago', $n->id], [$a->tipo, $a->origen_tipo, $a->origen_id]);
            $this->assertSame('pagado', $f1->fresh()->estado_pago);
            $this->falla(fn () => $nom->anular($n, $this->tesorero), 'pagada');
        });
        $this->assertSame('pagada', $this->en(fn () => $b->fresh()->estado_pago));
        $this->assertSame(0, $this->saldo('proveedores'));
        $this->assertSame(0, $this->saldo('honorarios_por_pagar'));
        $this->assertSame(-$n->total, $this->saldo('banco'));
    }

    public function test_sobre_el_umbral_aprueba_otra_persona_y_anular_libera_los_documentos(): void
    {
        $f = $this->documento(5000000);
        $nom = app(Nominas::class);
        $n = $this->en(fn () => $nom->crear($this->cuenta->id, now()->toDateString(), null, [['tipo' => 'documento_compra', 'id' => $f->id]], $this->tesorero));
        $this->assertSame(5950000, $n->total);

        $this->en(function () use ($nom, $n, $f) {
            $this->falla(fn () => $nom->aprobar($n, $this->tesorero), 'otra persona');
            $nom->aprobar($n, $this->otro);
            $this->assertSame($this->otro->id, $n->fresh()->aprobado_por);
            $nom->anular($n->fresh(), $this->tesorero);
            $this->assertSame('pendiente', $f->fresh()->estado_pago);
            // Liberado, vuelve a aparecer como pagable en vencimientos y entra en otra nómina.
            $fila = app(Vencimientos::class)->listar()->firstWhere('clave', "documento_compra:{$f->id}");
            $this->assertTrue($fila['pagable']);
            $this->assertSame(2, $nom->crear($this->cuenta->id, now()->toDateString(), null, [['tipo' => 'documento_compra', 'id' => $f->id]], $this->tesorero)->numero);
        });
    }

    public function test_vencimientos_reune_documentos_honorarios_y_marca_lo_no_pagable(): void
    {
        $f = $this->documento(100000);
        $sin = $this->documento(20000, contabilizar: false);
        $b = $this->boleta(200000);
        $guia = $this->documento(10000, 52, contabilizar: false);

        $filas = $this->en(fn () => app(Vencimientos::class)->listar());
        $this->assertTrue($filas->firstWhere('clave', "documento_compra:{$f->id}")['pagable']);
        $this->assertSame('Falta contabilizar', $filas->firstWhere('clave', "documento_compra:{$sin->id}")['nota']);
        $this->assertSame(169500, $filas->firstWhere('clave', "boleta_honorarios:{$b->id}")['monto']);
        $this->assertNull($filas->firstWhere('clave', "documento_compra:{$guia->id}"), 'Las guías de despacho no se pagan.');
        $this->assertCount(1, $this->en(fn () => app(Vencimientos::class)->listar(null, 'honorarios')));
    }

    public function test_cartola_se_carga_sin_duplicar_y_concilia_sola_lo_que_calza(): void
    {
        $f = $this->documento(100000);
        $nom = app(Nominas::class);
        $hoy = now()->toDateString();
        $this->en(function () use ($nom, $f, $hoy) {
            $n = $nom->crear($this->cuenta->id, $hoy, null, [['tipo' => 'documento_compra', 'id' => $f->id]], $this->tesorero);
            $nom->aprobar($n, $this->tesorero);
            $nom->pagar($n->fresh(), $hoy, $this->tesorero);
        });

        $fecha = now()->format('d/m/Y');
        $csv = "Cartola Banco Ficticio\nCuenta 000123\n\nFecha;Descripción;N° Documento;Cargos;Abonos;Saldo\n"
            ."{$fecha};TRASPASO A TERCERO 76555555;1001;119.000;;881.000\n"
            ."{$fecha};COMISION MANTENCION;;5.950;;875.050\n"
            ."{$fecha};COMISION MANTENCION;;5.950;;869.100\n";
        $archivo = tempnam(sys_get_temp_dir(), 'cartola');
        file_put_contents($archivo, mb_convert_encoding($csv, 'ISO-8859-1', 'UTF-8'));
        $conc = app(Conciliacion::class);

        $this->en(function () use ($conc, $archivo) {
            $r = $conc->importarCartola($this->cuenta, $archivo, 'cartola.csv', $this->tesorero);
            $this->assertSame([3, 1], [$r['nuevos'], $r['conciliados']], 'Dos comisiones idénticas el mismo día son dos movimientos.');
            $r = $conc->importarCartola($this->cuenta, $archivo, 'cartola.csv', $this->tesorero);
            $this->assertSame([0, 3], [$r['nuevos'], $r['repetidos']]);

            $pago = MovimientoBancario::where('referencia', '1001')->firstOrFail();
            $this->assertSame(['conciliado', -119000], [$pago->estado, $pago->monto]);
            $this->assertSame('COMISION MANTENCION', MovimientoBancario::where('estado', 'pendiente')->first()->descripcion);

            // La comisión no tiene asiento: se registra desde la conciliación, al centro de costo.
            [$c1, $c2] = MovimientoBancario::where('estado', 'pendiente')->orderBy('id')->get()->all();
            $gasto = app(Contabilidad::class)->cuenta('gastos_bancarios')->id;
            $banco = app(Contabilidad::class)->cuenta('banco')->id;
            $this->falla(fn () => $conc->registrarAsiento($c1, $banco, null, '', $this->tesorero), 'contrapartida');
            $conc->registrarAsiento($c1, $gasto, $this->centro->id, 'Comisión', $this->tesorero);
            $this->assertSame('conciliado', $c1->fresh()->estado);
            $conc->ignorar($c2, $this->tesorero);

            // La misma línea no se concilia dos veces; deshacer la deja libre.
            $linea = $pago->asiento_linea_id;
            $conc->deshacer($pago->fresh(), $this->tesorero);
            $this->assertSame('pendiente', $pago->fresh()->estado);
            $conc->conciliar($pago->fresh(), $linea, $this->tesorero);
            $this->falla(fn () => $conc->conciliar($c2->fresh(), $linea, $this->tesorero), 'ya está conciliado');
        });
        $this->assertSame(-119000 - 5950, $this->saldo('banco'));
        unlink($archivo);
    }

    public function test_pagos_historicos_de_la_planilla_se_contabilizan_una_vez(): void
    {
        $pagado = $this->documento(100000, extra: ['origen' => 'planilla', 'estado_pago' => 'pagado']);
        $neteado = $this->documento(50000, extra: ['origen' => 'planilla', 'estado_pago' => 'neteado']);
        $r = $this->en(fn () => app(Nominas::class)->contabilizarPagosHistoricos($this->cuenta->id, $this->tesorero));
        $this->assertSame(['documentos' => 2, 'total' => 119000 + 59500], $r);
        $this->assertSame(0, $this->saldo('proveedores'));
        $this->assertSame(-119000, $this->saldo('banco'));
        $this->assertSame(-59500, $this->saldo('relacionadas_cobrar'));
        $this->assertNotNull($this->en(fn () => $pagado->fresh()->pago_asiento_id));
        $this->assertSame(['documentos' => 0, 'total' => 0], $this->en(fn () => app(Nominas::class)->contabilizarPagosHistoricos($this->cuenta->id, $this->tesorero)));
        $this->assertNotNull($this->en(fn () => $neteado->fresh()->pagado_el));
    }

    public function test_pantallas_y_permisos(): void
    {
        $f = $this->documento(100000);
        $n = $this->en(fn () => app(Nominas::class)->crear($this->cuenta->id, now()->toDateString(), null, [['tipo' => 'documento_compra', 'id' => $f->id]], $this->tesorero));

        $this->entrar($this->tesorero);
        foreach (['/tesoreria/cuentas-bancarias', '/tesoreria/vencimientos', '/tesoreria/nominas', "/tesoreria/nominas/{$n->id}", '/tesoreria/conciliacion'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get("/tesoreria/nominas/{$n->id}/archivo")->assertForbidden();   // aún sin aprobar
        $this->post("/tesoreria/nominas/{$n->id}/aprobar")->assertRedirect();
        $csv = $this->get("/tesoreria/nominas/{$n->id}/archivo")->assertOk()->streamedContent();
        $this->assertStringContainsString('76555555', $csv);
        $this->assertStringContainsString('119000', $csv);

        $this->post('/tesoreria/conciliacion/importar', ['cuenta_bancaria_id' => $this->cuenta->id, 'archivo' => UploadedFile::fake()->createWithContent('c.csv', "sin columnas\n1;2")])
            ->assertSessionHasErrors('archivo');

        $aprobador = $this->usuario($this->empresa, 'Aprobador de unidad');
        $this->entrar($aprobador);
        $this->get('/tesoreria/cuentas-bancarias')->assertForbidden();
        $this->get('/tesoreria/nominas')->assertForbidden();
    }
}
