# Vista: Gestión de Lotes (`/lot/list`)

## 1. Propósito, ruta exacta y acceso
- **Ruta SPA:** `/lot/list` (nombre de ruta: `lot-list`, componente: `resources/js/pages/lot/list.vue`).
- **Propósito:** consultar, filtrar, crear, ajustar, auditar historial sanitario y exportar lotes de inventario, alternando entre **Vista Agrupada por Producto** y **Vista Plana FEFO** (First Expired, First Out).
- **Bloqueo por vertical (`resources/js/plugins/1.router/index.js` + `LotController::ensureLotsEnabled`):**
  - Deshabilitado y bloqueado (`403 El módulo de lotes está deshabilitado para esta vertical.` en backend y redirección en frontend) cuando `enable_lots === false`, `business_type === 'sports_rental'` o `business_type === 'saas_admin'` (excepto en contexto Master).
- **Permiso de menú en router:** si el usuario no es `Admin` y `role.menu_permissions` es un arreglo que **no incluye** `'lot-list'`, el router redirige a la ruta de inicio.
- **Autorización backend (`routes/api.php` + `ProductLotPolicy`):**
  - Listado, KPIs, proveedores disponibles, historial sanitario (`GET /product-lots`, `GET /product-lots/kpis`, `GET /product-lots/available-suppliers`, `GET /product-lots/{product_lot}/status-logs`): `products.view`.
  - Crear lote (`POST /product-lots`): `products.create` o `products.edit`.
  - Editar / ajuste por lote (`PUT/PATCH /product-lots/{product_lot}`, `POST /product-lots/batch-update`): `products.edit`.
  - Limpiar lotes en cero / eliminar (`DELETE /product-lots/clean-zero-quantity`, `DELETE /product-lots/{product_lot}`): `products.delete`.
  - Exportar (`GET /product-lots/export`): `products.export`.
- **Prerequisitos de entorno:** sesión autenticada con permiso `lot-list`, vertical con lotes habilitados (`enable_lots !== false`).

## 2. Diferencias por vertical y por permisos internos
### Por vertical (`useBrandingStore` / `useProductFormatting`)
| Elemento | `pharmacy` | `restaurant` | `minimarket` | `sports_rental` / `saas_admin` |
|---|---|---|---|---|
| Acceso a la vista | Permitido | Permitido | Permitido | **Bloqueado** (redirige / `403`) |
| KPI `Sin Ubicación` | Visible si `showLocations` | Visible si `showLocations` | **Oculto** (`!isMiniMarket`) | N/A |
| Columna y filtro `Ubicación` | Visible si `showLocations` | Visible si `showLocations` | **Oculto** (asigna `"LOCAL"` automático al guardar) | N/A |
| Filtro `Origen` | Visible | Oculto | Oculto | N/A |
| Filtro `Cadena de Frío` y badge `Frío` | Visible | Visible | Oculto | N/A |
| Filtro `Psicotrópicos`, badge `PSI` y nombre ámbar | Visible | Oculto | Oculto | N/A |
| Badges `(G)` y `(COL)` | Visible | Oculto | Oculto | N/A |
| Filtro `Sub-recetas / Preparaciones` (`Solo Insumos`, `Solo Sub-recetas`, `Todos`) | Oculto | Visible si `enable_sub_recipes` | Oculto | N/A |
| Formato de cantidad | Unidades/decimales | `formatPrimaryStock` + subtexto secundario (`formatSecondaryStock`) | Unidades/decimales | N/A |
| Selector de `Variante` en `ProductLotDialog` | Oculto | Oculto | Visible si producto tiene variantes | N/A |
| Selector de `Variante` en `LotDistributionModal` | Si `enable_variations` y tiene variantes | Si `enable_variations` y tiene variantes | Visible si tiene variantes | N/A |

### Por permisos granulares dentro de la pantalla
- `products.create` o `products.edit`: muestra botón `Añadir Lote` en cabecera y estado vacío.
- `products.edit`: muestra columna/botón `Ajustar Lotes` (`Crear Lote` si stock es 0) y menú rápido `Resolver lote vencido` en vista FEFO.
- `products.delete` o `isAdmin`: muestra botón redondo `Limpiar Lotes en Cero` (`tabler-trash-x`).
- `products.view_cost`: habilita envío y visualización de `unit_cost` en `ProductLotDialog` (si es `false`, se elimina `unit_cost` del payload antes de enviar).
- `products.export`: muestra botón de exportación en cabecera.

## 3. Elementos de la pantalla (uno por uno)
### KPIs clicables superiores (`list.vue` ← `GET /product-lots/kpis`)
Todos calculados sobre lotes de productos no eliminados y no pendientes de aprobación (`is_pending_approval = false`).
| Tarjeta | Cálculo exacto backend | Color / Icono | Filtro que aplica al hacer clic |
|---|---|---|---|
| **Lotes Activos** | `quantity > 0` AND `status = 'available'` AND (`expiration_date IS NULL` OR `>= hoy`) | `success` / `tabler-packages` | `status = 'active'`, `hasStock = true` |
| **Por Vencer** | `quantity > 0` AND `expiration_date` entre `hoy` y `+90d` (subtítulo `≤ 30 días` con `expiring_30`) | `warning` / `tabler-calendar-time` | Cambia a vista `fefo`, `startDate = hoy`, `endDate = +90d`, `hasStock = true` |
| **Vencidos con Stock** | `quantity > 0` AND (`status = 'expired'` OR `expiration_date < hoy`) | `error` / `tabler-calendar-off` | Cambia a vista `fefo`, `status = 'expired_date'`, `hasStock = true` |
| **Bloqueados** | `quantity > 0` AND `status IN ('quarantine', 'recalled')` | `warning` / `tabler-alert-triangle` | Cambia a vista `fefo`, `status = 'blocked'`, `hasStock = true` |
| **Sin Ubicación** | `quantity > 0` AND `TRIM(COALESCE(location, '')) = ''` (oculto en `minimarket` o sin ubicaciones) | `info` / `tabler-map-pin-off` | Cambia a vista `fefo`, `location = 'without_location'`, `hasStock = true` |

Al volver a hacer clic en la tarjeta activa, limpia los filtros y regresa al estado base.

### Filtros, buscadores y ordenamientos (`ProductsLotsFilters.vue`)
Sincronizados con la URL (`view`, `page`, `perPage`, `sortBy`, `orderBy`, `q`, `lab`, `origin`, `stock`, `status`, `location`, `cold`, `psy`, `sub`, `start`, `end`, `strict`). Debounce 300ms.
- **Buscador:** `Lote, Producto, Proveedor...` (en vista agrupada también busca por principio activo, código de barras, ID y laboratorio con `include_lot_search = 1`).
- **Checkbox `Estricta`:** en MySQL usa `REGEXP` con límites de palabra; en búsqueda normal divide por palabras y aplica `LIKE`.
- **Estado Stock:** `Con Stock` (`true`, **por defecto**), `Sin Stock` (`false`), o vacío (`all`).
- **Estado del Lote:** `available` (`Disponible`), `quarantine` (`Cuarentena`), `recalled` (`Retirado`), `expired` (`Vencido`), `active` (`Activos vigentes`), `blocked` (`Bloqueados: Cuarentena/Retirado`), `expired_date` (`Vencidos con stock por fecha superada`).
- **Filtros adicionales:** `Laboratorio / Marca`, `Origen` (farmacia), `Ubicación` (incluye `Sin ubicación`), `Cadena de Frío` (farmacia/restaurante), `Psicotrópicos` (farmacia), `Tipo de ítem / Sub-recetas` (restaurante con sub-recetas), `Fecha Inicial` / `Fecha Final` (vencimiento).
- **Ordenamientos:** `Más Recientes`, `Más Antiguos`, `Mayor Cantidad`, `Menor Cantidad`, `Pronto a Vencer` (default en `fefo`), `Producto A-Z` (default en `grouped`), `Producto Z-A`. Se guarda en `localStorage` (`product_lots_sort_filter_user_{id}`), pero la URL tiene prioridad.

### Tablas / listados
1. **Vista Agrupada por Producto (`ProductLotsTable.vue`, `viewMode === 'grouped'`, endpoint `GET /products`):**
   - Columnas: `ID` (enlace a `/inventory/traceability?q={id}`), `PRODUCTO` (foto opcional, nombre, badges `PSI`/`Frío`/`(G)`/`(COL)`, principio activo/presentación, laboratorio), `EXP.` (semáforo: rojo `EXPIRADO`, ámbar `<=90d`, verde `>90d`, gris `Sin venc.`/`N/A`; prioriza lotes disponibles positivos), `STOCK` (chip con menú hover de desglose de lotes agrupados por `lot_number|expiration_date|location|status`, muestra motivo y alerta si hay lotes bloqueados), `Acciones` (si `canEdit`).
2. **Vista Plana FEFO (`ProductLotsFlatTable.vue`, `viewMode === 'fefo'`, endpoint `GET /product-lots`):**
   - Columnas: `ID`, `PRODUCTO` (+ badge de variante si existe), `LOTE`, `UBICACIÓN` (si aplica), `EXP. (FEFO)`, `ESTADO` (chip de estado + icono tooltip si tiene `status_reason`; si está `available` con fecha superada muestra chip rojo sólido `Vencido (Fecha superada)`), `STOCK LOTE` (rojo `<=0`, ámbar `<=5`, verde `>5`), `Acciones`.

Densidad (`compact` / `comfortable`) guardada en `localStorage` (`product_lots_table_density`). Paginación por defecto: `10` ítems.

## 4. Botones, Acciones y Modales (exhaustivo)
### Botones de cabecera (`ProductsLotsFilters.vue`)
- **Selector segmentado de vista (`Por producto` | `Por lote`):** reinicia página a 1 y cambia orden por defecto (`name asc` vs `expiration_date asc`).
- **Ordenar / Filtros / Exportar / Limpiar:** botones discretos con barra Quiet UI.
- **Menú `⋮` (`Más acciones`):** alterna densidad (`compact` ↔ `comfortable`) y, si `canDelete || isAdmin`, permite ejecutar **Limpiar lotes en cero** (`DELETE /product-lots/clean-zero-quantity`). Elimina **únicamente** lotes con cantidad `0` sin historial auditable en Kardex ni ventas. **Irreversible**.
- **Nuevo lote** (`canCreate || canEdit`): botón primario sólido que carga proveedores (`GET /product-lots/available-suppliers`) y abre el side-drawer `ProductLotDialog.vue`.

### Acciones por fila
- **En Vista Agrupada (`Por producto`):** `Ajustar lotes` / `Crear lote` (`tabler-adjustments-horizontal`, `canEdit`). La trazabilidad se abre haciendo clic directo en el `ID`.
  - Si `stock_calculado <= 0` y `blocked_stock <= 0`, abre `ProductLotDialog.vue` con el producto preseleccionado.
  - En caso contrario, abre `LotDistributionModal.vue`.
- **En Vista FEFO (`Por lote`):**
  - `Ajustar lotes` (`tabler-adjustments-horizontal`, `canEdit`): consulta `GET /lots/product/{product_id}` y abre el side-drawer `LotDistributionModal.vue`.
  - Menú contextual `⋮`: `Historial sanitario` (`LotStatusHistoryDialog.vue`) y, si `canEdit` y el lote está `available` con fecha superada, acciones rápidas `Marcar como vencido` (`expired`) o `Pasar a cuarentena` (`quarantine`) → `PUT /product-lots/{id}`.

### Modal: `ProductLotDialog.vue` (Crear Lote)
- **Campos:**
  - `product_id` (obligatorio, búsqueda remota debounced en `GET /products/autocomplete`; precargado si viene de botón fila). Al seleccionar producto consulta automáticamente `GET /products/{id}/next-lot-number` para sugerir número de lote.
  - `product_variant_id` (opcional; visible en `minimarket` cuando el producto tiene variantes).
  - `lot_number` (string, max 255; autocompletado si el usuario no lo edita).
  - `expiration_date` (fecha `YYYY-MM-DD`, opcional) + checkbox `Sin vencimiento (No perecedero)` que deshabilita y limpia la fecha.
  - `quantity` (numérico, **obligatorio `> 0`**, validado por `ValidateLotQuantity`).
  - `unit_cost` (numérico `>= 0`; oculto/eliminado del payload si `!canViewCost`).
  - `location` (opcional en backend; oculto en `minimarket` donde envía `"LOCAL"`).
  - `supplier_id` (opcional).
  - `status` (`available`, `quarantine`, `recalled`, `expired`) + `status_reason` (max 255; enviado como `null` si `status === 'available'`).
- **Al guardar:** `POST /product-lots`. Toda alta física de lote se registra en Kardex. Recarga listado y KPIs.

### Modal: `LotDistributionModal.vue` (Ajuste / Distribución de Lotes)
- Carga lotes frescos desde `GET /lots/product/{product_id}` al abrirse.
- **Indicadores en tiempo real:** stock actual total, stock físico distribuido, stock disponible (ATP, `status = available`), stock bloqueado (`status != available`) y **discrepancia** (`objetivo - distribuido`).
- **Acciones internas:**
  - Editar `lot_number`, `expiration_date`, `location`, `product_variant_id` (si aplica), `quantity`, `status` y `status_reason`.
  - Escanear número de lote con cámara (`BarcodeScannerDialog.vue`).
  - `Añadir nuevo lote` (crea fila temporal `isNew`).
  - Limpiar cantidad de un lote a `0`.
  - Switch `is_physical_adjustment` (*Ajuste físico*): permite guardar con discrepancia distinta de `0`, pero exige `adjustment_reason` obligatorio para registrar el ajuste en Kardex.
- **Validaciones antes de guardar:**
  - Todo lote mostrado con cantidad `> 0` requiere `lot_number` (y `location` si `!hideLocationField`).
  - Si `!is_physical_adjustment`, la discrepancia debe ser `0` (tolerancia `0.0001`).
  - Si `is_physical_adjustment`, `adjustment_reason` es obligatorio.
- **Al guardar:** `POST /product-lots/batch-update` enviando `updatedLots`, `newLots`, `is_physical_adjustment` y `adjustment_reason`. Recarga listado y KPIs.

### Modal: `LotStatusHistoryDialog.vue` (Historial Sanitario)
- Consulta `GET /product-lots/{id}/status-logs`.
- Muestra resumen (`N° de Lote`, `Estado actual`, `Factura origen` si existe) y tabla cronológica con `Fecha`, `Transición` (`old_status → new_status`), `Stock` (`quantity_snapshot`), `Usuario` y `Motivo`.
- Si no hay registros, muestra estado vacío *"Sin cambios de estado registrados"*.

## 5. Reglas de negocio, estados y mensajes de error
- **Enum `ProductLotStatusEnum`:** únicamente `available` (Disponible — vendible en POS), `quarantine` (Cuarentena), `recalled` (Retirado), `expired` (Vencido).
- **Lotes en `available` con fecha superada:** no se convierten solos; se destacan en rojo sólido `Vencido (Fecha superada)` y ofrecen acción rápida para pasarlos a `expired` o `quarantine`.
- **Cantidad al crear:** `StoreLotRequest` exige `quantity > 0` (*"La cantidad del lote debe ser mayor a 0."*).
- **Limpieza de lotes en cero:** protege lotes con historial auditable en Kardex, ventas, vencimientos o trazabilidad. Si ninguno pudo eliminarse, devuelve error con detalle por producto.
- **Módulo deshabilitado por vertical:** `403 El módulo de lotes está deshabilitado para esta vertical.`
- **Bloqueo de ajuste (`LotDistributionModal`):**
  - *"Todos los lotes mostrados deben tener número de lote y ubicación asignada."*
  - *"Asegúrese de que la diferencia sea 0 para guardar."*
  - *"Ingrese el motivo del ajuste físico para el Kardex."*

## 6. Preguntas frecuentes / Resolución rápida
- **¿Por qué no veo lotes con stock 0 al entrar?** El filtro `Estado Stock` viene por defecto en `Con Stock`. Cámbialo a vacío (`Todos`) o `Sin Stock` en filtros avanzados.
- **¿Cuál es la diferencia entre Vista Agrupada y Vista FEFO?** Agrupada muestra 1 fila por producto con su stock total y desglose en tooltip; FEFO muestra 1 fila por lote ordenado por fecha de vencimiento ascendente.
- **¿Por qué no desapareció un lote en 0 tras usar "Limpiar Lotes en Cero"?** Porque tiene historial auditable (Kardex, ventas, vencimientos o trazabilidad) y el sistema lo protege.
- **¿Por qué me pide motivo en Ajustar Lotes?** Activaste `Ajuste físico`, que altera el stock total y exige justificación para el Kardex.
- **¿Por qué al dar clic en Ajustar Lotes se abre "Crear Nuevo Lote"?** Porque el producto no tiene ningún lote con existencia (ni disponible ni bloqueado).

## 7. Cuándo derivar a Soporte Real
- Errores HTTP `500` al crear/actualizar lotes, limpiar lotes en cero o exportar reportes.
- Bloqueo `403` o redirección al entrar a `/lot/list` (permiso `lot-list` faltante en el rol o `enable_lots` desactivado).
- Transferencia de referencias o error de clave foránea al fusionar/limpiar lotes (`Error al transferir referencias del lote ID ...`).
- Inconsistencias entre el stock mostrado en `ProductLotsTable` / `ProductLotsFlatTable` y el historial de Kardex.
