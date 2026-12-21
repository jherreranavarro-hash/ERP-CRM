# Probar el ERP en tu computador (Docker)

Entorno de **prueba** con las cuatro sociedades del grupo y datos de demostración. Nada sale de tu computador: los documentos del SII se cargan por archivo y los correos no se envían, quedan en el registro.

## 1. Instalar Docker (una vez)

Descarga e instala **Docker Desktop** desde https://www.docker.com/products/docker-desktop/ (Windows o Mac) y ábrelo. Espera a que diga que está corriendo ("Engine running").

## 2. Bajar el sistema

Opción A, sin git: en GitHub abre el repositorio, elige la rama del pull request que quieras probar, pulsa **Code → Download ZIP** y descomprímelo.

Opción B, con git:

```
git clone -b claude/project-thread-22o9y2 https://github.com/jherreranavarro-hash/ERP-CRM.git
```

## 3. Levantarlo

Abre una terminal (en Windows, PowerShell) dentro de la carpeta del sistema y ejecuta:

```
docker compose up -d --build
```

La primera vez tarda unos minutos porque descarga y arma todo. Las siguientes veces arranca en segundos. Cuando termine, abre **http://localhost:8000**.

## 4. Ingresar

| Usuario | Perfil |
|---|---|
| `admin@erp.test` | SuperAdmin, ve todo y tiene las cuatro sociedades (Phoenix Service, Phoenix Sales, P&S y Phigital) |
| `contador@erp.test` | Contador de Phoenix Service: carga documentos, imputa, centraliza |
| `tesorero@erp.test` | Tesorero de Phoenix Service: vencimientos, nóminas, cartola |
| `gerente@erp.test` | Gerente de las cuatro sociedades: aprueba lo que supera los montos y cierra el mes |

Contraseña de todos: `PhoenixDemo2026`. Usa ventanas de incógnito o navegadores distintos para tener dos personas conectadas a la vez (las aprobaciones y el cierre exigen que sea otra persona).

Para cambiar de sociedad, usa el selector de empresa arriba a la derecha. Lo primero para revisar está en **Contabilidad → Unidades y centros de costo** y **Configuración → Proveedores y acreedores**.

Estos perfiles exigen verificación en dos pasos. En el primer ingreso el sistema te lleva a activarla: escanea el código QR con Google Authenticator o Microsoft Authenticator en tu teléfono y escribe el código de 6 dígitos. Guarda los códigos de recuperación que te muestra.

Para probar con más personas, invítalas desde **Configuración → Usuarios**. Como el correo no sale, el enlace de la invitación se ve con `docker compose logs app`.

## 5. Uso diario

| Para | Comando |
|---|---|
| Detenerlo (conserva los datos) | `docker compose stop` |
| Volver a levantarlo | `docker compose up -d` |
| Ver qué está pasando | `docker compose logs -f app` |
| Actualizar a una versión nueva del código | bajar el código nuevo y `docker compose up -d --build` |
| Borrar todo y partir de cero | `docker compose down -v` y luego `docker compose up -d --build` |

## 6. Cargar la planilla de pago a proveedores

Ingresa con una empresa activa (por ejemplo Phoenix Service) y ve a **Documentos → Registro de compras → Cargar planilla**. Sube el .xlsx con una fila por documento (columnas Emisor, Razón Social, Documento, Folio, Fecha, Monto, Estado, y las opcionales PENDIENTE, OFicinA, Tipo Servicio, N° Observaciones y DATO2). El sistema:

- crea los proveedores que no existan y les deja como cuenta por defecto la más usada en sus documentos;
- deja cada documento con su estado de pago: *Pagado* (PAGADO, Banco, Comisiones, Autopista, Tarjeta), *En nómina* ("En Proceso de Pago", con el número de nómina de la primera columna), *Neteado*, *Nulo* (NULA en cualquier columna), *Por revisar* (Grúas e Incautaciones) o *Pendiente*;
- sugiere la cuenta de gasto según la categoría (DATO2 o Estado) y el centro general de la empresa.

Cargar la misma planilla otra vez actualiza los estados sin duplicar. También se puede cargar por consola:

```bash
docker compose cp "Pago Proveedores_Phoenix.xlsx" app:/tmp/planilla.xlsx
docker compose exec app php artisan documentos:importar-planilla /tmp/planilla.xlsx --empresa=76325242-6 --simular
docker compose exec app php artisan documentos:importar-planilla /tmp/planilla.xlsx --empresa=76325242-6
```

La planilla tiene datos reales: no la subas al repositorio.

## 7. Documentos del SII e imputación

- **RCV:** en sii.cl, Registro de Compras y Ventas → Compras → *Descargar detalles* (CSV). Súbelo en **Registro de compras → Cargar documentos → RCV del SII**. Completa neto, IVA y fecha de recepción de los documentos que ya estaban (sin tocar su estado de pago) y agrega los que falten.
- **XML:** los EnvioDTE que mandan los proveedores, varios a la vez, en la pestaña *XML de facturas*. Se guarda el archivo y el detalle de líneas. Solo se aceptan los dirigidos al RUT de la empresa activa.
- **Bandeja por imputar:** cada documento trae un reparto sugerido (el último del proveedor en proporción, o su cuenta y centro por defecto). Se puede imputar uno a uno desde su ficha, con varias líneas por cuenta y centro, o en bloque con la sugerencia.
- **Aprobación:** hasta el monto de *Aprobaciones → Documento imputado sin segunda aprobación* (1.000.000 por defecto) se contabiliza al imputar. Sobre ese monto, otra persona aprueba (quien imputa no puede). Al contabilizar se genera el asiento: gasto por centro + IVA crédito contra Proveedores; la nota de crédito al revés.
- **Aceptar o reclamar:** documentos con recepción en el SII de los últimos 8 días. La conexión con el SII está simulada.
- **Libro de compras:** por mes de recepción (o emisión si aún no está en el RCV), con exportación.

## 8. Acreedores

- **Préstamos y leasing:** registra capital, tasa mensual, cuotas y fecha de la primera cuota; la tabla de cuotas (cuota fija) se ve antes de guardar. Otra persona aprueba el alta y se contabiliza el desembolso (préstamo: Banco contra Préstamos por pagar; leasing: Activo fijo contra Leasing por pagar). Cada cuota se paga en orden y genera su asiento: capital, interés al centro de costo, IVA del leasing y Banco. La última cuota pagada se puede reversar.
- **Boletas de honorarios:** retención con la tasa del mantenedor tributario (15,25 % en 2026). Se registran a mano o se carga el informe de boletas recibidas del SII (CSV o Excel). Asiento: gasto bruto al centro, retención por pagar y líquido por pagar.
- **Impuestos y cotizaciones:** propuesta de F29 con el IVA crédito del libro de compras y la retención de honorarios; el IVA débito, el remanente y la base del PPM se ingresan. Vencimientos sugeridos: F29 el día 20 y cotizaciones el 13 del mes siguiente (mantenedor tributario). Marcar pagado no genera asiento: la centralización va en el cierre mensual.

Los documentos de la planilla no traen neto ni IVA: mientras no se cargue el RCV del mes, el IVA se estima en 19 % y el asiento lo indica.

## 9. Tesorería

- **Cuentas bancarias:** crea la cuenta corriente de pago a proveedores y lígala a su cuenta contable (Banco). Se muestra el saldo en libros.
- **Vencimientos:** una sola agenda con facturas y notas contabilizadas, líquidos de honorarios, cuotas de préstamos y leasing, e impuestos. Resume lo vencido, los próximos 7 días y del día 8 al 30, y se exporta. Las cuotas e impuestos se pagan desde Acreedores; lo demás se marca para armar una nómina.
- **Pagos que la planilla ya marcaba pagados:** el botón *Contabilizar pagos de la planilla* registra su asiento de pago (Proveedores contra Banco; los neteados contra la cuenta por cobrar a relacionadas). Solo toma documentos ya contabilizados y no repite.
- **Nóminas de pago:** elige documentos en Vencimientos → *Armar nómina*. Las notas de crédito se descuentan del mismo proveedor. Hasta el monto de *Aprobaciones → Pago a proveedor sin segunda aprobación* (5.000.000) puede aprobarla quien la armó; sobre ese monto, otra persona. Aprobada, descarga el *Archivo para el banco* (CSV, un pago por beneficiario) y cuando el banco la ejecute márcala pagada: se registra el asiento y los documentos quedan pagados. Anular una nómina no pagada devuelve sus documentos a pendientes.
- **Conciliación bancaria:** carga la cartola (CSV o Excel con columnas Fecha, Descripción, N° documento, Cargos y Abonos, o Monto, y Saldo). Recargarla no duplica movimientos. Lo que calza en monto con un único asiento del banco dentro de los días de tolerancia (mantenedor, 3 por defecto) se concilia solo; para el resto se elige el asiento, se registra uno nuevo (comisiones, intereses) o se ignora. Se ve la diferencia entre el saldo de la cartola y el de libros.

## 10. Cierre mensual y reportes

- **Inicio de la contabilidad:** en Configuración → Parámetros → Contabilidad y tesorería, *Inicio de la contabilidad en este sistema* (por ejemplo `2027-01-01`; lo aprueba otra persona). Los documentos recibidos antes de esa fecha (como los de la planilla 2026) no se imputan: en el cierre del mes de inicio se carga el **saldo inicial de proveedores** con lo que se les debía, y esos documentos se pagan igual desde Vencimientos. Los meses anteriores quedan fuera del cierre. Si se deja vacío, todo se imputa aquí y los meses se cierran en orden desde el primer documento.
- **Cierre mensual** (Contabilidad → Cierre mensual): elige el mes. Las verificaciones dicen qué bloquea el cierre (documentos del mes sin imputar o por aprobar, boletas por aprobar, mes anterior abierto, impuestos sin centralizar) y qué conviene revisar (cartola sin conciliar, nóminas aprobadas sin pagar, cuotas vencidas, documentos fuera del RCV, F29 distinto de lo centralizado).
- **Centralizar impuestos:** pasa el IVA crédito y débito del mes, el remanente, la retención de honorarios y el PPM del F29 guardado a *Impuestos por pagar* (o a *IVA remanente* si el crédito supera al débito). Se puede recalcular mientras el mes esté abierto.
- **Cerrar:** lo hace otra persona (quien centraliza no cierra). Desde ahí no se registran asientos manuales con fecha de ese mes; los automáticos que lleguen tarde (una factura de un mes cerrado) se contabilizan el primer día abierto y la glosa lo dice. Solo se reabre el último mes cerrado, con motivo.
- **Pago del F29:** en Acreedores → Impuestos, al marcarlo pagado elige la cuenta bancaria y se registra el asiento contra Impuestos por pagar.
- **Reportes:** resultado por unidad de negocio (y por centro al elegir una unidad), presupuesto contra real (líneas por cuenta y centro, doce meses, con reparto de un monto anual), antigüedad de deuda por tramos a una fecha de corte, y cuadratura del libro de compras con lo contabilizado. Todos se exportan a CSV.

## 11. Recorrido sugerido de punta a punta

Con los archivos de ejemplo de `docs/ejemplos/` (datos ficticios), en Phoenix Service:

1. **contador** → Documentos → Registro de compras → Cargar documentos → RCV del SII: sube `rcv-compras-ejemplo.csv` (dos facturas de noviembre).
2. **contador** → Bandeja por imputar: imputa las dos. La de arriendo (bajo $1.000.000 neto) queda contabilizada; la de Cloud queda *por aprobar*.
3. **gerente** → Bandeja por imputar → abre la de Cloud → Aprobar.
4. **tesorero** → Tesorería → Vencimientos: marca las dos → Armar nómina con la cuenta "Pago a proveedores (demo)" → Aprobar → Archivo para el banco → Marcar pagada con la fecha de hoy.
5. **tesorero** → Conciliación bancaria → Cargar cartola: abre antes `cartola-ejemplo.csv` y cambia las fechas por la de hoy. El pago de la nómina se concilia solo; la comisión se registra con *Registrar asiento* contra Gastos bancarios.
6. **contador** → Acreedores → Impuestos: período 2026-11 → Guardar F29. Luego Contabilidad → Cierre mensual → noviembre → Centralizar impuestos.
7. **gerente** → Cierre mensual → noviembre → Cerrar el mes. Desde ahí no se puede registrar un asiento manual con fecha de noviembre.
8. Revisa los reportes: resultado por unidad, antigüedad de deuda (debe quedar en cero) y cuadratura con el RCV de noviembre.

Para ver el aislamiento entre sociedades, cambia a Phoenix Sales con **admin** o **gerente**: no aparece nada de lo anterior.

## Qué corre adentro

`app` (la aplicación web), `db` (PostgreSQL 16 con seguridad por empresa), `redis` (sesiones, caché y colas), `cola` (tareas en segundo plano: correos, importaciones, reportes) y `programador` (tareas programadas).

El sistema solo queda accesible desde tu propio computador (`127.0.0.1`). Las contraseñas de la base y los secretos internos son de prueba o se generan solos al primer arranque, por eso este entorno **no** sirve para producción: para eso está `docs/despliegue.md`.

## Si algo falla

- **"port is already allocated"**: otro programa usa el puerto 8000. Cierra ese programa o cambia `127.0.0.1:8000` por `127.0.0.1:8001` en `docker-compose.yml` (y entra por http://localhost:8001; en ese caso cambia también `APP_URL: http://localhost:8001` en el servicio `app`).
- **La página no carga después de levantarlo**: espera un minuto y revisa `docker compose ps`. Todos los servicios deben decir `healthy` o `running`.
- **Olvidé la verificación en dos pasos**: usa uno de los códigos de recuperación, o borra todo y parte de cero.
