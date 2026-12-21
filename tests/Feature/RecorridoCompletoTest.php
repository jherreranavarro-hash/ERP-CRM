<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Modules\Tesoreria\Models\MovimientoBancario;
use App\Modules\Tesoreria\Models\NominaPago;
use App\Support\Rut;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Recorrido de punta a punta por las pantallas, como lo haría el equipo: RCV →
 * imputación → aprobación → nómina → pago → cartola → F29 → cierre. Y que nada
 * de una empresa se vea ni se toque desde otra. Datos ficticios.
 */
class RecorridoCompletoTest extends TestCase
{
    private Empresa $a;

    private Empresa $b;

    private User $contador;

    private User $gerente;

    private User $tesorero;

    private User $contadorB;

    private CentroCosto $centro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->empresa(['rut' => '76086428-5']);
        $this->b = $this->empresa(['rut' => '77777777-7']);
        $this->contador = $this->usuario($this->a, 'Contador');
        $this->gerente = $this->usuario($this->a, 'Gerente');
        $this->tesorero = $this->usuario($this->a, 'Tesorero');
        $this->contadorB = $this->usuario($this->b, 'Contador');
        foreach ([$this->a, $this->b] as $e) {
            app(Tenancy::class)->como($e, function () use ($e) {
                app(Contabilidad::class)->asegurarPlan();
                $u = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
                $c = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-OPS', 'nombre' => 'Operaciones']);
                if ($e->is($this->a)) {
                    $this->centro = $c;
                }
            });
        }
    }

    private function en(Empresa $e, callable $fn): mixed
    {
        return app(Tenancy::class)->como($e, $fn);
    }

    private function cuenta(string $clave, ?Empresa $e = null): int
    {
        return $this->en($e ?? $this->a, fn () => app(Contabilidad::class)->cuenta($clave)->id);
    }

    private function archivo(string $nombre, string $contenido): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nombre, $contenido);
    }

    public function test_recorrido_de_punta_a_punta_y_aislamiento_entre_empresas(): void
    {
        $mes = now()->subMonthNoOverflow()->format('Y-m');
        $recep = now()->subMonthNoOverflow()->startOfMonth()->addDays(4);
        $f = $recep->format('d/m/Y');
        $prov = '76555555-'.Rut::dv('76555555');
        $rcv = "Nro;Tipo Doc;Tipo Compra;RUT Proveedor;Razon Social;Folio;Fecha Docto;Fecha Recepcion;Fecha Acuse;Monto Exento;Monto Neto;Monto IVA Recuperable;Monto Iva No Recuperable;Codigo IVA No Rec.;Monto Total\n"
            ."1;33;Del Giro;{$prov};Proveedor Ficticio SpA;101;{$f};{$f} 10:00:00;;0;500000;95000;0;;595000\n"
            ."2;33;Del Giro;{$prov};Proveedor Ficticio SpA;102;{$f};{$f} 11:00:00;;0;2000000;380000;0;;2380000\n";

        // 1. El contador carga el RCV y queda todo por imputar.
        $this->entrar($this->contador)->post('/documentos/registro-de-compras/rcv', ['archivo' => $this->archivo('rcv.csv', $rcv)])->assertSessionHasNoErrors();
        [$d1, $d2] = $this->en($this->a, fn () => DocumentoCompra::orderBy('folio')->get()->all());
        $this->assertSame([101, 102, 'pendiente'], [$d1->folio, $d2->folio, $d1->estado_imputacion]);
        $this->get('/finanzas/cierre-mensual?periodo='.$mes)->assertOk()->assertInertia(fn ($p) => $p->where('verificaciones', fn ($v) => collect($v)->firstWhere('clave', 'sin_imputar')['cantidad'] === 2));

        // 2. Imputa: bajo el umbral se contabiliza; sobre él espera a otra persona.
        $gastos = $this->cuenta('gastos_generales');
        foreach ([$d1, $d2] as $d) {
            $this->post("/documentos/compras/{$d->id}/imputar", ['lineas' => [['cuenta_id' => $gastos, 'centro_costo_id' => $this->centro->id, 'monto' => $d->monto_neto]]])->assertSessionHasNoErrors();
        }
        $this->post("/documentos/compras/{$d2->id}/aprobar")->assertSessionHasErrors();
        $this->entrar($this->gerente)->post("/documentos/compras/{$d2->id}/aprobar")->assertSessionHasNoErrors();
        $this->assertSame(['aprobado', 'aprobado'], $this->en($this->a, fn () => [$d1->fresh()->estado_imputacion, $d2->fresh()->estado_imputacion]));

        // 3. Tesorería: cuenta bancaria, nómina, aprobación, archivo y pago.
        $this->entrar($this->tesorero)->post('/tesoreria/cuentas-bancarias', ['banco' => 'Banco Ficticio', 'numero' => '000123', 'nombre' => 'Pago proveedores', 'tipo' => 'corriente',
            'cuenta_contable_id' => $this->cuenta('banco'), 'activa' => true])->assertSessionHasNoErrors();
        $cuentaId = $this->en($this->a, fn () => \App\Modules\Finanzas\Models\CuentaBancaria::value('id'));
        $this->get('/tesoreria/vencimientos')->assertOk()->assertInertia(fn ($p) => $p->where('resumen.total', 2975000));
        $this->post('/tesoreria/nominas', ['cuenta_bancaria_id' => $cuentaId, 'fecha_pago' => now()->toDateString(),
            'items' => [['tipo' => 'documento_compra', 'id' => $d1->id], ['tipo' => 'documento_compra', 'id' => $d2->id]]])->assertSessionHasNoErrors();
        $nomina = $this->en($this->a, fn () => NominaPago::firstOrFail());
        $this->post("/tesoreria/nominas/{$nomina->id}/aprobar")->assertSessionHasNoErrors();
        $this->assertStringContainsString('2975000', $this->get("/tesoreria/nominas/{$nomina->id}/archivo")->assertOk()->streamedContent());
        $this->post("/tesoreria/nominas/{$nomina->id}/pagar", ['fecha' => now()->toDateString()])->assertSessionHasNoErrors();

        // 4. Cartola: el cargo del banco calza solo con el asiento de la nómina.
        $hoy = now()->format('d/m/Y');
        $this->post('/tesoreria/conciliacion/importar', ['cuenta_bancaria_id' => $cuentaId, 'archivo' => $this->archivo('cartola.csv',
            "Fecha;Descripción;N° Documento;Cargos;Abonos;Saldo\n{$hoy};PAGO NOMINA PROVEEDORES;55;2.975.000;;7.025.000\n")])->assertSessionHasNoErrors();
        $mov = $this->en($this->a, fn () => MovimientoBancario::firstOrFail());
        $this->assertSame('conciliado', $mov->estado);

        // 5. Cierre del mes: F29, centralización (contador) y cierre (gerente).
        $this->entrar($this->contador)->post('/acreedores/impuestos/f29', ['periodo' => $mes, 'iva_debito' => 0, 'base_ppm' => 0, 'remanente_anterior' => 0])->assertSessionHasNoErrors();
        $this->post('/finanzas/cierre-mensual/centralizar', ['periodo' => $mes])->assertSessionHasNoErrors();
        $this->post('/finanzas/cierre-mensual/cerrar', ['periodo' => $mes])->assertSessionHasErrors('periodo');
        $this->entrar($this->gerente)->post('/finanzas/cierre-mensual/cerrar', ['periodo' => $mes])->assertSessionHasNoErrors();
        $this->assertSame(now()->subMonthNoOverflow()->endOfMonth()->toDateString(), $this->en($this->a, fn () => app(Contabilidad::class)->cierreHasta()));
        $this->assertSame(475000, $this->en($this->a, fn () => app(Contabilidad::class)->saldos(null, now()->toDateString())->firstWhere('cuenta_id', $this->cuenta('iva_remanente'))->saldo));

        // 6. Aislamiento: la otra empresa no ve ni toca nada de la primera, y su período sigue abierto.
        $this->entrar($this->contadorB);
        $this->get("/documentos/compras/{$d1->id}")->assertNotFound();
        $this->get("/tesoreria/nominas/{$nomina->id}")->assertNotFound();
        $this->post("/documentos/compras/{$d1->id}/anular", ['motivo' => 'x'])->assertNotFound();
        $this->get('/documentos/registro-de-compras')->assertOk()->assertInertia(fn ($p) => $p->where('documentos.total', 0));
        $this->get('/reportes/antiguedad-de-deuda')->assertOk()->assertInertia(fn ($p) => $p->where('totales.total', 0));
        $this->get('/finanzas/cierre-mensual?periodo='.$mes)->assertOk()->assertInertia(fn ($p) => $p->where('cerrado', false));
        $this->assertNull($this->en($this->b, fn () => app(Contabilidad::class)->cierreHasta()));
        $this->post('/finanzas/asientos', ['fecha' => $recep->toDateString(), 'glosa' => 'Ajuste en B', 'lineas' => [
            ['cuenta_id' => $this->cuenta('banco', $this->b), 'debe' => 1000, 'haber' => 0], ['cuenta_id' => $this->cuenta('capital', $this->b), 'debe' => 0, 'haber' => 1000]]])->assertSessionHasNoErrors();
        // Ni con un id de cuenta de la otra empresa.
        $this->post('/finanzas/asientos', ['fecha' => now()->toDateString(), 'glosa' => 'Cruzado', 'lineas' => [
            ['cuenta_id' => $this->cuenta('banco'), 'debe' => 1000, 'haber' => 0], ['cuenta_id' => $this->cuenta('capital', $this->b), 'debe' => 0, 'haber' => 1000]]])->assertSessionHasErrors();

        // Un superadmin que cambia a la otra empresa tampoco ve los documentos de la primera.
        $admin = $this->usuario(null, superadmin: true);
        $this->entrar($admin)->post('/empresa-activa', ['empresa_id' => $this->b->id]);
        $this->get("/documentos/compras/{$d1->id}")->assertNotFound();
        $this->get("/tesoreria/movimientos/{$mov->id}/deshacer")->assertStatus(405);
        $this->post("/tesoreria/movimientos/{$mov->id}/deshacer")->assertNotFound();
    }
}
