<?php

namespace App\Http\Controllers\Configuracion;

use App\Http\Controllers\Controller;
use App\Modules\Core\Tenancy\Tenancy;
use App\Modules\Finanzas\Models\CentroCosto;
use App\Modules\Finanzas\Models\CuentaContable;
use App\Modules\Finanzas\Models\Tercero;
use App\Rules\RutValido;
use App\Support\Exportacion\Csv;
use App\Support\Rut;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Configuración → Proveedores y acreedores. RUT único por empresa, validado con
 * módulo 11. La cuenta y el centro por defecto se sugieren al imputar sus documentos.
 */
class TercerosController extends Controller
{
    public function index(Request $request)
    {
        $q = Tercero::query()->with(['cuentaGasto:id,codigo,nombre', 'centroCosto:id,codigo,nombre'])->orderBy('razon_social')
            ->when($request->input('tipo'), fn ($q, $t) => $q->where('tipo', $t));
        if ($b = $request->string('buscar')->trim()->value()) {
            $rut = Rut::normalizar($b);
            $q->where(fn ($q) => $q->where('razon_social', 'ilike', "%{$b}%")->when($rut && preg_match('/\d/', $rut), fn ($q) => $q->orWhere('rut', 'ilike', "%{$rut}%")));
        }

        if ($request->boolean('exportar')) {
            abort_unless($request->user()->tienePermiso('configuracion.proveedores.exportar'), 403);

            return Csv::descargar('proveedores-y-acreedores', ['RUT', 'Razón social', 'Tipo', 'Giro', 'Dirección', 'Comuna', 'Correo', 'Teléfono', 'Contacto', 'Plazo de pago', 'Cuenta por defecto', 'Centro por defecto', 'Activo'],
                $q->get()->map(fn (Tercero $t) => [$t->rut, $t->razon_social, Tercero::TIPOS[$t->tipo], $t->giro, $t->direccion, $t->comuna, $t->email, $t->telefono, $t->contacto, $t->plazo_pago_dias, $t->cuentaGasto?->codigo, $t->centroCosto?->codigo, $t->activo]));
        }

        return Inertia::render('Configuracion/Terceros/Index', [
            'terceros' => $q->paginate(25)->withQueryString()->through(fn (Tercero $t) => $t->only(['id', 'rut', 'razon_social', 'tipo', 'giro', 'direccion', 'comuna', 'email', 'telefono', 'contacto', 'plazo_pago_dias', 'cuenta_gasto_id', 'centro_costo_id', 'activo']) + [
                'cuenta' => $t->cuentaGasto ? "{$t->cuentaGasto->codigo} {$t->cuentaGasto->nombre}" : null,
                'centro' => $t->centroCosto ? "{$t->centroCosto->codigo} {$t->centroCosto->nombre}" : null,
            ]),
            'filtros' => $request->only('buscar', 'tipo'),
            'tipos' => Tercero::TIPOS,
            'cuentas' => CuentaContable::where('activa', true)->where('tipo', 'gasto')->orderBy('codigo')->get(['id', 'codigo', 'nombre']),
            'centros' => CentroCosto::with('unidad:id,nombre')->where('activo', true)->orderBy('codigo')->get(['id', 'codigo', 'nombre', 'unidad_negocio_id'])
                ->map(fn ($c) => ['id' => $c->id, 'codigo' => $c->codigo, 'nombre' => $c->nombre, 'unidad' => $c->unidad?->nombre]),
        ]);
    }

    public function store(Request $request)
    {
        $t = Tercero::create($this->validar($request));

        return $request->wantsJson() ? response()->json(['id' => $t->id, 'razon_social' => $t->razon_social, 'rut' => $t->rut]) : back()->with('exito', 'Registro creado.');
    }

    public function update(Request $request, Tercero $tercero)
    {
        $tercero->update($this->validar($request, $tercero));

        return back()->with('exito', 'Registro actualizado.');
    }

    public function destroy(Tercero $tercero)
    {
        $tercero->delete();

        return back()->with('exito', 'Registro eliminado (eliminación lógica): sus documentos se conservan.');
    }

    /** Búsqueda para formularios de documentos y obligaciones. */
    public function buscar(Request $request)
    {
        $b = $request->string('q')->trim()->value();

        return Tercero::query()->where('activo', true)
            ->when($b, fn ($q) => $q->where(fn ($q) => $q->where('razon_social', 'ilike', "%{$b}%")->when(preg_match('/\d/', (string) Rut::normalizar($b)), fn ($q) => $q->orWhere('rut', 'ilike', '%'.Rut::normalizar($b).'%'))))
            ->orderBy('razon_social')->limit(15)->get(['id', 'rut', 'razon_social', 'tipo', 'plazo_pago_dias', 'cuenta_gasto_id', 'centro_costo_id']);
    }

    private function validar(Request $request, ?Tercero $tercero = null): array
    {
        $request->merge(['rut' => Rut::normalizar((string) $request->input('rut'))]);
        $empresa = app(Tenancy::class)->id();

        return $request->validate([
            'rut' => ['required', new RutValido, Rule::unique('terceros')->where('empresa_id', $empresa)->ignore($tercero?->id)],
            'razon_social' => ['required', 'string', 'max:150'],
            'tipo' => ['required', Rule::in(array_keys(Tercero::TIPOS))],
            'giro' => ['nullable', 'string', 'max:150'],
            'direccion' => ['nullable', 'string', 'max:150'],
            'comuna' => ['nullable', 'string', 'max:80'],
            'email' => ['nullable', 'email', 'max:120'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'contacto' => ['nullable', 'string', 'max:100'],
            'plazo_pago_dias' => ['required', 'integer', 'min:0', 'max:365'],
            'cuenta_gasto_id' => ['nullable', 'integer', Rule::exists('cuentas_contables', 'id')->where('empresa_id', $empresa)->where('tipo', 'gasto')],
            'centro_costo_id' => ['nullable', 'integer', Rule::exists('centros_costo', 'id')->where('empresa_id', $empresa)],
            'activo' => ['boolean'],
        ]);
    }
}
