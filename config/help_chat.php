<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Mapeo de rutas SPA a documentación contextual para Chat IA
    |--------------------------------------------------------------------------
    | Los archivos referenciados en 'doc' viven en resources/docs/views/.
    */
    'route_map' => [
        '/inventory/products' => [
            'title' => 'Catálogo de Productos',
            'doc' => 'inventory_products.md',
            'module' => 'inventory',
        ],
        '/lot/list' => [
            'title' => 'Gestión de Lotes',
            'doc' => 'lot_list.md',
            'module' => 'lot',
        ],
    ],
];
