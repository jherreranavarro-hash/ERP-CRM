<?php

/*
|--------------------------------------------------------------------------
| Catálogo de módulos del ERP financiero
|--------------------------------------------------------------------------
|
| Fuente única para el menú lateral, la matriz de permisos (RBAC) y el
| estado de avance. Cada submódulo genera permisos "modulo.submodulo.accion".
| 'ruta' es el nombre de ruta cuando el submódulo ya está construido; si es
| null, el menú lleva a una pantalla que indica en qué fase se entrega.
| Fases: 1 base y maestros, 2 documentos e imputación, 3 acreedores,
| 4 tesorería, 5 cierre y reportes.
|
*/

$crud = ['ver', 'crear', 'editar', 'eliminar', 'exportar'];

return [

    'acciones' => [
        'ver' => 'Ver',
        'crear' => 'Crear',
        'editar' => 'Editar',
        'eliminar' => 'Eliminar',
        'exportar' => 'Exportar',
        'aprobar' => 'Aprobar',
        'emitir' => 'Emitir',
        'anular' => 'Anular',
        'proponer' => 'Proponer',
        'importar' => 'Importar',
    ],

    // Permisos que ni SuperAdmin tiene de forma implícita: deben asignarse
    // explícitamente a un rol y cada uso queda en la trazabilidad.
    'permisos_restringidos' => [],

    'modulos' => [

        'documentos' => [
            'nombre' => 'Documentos',
            'icono' => 'documento',
            'submodulos' => [
                'registro-de-compras' => ['nombre' => 'Registro de compras', 'acciones' => ['ver', 'importar', 'exportar'], 'fase' => 2, 'ruta' => 'documentos.registro'],
                'por-imputar' => ['nombre' => 'Bandeja por imputar', 'acciones' => [...$crud, 'aprobar'], 'fase' => 2, 'ruta' => 'documentos.por-imputar'],
                'reclamos-sii' => ['nombre' => 'Aceptar o reclamar', 'acciones' => ['ver', 'editar'], 'fase' => 2, 'ruta' => 'documentos.reclamos'],
                'libro-de-compras' => ['nombre' => 'Libro de Compras', 'acciones' => ['ver', 'exportar'], 'fase' => 2, 'ruta' => 'documentos.libro'],
            ],
        ],

        'acreedores' => [
            'nombre' => 'Acreedores',
            'icono' => 'compras',
            'submodulos' => [
                'obligaciones' => ['nombre' => 'Préstamos y leasing', 'acciones' => [...$crud, 'aprobar'], 'fase' => 3, 'ruta' => 'acreedores.obligaciones'],
                'honorarios' => ['nombre' => 'Boletas de honorarios', 'acciones' => [...$crud, 'aprobar'], 'fase' => 3, 'ruta' => 'acreedores.honorarios'],
                'impuestos' => ['nombre' => 'Impuestos y cotizaciones', 'acciones' => $crud, 'fase' => 3, 'ruta' => 'acreedores.impuestos'],
            ],
        ],

        'tesoreria' => [
            'nombre' => 'Tesorería',
            'icono' => 'caja',
            'submodulos' => [
                'vencimientos' => ['nombre' => 'Vencimientos', 'acciones' => ['ver', 'exportar'], 'fase' => 4, 'ruta' => 'tesoreria.vencimientos'],
                'nominas-de-pago' => ['nombre' => 'Nóminas de pago', 'acciones' => [...$crud, 'aprobar'], 'fase' => 4, 'ruta' => 'tesoreria.nominas'],
                'cuentas-bancarias' => ['nombre' => 'Cuentas bancarias', 'acciones' => $crud, 'fase' => 4, 'ruta' => 'tesoreria.cuentas'],
                'conciliacion-bancaria' => ['nombre' => 'Conciliación bancaria', 'acciones' => $crud, 'fase' => 4, 'ruta' => 'tesoreria.conciliacion'],
            ],
        ],

        'finanzas' => [
            'nombre' => 'Contabilidad',
            'icono' => 'finanzas',
            'submodulos' => [
                'centro-de-costos' => ['nombre' => 'Unidades y centros de costo', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'finanzas.centros'],
                'plan-de-cuentas' => ['nombre' => 'Plan de cuentas', 'acciones' => ['ver', 'crear', 'editar', 'exportar'], 'fase' => 1, 'ruta' => 'finanzas.plan'],
                'asientos-contables' => ['nombre' => 'Asientos contables', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'finanzas.asientos.index'],
                'balances-y-reportes' => ['nombre' => 'Balances', 'acciones' => ['ver', 'exportar'], 'fase' => 1, 'ruta' => 'finanzas.balances'],
                'cierre-mensual' => ['nombre' => 'Cierre mensual', 'acciones' => ['ver', 'editar', 'aprobar'], 'fase' => 5, 'ruta' => 'finanzas.cierre'],
            ],
        ],

        'reportes' => [
            'nombre' => 'Reportes',
            'icono' => 'panel',
            'submodulos' => [
                'resultado-por-unidad' => ['nombre' => 'Resultado por unidad', 'acciones' => ['ver', 'exportar'], 'fase' => 5, 'ruta' => 'reportes.resultado'],
                'presupuesto' => ['nombre' => 'Presupuesto vs. real', 'acciones' => [...$crud], 'fase' => 5, 'ruta' => 'reportes.presupuesto'],
                'antiguedad-de-deuda' => ['nombre' => 'Antigüedad de deuda', 'acciones' => ['ver', 'exportar'], 'fase' => 5, 'ruta' => 'reportes.antiguedad'],
                'cuadratura-rcv' => ['nombre' => 'Cuadratura con el RCV', 'acciones' => ['ver', 'exportar'], 'fase' => 5, 'ruta' => 'reportes.cuadratura'],
            ],
        ],

        'configuracion' => [
            'nombre' => 'Configuración',
            'icono' => 'configuracion',
            'submodulos' => [
                'negocio' => ['nombre' => 'Empresas', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'configuracion.empresas.index'],
                'local' => ['nombre' => 'Oficinas', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'configuracion.locales.index'],
                'proveedores' => ['nombre' => 'Proveedores y acreedores', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'configuracion.terceros.index'],
                'usuarios' => ['nombre' => 'Usuarios', 'acciones' => $crud, 'fase' => 1, 'ruta' => 'configuracion.usuarios.index'],
                'perfiles' => ['nombre' => 'Perfiles', 'acciones' => [...$crud, 'aprobar'], 'fase' => 1, 'ruta' => 'configuracion.roles.index'],
                'tracking-de-actividades' => ['nombre' => 'Tracking de Actividades', 'acciones' => ['ver', 'exportar'], 'fase' => 1, 'ruta' => 'configuracion.auditoria.index'],
            ],
        ],
    ],

    // Entradas del menú de Configuración que no son submódulos de negocio, sino
    // mantenedores de la plataforma.
    'extras' => [
        'configuracion' => [
            'parametros' => ['nombre' => 'Parámetros del Sistema', 'acciones' => ['ver', 'proponer', 'aprobar', 'exportar'], 'fase' => 1, 'ruta' => 'configuracion.parametros.index'],
            'tokens-api' => ['nombre' => 'Tokens de API', 'acciones' => ['ver', 'crear', 'eliminar'], 'fase' => 1, 'ruta' => 'configuracion.tokens.index'],
            'operacion' => ['nombre' => 'Operación y continuidad', 'acciones' => ['ver', 'editar'], 'fase' => 1, 'ruta' => 'configuracion.operacion.index'],
        ],
    ],
];
