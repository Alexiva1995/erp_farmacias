# Vista: Catálogo de Productos (`/inventory/products`)

## 1. Propósito, ruta exacta y acceso
- **Ruta SPA:** `/inventory/products` (nombre de ruta: `inventory-products`, componente: `resources/js/pages/inventory/products/index.vue`).
- **Modo reutilizable:** la misma vista opera en modo `master` cuando se monta bajo `/master` (`isMaster = true` o `route.path.startsWith('/master')`), enviando la cabecera `X-Master-Catalog-Context: 1`.
- **Propósito:** gestionar el catálogo maestro de productos (o insumos/planes según vertical): consultar KPIs, filtrar/ordenar/buscar, crear, editar, ver analítica/estadísticas, activar/inhabilitar para e-commerce, marcar favoritos, fusionar duplicados, eliminar (SoftDeletes) y restaurar registros, imprimir habladores PDF y exportar.
- **Autorización backend (`routes/api.php` + `ProductPolicy` + `ProductPermissionService`):**
  - Listado y KPIs (`GET /products`, `GET /products/kpis`): `can:viewAny,App\Models\Product` (`products.view`).
  - Ver ficha/stock/stats/historial/regulatorio (`GET /products/{product}/...`): `products.view`.
  - Rentabilidad (`GET /products/{product}/profitability`): `products.view` + `products.view_cost`.
  - Crear (`POST /products`, `POST /products/demo-sync-from-master`): `products.create`.
  - Editar (`PUT /products/{product}`): `products.edit` o `products.edit_price`.
  - Toggle activo/escaso/favorito/desasignar grupo: `products.edit`.
  - Eliminar/restaurar (`DELETE /products/{product}`, `POST /products/{id}/restore`): `products.delete`.
  - Fusionar (`POST /products/merge`): `products.merge`.
  - Exportar (`GET /products/export`): `products.export`.
  - Acciones masivas (`POST /products/bulk-actions`): `products.delete` si `action = delete`, `products.edit` para el resto.
- **Matriz de capacidades por rol (`config/product_permissions.php`):**
  - `1` (Admin) y `4` (Administrador): todas (`view`, `view_price`, `create`, `edit`, `edit_price`, `view_cost`, `delete`, `merge`, `export`).
  - `2` (Supervisor): `view`, `view_price`, `create`, `edit`, `export`.
  - `3` (Empleado/Vendedor), `7` (Telemarketing), `8` (Cobranzas y Crédito): `view`, `view_price`.
  - `5` (Contador): `view`, `view_price`, `view_cost`, `export`.
  - `6` (Asesor Comercial): `view`, `view_price`, `export`.
  - `9` (Almacén y Despacho): `view`, `view_price`, `edit`, `export`.
- **Prerequisitos de entorno:** sesión autenticada, configuración global cargada desde `brandingStore.fetchSettings()` y tasas de cambio desde `brandingStore.fetchExchangeRates()`. En tenant `demo.*` aparece el botón de sincronización desde Master.

## 2. Diferencias por vertical y por permisos internos
### Por vertical (`useBrandingStore` / `useProductFormatting`)
| Elemento | `pharmacy` | `restaurant` | `minimarket` | `sports_rental` | `saas_admin` |
|---|---|---|---|---|---|
| Barra de KPIs | Visible (según `showStock`/`showExpirations`/`canViewCost`) | Visible | Visible | Visible | **Oculta** (`!isSaasAdmin`) |
| Columna `Laboratorio / Marca` (subtexto en Nombre) | `laboratory.name` + `active_ingredient` | `laboratory.name` + `presentation (unit_of_measure)` | `category.name` | `laboratory.name` | `category.name` |
| Badges en Nombre | `(G)`, `(COL)`, `(UNIF)`, icono copo de nieve (`Cadena de Frío`), chip fracción (`fraction_unit_name`) | `(G)`, icono copo de nieve (`Refrigerado / Congelado`) | `(G)`, icono copo de nieve (`Refrigerado / Nevera`) | `(G)` | `(G)` |
| Nombre en ámbar | Si `psychotropic` es true | No | No | No | No |
| Favorito (corazón) | Visible si `enable_favorites` y `canEdit` | Oculto | Visible si `enable_favorites` y `canEdit` | Oculto | Oculto |
| Filtro `Grupo` | Visible si `enable_groups !== false` | Oculto | Oculto | Oculto | Oculto |
| Filtro `Origen` | Visible si campo `origin_id` activo | Oculto | Oculto | Oculto | Oculto |
| Filtro `Laboratorio` / `Proveedor` | Visible | Visible | Visible | Visible | Ocultos |
| Filtro `Solo Crónicos` | Visible | Oculto | Oculto | Oculto | Oculto |
| Chips rápidos | Bajo Reorden, Psicotrópico, Cadena de Frío, Por vencer, Sin Stock, Sin venta 90d | Bajo Reorden, Refrigerado, Sin Stock, Sin consumo 90d | Bajo Reorden, Refrigerado, Por vencer, Sin Stock, Sin venta 90d | Bajo Reorden, Sin Stock, Sin venta 90d | Bajo Reorden (si `showStock`), Sin Stock, Sin venta 90d |
| Botón `Tipo de ítem` (NO PVP / PVP) y `Refrigerado` en barra masiva | Ocultos (tiene menú `Reglas`: Cadena de Frío y Excluir de Promos) | Visibles | Solo `Refrigerado / Nevera` | Ocultos | Ocultos |
| Pestañas en `ProductStatsDialog` | `Resumen`, `Competencia` (si tiene grupo/series), `Lotes y Reglas` (con bloque regulatorio/psicotrópicos), `Precios` (con rentabilidad y comparativo droguerías si `canViewCost`) | `Resumen`, `Competencia`, `Lotes y Reglas`, `Precios`, `Platos` | `Resumen`, `Lotes y Reglas` (si aplica), `Precios` | `Resumen`, `Precios` | `Resumen`, `Precios` |
| Layout en `ProductEditDialog` | Compra por bulto/empaque y venta fraccionada; switches Novaventa, Psicotrópico, Cadena de Frío, COL, Redundante, Unificado, Crónico, Excluir de Promos | Modo compacto de precios/costos + toggle `Insumo / P.V.P.` + sección `Proveedores del Producto` | Switch `Refrigerado / Nevera` | Etiqueta `Tallas y Variantes` en pestaña de variaciones | Título `Configuración del Plan y Precios` |

### Por permisos granulares dentro de la pantalla
- `products.create`: muestra botón `Añadir Producto` y botón rápido `Crear '...'` / `Crear producto con código ...` en estado vacío cuando hay término de búsqueda.
- `products.edit`: muestra checkboxes de selección, acciones masivas de edición, icono de favorito, botón `power` (e-commerce).
- `products.edit` o `products.edit_price`: muestra icono `Editar` por fila.
- `products.edit_price`: habilita edición de `unit_cost`, `sale_price`, `iva`, `no_pvp`, `fraction_sale_price`. Sin él, el backend **descarta** campos financieros al guardar (`StoreProductRequest` / `UpdateProductRequest`) y la UI muestra alerta informativa: *"No tienes permiso para asignar precios o costos. El producto se creará pendiente de precio en Productos Incompletos."*
- `products.view_cost`: muestra KPI `Valor Inventario`, columna `Costo`, alerta de venta a pérdida (`P.V.P ≤ Costo`), y bloque de rentabilidad en `ProductStatsDialog`. `ProductResource` oculta `unit_cost` y anula `purchase_cost` y `profitability` cuando es `false`.
- `products.view_price`: muestra columna `P.V.P`, botón `Habladores` en barra masiva y pestaña `Precios`. `ProductResource` devuelve `null` en `sale_price`, `designated_price`, `designated_price_cop`, `price_cop`, `price_bs`, `fraction_sale_price` cuando es `false`.
- `products.merge`: muestra icono `Fusionar` (en modo `products` requiere además `settings.enable_merge`).
- `products.delete`: muestra icono `Eliminar` por fila, icono `Restaurar` (solo cuando filtro `Tipo = eliminados`), botón masivo `Eliminar`.
- `products.export`: muestra botón de exportación en cabecera.

## 3. Elementos de la pantalla (uno por uno)
### KPIs / tarjetas superiores (`ProductKpiBar.vue`)
Ocultos en modo `master` y en vertical `saas_admin`. Datos desde `GET /products/kpis`.
| Tarjeta | Campo | Color / Icono | Interacción al clic |
|---|---|---|---|
| **SKUs Activos** | `active_skus` | `primary` / `tabler-packages` | Limpia `hasStock`, `low_reorder`, `productType` y ordena por `name asc` |
| **Agotados** | `out_of_stock` | `error` / `tabler-package-off` | Alterna filtro `hasStock = false` |
| **Por Vencer (<60d)** | `expiring_soon` | `warning` / `tabler-calendar-exclamation` | Solo si `showExpirations`. Alterna orden `next_expiration asc` |
| **Bajo Reorden** | `low_reorder` | `info` / `tabler-alert-circle` | Solo si `showStock`. Alterna filtro `low_reorder = 1` |
| **Valor Inventario** | `inventory_value` | `success` / `tabler-currency-dollar` | Solo si `canViewCost` y valor no nulo. **No clicable** |

### Filtros, buscadores y ordenamientos (`ProductFilters.vue`)
Todos los filtros se sincronizan con la URL (`route.query`) y hacen debounce de 300ms reiniciando `page = 1`.
- **Buscador principal:** busca por ID, Producto, Principio Activo (farmacia) o Código de Barras.
- **Checkbox `Estricta` (`isStrictSearch`):** activa coincidencia exacta/estricta.
- **Chips rápidos (1 clic):** `Bajo Reorden`, `Psicotrópico` (farmacia), `Cadena de Frío` / `Refrigerado` (farmacia/restaurante/minimarket), `Por vencer` (rango hoy → +90 días; farmacia/minimarket con lotes y vencimientos activos), `Sin Stock` (`hasStock = false`), `Sin venta 90d` / `Sin consumo 90d` (`no_sales_days = 90`).
- **Filtros avanzados (3 bloques):**
  1. *Clasificación:* `Laboratorio / Marca` (búsqueda remota), `Categoría`, `Grupo` (búsqueda remota, no restaurante/minimarket/sports/saas), `Origen` (solo farmacia/config), `Proveedor` (no saas).
  2. *Reglas y Estado:* `Tipo` (`redundantes`, `col`, `iva`, `exento`, `novaventa`, `eliminados`, `pvp`, `ingredients`, `mixed`), `Estado Stock` (`Con Stock` / `Sin Stock`), `Estado E-commerce` (`1` Activos / `0` Inactivos), `Ubicación` (si `enable_locations !== false` y hay ubicaciones), `Solo Crónicos` (farmacia).
  3. *Fechas de Vencimiento:* `Fecha Inicial` y `Fecha Final` (`YYYY-MM-DD`, si lotes y vencimientos activos).
- **Ordenamientos (`sortOptions`):**
  - Modo `products`: `Precio mayor`, `Precio Menor`, `Más Vendidos`, `Mayor Cantidad` / `Menor Cantidad` (si `enable_stock_control !== false`), `Pronto a Vencer` (si `enable_expirations` y `enable_lots`). Se persiste en `localStorage` (`product_sort_filter_user_{id}`).
  - Modo `master`: `Nombre (A-Z)`, `Nombre (Z-A)`, `ID Mayor`, `ID Menor`.
- **Atajos de teclado:** `/` o `F2` enfoca y selecciona el buscador (si no hay diálogo abierto ni foco en input); `Esc` limpia el texto del buscador.

### Tabla / listado (`ProductTable.vue` y móvil `ProductMobileCard.vue`)
Paginación de servidor (`10, 25, 50, 100` por página; por defecto `25`). Densidad (`compact` / `comfortable`) guardada en `localStorage` (`products_table_density`).
| Columna | Campo | Formato / Badges / Comportamiento |
|---|---|---|
| Selección | checkbox | Visible si `(mode === 'products' && (canEdit || canDelete)) || isMasterMode` |
| **ID** | `id` | Enlace en nueva pestaña a `/inventory/traceability?q={id}` (texto plano en modo `master`) |
| **Producto** | `name` | Foto opcional (`show_product_photos`, clic abre preview), corazón favorito opcional, nombre en mayúsculas + badges `(G)`, `(COL)`, `(UNIF)`, icono frío, chip fracción. Sublínea: principio activo o presentación, laboratorio/categoría, código de barras **clicable para copiar** (`+N` si hay códigos alternos), ubicaciones (`📍`), chip `N variantes` con menú hover de stock por variante |
| **Exp.** | `next_expiration` | Oculta si `!showExpirations`. Color: rojo (`<=60d`), ámbar (`<=180d`), verde (`>180d`) |
| **STOCK** | `stock_calculado` | Oculta si `!showStock`. Chip con color según stock; menú hover con desglose de lotes agrupados (`getMergedLots`). Subtexto secundario en restaurante. Chip `Reorden` (`warning`) si `stock_calculado <= reorder_point` |
| **Costo** | `unit_cost` | Solo `canViewCost` (oculta en `< lg`). En restaurante muestra `x paq (...)` o `x {unit}` |
| **P.V.P** | `sale_price` | Solo `canViewPrice`. Si `no_pvp` muestra chip `Insumo`. Si `P.V.P <= Costo` muestra icono alerta roja `tabler-alert-triangle` (*Venta a pérdida*). Subtexto `IVA INC.` si `iva == 1` |
| **Acciones** | — | Botones por fila (ver sección 4) |

En modo `master`, las columnas cambian a: `ID`, `Producto`, `Sucursales` (chip con menú de stock por sucursal), `Proveedores` (chip con menú de stock por proveedor), `Acciones`.
**Estado vacío:** muestra `AppEmptyState` y, si hay búsqueda y `canCreate`, botón para crear el producto prellenando el código de barras (si son `>=4` dígitos) o el nombre.

## 4. Botones, Acciones y Modales (exhaustivo)
### Botones de cabecera (`ProductFilters.vue`)
- **Estado de Normalización** (`master`): emite `open-normalization`.
- **Actualizar y Homologar Tenants** (`master`): emite `consolidate-homologate`.
- **Densidad Tabla**: alterna `compact` ↔ `comfortable`.
- **Actualizar Productos desde Master (Demo)** (solo hostname `demo.*`): confirmación `SweetAlert` → `POST /products/demo-sync-from-master`.
- **Inhabilitar / Habilitar Seleccionados** (`canEdit`, `enable_bulk_toggle_active !== false`): confirmación → `POST /products/bulk-actions` (`action: toggle-active`).
- **Eliminar Seleccionados** (`canDelete`): alerta con conteo y aviso si alguno tiene stock positivo → `POST /products/bulk-actions` (`action: delete`, SoftDelete).
- **Exportar** (`canExport`): `GET /products/export?format=...` con filtros activos.
- **Añadir Producto** (`canCreate`): abre `ProductEditDialog` vacío.

### Acciones por fila (`ProductTable.vue`)
- **Power (E-commerce)** (`canEdit`, `enable_ecommerce_toggle !== false`, `!no_pvp`): `POST /products/{id}/toggle-active`.
- **Ver Estadísticas** (`tabler-eye`): abre `ProductStatsDialog`.
- **Editar** (`canEdit || canEditPrice`): abre `ProductEditDialog`.
- **Restaurar** (solo filtro `eliminados` + `canDelete`): confirmación → `POST /products/{id}/restore`.
- **Fusionar** (`canMerge` + `enable_merge` en `products` o siempre en `master`): abre `ProductMergeDialog`.
- **Eliminar** (`canDelete`): confirmación con advertencia si `stock_calculado > 0` → `DELETE /products/{id}` (SoftDelete).

### Barra flotante de acciones masivas (`ProductBulkActionsBar.vue`)
Se muestra al seleccionar `>=1` filas en modo `products` (si `canEdit || canDelete || canViewPrice`).
- **Habladores** (`canViewPrice`): genera PDF (`POST /products/shelf-labels`) en `Hoja Carta (3 col.)` (`letter`) o `Térmico 80mm` (`thermal`). Excluye insumos `no_pvp`.
- **Categoría** (`canEdit`): `change-category`.
- **Laboratorio / Marca** (`canEdit`, no `saas_admin`): `change-laboratory`.
- **Grupo** (`canEdit`, no `saas_admin`, `enable_groups !== false`): `change-group` o `null` (desasignar).
- **E-commerce** (`canEdit`, `enable_ecommerce_toggle !== false`): `set-active` (`true`/`false`).
- **Reglas Farmacia** (`canEdit`, `isPharmacy`): `set-cold-chain` (`true`/`false`) y `set-exclude-promotions` (`true`/`false`).
- **Tipo de ítem / Refrigerado** (`canEdit`, `isRestaurant`): `set-no-pvp` y `set-cold-chain`.
- **Refrigerado / Nevera** (`canEdit`, `isMiniMarket`): `set-cold-chain`.
- **Eliminar** (`canDelete`): confirmación → `POST /products/bulk-actions` (`action: delete`).

### Modal: `ProductEditDialog.vue` (Crear / Editar Producto)
- **Paso previo al crear (`ProductBarcodeGate.vue`):** permite escanear/escribir código de barras (`>=3` chars, Enter automático) para consultar inventario local y Catálogo Maestro (`/catalog/master-lookup`). Estados: `found_local` (ofrece editar el existente), `found_master` (precarga datos), `not_found` (continúa como nuevo), `error` (permite reintentar o continuar manual). Incluye botón `Continuar sin código de barras`.
- **Pestañas internas:**
  - `Tab 0 — General` (`ProductEditGeneralTab.vue`): datos básicos, laboratorio (botón `+` abre sub-modal `ProductCreateLaboratoryDialog.vue` → `POST /laboratories`), categoría, origen, códigos de barras alternos (hasta 15, sin repetir con el principal ni otros productos), imagen con `ImageCropperDialog.vue` y vista previa e-commerce (`ProductEcommercePreviewDialog.vue`).
  - `Tab 1 — Inventario / Costos / Reglas` (`ProductEditInventoryTab.vue`, oculta en `master` y al crear en farmacia si aplica layout):
    - **Campos financieros:** `unit_cost`, `sale_price` (oculto si `no_pvp`), `iva` (boolean), `no_pvp` (toggle Insumo/PVP en restaurante). Al crear: `initial_stock`, `initial_lot_number` y `initial_expiration_date` (si `initial_stock > 0`).
    - **Cálculos en tiempo real:** `purchase_cost = unit_cost * units_per_inner_pack`, `recipeUnitCost = unit_cost / presentation` (restaurante), `liveMargin = (sale_price - unit_cost) / sale_price * 100` (alerta roja si `sale_price <= unit_cost`), `suggestedFractionPrice = sale_price / fractions_per_box`, `unitChainSummary` (`1 Bulto = X und base = Y fracciones`).
    - **Umbrales:** `min_stock`, `reorder_point`, `max_stock` (validado `max_stock >= min_stock`).
    - **Switches:** `is_novaventa`, `psychotropic`, `requires_cold_chain`, `is_colombian_origin`, `is_scarce` (Redundante), `is_unified_group`, `is_chronic` (+ `treatment_duration_days` 1..365), `exclude_from_promotions`.
    - **Empaque y fracción (farmacia):** `purchase_unit_name`, `units_per_inner_pack` (`>=2`), `allow_fractional_sale`, `fraction_unit_name` (requerido si `allow_fractional_sale`), `fractions_per_box` (`2..1000`, requerido si `allow_fractional_sale`), `fraction_sale_price`.
  - `Tab 3 — Variantes` (`ProductEditVariationsTab.vue`, si `enable_variations` y `!isMaster`): tipo (`shade`, `size`, `volume`, `presentation`, `flavor`), valor, código de barras, `color_hex` (`#RRGGBB`), `initial_stock` (nueva) / `stock` (existente), foto (cropper), `price_modifier`, `sku`. **No permite eliminar variante existente con stock > 0**.
  - `Tab 2 — Relaciones` (`ProductEditRelationsTab.vue`): asignación/remoción de grupo maestro (`enable_groups`), `supplier_ids` múltiple (restaurante) y tabla de otros productos en el mismo grupo.
- **Validaciones clave backend (`StoreProductRequest` / `UpdateProductRequest`):** `name`, `active_ingredient` (requerido en farmacia al crear si está habilitado), `laboratory_id`, `category_id`, `origin_id` (farmacia), `barcode` único entre productos activos y `product_barcodes`, `alternate_barcodes` max 15 sin duplicados, `max_stock >= min_stock`, `photo_url` imagen max 2MB (`jpeg,png,jpg,gif,svg,webp`).
- **Al guardar:** envía `multipart/form-data` (`POST /products` o `POST /products/{id}` con `_method=PUT`), cierra modal y recarga listado + KPIs. Errores `422` se muestran campo por campo y toast con el primer error.

### Modal: `ProductStatsDialog.vue` (Analítica de Producto)
- **Pestaña `Resumen`:** KPIs, gráfico de tendencia (ApexCharts), cuota de mercado (radialBar), rentabilidad en farmacia (`canViewCost`).
- **Pestaña `Competencia`:** solo si `!minimarket && !saas_admin && !sports_rental && !isIngredient` y tiene `group_id` o `>1` series. Tabla comparativa con total y promedio mensual.
- **Pestaña `Lotes y Reglas`:** oculta en `master`. Muestra lotes agrupados con badges de estado (`Disponible`, `Cuarentena`, `Bloqueado`, `Vencido`, `Retirado`), semáforo farmacéutico (`<=30d` crítico, `<=60d` alto, `<=90d` alerta, `<=180d` preventivo), y en farmacia carga `GET /products/{id}/regulatory-summary` (movimientos psicotrópicos y capital en riesgo).
- **Pestaña `Precios`:** `GET /products/{id}/price-history` (`Manual`, `Compra`, `Factura`, `Masivo`, `Importación`), variación de costo, y comparativo de droguerías/histórico semanal (`GET /products/{id}/profitability`, solo farmacia/`master` + `canViewCost`).
- **Pestaña `Platos`:** solo `restaurant`, muestra platos donde se usa el producto/insumo.

### Modal: `ProductMergeDialog.vue` (Fusionar Productos)
- **Paso 1:** solicita ID numérico del segundo producto, busca en `GET /products?q={id}&itemsPerPage=100`.
- **Paso 2:** permite elegir cuál registro **SE MANTIENE** (`product1` o `product2`), autounifica campos vacíos desde el producto que se elimina (`name`, `active_ingredient`, `laboratory_id`, `origin_id`, `category_id`, `barcode`, `unit_cost`, `iva`, `psychotropic`, `is_colombian_origin`, `group_id`), permite editar datos consolidados y confirma.
- **Al confirmar:** ejecuta `POST /products/{keepId}` (`_method=PUT`) + `POST /products/merge` (`product_id_1`, `product_id_2`, `keep_product_id`). **Irreversible**: transfiere lotes, historiales y movimientos al registro mantenido y elimina el otro.

## 5. Reglas de negocio, estados y mensajes de error
- **Borrado lógico único:** `products` usa exclusivamente `SoftDeletes` (`deleted_at`). Los productos en cuarentena de facturas/FTP/API usan `is_pending_approval` (protegido por `GlobalScope('not_pending')`) y no aparecen aquí.
- **Códigos de barras duplicados:** bloqueados si pertenecen a otro producto activo o a `product_barcodes`. Si el conflicto es un producto eliminado (`trashed`), el backend permite continuar para fusionar automáticamente.
  - *"El código de barras '{value}' ya está asignado al producto ID #{id} - {name} (Lab: {labName})."*
  - *"El código de barras '{value}' ya está registrado como código alterno en el producto ID #{id}."*
- **Validación stock máximo:** *"El stock máximo debe ser mayor o igual al stock mínimo."*
- **Habladores en insumos NO PVP:** *"Los insumos marcados como NO PVP no tienen precio de venta para habladores."*
- **Fusión:** `product_id_2` debe ser distinto a `product_id_1` y `keep_product_id` debe ser uno de los dos.
- **Variantes:** no se permite eliminar una variante existente con `stock > 0`.
- **Alertas visuales:** `P.V.P ≤ Costo` muestra advertencia *Venta a pérdida*; `stock_calculado <= reorder_point` muestra badge `Reorden`.

## 6. Preguntas frecuentes / Resolución rápida
- **¿Por qué no veo la columna Costo o Valor Inventario?** Tu rol no tiene el permiso `products.view_cost`.
- **¿Por qué no puedo editar precio o IVA?** Tu rol no tiene `products.edit_price`; al crear, el producto quedará pendiente de precio en Productos Incompletos.
- **¿Por qué no veo un producto que recién eliminé?** Activa el filtro avanzado `Tipo` → `Eliminados` para verlo y restaurarlo (requiere `products.delete`).
- **¿Cómo busco rápido con lector de códigos de barras?** Pulsa `/` o `F2` para enfocar el buscador; si el código no existe, aparecerá el botón para crearlo prellenando el código.
- **¿Dónde veo la trazabilidad completa de un producto?** Haz clic en el número azul de la columna `ID` para abrir `/inventory/traceability?q={id}` en una pestaña nueva.

## 7. Cuándo derivar a Soporte Real
- Errores HTTP `500` al guardar, exportar, fusionar o generar habladores PDF.
- Solicitud de cambio de permisos por rol (`config/product_permissions.php`) o habilitación de módulos/vertical (`settings.enable_*`).
- Reversión de una fusión de productos ya ejecutada.
- Desajustes persistentes entre stock calculado y lotes o errores de sincronización en tenant Demo desde Master.
- Eliminación física definitiva en base de datos (la pantalla solo realiza `SoftDeletes`).
