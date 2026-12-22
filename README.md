# Sistema Pollos

Sistema de gestión avícola con Laravel 13, vistas Blade y API JSON bajo
`/api/v1`. Incluye recepción de pollo vivo, despachos mayoristas y minoristas,
despacho de productos, directorio, flota, control de javas y bandejas, compras,
finanzas, caja, cobranzas y reportes PDF e imágenes.

El acceso web utiliza sesiones; la API admite sesiones del mismo sitio y tokens
Bearer mediante Sanctum. Los accesos se controlan por empresa, módulos, roles y
permisos. La sincronización de recepción utiliza tokens propios por dispositivo
y sucursal.

## Estructura principal

- `app/Http`: controladores, validaciones y middleware.
- `app/Services`: reglas de operación, finanzas, reportes y sincronización.
- `app/Models`: modelos y relaciones de la base de datos.
- `resources/views`: pantallas y plantillas de reportes Blade.
- `public/css` y `public/js`: recursos que cargan las pantallas actuales.
- `resources/css` y `resources/js`: entradas para Vite y Tailwind.
- `public/build`: recursos compilados versionados para el despliegue.
- `routes/web.php`: rutas de las vistas.
- `routes/api.php`: API JSON versionada bajo `/api/v1`.
- `routes/reception-sync-*.php`: sincronización, dispositivos y registros recibidos.
- `database`: migraciones, factories y seeders.
- `tests/Feature`, `tests/Unit` y `tests/JavaScript`: pruebas automatizadas.
- `docs`: contratos, operación y despliegue.

## Requisitos

- PHP 8.3 o superior y Composer, con las extensiones requeridas por las dependencias.
- MySQL o MariaDB para la instalación; SQLite para las pruebas aisladas.
- Para compilar y probar JavaScript localmente: Node 22.12 o superior, o Node
  20.19 dentro de la rama 20, y npm. Node y npm no son necesarios en producción.

## Instalación local

En una instalación nueva, desde la terminal de Laragon:

```powershell
composer install
Copy-Item .env.example .env
```

Configurar `.env` antes de continuar: `APP_URL`, `FRONTEND_URLS`, conexión a la
base de datos y `ADMIN_EMAIL`/`ADMIN_PASSWORD` para crear el administrador inicial.
Mantener `DIRECTORY_API_PUBLIC=false`. Crear la base configurada en MySQL.
Si ya existe un `.env`, conservarlo y ajustar únicamente los valores necesarios.

Para esta carpeta del proyecto, la raíz pública del sitio en Laragon debe ser:

```text
C:\laragon\www\avicola\public
```

Configurar el host local y las URL del entorno de forma consistente, por ejemplo:

```dotenv
APP_URL=http://avicola.test
FRONTEND_URLS=http://avicola.test,http://localhost,http://127.0.0.1
```

Completar la instalación nueva:

```powershell
php artisan key:generate
php artisan migrate --seed
php artisan storage:link
npm install
npm run build
```

En una instalación existente, aplicar las migraciones pendientes con
`php artisan migrate`. La carga de datos iniciales es un paso separado: volver a
ejecutar los seeders puede actualizar configuración y credenciales iniciales.

## Rutas web

- `/`: menú principal.
- `/login`: inicio de sesión.
- `/operacion`: despacho mayorista 1.
- `/despacho-mayorista-2`: despacho mayorista 2.
- `/despacho-minorista` y `/despacho-minorista-2`: estaciones minoristas.
- `/recepcion-pollo-vivo/menu`: recepción, historial y sincronización.
- `/recepcion-pollo-vivo/sincronizados`: registros enviados por dispositivos.
- `/recepcion-pollo-vivo/dispositivos`: tokens de sincronización (administradores).
- `/despacho-productos`: catálogo, despacho, pagos, tickets y estados de cuenta.
- `/directorio`: clientes y proveedores.
- `/directorio/clientes/{id}`: tickets, registros e histórico de precios del cliente.
- `/directorio/proveedores/{id}`: pesadas, destinos y camiones del proveedor.
- `/finanzas`: menú de Finanzas y tesorería.
- `/finanzas/saldos`: saldos, cartera y trazabilidad de depósitos.
- `/finanzas/entidades`: empresas receptoras y cuentas propias/externas.
- `/finanzas/movimientos/nuevo`: registro de cobros, pagos y reembolsos.
- `/compras`: compras a proveedores al contado o a crédito.
- `/control-javas`: inventario, devoluciones y trazabilidad de javas y bandejas.
- `/administracion/accesos`: usuarios, roles y permisos.
- `/instalar`: instalación PWA y configuración de impresión.

Las operaciones registradas se guardan en la base de datos mediante la API. El
despacho mayorista también conserva borradores y preferencias en el navegador.
La API de recepción offline permite descargar catálogos y sincronizar registros;
la aplicación externa que trabaja sin conexión se implementa por separado.

## Reportes de Despacho de productos

- **Reporte general** (`/despacho-productos/reporte-general`) reúne los tickets
  vigentes de los puestos 1 y 2 por día, producto y subproducto.
- **Reporte mayorista** (`/despacho-productos/reporte-mayorista`) compara las
  etiquetas y los kilos recibidos y despachados por producto. **Entradas**
  muestra cada pesada de recepción mayorista y **Salidas** muestra cada
  etiqueta de camiones con su ticket, cliente, referencia e importe.

Elige **Desde** y, si quieres consultar varios días, **Hasta**. Puedes filtrar por
**Producto** y **Cliente** antes de pulsar **Consultar**. Con **Todos los clientes**,
la opción inicial, cada reporte incluye todos sus despachos y las ventas al público.
Puedes seleccionar productos inactivos para revisar su historial.

Al elegir un cliente en **Reporte mayorista**, el resumen muestra solo lo
despachado a ese cliente en camiones. Pulsa **Salidas** y luego **Descargar PDF**
para obtener el resumen por producto y el detalle de todas las etiquetas del
periodo. Para revisar **Entradas**, vuelve a **Todos los clientes**. Las
recepciones se registran sin cliente. También puedes filtrar pulsando el nombre
del producto en el resumen. El PDF incluye todas las páginas de la consulta.

Las fechas corresponden al día local de la sucursal. Si una etiqueta se recibe
un día y sale al siguiente, figura en cada reporte en la fecha de su movimiento.
Los tickets eliminados quedan fuera de las salidas y del reporte general.

### Reportes rápidos por WhatsApp

1. En **Despacho de productos → Agregar clientes**, registra o edita el
   teléfono opcional. Para un celular peruano basta con los nueve dígitos.
   Para otro país, incluye el código de país.
2. Abre **Reportes rápidos** (`/despacho-productos/reportes-rapidos`).
   Al entrar se consulta el puesto 1 para el día actual de la sucursal.
   Elige el puesto 1, el puesto 2 o camiones y pulsa **Consultar**. Las dos
   fechas están incluidas. Puedes buscar por nombre, DNI o RUC.
3. Selecciona un cliente para ver su PDF. El resumen incluye cada producto y
   presentación, seguido de las líneas de cada ticket. **Descargar PDF**
   funciona aunque el cliente no tenga teléfono.
4. **Enviar por WhatsApp** abre WhatsApp Web con el número y el mensaje
   preparados. Revisa el destinatario y confirma el envío en WhatsApp.
   El cliente abre el enlace y pulsa **Descargar PDF** sin iniciar sesión.

Para habilitar el envío, publica el sistema con HTTPS y configura `APP_URL`.
Si el operador usa una dirección interna, define en `.env` la URL pública
del mismo sistema en `PRODUCT_DISPATCH_REPORTS_URL`. Por ejemplo,
`PRODUCT_DISPATCH_REPORTS_URL=https://ventas.example.com`. Si utilizas
configuración en caché, actualízala con `php artisan config:cache`.
La ruta pública `/reporte-despacho/{token}` debe aceptar GET y POST sin
caché y con las sesiones web habilitadas.

Cada envío genera un enlace válido para una descarga durante 24 horas.
La vista previa de WhatsApp no consume el enlace. La aplicación genera
el PDF en memoria y elimina el registro del enlace al entregar el archivo.
Si la transferencia se interrumpe, envía otro enlace. Las ventas posteriores
al envío quedan fuera. Si cambia el reporte o el teléfono, vuelve a consultar
y genera un enlace nuevo. Al generar enlaces se eliminan los vencidos.

El visor usa los archivos locales de PDF.js 5.7.284 en
`public/js/pdfjs-5.7.284`, con su licencia. Son los dos módulos minimizados
de `pdfjs-dist/build` con extensión `.js` para los servidores web del sistema.

## Etiquetas de recepción

En **Despacho de productos → Recibir productos → Configurar etiqueta** puedes
escribir un nombre de hasta 32 caracteres junto al logo y ajustar las alturas
del logo y del código de barras en milímetros. Deja el nombre vacío para
ocultarlo. La vista previa usa el producto seleccionado y datos de ejemplo.

En el papel de 50 × 50 mm hay 38,7 mm para el logo y las barras. Al aumentar
una altura, la otra se reduce solo si hace falta. **Restablecer** recupera
el diseño original sin nombre, con el logo de 18 mm y el código de 20,7 mm.
Pulsa **Guardar etiqueta** para aplicar el diseño a las impresiones y
reimpresiones de la sucursal. Si hay otros puestos abiertos, recarga la página
de recepción en ellos. El código EAN-13 de cada pesada se conserva.

Si solo falló la impresión, pulsa **Imprimir** junto al ticket para obtener
otra copia con el mismo código. Para retirar una pesada incorrecta, pulsa
**Eliminar** o el icono de papelera en **Recibir productos → Recepciones
recientes**, en el resultado de buscar el código o en **Reporte mayorista
→ Entradas**. Comprueba el producto, peso y código antes de confirmar.

La eliminación queda en la auditoría, descuenta la entrada del reporte y
del PDF e invalida el código de barras. Si aparece un candado, pulsa para
consultar el ticket de camión que utiliza la etiqueta. Mientras ese despacho
esté vigente, la recepción queda protegida.

## Segundo puesto de Despacho de productos

Después de ejecutar `php artisan migrate`, el segundo puesto queda activo por
defecto. Se administra por instalación y requiere los mismos permisos que el
primer puesto. Solo aparece dentro de Despacho de productos.

```bash
php artisan modulos desactivar MODULO_DESPACHO_PRODUCTOS_2
php artisan modulos activar MODULO_DESPACHO_PRODUCTOS_2
```

En **Despachar productos 2** puedes ver dos pesos simultáneos en una sola
ventana. Abre **Balanzas**, conecta la **Balanza A**, selecciona la **Balanza B**
y conecta el segundo dispositivo. Usa localhost o HTTPS en un navegador
compatible con Web Serial o Web Bluetooth. Si los adaptadores son idénticos,
selecciona los puertos manualmente y comprueba cada lectura antes de vender.

Toca A o B en la pantalla de venta y revisa el peso neto y el importe antes
de pulsar **Capturar A** o **Capturar B**. Cambiar la balanza en el diálogo de
configuración no cambia la selección de venta. Si se pierde la señal, elige
la otra balanza o espera una nueva lectura estable. Puedes mezclar ambas
balanzas en un ticket. La conexión previa del puesto 2 se conserva como A.

El puesto 1 sigue trabajando con su propia balanza. Para usarlo en paralelo,
pulsa **Abrir puesto 1**. Cada puesto conserva ocho listas y su pantalla de cliente. Ambos
comparten el catálogo, los clientes, las mermas predefinidas, los productos
rápidos, los títulos y el historial de tickets. Al desactivar el puesto 2 se
conservan los tickets y los borradores locales.

## Verificación

```bash
vendor\bin\pint --test
php artisan test
npm run test:js
npm run build
php artisan route:list
composer audit
```

`phpunit.xml` configura SQLite en memoria para las pruebas PHP. No es necesario
migrar ni limpiar la base de Laragon para ejecutarlas. `npm run build` regenera
`public/build`; revisar e incluir esos cambios cuando se actualicen los recursos.

Documentación adicional:

- [Arquitectura de la API](docs/arquitectura-api.md)
- [API offline de recepción de pollo vivo: tokens, sincronización y reportes](docs/recepcion-pollo-vivo-sync.md)
- [Contrato OpenAPI de recepción offline](docs/openapi-recepcion-pollo-vivo.json)
- [Esquema de base de datos](docs/esquema-base-datos.md)
- [Migraciones y base local](docs/migraciones-base-datos.md)
- [Despliegue en cPanel sin Node ni npm](docs/despliegue-cpanel.md)
- [Módulo de finanzas y trazabilidad](docs/finanzas.md)
- [Compras](docs/compras.md)
- [PWA y modo kiosco](docs/pwa-y-modo-kiosco.md)
