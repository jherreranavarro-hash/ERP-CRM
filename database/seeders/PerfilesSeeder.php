<?php

namespace Database\Seeders;

use App\Modules\Core\Models\Perfil;
use Illuminate\Database\Seeder;

class PerfilesSeeder extends Seeder
{
    public const PERFILES = [
        'superadmin' => ['SuperAdmin', 'Administración total del sistema'],
        'gerencia' => ['Gerencia', 'Aprobaciones y reportes de todas las unidades'],
        'finanzas' => ['Finanzas', 'Contabilidad, imputaciones y libros tributarios'],
        'tesoreria' => ['Tesorería', 'Vencimientos, pagos y conciliación bancaria'],
        'aprobador' => ['Aprobador de unidad', 'Aprueba las imputaciones de su unidad de negocio'],
        'auditor' => ['Auditor', 'Solo lectura de trazabilidad y reportes'],
        'legal' => ['Legal', 'Retención de datos y cumplimiento'],
    ];

    public function run(): void
    {
        foreach (self::PERFILES as $clave => [$nombre, $desc]) {
            Perfil::updateOrCreate(['clave' => $clave], ['nombre' => $nombre, 'descripcion' => $desc]);
        }
    }
}
