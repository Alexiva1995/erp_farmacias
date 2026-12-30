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
| Superficie secundaria | `surface-variant` | Chips informativos neutros discretos y metadatos de agrupación |
| Fondo de lienzo | `background` | Fondo general de la vista |
| Texto principal | `on-surface` (high emphasis) | Títulos, valores KPI, nombres de entidad |
| Texto secundario | `text-medium-emphasis` | Metadatos, etiquetas, subtítulos, unidades |
| Borde sutil | `rgba(var(--v-border-color), var(--v-border-opacity))` | Divisores, tarjetas KPI, bordes `1px` |
| Acento de marca (2%) | `primary` | Acción primaria principal, pestaña activa, foco de marca |
| Estado positivo | `success` (`variant="tonal"`) | Ahorro, mejor opción, disponible, margen positivo, completado |
| Estado advertencia | `warning` (`variant="tonal"`) | Alerta temprana, próximo a vencer, bajo reorden |
| Estado crítico | `error` (`variant="tonal"`) | Crítico, agotado, vencido, riesgo financiero, acción destructiva |

> **Nota sobre `info` y `secondary`:** En el tema existen `info` (cian) y `secondary` (morado). Bajo la regla 90-8-2 está **prohibido** usarlos como colores decorativos en datos informativos neutros, fechas lejanas o contadores normales. Esos chips deben ser **neutros** (borde `1px` suave o fondo `surface-variant` discreto).

---

## 1. ESTÁNDARES UI (5 pilares)

### 1.1 Jerarquía y foco (Quiet UI)
- Las cabeceras de vistas, modales y drawers son **siempre neutras**: fondo `surface` con borde inferior de `1px` (`border-b`), sin colores saturados ni degradados (estructura detallada en la sección 2.1).
- Mantener un único encabezado principal (`h1`/título de vista) por pantalla.

### 1.2 Regla de color 90-8-2 y disciplina de badges/chips
- **90% neutros:** Fondos `surface`/`background`, bordes `1px` sutiles y texto de alto contraste (`on-surface`) con jerarquía por peso y opacidad.
- **PROHIBIDO** usar chips morados (`secondary`), cian brillantes (`info`) o colores decorativos en datos informativos neutros (ej. *"5 droguerías"*, *"Máx. 6 meses"*, *"Máx. 50 registros"*, fechas lejanas de vencimiento o contadores normales). Esos chips deben ser **neutros** (borde `1px` suave o fondo `surface-variant` discreto).
- **8% semánticos tonales (`variant="tonal"`):** Reservados exclusivamente a estados reales de negocio:
  - Verde (`success` tonal): ahorro, mejor opción, disponible, completado.
  - Ámbar (`warning` tonal): alerta temprana, próximo a vencer, bajo reorden.
  - Rojo (`error` tonal): crítico, agotado, vencido, riesgo financiero, acción destructiva.
- **2% Magenta TOVA (`primary`):** Reservado únicamente para:
  - El CTA principal de la vista o formulario (ej. `+ Producto`, `Guardar`).
  - El indicador de pestaña activa (`v-tabs`).
  - Acentos puntuales de marca y foco (`≤ 2%` de la pantalla).

### 1.3 Escala tipográfica, títulos de sección y micro-copy en español
- **Títulos de vista / cabecera de Drawer o Modal:** Capitalización de oración en español, `16px–18px`, `font-weight: 600`, color `high-emphasis`, con subtítulo opcional en `12px–13px` (`medium-emphasis`).
- **Títulos de sección dentro de tarjetas, pestañas o formularios:** Un único estándar en todo el ERP: capitalización de oración en español (ej. *Preferencia de compra*, *Reglas operativas y códigos*, *Últimos cambios de costo*), `14px–15px`, `font-weight: 600`, color `high-emphasis`.
- **PROHIBIDO:** Mezclar títulos en `MAYÚSCULAS NEGRITA` con títulos en minúscula, o colocar barras verticales de color magenta/acento (`header-indicator`) al lado de cada título de sección.
- **Alineación numérica y fechas:** Todas las columnas y KPIs numéricos, precios, monedas, porcentajes y fechas deben usar:
  ```css
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  ```
  Jamás partir montos, cantidades ni fechas en dos líneas.
- **Capitalización de oración en español:** Pestañas, botones, etiquetas y encabezados de tabla en *sentence case*:
  - Correcto: *Resumen y ventas*, *Historial de precios*, *Nuevo producto*.
  - Incorrecto: *Resumen Y Ventas*, *HISTORIAL DE PRECIOS*.
- **Unidades estandarizadas:** Usar siempre `uds.` (no mezclar `UNDS`, `Unds`, `und`, `Unidades`).
- **Pluralización correcta:** `1 lote` vs `2 lotes`, `1 producto` vs `5 productos`, `1 día` vs `10 días`.
- **Identificadores técnicos:** Códigos de barras, SKU, CUFE o IDs técnicos van en fuente *monospace* neutra (`text-medium-emphasis`) con botón discreto de copiar al portapapeles (`mdi-content-copy`). **Nunca** pintados como botón primario magenta ni badge llamativo.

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

### 2.1 Estándar unificado para Modales y Side-Drawers (Analítica, Crear/Editar y Secundarios)
- **Cuándo usar Side-Drawer vs. Modal:**
  - **Side-Drawer derecho (`v-navigation-drawer` `location="right"` `temporary`):** Obligatorio para vistas de detalle/analítica con pestañas y formularios extensos, con soporte de navegación rápida (`‹` / `›`) entre registros cuando aplique.
  - **Modal centrado limpio (`v-dialog`):** Reservado exclusivamente para confirmaciones rápidas, acciones destructivas o flujos cortos de 1 paso.
- **Anchos adaptativos (desktop; `100%` en móvil):**
  - Flujos de 1 paso o escaneo rápido: `520px–640px`.
  - Formularios de ficha (crear/editar): `720px–820px`.
  - Analíticas multi-pestaña: `75%–85%`.
- **Estructura fija (`sticky`) obligatoria en todos:**
  - **Cabecera neutra (`sticky top`):** Fondo `surface`, borde inferior `1px`, ícono tonal pequeño, título claro (`16px–18px`, `font-weight: 600`, `high-emphasis`), subtítulo opcional y botón cerrar (`×`). Si incluye barra de pestañas (`v-tabs`), permanece fija debajo de la cabecera mientras solo el cuerpo interior hace scroll. **PROHIBIDO** usar cabeceras sólidas en magenta u otro color saturado.
  - **Cabecera analítica compacta (2 líneas `sticky`):** Para paneles de detalle/analítica multi-pestaña:
    - **Línea 1:** `#ID` (`monospace` gris) · **Nombre de la entidad** (`font-weight: 600`, `high-emphasis`) · **Etiqueta de agrupación** (chip neutro) a la izquierda, y controles de navegación (`<` / `>`) + cierre (`×`) a la derecha.
    - **Línea 2:** **Micro-Insight accionable** integrado directamente dentro de la cabecera `sticky` (con ícono semántico pequeño y enlace directo), en lugar de una tarjeta separada que robe altura en cada pestaña.
  - **Footer de acciones (`sticky bottom`):** Borde superior `1px`. **PROHIBIDO** botones gigantes `50/50` en `MAYÚSCULAS`. Siempre botones de tamaño estándar alineados a la derecha en capitalización de oración (`Cancelar` neutro `variant="text"` / `variant="outlined"` + acción principal sólida, en color `error` solo si es destructiva).
- **Estándar de formularios y switches:**
  - **Grid base de formularios:** Usar **2 columnas (`cols="12" md="6"`)** como estándar (con el campo de nombre/título principal a ancho completo `cols="12"`), evitando 3 columnas apretadas que trunquen selects o badges.
  - **Pestañas condicionales y cero huecos muertos:** Ocultar la barra de pestañas (`v-tabs`) si solo existe 1 pestaña visible; prohibido dejar espacios verticales vacíos entre la cabecera/pestañas y la primera sección del formulario.
  - **Switches / Toggles agrupados:** Prohibido usar bordes punteados o anchos desiguales. Siempre en **grid uniforme de 3 columnas (`cols="12" sm="6" md="4"`)** con idéntico ancho, alto y alineación, sobre fondo `surface` con borde sólido sutil (`1px`).
- **Modales de decisión, comparación y acciones destructivas:**
  - **Tarjetas seleccionables (A vs B):** Prohibido pintar el fondo completo de color saturado o rosa en la opción seleccionada. Usar fondo `surface` + borde `1.5px` en color `primary` (o `success` sutil) para la seleccionada, y borde neutro para la descartada.

### 2.2 Micro-jerarquía y escaneabilidad en tablas (Regla Anti-"Sopa Gris")
- **Columna de ID / Código técnico:** Sin color de marca ni colores llamativos; usar fuente *monospace*, `12px–13px`, `tabular-nums`, color `medium-emphasis`.
- **Columna principal de entidad (máximo 2 líneas con contraste real):**
  - **Línea 1 (Entidad principal, ej. Nombre del producto/cliente):** `13.5px–14px`, `font-weight: 600`, color `high-emphasis`. Debe dominar visualmente la fila.
  - **Línea 2 (Metadatos secundarios — Tintes Corporativos Suaves anti-"tabla plana"):** **PROHIBIDO** apilar 3 o 4 datos distintos con el mismo gris plano idéntico. Diferenciar cada dato por su rol operativo:
    - *Dato descriptivo secundario:* `12px`, `font-weight: 400`, `medium-emphasis` (gris neutro).
    - *Dato clave de agrupación o marca* (ej. categoría, laboratorio, proveedor): micro-pill con **tinte primario TOVA suave** — fondo `rgba(var(--v-theme-primary), 0.08)` en modo claro / `0.16` en modo oscuro, texto `primary` y `font-weight: 600`, sin borde chillón.
    - *Dato físico u operativo* (ej. ubicación, estantería, mesa, sede): micro-pill con ícono pequeño y **tinte azul noche/pizarra corporativo suave** — fondo `rgba(30, 58, 138, 0.08)` en claro / `rgba(147, 197, 253, 0.14)` en oscuro, texto azul pizarra oscuro en claro / azul claro en oscuro, `font-weight: 600` y fuente *monospace*.
    - *Colores semánticos intocables:* `success`, `warning` y `error` quedan reservados exclusivamente para estados y alertas reales de negocio; estos tintes suaves (`6%–10%` en claro / `12%–16%` en oscuro) no deben competir con ellos ni sacrificar Quiet UI.
    - *Identificador técnico:* `11px`, fuente *monospace*, tono más tenue, con botón discreto de copiar al portapapeles.
- **Columnas numéricas, precios y fechas:** Alineadas a la derecha (`text-end`) cuando aplique, con `white-space: nowrap` y `font-variant-numeric: tabular-nums` obligatorios. Jamás partir montos o fechas en dos líneas.
- **Columna de Acciones:** Máximo **1–2 acciones directas frecuentes** visibles (íconos neutros con tooltip) + menú contextual (`⋮` / `mdi-dots-vertical`) para acciones secundarias y destructivas.

### 2.3 Accionabilidad y estados vacíos inteligentes
- Nunca mostrar cajas vacías gigantes (`—` o "Sin datos"): convertirlas en **1 fila compacta** con mensaje claro y acción directa inline (ej. `Configurar reglas →`).
- Si una métrica expone una oportunidad (ej. mejor proveedor, lote próximo a vencer), permitir ejecutar la acción operativa correspondiente desde ese mismo bloque.
- En listados vacíos, usar un *empty state* compacto y descriptivo con acción para crear o ajustar filtros.

### 2.4 Visualización honesta de datos
- **Barras verticales** para conteos discretos (ej. ventas mensuales, facturas por día).
- **Líneas** únicamente para series continuas (ej. evolución de precios, márgenes, saldos).
- Indicar siempre el **rango exacto de fechas** en el subtítulo del gráfico (ej. *Últimos 6 meses: jul–dic 2026*).
- Evitar curvas *spline* que interpolen valores por debajo de cero o distorsionen picos discretos.
- Ocultar barras de herramientas genéricas (*toolbars* de descarga/zoom) de librerías de gráficos, mostrándolas solo en hover o bajo demanda.
- Usar colores semánticos suaves y neutros compatibles con modo claro y oscuro.
- **Visualización comparativa (Gráfico Multi-Serie + Tabla Ranking 50/50):**
  - Cuando un gráfico multi-serie convive con su tabla resumen en desktop (`lg+`), usar layout lado a lado (**50/50 o 55/45**) con **simetría exacta de cabeceras** en ambas tarjetas (mismo padding, `14px`, `font-weight: 600`).
  - **Sin leyenda duplicada:** Ocultar la leyenda superior del gráfico (`legend: { show: false }`) y usar la tabla derecha como leyenda visual colocando un **punto de color único** en cada fila (paleta sin colores repetidos).
  - **Énfasis en la serie protagonista:** Mayor grosor de línea (`stroke.width: 3`) para la entidad actual frente a `1.5–2` en comparativos.
  - **Jerarquía en tabla ranking:** Ordenar siempre de mayor a menor por la métrica principal (dejando `Otros` al final); métrica protagonista en `font-weight: 600` + `tabular-nums` + separador de miles + **micro-barra horizontal (`4px`) con `%`**; métricas secundarias en peso `400` y `medium-emphasis`.

### 2.5 Prevención de ruido y redundancia
- Colapsar o condensar tarjetas KPI redundantes cuando no haya suficientes datos.
- Ejemplo: si existen `< 2` registros históricos de costo o precio, mostrar **una sola línea resumen** en lugar de 3 tarjetas repetidas o vacías.
- Evitar repetir el mismo KPI en el header, en un chip y en una tarjeta simultáneamente.

---

## 3. TENDENCIAS 2027 OBLIGATORIAS (5 pilares)

### 3.1 Quiet UI
- Priorizar contraste limpio, aire controlado y baja fatiga visual para jornadas de **8+ horas** tanto en modo claro como en modo oscuro.

### 3.2 Actionable Analytics
- Toda pantalla analítica debe conectar el dato con la decisión operativa en **1 clic** (ej. crear orden de compra, ajustar precio, revisar lote, filtrar registros afectados).

### 3.3 AI-Native Micro-Insights
- En paneles analíticos y vistas de detalle complejo, integrar el hallazgo principal como **Micro-Insight accionable** de 1 línea con ícono semántico pequeño y enlace directo: en drawers/modales analíticos vive dentro de la **Línea 2 de la cabecera `sticky`** (sección 2.1), evitando tarjetas separadas que resten altura en cada pestaña.
- Si no hay hallazgos relevantes, no mostrar banners artificiales ni mensajes de relleno.

### 3.4 Bento Grids y densidad adaptativa
- Distribución modular limpia usando el grid de Vuetify (`v-row` / `v-col`) donde cada bloque ocupa el espacio proporcional a su información real, evitando columnas estiradas con espacio vacío.

### 3.5 Flujo continuo sin pérdida de contexto
- En paneles laterales (Side-Drawers), incluir cuando aplique navegación rápida anterior/siguiente entre registros (`‹` / `›`) sin cerrar el panel ni perder filtros o scroll de la vista principal.

---

## 4. CHECKLIST DE VALIDACIÓN PRE-ENTREGA (12 puntos)

Antes de dar por terminada cualquier tarea en `resources/js/`, verificar cada punto:

1. **Tipografía y títulos de sección:** ¿Todos los títulos usan capitalización de oración en español (sin mezclar `MAYÚSCULAS` con minúsculas) y sin barras verticales de color magenta/acento (`header-indicator`)?
2. **Modo claro/oscuro sin hex quemados:** ¿Se usan exclusivamente tokens de `resources/js/plugins/vuetify/theme.js` sin hexadecimales escritos a mano, con contraste legible en modo claro y oscuro?
3. **Disciplina de badges y chips (90-8-2):** ¿No existen chips morados (`secondary`) ni cian (`info`) decorativos en datos informativos neutros (solo neutros con borde `1px`/`surface-variant`), reservando `success`/`warning`/`error` tonales para estados reales y `primary` para `≤ 2%`?
4. **Sin "tabla plana" ni "sopa gris":** ¿La columna ID usa *monospace* neutro, la entidad principal tiene máx. 2 líneas con tintes corporativos suaves diferenciados por rol (primario suave para agrupación/marca, azul noche/pizarra suave para dato físico/operativo, semánticos intocables para alertas/estados reales) y `Acciones` muestra máx. 1–2 directas + menú `⋮`?
5. **Números y fechas intactos:** ¿KPIs, precios, cantidades y fechas aplican `tabular-nums` y `white-space: nowrap` sin partirse en dos líneas?
6. **Micro-copy en español:** ¿Pestañas, botones, etiquetas y encabezados de tabla están en capitalización de oración, con `uds.` estandarizado y pluralización correcta?
7. **KPIs consistentes y jerarquía de acciones:** ¿Todas las tarjetas KPI siguen el estilo estándar (`surface`, borde `1px`, radio `12px`, variación en `v-chip` tonal), con una sola acción primaria `primary` separada de las secundarias/destructivas?
8. **Modales, Side-Drawers y cabecera analítica:** ¿Usan anchos adaptativos (`520px–640px` / `720px–820px` / `75%–85%`), cabecera neutra `sticky top` (en analíticas: 2 líneas con `#ID · Nombre · Agrupación` + `< > ×` y Micro-Insight integrado en línea 2) y footer `sticky bottom` con botones de tamaño estándar en capitalización de oración alineados a la derecha (sin botones `50/50` en `MAYÚSCULAS`)?
9. **Vacíos accionables y gráficos honestos/comparativos:** ¿Se evitan cajas vacías gigantes (`—`), tarjetas redundantes con `< 2` datos, curvas *spline* engañosas y toolbars fijas (mostrando rango exacto de fechas en el subtítulo), y en comparativos multi-serie se aplica layout 50/50 o 55/45 con cabeceras simétricas, sin leyenda duplicada (`legend.show: false`), punto de color único por fila, `stroke.width: 3` en la serie protagonista y tabla ranking descendente con micro-barra `4px` y `%`?
10. **Docs y estándares de proyecto:** ¿Cumple Vue 3 `<script setup>`, Vuetify 3 sin Tailwind, estados de carga/error y actualización del `.md` en `resources/docs/views/` si cambiaron botones o flujos?
11. **Formularios y switches uniformes:** ¿El formulario usa grid de 2 columnas (`cols="12" md="6"`, campo de nombre/título `cols="12"`), oculta `v-tabs` cuando solo hay 1 pestaña visible sin huecos muertos, y agrupa switches en grid uniforme de 3 columnas (`cols="12" sm="6" md="4"`) sobre `surface` con borde sólido `1px` (sin bordes punteados ni anchos desiguales)?
12. **Modales de decisión y comparación (A vs B):** ¿Las tarjetas seleccionables usan fondo `surface` + borde `1.5px` (`primary` o `success` sutil) en la opción seleccionada y borde neutro en la descartada, sin fondos completos saturados ni rosa?
