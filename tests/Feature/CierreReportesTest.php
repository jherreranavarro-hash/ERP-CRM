<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Acreedores\Honorarios;
use App\Modules\Acreedores\Impuestos;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Imputacion;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\CierreMensual;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaBancaria;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Modules\Reportes\Models\Presupuesto;
use App\Modules\Reportes\Reportes;
use App\Support\Rut;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fase 5: cierre mensual (centralización, cuatro ojos, bloqueo) y reportes. Datos ficticios. */
class CierreReportesTest extends TestCase
{
    private Empresa $empresa;

    private User $contador;

    private User $gerente;

    private CentroCosto $ops;

    private CentroCosto $ventas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa(['rut' => '76086428-5']);
        $this->contador = $this->usuario($this->empresa, 'Contador');
        $this->gerente = $this->usuario($this->empresa, 'Gerente');
        $this->en(function () {
            app(Contabilidad::class)->asegurarPlan();
            $srv = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
            $vta = UnidadNegocio::create(['codigo' => 'VTA', 'nombre' => 'Ventas']);
            $this->ops = CentroCosto::create(['unidad_negocio_id' => $srv->id, 'codigo' => 'SRV-OPS', 'nombre' => 'Operaciones']);
            $this->ventas = CentroCosto::create(['unidad_negocio_id' => $vta->id, 'codigo' => 'VTA-COM', 'nombre' => 'Comercial']);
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

    private function saldo(string $clave, string $hasta = '2030-12-31'): int
    {
        return $this->en(fn () => (int) app(Contabilidad::class)->saldos(null, $hasta)->firstWhere('codigo', app(Contabilidad::class)->cuenta($clave)->codigo)->saldo);
    }

    private function documento(int $neto, string $recepcion, bool $imputar = true, ?CentroCosto $centro = null, array $extra = []): DocumentoCompra
    {
        return $this->en(function () use ($neto, $recepcion, $imputar, $centro, $extra) {
            $t = Tercero::firstOrCreate(['rut' => '76555555-'.Rut::dv('76555555')], ['razon_social' => 'Proveedor Ficticio', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30]);
            $iva = (int) round($neto * 0.19);
            $d = DocumentoCompra::create(array_merge(['tercero_id' => $t->id, 'tipo_dte' => 33, 'folio' => random_int(1, 999999), 'fecha_emision' => $recepcion, 'fecha_recepcion' => $recepcion,
                'fecha_vencimiento' => $recepcion, 'monto_neto' => $neto, 'monto_exento' => 0, 'monto_iva' => $iva, 'monto_total' => $neto + $iva, 'origen' => 'rcv', 'en_rcv' => true], $extra));

            return $imputar ? $this->imputar($d, $centro) : $d;
        });
    }

    private function imputar(DocumentoCompra $d, ?CentroCosto $centro = null): DocumentoCompra
    {
        return $this->en(fn () => app(Imputacion::class)->imputar($d->fresh(), [['cuenta_id' => app(Contabilidad::class)->cuenta('gastos_generales')->id, 'centro_costo_id' => ($centro ?? $this->ops)->id, 'monto' => $d->monto_neto]], $this->contador)->fresh());
    }

    private function bloqueos(string $periodo): array
    {
        return $this->en(fn () => collect(app(CierreMensual::class)->verificaciones($periodo))->filter(fn ($v) => $v['bloquea'] && $v['cantidad'] > 0)->pluck('clave')->values()->all());
    }

    public function test_cierre_centraliza_con_remanente_exige_cuatro_ojos_y_bloquea_el_periodo(): void
    {
        $this->documento(100000, '2026-11-10');                         // IVA 19.000
        $pendiente = $this->documento(50000, '2026-11-12', imputar: false);   // IVA 9.500
        $this->en(fn () => app(Honorarios::class)->registrar(['tercero_id' => Tercero::create(['rut' => '12345678-'.Rut::dv('12345678'), 'razon_social' => 'Prestador', 'tipo' => 'honorarios'])->id,
            'numero' => 1, 'fecha' => '2026-11-15', 'monto_bruto' => 100000, 'retiene' => 'receptor', 'cuenta_id' => app(Contabilidad::class)->cuenta('honorarios')->id, 'centro_costo_id' => $this->ops->id], $this->contador));
        $cierre = app(CierreMensual::class);

        $this->assertSame(['sin_imputar', 'centralizacion'], $this->bloqueos('2026-11'));
        $this->en(fn () => $this->falla(fn () => $cierre->cerrar('2026-11', $this->gerente), 'sin imputar'));
        $this->imputar($pendiente);

        $this->en(function () use ($cierre) {
            $c = $cierre->centralizar('2026-11', $this->contador);
            $this->assertSame(['iva_debito' => 0, 'iva_credito' => 28500, 'remanente_anterior' => 0, 'iva_a_pagar' => 0, 'remanente_siguiente' => 28500,
                'retencion_honorarios' => 15250, 'ppm' => 0, 'total' => 15250], $c->centralizacion);
            $a = Asiento::findOrFail($c->centralizacion_asiento_id);
            $this->assertSame(['2026-11-30', 'cierre_mensual'], [$a->fecha->format('Y-m-d'), $a->origen_tipo]);
        });
        $this->assertSame(0, $this->saldo('iva_credito'));
        $this->assertSame(0, $this->saldo('retencion_honorarios'));
        $this->assertSame(28500, $this->saldo('iva_remanente'));
        $this->assertSame(15250, $this->saldo('impuestos_por_pagar'));
        $this->assertSame([], $this->bloqueos('2026-11'));

        // Recalcular revierte la anterior y no duplica.
        $this->en(fn () => $cierre->centralizar('2026-11', $this->contador));
        $this->assertSame(15250, $this->saldo('impuestos_por_pagar'));

        $this->en(function () use ($cierre) {
            $this->falla(fn () => $cierre->cerrar('2026-11', $this->contador), 'otra persona');
            $cierre->cerrar('2026-11', $this->gerente);
            $this->assertSame('2026-11-30', app(Contabilidad::class)->cierreHasta());
            $this->assertTrue($cierre->cerrado('2026-11'));
            $this->falla(fn () => $cierre->centralizar('2026-11', $this->contador), 'cerrado');
            // Un asiento manual en el mes cerrado se rechaza.
            $c = app(Contabilidad::class);
            $this->falla(fn () => $c->registrar('2026-11-20', 'Ajuste', [['cuenta_id' => $c->cuenta('banco')->id, 'debe' => 1000], ['cuenta_id' => $c->cuenta('capital')->id, 'haber' => 1000]], $this->contador), 'cerrado');
        });

        // Un documento de noviembre que llega tarde se contabiliza el 1 de diciembre y su IVA entra a diciembre.
        $tarde = $this->documento(10000, '2026-11-28');
        $a = $this->en(fn () => Asiento::findOrFail($tarde->asiento_id));
        $this->assertSame('2026-12-01', $a->fecha->format('Y-m-d'));
        $this->assertStringContainsString('período cerrado', $a->glosa);

        $this->en(function () use ($cierre) {
            $dic = $cierre->centralizacion('2026-12');
            $this->assertSame([1900, 28500, 0, 30400], [$dic['iva_credito'], $dic['remanente_anterior'], $dic['iva_a_pagar'], $dic['remanente_siguiente']]);

            // Reabrir: solo el último mes cerrado, con motivo; diciembre no se puede cerrar con noviembre abierto.
            $this->falla(fn () => $cierre->reabrir('2026-10', $this->gerente, 'x'), 'último mes cerrado');
            $this->falla(fn () => $cierre->reabrir('2026-11', $this->gerente, ' '), 'motivo');
            $cierre->reabrir('2026-11', $this->gerente, 'Factura atrasada');
            $this->assertNull(app(Contabilidad::class)->cierreHasta());
        });
        $this->assertContains('anterior', $this->bloqueos('2026-12'));
    }

    public function test_no_se_cierra_un_mes_con_documentos_de_meses_anteriores_abiertos(): void
    {
        // Documentos de marzo cargados (por ejemplo desde la planilla) sin asientos: noviembre no se cierra antes.
        $this->documento(10000, '2026-03-10', imputar: false);
        $this->documento(20000, '2026-11-05');
        $this->assertContains('anterior', $this->bloqueos('2026-11'));
    }

    public function test_inicio_de_la_contabilidad_saldo_inicial_y_pago_de_documentos_anteriores(): void
    {
        $viejo = $this->documento(100000, '2026-10-15', imputar: false);                     // 119.000, antes del inicio
        $nc = $this->documento(10000, '2026-10-20', imputar: false, extra: ['tipo_dte' => 61]); // -11.900
        $pagado = $this->documento(50000, '2026-09-01', imputar: false, extra: ['estado_pago' => 'pagado']);
        $nuevo = $this->documento(200000, '2026-12-03');                                   // desde el inicio: se imputa
        $this->en(fn () => app(Parametros::class)->fijarPorProceso('contabilidad.inicio', '2026-12-01', 'Partimos en diciembre', $this->gerente));
        $cierre = app(CierreMensual::class);
        $banco = $this->en(fn () => CuentaBancaria::create(['banco' => 'Banco Ficticio', 'numero' => '1', 'nombre' => 'Principal', 'tipo' => 'corriente', 'cuenta_contable_id' => app(Contabilidad::class)->cuenta('banco')->id, 'activa' => true]));

        $this->en(function () use ($cierre, $viejo, $nc, $pagado, $nuevo, $banco) {
            $c = app(Contabilidad::class);
            $this->assertSame('2026-11-30', $c->cierreHasta(), 'Lo anterior al inicio cuenta como cerrado.');
            $this->assertTrue($cierre->cerrado('2026-10'));
            $this->falla(fn () => app(Imputacion::class)->imputar($viejo, [['cuenta_id' => $c->cuenta('gastos_generales')->id, 'centro_costo_id' => $this->ops->id, 'monto' => 100000]], $this->contador), 'anterior al inicio');
            $this->assertTrue($viejo->fresh()->historico());
            $this->assertFalse($nuevo->fresh()->historico());

            // Saldo inicial: pendientes anteriores al inicio (la NC resta; lo pagado no entra).
            $this->assertSame(119000 - 11900, $cierre->saldoInicialMonto());
            $this->assertContains('saldo_inicial', collect($cierre->verificaciones('2026-12'))->filter(fn ($v) => $v['bloquea'] && $v['cantidad'])->pluck('clave')->all());
            $a = $cierre->cargarSaldoInicial($this->contador);
            $this->assertSame(['2026-12-01', 107100], [$a->fecha->format('Y-m-d'), $a->total]);
            $this->assertNotContains('saldo_inicial', collect($cierre->verificaciones('2026-12'))->filter(fn ($v) => $v['bloquea'] && $v['cantidad'])->pluck('clave')->all());
            $this->assertNotContains('anterior', collect($cierre->verificaciones('2026-12'))->filter(fn ($v) => $v['bloquea'] && $v['cantidad'])->pluck('clave')->all());

            // Se pagan sin imputar, junto con lo nuevo.
            $fila = app(\App\Modules\Tesoreria\Vencimientos::class)->listar()->firstWhere('clave', "documento_compra:{$viejo->id}");
            $this->assertSame([true, 'Saldo inicial'], [$fila['pagable'], $fila['nota']]);
            $nom = app(\App\Modules\Tesoreria\Nominas::class);
            $n = $nom->crear($banco->id, now()->toDateString(), null, [['tipo' => 'documento_compra', 'id' => $viejo->id], ['tipo' => 'documento_compra', 'id' => $nc->id], ['tipo' => 'documento_compra', 'id' => $nuevo->id]], $this->contador);
            $nom->aprobar($n, $this->contador);
            $nom->pagar($n->fresh(), now()->toDateString(), $this->contador);
            // Pagado, el saldo inicial se mantiene igual (incluye lo pagado con nóminas de este sistema).
            $this->assertSame(107100, $cierre->saldoInicialMonto());
            $this->assertSame(107100, $cierre->saldoInicialVigente());
        });
        $this->assertSame(0, $this->saldo('proveedores'));
        $this->assertSame(-107100, $this->saldo('apertura'), 'Cuenta puente deudora hasta conciliarla con el balance de apertura.');
    }

    public function test_pago_del_f29_desde_el_banco_salda_impuestos_por_pagar(): void
    {
        $this->documento(1000000, '2026-11-05');
        $banco = $this->en(fn () => CuentaBancaria::create(['banco' => 'Banco Ficticio', 'numero' => '1', 'nombre' => 'Principal', 'tipo' => 'corriente', 'cuenta_contable_id' => app(Contabilidad::class)->cuenta('banco')->id, 'activa' => true]));
        $this->en(function () use ($banco) {
            // Ventas fuera del sistema: el F29 declara débito y el libro no lo tiene.
            $f29 = app(Impuestos::class)->guardarF29('2026-11', 250000, 0, 0, $this->contador);
            $this->assertSame(60000, $f29->monto);
            app(CierreMensual::class)->centralizar('2026-11', $this->contador);
            $f = collect(app(CierreMensual::class)->verificaciones('2026-11'))->firstWhere('clave', 'f29');
            $this->assertSame(1, $f['cantidad'], 'Avisa que el F29 no coincide con lo centralizado.');

            app(Impuestos::class)->pagar($f29, '2026-12-20', $this->contador, $banco->id);
            $this->assertNotNull($f29->fresh()->pago_asiento_id);
        });
        $this->assertSame(-60000, $this->saldo('banco'));
        $this->assertSame(-60000, $this->saldo('impuestos_por_pagar'), 'La diferencia muestra el débito que falta registrar.');
    }

    public function test_reportes_de_resultado_presupuesto_antiguedad_y_cuadratura(): void
    {
        $this->documento(300000, '2026-11-03');
        $this->documento(200000, '2026-11-04', centro: $this->ventas);
        $viejo = $this->documento(80000, '2026-07-01', imputar: false);
        $fuera = $this->documento(40000, '2026-11-20', imputar: false, extra: ['en_rcv' => false, 'origen' => 'planilla']);
        $r = app(Reportes::class);

        $this->en(function () use ($r, $viejo, $fuera) {
            $res = $r->resultadoPorUnidad('2026-11-01', '2026-11-30');
            $this->assertSame(['SRV', 'VTA'], array_column($res['columnas'], 'codigo'));
            $this->assertSame(-500000, $res['totales']['total']['resultado']);
            $porCentro = $r->resultadoPorUnidad('2026-11-01', '2026-11-30', $this->ops->unidad_negocio_id);
            $this->assertSame(['SRV-OPS'], array_column($porCentro['columnas'], 'codigo'));

            $gastos = app(Contabilidad::class)->cuenta('gastos_generales')->id;
            Presupuesto::create(['anio' => 2026, 'cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'montos' => array_fill(0, 12, 20000), 'editado_por' => $this->contador->id]);
            $f = $r->presupuestoVsReal(2026, 11, $this->ops->id)->first();
            $this->assertSame([220000, 300000, 80000, true], [$f['presupuesto'], $f['real'], $f['diferencia'], $f['desfavorable']]);
            $this->assertCount(2, $r->presupuestoVsReal(2026, 11));

            $ant = $r->antiguedad('2026-12-15')->first();
            $this->assertSame(95200, $ant['d91'], 'El documento de julio pasa los 90 días.');
            $this->assertSame([0, 47600, 357000 + 238000], [$ant['por_vencer'], $ant['d1_30'], $ant['d31_60']], 'Noviembre entre 1 y 60 días.');

            $c = $r->cuadraturaRcv('2026-11');
            $this->assertSame([95000, 95000, 0], [$c['resumen']['iva_contable'], $c['resumen']['iva_libro_contabilizado'], $c['resumen']['diferencia_iva']]);
            $this->assertSame([$fuera->id], array_column($c['fuera_del_rcv'], 'id'));
            $this->assertSame([], $c['rcv_sin_contabilizar']);
            $this->assertNotContains($viejo->id, array_column($c['fuera_del_rcv'], 'id'));
        });
    }

    public function test_pantallas_y_permisos(): void
    {
        $this->documento(100000, '2026-11-10');
        $this->entrar($this->contador);
        foreach (['/finanzas/cierre-mensual?periodo=2026-11', '/reportes/resultado-por-unidad', '/reportes/presupuesto', '/reportes/antiguedad-de-deuda', '/reportes/cuadratura-rcv?mes=2026-11'] as $url) {
            $this->get($url)->assertOk();
        }
        $gastos = $this->en(fn () => app(Contabilidad::class)->cuenta('gastos_generales')->id);
        $this->post('/reportes/presupuesto', ['anio' => 2026, 'cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'montos' => [1, 2, 3]])->assertSessionHasErrors('montos');
        $this->post('/reportes/presupuesto', ['anio' => 2026, 'cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'montos' => array_fill(0, 12, 1000)])->assertSessionHasNoErrors();
        $this->post('/finanzas/cierre-mensual/centralizar', ['periodo' => '2026-11'])->assertSessionHasNoErrors();
        $this->post('/finanzas/cierre-mensual/cerrar', ['periodo' => '2026-11'])->assertSessionHasErrors('periodo');
        $this->get('/reportes/cuadratura-rcv?mes=2026-11&exportar=1')->assertOk();

        $tesorero = $this->usuario($this->empresa, 'Tesorero');
        $this->entrar($tesorero);
        $this->get('/reportes/antiguedad-de-deuda')->assertOk();
        $this->get('/finanzas/cierre-mensual')->assertForbidden();
        $this->get('/reportes/presupuesto')->assertForbidden();
    }
}
