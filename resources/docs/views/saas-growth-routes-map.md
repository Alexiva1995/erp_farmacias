# Mapa y rutas de visita (`saas-growth-routes-map`)

Vista del módulo **Growth & Control Comercial** exclusiva de la vertical `saas_admin` (contexto central).

## Flujo principal

1. **Configurar Google Maps** (botón secundario en cabecera): abre un Side-Drawer derecho para activar la integración, guardar API Keys encriptadas en `saas_google_maps_integrations` (`api_key` de servidor y `browser_api_key` opcional), definir país/ciudad por defecto y ejecutar prueba de conexión contra Google Places API (New).
2. **Buscar en Maps** (pestaña 1): permite buscar negocios por ciudad y rubro (default `Farmacia`). Los resultados se cachean 15 minutos y se cruzan en tiempo real contra `saas_leads` para marcar si ya existen como lead o si están protegidos por una vendedora. Acciones rápidas: `+ Lead` (valida duplicados y protección de 60 días) y `+ A la ruta`.
3. **Leads en mapa** (pestaña 2): filtra prospectos de `saas_leads` por ciudad, estado y vendedora. Los leads sin coordenadas disponen de `Ubicar en mapa` (`POST /maps/leads/{id}/geocode`). Los leads geolocalizados se agregan a la ruta activa con `+ A la ruta`.
4. **Ruta activa** (pestaña 3): gestiona rutas planificadas (`saas_visit_routes` y `saas_visit_route_stops`), muestra el contador `X / 5 paradas` para la meta diaria de viáticos, permite reordenar paradas, ejecutar `Optimizar ruta` (Google Routes API), `Guardar ruta`, `Abrir en Google Maps` (URL nativa móvil) y registrar `Check-in` por parada (creando/actualizando `saas_seller_route_logs` y `saas_seller_route_visits` si la ruta tiene vendedora asignada).

## Endpoints utilizados

- `GET/PUT /api/central/saas/growth/google-maps-integration`
- `POST /api/central/saas/growth/google-maps-integration/test`
- `GET /api/central/saas/growth/maps/config`
- `GET /api/central/saas/growth/maps/places/search`
- `POST /api/central/saas/growth/maps/places/import-lead`
- `GET /api/central/saas/growth/maps/leads-pins`
- `POST /api/central/saas/growth/maps/leads/{id}/geocode`
- `GET/POST/PUT/DELETE /api/central/saas/growth/maps/routes`
- `POST /api/central/saas/growth/maps/routes/{id}/optimize`
- `POST /api/central/saas/growth/maps/routes/{id}/stops/{stopId}/check-in`
