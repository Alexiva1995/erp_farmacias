<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Rol del Catálogo de Productos
    |--------------------------------------------------------------------------
    | Opciones:
    | - 'standalone': Funcionamiento independiente tradicional.
    | - 'master': Servidor central oficial que emite y homologa los IDs globales.
    | - 'slave': Instancia cliente/esclava que consulta y registra IDs en el Master.
    */
    'role' => env('CATALOG_ROLE', 'standalone'),

    /*
    |--------------------------------------------------------------------------
    | Configuración del Servidor Master (Para Farmacias Esclavas)
    |--------------------------------------------------------------------------
    */
    'master_url' => rtrim((string) env('MASTER_API_URL', ''), '/'),
    'master_asset_url' => rtrim((string) env('MASTER_ASSET_URL', ''), '/'),
    'master_key' => env('MASTER_API_KEY', ''),

    /*
    |--------------------------------------------------------------------------
    | Clave Secreta del Master (Para validar peticiones de Esclavas en el Master)
    |--------------------------------------------------------------------------
    */
    'master_secret' => env('MASTER_CATALOG_SECRET', env('APP_KEY')),

    /*
    |--------------------------------------------------------------------------
    | Rutas opcionales de archivos .env externos (solo si se configuran en .env)
    |--------------------------------------------------------------------------
    */
    'sibling_envs' => array_filter([
        'farmaciabs_erp2' => env('CATALOG_SIBLING_ENV_FARMACIABS', ''),
        'tovaerp_zorca' => env('CATALOG_SIBLING_ENV_ZORCA', ''),
    ]),

    'master_sibling_env' => env('CATALOG_MASTER_SIBLING_ENV', ''),
];
