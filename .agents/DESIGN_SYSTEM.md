# SISTEMA DE DISEÑO — TOVA ERP (FRAMEWORK 5-5-5)

Estándar visual y de experiencia de usuario vinculante para todas las vistas actuales y futuras de **Tova ERP** (Laravel 12 + Vue 3 / Vuetify 3, multi-tenant).

- **Verticales soportadas:** `pharmacy`, `restaurant`, `minimarket`, `saas_admin`, `sports_rental`.
- **Modos obligatorios:** Modo claro (`light`) y modo oscuro (`dark`), consumiendo exclusivamente tokens semánticos de `resources/js/plugins/vuetify/theme.js` (prohibidos los colores hexadecimales escritos a mano en componentes o estilos locales).
- **Alcance:** Páginas, modales, side-drawers, tablas, formularios, tarjetas KPI, gráficos y dashboards en `resources/js/`.

---

## Tokens base de referencia (Vuetify Theme)

| Rol | Token Vuetify | Uso permitido |
|---|---|---|
| Superficie principal | `surface` / `bg-surface` | Tarjetas, tablas, drawers, cabeceras neutras |
| Fondo de lienzo | `background` | Fondo general de la vista |
| Texto principal | `on-surface` (high emphasis) | Títulos, valores KPI, nombres de entidad |
| Texto secundario | `text-medium-emphasis` | Metadatos, etiquetas, subtítulos, unidades |
| Borde sutil | `rgba(var(--v-border-color), var(--v-border-opacity))` | Divisores, tarjetas KPI, bordes `1px` |
| Acento de marca (2%) | `primary` | Acción primaria principal, pestaña activa, foco de marca |
| Estado positivo | `success` (`variant="tonal"`) | Ahorro, disponible, margen positivo, completado |
| Estado advertencia | `warning` (`variant="tonal"`) | Por vencer, stock bajo, requiere atención |
| Estado crítico | `error` (`variant="tonal"`) | Agotado, vencido, riesgo, error |

> **Nota sobre `info` y `secondary`:** En el tema existen `info` (cian) y `secondary` (morado). Bajo la regla 90-8-2 está **prohibido** usarlos como colores decorativos en datos informativos normales, fechas lejanas o contadores neutros.

---

## 1. ESTÁNDARES UI (5 pilares)

### 1.1 Jerarquía y foco (Quiet UI)
- Las cabeceras de vistas, modales y drawers son **siempre neutras**: fondo `surface` (o gris suave de tema `grey-50` en claro / `surface` en oscuro) con borde inferior de `1px` (`border-b`).
- **PROHIBIDO** usar cabeceras sólidas en magenta saturado (`bg-primary`), degradados llamativos u otros colores chillones que compitan visualmente con los datos.
- Mantener un único encabezado principal (`h1`/título de vista) por pantalla.

### 1.2 Regla de color 90-8-2
- **90% neutros:** Fondos `surface`/`background`, bordes `1px` sutiles y texto de alto contraste (`on-surface`) con jerarquía por peso y opacidad.
- **8% semánticos suaves:** Variantes `tonal` o pastel muy discreto reservadas **estrictamente** a estados reales de negocio:
  - `success` (verde): ahorro, disponible, activo, variación positiva.
  - `warning` (ámbar): advertencia, por vencer, stock mínimo cercano.
  - `error` (rojo): crítico, agotado, vencido, riesgo, deuda vencida.
  - **PROHIBIDO** usar cian brillante (`info`), morado (`secondary`) o colores decorativos en datos informativos normales (como fechas lejanas, categorías genéricas o contadores neutros).
- **2% Magenta TOVA (`primary`):** Reservado exclusivamente para:
  - La acción primaria principal de la vista (ej. `+ Nuevo producto`).
  - El indicador de pestaña activa (`v-tabs`).
  - Acentos puntuales de marca y foco.

### 1.3 Tipografía, números y micro-copy en español
- **Alineación numérica:** Todas las columnas y KPIs numéricos, monedas, porcentajes y fechas deben usar:
  ```css
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  ```
  Jamás partir fechas, cantidades ni montos en dos líneas.
- **Capitalización de oración en español:** Pestañas, botones, etiquetas y títulos en *sentence case*:
  - Correcto: *Resumen y ventas*, *Historial de precios*, *Nuevo producto*.
  - Incorrecto: *Resumen Y Ventas*, *HISTORIAL DE PRECIOS*.
- **Unidades estandarizadas:** Usar siempre `uds.` (no mezclar `UNDS`, `Unds`, `und`, `Unidades`).
- **Pluralización correcta:** `1 lote` vs `2 lotes`, `1 producto` vs `5 productos`, `1 día` vs `10 días`.
- **Identificadores técnicos:** Códigos de barras, SKU, CUFE o IDs técnicos van en fuente *monospace* neutra (`text-medium-emphasis`) con botón sutil de copiar (`mdi-content-copy`). **Nunca** pintados como botón primario magenta ni badge llamativo.

#### Escala tipográfica y micro-jerarquía en tablas y secciones
- **Títulos de sección dentro de tarjetas/drawers:** Un solo estándar en todo el ERP: capitalización de oración en español, `14px–15px`, `font-weight: 600`, color `high-emphasis`. **Prohibido** usar títulos en `MAYÚSCULAS` con barras laterales de color (`header-indicator`).
- **Celdas principales de tabla (2 líneas con contraste real, sin "sopa gris"):**
  - **Línea 1 (Entidad principal):** `13.5px–14px`, `font-weight: 600`, color `high-emphasis` (contraste fuerte para dominar visualmente la fila).
  - **Línea 2 (Metadatos diferenciados por rol):** No apilar múltiples datos con el mismo estilo gris plano. Diferenciar según función:
    - Dato descriptivo (ej. principio activo, presentación): gris secundario normal (`text-medium-emphasis`).
    - Dato clave de agrupación (ej. laboratorio, marca, categoría): `font-weight: 600` con mayor contraste (`high-emphasis`) o micro-badge neutro gris suave (sin magenta saturado).
    - Dato físico/operativo (ej. ubicación): micro-pill discreto con borde sutil e ícono pequeño (`tabler-map-pin`).
    - Códigos técnicos (ej. ID / código de barras, cuando aplique mostrarlo): fuente *monospace* más pequeña y tenue (`text-medium-emphasis`).

### 1.4 Consistencia de componentes
- **Tarjeta KPI única en todo el ERP:**
  - Fondo: `surface`.
  - Borde: `1px` sutil del tema (`variant="outlined"` / borde con `--v-border-color`).
  - Radio: `12px` (`rounded-lg`).
  - Sin elevación pesada (`elevation="0"`).
  - Estructura fija: etiqueta superior discreta (`text-caption text-medium-emphasis`), valor principal de alto contraste con `tabular-nums`, y variación porcentual (si aplica) dentro de un `v-chip` pequeño `variant="tonal"`.
- **PROHIBIDO** mezclar tarjetas blancas con cajas grises rellenas o tarjetas con fondo pastel completo dentro de una misma vista o entre pestañas.
- Reutilizar componentes compartidos en `resources/js/Components/` para evitar variaciones locales.

### 1.5 Densidad y jerarquía de acciones
- Separar visualmente la **acción primaria** (botón sólido `color="primary"` con texto claro, ej. `+ Producto`) de las **acciones secundarias** (`variant="outlined"` / `variant="text"` o menú agrupado).
- Solo debe existir **una** acción primaria dominante por cabecera o barra de herramientas.
- **Nunca** colocar botones destructivos (eliminar, anular) con el mismo peso visual ni pegados junto al botón principal sin separación clara (preferir menú contextual o confirmación explícita con `color="error"`).

---

## 2. ESTÁNDARES UX (5 pilares)

### 2.1 Navegación contextual (Side-Drawer sobre Modal)
- Para analíticas, detalles de entidad o formularios complejos con pestañas o scroll, priorizar **Side-Drawers** (panel lateral derecho con `v-navigation-drawer` `location="right"` `temporary`, ancho de **75%–85%** del viewport en desktop y 100% en móvil).
- La cabecera y la barra de pestañas (`v-tabs`) del Side-Drawer deben permanecer fijas (`sticky`) mientras solo el cuerpo interior hace scroll.
- Reservar `v-dialog` centrado exclusivamente para confirmaciones breves, acciones puntuales o formularios muy cortos sin pestañas ni scroll interno pesado.

### 2.2 Escaneabilidad en tablas de alta densidad
- **Máximo 2 líneas por celda principal:**
  - Línea 1: dato principal en negrita (`font-weight-medium` o `font-weight-semibold`).
  - Línea 2: metadatos secundarios separados por `·` en gris neutro (`text-caption text-medium-emphasis`).
- Alinear montos y cantidades a la derecha (`text-end`) con `tabular-nums` y `white-space: nowrap`.
- En la columna `Acciones`, dejar máximo **1–2 acciones directas frecuentes** (íconos neutros con tooltip) y agrupar el resto en un menú contextual (`⋮` / `mdi-dots-vertical`).

### 2.3 Accionabilidad y estados vacíos inteligentes
- Ningún estado vacío (`—` o "Sin datos") debe ser un bloque gigante muerto.
- Si falta una configuración (ej. stock mínimo, punto de reorden, proveedor preferido), ofrecer acción directa inline (`Configurar →`).
- Si una métrica expone una oportunidad (ej. mejor proveedor, lote próximo a vencer), permitir ejecutar la acción operativa correspondiente desde ese mismo bloque.
- En listados vacíos, usar un *empty state* compacto y descriptivo con acción para crear o ajustar filtros.

### 2.4 Visualización honesta de datos
- **Barras verticales** para conteos discretos (ej. unidades vendidas por mes, facturas por día).
- **Líneas** únicamente para tendencias continuas (ej. evolución de precios, márgenes, saldos).
- Indicar siempre el **periodo exacto** en el subtítulo del gráfico (ej. *Últimos 6 meses: jul–dic 2026*).
- Evitar curvas *spline* que interpolen valores por debajo de cero o distorsionen picos discretos.
- Ocultar barras de herramientas genéricas (*toolbars* de descarga/zoom) de librerías de gráficos, mostrándolas solo en hover o bajo demanda.
- Usar colores semánticos suaves y neutros compatibles con modo claro y oscuro.

### 2.5 Prevención de ruido y redundancia
- Colapsar o condensar tarjetas redundantes cuando no haya suficientes datos.
- Ejemplo: si existen `< 2` registros históricos de costo o precio, mostrar **una sola línea resumen** en lugar de 3 tarjetas repetidas o vacías.
- Evitar repetir el mismo KPI en el header, en un chip y en una tarjeta simultáneamente.

---

## 3. TENDENCIAS 2027 OBLIGATORIAS (5 pilares)

### 3.1 Quiet UI
- Priorizar contraste limpio, aire controlado y baja fatiga visual para jornadas de **8+ horas** tanto en modo claro como en modo oscuro.

### 3.2 Actionable Analytics
- Toda pantalla analítica debe conectar el dato con la decisión operativa en **1 clic** (ej. crear orden de compra, ajustar precio, revisar lote, filtrar registros afectados).

### 3.3 AI-Native Micro-Insights
- En paneles analíticos y vistas de detalle complejo, incluir un **banner sutil de 1 línea** (fondo neutro/tonal muy suave, borde `1px`) que sintetice la alerta o recomendación principal antes de obligar al usuario a recorrer pestañas.
- Si no hay hallazgos relevantes, no mostrar banners artificiales ni mensajes de relleno.

### 3.4 Bento Grids y densidad adaptativa
- Distribución modular limpia usando el grid de Vuetify (`v-row` / `v-col`) donde cada bloque ocupa el espacio proporcional a su información real, evitando columnas estiradas con espacio vacío.

### 3.5 Flujo continuo sin pérdida de contexto
- En paneles laterales (Side-Drawers), incluir cuando aplique navegación rápida anterior/siguiente entre registros (`‹` / `›`) sin cerrar el panel ni perder filtros o scroll de la vista principal.

---

## 4. CHECKLIST DE VALIDACIÓN PRE-ENTREGA (10 puntos)

Antes de dar por terminada cualquier tarea en `resources/js/`, verificar cada punto:

1. **Cabeceras neutras:** ¿Vistas, modales y drawers usan fondo `surface` con borde `1px` y sin cabeceras sólidas magenta o saturadas?
2. **Regla 90-8-2 y temas:** ¿Se usan solo tokens de `resources/js/plugins/vuetify/theme.js`, sin hexadecimales sueltos, y se ve legible en modo claro y oscuro?
3. **Números y fechas intactos:** ¿KPIs, monedas, cantidades y fechas aplican `tabular-nums` y `white-space: nowrap` sin partirse en dos líneas?
4. **Micro-copy en español:** ¿Títulos, pestañas y botones están en capitalización de oración, con `uds.` estandarizado y pluralización correcta?
5. **SKU/IDs discretos:** ¿Códigos de barras, SKU e IDs técnicos están en *monospace* neutro con botón de copiar (no magenta)?
6. **KPIs consistentes:** ¿Todas las tarjetas KPI siguen el único estilo estándar (`surface`, borde `1px`, radio `12px`, variación en `v-chip` tonal)?
7. **Jerarquía de acciones:** ¿Hay una sola acción primaria `primary` separada de las secundarias y sin botones destructivos pegados al principal?
8. **Side-Drawer y tablas:** ¿Los detalles complejos usan Side-Drawer (75%–85%) con cabecera/tabs `sticky`, celdas de máx. 2 líneas y columna `Acciones` con máx. 1–2 directas + menú `⋮`?
9. **Vacíos accionables y gráficos honestos:** ¿Se evitan bloques muertos `—`, tarjetas redundantes con `< 2` datos, curvas *spline* engañosas y toolbars fijas?
10. **Docs y estándares de proyecto:** ¿Cumple Vue 3 `<script setup>`, Vuetify 3 sin Tailwind, estados de carga/error y actualización del `.md` en `resources/docs/views/` si cambiaron botones o flujos?
