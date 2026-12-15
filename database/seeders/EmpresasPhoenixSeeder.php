<?php

namespace Database\Seeders;

use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Models\Local;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\UnidadNegocio;
use Illuminate\Database\Seeder;

/**
 * Las cuatro sociedades del grupo, cada una con su RUT (ficha entregada por JP el
 * 15-dic-2026). Cada sociedad es una unidad de negocio con un centro de costo
 * general para empezar; los centros reales se crean en Contabilidad → Unidades y
 * centros de costo. Idempotente: no pisa lo que se haya editado después.
 */
class EmpresasPhoenixSeeder extends Seeder
{
    public const EMPRESAS = [
        ['76325242-6', 'PHOENIX COMPAÑÍA DE SERVICIOS GENERALES SPA', 'Phoenix Service', 'SRV', 'Servicio de apoyo a la industria financiera', 'Av. Libertador Bernardo O\'Higgins 969 Of 1101', 'Santiago'],
        ['77367573-2', 'PHOENIX SALES SPA', 'Phoenix Sales', 'SAL', 'Servicio de apoyo a la industria financiera', 'Av. Libertador Bernardo O\'Higgins 969 Of 1101', 'Santiago'],
        ['77691283-2', 'P&S SERVICIOS DE COBRANZA LIMITADA', 'P&S', 'PYS', 'Asesorías profesionales de cobranzas', 'Av. Libertador Bernardo O\'Higgins 969 Of 1101', 'Santiago'],
        ['78409439-1', 'PH SERVICIO SPA', 'Phigital', 'PHG', 'Asesorías tecnológicas', 'Providencia 1208 Of 706 7P', 'Providencia'],
    ];

    public const TELEFONO = '+56992919521';

    public const EMAIL = 'jeviran@phoenixservice.cl';

    public function run(): void
    {
        $tenancy = app(Tenancy::class);
        foreach (self::EMPRESAS as [$rut, $razon, $fantasia, $codigo, $giro, $direccion, $comuna]) {
            $empresa = Empresa::firstOrCreate(['rut' => $rut], [
                'razon_social' => $razon, 'nombre_fantasia' => $fantasia, 'giro' => $giro,
                'direccion' => $direccion, 'comuna' => $comuna, 'ciudad' => 'Santiago',
                'telefono' => self::TELEFONO, 'email' => self::EMAIL, 'activo' => true,
            ]);
            $tenancy->como($empresa, function () use ($fantasia, $codigo, $direccion, $comuna) {
                Local::firstOrCreate(['codigo' => 'CASA-MATRIZ'], ['nombre' => 'Casa matriz', 'direccion' => $direccion, 'comuna' => $comuna]);
                $unidad = UnidadNegocio::firstOrCreate(['codigo' => $codigo], ['nombre' => $fantasia, 'activa' => true]);
                CentroCosto::firstOrCreate(['codigo' => "{$codigo}-GEN"], ['unidad_negocio_id' => $unidad->id, 'nombre' => 'Administración general', 'activo' => true]);
                app(Contabilidad::class)->asegurarPlan();
            });
        }
    }
}
