<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Matriz de permisos de productos por rol (role_id => capacidades)
    |--------------------------------------------------------------------------
    | Fuente de verdad para autorización backend (ProductPolicy / Form Requests)
    | y exposición de capacidades hacia el frontend en login / /api/user.
    */

    'capabilities' => [
        'products.view',
        'products.view_price',
        'products.create',
        'products.edit',
        'products.edit_price',
        'products.view_cost',
        'products.delete',
        'products.merge',
        'products.export',
    ],

    'roles' => [
        // 1: Admin
        1 => [
            'products.view',
            'products.view_price',
            'products.create',
            'products.edit',
            'products.edit_price',
            'products.view_cost',
            'products.delete',
            'products.merge',
            'products.export',
        ],

        // 2: Supervisor
        2 => [
            'products.view',
            'products.view_price',
            'products.create',
            'products.edit',
            'products.export',
        ],

        // 3: Empleado / Vendedor
        3 => [
            'products.view',
            'products.view_price',
        ],

        // 4: Administrador (equivalente al rol 1)
        4 => [
            'products.view',
            'products.view_price',
            'products.create',
            'products.edit',
            'products.edit_price',
            'products.view_cost',
            'products.delete',
            'products.merge',
            'products.export',
        ],

        // 5: Contador
        5 => [
            'products.view',
            'products.view_price',
            'products.view_cost',
            'products.export',
        ],

        // 6: Asesor Comercial
        6 => [
            'products.view',
            'products.view_price',
            'products.export',
        ],

        // 7: Telemarketing
        7 => [
            'products.view',
            'products.view_price',
        ],

        // 8: Cobranzas y Crédito
        8 => [
            'products.view',
            'products.view_price',
        ],

        // 9: Almacén y Despacho
        9 => [
            'products.view',
            'products.view_price',
            'products.edit',
            'products.export',
        ],
    ],
];
