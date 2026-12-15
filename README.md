# ERP financiero Grupo Phoenix

ERP de cuentas por pagar e imputación contable para las cuatro sociedades del grupo:
Phoenix Service, Phoenix Sales, P&S y Phigital. Cada sociedad tiene su RUT, su plan de cuentas
y sus unidades de negocio; cada unidad tiene sus centros de costo. Todo documento por pagar
(facturas de proveedores, documentos del SII y deudas con acreedores) se imputa a cuenta y
centro de costo y genera su asiento contable.

Stack: Laravel 12 · PHP 8.3 · PostgreSQL 16 · Redis · Inertia + Vue 3 + TypeScript · Tailwind.

El desarrollo avanza por fases, cada una en su propio pull request:

| Fase | Contenido |
|---|---|
| 1 | Base y maestros: login seguro con 2FA, multiempresa con RLS, RBAC con cuatro ojos, trazabilidad inmutable, mantenedores; unidades de negocio y centros de costo (cada centro de una unidad, código con el prefijo de la unidad); proveedores y acreedores con imputación por defecto; plan de cuentas para servicios (los gastos exigen centro de costo); asientos de partida doble validados por la base de datos; balances; las cuatro sociedades cargadas |
| 2 | Documentos e imputación: carga del Registro de Compras (RCV) y XML de DTE, plazo de 8 días para aceptar o reclamar, bandeja por imputar con reparto por centros de costo, reglas por proveedor, aprobación y asiento automático; libro de compras |
| 3 | Acreedores: préstamos, leasing y cuotas, boletas de honorarios con retención, impuestos y cotizaciones por pagar |
| 4 | Tesorería: vencimientos, nóminas de pago por banco, pagos parciales y anticipos, conciliación bancaria |
| 5 | Cierre y reportes: cierre mensual, resultado por unidad y centro de costo, presupuesto contra real, antigüedad de deuda, cuadratura con el RCV |

Esta versión parte de la base del ERP/CRM anterior (seguridad, multiempresa, RBAC, contabilidad)
y deja fuera CRM, ventas, caja, inventario, RRHH y contact center.

## Instalación local

Requisitos: PHP 8.3 con `pdo_pgsql` y `redis`, Composer, Node 22, PostgreSQL 16 y Redis.

```bash
# 1. Roles y bases de datos (una vez, como superusuario de PostgreSQL)
psql -U postgres -v owner_pass="'clave-owner'" -v app_pass="'clave-app'" < database/setup/roles.sql

# 2. Dependencias y configuración
composer install
npm ci
cp .env.example .env          # completar DB_PASSWORD, DB_OWNER_PASSWORD y CONFIG_EXPORT_KEY
php artisan key:generate

# 3. Esquema y datos de demostración (siempre con el rol dueño)
php artisan migrate --database=pgsql_owner --seed

# 4. Levantar
npm run build                 # o npm run dev mientras desarrollas
php artisan serve
```

El seeder carga las cuatro sociedades del grupo e imprime la contraseña de los usuarios demo
(`admin@erp.test` y `contador@erp.test`),
o usa la que definas en `DEMO_PASSWORD`. Ambos perfiles exigen activar la verificación en dos pasos
al primer ingreso.

Para producción sigue la [guía de despliegue](docs/despliegue.md). En resumen: programa el scheduler
(`php artisan schedule:run` cada minuto) y un worker de colas (`php artisan queue:work`). El scheduler
desactiva usuarios inactivos, aplica la retención de logs y emite las alertas de operación.

## Seguridad, en corto

- **Dos roles de base de datos.** `erp_owner` es dueño del esquema y solo corre migraciones.
  La app se conecta como `erp_app`, que no es dueño, así que Row-Level Security siempre se le aplica.
- **Multiempresa en tres capas:** la empresa activa la resuelve el servidor desde la membresía del
  usuario, PostgreSQL filtra con RLS (`app.empresa_id`), y los modelos agregan un scope global.
- **Trazabilidad de solo inserción:** sin UPDATE, DELETE ni TRUNCATE para nadie, con trigger de respaldo.
- **Parámetros sin desplegar código:** cada mantenedor tiene un piso fijo que no se puede bajar;
  los sensibles exigen aprobación de una segunda persona (también validado por la base de datos).
- **API solo con tokens:** scope, vencimiento, IP permitidas y empresa propia; nunca la sesión del navegador.
- **Centros de costo amarrados a su empresa:** una llave foránea compuesta (empresa, unidad) impide que un centro cuelgue de una unidad de otra sociedad.

## Tests

```bash
php artisan test
```

Los tests migran `erp_test` con el rol dueño y corren cada caso como `erp_app` dentro de una
transacción, de modo que las políticas de RLS se prueban de verdad.

## Probarlo en tu computador

Con Docker Desktop instalado: `docker compose up -d --build` y abrir http://localhost:8000. Detalle en [docs/prueba-docker.md](docs/prueba-docker.md).
