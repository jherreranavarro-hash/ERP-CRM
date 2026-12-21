<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Acreedores\Honorarios;
use App\Modules\Acreedores\Impuestos;
use App\Modules\Acreedores\Models\BoletaHonorarios;
use App\Modules\Acreedores\Models\Obligacion;
use App\Modules\Acreedores\Models\ObligacionFiscal;
use App\Modules\Acreedores\Obligaciones;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Support\Rut;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fase 3: préstamos y leasing, boletas de honorarios, impuestos y cotizaciones. Datos ficticios. */
class AcreedoresTest extends TestCase
{
    private Empresa $empresa;

    private User $contador;

    private User $otro;

    private CentroCosto $centro;

    private Tercero $banco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa(['rut' => '76086428-5']);
        $this->contador = $this->usuario($this->empresa, 'Contador');
        $this->otro = $this->usuario($this->empresa, 'Contador');
        $this->en(function () {
            app(Contabilidad::class)->asegurarPlan();
            $u = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
            $this->centro = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-GEN', 'nombre' => 'General']);
            $this->banco = Tercero::create(['rut' => '97000000-'.Rut::dv('97000000'), 'razon_social' => 'Banco Ficticio', 'tipo' => 'acreedor', 'plazo_pago_dias' => 0]);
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

    private function saldo(string $clave, ?int $centro = null): int
    {
        return $this->en(fn () => app(Contabilidad::class)->saldos(null, '2030-12-31', $centro)->firstWhere('codigo', app(Contabilidad::class)->cuenta($clave)->codigo)->saldo);
    }

    private function prestamo(string $tipo = 'prestamo', int $capital = 1200000, float $tasa = 1.0, int $cuotas = 12): Obligacion
    {
        return $this->en(fn () => app(Obligaciones::class)->crear([
            'tercero_id' => $this->banco->id, 'tipo' => $tipo, 'numero_contrato' => 'OP-'.random_int(1, 99999), 'monto_capital' => $capital,
            'tasa_mensual' => $tasa, 'cuotas' => $cuotas, 'fecha_desembolso' => '2026-01-10', 'primera_cuota' => '2026-01-31', 'centro_costo_id' => $this->centro->id,
        ], $this->contador));
    }

    public function test_tabla_frances_cuadra_y_ajusta_en_la_ultima_cuota(): void
    {
        $tabla = $this->en(fn () => app(Obligaciones::class)->tabla(1200000, 1.0, 12, '2026-01-31', false));
        $this->assertCount(12, $tabla);
        $this->assertSame(1200000, array_sum(array_column($tabla, 'capital')));
        $this->assertSame(106619, $tabla[0]['capital'] + $tabla[0]['interes'], 'Cuota fija francesa de 1.200.000 al 1 % en 12 meses.');
        $this->assertSame(12000, $tabla[0]['interes']);
        $this->assertSame(0, end($tabla)['saldo']);
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], array_column(array_slice($tabla, 0, 3), 'vencimiento'));
        $sinInteres = $this->en(fn () => app(Obligaciones::class)->tabla(1000, 0, 3, '2026-01-01', false));
        $this->assertSame([333, 333, 334], array_column($sinInteres, 'capital'));
        $leasing = $this->en(fn () => app(Obligaciones::class)->tabla(1000000, 0.8, 24, '2026-01-01', true));
        $this->assertSame((int) round(($leasing[0]['capital'] + $leasing[0]['interes']) * 0.19), $leasing[0]['iva']);
    }

    public function test_prestamo_aprobado_por_otra_persona_y_pago_de_cuotas_en_orden(): void
    {
        $o = $this->prestamo();
        $s = app(Obligaciones::class);
        $this->en(function () use ($o, $s) {
            $this->assertSame('borrador', $o->estado);
            $this->falla(fn () => $s->aprobar($o, $this->contador), 'otra persona');
            $o = $s->aprobar($o, $this->otro);
            $this->assertSame('vigente', $o->estado);

            $cuotas = $o->tablaCuotas()->get();
            $this->falla(fn () => $s->pagarCuota($cuotas[1], '2026-02-28', $this->contador), 'Paga primero la cuota N° 1');
            $s->pagarCuota($cuotas[0], '2026-01-31', $this->contador);
            $this->falla(fn () => $s->pagarCuota($cuotas[0]->fresh(), '2026-01-31', $this->contador), 'ya está pagada');
        });
        $this->assertSame(1200000 - 94619, $this->saldo('prestamos_por_pagar'));
        $this->assertSame(12000, $this->saldo('intereses', $this->centro->id));
        $this->assertSame(1200000 - 106619, $this->saldo('banco'));

        // Reversar la última cuota pagada deja todo como antes del pago.
        $this->en(function () use ($o, $s) {
            $c = $o->tablaCuotas()->first();
            $this->falla(fn () => $s->reversarCuota($c, $this->contador, ''), 'motivo');
            $s->reversarCuota($c, $this->contador, 'Se registró en la fecha equivocada');
            $this->assertSame('pendiente', $c->fresh()->estado);
        });
        $this->assertSame(1200000, $this->saldo('prestamos_por_pagar'));

        // Pagar todas cierra la obligación.
        $this->en(function () use ($o, $s) {
            foreach ($o->tablaCuotas()->get() as $c) {
                $s->pagarCuota($c, '2026-12-01', $this->contador);
            }
            $this->assertSame('pagada', $o->fresh()->estado);
        });
        $this->assertSame(0, $this->saldo('prestamos_por_pagar'));
    }

    public function test_leasing_activa_el_bien_y_la_cuota_lleva_iva(): void
    {
        $o = $this->prestamo('leasing', 1000000, 0.8, 24);
        $this->en(function () use ($o) {
            $o = app(Obligaciones::class)->aprobar($o, $this->otro);
            app(Obligaciones::class)->pagarCuota($o->tablaCuotas()->first(), '2026-01-31', $this->contador);
        });
        $c = $this->en(fn () => $o->tablaCuotas()->first());
        $this->assertSame(1000000, $this->saldo('activo_fijo'));
        $this->assertSame(1000000 - $c->capital, $this->saldo('leasing_por_pagar'));
        $this->assertSame($c->iva, $this->saldo('iva_credito'));
        $this->assertGreaterThan(0, $c->iva);

        // Solo se anula lo que no está aprobado.
        $this->en(fn () => $this->falla(fn () => app(Obligaciones::class)->anular($o->fresh(), $this->contador), 'aún no se aprueba'));
    }

    public function test_boleta_de_honorarios_retiene_y_contabiliza(): void
    {
        $s = app(Honorarios::class);
        $this->assertSame(['tasa' => 15.25, 'retencion' => 152500, 'liquido' => 847500], $s->calcular(1000000));
        $this->assertSame(['tasa' => 15.25, 'retencion' => 0, 'liquido' => 500000], $s->calcular(500000, 'emisor'));

        $prestador = $this->en(fn () => Tercero::create(['rut' => '12345678-5', 'razon_social' => 'Prestadora Ficticia', 'tipo' => 'honorarios', 'plazo_pago_dias' => 0]));
        $b = $this->en(fn () => $s->registrar(['tercero_id' => $prestador->id, 'numero' => 10, 'fecha' => '2026-11-15', 'monto_bruto' => 400000, 'retiene' => 'receptor', 'centro_costo_id' => $this->centro->id], $this->contador));
        $this->assertSame(['contabilizada', 61000, 339000], [$b->estado, $b->retencion, $b->liquido]);
        $this->assertSame(400000, $this->saldo('honorarios', $this->centro->id));
        $this->assertSame(61000, $this->saldo('retencion_honorarios'));
        $this->assertSame(339000, $this->saldo('honorarios_por_pagar'));

        // Sobre el umbral espera a otra persona.
        $grande = $this->en(fn () => $s->registrar(['tercero_id' => $prestador->id, 'numero' => 11, 'fecha' => '2026-11-20', 'monto_bruto' => 3000000, 'retiene' => 'receptor', 'centro_costo_id' => $this->centro->id], $this->contador));
        $this->assertSame('pendiente', $grande->estado);
        $this->en(function () use ($s, $grande, $b) {
            $this->falla(fn () => $s->aprobar($grande, $this->contador), 'otra persona');
            $this->assertSame('contabilizada', $s->aprobar($grande, $this->otro)->estado);
            $s->anular($b, $this->contador, 'Boleta duplicada');
        });
        $this->assertSame(3000000, $this->saldo('honorarios', $this->centro->id));
    }

    public function test_importa_informe_de_boletas_recibidas_del_sii(): void
    {
        $csv = "N° Boleta;Fecha;Estado;Fecha Anulación;Rut Emisor;Nombre o Razón Social;Soc. Prof.;Brutos;Retenido;Pagado\n"
            ."25;05/11/2026;VIGENTE;;12345678-5;Prestadora Ficticia;NO;100.000;15.250;84.750\n"
            ."26;06/11/2026;ANULADA;07/11/2026;12345678-5;Prestadora Ficticia;NO;50.000;7.625;42.375\n"
            ."7;10/11/2026;VIGENTE;;11111111-1;Otro Prestador;NO;200.000;0;200.000\n"
            ."8;10/11/2026;VIGENTE;;11111111-2;RUT malo;NO;1.000;153;847\n";
        $ruta = tempnam(sys_get_temp_dir(), 'bhe');
        file_put_contents($ruta, mb_convert_encoding($csv, 'ISO-8859-1', 'UTF-8'));

        $r = $this->en(fn () => app(Honorarios::class)->importar($ruta, 'boletas.csv', $this->contador));
        $this->assertSame([4, 2, 0, 1, 2], [$r['filas'], $r['nuevas'], $r['existentes'], $r['anuladas'], $r['prestadores_nuevos']]);
        $this->assertCount(1, $r['omitidas']);
        $this->en(function () {
            $sinRetencion = BoletaHonorarios::where('numero', 7)->sole();
            $this->assertSame(['emisor', 0, 200000], [$sinRetencion->retiene, $sinRetencion->retencion, $sinRetencion->liquido]);
            $this->assertSame('honorarios', Tercero::where('rut', '11111111-1')->value('tipo'));
        });
        $r2 = $this->en(fn () => app(Honorarios::class)->importar($ruta, 'boletas.csv', $this->contador));
        $this->assertSame([0, 2], [$r2['nuevas'], $r2['existentes']]);
    }

    public function test_propuesta_f29_desde_libro_de_compras_y_honorarios(): void
    {
        $this->en(function () {
            $t = Tercero::create(['rut' => '76111111-'.Rut::dv('76111111'), 'razon_social' => 'Proveedor', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30]);
            $b = ['tercero_id' => $t->id, 'fecha_emision' => '2026-11-05', 'fecha_recepcion' => '2026-11-05', 'origen' => 'rcv', 'monto_exento' => 0];
            DocumentoCompra::create($b + ['tipo_dte' => 33, 'folio' => 1, 'monto_neto' => 1000000, 'monto_iva' => 190000, 'monto_total' => 1190000]);
            DocumentoCompra::create($b + ['tipo_dte' => 61, 'folio' => 2, 'monto_neto' => 100000, 'monto_iva' => 19000, 'monto_total' => 119000]);
            $p = Tercero::create(['rut' => '12345678-5', 'razon_social' => 'Prestadora', 'tipo' => 'honorarios', 'plazo_pago_dias' => 0]);
            app(Honorarios::class)->registrar(['tercero_id' => $p->id, 'numero' => 1, 'fecha' => '2026-11-10', 'monto_bruto' => 200000, 'retiene' => 'receptor', 'centro_costo_id' => $this->centro->id], $this->contador);
        });

        $imp = app(Impuestos::class);
        $p = $this->en(fn () => $imp->propuestaF29('2026-11', ivaDebito: 300000, basePpm: 10000000));
        $this->assertSame(171000, $p['iva_credito']);
        $this->assertSame(129000, $p['iva_a_pagar']);
        $this->assertSame(30500, $p['retencion_honorarios']);
        $this->assertSame(25000, $p['ppm'], 'PPM 0,25 % de 10.000.000.');
        $this->assertSame(129000 + 30500 + 25000, $p['total']);

        $remanente = $this->en(fn () => $imp->propuestaF29('2026-11', ivaDebito: 100000, remanenteAnterior: 50000));
        $this->assertSame([0, 121000], [$remanente['iva_a_pagar'], $remanente['remanente_siguiente']]);

        $f = $this->en(fn () => $imp->guardarF29('2026-11', 300000, 10000000, 0, $this->contador));
        $this->assertSame(['2026-12-20', 184500], [$f->vencimiento->format('Y-m-d'), $f->monto]);
        $this->en(function () use ($imp, $f) {
            $imp->guardarF29('2026-11', 400000, 10000000, 0, $this->contador);
            $this->assertSame(1, ObligacionFiscal::where('tipo', 'f29')->count(), 'Un F29 por período: se actualiza.');
            $imp->pagar($f->fresh(), '2026-12-15', $this->contador);
            $this->falla(fn () => $imp->guardarF29('2026-11', 1, 1, 0, $this->contador), 'ya está pagado');
        });
        $this->assertSame('2026-01-13', $imp->vencimientoSugerido('cotizaciones', '2025-12'));
        $this->assertSame('2026-03-20', $this->en(fn () => $imp->vencimientoSugerido('f29', '2026-02')));
    }

    public function test_pantallas_y_permisos_por_http(): void
    {
        $this->entrar($this->contador)->get('/acreedores/obligaciones')->assertOk()->assertInertia(fn ($p) => $p->component('Acreedores/Obligaciones'));
        $this->entrar($this->contador)->postJson('/acreedores/obligaciones/simular', ['tipo' => 'prestamo', 'monto_capital' => 1200000, 'tasa_mensual' => 1, 'cuotas' => 12, 'primera_cuota' => '2026-01-31'])
            ->assertOk()->assertJsonCount(12);
        $this->entrar($this->contador)->post('/acreedores/obligaciones', [
            'tipo' => 'prestamo', 'tercero_id' => $this->banco->id, 'numero_contrato' => 'OP-1', 'monto_capital' => 1200000, 'tasa_mensual' => 1, 'cuotas' => 12,
            'fecha_desembolso' => '2026-01-10', 'primera_cuota' => '2026-01-31', 'centro_costo_id' => $this->centro->id,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $o = $this->en(fn () => Obligacion::sole());
        $this->entrar($this->contador)->get("/acreedores/obligaciones/{$o->id}")->assertOk()->assertInertia(fn ($p) => $p->component('Acreedores/Obligacion')->has('cuotas', 12));
        $this->entrar($this->contador)->post("/acreedores/obligaciones/{$o->id}/aprobar")->assertSessionHasErrors('obligacion');

        // El aprobador de unidad aprueba; el tesorero paga la cuota pero no crea ni aprueba.
        $aprobador = $this->usuario($this->empresa, 'Aprobador de unidad');
        $this->entrar($aprobador)->post("/acreedores/obligaciones/{$o->id}/aprobar")->assertSessionHasNoErrors();
        $tesorero = $this->usuario($this->empresa, 'Tesorero');
        $cuota = $this->en(fn () => $o->tablaCuotas()->first());
        $this->entrar($tesorero)->post("/acreedores/cuotas/{$cuota->id}/pagar", ['fecha' => '2026-01-31'])->assertSessionHasNoErrors();
        $this->entrar($tesorero)->post('/acreedores/obligaciones', [])->assertForbidden();
        $this->entrar($tesorero)->post('/acreedores/honorarios', [])->assertForbidden();

        $this->entrar($this->contador)->get('/acreedores/honorarios')->assertOk()->assertInertia(fn ($p) => $p->component('Acreedores/Honorarios')->where('tasa', 15.25));
        $prestador = $this->en(fn () => Tercero::create(['rut' => '12345678-5', 'razon_social' => 'Prestadora', 'tipo' => 'honorarios', 'plazo_pago_dias' => 0]));
        $cuenta = $this->en(fn () => app(Contabilidad::class)->cuenta('honorarios')->id);
        $this->entrar($this->contador)->post('/acreedores/honorarios', ['tercero_id' => $prestador->id, 'numero' => 1, 'fecha' => '2026-11-10', 'monto_bruto' => 100000, 'retiene' => 'receptor', 'cuenta_id' => $cuenta, 'centro_costo_id' => $this->centro->id])
            ->assertSessionHasNoErrors();
        $this->entrar($this->contador)->post('/acreedores/honorarios', ['tercero_id' => $prestador->id, 'numero' => 1, 'fecha' => '2026-11-10', 'monto_bruto' => 100000, 'retiene' => 'receptor', 'cuenta_id' => $cuenta, 'centro_costo_id' => $this->centro->id])
            ->assertSessionHasErrors('numero');
        $archivo = UploadedFile::fake()->createWithContent('bhe.csv', "N° Boleta;Fecha;Rut Emisor;Nombre;Brutos;Retenido\n2;10/11/2026;12345678-5;Prestadora;10000;1525\n");
        $this->entrar($this->contador)->post('/acreedores/honorarios/importar', ['archivo' => $archivo])->assertSessionHasNoErrors()->assertSessionHas('exito');

        $this->entrar($this->contador)->get('/acreedores/impuestos?periodo=2026-11&iva_debito=100000')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Acreedores/Impuestos')->where('propuesta.retencion_honorarios', 15250 + 1525));
        $this->entrar($this->contador)->post('/acreedores/impuestos/f29', ['periodo' => '2026-11', 'iva_debito' => 100000, 'base_ppm' => 0, 'remanente_anterior' => 0])->assertSessionHasNoErrors();
        $this->entrar($this->contador)->post('/acreedores/impuestos', ['tipo' => 'cotizaciones', 'periodo' => '2026-11', 'monto' => 850000])->assertSessionHasNoErrors();
        $this->entrar($this->contador)->post('/acreedores/impuestos', ['tipo' => 'cotizaciones', 'periodo' => '2026-11', 'monto' => 1])->assertSessionHasErrors('periodo');
        $cot = $this->en(fn () => ObligacionFiscal::where('tipo', 'cotizaciones')->sole());
        $this->assertSame('2026-12-13', $cot->vencimiento->format('Y-m-d'));
        $this->entrar($tesorero)->post("/acreedores/impuestos/{$cot->id}/pagar", ['fecha' => now()->toDateString()])->assertSessionHasNoErrors();
        $this->entrar($this->contador)->delete("/acreedores/impuestos/{$cot->id}")->assertSessionHasErrors('obligacion');
    }
}
