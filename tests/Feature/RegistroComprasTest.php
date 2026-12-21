<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Documentos\ImportadorPlanillaPagos;
use App\Modules\Documentos\Models\DocumentoCompra;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\Tercero;
use App\Modules\Finanzas\Models\UnidadNegocio;
use App\Support\Importacion\LectorXlsx;
use App\Support\Rut;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;
use ZipArchive;

/** Registro de compras poblado desde la planilla de pago a proveedores (.xlsx). Datos ficticios. */
class RegistroComprasTest extends TestCase
{
    private Empresa $empresa;

    private User $contador;

    private CentroCosto $centro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = $this->empresa(['rut' => '76086428-5']);
        $this->contador = $this->usuario($this->empresa, 'Contador');
        $this->en(function () {
            $u = UnidadNegocio::create(['codigo' => 'SRV', 'nombre' => 'Servicios']);
            $this->centro = CentroCosto::create(['unidad_negocio_id' => $u->id, 'codigo' => 'SRV-GEN', 'nombre' => 'General']);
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

    /** Arma una planilla .xlsx como la de pagos: una fila de totales, encabezados y documentos. */
    private function planilla(array $filas): string
    {
        $col = fn (int $i) => chr(65 + $i);
        $xml = '';
        foreach (array_merge([[null, null, null, null, null, null, 123]], [['QWERTY', 'Emisor', 'Razón Social', 'Documento', 'Folio', 'Fecha', 'Monto', 'Estado', 'PENDIENTE', 'OFicinA', 'Tipo Servicio', 'N° Observaciones', 'Fecha Venc.Factura', 'DATO2 ']], $filas) as $n => $fila) {
            $xml .= '<row r="'.($n + 1).'">';
            foreach ($fila as $i => $v) {
                $ref = $col($i).($n + 1);
                if ($v === null) {
                    continue;
                }
                $xml .= is_int($v) || is_float($v)
                    ? "<c r=\"{$ref}\"><v>{$v}</v></c>"
                    : "<c r=\"{$ref}\" t=\"inlineStr\"><is><t>".htmlspecialchars($v, ENT_XML1).'</t></is></c>';
            }
            $xml .= '</row>';
        }
        $ruta = tempnam(sys_get_temp_dir(), 'planilla').'.xlsx';
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/hoja.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Compras" sheetId="1" r:id="rId7"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId7" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/hoja.xml"/></Relationships>');
        $zip->addFromString('xl/worksheets/hoja.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$xml.'</sheetData></worksheet>');
        $zip->close();

        return $ruta;
    }

    private function filasDemo(): array
    {
        // 46357 = 01-12-2026 en número de serie de Excel
        return [
            [106, self::rut('76111111'), 'Telefonía Uno SpA', 'Factura Electronica', 501, 46357, 119000, null, 'En Proceso de Pago', null, 'Recurrente'],
            [null, self::rut('76111111'), 'Telefonía Uno SpA', 'Factura Electronica', 502, 46357, 50000, 'PAGADO', null, null, 'Recurrente'],
            [null, self::rut('76111111'), 'Telefonía Uno SpA', 'Nota de Credito Electronica', 12, 46357, -20000, 'Pagado'],
            [null, self::rut('97000000'), 'Banco Ficticio', 'Factura Exenta Electronica', 9001, 46357, 7800, 'Banco'],
            [null, self::rut('77222222'), 'Limpieza Dos Ltda', 'Factura Electronica', 33, 46357, 45000, 'PAGADO', null, null, 'Esporadico', null, null, 'Art.Aseo'],
            ['Manual', 762222221, 'Grúas Tres', 'Factura Electronica', 7, 46350, 80000, 'Gruas e Incautaciones', null, null, 'Factura por P&S'],
            [null, self::rut('76333333'), 'Anulado SpA', 'Factura Electronica', 8, 46357, 10000, 'NULA', 'NULA'],
            [null, self::rut('76444444'), 'Pendiente SpA', null, 9, null, 30000, null],
            [null, '11111111-2', 'RUT Malo', 'Factura Electronica', 10, 46357, 1000, 'PAGADO'],
        ];
    }

    public function test_lector_xlsx_lee_la_primera_hoja_con_fechas_de_excel(): void
    {
        $filas = LectorXlsx::filas($this->planilla($this->filasDemo()));
        $this->assertSame('Emisor', $filas[1][1]);
        $this->assertSame(501, $filas[2][4]);
        $this->assertSame('2026-12-01', LectorXlsx::fecha($filas[2][5]));
        $this->assertSame('2026-12-01', LectorXlsx::fecha('01-12-2026'));
    }

    public function test_importa_proveedores_documentos_estados_e_imputacion_y_es_idempotente(): void
    {
        $ruta = $this->planilla($this->filasDemo());
        $r = $this->en(fn () => app(ImportadorPlanillaPagos::class)->importar($ruta));

        $this->assertSame(9, $r['filas']);
        $this->assertSame(8, $r['documentos_nuevos']);
        $this->assertSame(6, $r['proveedores_nuevos']);
        $this->assertCount(1, $r['omitidas']);
        $this->assertStringContainsString('no válido', $r['omitidas'][0]);

        $this->en(function () {
            $doc = fn (int $folio) => DocumentoCompra::where('folio', $folio)->sole();
            $this->assertSame('en_nomina', $doc(501)->estado_pago);
            $this->assertSame(106, $doc(501)->nomina);
            $this->assertSame('2026-12-01', $doc(501)->fecha_emision->format('Y-m-d'));
            $this->assertSame('2026-12-31', $doc(501)->fecha_vencimiento->format('Y-m-d'));
            $this->assertSame('Recurrente', $doc(501)->tipo_servicio);
            $this->assertSame('pagado', $doc(502)->estado_pago);

            $nc = $doc(12);
            $this->assertSame(61, $nc->tipo_dte);
            $this->assertSame(20000, $nc->monto_total);
            $this->assertSame(-1, $nc->signo());

            $banco = $doc(9001);
            $this->assertSame(['pagado', 'cargo_automatico', 'Comisiones bancarias', 34], [$banco->estado_pago, $banco->medio_pago, $banco->categoria, $banco->tipo_dte]);
            $this->assertSame(app(Contabilidad::class)->cuenta('gastos_bancarios')->id, $banco->cuenta_gasto_id);

            $aseo = $doc(33);
            $this->assertSame('Aseo y mantención', $aseo->categoria);
            $this->assertSame($this->centro->id, $aseo->centro_costo_id, 'Sin centro propio del proveedor, va al centro general.');
            // El proveedor queda con la cuenta más usada como imputación por defecto.
            $this->assertSame(app(Contabilidad::class)->cuenta('gastos_generales')->id, Tercero::where('rut', self::rut('77222222'))->value('cuenta_gasto_id'));

            // RUT numérico sin guion (762222221) se normaliza.
            $gruas = $doc(7);
            $this->assertSame('76222222-1', $gruas->tercero->rut);
            $this->assertSame(['revisar', 'Factura por P&S'], [$gruas->estado_pago, $gruas->tipo_servicio]);
            $this->assertStringContainsString('Marca: Manual', $gruas->observacion);

            $this->assertSame('nulo', $doc(8)->estado_pago);
            $sinTipo = $doc(9);
            $this->assertSame([33, 'pendiente', null], [$sinTipo->tipo_dte, $sinTipo->estado_pago, $sinTipo->fecha_emision]);
            $this->assertStringContainsString('no informado', $sinTipo->observacion);
        });

        // Cargar la misma planilla otra vez no duplica ni cambia nada.
        $r2 = $this->en(fn () => app(ImportadorPlanillaPagos::class)->importar($ruta));
        $this->assertSame([0, 0, 8, 0], [$r2['documentos_nuevos'], $r2['documentos_actualizados'], $r2['sin_cambios'], $r2['proveedores_nuevos']]);

        // Si cambia el estado en la planilla, se actualiza.
        $filas = $this->filasDemo();
        $filas[0][7] = 'PAGADO';
        $r3 = $this->en(fn () => app(ImportadorPlanillaPagos::class)->importar($this->planilla($filas)));
        $this->assertSame(1, $r3['documentos_actualizados']);
        $this->assertSame('pagado', $this->en(fn () => DocumentoCompra::where('folio', 501)->value('estado_pago')));
    }

    public function test_simular_no_guarda_y_los_documentos_quedan_aislados_por_empresa(): void
    {
        $ruta = $this->planilla($this->filasDemo());
        $r = $this->en(fn () => app(ImportadorPlanillaPagos::class)->importar($ruta, simular: true));
        $this->assertSame(8, $r['documentos_nuevos']);
        $this->assertSame(0, $this->en(fn () => DocumentoCompra::count()));

        $this->en(fn () => app(ImportadorPlanillaPagos::class)->importar($ruta));
        $otra = $this->empresa();
        app(Tenancy::class)->como($otra, fn () => $this->assertSame(0, DocumentoCompra::count()));
    }

    public function test_planilla_sin_encabezados_reconocibles_se_rechaza(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'mala').'.xlsx';
        file_put_contents($ruta, 'no es zip');
        $this->en(function () use ($ruta) {
            $this->expectException(\RuntimeException::class);
            app(ImportadorPlanillaPagos::class)->importar($ruta);
        });
    }

    public function test_comando_artisan_importa_en_la_empresa_indicada(): void
    {
        $ruta = $this->planilla($this->filasDemo());
        $this->assertSame(1, Artisan::call('documentos:importar-planilla', ['archivo' => $ruta]));
        $this->assertSame(0, Artisan::call('documentos:importar-planilla', ['archivo' => $ruta, '--empresa' => '76.086.428-5', '--centro' => 'srv-gen']));
        $this->assertSame(8, $this->en(fn () => DocumentoCompra::count()));
        app(Tenancy::class)->limpiar();
    }

    public function test_pantalla_carga_filtros_exportacion_y_permisos(): void
    {
        $this->entrar($this->contador)->post('/documentos/registro-de-compras/importar', [
            'archivo' => new UploadedFile($this->planilla($this->filasDemo()), 'Pago Proveedores.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertSessionHasNoErrors()->assertSessionHas('exito')->assertSessionHas('aviso');

        $this->entrar($this->contador)->get('/documentos/registro-de-compras')->assertOk()
            ->assertInertia(fn ($p) => $p->component('Documentos/RegistroCompras')
                ->where('documentos.total', 8)
                // Adeudado: en nómina 119.000 + por revisar 80.000 + pendiente 30.000
                ->where('resumen.adeudado', 229000)
                ->where('resumen.pagado', 50000 - 20000 + 7800 + 45000)
                ->where('resumen.por_revisar', 1));

        $this->entrar($this->contador)->get('/documentos/registro-de-compras?estado=en_nomina')
            ->assertInertia(fn ($p) => $p->where('documentos.total', 1)->where('documentos.data.0.folio', 501));
        $this->entrar($this->contador)->get('/documentos/registro-de-compras?buscar=Limpieza')
            ->assertInertia(fn ($p) => $p->where('documentos.total', 1));
        $this->entrar($this->contador)->get('/documentos/registro-de-compras?buscar=9001')
            ->assertInertia(fn ($p) => $p->where('documentos.total', 1));

        $csv = $this->entrar($this->contador)->get('/documentos/registro-de-compras?exportar=1')->assertOk()->streamedContent();
        $this->assertStringContainsString('Nota de crédito', $csv);

        // Un archivo que no es .xlsx se rechaza.
        $this->entrar($this->contador)->post('/documentos/registro-de-compras/importar', ['archivo' => UploadedFile::fake()->create('pagos.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('archivo');

        // El aprobador de unidad ve el registro (para revisar lo que aprueba) pero no carga.
        $aprobador = $this->usuario($this->empresa, 'Aprobador de unidad');
        $this->entrar($aprobador)->get('/documentos/registro-de-compras')->assertOk();
        $this->entrar($aprobador)->post('/documentos/registro-de-compras/importar', [])->assertForbidden();
        // El tesorero lo ve pero no carga.
        $tesorero = $this->usuario($this->empresa, 'Tesorero');
        $this->entrar($tesorero)->get('/documentos/registro-de-compras')->assertOk();
        $this->entrar($tesorero)->post('/documentos/registro-de-compras/importar', [])->assertForbidden();
    }
}
