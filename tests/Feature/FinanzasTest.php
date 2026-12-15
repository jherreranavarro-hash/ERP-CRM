<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Parametros\Parametros;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use Database\Seeders\EmpresasPhoenixSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fase 1 del ERP financiero: unidades de negocio, centros de costo, terceros y contabilidad base. */
class FinanzasTest extends TestCase
{
    private Empresa $empresa;

    private User $contador;

    private Contabilidad $conta;

    private UnidadNegocio $unidad;

    private CentroCosto $centro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa();
        $this->contador = $this->usuario($this->empresa, 'Contador');
        app(Tenancy::class)->establecer($this->empresa);
        $this->conta = app(Contabilidad::class);
        $this->unidad = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Phoenix Service']);
        $this->centro = CentroCosto::create(['unidad_negocio_id' => $this->unidad->id, 'codigo' => 'SRV-OPS', 'nombre' => 'Operaciones']);
    }

    private function saldo(string $clave, ?int $centro = null): int
    {
        return $this->conta->saldos(null, now()->addYear()->toDateString(), $centro)->firstWhere('codigo', $this->conta->cuenta($clave)->codigo)->saldo;
    }

    private function falla(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Debió rechazarse.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function en(callable $fn): mixed
    {
        return app(Tenancy::class)->como($this->empresa, $fn);
    }

    public function test_las_cuatro_sociedades_quedan_con_su_unidad_centro_y_plan(): void
    {
        Artisan::call('db:seed', ['--class' => EmpresasPhoenixSeeder::class, '--force' => true]);
        $empresas = Empresa::whereIn('rut', array_column(EmpresasPhoenixSeeder::EMPRESAS, 0))->get();
        $this->assertCount(4, $empresas);
        $this->assertSame('Phigital', $empresas->firstWhere('rut', '78409439-1')->nombre_fantasia);

        foreach ($empresas as $e) {
            app(Tenancy::class)->como($e, function () use ($e) {
                $u = UnidadNegocio::sole();
                $this->assertSame($e->nombre_fantasia, $u->nombre);
                $this->assertSame("{$u->codigo}-GEN", CentroCosto::sole()->codigo);
                $this->assertTrue($this->conta->cuenta('arriendos')->exige_centro_costo);
            });
        }
        // Idempotente: correrlo otra vez no duplica nada.
        Artisan::call('db:seed', ['--class' => EmpresasPhoenixSeeder::class, '--force' => true]);
        $this->assertSame(4, Empresa::whereIn('rut', array_column(EmpresasPhoenixSeeder::EMPRESAS, 0))->count());
    }

    public function test_cada_empresa_ve_solo_sus_unidades_y_un_centro_no_cuelga_de_una_unidad_ajena(): void
    {
        $otra = $this->empresa();
        $ajena = app(Tenancy::class)->como($otra, fn () => UnidadNegocio::create(['codigo' => 'SAL', 'nombre' => 'Phoenix Sales']));
        $this->assertSame(['SRV'], UnidadNegocio::pluck('codigo')->all());

        // La FK compuesta (empresa, unidad) impide colgar un centro de una unidad de otra empresa.
        $this->esperarRechazoBd(fn () => CentroCosto::create(['unidad_negocio_id' => $ajena->id, 'codigo' => 'SAL-X', 'nombre' => 'Cruzado']));
    }

    public function test_centros_por_http_exigen_prefijo_de_la_unidad_y_no_cambian_de_unidad_con_movimientos(): void
    {
        $u = $this->contador;
        $this->entrar($u)->post('/finanzas/unidades-de-negocio', ['codigo' => 'phg', 'nombre' => 'Phigital'])->assertSessionHasNoErrors();
        $phg = $this->en(fn () => UnidadNegocio::where('codigo', 'PHG')->firstOrFail());

        $this->entrar($u)->post('/finanzas/centros-de-costo', ['unidad_negocio_id' => $phg->id, 'codigo' => 'SRV-DEV', 'nombre' => 'Desarrollo'])->assertSessionHasErrors('codigo');
        $this->entrar($u)->post('/finanzas/centros-de-costo', ['unidad_negocio_id' => $phg->id, 'codigo' => 'phg-dev', 'nombre' => 'Desarrollo'])->assertSessionHasNoErrors();
        $this->assertSame('PHG-DEV', $this->en(fn () => CentroCosto::where('unidad_negocio_id', $phg->id)->value('codigo')));

        // Con movimientos, el centro no se muda de unidad (alteraría resultados pasados).
        $this->en(fn () => $this->conta->registrar(now()->toDateString(), 'Arriendo', [
            ['cuenta_id' => $this->conta->cuenta('arriendos')->id, 'debe' => 500000, 'centro_costo_id' => $this->centro->id],
            ['cuenta_id' => $this->conta->cuenta('banco')->id, 'haber' => 500000],
        ], $u));
        $this->entrar($u)->put("/finanzas/centros-de-costo/{$this->centro->id}", ['unidad_negocio_id' => $phg->id, 'codigo' => 'PHG-OPS', 'nombre' => 'Operaciones'])
            ->assertSessionHasErrors('unidad_negocio_id');

        // Una unidad con centros activos no se desactiva.
        $this->entrar($u)->put("/finanzas/unidades-de-negocio/{$this->unidad->id}", ['codigo' => 'SRV', 'nombre' => 'Phoenix Service', 'activa' => false])->assertSessionHasErrors('activa');

        $this->entrar($u)->get('/finanzas/centros-de-costo')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Finanzas/CentrosCosto')->has('unidades', 2)
                ->where('unidades.1.codigo', 'SRV')->where('unidades.1.gastos', 500000)->where('unidades.1.centros.0.gastos', 500000));
    }

    public function test_los_gastos_exigen_centro_de_costo_y_el_resultado_se_ve_por_centro(): void
    {
        $arriendo = $this->conta->cuenta('arriendos')->id;
        $banco = $this->conta->cuenta('banco')->id;
        $this->falla(fn () => $this->conta->registrar(now()->toDateString(), 'Sin centro', [['cuenta_id' => $arriendo, 'debe' => 100], ['cuenta_id' => $banco, 'haber' => 100]], $this->contador));

        $a = $this->conta->registrar(now()->toDateString(), 'Arriendo diciembre', [['cuenta_id' => $arriendo, 'debe' => 800000, 'centro_costo_id' => $this->centro->id], ['cuenta_id' => $banco, 'haber' => 800000]], $this->contador);
        $this->assertSame(800000, $this->saldo('arriendos', $this->centro->id));
        // El reverso copia las líneas (con su centro) y deja el gasto en cero.
        $this->conta->revertir($a, $this->contador, 'Mal imputado');
        $this->assertSame(0, $this->saldo('arriendos'));
    }

    public function test_la_base_de_datos_exige_partida_doble_e_inmutabilidad(): void
    {
        $caja = $this->conta->cuenta('caja')->id;
        $capital = $this->conta->cuenta('capital')->id;
        $this->esperarRechazoBd(function () use ($caja, $capital) {
            $a = Asiento::create(['numero' => 900, 'fecha' => now()->toDateString(), 'glosa' => 'Descuadrado', 'tipo' => 'manual', 'total' => 100, 'creado_por' => $this->contador->id]);
            $a->lineas()->create(['cuenta_id' => $caja, 'debe' => 100]);
            $a->lineas()->create(['cuenta_id' => $capital, 'haber' => 90]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        $ok = $this->conta->registrar(now()->toDateString(), 'Aporte de capital', [['cuenta_id' => $caja, 'debe' => 1000000], ['cuenta_id' => $capital, 'haber' => 1000000]], $this->contador);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->esperarRechazoBd(fn () => DB::table('asiento_lineas')->where('asiento_id', $ok->id)->update(['debe' => 1]));
        $this->esperarRechazoBd(fn () => DB::table('asientos')->where('id', $ok->id)->delete());
    }

    public function test_asiento_manual_valida_cuadre_periodo_y_se_revierte_una_vez(): void
    {
        $caja = $this->conta->cuenta('caja')->id;
        $gastos = $this->conta->cuenta('gastos_generales')->id;
        $cc = $this->centro->id;
        $this->falla(fn () => $this->conta->registrar(now()->toDateString(), 'Mal', [['cuenta_id' => $caja, 'haber' => 100], ['cuenta_id' => $gastos, 'debe' => 90, 'centro_costo_id' => $cc]], $this->contador));
        $this->falla(fn () => $this->conta->registrar(now()->toDateString(), 'Una línea', [['cuenta_id' => $caja, 'haber' => 100]], $this->contador));

        $a = $this->conta->registrar(now()->toDateString(), 'Compra de útiles', [['cuenta_id' => $gastos, 'debe' => 12000, 'centro_costo_id' => $cc], ['cuenta_id' => $caja, 'haber' => 12000]], $this->contador);
        $r = $this->conta->revertir($a, $this->contador, 'Error de digitación');
        $this->assertSame(['reverso', $a->id, 0], [$r->tipo, $r->revierte_id, $this->saldo('gastos_generales')]);
        $this->falla(fn () => $this->conta->revertir($a, $this->contador, 'Otra vez'));

        $su = $this->usuario($this->empresa, 'Administrador del sistema', superadmin: true);
        $cambio = app(Parametros::class)->proponer('contabilidad.cierre_hasta', now()->toDateString(), 'empresa', 'Cierre', $this->contador);
        app(Parametros::class)->aprobar($cambio, $su);
        $this->falla(fn () => $this->conta->registrar(now()->toDateString(), 'En período cerrado', [['cuenta_id' => $gastos, 'debe' => 1, 'centro_costo_id' => $cc], ['cuenta_id' => $caja, 'haber' => 1]], $this->contador));
    }

    public function test_proveedores_y_acreedores_validan_rut_e_imputacion_por_defecto(): void
    {
        $u = $this->contador;
        $arriendo = $this->en(fn () => $this->conta->cuenta('arriendos')->id);
        $banco = $this->en(fn () => $this->conta->cuenta('banco')->id);
        $base = ['razon_social' => 'Arriendos Centro SpA', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30];

        $this->entrar($u)->post('/configuracion/terceros', $base + ['rut' => '76111111-1'])->assertSessionHasErrors('rut');
        // La cuenta por defecto debe ser de gasto.
        $this->entrar($u)->post('/configuracion/terceros', $base + ['rut' => '76.111.111-6', 'cuenta_gasto_id' => $banco])->assertSessionHasErrors('cuenta_gasto_id');
        $this->entrar($u)->post('/configuracion/terceros', $base + ['rut' => '76.111.111-6', 'cuenta_gasto_id' => $arriendo, 'centro_costo_id' => $this->centro->id])->assertSessionHasNoErrors();
        $this->entrar($u)->post('/configuracion/terceros', $base + ['rut' => '76111111-6'])->assertSessionHasErrors('rut');
        $this->entrar($u)->post('/configuracion/terceros', ['rut' => '97004000-5', 'razon_social' => 'Banco de Ejemplo', 'tipo' => 'acreedor', 'plazo_pago_dias' => 0])->assertSessionHasNoErrors();
        $this->entrar($u)->post('/configuracion/terceros', ['rut' => '12345678-5', 'razon_social' => 'X', 'tipo' => 'cliente', 'plazo_pago_dias' => 0])->assertSessionHasErrors('tipo');

        $t = $this->en(fn () => Tercero::where('rut', '76111111-6')->firstOrFail());
        $this->assertSame([$arriendo, $this->centro->id], [$t->cuenta_gasto_id, $t->centro_costo_id]);
        $this->entrar($u)->get('/configuracion/terceros?tipo=acreedor')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Configuracion/Terceros/Index')->has('terceros.data', 1)->where('terceros.data.0.tipo', 'acreedor'));
        $this->entrar($u)->getJson('/buscar/terceros?q=arriendos')->assertOk()->assertJsonCount(1);

        // Otra empresa no ve estos registros.
        $ajeno = $this->usuario($this->empresa(), 'Contador');
        $this->entrar($ajeno)->get('/configuracion/terceros')->assertOk()->assertInertia(fn ($p) => $p->has('terceros.data', 0));
    }

    public function test_pantallas_de_contabilidad_por_http(): void
    {
        $u = $this->contador;
        foreach (['/finanzas/centros-de-costo', '/finanzas/asientos', '/finanzas/asientos/crear', '/finanzas/plan-de-cuentas', '/finanzas/balances?vista=general', '/finanzas/balances?vista=resultados', '/configuracion/terceros'] as $ruta) {
            $this->entrar($u)->get($ruta)->assertOk();
        }
        $this->entrar($u)->get('/finanzas/balances?exportar=1')->assertOk();
        $this->entrar($u)->get('/finanzas/centros-de-costo?exportar=1')->assertOk();

        $caja = $this->en(fn () => $this->conta->cuenta('caja')->id);
        $gasto = $this->en(fn () => $this->conta->cuenta('gastos_generales')->id);
        $lineas = fn (int $haber, ?int $cc) => [['cuenta_id' => $gasto, 'debe' => 1000, 'haber' => 0, 'centro_costo_id' => $cc], ['cuenta_id' => $caja, 'debe' => 0, 'haber' => $haber]];
        $this->entrar($u)->post('/finanzas/asientos', ['fecha' => now()->toDateString(), 'glosa' => 'Compra menor', 'lineas' => $lineas(900, $this->centro->id)])->assertSessionHasErrors();
        $this->entrar($u)->post('/finanzas/asientos', ['fecha' => now()->toDateString(), 'glosa' => 'Compra menor', 'lineas' => $lineas(1000, null)])->assertSessionHasErrors();
        $this->entrar($u)->post('/finanzas/asientos', ['fecha' => now()->toDateString(), 'glosa' => 'Compra menor', 'lineas' => $lineas(1000, $this->centro->id)])->assertRedirect();
        $asiento = $this->en(fn () => Asiento::where('tipo', 'manual')->sole());
        $this->entrar($u)->get("/finanzas/asientos/{$asiento->id}")->assertOk();

        // Plan de cuentas: una cuenta nueva puede exigir centro de costo.
        $this->entrar($u)->post('/finanzas/plan-de-cuentas', ['codigo' => '5.1.20', 'nombre' => 'Capacitación', 'tipo' => 'gasto', 'exige_centro_costo' => true, 'activa' => true])->assertSessionHasNoErrors();
        $this->assertTrue($this->en(fn () => \App\Modules\Finanzas\Models\CuentaContable::where('codigo', '5.1.20')->value('exige_centro_costo')));

        // El aprobador de unidad no administra centros ni el plan.
        $aprobador = $this->usuario($this->empresa, 'Aprobador de unidad');
        $this->entrar($aprobador)->get('/finanzas/centros-de-costo')->assertForbidden();
        $this->entrar($aprobador)->post('/finanzas/plan-de-cuentas', ['codigo' => '5.1.21', 'nombre' => 'X', 'tipo' => 'gasto'])->assertForbidden();
    }
}
