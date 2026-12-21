<?php

namespace Database\Seeders;

use App\Modules\Core\Models\Perfil;
use App\Modules\Core\Models\Permiso;
use App\Modules\Core\Models\Rol;
use Illuminate\Database\Seeder;

/** Roles iniciales por perfil (editables luego en Configuración → Perfiles). */
class RolesSeeder extends Seeder
{
    public function run(): void
    {
        $roles = [
            ['Administrador del sistema', 'superadmin', ['*'], []],
            ['Gerente', 'gerencia', ['*.ver', '*.exportar', '*.aprobar'], ['configuracion.parametros.proponer']],
            ['Contador', 'finanzas', ['documentos.*', 'acreedores.*', 'finanzas.*', 'reportes.*', 'configuracion.proveedores.*'], ['configuracion.parametros.ver', 'configuracion.parametros.proponer', 'tesoreria.vencimientos.ver']],
            ['Tesorero', 'tesoreria', ['tesoreria.*', 'reportes.antiguedad-de-deuda.*'], ['documentos.por-imputar.ver', 'documentos.registro-de-compras.ver', 'documentos.registro-de-compras.exportar', 'acreedores.obligaciones.ver', 'acreedores.obligaciones.editar', 'acreedores.honorarios.ver', 'acreedores.impuestos.ver', 'acreedores.impuestos.editar', 'configuracion.proveedores.ver', 'finanzas.asientos-contables.ver']],
            ['Aprobador de unidad', 'aprobador', ['documentos.por-imputar.ver', 'documentos.registro-de-compras.ver', 'documentos.por-imputar.aprobar', 'acreedores.*.ver', 'acreedores.*.aprobar', 'reportes.resultado-por-unidad.ver', 'reportes.presupuesto.ver'], []],
            ['Auditor', 'auditor', ['*.ver', '*.exportar'], []],
        ];

        $todos = Permiso::pluck('clave');
        $restringidos = config('erp.permisos_restringidos');

        foreach ($roles as [$nombre, $perfil, $patrones, $extra]) {
            $rol = Rol::updateOrCreate(['nombre' => $nombre], ['perfil_id' => Perfil::where('clave', $perfil)->value('id'), 'activo' => true]);
            if ($rol->wasRecentlyCreated) {
                $claves = $todos->filter(fn ($c) => ! in_array($c, $restringidos, true) && $this->coincide($c, $patrones))
                    ->merge($extra)->unique();
                $rol->permisos()->sync(Permiso::whereIn('clave', $claves)->pluck('id'));
            }
        }
    }

    /** Patrones fnmatch; los que empiezan con "!" excluyen (p. ej. quien imputa no aprueba). */
    private function coincide(string $clave, array $patrones): bool
    {
        $si = false;
        foreach ($patrones as $p) {
            if (str_starts_with($p, '!')) {
                if (fnmatch(substr($p, 1), $clave)) {
                    return false;
                }
            } elseif (fnmatch($p, $clave)) {
                $si = true;
            }
        }

        return $si;
    }
}
