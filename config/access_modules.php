<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Modulos de acceso
    |--------------------------------------------------------------------------
    |
    | Cada modulo representa una entrada del menu o una vista opcional. Los que
    | participan en roles se exponen en la administracion; las utilidades
    | globales usan assignable=false y solo se controlan desde el servidor.
    | Los permisos tecnicos se mantienen como detalle de compatibilidad.
    |
    */
    'modules' => [
        'MODULO_DESPACHO_MAYORISTA' => [
            'name' => 'Despacho mayorista',
            'description' => 'Despacho mayorista y todas sus operaciones internas.',
            'path' => '/operacion',
            'technical_permissions' => [
                'DASHBOARD_VER',
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
            ],
            'legacy_permissions' => ['DESPACHOS_VER', 'DESPACHOS_CREAR'],
        ],
        'MODULO_REPORTE_MAYORISTA_1' => [
            'name' => 'Reporte de despacho mayorista 1',
            'description' => 'Salidas por ticket y producto, con importes según el rol y descarga en PDF.',
            'path' => '/despacho-mayorista-1/reporte',
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
        'MODULO_RECEPCION_POLLO_VIVO' => [
            'name' => 'Recepción de pollo vivo',
            'description' => 'Entrada diaria de pollo vivo propio o de terceros, con almacenes y despachos directos.',
            'path' => '/recepcion-pollo-vivo/menu',
            'technical_permissions' => [
                'RECEPCIONES_VER',
                'RECEPCIONES_CREAR',
            ],
            'legacy_permissions' => [],
        ],
        'MODULO_DESPACHO_MAYORISTA_2' => [
            'name' => 'Despacho mayorista 2',
            'description' => 'Segundo puesto independiente de despacho mayorista.',
            'path' => '/despacho-mayorista-2',
            'technical_permissions' => [
                'DASHBOARD_VER',
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
            ],
            'legacy_permissions' => [],
        ],
        'MODULO_DESPACHO_MINORISTA_1' => [
            'name' => 'Despacho minorista 1',
            'description' => 'Primer puesto de despacho minorista.',
            'path' => '/despacho-minorista',
            'technical_permissions' => [
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
            ],
            'legacy_permissions' => ['DESPACHOS_VER', 'DESPACHOS_CREAR'],
        ],
        'MODULO_DESPACHO_MINORISTA_2' => [
            'name' => 'Despacho minorista 2',
            'description' => 'Segundo puesto de despacho minorista.',
            'path' => '/despacho-minorista-2',
            'technical_permissions' => [
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
            ],
            'legacy_permissions' => ['DESPACHOS_VER', 'DESPACHOS_CREAR'],
        ],
        'MODULO_DESPACHO_PRODUCTOS' => [
            'name' => 'Despacho de productos',
            'description' => 'Catálogo y despacho de productos avícolas sin javas ni bandejas.',
            'path' => '/despacho-productos',
            'technical_permissions' => [
                'PRODUCTOS_DESPACHO_GESTIONAR',
                'PRODUCTOS_DESPACHO_DESPACHAR',
                'PRODUCTOS_DESPACHO_TICKETS_GESTIONAR',
            ],
            'legacy_permissions' => [],
        ],
        'MODULO_DESPACHO_PRODUCTOS_2' => [
            'name' => 'Despacho de productos · Puesto 2',
            'description' => 'Segundo puesto con dos balanzas dentro de Despacho de productos.',
            'path' => '/despacho-productos/despacho-2',
            'assignable' => false,
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
        'MODULO_PRECIOS_JORNADA' => [
            'name' => 'Precios de la jornada',
            'description' => 'Precios generales compartidos por los despachos minoristas 1 y 2.',
            'path' => '/precios-jornada',
            'assignable' => false,
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
        'MODULO_RESUMEN_JORNADA' => [
            'name' => 'Resumen de la jornada',
            'description' => 'Resumen, consulta e impresion de tickets del dia.',
            'path' => '/tickets-dia',
            'technical_permissions' => ['TICKETS_DIA_VER'],
            'legacy_permissions' => ['TICKETS_DIA_VER'],
        ],
        'MODULO_REPORTE_PROVEEDORES' => [
            'name' => 'Reporte de proveedores',
            'description' => 'Javas, pollos, pesadas y destinos por proveedor y camion.',
            'path' => '/reporte-proveedores',
            'technical_permissions' => [
                'RECEPCIONES_VER',
                'DESPACHOS_VER',
            ],
            'legacy_permissions' => ['RECEPCIONES_VER'],
        ],
        'MODULO_GESTION_PESADAS' => [
            'name' => 'Gestion de pesadas',
            'description' => 'Consulta, edicion y anulacion de pesadas.',
            'path' => '/gestion-pesadas',
            'technical_permissions' => [
                'DESPACHOS_VER',
                'PESADAS_GESTIONAR',
            ],
            'legacy_permissions' => ['PESADAS_GESTIONAR'],
        ],
        'MODULO_DIRECTORIO' => [
            'name' => 'Clientes y proveedores',
            'description' => 'Directorio, historiales y precios de clientes y proveedores.',
            'path' => '/directorio',
            'technical_permissions' => [
                'TERCEROS_GESTIONAR',
                'PRECIOS_GESTIONAR',
            ],
            'legacy_permissions' => ['TERCEROS_GESTIONAR', 'PRECIOS_GESTIONAR'],
        ],
        'MODULO_FLOTA' => [
            'name' => 'Mi flota y choferes',
            'description' => 'Administracion de camiones y choferes.',
            'path' => '/flota',
            'technical_permissions' => ['TERCEROS_GESTIONAR'],
            'legacy_permissions' => ['TERCEROS_GESTIONAR'],
        ],
        'MODULO_FINANZAS' => [
            'name' => 'Finanzas y tesoreria',
            'description' => 'Finanzas, compras, saldos, cuentas, cobros y pagos.',
            'path' => '/finanzas',
            'technical_permissions' => [
                'FINANZAS_VER',
                'CUENTAS_FINANCIERAS_GESTIONAR',
                'PAGOS_REGISTRAR',
                'PAGOS_ANULAR',
                'SALDOS_AJUSTAR',
                'COMPRAS_VER',
                'COMPRAS_REGISTRAR',
                'COMPRAS_ANULAR',
            ],
            'legacy_permissions' => [
                'FINANZAS_VER',
                'COMPRAS_VER',
                'CUENTAS_FINANCIERAS_GESTIONAR',
            ],
        ],
        'MODULO_CONTROL_JAVAS' => [
            'name' => 'Control de javas y bandejas',
            'description' => 'Panel, inventario, devoluciones y trazabilidad de javas y bandejas.',
            'path' => '/control-javas',
            'technical_permissions' => [
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
            ],
            'legacy_permissions' => ['DESPACHOS_VER', 'DESPACHOS_CREAR'],
        ],
        'MODULO_JORNADA_PROVEEDORES' => [
            'name' => 'Jornada de proveedores',
            'description' => 'Programacion de recepciones, camiones, proveedores y almacenes del dia.',
            'path' => '/jornada',
            'technical_permissions' => [
                'RECEPCIONES_VER',
                'RECEPCIONES_CREAR',
                'PROGRAMACION_GESTIONAR',
                'RECEPCION_NO_PROGRAMADA',
                'DESPACHOS_VER',
                'DESPACHOS_CREAR',
                'TERCEROS_GESTIONAR',
            ],
            'legacy_permissions' => [
                'RECEPCIONES_VER',
                'RECEPCIONES_CREAR',
                'PROGRAMACION_GESTIONAR',
                'RECEPCION_NO_PROGRAMADA',
            ],
        ],
        'MODULO_CONFIGURACION_GENERAL' => [
            'name' => 'Configuración general',
            'description' => 'Hora general de cierre y apertura de las jornadas de la empresa.',
            'path' => '/configuracion-general',
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
        'MODULO_LOGO_TICKETS' => [
            'name' => 'Logo de tickets',
            'description' => 'Imagen y tamaño del logo para todos los tickets de la empresa.',
            'path' => '/configuracion/logo-tickets',
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
        'MODULO_USUARIOS_ROLES' => [
            'name' => 'Usuarios y roles',
            'description' => 'Administracion de usuarios, roles y accesos.',
            'path' => '/administracion/accesos',
            'technical_permissions' => ['USUARIOS_GESTIONAR'],
            'legacy_permissions' => ['USUARIOS_GESTIONAR'],
        ],
        'MODULO_INSTALAR_APLICACION' => [
            'name' => 'Instalar aplicación',
            'description' => 'Instalación local y configuración de impresión de la aplicación.',
            'path' => '/instalar',
            'assignable' => false,
            'technical_permissions' => [],
            'legacy_permissions' => [],
        ],
    ],
];
