<?php

use App\Http\Controllers\Finanzas\AsientosController;
use App\Http\Controllers\Finanzas\BalancesController;
use App\Http\Controllers\Finanzas\CentrosCostoController;
use App\Http\Controllers\Finanzas\CierreController;
use App\Http\Controllers\Reportes\ReportesController;
use App\Http\Controllers\Configuracion\AuditoriaController;
use App\Http\Controllers\Configuracion\EmpresasController;
use App\Http\Controllers\Configuracion\LocalesController;
use App\Http\Controllers\Configuracion\ParametrosController;
use App\Http\Controllers\Configuracion\RolesController;
use App\Http\Controllers\Configuracion\OperacionController;
use App\Http\Controllers\Configuracion\TokensController;
use App\Http\Controllers\Configuracion\UsuariosController;
use App\Http\Controllers\EmpresaActivaController;
use App\Http\Controllers\InicioController;
use App\Http\Controllers\InvitacionController;
use App\Http\Controllers\PendienteController;
use App\Http\Controllers\PerfilController;
use App\Http\Controllers\Acreedores\HonorariosController;
use App\Http\Controllers\Acreedores\ImpuestosController;
use App\Http\Controllers\Acreedores\ObligacionesController;
use App\Http\Controllers\Configuracion\TercerosController;
use App\Http\Controllers\Documentos\BandejasController;
use App\Http\Controllers\Documentos\DocumentosController;
use App\Http\Controllers\Documentos\RegistroComprasController;
use App\Http\Controllers\Tesoreria\ConciliacionController;
use App\Http\Controllers\Tesoreria\TesoreriaController;
use Illuminate\Support\Facades\Route;

// Alta de usuarios: solo por invitación (no hay /register).
Route::middleware('guest')->group(function () {
    Route::get('/invitacion/{token}', [InvitacionController::class, 'mostrar'])->name('invitacion.mostrar');
    Route::post('/invitacion/{token}', [InvitacionController::class, 'aceptar'])->middleware('throttle:10,1')->name('invitacion.aceptar');
});

Route::middleware('auth')->group(function () {
    Route::get('/', InicioController::class)->name('inicio');
    Route::post('/empresa-activa', EmpresaActivaController::class)->name('empresa.cambiar');
    Route::get('/pendiente/{modulo}/{submodulo}', PendienteController::class)->name('pendiente');

    Route::get('/perfil/seguridad', [PerfilController::class, 'seguridad'])->name('perfil.seguridad');
    Route::post('/perfil/codigos', [PerfilController::class, 'mostrarCodigos'])->middleware('password.confirm')->name('perfil.codigos');
    Route::post('/perfil/cerrar-otras-sesiones', [PerfilController::class, 'cerrarOtrasSesiones'])->name('perfil.cerrar-sesiones');

    Route::prefix('configuracion')->name('configuracion.')->group(function () {
        // Negocio (empresas)
        Route::get('empresas', [EmpresasController::class, 'index'])->middleware('permiso:configuracion.negocio.ver')->name('empresas.index');
        Route::get('empresas/crear', [EmpresasController::class, 'create'])->middleware('permiso:configuracion.negocio.crear')->name('empresas.create');
        Route::post('empresas', [EmpresasController::class, 'store'])->middleware('permiso:configuracion.negocio.crear')->name('empresas.store');
        Route::get('empresas/{empresa}/editar', [EmpresasController::class, 'edit'])->middleware('permiso:configuracion.negocio.editar')->name('empresas.edit');
        Route::put('empresas/{empresa}', [EmpresasController::class, 'update'])->middleware('permiso:configuracion.negocio.editar')->name('empresas.update');
        Route::delete('empresas/{empresa}', [EmpresasController::class, 'destroy'])->middleware('permiso:configuracion.negocio.eliminar')->name('empresas.destroy');

        // Locales
        Route::get('locales', [LocalesController::class, 'index'])->middleware('permiso:configuracion.local.ver')->name('locales.index');
        Route::post('locales', [LocalesController::class, 'store'])->middleware('permiso:configuracion.local.crear')->name('locales.store');
        Route::put('locales/{local}', [LocalesController::class, 'update'])->middleware('permiso:configuracion.local.editar')->name('locales.update');
        Route::delete('locales/{local}', [LocalesController::class, 'destroy'])->middleware('permiso:configuracion.local.eliminar')->name('locales.destroy');
        Route::post('locales/{id}/restaurar', [LocalesController::class, 'restore'])->middleware('permiso:configuracion.local.eliminar')->name('locales.restore');

        // Usuarios
        Route::get('usuarios', [UsuariosController::class, 'index'])->middleware('permiso:configuracion.usuarios.ver')->name('usuarios.index');
        Route::post('usuarios/invitar', [UsuariosController::class, 'invitar'])->middleware('permiso:configuracion.usuarios.crear')->name('usuarios.invitar');
        Route::put('usuarios/{membresia}', [UsuariosController::class, 'update'])->middleware('permiso:configuracion.usuarios.editar')->name('usuarios.update');
        Route::post('usuarios/{membresia}/cerrar-sesiones', [UsuariosController::class, 'cerrarSesiones'])->middleware('permiso:configuracion.usuarios.editar')->name('usuarios.cerrar-sesiones');
        Route::delete('invitaciones/{invitacion}', [UsuariosController::class, 'revocarInvitacion'])->middleware('permiso:configuracion.usuarios.crear')->name('invitaciones.revocar');
        // Marca SuperAdmin: otorgar pasa por cuatro ojos; revocar rige al tiro (el controlador exige SuperAdmin).
        Route::post('usuarios/{membresia}/superadmin', [UsuariosController::class, 'solicitarSuperadmin'])->middleware('permiso:configuracion.usuarios.editar')->name('usuarios.superadmin.solicitar');
        Route::delete('usuarios/{membresia}/superadmin', [UsuariosController::class, 'revocarSuperadmin'])->middleware('permiso:configuracion.usuarios.editar')->name('usuarios.superadmin.revocar');

        // Perfiles / roles (RBAC)
        Route::get('roles', [RolesController::class, 'index'])->middleware('permiso:configuracion.perfiles.ver')->name('roles.index');
        Route::get('roles/crear', [RolesController::class, 'create'])->middleware('permiso:configuracion.perfiles.crear')->name('roles.create');
        Route::post('roles', [RolesController::class, 'store'])->middleware('permiso:configuracion.perfiles.crear')->name('roles.store');
        Route::get('roles/{rol}/editar', [RolesController::class, 'edit'])->middleware('permiso:configuracion.perfiles.editar')->name('roles.edit');
        Route::put('roles/{rol}', [RolesController::class, 'update'])->middleware('permiso:configuracion.perfiles.editar')->name('roles.update');
        Route::delete('roles/{rol}', [RolesController::class, 'destroy'])->middleware('permiso:configuracion.perfiles.eliminar')->name('roles.destroy');
        // Solicitudes de privilegio (cuatro ojos): el servicio valida quién puede resolver cada una.
        Route::post('privilegios/{solicitud}/aprobar', [RolesController::class, 'aprobar'])->middleware('permiso:configuracion.perfiles.ver')->name('privilegios.aprobar');
        Route::post('privilegios/{solicitud}/rechazar', [RolesController::class, 'rechazar'])->middleware('permiso:configuracion.perfiles.ver')->name('privilegios.rechazar');
        Route::post('privilegios/{solicitud}/anular', [RolesController::class, 'anular'])->middleware('permiso:configuracion.perfiles.ver')->name('privilegios.anular');

        // Operación y continuidad: alertas, respaldos y retención
        Route::get('operacion', [OperacionController::class, 'index'])->middleware('permiso:configuracion.operacion.ver')->name('operacion.index');
        Route::post('operacion/alertas/{alerta}/atender', [OperacionController::class, 'atender'])->middleware('permiso:configuracion.operacion.editar')->name('operacion.atender');

        // Parámetros del sistema (mantenedores)
        Route::get('parametros', [ParametrosController::class, 'index'])->middleware('permiso:configuracion.parametros.ver')->name('parametros.index');
        Route::get('parametros/exportar', [ParametrosController::class, 'exportar'])->middleware('permiso:configuracion.parametros.exportar')->name('parametros.exportar');
        Route::post('parametros/importar', [ParametrosController::class, 'importar'])->middleware('permiso:configuracion.parametros.proponer')->name('parametros.importar');
        Route::post('parametros/proponer', [ParametrosController::class, 'proponer'])->middleware('permiso:configuracion.parametros.proponer')->name('parametros.proponer');
        Route::post('parametros/cambios/{cambio}/aprobar', [ParametrosController::class, 'aprobar'])->middleware('permiso:configuracion.parametros.aprobar')->name('parametros.aprobar');
        Route::post('parametros/cambios/{cambio}/rechazar', [ParametrosController::class, 'rechazar'])->middleware('permiso:configuracion.parametros.aprobar')->name('parametros.rechazar');
        Route::post('parametros/cambios/{cambio}/revertir', [ParametrosController::class, 'revertir'])->middleware('permiso:configuracion.parametros.proponer')->name('parametros.revertir');
        Route::get('parametros/{mantenedor}', [ParametrosController::class, 'show'])->middleware('permiso:configuracion.parametros.ver')->name('parametros.show');

        // Tracking de actividades (trazabilidad)
        Route::get('auditoria', [AuditoriaController::class, 'index'])->middleware('permiso:configuracion.tracking-de-actividades.ver')->name('auditoria.index');

        // Tokens de API
        Route::get('tokens', [TokensController::class, 'index'])->middleware('permiso:configuracion.tokens-api.ver')->name('tokens.index');
        Route::post('tokens', [TokensController::class, 'store'])->middleware('permiso:configuracion.tokens-api.crear')->name('tokens.store');
        Route::delete('tokens/{token}', [TokensController::class, 'destroy'])->middleware('permiso:configuracion.tokens-api.eliminar')->name('tokens.destroy');

        // Proveedores y acreedores (terceros)
        Route::get('terceros', [TercerosController::class, 'index'])->middleware('permiso:configuracion.proveedores.ver')->name('terceros.index');
        Route::post('terceros', [TercerosController::class, 'store'])->middleware('permiso:configuracion.proveedores.crear')->name('terceros.store');
        Route::put('terceros/{tercero}', [TercerosController::class, 'update'])->middleware('permiso:configuracion.proveedores.editar')->name('terceros.update');
        Route::delete('terceros/{tercero}', [TercerosController::class, 'destroy'])->middleware('permiso:configuracion.proveedores.eliminar')->name('terceros.destroy');
    });

    // Búsquedas para formularios
    Route::get('buscar/terceros', [TercerosController::class, 'buscar'])->middleware('permiso:configuracion.proveedores.ver')->name('buscar.terceros');

    // Documentos: registro de compras (planilla de pagos; luego RCV y XML del SII)
    Route::prefix('documentos')->name('documentos.')->group(function () {
        Route::get('registro-de-compras', [RegistroComprasController::class, 'index'])->middleware('permiso:documentos.registro-de-compras.ver')->name('registro');
        Route::post('registro-de-compras/importar', [RegistroComprasController::class, 'importar'])->middleware(['permiso:documentos.registro-de-compras.importar', 'throttle:10,1'])->name('registro.importar');
        Route::post('registro-de-compras/rcv', [DocumentosController::class, 'importarRcv'])->middleware(['permiso:documentos.registro-de-compras.importar', 'throttle:10,1'])->name('registro.rcv');
        Route::post('registro-de-compras/xml', [DocumentosController::class, 'importarXml'])->middleware(['permiso:documentos.registro-de-compras.importar', 'throttle:10,1'])->name('registro.xml');

        Route::get('compras/{documento}', [DocumentosController::class, 'show'])->middleware('permiso:documentos.registro-de-compras.ver')->name('show');
        Route::get('compras/{documento}/xml', [DocumentosController::class, 'xml'])->middleware('permiso:documentos.registro-de-compras.ver')->name('xml');
        Route::post('compras/{documento}/imputar', [DocumentosController::class, 'imputar'])->middleware('permiso:documentos.por-imputar.editar')->name('imputar');
        Route::post('compras/{documento}/aprobar', [DocumentosController::class, 'aprobar'])->middleware('permiso:documentos.por-imputar.aprobar')->name('aprobar');
        Route::post('compras/{documento}/rechazar', [DocumentosController::class, 'rechazar'])->middleware('permiso:documentos.por-imputar.aprobar')->name('rechazar');
        Route::post('compras/{documento}/anular', [DocumentosController::class, 'anular'])->middleware('permiso:documentos.por-imputar.eliminar')->name('anular');
        Route::post('compras/{documento}/responder', [DocumentosController::class, 'responder'])->middleware('permiso:documentos.reclamos-sii.editar')->name('responder');

        Route::get('por-imputar', [BandejasController::class, 'porImputar'])->middleware('permiso:documentos.por-imputar.ver')->name('por-imputar');
        Route::post('por-imputar/masivo', [BandejasController::class, 'masivo'])->middleware('permiso:documentos.por-imputar.editar')->name('por-imputar.masivo');
        Route::get('reclamos', [BandejasController::class, 'reclamos'])->middleware('permiso:documentos.reclamos-sii.ver')->name('reclamos');
        Route::get('libro-de-compras', [BandejasController::class, 'libro'])->middleware('permiso:documentos.libro-de-compras.ver')->name('libro');
    });

    // Acreedores: préstamos y leasing, boletas de honorarios, impuestos y cotizaciones
    Route::prefix('acreedores')->name('acreedores.')->group(function () {
        Route::get('obligaciones', [ObligacionesController::class, 'index'])->middleware('permiso:acreedores.obligaciones.ver')->name('obligaciones');
        Route::post('obligaciones/simular', [ObligacionesController::class, 'simular'])->middleware('permiso:acreedores.obligaciones.crear')->name('obligaciones.simular');
        Route::post('obligaciones', [ObligacionesController::class, 'store'])->middleware('permiso:acreedores.obligaciones.crear')->name('obligaciones.store');
        Route::get('obligaciones/{obligacion}', [ObligacionesController::class, 'show'])->middleware('permiso:acreedores.obligaciones.ver')->name('obligaciones.show');
        Route::post('obligaciones/{obligacion}/aprobar', [ObligacionesController::class, 'aprobar'])->middleware('permiso:acreedores.obligaciones.aprobar')->name('obligaciones.aprobar');
        Route::post('obligaciones/{obligacion}/anular', [ObligacionesController::class, 'anular'])->middleware('permiso:acreedores.obligaciones.eliminar')->name('obligaciones.anular');
        Route::post('cuotas/{cuota}/pagar', [ObligacionesController::class, 'pagarCuota'])->middleware('permiso:acreedores.obligaciones.editar')->name('cuotas.pagar');
        Route::post('cuotas/{cuota}/reversar', [ObligacionesController::class, 'reversarCuota'])->middleware('permiso:acreedores.obligaciones.eliminar')->name('cuotas.reversar');

        Route::get('honorarios', [HonorariosController::class, 'index'])->middleware('permiso:acreedores.honorarios.ver')->name('honorarios');
        Route::post('honorarios', [HonorariosController::class, 'store'])->middleware('permiso:acreedores.honorarios.crear')->name('honorarios.store');
        Route::post('honorarios/importar', [HonorariosController::class, 'importar'])->middleware(['permiso:acreedores.honorarios.crear', 'throttle:10,1'])->name('honorarios.importar');
        Route::post('honorarios/{boleta}/aprobar', [HonorariosController::class, 'aprobar'])->middleware('permiso:acreedores.honorarios.aprobar')->name('honorarios.aprobar');
        Route::post('honorarios/{boleta}/anular', [HonorariosController::class, 'anular'])->middleware('permiso:acreedores.honorarios.eliminar')->name('honorarios.anular');

        Route::get('impuestos', [ImpuestosController::class, 'index'])->middleware('permiso:acreedores.impuestos.ver')->name('impuestos');
        Route::post('impuestos', [ImpuestosController::class, 'store'])->middleware('permiso:acreedores.impuestos.crear')->name('impuestos.store');
        Route::post('impuestos/f29', [ImpuestosController::class, 'f29'])->middleware('permiso:acreedores.impuestos.crear')->name('impuestos.f29');
        Route::post('impuestos/{obligacion}/pagar', [ImpuestosController::class, 'pagar'])->middleware('permiso:acreedores.impuestos.editar')->name('impuestos.pagar');
        Route::delete('impuestos/{obligacion}', [ImpuestosController::class, 'destroy'])->middleware('permiso:acreedores.impuestos.eliminar')->name('impuestos.destroy');
    });

    // Tesorería: cuentas bancarias, vencimientos, nóminas de pago y conciliación
    Route::prefix('tesoreria')->name('tesoreria.')->group(function () {
        Route::get('cuentas-bancarias', [TesoreriaController::class, 'cuentas'])->middleware('permiso:tesoreria.cuentas-bancarias.ver')->name('cuentas');
        Route::post('cuentas-bancarias', [TesoreriaController::class, 'guardarCuenta'])->middleware('permiso:tesoreria.cuentas-bancarias.crear')->name('cuentas.store');
        Route::put('cuentas-bancarias/{cuenta}', [TesoreriaController::class, 'guardarCuenta'])->middleware('permiso:tesoreria.cuentas-bancarias.editar')->name('cuentas.update');

        Route::get('vencimientos', [TesoreriaController::class, 'vencimientos'])->middleware('permiso:tesoreria.vencimientos.ver')->name('vencimientos');
        Route::post('pagos-historicos', [TesoreriaController::class, 'historicos'])->middleware('permiso:tesoreria.nominas-de-pago.crear')->name('historicos');

        Route::get('nominas', [TesoreriaController::class, 'nominas'])->middleware('permiso:tesoreria.nominas-de-pago.ver')->name('nominas');
        Route::post('nominas', [TesoreriaController::class, 'crearNomina'])->middleware('permiso:tesoreria.nominas-de-pago.crear')->name('nominas.store');
        Route::get('nominas/{nomina}', [TesoreriaController::class, 'nomina'])->middleware('permiso:tesoreria.nominas-de-pago.ver')->name('nominas.show');
        Route::post('nominas/{nomina}/aprobar', [TesoreriaController::class, 'aprobarNomina'])->middleware('permiso:tesoreria.nominas-de-pago.aprobar')->name('nominas.aprobar');
        Route::post('nominas/{nomina}/pagar', [TesoreriaController::class, 'pagarNomina'])->middleware('permiso:tesoreria.nominas-de-pago.editar')->name('nominas.pagar');
        Route::post('nominas/{nomina}/anular', [TesoreriaController::class, 'anularNomina'])->middleware('permiso:tesoreria.nominas-de-pago.eliminar')->name('nominas.anular');
        Route::get('nominas/{nomina}/archivo', [TesoreriaController::class, 'archivoBanco'])->middleware('permiso:tesoreria.nominas-de-pago.exportar')->name('nominas.archivo');

        Route::get('conciliacion', [ConciliacionController::class, 'index'])->middleware('permiso:tesoreria.conciliacion-bancaria.ver')->name('conciliacion');
        Route::post('conciliacion/importar', [ConciliacionController::class, 'importar'])->middleware(['permiso:tesoreria.conciliacion-bancaria.crear', 'throttle:10,1'])->name('conciliacion.importar');
        Route::post('conciliacion/automatica', [ConciliacionController::class, 'automatica'])->middleware('permiso:tesoreria.conciliacion-bancaria.editar')->name('conciliacion.automatica');
        Route::post('movimientos/{movimiento}/conciliar', [ConciliacionController::class, 'conciliar'])->middleware('permiso:tesoreria.conciliacion-bancaria.editar')->name('movimientos.conciliar');
        Route::post('movimientos/{movimiento}/registrar', [ConciliacionController::class, 'registrar'])->middleware('permiso:tesoreria.conciliacion-bancaria.crear')->name('movimientos.registrar');
        Route::post('movimientos/{movimiento}/ignorar', [ConciliacionController::class, 'ignorar'])->middleware('permiso:tesoreria.conciliacion-bancaria.editar')->name('movimientos.ignorar');
        Route::post('movimientos/{movimiento}/deshacer', [ConciliacionController::class, 'deshacer'])->middleware('permiso:tesoreria.conciliacion-bancaria.eliminar')->name('movimientos.deshacer');
    });

    // Contabilidad: unidades de negocio, centros de costo, plan de cuentas, asientos y balances
    Route::prefix('finanzas')->name('finanzas.')->group(function () {
        Route::get('centros-de-costo', [CentrosCostoController::class, 'index'])->middleware('permiso:finanzas.centro-de-costos.ver')->name('centros');
        Route::post('unidades-de-negocio', [CentrosCostoController::class, 'storeUnidad'])->middleware('permiso:finanzas.centro-de-costos.crear')->name('unidades.store');
        Route::put('unidades-de-negocio/{unidad}', [CentrosCostoController::class, 'updateUnidad'])->middleware('permiso:finanzas.centro-de-costos.editar')->name('unidades.update');
        Route::post('centros-de-costo', [CentrosCostoController::class, 'store'])->middleware('permiso:finanzas.centro-de-costos.crear')->name('centros.store');
        Route::put('centros-de-costo/{centro}', [CentrosCostoController::class, 'update'])->middleware('permiso:finanzas.centro-de-costos.editar')->name('centros.update');

        Route::get('asientos', [AsientosController::class, 'index'])->middleware('permiso:finanzas.asientos-contables.ver')->name('asientos.index');
        Route::get('asientos/crear', [AsientosController::class, 'create'])->middleware('permiso:finanzas.asientos-contables.crear')->name('asientos.create');
        Route::post('asientos', [AsientosController::class, 'store'])->middleware('permiso:finanzas.asientos-contables.crear')->name('asientos.store');
        Route::get('asientos/{asiento}', [AsientosController::class, 'show'])->middleware('permiso:finanzas.asientos-contables.ver')->name('asientos.show');
        Route::post('asientos/{asiento}/revertir', [AsientosController::class, 'revertir'])->middleware('permiso:finanzas.asientos-contables.eliminar')->name('asientos.revertir');
        Route::get('plan-de-cuentas', [AsientosController::class, 'plan'])->middleware('permiso:finanzas.plan-de-cuentas.ver')->name('plan');
        Route::post('plan-de-cuentas', [AsientosController::class, 'guardarCuenta'])->middleware('permiso:finanzas.plan-de-cuentas.crear')->name('plan.store');
        Route::put('plan-de-cuentas/{cuenta}', [AsientosController::class, 'guardarCuenta'])->middleware('permiso:finanzas.plan-de-cuentas.editar')->name('plan.update');

        Route::get('balances', [BalancesController::class, 'index'])->middleware('permiso:finanzas.balances-y-reportes.ver')->name('balances');
        Route::get('cierre-mensual', [CierreController::class, 'index'])->middleware('permiso:finanzas.cierre-mensual.ver')->name('cierre');
        Route::post('cierre-mensual/centralizar', [CierreController::class, 'centralizar'])->middleware('permiso:finanzas.cierre-mensual.editar')->name('cierre.centralizar');
        Route::post('cierre-mensual/saldo-inicial', [CierreController::class, 'saldoInicial'])->middleware('permiso:finanzas.cierre-mensual.editar')->name('cierre.saldo-inicial');
        Route::post('cierre-mensual/cerrar', [CierreController::class, 'cerrar'])->middleware('permiso:finanzas.cierre-mensual.aprobar')->name('cierre.cerrar');
        Route::post('cierre-mensual/reabrir', [CierreController::class, 'reabrir'])->middleware('permiso:finanzas.cierre-mensual.aprobar')->name('cierre.reabrir');
    });

    // Reportes de gestión
    Route::prefix('reportes')->name('reportes.')->group(function () {
        Route::get('resultado-por-unidad', [ReportesController::class, 'resultado'])->middleware('permiso:reportes.resultado-por-unidad.ver')->name('resultado');
        Route::get('presupuesto', [ReportesController::class, 'presupuesto'])->middleware('permiso:reportes.presupuesto.ver')->name('presupuesto');
        Route::post('presupuesto', [ReportesController::class, 'guardarPresupuesto'])->middleware('permiso:reportes.presupuesto.editar')->name('presupuesto.store');
        Route::delete('presupuesto/{presupuesto}', [ReportesController::class, 'eliminarPresupuesto'])->middleware('permiso:reportes.presupuesto.eliminar')->name('presupuesto.destroy');
        Route::get('antiguedad-de-deuda', [ReportesController::class, 'antiguedad'])->middleware('permiso:reportes.antiguedad-de-deuda.ver')->name('antiguedad');
        Route::get('cuadratura-rcv', [ReportesController::class, 'cuadratura'])->middleware('permiso:reportes.cuadratura-rcv.ver')->name('cuadratura');
    });
});
