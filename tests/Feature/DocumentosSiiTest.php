<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\ImportadorSii;
use App\Modules\Documentos\Imputacion;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Documentos\RespuestaSii;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\Asiento;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Support\Rut;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Fase 2: RCV y XML del SII, imputación con cuatro ojos, asiento automático, reclamos y libro de compras. Datos ficticios. */
class DocumentosSiiTest extends TestCase
{
    private Empresa $empresa;

    private User $contador;

    private User $otroContador;

    private CentroCosto $ops;

    private CentroCosto $adm;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->empresa = $this->empresa(['rut' => '76086428-5']);
        $this->contador = $this->usuario($this->empresa, 'Contador');
        $this->otroContador = $this->usuario($this->empresa, 'Contador');
        $this->en(function () {
            app(Contabilidad::class)->asegurarPlan();
            $u = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
            $this->adm = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-GEN', 'nombre' => 'General']);
            $this->ops = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-OPS', 'nombre' => 'Operaciones']);
        });
    }

    private function en(callable $fn): mixed
    {
        return app(Tenancy::class)->como($this->empresa, $fn);
    }

    private static function rut(string $cuerpo): string
    {
        return $cuerpo.'-'.Rut::dv($cuerpo);
    }

    private function falla(callable $fn, string $texto = ''): void
    {
        try {
            $fn();
            $this->fail('Debió rechazarse.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($texto, implode(' ', $e->validator->errors()->all()));
        }
    }

    private function rcv(array $filas, bool $latin1 = false): string
    {
        $csv = "Nro;Tipo Doc;Tipo Compra;RUT Proveedor;Razon Social;Folio;Fecha Docto;Fecha Recepcion;Fecha Acuse;Monto Exento;Monto Neto;Monto IVA Recuperable;Monto Iva No Recuperable;Codigo IVA No Rec.;Monto Total\n";
        foreach ($filas as $i => $f) {
            $csv .= ($i + 1).';'.implode(';', $f)."\n";
        }
        $ruta = tempnam(sys_get_temp_dir(), 'rcv');
        file_put_contents($ruta, $latin1 ? mb_convert_encoding($csv, 'ISO-8859-1', 'UTF-8') : $csv);

        return $ruta;
    }

    private function dte(string $emisor, int $tipo, int $folio, int $neto, string $receptor = '76086428-5'): string
    {
        $iva = (int) round($neto * 0.19);
        $total = $neto + $iva;

        return <<<XML
            <DTE version="1.0"><Documento ID="F{$folio}T{$tipo}"><Encabezado>
                <IdDoc><TipoDTE>{$tipo}</TipoDTE><Folio>{$folio}</Folio><FchEmis>2026-12-02</FchEmis><FchVenc>2027-01-01</FchVenc></IdDoc>
                <Emisor><RUTEmisor>{$emisor}</RUTEmisor><RznSoc>Servicios Ficticios SpA</RznSoc><GiroEmis>Servicios informáticos</GiroEmis></Emisor>
                <Receptor><RUTRecep>{$receptor}</RUTRecep><RznSocRecep>Receptor</RznSocRecep></Receptor>
                <Totales><MntNeto>{$neto}</MntNeto><TasaIVA>19</TasaIVA><IVA>{$iva}</IVA><MntTotal>{$total}</MntTotal></Totales>
            </Encabezado>
            <Detalle><NroLinDet>1</NroLinDet><NmbItem>Soporte mensual</NmbItem><QtyItem>1</QtyItem><PrcItem>{$neto}</PrcItem><MontoItem>{$neto}</MontoItem></Detalle>
            </Documento></DTE>
            XML;
    }

    private function envio(string ...$dtes): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><EnvioDTE xmlns="http://www.sii.cl/SiiDte" version="1.0"><SetDTE ID="SetDoc">'.implode('', $dtes).'</SetDTE></EnvioDTE>';
    }

    /** Documento con montos del SII listo para imputar. */
    private function documento(int $neto, int $tipo = 33, ?string $rut = null, ?int $cuentaDefecto = null): DocumentoCompra
    {
        return $this->en(function () use ($neto, $tipo, $rut, $cuentaDefecto) {
            $t = Tercero::firstOrCreate(['rut' => $rut ?? self::rut('76555555')], ['razon_social' => 'Proveedor Ficticio', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30, 'cuenta_gasto_id' => $cuentaDefecto]);
            $iva = (int) round($neto * 0.19);

            return DocumentoCompra::create(['tercero_id' => $t->id, 'tipo_dte' => $tipo, 'folio' => random_int(1, 999999), 'fecha_emision' => '2026-12-05', 'fecha_recepcion' => now()->subDays(2)->toDateString(),
                'monto_neto' => $neto, 'monto_exento' => 0, 'monto_iva' => $iva, 'monto_total' => $neto + $iva, 'origen' => 'rcv', 'en_rcv' => true]);
        });
    }

    private function saldo(string $clave, ?int $centro = null): int
    {
        return $this->en(fn () => app(Contabilidad::class)->saldos(null, '2027-12-31', $centro)->firstWhere('codigo', app(Contabilidad::class)->cuenta($clave)->codigo)->saldo);
    }

    public function test_rcv_crea_y_completa_documentos_con_montos_del_sii(): void
    {
        // Documento que ya venía de la planilla, pagado y sin neto ni IVA.
        $this->en(function () {
            $t = Tercero::create(['rut' => self::rut('76111111'), 'razon_social' => 'Telefonía Uno', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30]);
            DocumentoCompra::create(['tercero_id' => $t->id, 'tipo_dte' => 33, 'folio' => 501, 'fecha_emision' => '2026-12-01', 'monto_total' => 119000, 'estado_pago' => 'pagado', 'origen' => 'planilla']);
        });
        $ruta = $this->rcv([
            ['33', 'Del Giro', self::rut('76111111'), 'Telefonía Uno SpA', '501', '01/12/2026', '02/12/2026 10:15:00', '', '0', '100000', '19000', '', '', '119000'],
            ['34', 'Del Giro', self::rut('77222222'), 'Asesoría Ñandú Ltda', '77', '03/12/2026', '03/12/2026 09:00:00', '', '50000', '0', '0', '', '', '50000'],
            ['61', 'Del Giro', self::rut('76111111'), 'Telefonía Uno SpA', '12', '04/12/2026', '04/12/2026 09:00:00', '', '0', '10000', '1900', '', '', '11900'],
            ['33', 'Del Giro', '11111111-2', 'RUT Malo', '1', '04/12/2026', '04/12/2026', '', '0', '100', '19', '', '', '119'],
            ['39', 'Del Giro', self::rut('76111111'), 'Boleta', '2', '04/12/2026', '04/12/2026', '', '0', '100', '19', '', '', '119'],
        ], latin1: true);

        $r = $this->en(fn () => app(ImportadorSii::class)->importarRcv($ruta));
        $this->assertSame([5, 2, 1, 1], [$r['filas'], $r['nuevos'], $r['actualizados'], $r['proveedores_nuevos']]);
        $this->assertCount(2, $r['omitidas']);

        $this->en(function () {
            $f = DocumentoCompra::where('folio', 501)->sole();
            $this->assertSame([100000, 19000, true, '2026-12-02', 'pagado'], [$f->monto_neto, $f->monto_iva, $f->en_rcv, $f->fecha_recepcion->format('Y-m-d'), $f->estado_pago]);
            $this->assertFalse($f->montosEstimados());
            $exenta = DocumentoCompra::where('folio', 77)->with('tercero')->sole();
            $this->assertSame('Asesoría Ñandú Ltda', $exenta->tercero->razon_social, 'El CSV en ISO-8859-1 se convierte a UTF-8.');
            $this->assertSame([0, 50000], [$exenta->ivaCredito(), $exenta->costo()]);
            $this->assertSame($this->adm->id, $exenta->centro_costo_id);
        });

        $r2 = $this->en(fn () => app(ImportadorSii::class)->importarRcv($ruta));
        $this->assertSame([0, 0, 3], [$r2['nuevos'], $r2['actualizados'], $r2['sin_cambios']]);
    }

    public function test_xml_guarda_detalle_y_archivo_y_rechaza_receptor_ajeno_y_doctype(): void
    {
        $emisor = self::rut('76999999');
        $xml = $this->envio($this->dte($emisor, 33, 9001, 200000), $this->dte($emisor, 33, 9002, 1000, '96000000-'.Rut::dv('96000000')));
        $r = $this->en(fn () => app(ImportadorSii::class)->importarXml([
            'envio.xml' => $xml,
            'malo.xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>',
        ]));
        $this->assertSame([1, 1], [$r['nuevos'], $r['proveedores_nuevos']]);
        $this->assertCount(2, $r['omitidas']);
        $this->assertStringContainsString('el receptor es', $r['omitidas'][0]);

        $this->en(function () {
            $d = DocumentoCompra::where('folio', 9001)->with('tercero')->sole();
            $this->assertSame([200000, 38000, 238000, '2027-01-01'], [$d->monto_neto, $d->monto_iva, $d->monto_total, $d->fecha_vencimiento->format('Y-m-d')]);
            $this->assertSame('Soporte mensual', $d->detalle[0]['nombre']);
            $this->assertSame('Servicios informáticos', $d->tercero->giro);
            Storage::disk('local')->assertExists($d->xml_ruta);
        });
    }

    public function test_imputacion_bajo_umbral_contabiliza_con_reparto_por_centro(): void
    {
        $gastos = $this->en(fn () => app(Contabilidad::class)->cuenta('gastos_generales')->id);
        $tec = $this->en(fn () => app(Contabilidad::class)->cuenta('tecnologia')->id);
        $d = $this->documento(100000, cuentaDefecto: $gastos);
        $imp = app(Imputacion::class);

        $this->en(function () use ($d, $imp, $gastos, $tec) {
            $this->assertSame([['cuenta_id' => $gastos, 'centro_costo_id' => null, 'monto' => 100000, 'glosa' => null]], $imp->sugerencia($d->fresh('tercero')));
            $this->falla(fn () => $imp->imputar($d, [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 90000]], $this->contador), 'suma');
            $this->falla(fn () => $imp->imputar($d, [['cuenta_id' => $gastos, 'centro_costo_id' => null, 'monto' => 100000]], $this->contador), 'exige centro');

            $d = $imp->imputar($d, [
                ['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 60000],
                ['cuenta_id' => $tec, 'centro_costo_id' => $this->adm->id, 'monto' => 40000],
            ], $this->contador);
            $this->assertSame('aprobado', $d->estado_imputacion, 'Bajo el umbral se contabiliza al imputar.');
            $a = Asiento::with('lineas')->findOrFail($d->asiento_id);
            $this->assertSame(['automatico', 'documento_compra', $d->id, 119000], [$a->tipo, $a->origen_tipo, $a->origen_id, $a->total]);
        });
        $this->assertSame(60000, $this->saldo('gastos_generales', $this->ops->id));
        $this->assertSame(40000, $this->saldo('tecnologia', $this->adm->id));
        $this->assertSame(19000, $this->saldo('iva_credito'));
        $this->assertSame(119000, $this->saldo('proveedores'));

        // El siguiente documento del mismo proveedor sugiere el mismo reparto en proporción.
        $d2 = $this->documento(50000, cuentaDefecto: $gastos);
        $sug = $this->en(fn () => $imp->sugerencia($d2->fresh('tercero')));
        $this->assertSame([30000, 20000], array_column($sug, 'monto'));
        $this->assertSame([$this->ops->id, $this->adm->id], array_column($sug, 'centro_costo_id'));

        // Anular revierte el asiento y devuelve el documento a la bandeja.
        $this->en(function () use ($d, $imp) {
            $this->falla(fn () => $imp->anular($d->fresh(), $this->contador, ''), 'motivo');
            $imp->anular($d->fresh(), $this->contador, 'Centro equivocado');
            $this->assertSame('pendiente', $d->fresh()->estado_imputacion);
        });
        $this->assertSame(0, $this->saldo('proveedores'));

        // Se puede volver a contabilizar después de anular (nueva versión del asiento del mismo origen).
        $this->en(fn () => $imp->imputar($d->fresh(), [['cuenta_id' => $gastos, 'centro_costo_id' => $this->adm->id, 'monto' => 100000]], $this->contador));
        $this->assertSame(119000, $this->saldo('proveedores'));
        $this->assertSame(100000, $this->saldo('gastos_generales', $this->adm->id));
        $this->assertSame(2, $this->en(fn () => Asiento::where(['tipo' => 'automatico', 'origen_tipo' => 'documento_compra', 'origen_id' => $d->id])->max('origen_version')));
    }

    public function test_sobre_umbral_exige_segunda_persona_y_nota_de_credito_va_al_reves(): void
    {
        $gastos = $this->en(fn () => app(Contabilidad::class)->cuenta('gastos_generales')->id);
        $d = $this->documento(2000000);
        $imp = app(Imputacion::class);
        $lineas = [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 2000000]];

        $this->en(function () use ($d, $imp, $lineas) {
            $d = $imp->imputar($d, $lineas, $this->contador);
            $this->assertSame('imputado', $d->estado_imputacion);
            $this->assertNull($d->asiento_id);
            $this->falla(fn () => $imp->aprobar($d, $this->contador), 'no puede aprobarlo');
            $this->falla(fn () => $imp->rechazar($d, $this->otroContador, ' '), 'por qué');
            $d = $imp->rechazar($d, $this->otroContador, 'Falta separar el centro');
            $this->assertSame(['pendiente', 'Falta separar el centro'], [$d->estado_imputacion, $d->motivo_rechazo]);
            $d = $imp->imputar($d, $lineas, $this->contador);
            $d = $imp->aprobar($d, $this->otroContador);
            $this->assertSame(['aprobado', $this->otroContador->id], [$d->estado_imputacion, $d->aprobado_por]);
        });
        $this->assertSame(2380000, $this->saldo('proveedores'));

        $nc = $this->documento(100000, tipo: 61);
        $this->en(fn () => $imp->imputar($nc, [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 100000]], $this->contador));
        $this->assertSame(2380000 - 119000, $this->saldo('proveedores'));
        $this->assertSame(2000000 - 100000, $this->saldo('gastos_generales', $this->ops->id));
    }

    public function test_planilla_sin_montos_estima_iva_e_imputacion_masiva(): void
    {
        $gastos = $this->en(fn () => app(Contabilidad::class)->cuenta('gastos_generales')->id);
        [$con, $sin, $nulo] = $this->en(function () use ($gastos) {
            $t = Tercero::create(['rut' => self::rut('76777777'), 'razon_social' => 'Aseo Ficticio', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30, 'cuenta_gasto_id' => $gastos, 'centro_costo_id' => $this->ops->id]);
            $t2 = Tercero::create(['rut' => self::rut('76888888'), 'razon_social' => 'Sin cuenta', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30]);
            $base = ['fecha_emision' => '2026-12-01', 'origen' => 'planilla', 'tipo_dte' => 33];

            return [
                DocumentoCompra::create($base + ['tercero_id' => $t->id, 'folio' => 1, 'monto_total' => 119000]),
                DocumentoCompra::create($base + ['tercero_id' => $t2->id, 'folio' => 2, 'monto_total' => 50000]),
                DocumentoCompra::create($base + ['tercero_id' => $t->id, 'folio' => 3, 'monto_total' => 10000, 'estado_pago' => 'nulo']),
            ];
        });
        $this->assertTrue($con->montosEstimados());
        $this->assertSame([19000, 100000], [$con->ivaCredito(), $con->costo()]);

        $r = $this->en(fn () => app(Imputacion::class)->imputarConSugerencia([$con->id, $sin->id, $nulo->id], $this->contador));
        $this->assertSame(['imputados' => 1, 'contabilizados' => 1, 'sin_sugerencia' => 2], $r);
        $this->assertSame(100000, $this->saldo('gastos_generales', $this->ops->id));
        $this->assertStringContainsString('IVA estimado', $this->en(fn () => Asiento::findOrFail($con->fresh()->asiento_id)->glosa));
    }

    public function test_aceptar_o_reclamar_dentro_del_plazo(): void
    {
        $sii = app(RespuestaSii::class);
        $d = $this->documento(10000);
        $viejo = $this->documento(10000);
        $this->en(fn () => $viejo->forceFill(['fecha_recepcion' => now()->subDays(9)->toDateString()])->save());

        $this->en(function () use ($sii, $d, $viejo) {
            $this->falla(fn () => $sii->responder($viejo, 'RCD', $this->contador), 'plazo');
            $d = $sii->responder($d, 'RCD', $this->contador);
            $this->assertSame(['reclamado', 'RCD'], [$d->estado_sii, $d->reclamo_codigo]);
            $this->assertFalse($d->imputable());
            $this->falla(fn () => $sii->responder($d, 'ACD', $this->contador), 'ya tiene');
            $gastos = app(Contabilidad::class)->cuenta('gastos_generales')->id;
            $this->falla(fn () => app(Imputacion::class)->imputar($d, [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 10000]], $this->contador), 'reclamado');
        });

        // Un documento contabilizado no se reclama sin anular antes.
        $c = $this->documento(10000);
        $this->en(function () use ($c, $sii) {
            $gastos = app(Contabilidad::class)->cuenta('gastos_generales')->id;
            app(Imputacion::class)->imputar($c, [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 10000]], $this->contador);
            $this->falla(fn () => $sii->responder($c->fresh(), 'RFT', $this->contador), 'anula');
            $this->assertSame('aceptado', $sii->responder($c->fresh(), 'ACD', $this->contador)->estado_sii);
        });
    }

    public function test_libro_de_compras_resta_notas_de_credito_y_excluye_nulos(): void
    {
        $this->en(function () {
            $t = Tercero::create(['rut' => self::rut('76111111'), 'razon_social' => 'Uno', 'tipo' => 'proveedor', 'plazo_pago_dias' => 30]);
            $b = ['tercero_id' => $t->id, 'fecha_emision' => '2026-11-28', 'fecha_recepcion' => '2026-12-01', 'origen' => 'rcv', 'en_rcv' => true, 'monto_exento' => 0];
            DocumentoCompra::create($b + ['tipo_dte' => 33, 'folio' => 1, 'monto_neto' => 100000, 'monto_iva' => 19000, 'monto_total' => 119000]);
            DocumentoCompra::create($b + ['tipo_dte' => 61, 'folio' => 2, 'monto_neto' => 10000, 'monto_iva' => 1900, 'monto_total' => 11900]);
            DocumentoCompra::create($b + ['tipo_dte' => 33, 'folio' => 3, 'monto_neto' => 5000, 'monto_iva' => 950, 'monto_total' => 5950, 'estado_pago' => 'nulo']);
            DocumentoCompra::create(array_merge($b, ['tipo_dte' => 33, 'folio' => 4, 'monto_neto' => 5000, 'monto_iva' => 950, 'monto_total' => 5950, 'fecha_recepcion' => '2026-11-30']));
        });

        $this->entrar($this->contador)->get('/documentos/libro-de-compras?mes=2026-12')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Documentos/LibroCompras')
                ->has('filas', 2)
                ->where('totales.neto', 90000)->where('totales.iva', 17100)->where('totales.total', 107100));
        $csv = $this->entrar($this->contador)->get('/documentos/libro-de-compras?mes=2026-12&exportar=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('-11900', $csv);
    }

    public function test_pantallas_y_permisos_por_http(): void
    {
        $gastos = $this->en(fn () => app(Contabilidad::class)->cuenta('gastos_generales')->id);
        $d = $this->documento(2000000, cuentaDefecto: $gastos);

        $this->entrar($this->contador)->get("/documentos/compras/{$d->id}")->assertOk()
            ->assertInertia(fn ($p) => $p->component('Documentos/Documento')->where('documento.costo', 2000000)->where('documento.puede_responder', true)->has('lineas', 1));
        $this->entrar($this->contador)->get('/documentos/por-imputar')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Documentos/PorImputar')->where('conteo.pendiente', 1)->where('documentos.data.0.sugerido', true));
        $this->entrar($this->contador)->get('/documentos/reclamos')->assertOk()->assertInertia(fn ($p) => $p->where('documentos.total', 1));

        // El aprobador de unidad ve y aprueba, pero no imputa.
        $aprobador = $this->usuario($this->empresa, 'Aprobador de unidad');
        $linea = ['lineas' => [['cuenta_id' => $gastos, 'centro_costo_id' => $this->ops->id, 'monto' => 2000000]]];
        $this->entrar($aprobador)->post("/documentos/compras/{$d->id}/imputar", $linea)->assertForbidden();
        $this->entrar($this->contador)->post("/documentos/compras/{$d->id}/imputar", $linea)->assertSessionHasNoErrors();
        $this->entrar($this->contador)->post("/documentos/compras/{$d->id}/aprobar")->assertSessionHasErrors('documento');
        $this->entrar($aprobador)->get("/documentos/compras/{$d->id}")->assertOk();
        $this->entrar($aprobador)->post("/documentos/compras/{$d->id}/aprobar")->assertSessionHasNoErrors();
        $this->assertSame('aprobado', $this->en(fn () => $d->fresh()->estado_imputacion));

        // El asiento enlaza al documento.
        $asiento = $this->en(fn () => $d->fresh()->asiento_id);
        $this->entrar($this->contador)->get("/finanzas/asientos/{$asiento}")->assertInertia(fn ($p) => $p->where('asiento.origen.url', "/documentos/compras/{$d->id}"));

        // Carga de RCV y XML por HTTP.
        $rcv = new UploadedFile($this->rcv([['33', 'Del Giro', self::rut('76121212'), 'Nuevo', '10', '01/12/2026', '01/12/2026', '', '0', '1000', '190', '', '', '1190']]), 'rcv.csv', 'text/csv', null, true);
        $this->entrar($this->contador)->post('/documentos/registro-de-compras/rcv', ['archivo' => $rcv])->assertSessionHasNoErrors()->assertSessionHas('exito');
        $xml = UploadedFile::fake()->createWithContent('f.xml', $this->envio($this->dte(self::rut('76131313'), 33, 5, 1000)));
        $this->entrar($this->contador)->post('/documentos/registro-de-compras/xml', ['archivos' => [$xml]])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->en(fn () => DocumentoCompra::count()));

        // El tesorero no imputa ni responde al SII.
        $tesorero = $this->usuario($this->empresa, 'Tesorero');
        $this->entrar($tesorero)->post("/documentos/compras/{$d->id}/responder", ['codigo' => 'ACD'])->assertForbidden();
        $this->entrar($tesorero)->post('/documentos/por-imputar/masivo', ['ids' => [$d->id]])->assertForbidden();
    }
}
