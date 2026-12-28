# Módulo de finanzas y trazabilidad de pagos

## Modelo operativo

La tabla `empresas` sigue representando al tenant operativo. Las empresas y
cuentas que reciben o envían dinero se administran por separado:

Este catálogo no reclasifica ni modifica las filas existentes de `empresas`;
los titulares y destinos bancarios se registran en la vista financiera.

- `entidades_financieras`: entidad `PROPIA` o `EXTERNA`.
- `cuentas_financieras`: banco, caja, billetera u otra cuenta de la entidad.
- Una entidad `EXTERNA` debe estar vinculada a un proveedor.
- `metodos_pago`: depósito, transferencia, efectivo, Yape, Plin, cheque u otro.

Los saldos no se editan directamente. Siempre se derivan del libro inmutable de
`pagos`: entradas a una cuenta menos salidas de esa cuenta. Una anulación crea
una reversa y restaura las aplicaciones CXC/CXP.

Los estados de cuenta de clientes, el resumen de cuentas y la ruta de cobranza
agrupan los cobros directos por la misma jornada operativa que las ventas. El
periodo incluye desde la hora de corte del día anterior a la fecha inicial hasta
la hora de corte de la fecha final, sin incluir ese último instante. Así, cambiar
el horario no separa una venta de un cobro realizado en la misma jornada. En
Despacho de productos se aplica la zona horaria de la sucursal; los reportes
generales usan la zona horaria de la empresa.

La fecha de recepción elegida explícitamente en una cobranza se respeta. Las
fechas y horas reales de pagos, sus importes y aplicaciones no se modifican: la
corrección se aplica al consultar o generar nuevamente el reporte, incluso para
horarios ya cambiados. Los anticipos reales siguen mostrándose como saldo a
favor. Los estados de proveedores y los movimientos de caja conservan su
periodo calendario.

Los clientes tienen dos cuentas en Finanzas. Pavo reúne las líneas de pavo
de cada comprobante y General reúne el resto. En un ticket mixto se puede
saldar una cuenta y dejar pendiente la otra. Al cobrar, aplicar descuentos o
registrar deudas anteriores se elige la cuenta. El importe no aplicado queda
como anticipo en la cuenta elegida. Un pago directo al proveedor mantiene su
aplicación a la cuenta por pagar independientemente de la cuenta del cliente.

En Estado de cuenta de cliente, Cuentas de clientes y Despachos minoristas,
marcar únicamente Pavo muestra esa cuenta. Elegir otros productos sin pavo
muestra General y detalla los productos seleccionados. Sin filtro o al elegir
pavo junto con otro producto se consolidan las dos cuentas. Cada pago se
cuenta una sola vez. El saldo de cada ticket descuenta solo lo aplicado a él.
En el estado de cuenta, «Importe» muestra cuánto cambia la deuda en cada
movimiento. Los pagos y devoluciones que la reducen llevan signo negativo.
«Saldo cliente» muestra el saldo acumulado después de cada movimiento.

Los cobros históricos sin cuenta se separan por aplicación a cada comprobante.
En un ticket mixto se cubren primero los demás productos y después pavo.
Los anticipos anteriores sin aplicación permanecen en General. El cálculo
conserva el importe original del pago y los movimientos de caja y banco.

La vista de caja de efectivo agrega una capa operativa en
`movimientos_caja_efectivo`. Cada registro apunta al asiento vigente en
`pagos`, por lo que no mantiene un saldo paralelo. Si se corrigen el importe,
la dirección, la caja o la contraparte, el asiento anterior se reversa y la fila
operativa pasa a apuntar al reemplazo.

## Origen de las obligaciones

Al cerrar un ticket se genera un documento interno de venta idempotente:

- Venta o devolución: una CXC por ticket para el cliente, o para venta minorista
  anónima.
- El proveedor de origen permanece en cada pesada para conservar la trazabilidad
  logística, pero el despacho no genera una CXP.

Las CXP nuevas nacen exclusivamente de una compra confirmada en `/compras`:

- una compra a crédito deja el total pendiente;
- una compra al contado registra y aplica también el pago al proveedor, dejando
  el documento pagado y descontando la cuenta propia;
- los detalles congelan producto, aves, peso y precio ingresados en la compra.

Los documentos históricos de compra cuya `origen_clave` comienza con
`COMPRA:TICKET:` se incorporan al área de Compras con condición `LEGADO`. Cada
registro se vincula al mismo comprobante CXP y conserva sus detalles, saldos,
aplicaciones y pagos; la transición no crea otra obligación ni intenta
clasificarla como contado o crédito. Consulta `docs/compras.md` para el modelo
completo.

Una pesada cuyo documento de venta ya tiene cobros aplicados no puede editarse
ni anularse hasta anular primero esos movimientos financieros.

### Cambio de cliente de un ticket

Desde Finanzas se puede cambiar el cliente de un ticket aunque existan
devoluciones de javas o bandejas o correcciones de saldo. El despacho se
reasigna al nuevo cliente y se traslada solo el saldo pendiente, conservando
las devoluciones y correcciones originales. Como las devoluciones se registran
por cliente, la cantidad pendiente se limita al saldo actual del cliente
anterior, calculado por separado para javas y bandejas.

Cuando parte del despacho ya está saldada, se registran dos ajustes
compensatorios en `ajustes_saldos_javas`, con referencia al ticket y auditoría
`TRASLADAR_SALDO_POR_TICKET`. Estos ajustes mantienen el saldo total de envases
y permiten volver a cambiar el cliente sin duplicar lo pendiente. El ticket,
el comprobante, el despacho y los ajustes se guardan en una misma transacción.
Se conservan los precios y las validaciones financieras de cobros aplicados.

## Flujos de dinero

| Tipo | Origen | Destino | Aplicación |
| --- | --- | --- | --- |
| `COBRO_CLIENTE` | Cliente | Cuenta propia | CXC |
| `PAGO_DIRECTO` | Cliente | Cuenta externa del proveedor | CXC y CXP opcionales |
| `PAGO_PROVEEDOR` | Cuenta propia | Cuenta externa del proveedor | CXP |
| `SALDO_FAVOR_PROVEEDOR` | Registro manual histórico | Proveedor | CXP posterior |
| `COBRO_MINORISTA` | Comprador, identificado o anónimo | Cuenta/caja propia | CXC |
| `REEMBOLSO_CLIENTE` | Cuenta propia | Cliente | Abono CXC por devolución |
| `SALDO_INICIAL` | Apertura | Cuenta propia | Sin cartera |
| `AJUSTE` | Entrada o salida autorizada | Cuenta propia | Sin cartera |
| `TRANSFERENCIA_INTERNA` | Cuenta propia | Otra cuenta propia | Sin cartera |

Los registros de `/finanzas/caja-efectivo` resuelven siempre el método
`EFECTIVO` en el servidor y nunca solicitan una referencia o número de
operación. Un ingreso de cliente se registra como `COBRO_CLIENTE`; un traslado
entre cajas como `TRANSFERENCIA_INTERNA`; y un ingreso de otro origen o un gasto
administrativo, de transporte o depósito como `AJUSTE`. Una transferencia se
muestra como gasto en la caja de origen e ingreso en la caja de destino.

### Cobranzas consolidadas

Una cobranza consolidada representa un solo depósito o número de operación que
puede reunir efectivo de varios clientes. La cabecera conserva el cobrador, la
cuenta de destino, la moneda, el importe total y la referencia del voucher; cada
fila del desglose genera un movimiento trazable para el cliente correspondiente
y aplica su importe a las CXC más antiguas.

Si el voucher no se identifica por completo, la diferencia se registra como
`DEPOSITO_NO_ASIGNADO`. Ese importe forma parte del movimiento de dinero, pero
no reduce la cartera de ningún cliente. Desde el historial de cobranzas puede
asignarse posteriormente, de forma parcial o total, a uno o varios clientes.

La asignación posterior es acumulativa e idempotente: no modifica los abonos ya
registrados ni vuelve a sumar el depósito a la cuenta. El movimiento pendiente
anterior se reemplaza mediante una reversa trazable y nuevos movimientos cuya
suma es exactamente igual al pendiente anterior. Cuando el destino pertenece a
un proveedor, se conservan también las aplicaciones CXP y el saldo a favor del
proveedor. Si el remanente llega a cero, la cobranza queda conciliada como
completa.

Un `PAGO_PROVEEDOR` puede registrarse sin aplicarlo de inmediato. En ese caso
el dinero sale una sola vez de la cuenta propia y el importe pendiente de
aplicar queda como saldo a nuestro favor con ese proveedor. Cuando se usa en
una compra, solo se crea la aplicación CXP: no se vuelve a descontar caja o
banco.

`SALDO_FAVOR_PROVEEDOR` incorpora un saldo que ya existía antes de usar el
sistema. Exige proveedor, moneda, importe y una observación que justifique el
origen; la fecha puede indicarse y, si se omite por API, se registra la hora
actual. No admite cuentas ni método de pago porque no representa un movimiento
de dinero actual. Su alta requiere `SALDOS_AJUSTAR`. Los depósitos,
transferencias y cargas manuales se mantienen separados en la trazabilidad,
aunque todos pueden utilizarse posteriormente contra CXP del mismo proveedor y
moneda.

El saldo a favor nunca se edita como un campo del proveedor. Se deriva siempre
de los movimientos activos elegibles menos sus aplicaciones CXP. Por eso una
anulación restaura las deudas aplicadas y elimina el crédito sin dejar saldos
huérfanos.

`PAGO_DIRECTO` puede registrarse aunque todavía no se hayan cargado las CXC o
CXP históricas. Las aplicaciones conocidas son opcionales e independientes; lo
no aplicado queda identificado en los resúmenes de cliente y proveedor para que
el saldo global siga considerando el pago. Si el cliente deposita a una cuenta
propia, se registra un `COBRO_CLIENTE`: disminuye la CXC y aumenta el saldo
propio, pero la CXP no cambia.

Los gastos ordinarios también pueden registrarse antes de cargar el saldo
inicial. En ese caso la cuenta propia mostrará temporalmente un saldo negativo,
que puede regularizarse después con `SALDO_INICIAL` o `AJUSTE`. La anulación de
un ingreso cuyos fondos ya fueron utilizados conserva su control específico.
Los importes se calculan con BCMath y cada petición de alta requiere una clave
UUID de idempotencia.

## Vistas

- `/finanzas`: menú del módulo con acceso a saldos, compras, cuentas y movimientos.
- `/finanzas/reportes`: en **Despachos minoristas por módulo** puedes ver o descargar
  el PDF del despacho minorista 1, del 2 o de ambos. Las fechas corresponden a la
  jornada operativa del ticket. Por defecto se consulta la jornada actual.
- `/finanzas/saldos`: saldos por cuenta, cartera, pagos a proveedores y trazabilidad.
- `/finanzas/entidades`: entidades propias/externas y sus cuentas.
- `/finanzas/cobranzas`: registro de un voucher para varios clientes, historial,
  detalle, asignación posterior del saldo por identificar y anulación trazable.
- `/finanzas/caja-efectivo`: lista diaria por caja, ingresos, gastos, neto,
  total ingresado a bancos y billeteras propias por moneda (sin sumar cajas,
  saldos iniciales ni transferencias internas),
  transferencias, clientes, eliminación mediante reversa y caja predeterminada
  guardada en el navegador. Los resúmenes usan la fecha efectiva del movimiento,
  aunque haya sido registrado posteriormente. Los destinos de gasto disponibles son
  Administrativo, Transporte, Depósito y Otra caja.
- `/finanzas/movimientos/nuevo`: cobros, pagos directos, pagos a proveedor,
  cargas manuales de saldo a favor, minorista y reembolsos.
- `/compras`: compras al contado y a crédito, deuda pendiente y documentos.
- `/compras/nueva`: registro transaccional de una compra a proveedor.

Las fichas de cliente y proveedor muestran su resumen financiero solo cuando el
usuario tiene `FINANZAS_VER`. En el proveedor se listan los depósitos directos
recientes, incluyendo cliente, cuenta destino y referencia. Su resumen acepta
`?moneda=PEN` o `?moneda=USD` para mantener separadas las carteras.

### Venta público de Minorista 2

En **Finanzas → Nuevo movimiento** elige el cliente **VENTA PUBLICO**.
El selector de origen conserva **Venta público general** como opción inicial.
El cobro habitual sigue ingresando a la misma ficha. Para los tickets que se
guardaron sin cliente en el segundo módulo, elige **Venta público · Minorista 2**.
También aparece esa opción en **Cobro minorista** sin cliente y en
**Caja de efectivo → Ingreso → De un cliente** al elegir la ficha genérica.
Se admiten los nombres exactos «Venta público» y «Venta al público», sin
distinción de mayúsculas, espacios repetidos ni tildes.

El segundo origen genera un único cobro minorista sin cliente. En Caja se
conserva la ficha elegida para editar la operación. El pago reduce el saldo
de Venta público de Minorista 2 y deja intacta la cuenta de la ficha general.
Caja usa la cuenta General (sin pavo). Para indicar Pavo o aplicar el pago a
tickets concretos usa Nuevo movimiento. Un despacho con cliente asignado,
incluso si se hizo en Minorista 2, sigue en la cuenta de ese cliente.

En **Reportes** puedes consultar el desglose de tres formas.

- En **02 · Estado de cuenta de cliente**, elige **Venta público · Minorista 2**
  y la moneda para ver el saldo anterior, los movimientos y el saldo final.
  Selecciona la ficha habitual para consultar la cuenta general como antes.
- En **04 · Pagos y cobros**, filtra por módulo para listar los pagos marcados
  con ese origen. Los registros antiguos sin módulo siguen disponibles en
  **Todos los movimientos**. El filtro también está en Movimientos y Trazabilidad.
- En **08 · Despachos minoristas por módulo**, selecciona **Minorista 2 · Solo
  venta público sin cliente** y **Todos los estados** para comparar el saldo de
  la cuenta con los importes aplicados a cada ticket.

El saldo de la cuenta toma los movimientos vigentes y el corte de jornada.
Por ejemplo, con S/ 100 despachados y un cobro de S/ 40 del que se aplican
S/ 15 a un ticket, la cuenta queda en S/ 60 y los tickets suman S/ 85
pendientes de aplicación. El cobro se cuenta una sola vez. De los pagos
anteriores sin módulo, solo se descuentan las aplicaciones anónimas que se
pueden vincular a esos comprobantes. Los importes sin origen conocido no se
reasignan. Las anulaciones y reversas quedan fuera del saldo vigente.

### Despachos minoristas por módulo

El PDF resume las salidas por módulo y moneda, con una fila por ticket cerrado
y solo sus pesadas activas. Para ubicar el módulo se usa la balanza o, en pesadas
manuales, el ajuste minorista. Los tickets antiguos sin esas marcas se asignan al
primer módulo, igual que en el resumen diario. Los casos con marcas contradictorias
aparecen como **Módulo sin identificar** al consultar ambos módulos.

El saldo por ticket corresponde al momento de generar el PDF. Incluye pagos aplicados
después del periodo y refleja las anulaciones. Los cobros sin aplicar a un
comprobante no se reparten entre los tickets. Los descuentos aplicados se muestran
por separado y reducen el saldo sin aumentar la columna **Pagado**.

Usa **Con saldo** para reunir los tickets parciales y pendientes. **Todos los
estados** muestra además las devoluciones con sus reembolsos y las salidas sin
comprobante vigente. Estas últimas conservan sus cantidades y pesos, sin
sumarse a los importes del reporte.

## API protegida

Todas las rutas bajo `/api/v1/finanzas` exigen Sanctum, usuario activo y el
permiso correspondiente. Las consultas usan `FINANZAS_VER`; las mutaciones usan
`CUENTAS_FINANCIERAS_GESTIONAR`, `PAGOS_REGISTRAR`, `PAGOS_ANULAR` o
`SALDOS_AJUSTAR`.

Los recursos principales son:

- `GET /catalogo`, `/cartera`, `/saldos`, `/trazabilidad` y `/movimientos`.
- CRUD por desactivación de `/entidades` y `/cuentas`.
- `GET /caja-efectivo/catalogo`, `GET /caja-efectivo`,
  `POST /caja-efectivo`, `PUT /caja-efectivo/{id}` y
  `DELETE /caja-efectivo/{id}`.
- `POST /movimientos`, `POST /movimientos/{id}/aplicaciones` y
  `POST /movimientos/{id}/anular`.
- `GET /cobranzas/catalogo`, `GET /cobranzas`, `GET /cobranzas/{id}`,
  `POST /cobranzas`, `POST /cobranzas/{id}/asignaciones` y
  `POST /cobranzas/{id}/anular`.
- `GET /clientes/{id}/resumen` y `/proveedores/{id}/resumen`.

El pago inicial generado por una compra al contado no admite anulación aislada
desde `/movimientos/{id}/anular`; se anula la compra completa para revertir de
forma atómica pago, comprobante y saldo.

## Reconstrucción de ventas

Primero se recomienda simular:

```bash
php artisan finanzas:reconstruir-obligaciones --dry-run
```

Si el reporte es correcto:

```bash
php artisan finanzas:reconstruir-obligaciones
```

El comando procesa cada ticket en una transacción independiente, continúa ante
errores aislados y puede repetirse sin duplicar documentos de venta. No crea ni
revaloriza compras a partir de pesadas.
