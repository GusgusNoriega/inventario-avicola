# Metadata auditable de lecturas de balanza

Los endpoints de despacho mayorista y minorista aceptan un objeto opcional `scale_reading` dentro de cada elemento de `weighings`:

```json
{
  "weight_source": "BALANZA_1",
  "read_weight_kg": 30.125,
  "weighed_at": "2026-07-22T10:15:30-05:00",
  "scale_reading": {
    "raw_frame": "ST,GS,+00030.125kg",
    "connection_mode": "SERIAL",
    "device_name": "Puerto COM7",
    "captured_at": "2026-07-22T10:15:29.850-05:00"
  }
}
```

Campos:

- `raw_frame`: trama original, hasta 500 caracteres.
- `connection_mode`: `SERIAL`, `BLE` o `BLUETOOTH`.
- `device_name`: nombre local del dispositivo o puerto, hasta 180 caracteres.
- `captured_at`: fecha ISO 8601 en la que el controlador aceptó la lectura.

El objeto completo y todos sus campos son opcionales para mantener compatibilidad. Cuando `weight_source` identifica una balanza, el backend siempre crea una fila en `lecturas_balanza`: usa `read_weight_kg` como peso y, si falta `scale_reading.captured_at`, usa `weighed_at`. Una fuente `MANUAL` nunca crea una lectura física.

Fuentes permitidas por endpoint:

- Mayorista: `MANUAL`, `BALANZA_1`, `BALANZA_2`.
- Minorista 1: `MANUAL`, `BALANZA_MINORISTA`.
- Minorista 2: `MANUAL`, `BALANZA_MINORISTA_2`.

Los parámetros físicos del navegador son locales al equipo. `PUT /api/v1/despacho-minorista[-2]/configuracion` permite omitir `scale` y enviar solo `default_adjustment_code` más `adjustments`; así el frontend puede guardar reglas de peso sin sincronizar baudios, puerto o dispositivo entre computadoras.

## Recibir productos

En **Despacho de productos → Recibir productos**, abre la aplicación en HTTPS o localhost. En la cabecera elige cómo se conecta tu balanza.

- **BLE** usa Bluetooth de bajo consumo. Pulsa **Conectar BLE** y selecciona la balanza.
- **Serial BT/USB** usa Bluetooth clásico, puerto COM o USB serial. Para Bluetooth clásico, empareja la balanza primero con el equipo. Pulsa **Conectar serial** y selecciona el puerto.

La elección se guarda al pulsar el método, incluso si cancelas el permiso. Cada método recuerda su equipo y sus ajustes en este navegador para la sucursal actual. Al cambiar de método se descarta el peso anterior y se intenta recuperar únicamente la conexión elegida.

En **Ajustes** puedes comparar el último mensaje recibido con el peso en kg. Antes de registrar, comprueba el resultado con un peso conocido. Si los números llegan sin unidad se interpretan como kg y si falta el separador decimal se toman como enteros. Ajusta solo lo que falte según el indicador.

| Mensaje | Ajuste | Peso en pantalla |
| --- | --- | --- |
| `ST,NT,+001,250kg` | Automático | 1,25 kg |
| `1250 g` | Automático | 1,25 kg |
| `0001250` | Gramos sin decimales, o kg con tres decimales implícitos | 1,25 kg |
| `052.100` | Orden invertido | 1,25 kg |

Si no aparece un peso, comprueba el modo de envío del indicador. Para serial, revisa la velocidad, la paridad y los bits de datos y parada. Si los números llegan seguidos sin separador ni pausa, elige **Longitud fija** e indica los caracteres de cada mensaje. Para BLE de texto puedes indicar el servicio y la característica del fabricante. El perfil BLE Weight Scale usa su propia codificación binaria. Los protocolos propietarios que necesitan comandos o un controlador específico requieren una integración adicional.

En envío continuo se espera el indicador estable o dos valores coincidentes. Usa **Un peso por pulsación** únicamente si el indicador envía una pesada estable al pulsar su botón. Tras registrar un producto, retíralo y espera dos lecturas de cero separadas por al menos 250 ms.

Al salir, el navegador libera la conexión. Al volver a la misma sucursal intenta recuperar el equipo autorizado y espera un peso nuevo. **Desconectar** pausa los intentos de esa conexión. **Olvidar balanza** borra el equipo y restablece los ajustes del método seleccionado. El otro método conserva su configuración. Si el navegador ya no da acceso, carece de reconexión BLE o presenta puertos indistinguibles, vuelve a seleccionar el equipo.

El endpoint `POST /api/v1/despacho-productos/recepciones` recibe el peso convertido en `weight_kg` con tres decimales. Las capturas físicas usan `BALANZA_DESPACHO_PRODUCTOS` y envían `scale_reading` con `raw_frame`, `connection_mode` (`serial` o `ble`), `device_name` y `captured_at`. Las recepciones manuales omiten `scale_reading`.
