# Guía de Pantalla: Gestión de Productos (`/inventory/products`)

Esta pantalla permite consultar, filtrar, crear, editar, restaurar, exportar y ejecutar acciones masivas sobre el catálogo de productos del negocio. Las etiquetas, campos y tarjetas visibles se adaptan automáticamente a la vertical activa (`pharmacy`, `restaurant`, `minimarket`, `sports_rental`, `saas_admin`) y a los permisos del usuario.

> Nota de terminología según vertical:
> - **Farmacia (`pharmacy`):** Productos / Medicamentos, Laboratorios, Lotes y Vencimientos.
> - **Restaurante (`restaurant`):** Insumos y Mercancía, Marcas / Líneas.
> - **Minimarket (`minimarket`):** Productos y Mercancía, Marcas.
> - **SaaS Admin (`saas_admin`):** Planes y Servicios de Software, Líneas de Producto (la barra superior de KPIs se oculta en esta vertical).

---

## 1. Barra de KPIs superiores (solo en modo inventario de tenant)

La barra superior muestra indicadores rápidos del inventario. Al hacer clic en una tarjeta interactiva, se aplica o quita el filtro correspondiente en la tabla:

- **SKUs Activos:** restablece filtros rápidos de stock, bajo reorden y tipo de producto, y ordena alfabéticamente por nombre.
- **Agotados:** filtra productos sin stock disponible.
- **Por Vencer (<60d):** visible cuando los vencimientos están habilitados; ordena los productos por fecha de próximo vencimiento ascendente.
- **Bajo Reorden:** visible cuando el control de stock está habilitado; filtra productos cuyo stock actual es igual o menor a su punto de reorden.
- **Valor Inventario:** indicador informativo (no clicable), visible únicamente si el usuario tiene permiso para ver costos.

---

## 2. Búsqueda y filtros

Los filtros se sincronizan automáticamente con los parámetros de la URL (`query`), por lo que puedes recargar o compartir la vista manteniendo tu búsqueda. Al cambiar un filtro, la tabla regresa automáticamente a la página 1.

Filtros disponibles:
- **Búsqueda de texto (`q`):** permite buscar productos por término o código de barras. Incluye opción de **búsqueda estricta**.
- **Laboratorio / Marca / Línea.**
- **Origen.**
- **Grupo.**
- **Proveedor.**
- **Categoría.**
- **Estado de stock:** `Con Stock` o `Sin Stock`.
- **Tipo de producto:** opciones según la configuración habilitada del negocio (por ejemplo: `Redundantes`, `Origen Colombiano`, `Con IVA (G)`, `Exento`, `Novaventa`, `Eliminados`, `PVP`, `Ingredientes`, `Mixto`).
- **Rango de fechas:** fecha inicial y final (incluye acceso rápido para rango próximo a vencer de 90 días).
- **Bajo reorden.**
- **Cadena de frío.**
- **Psicotrópicos.**
- **Crónicos.**
- **Estado de activación:** activos o inactivos.
- **Ubicación física.**
- **Días sin ventas.**
- **Densidad de tabla:** `compact` o `comfortable` (se guarda en el navegador).
- **Limpiar filtros:** restablece todos los filtros y devuelve el orden a nombre ascendente.

---

## 3. Ordenamiento y paginación

Puedes ordenar la tabla usando las opciones disponibles según el modo y configuración:
- Precio mayor / Precio menor.
- Más vendidos.
- Mayor cantidad / Menor cantidad (si el control de stock está habilitado).
- Pronto a vencer (si vencimientos y lotes están habilitados).
- En modo Catálogo Maestro (`master`): Nombre (A-Z / Z-A), ID mayor / ID menor.

La paginación permite navegar por páginas y ajustar la cantidad de registros por página (por defecto 25).

---

## 4. Crear y editar productos

- **Crear nuevo producto:** usa el botón primario sólido `+ Añadir` (visible solo si el usuario tiene permiso de creación). Se abre un panel lateral derecho (*Side-Drawer*) amplio con cabecera y pie de acciones fijos (`Cancelar` y `Guardar producto` / `Guardar cambios`). Si realizaste una búsqueda sin resultados, también puedes crear directamente desde el término buscado: si el término contiene solo dígitos (4 o más), se precarga como código de barras; de lo contrario, se precarga como nombre.
- **Editar producto:** desde el menú contextual (`⋮`) de la fila del producto abre el panel lateral de edición.
- **Validación de duplicados:** si el panel detecta un producto existente, permite abrir directamente ese registro para editarlo.
- **Crear laboratorio/marca desde el formulario:** al registrar un nuevo laboratorio desde el diálogo, se agrega automáticamente a la lista de filtros.
- **Errores de validación:** si faltan datos obligatorios o algún valor es inválido, el sistema muestra el mensaje de error correspondiente debajo del campo y en una notificación emergente.

---

## 5. Acciones sobre productos en la tabla

La columna **Acciones** deja visible el acceso directo **Ver analítica** y agrupa las acciones secundarias/destructivas dentro del menú contextual (`⋮`):
- **Copiar código de barras:** clic sobre el código en la segunda línea de la celda del producto para copiarlo al portapapeles.
- **Ver vista previa de foto:** si la visualización de fotos está activa y el producto tiene imagen.
- **Indicadores visuales:**
  - Color de fecha de vencimiento: rojo (60 días o menos), ámbar (entre 61 y 180 días), neutro (más de 180 días).
  - Indicador de **bajo reorden** cuando el stock actual es igual o menor al punto de reorden configurado.
  - Indicador de venta a pérdida cuando el usuario puede ver costo y precio y el precio de venta es menor o igual al costo (salvo productos marcados sin PVP).
- **Ver analítica (Side-Drawer):** abre el panel lateral derecho amplio (`75%–85%` en escritorio, `100%` en móvil) con cabecera y pestañas fijas, navegación rápida anterior/siguiente (`‹` / `›`), banner de hallazgos (*micro-insight*), 4 pestañas principales (`Resumen y ventas`, `Competencia (Grupo)`, `Lotes, reglas y códigos`, `Historial de precios`, más `Recetas / platos` en restaurante), acceso directo `Configurar reglas →` si las reglas de stock están vacías y botón rápido `Pedir` en la droguería ganadora (lleva al comparador de proveedores).
- **Editar producto:** disponible en el menú `⋮`.
- **Ocultar / activar en e-commerce:** disponible en el menú `⋮` si el usuario tiene permiso de edición.
- **Fusionar productos:** disponible en el menú `⋮` si el usuario tiene permiso de fusión.
- **Eliminar (papelera / borrado suave):** al final del menú `⋮`, separado por divisor; solicita confirmación antes de enviar el producto a la papelera y advierte si todavía tiene stock positivo.
- **Restaurar producto eliminado:** al filtrar por tipo `Eliminados`, aparece en el menú `⋮` para restaurar un registro al catálogo activo.

---

## 6. Acciones masivas y barra superior

En la barra superior, los controles secundarios (`Ordenar`, `Filtros`, `Exportar`, `Acciones` y `Limpiar`) se agrupan separados del botón primario sólido de creación:
- **Menú `Acciones` (barra superior):** contiene el cambio de densidad de tabla (`Compacta` / `Cómoda`), sincronización desde Master en Demo, `Habilitar / inhabilitar seleccionados` y `Eliminar seleccionados` (separado en rojo).
- **Barra flotante de selección:** al marcar uno o varios productos con las casillas de la tabla, permite imprimir habladores, cambiar categoría/laboratorio/grupo, ajustar e-commerce o reglas y eliminar masivamente.

---

## 7. Exportación y sincronización en entorno Demo

- **Exportar:** descarga el listado filtrado actual en el formato seleccionado (requiere permiso de exportación).
- **Actualizar desde Master (solo entorno Demo):** en subdominios `demo.*`, aparece la opción para importar y sincronizar productos desde el catálogo Master hacia el entorno de demostración tras confirmación.

---

## 8. Límites de esta guía

Esta guía no cubre:
- Cambios directos de inventario, ajustes de stock o eliminación irreversible de datos.
- Configuración de roles y permisos de usuarios.
- Errores técnicos de servidor, fallos de red o problemas específicos de tu cuenta.

Para cualquiera de esos casos, utiliza el botón **Contactar Soporte Real**.
