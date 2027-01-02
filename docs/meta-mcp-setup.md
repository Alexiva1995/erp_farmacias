# Configuración Meta Ads & Meta MCP (Solo lectura) — Tova ERP

Este documento explica cómo conectar **Tova ERP** (`saas_admin`) con tus campañas reales de **Meta Ads** en modo estrictamente de **solo lectura** (`ads_read`), almacenando todas las credenciales **encriptadas en base de datos** (`saas_meta_integrations`) y configurables desde la interfaz administrativa sin depender de secretos en `.env`.

> **Regla de seguridad:** Nunca asignes permisos `ads_management` ni habilites herramientas MCP de escritura. Tova ERP únicamente consulta métricas y **nunca** modifica presupuestos, pausa anuncios ni publica cambios en Meta.

---

## 1. Generar el System User Token de Meta sin vencimiento (`ads_read`)

1. Entra a **Meta Business Suite / Configuración del negocio**: `https://business.facebook.com/settings/`.
2. En el menú lateral ve a **Usuarios → Usuarios del sistema** y haz clic en **Agregar**.
   - Nombre sugerido: `TovaERP-Growth-ReadOnly`
   - Rol: **Empleado** (mínimo privilegio necesario).
3. Selecciona el usuario creado y haz clic en **Asignar activos → Cuentas publicitarias**.
   - Elige tu cuenta publicitaria (`act_XXXXXXXXXXXX`).
   - Activa únicamente **Ver rendimiento** (solo lectura).
4. Haz clic en **Generar nuevo token**:
   - Selecciona tu App de Meta (con el producto **Marketing API** agregado).
   - Expiración del token: **Nunca**.
   - Permisos: marca **únicamente `ads_read`**.
5. Copia el token generado y el ID de tu cuenta publicitaria (formato `act_123456789012`).

---

## 2. Configuración desde la UI de `saas_admin` (Credenciales encriptadas en BD)

Las credenciales de acceso **no se guardan en `.env`**. Se almacenan en la tabla central `saas_meta_integrations` con encriptación en reposo (`cast: encrypted` mediante `APP_KEY`).

1. Ejecuta la migración en la base central:
   ```bash
   php artisan migrate
   ```
2. Ingresa al Dashboard maestro de `saas_admin` y en el panel **Growth & Meta Ads (Solo lectura)** haz clic en **"Configurar Meta Ads & MCP"**.
3. Completa la sección **Meta Marketing API**:
   - Activa el switch **Activar Meta Ads**.
   - Ingresa tu **Ad Account ID** (`act_123456789012`).
   - Pega tu **System User Token** (`ads_read`). Una vez guardado, la UI únicamente mostrará `Token guardado ••••XXXX` y nunca devolverá el secreto en claro desde la API.
4. Haz clic en **"Guardar configuración"** y luego en **"Probar conexión"** para validar contra Meta Graph API (`GET /{ad_account_id}?fields=id,name,currency,account_status`) el nombre real de tu cuenta publicitaria y su moneda.
5. Ejecuta tu primera sincronización desde el botón **"Sincronizar Meta Ads ahora"** o mediante CLI:
   ```bash
   php artisan growth:sync-meta-ads --days=7
   ```

El Scheduler ejecuta `growth:sync-meta-ads --days=7` automáticamente todos los días a las **06:30**, recorriendo todas las integraciones activas en base de datos (`meta_ads_enabled = true`) y registrando `last_synced_at`, `last_sync_status` y `last_sync_error` por conexión.

### Parámetros globales en `.env` (solo infraestructura)

`config/meta_ads.php` y `config/meta_mcp.php` ya no almacenan tokens ni cuentas publicitarias; solo conservan valores globales de infraestructura:

```env
# Opcionales de infraestructura global (tienen valores por defecto seguros)
META_ADS_API_VERSION=v21.0
META_ADS_TIMEOUT_SECONDS=30
META_ADS_DEFAULT_SYNC_DAYS=7
META_ADS_LEAD_SOURCE_KEY=meta_ads
META_MCP_TIMEOUT_SECONDS=30

# Reservado para futuro flujo OAuth multi-tenant ("Conectar con Facebook")
# META_APP_ID=
# META_APP_SECRET=
```

---

## 3. Conectar Meta MCP (`meta-ads-mcp`) con protección anti-SSRF

### Opción A — Laravel consume un servidor Meta MCP externo (JSON-RPC/HTTP)

1. Despliega tu servidor MCP de Meta (`meta-ads-mcp`) detrás de un endpoint **HTTPS público** protegido por token Bearer (por ejemplo `https://mcp.tudominio.com/meta`).
2. En el modal **"Configurar Meta Ads & MCP"** de `saas_admin`:
   - Activa **Activar Meta MCP**.
   - Ingresa la **URL del servidor MCP** y el **Auth Token MCP** (se guarda encriptado en BD).
   - Pulsa **"Guardar configuración"** y luego **"Probar conexión"**.
3. **Reglas de seguridad aplicadas automáticamente:**
   - **Anti-SSRF (`McpUrlValidator`):** solo se permite `https://` (`http://` únicamente en entorno `local`) y se rechazan hosts/IPs privadas, loopback o link-local (`localhost`, `127.0.0.0/8`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.0.0/16`) resolviendo el DNS antes de realizar la petición HTTP.
   - **Solo lectura:** `MetaMcpClientService` únicamente permite invocar herramientas en `config/meta_mcp.php` (`allowed_read_only_tools`), bloqueando cualquier herramienta de escritura.

### Opción B — Tu agente IA cruza Meta Ads + cierres reales de Tova ERP

1. En la configuración MCP de tu agente IA, conecta tu servidor `meta-ads-mcp` usando tu token `ads_read`.
2. Expón hacia tu agente un token Sanctum de **solo lectura** (rol `admin` en contexto maestro) para consultar:

```http
GET /api/central/saas/growth/mcp/snapshot?from=2026-12-01&to=2026-12-31&limit=100
Authorization: Bearer <SANCTUM_TOKEN_SOLO_LECTURA>
Accept: application/json
```

Ese endpoint devuelve en una sola respuesta:
- `summary`: gasto acumulado, gasto diario promedio, conversaciones, `cpl_usd`, `leads_meta_ads_count`, `paid_pharmacies_count` (`saas_leads` con `source = 'meta_ads'` y `status = 'cliente'`) y `cac_usd`.
- `scorecard_weekly`: desglose semanal ISO de gasto, conversaciones y CPL.
- `rolling_forecast`: proyección de cierre según el ritmo diario real.
- `top_ads`: ranking de anuncios/videos ordenado por conversaciones y menor costo por conversación.
- `daily_rows`: registros diarios granulares de `saas_meta_ad_metrics`.

---

## 4. Hoja de ruta multi-tenant: OAuth ("Conectar con Facebook")

La arquitectura actual ya está desacoplada para habilitar Meta Ads por inquilino sin reescribir `MetaAdsSyncService` ni `MetaMcpClientService`:

1. **DTO desacoplado:** Ambos servicios reciben `MetaIntegrationCredentials` (inmutable) como parámetro y no dependen de `.env` ni de un modelo central específico.
2. **Esquema reutilizable:** La tabla `saas_meta_integrations` incluye `owner_scope` (`'central'` o `'tenant'`) y `tenant_id` nullable; puede replicarse directamente en `database/migrations/tenant/` cuando se abra el módulo a inquilinos.
3. **Flujo OAuth futuro:**
   - Configurar `META_APP_ID` y `META_APP_SECRET` en `config/meta_ads.php` (`meta_ads.oauth`).
   - Implementar un botón **"Conectar con Facebook"** en la UI del tenant solicitando únicamente el scope `ads_read`.
   - En el callback OAuth, intercambiar el `code` por un Long-Lived User Token, listar las cuentas publicitarias del cliente (`GET /me/adaccounts`) para que elija su `ad_account_id`, y guardar ambos encriptados en `saas_meta_integrations` con `owner_scope = 'tenant'` y `tenant_id`.
   - Programar la sincronización por tenant inyectando el DTO `MetaIntegrationCredentials` correspondiente a cada conexión activa.
