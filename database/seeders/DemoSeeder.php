<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Core\Models\Empresa;
use App\Modules\Core\Models\Rol;
use App\Modules\Core\Models\UsuarioEmpresa;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Contabilidad;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Datos de demostración para desarrollo y la prueba con Docker: un administrador con
 * acceso a las cuatro sociedades, un contador de Phoenix Service, proveedores de
 * ejemplo (RUT ficticios, válidos en módulo 11) y un asiento de muestra.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $tenancy = app(Tenancy::class);
        $empresas = Empresa::whereIn('rut', array_column(EmpresasPhoenixSeeder::EMPRESAS, 0))->orderBy('rut')->get();

        $password = env('DEMO_PASSWORD') ?: Str::password(16);
        $admin = User::firstOrNew(['email' => 'admin@erp.test']);
        $nuevo = ! $admin->exists;
        $admin->fill(['name' => 'Administración ERP', 'activo' => true]);
        if ($nuevo) {
            $admin->password = $password;
            $admin->password_changed_at = now();
        }
        $admin->es_superadmin = true;
        $admin->save();

        $rolAdmin = Rol::where('nombre', 'Administrador del sistema')->first();
        foreach ($empresas as $e) {
            $tenancy->como($e, fn () => UsuarioEmpresa::updateOrCreate(['user_id' => $admin->id, 'empresa_id' => $e->id], ['rol_id' => $rolAdmin->id, 'activo' => true]));
        }

        $contador = User::firstOrNew(['email' => 'contador@erp.test']);
        if (! $contador->exists) {
            $contador->fill(['name' => 'Camila Contadora', 'activo' => true, 'password' => $password, 'password_changed_at' => now()])->save();
        }
        $service = $empresas->firstWhere('rut', '76325242-6');
        if ($service) {
            $tenancy->como($service, function () use ($contador, $service, $admin) {
                UsuarioEmpresa::updateOrCreate(['user_id' => $contador->id, 'empresa_id' => $service->id], ['rol_id' => Rol::where('nombre', 'Contador')->value('id'), 'activo' => true]);
                $this->proveedores();
                $this->asientoMuestra($admin);
            });
        }

        if ($nuevo && $this->command) {
            $this->command->warn("Usuarios demo: admin@erp.test y contador@erp.test · contraseña: {$password}");
        }
    }

    private function proveedores(): void
    {
        $gasto = fn (string $clave) => CuentaContable::where('clave', $clave)->value('id');
        $centro = CentroCosto::where('codigo', 'SRV-GEN')->value('id');
        foreach ([
            ['76111111-6', 'Arriendos Centro SpA', 'proveedor', 'arriendos', 30],
            ['76222222-1', 'Servicios Cloud Chile SpA', 'proveedor', 'tecnologia', 30],
            ['97004000-5', 'Banco de Ejemplo', 'acreedor', 'intereses', 0],
            ['12345678-5', 'Asesor Externo', 'honorarios', 'honorarios', 0],
        ] as [$rut, $razon, $tipo, $clave, $plazo]) {
            Tercero::firstOrCreate(['rut' => $rut], ['razon_social' => $razon, 'tipo' => $tipo, 'plazo_pago_dias' => $plazo, 'cuenta_gasto_id' => $gasto($clave), 'centro_costo_id' => $centro, 'activo' => true]);
        }
    }

    /** Un asiento de apertura para que balances y centros de costo muestren datos. */
    private function asientoMuestra(User $admin): void
    {
        $conta = app(Contabilidad::class);
        if (\App\Modules\Finanzas\Models\Asiento::exists()) {
            return;
        }
        $conta->registrar(now()->startOfMonth()->toDateString(), 'Asiento de apertura (demo)', [
            ['cuenta_id' => $conta->cuenta('banco')->id, 'debe' => 10000000],
            ['cuenta_id' => $conta->cuenta('capital')->id, 'haber' => 10000000],
        ], $admin);
    }
}
