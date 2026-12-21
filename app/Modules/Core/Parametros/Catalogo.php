<?php

namespace App\Modules\Core\Parametros;

/**
 * Definición en código (semilla versionada) de los 28 mantenedores de
 * configuración y sus parámetros: tipo, valor inicial, rango y piso fijo.
 *
 * Ningún valor de negocio o de seguridad se lee de constantes: se lee con
 * Parametros::valor('clave'), que resuelve local → empresa → global → inicial.
 *
 * Claves de cada parámetro:
 *  - etiqueta, tipo: entero | decimal | booleano | texto | lista | opcion | multiple | porcentaje | escalones
 *  - inicial: valor por defecto
 *  - min / max: rango permitido (el piso de seguridad se expresa aquí)
 *  - opciones: para opcion / multiple
 *  - obligatorias: opciones de un "multiple" que no se pueden quitar (piso)
 *  - siempre_true: booleano que no se puede apagar (en 'produccion' o 'siempre')
 *  - estricto: 'mayor' | 'menor'. Dirección más estricta; un valor de empresa o
 *    local no puede ser más laxo que el global.
 *  - alcances: dónde se puede fijar (global, empresa, local)
 *  - unidad, ayuda
 */
class Catalogo
{
    public const GRUPOS = [
        'seguridad' => 'Seguridad y acceso',
        'auditoria' => 'Auditoría, datos y privacidad',
        'integraciones' => 'Integraciones y API',
        'negocio' => 'Negocio y facturación',
        'operacion' => 'Operación y plataforma',
    ];

    private const PERFILES = ['superadmin', 'gerencia', 'finanzas', 'tesoreria', 'aprobador', 'auditor', 'legal'];

    private const G = ['global'];
    private const GE = ['global', 'empresa'];
    private const GEL = ['global', 'empresa', 'local'];

    /** @return array<string, array> */
    public static function mantenedores(): array
    {
        return [
            // ───────────────────────── Seguridad y acceso ─────────────────────────
            'login' => [
                'nombre' => 'Política de inicio de sesión',
                'grupo' => 'seguridad', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'Máx. 10 intentos por ventana; bloqueo y captcha no desactivables.',
                'parametros' => [
                    'login.intentos_maximos' => ['etiqueta' => 'Intentos fallidos por cuenta e IP', 'tipo' => 'entero', 'inicial' => 5, 'min' => 1, 'max' => 10, 'estricto' => 'menor', 'alcances' => self::GE],
                    'login.ventana_minutos' => ['etiqueta' => 'Ventana de conteo', 'tipo' => 'entero', 'inicial' => 1, 'min' => 1, 'max' => 60, 'unidad' => 'min', 'estricto' => 'mayor', 'alcances' => self::G],
                    'login.escalones_bloqueo' => ['etiqueta' => 'Escalones de bloqueo', 'tipo' => 'escalones', 'inicial' => [1, 5, 30], 'min' => 1, 'max' => 1440, 'unidad' => 'min', 'alcances' => self::G, 'ayuda' => 'Cada bloqueo sucesivo dura el siguiente escalón.'],
                    'login.captcha_desde_intento' => ['etiqueta' => 'Captcha desde el intento N', 'tipo' => 'entero', 'inicial' => 3, 'min' => 1, 'max' => 5, 'estricto' => 'menor', 'alcances' => self::G],
                    'login.ips_admin' => ['etiqueta' => 'IP permitidas para perfiles administrativos', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::GE, 'ayuda' => 'Vacío = sin restricción por IP.'],
                ],
            ],
            '2fa' => [
                'nombre' => 'Política de 2FA',
                'grupo' => 'seguridad', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'SuperAdmin, Finanzas, RRHH y Caja no se pueden quitar; SMS no permitido para administradores.',
                'parametros' => [
                    '2fa.perfiles_obligatorios' => ['etiqueta' => 'Perfiles con 2FA obligatorio', 'tipo' => 'multiple', 'opciones' => self::PERFILES, 'inicial' => ['superadmin', 'gerencia', 'finanzas', 'tesoreria', 'aprobador'], 'obligatorias' => ['superadmin', 'finanzas', 'tesoreria'], 'alcances' => self::GE],
                    '2fa.metodos' => ['etiqueta' => 'Métodos permitidos', 'tipo' => 'multiple', 'opciones' => ['totp', 'webauthn'], 'inicial' => ['totp', 'webauthn'], 'obligatorias' => ['totp'], 'alcances' => self::G],
                    '2fa.recordar_dispositivo_dias' => ['etiqueta' => 'Días para recordar dispositivo', 'tipo' => 'entero', 'inicial' => 30, 'min' => 0, 'max' => 30, 'unidad' => 'días', 'estricto' => 'menor', 'alcances' => self::G],
                    '2fa.enrolamiento_forzado' => ['etiqueta' => 'Forzar enrolamiento en el primer login', 'tipo' => 'booleano', 'inicial' => true, 'siempre_true' => 'siempre', 'alcances' => self::G],
                ],
            ],
            'contrasenas' => [
                'nombre' => 'Política de contraseñas',
                'grupo' => 'seguridad', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'Mínimo 12 caracteres; verificación de filtradas siempre activa en producción.',
                'parametros' => [
                    'contrasenas.largo_minimo' => ['etiqueta' => 'Largo mínimo', 'tipo' => 'entero', 'inicial' => 12, 'min' => 12, 'max' => 64, 'unidad' => 'caracteres', 'estricto' => 'mayor', 'alcances' => self::GE],
                    'contrasenas.verificar_filtradas' => ['etiqueta' => 'Verificar contra contraseñas filtradas', 'tipo' => 'booleano', 'inicial' => true, 'siempre_true' => 'produccion', 'alcances' => self::G],
                    'contrasenas.caducidad_admin_dias' => ['etiqueta' => 'Caducidad para cuentas administrativas', 'tipo' => 'entero', 'inicial' => 90, 'min' => 30, 'max' => 365, 'unidad' => 'días', 'estricto' => 'menor', 'alcances' => self::GE],
                    'contrasenas.historial' => ['etiqueta' => 'Contraseñas anteriores que no se pueden repetir', 'tipo' => 'entero', 'inicial' => 5, 'min' => 3, 'max' => 24, 'estricto' => 'mayor', 'alcances' => self::G],
                    'contrasenas.palabras_prohibidas' => ['etiqueta' => 'Palabras prohibidas', 'tipo' => 'lista', 'inicial' => ['phoenix', 'phigital', 'password', 'contraseña'], 'alcances' => self::GE],
                ],
            ],
            'sesiones' => [
                'nombre' => 'Sesiones',
                'grupo' => 'seguridad', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => 'Inactividad máxima 60 min.',
                'parametros' => [
                    'sesiones.inactividad_minutos' => ['etiqueta' => 'Cierre por inactividad', 'tipo' => 'entero', 'inicial' => 30, 'min' => 5, 'max' => 60, 'unidad' => 'min', 'estricto' => 'menor', 'alcances' => self::GEL],
                    'sesiones.inactividad_perfiles_criticos' => ['etiqueta' => 'Inactividad en Caja y Finanzas', 'tipo' => 'entero', 'inicial' => 15, 'min' => 5, 'max' => 60, 'unidad' => 'min', 'estricto' => 'menor', 'alcances' => self::GEL],
                    'sesiones.duracion_maxima_horas' => ['etiqueta' => 'Duración máxima de la sesión', 'tipo' => 'entero', 'inicial' => 12, 'min' => 1, 'max' => 24, 'unidad' => 'h', 'estricto' => 'menor', 'alcances' => self::GE],
                    'sesiones.simultaneas' => ['etiqueta' => 'Sesiones simultáneas por usuario', 'tipo' => 'entero', 'inicial' => 2, 'min' => 1, 'max' => 10, 'estricto' => 'menor', 'alcances' => self::GE],
                ],
            ],
            'usuarios' => [
                'nombre' => 'Usuarios e invitaciones',
                'grupo' => 'seguridad', 'sensible' => false, 'edita' => 'SuperAdmin', 'entidad' => 'configuracion.usuarios.index',
                'piso' => 'Autorregistro público siempre deshabilitado.',
                'parametros' => [
                    'usuarios.invitacion_horas' => ['etiqueta' => 'Vigencia de la invitación', 'tipo' => 'entero', 'inicial' => 72, 'min' => 1, 'max' => 168, 'unidad' => 'h', 'estricto' => 'menor', 'alcances' => self::G],
                    'usuarios.dominios_permitidos' => ['etiqueta' => 'Dominios de correo permitidos', 'tipo' => 'lista', 'inicial' => ['phoenixservice.cl'], 'alcances' => self::GE, 'ayuda' => 'Vacío = cualquier dominio.'],
                    'usuarios.desactivar_inactivos_dias' => ['etiqueta' => 'Desactivación automática por inactividad', 'tipo' => 'entero', 'inicial' => 90, 'min' => 15, 'max' => 365, 'unidad' => 'días', 'estricto' => 'menor', 'alcances' => self::G],
                ],
            ],
            'rbac' => [
                'nombre' => 'Roles y permisos (RBAC)',
                'grupo' => 'seguridad', 'sensible' => true, 'edita' => 'SuperAdmin', 'entidad' => 'configuracion.roles.index',
                'piso' => 'Siempre queda al menos 1 SuperAdmin activo con 2FA.',
                'parametros' => [
                    'rbac.incompatibilidades' => ['etiqueta' => 'Incompatibilidades (quien hace X no aprueba X)', 'tipo' => 'lista', 'inicial' => ['descuento', 'precio_manual', 'pago_proveedor', 'diferencia_caja'], 'alcances' => self::GE],
                ],
            ],
            'cabeceras' => [
                'nombre' => 'Cabeceras y política de contenido',
                'grupo' => 'seguridad', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'X-Frame-Options DENY, HSTS y ocultar versiones no desactivables.',
                'parametros' => [
                    'cabeceras.csp_scripts' => ['etiqueta' => 'Dominios permitidos para scripts', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::G],
                    'cabeceras.csp_conexiones' => ['etiqueta' => 'Dominios permitidos para conexiones', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::G],
                    'cabeceras.csp_imagenes' => ['etiqueta' => 'Dominios permitidos para imágenes', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::G],
                    'cabeceras.csp_frames' => ['etiqueta' => 'Dominios permitidos en frames', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::G],
                    'cabeceras.hsts_max_age' => ['etiqueta' => 'HSTS max-age', 'tipo' => 'entero', 'inicial' => 31536000, 'min' => 31536000, 'max' => 63072000, 'unidad' => 's', 'estricto' => 'mayor', 'alcances' => self::G],
                    'cabeceras.csp_solo_reportar' => ['etiqueta' => 'CSP en modo "solo reportar"', 'tipo' => 'booleano', 'inicial' => false, 'alcances' => self::G, 'ayuda' => 'Para probar cambios sin bloquear.'],
                ],
            ],

            // ─────────────────── Auditoría, datos y privacidad ───────────────────
            'auditoria' => [
                'nombre' => 'Auditoría y trazabilidad',
                'grupo' => 'auditoria', 'sensible' => false, 'edita' => 'Auditor (lectura), SuperAdmin', 'entidad' => 'configuracion.auditoria.index',
                'piso' => 'Mínimo auditado no desactivable (login, permisos, configuración, documentos tributarios, caja, pagos); tabla solo inserción.',
                'parametros' => [
                    'auditoria.entidades_extra' => ['etiqueta' => 'Entidades auditadas además del mínimo', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::G],
                    'auditoria.replica_destino' => ['etiqueta' => 'Destino de réplica externa (bucket con versionado)', 'tipo' => 'texto', 'inicial' => '', 'alcances' => self::G],
                    'auditoria.replica_minutos' => ['etiqueta' => 'Frecuencia de réplica', 'tipo' => 'entero', 'inicial' => 5, 'min' => 1, 'max' => 60, 'unidad' => 'min', 'estricto' => 'menor', 'alcances' => self::G],
                    'auditoria.alertas_criticas' => ['etiqueta' => 'Alertar acciones críticas', 'tipo' => 'booleano', 'inicial' => true, 'alcances' => self::G],
                ],
            ],
            'retencion' => [
                'nombre' => 'Retención de datos',
                'grupo' => 'auditoria', 'sensible' => true, 'edita' => 'SuperAdmin + Legal',
                'piso' => 'Documentos tributarios y auditoría: mínimo 6 años (plazo de fiscalización SII).',
                'parametros' => [
                    'retencion.logs_app_dias' => ['etiqueta' => 'Logs de aplicación', 'tipo' => 'entero', 'inicial' => 90, 'min' => 30, 'max' => 3650, 'unidad' => 'días', 'alcances' => self::G],
                    'retencion.logs_api_dias' => ['etiqueta' => 'Logs de API', 'tipo' => 'entero', 'inicial' => 365, 'min' => 90, 'max' => 3650, 'unidad' => 'días', 'alcances' => self::G],
                    'retencion.auditoria_anios' => ['etiqueta' => 'Auditoría', 'tipo' => 'entero', 'inicial' => 6, 'min' => 6, 'max' => 20, 'unidad' => 'años', 'estricto' => 'mayor', 'alcances' => self::G],
                    'retencion.tributarios_anios' => ['etiqueta' => 'Documentos tributarios y libros', 'tipo' => 'entero', 'inicial' => 6, 'min' => 6, 'max' => 20, 'unidad' => 'años', 'estricto' => 'mayor', 'alcances' => self::G],
                    'retencion.accion_al_vencer' => ['etiqueta' => 'Acción al vencer', 'tipo' => 'opcion', 'opciones' => ['archivar', 'anonimizar', 'eliminar'], 'inicial' => 'anonimizar', 'alcances' => self::GE],
                    'retencion.retencion_legal' => ['etiqueta' => 'Retención legal activa (suspende borrados)', 'tipo' => 'booleano', 'inicial' => false, 'alcances' => self::GE],
                ],
            ],
            'privacidad' => [
                'nombre' => 'Privacidad y datos personales',
                'grupo' => 'auditoria', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'Ningún perfil sin permiso explícito ve credenciales de terceros.',
                'parametros' => [
                    'privacidad.campos_personales' => ['etiqueta' => 'Campos personales', 'tipo' => 'multiple', 'opciones' => ['rut', 'telefono', 'email', 'direccion'], 'inicial' => ['rut', 'telefono', 'email', 'direccion'], 'obligatorias' => ['rut', 'telefono', 'email'], 'alcances' => self::G],
                    'privacidad.enmascarar_rut_perfiles' => ['etiqueta' => 'Perfiles que ven el RUT enmascarado', 'tipo' => 'multiple', 'opciones' => self::PERFILES, 'inicial' => [], 'alcances' => self::GE],
                ],
            ],

            // ───────────────────────── Integraciones y API ─────────────────────────
            'integraciones' => [
                'nombre' => 'Integraciones externas',
                'grupo' => 'integraciones', 'sensible' => true, 'edita' => 'SuperAdmin',
                'piso' => 'El secreto nunca se muestra ni se exporta, solo se reemplaza; webhooks siempre con firma verificada.',
                'parametros' => [
                    'integraciones.activas' => ['etiqueta' => 'Integraciones activas', 'tipo' => 'multiple', 'opciones' => ['sii', 'correo', 'banco'], 'inicial' => ['correo'], 'alcances' => self::GE],
                    'integraciones.ambiente' => ['etiqueta' => 'Ambiente', 'tipo' => 'opcion', 'opciones' => ['certificacion', 'produccion'], 'inicial' => 'certificacion', 'alcances' => self::GE],
                    'integraciones.rotacion_dias' => ['etiqueta' => 'Aviso de rotación de secretos', 'tipo' => 'entero', 'inicial' => 90, 'min' => 7, 'max' => 365, 'unidad' => 'días', 'estricto' => 'menor', 'alcances' => self::G],
                    'integraciones.reintentos' => ['etiqueta' => 'Reintentos (espera exponencial)', 'tipo' => 'entero', 'inicial' => 5, 'min' => 0, 'max' => 20, 'alcances' => self::G],
                    'integraciones.timeout_segundos' => ['etiqueta' => 'Tiempo de espera', 'tipo' => 'entero', 'inicial' => 15, 'min' => 1, 'max' => 120, 'unidad' => 's', 'alcances' => self::G],
                ],
            ],
            'tokens' => [
                'nombre' => 'Tokens de API',
                'grupo' => 'integraciones', 'sensible' => false, 'edita' => 'SuperAdmin', 'entidad' => 'configuracion.tokens.index',
                'piso' => 'Ningún token sin vencimiento ni sin scope.',
                'parametros' => [
                    'tokens.vencimiento_dias' => ['etiqueta' => 'Vencimiento máximo', 'tipo' => 'entero', 'inicial' => 90, 'min' => 1, 'max' => 365, 'unidad' => 'días', 'estricto' => 'menor', 'alcances' => self::G],
                ],
            ],
            'limites_api' => [
                'nombre' => 'Límites de API',
                'grupo' => 'integraciones', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => 'Máx. 200 registros por página.',
                'parametros' => [
                    'api.por_pagina' => ['etiqueta' => 'Registros por página por defecto', 'tipo' => 'entero', 'inicial' => 50, 'min' => 1, 'max' => 200, 'alcances' => self::G],
                    'api.por_pagina_max' => ['etiqueta' => 'Registros por página máximo', 'tipo' => 'entero', 'inicial' => 200, 'min' => 1, 'max' => 200, 'estricto' => 'menor', 'alcances' => self::G],
                    'api.solicitudes_por_minuto' => ['etiqueta' => 'Solicitudes por minuto por token', 'tipo' => 'entero', 'inicial' => 60, 'min' => 1, 'max' => 600, 'estricto' => 'menor', 'alcances' => self::G],
                    'api.factor_anomalia' => ['etiqueta' => 'Alerta por uso anómalo (veces el promedio)', 'tipo' => 'entero', 'inicial' => 5, 'min' => 2, 'max' => 50, 'alcances' => self::G],
                ],
            ],

            // ───────────────────────── Negocio y facturación ─────────────────────────
            'empresas' => [
                'nombre' => 'Empresas (tenants)',
                'grupo' => 'negocio', 'sensible' => false, 'edita' => 'SuperAdmin', 'entidad' => 'configuracion.empresas.index',
                'piso' => 'Toda tabla de negocio con empresa_id y RLS.',
                'parametros' => [],
            ],
            'aprobaciones' => [
                'nombre' => 'Aprobaciones y umbrales',
                'grupo' => 'negocio', 'sensible' => true, 'edita' => 'Gerencia',
                'piso' => 'Quien solicita no aprueba su propia excepción.',
                'parametros' => [
                    'aprobaciones.imputacion_monto' => ['etiqueta' => 'Documento imputado sin segunda aprobación hasta', 'tipo' => 'entero', 'inicial' => 1000000, 'min' => 0, 'max' => 1000000000, 'unidad' => '$', 'alcances' => self::GE],
                    'aprobaciones.retroactivo_dias' => ['etiqueta' => 'Fecha retroactiva sin aprobación', 'tipo' => 'entero', 'inicial' => 7, 'min' => 0, 'max' => 30, 'unidad' => 'días', 'alcances' => self::GE],
                    'aprobaciones.pago_proveedor_monto' => ['etiqueta' => 'Pago a proveedor sin segunda aprobación hasta', 'tipo' => 'entero', 'inicial' => 5000000, 'min' => 0, 'max' => 1000000000, 'unidad' => '$', 'alcances' => self::GE],
                ],
            ],
            'tributarios' => [
                'nombre' => 'Parámetros tributarios',
                'grupo' => 'negocio', 'sensible' => true, 'edita' => 'Finanzas',
                'piso' => 'Montos en pesos enteros con redondeo mitad hacia arriba; un documento recibido no se edita, se corrige con nota de crédito o débito.',
                'parametros' => [
                    'tributario.tasa_iva' => ['etiqueta' => 'Tasa de IVA', 'tipo' => 'porcentaje', 'inicial' => 19, 'min' => 0, 'max' => 100, 'unidad' => '%', 'alcances' => self::G],
                    'tributario.retencion_honorarios_pct' => ['etiqueta' => 'Retención de boletas de honorarios', 'tipo' => 'porcentaje', 'inicial' => 15.25, 'min' => 0, 'max' => 30, 'unidad' => '%', 'alcances' => self::G],
                    'tributario.ppm_pct' => ['etiqueta' => 'Tasa de PPM sobre ingresos netos', 'tipo' => 'porcentaje', 'inicial' => 0.25, 'min' => 0, 'max' => 30, 'unidad' => '%', 'alcances' => self::GE],
                    'tributario.dia_vencimiento_f29' => ['etiqueta' => 'Día de vencimiento del F29 (mes siguiente)', 'tipo' => 'entero', 'inicial' => 20, 'min' => 1, 'max' => 28, 'alcances' => self::GE],
                    'tributario.dia_vencimiento_cotizaciones' => ['etiqueta' => 'Día de vencimiento de cotizaciones (mes siguiente)', 'tipo' => 'entero', 'inicial' => 13, 'min' => 1, 'max' => 28, 'alcances' => self::GE],
                    'tributario.rut_generico' => ['etiqueta' => 'RUT genérico bloqueado en factura', 'tipo' => 'texto', 'inicial' => '66666666-6', 'alcances' => self::G],
                    'tributario.max_lineas' => ['etiqueta' => 'Máximo de líneas por documento', 'tipo' => 'entero', 'inicial' => 60, 'min' => 1, 'max' => 60, 'alcances' => self::G],
                ],
            ],
            'contabilidad' => [
                'nombre' => 'Contabilidad y tesorería',
                'grupo' => 'negocio', 'sensible' => true, 'edita' => 'Finanzas',
                'piso' => 'Todo asiento cuadra (debe = haber) y no se edita ni se borra: se corrige con un reverso. Los balances salen de los asientos, nunca se digitan.',
                'parametros' => [
                    'contabilidad.inicio' => ['etiqueta' => 'Inicio de la contabilidad en este sistema (AAAA-MM-DD, primer día de un mes)', 'tipo' => 'texto', 'inicial' => '', 'alcances' => self::GE,
                        'ayuda' => 'Los documentos recibidos antes de esta fecha no se imputan: su deuda entra con el saldo inicial de proveedores y se pagan igual. Vacío: todo se imputa aquí.'],
                    'contabilidad.cierre_hasta' => ['etiqueta' => 'Período cerrado hasta (AAAA-MM-DD)', 'tipo' => 'texto', 'inicial' => '', 'alcances' => self::GE],
                    'conciliacion.dias_tolerancia' => ['etiqueta' => 'Días de diferencia tolerados al conciliar', 'tipo' => 'entero', 'inicial' => 3, 'min' => 0, 'max' => 15, 'unidad' => 'días', 'alcances' => self::GE],
                ],
            ],

            // ───────────────────────── Operación y plataforma ─────────────────────────
            'modulos' => [
                'nombre' => 'Módulos y funcionalidades',
                'grupo' => 'operacion', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => '—',
                'parametros' => [
                    'modulos.activos' => ['etiqueta' => 'Módulos activos', 'tipo' => 'multiple', 'opciones' => ['documentos', 'acreedores', 'tesoreria', 'finanzas', 'reportes', 'configuracion'], 'inicial' => ['documentos', 'acreedores', 'tesoreria', 'finanzas', 'reportes', 'configuracion'], 'obligatorias' => ['configuracion'], 'alcances' => self::GE],
                    'modulos.piloto' => ['etiqueta' => 'Funciones en piloto (por perfil)', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::GE],
                ],
            ],
            'rendimiento' => [
                'nombre' => 'Rendimiento, colas y caché',
                'grupo' => 'operacion', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => '—',
                'parametros' => [
                    'rendimiento.cache_dashboard_min' => ['etiqueta' => 'Vigencia de caché de reportes', 'tipo' => 'entero', 'inicial' => 5, 'min' => 1, 'max' => 120, 'unidad' => 'min', 'alcances' => self::G],
                    'rendimiento.prioridad_colas' => ['etiqueta' => 'Prioridad de colas', 'tipo' => 'lista', 'inicial' => ['correo', 'importaciones', 'reportes'], 'alcances' => self::G],
                    'rendimiento.jobs_pesados_desde' => ['etiqueta' => 'Jobs pesados desde', 'tipo' => 'texto', 'inicial' => '20:00', 'alcances' => self::G],
                    'rendimiento.jobs_pesados_hasta' => ['etiqueta' => 'Jobs pesados hasta', 'tipo' => 'texto', 'inicial' => '09:00', 'alcances' => self::G],
                    'rendimiento.alerta_latencia_ms' => ['etiqueta' => 'Alerta por latencia', 'tipo' => 'entero', 'inicial' => 2000, 'min' => 100, 'max' => 30000, 'unidad' => 'ms', 'alcances' => self::G],
                ],
            ],
            'respaldos' => [
                'nombre' => 'Respaldos y continuidad',
                'grupo' => 'operacion', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => 'Respaldo diario mínimo.',
                'parametros' => [
                    'respaldos.frecuencia_horas' => ['etiqueta' => 'Frecuencia de respaldo', 'tipo' => 'entero', 'inicial' => 24, 'min' => 1, 'max' => 24, 'unidad' => 'h', 'estricto' => 'menor', 'alcances' => self::G],
                    'respaldos.retencion_dias' => ['etiqueta' => 'Retención de respaldos', 'tipo' => 'entero', 'inicial' => 30, 'min' => 7, 'max' => 3650, 'unidad' => 'días', 'estricto' => 'mayor', 'alcances' => self::G],
                    'respaldos.prueba_restauracion' => ['etiqueta' => 'Prueba de restauración', 'tipo' => 'opcion', 'opciones' => ['semanal', 'mensual', 'trimestral'], 'inicial' => 'mensual', 'alcances' => self::G],
                    'respaldos.disponibilidad_objetivo' => ['etiqueta' => 'Disponibilidad objetivo Caja y Ventas', 'tipo' => 'texto', 'inicial' => '99,9 %', 'alcances' => self::G],
                ],
            ],
            'notificaciones' => [
                'nombre' => 'Notificaciones y alertas',
                'grupo' => 'operacion', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => 'Alertas de seguridad siempre con al menos un destinatario.',
                'parametros' => [
                    'notificaciones.seguridad' => ['etiqueta' => 'Destinatarios de alertas de seguridad', 'tipo' => 'lista', 'inicial' => ['jeviran@phoenixservice.cl'], 'min' => 1, 'alcances' => self::G],
                    'notificaciones.operacion' => ['etiqueta' => 'Destinatarios de alertas operativas (respaldos, integración caída, carga del RCV)', 'tipo' => 'lista', 'inicial' => [], 'alcances' => self::GE],
                    'notificaciones.canales' => ['etiqueta' => 'Canales', 'tipo' => 'multiple', 'opciones' => ['correo', 'panel'], 'inicial' => ['correo', 'panel'], 'alcances' => self::GE],
                ],
            ],
            'formatos' => [
                'nombre' => 'Formatos regionales',
                'grupo' => 'operacion', 'sensible' => false, 'edita' => 'SuperAdmin',
                'piso' => '—',
                'parametros' => [
                    'formatos.moneda' => ['etiqueta' => 'Moneda', 'tipo' => 'texto', 'inicial' => 'CLP', 'alcances' => self::GE],
                    'formatos.decimales' => ['etiqueta' => 'Decimales de moneda', 'tipo' => 'entero', 'inicial' => 0, 'min' => 0, 'max' => 4, 'alcances' => self::GE],
                    'formatos.fecha' => ['etiqueta' => 'Formato de fecha', 'tipo' => 'opcion', 'opciones' => ['dd-mm-aaaa', 'aaaa-mm-dd'], 'inicial' => 'dd-mm-aaaa', 'alcances' => self::GE],
                    'formatos.zona_horaria' => ['etiqueta' => 'Zona horaria', 'tipo' => 'texto', 'inicial' => 'America/Santiago', 'alcances' => self::GE],
                    'formatos.identificador_tributario' => ['etiqueta' => 'Identificador tributario', 'tipo' => 'opcion', 'opciones' => ['rut_cl'], 'inicial' => 'rut_cl', 'alcances' => self::GE],
                    'formatos.separador_miles' => ['etiqueta' => 'Separador de miles', 'tipo' => 'opcion', 'opciones' => ['.', ',', ' '], 'inicial' => '.', 'alcances' => self::GE],
                ],
            ],
        ];
    }

    /** @return array<string, array> Parámetros indexados por clave, con su mantenedor. */
    public static function parametros(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        foreach (self::mantenedores() as $mClave => $m) {
            foreach ($m['parametros'] as $clave => $def) {
                $cache[$clave] = $def + ['mantenedor' => $mClave, 'sensible' => $m['sensible'], 'alcances' => self::GE];
            }
        }

        return $cache;
    }

    public static function definicion(string $clave): array
    {
        return self::parametros()[$clave]
            ?? throw new \InvalidArgumentException("Parámetro desconocido: {$clave}");
    }
}
