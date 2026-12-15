# API v1

Base: `/api/v1`. Solo tokens de API (`Authorization: Bearer <token>`), creados en
Configuración → Tokens de API. La sesión del navegador no sirve. Cada token pertenece a
una empresa, tiene vencimiento, scopes y opcionalmente IP permitidas. Cada llamada queda
registrada en `api_registros`.

Montos en pesos chilenos enteros. Fechas `AAAA-MM-DD`. Errores en JSON con `message`
(y `errors` en validaciones, código 422).

## Paginación

Toda colección acepta `page` y `per_page` (por defecto 50, máximo 200) y responde:

```json
{ "data": [ ... ], "meta": { "total": 1234, "current_page": 1, "last_page": 25, "per_page": 50 } }
```

## Endpoints

| Método | Ruta | Scope | Descripción |
|---|---|---|---|
| GET | `/ping` | — | Comprueba el token. |
| GET | `/empresa` | `empresa:read` | Datos de la sociedad dueña del token. |

Las fases siguientes agregan lectura de documentos recibidos, imputaciones y saldos por centro de costo.
