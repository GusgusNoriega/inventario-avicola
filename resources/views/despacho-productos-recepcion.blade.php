<!doctype html>
<html lang="es" class="product-reception-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Recepción mayorista | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-recepcion.css') }}?v={{ filemtime(public_path('css/despacho-productos-recepcion.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/product-reception-delete.css') }}?v={{ filemtime(public_path('css/product-reception-delete.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-reception-page">
  <main id="productReception" class="pr-shell" data-api-base="/despacho-productos">
    <header class="pr-header card">
      <div class="pr-brand">
        <span class="pr-brand-mark" aria-hidden="true">DP</span>
        <div>
          <p>Despacho de productos</p>
          <h1>Recibir productos</h1>
        </div>
      </div>
      <div class="pr-branch-meta">
        <span id="prBranchName">Cargando sucursal…</span>
        <strong id="prClock" aria-hidden="true">--:--</strong>
      </div>
      <div class="pr-header-actions">
        <span id="prScaleStatus" class="pr-status-chip is-offline"><i aria-hidden="true"></i><span>Balanza sin conectar</span></span>
        <div id="prScaleMode" class="pr-mode-switch pr-scale-mode" role="group" aria-label="Conexión de la balanza">
          <button type="button" data-pr-scale-mode="ble" aria-pressed="false" title="Bluetooth de bajo consumo" disabled>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m6 6 12 12-6 4V2l6 4L6 18"/></svg>
            BLE
          </button>
          <button type="button" data-pr-scale-mode="serial" aria-pressed="false" title="Bluetooth clásico, puerto COM o USB serial" disabled>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 18V2m-3 3 3-3 3 3M6 10v3l6 4m6-8v2l-6 4"/><circle cx="12" cy="20" r="2"/><circle cx="6" cy="9" r="1.5"/><path d="M16.5 6h3v3h-3z"/></svg>
            Serial BT/USB
          </button>
        </div>
        <button id="prConnectBle" class="pr-action-button" type="button" disabled hidden>Conectar BLE</button>
        <button id="prConnectSerial" class="pr-action-button" type="button" disabled hidden>Conectar serial</button>
        <button id="prDisconnectScale" class="pr-action-button" type="button" hidden>Desconectar</button>
        <a class="pr-module-link" href="{{ route('despacho-productos.menu') }}" aria-label="Volver al módulo Despacho de productos">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v5H4zM13 14h7v5h-7z"></path></svg>
          <span>Módulo</span>
        </a>
      </div>
    </header>

    <section class="pr-main-grid" aria-label="Registro de recepción">
      <article class="pr-weigh-panel card" aria-labelledby="prProductSelectorTitle">
        <div class="pr-section-heading">
          <h2 id="prProductSelectorTitle">Productos principales</h2>
          <div class="pr-product-picker-actions">
            <button id="prConfigureProducts" type="button" aria-label="Configurar los cuatro productos principales" aria-haspopup="dialog" aria-controls="prQuickSettingsDialog" disabled>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h4m4 0h10M3 18h10m4 0h4"/><circle cx="9" cy="6" r="2.5"/><circle cx="15" cy="18" r="2.5"/></svg>
              Configurar
            </button>
            <button id="prChooseAllProducts" type="button" aria-haspopup="dialog" aria-controls="prProductDialog" disabled>
              <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
              Todos los productos
            </button>
          </div>
        </div>

        <div id="prQuickProducts" class="pr-quick-products" role="group" aria-labelledby="prProductSelectorTitle">
          <span class="pr-product-loading">Cargando productos…</span>
        </div>

        <div class="pr-weigh-controls">
          <div id="prSelectedProduct" class="pr-selected-product" aria-live="polite">
            <span class="pr-selected-product-placeholder" aria-hidden="true">?</span>
            <span><small>Producto seleccionado</small><strong>Elige un producto</strong></span>
          </div>
          <div class="pr-mode-switch" role="group" aria-label="Origen del peso">
            <button id="prModeScale" type="button" aria-pressed="true">Balanza</button>
            <button id="prModeManual" type="button" aria-pressed="false">Peso manual</button>
          </div>
        </div>

        <section id="prScalePanel" class="pr-weight-panel" aria-label="Lectura de balanza">
          <div class="pr-weight-caption">
            <span id="prWeightOrigin">Peso en vivo</span>
            <span id="prReadingState">Esperando balanza</span>
            <button id="prScaleSettings" class="pr-action-button" type="button" aria-label="Ajustes de balanza" aria-haspopup="dialog" aria-controls="prScaleDialog" disabled>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h4m4 0h10M3 18h10m4 0h4"/><circle cx="9" cy="6" r="2.5"/><circle cx="15" cy="18" r="2.5"/></svg>
              Ajustes
            </button>
          </div>
          <output id="prScaleWeight" class="pr-weight-value" aria-label="Peso estable de la balanza">—<small>kg</small></output>
          <p id="prDeviceName" class="pr-device-name">Conecta la balanza para recibir una lectura estable.</p>
        </section>

        <section id="prManualPanel" class="pr-manual-panel" aria-label="Ingreso manual de peso" hidden>
          <label for="prManualWeight">
            <span>Peso recibido</span>
            <span class="pr-manual-input-wrap">
              <input id="prManualWeight" type="number" inputmode="none" autocomplete="off" min="0.001" max="999999999.999" step="0.001" placeholder="0.000" aria-describedby="prManualHelp" required readonly data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual"
                data-pdd-keypad-label="Peso recibido" data-pdd-keypad-value-label="Peso en kilogramos" data-pdd-keypad-hint="Ingresa un peso mayor a cero con hasta tres decimales." data-pdd-keypad-confirm-label="Usar peso" data-pdd-keypad-value-name="peso" data-pdd-keypad-value-article="un">
              <b>kg</b>
            </span>
          </label>
          <small id="prManualHelp">Toca el peso para abrir el teclado numérico.</small>
        </section>

        <div class="pr-registration">
          <button id="prSaveReceipt" class="pr-save-button" type="button" disabled>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9V3h12v6M6 18H3V9h18v9h-3M6 14h12v7H6zM17 12h1"/></svg>
            <span id="prSaveLabel">Registrar recepción e imprimir etiqueta</span>
          </button>
          <button id="prConfigureSticker" class="pr-action-button" type="button" aria-haspopup="dialog" aria-controls="prStickerDialog" disabled>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3h9l10 10-9 9L3 12Z"/><circle cx="8" cy="8" r="1.5"/></svg>
            Configurar etiqueta
          </button>
          <button id="prRetryPrint" class="pr-retry-print" type="button" hidden>Reimprimir última etiqueta</button>
          <div id="prMessage" class="pr-message" role="status" aria-live="polite">Cargando catálogo…</div>
        </div>
      </article>

      <aside class="pr-history-panel card">
        <div class="pr-section-heading">
          <h2>Recepciones recientes</h2>
          <button id="prRefreshHistory" class="pr-refresh-button" type="button" aria-label="Actualizar recepciones recientes">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 4v6h-6M3 20v-6h6M4 9a8.5 8.5 0 0 1 16-1l1 2M3 14l1 2a8.5 8.5 0 0 0 16-1"/></svg>
          </button>
        </div>
        <form id="prBarcodeLookupForm" class="pr-barcode-lookup">
          <label for="prBarcodeLookupInput">Código de barras</label>
          <small id="prBarcodeLookupHelp">Búsqueda automática con 13 dígitos</small>
          <div class="pr-barcode-lookup-control">
            {{-- El lector USB escribe directamente en este campo, incluso si no envía Enter. --}}
            <input id="prBarcodeLookupInput" type="text" inputmode="none" virtualkeyboardpolicy="manual" data-pdd-keyboard="off" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="13" pattern="[0-9]{13}" placeholder="Escanea el código" aria-describedby="prBarcodeLookupHelp">
            <button id="prEnterBarcode" type="button" aria-label="Escribir código con el teclado numérico" aria-haspopup="dialog" aria-controls="pddNumericKeypad">
              <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h.1M10 9h.1M14 9h.1M18 9h.1M6 12h.1M10 12h.1M14 12h.1M18 12h.1M8 15h8"/></svg>
            </button>
            <input id="prBarcodeDigits" type="text" data-pdd-keyboard="digits" readonly hidden inputmode="none" virtualkeyboardpolicy="manual" maxlength="13" pattern="[0-9]{13}"
              data-pdd-keypad-label="Código de barras" data-pdd-keypad-value-label="Código de la etiqueta" data-pdd-keypad-confirm-label="Buscar" data-pdd-keypad-hint="Ingresa los 13 dígitos de la etiqueta.">
            <button id="prBarcodeLookupButton" type="submit">Buscar</button>
          </div>
          <p id="prBarcodeLookupStatus" class="pr-barcode-lookup-status" role="status" aria-live="polite"></p>
          <div id="prBarcodeLookupResult" aria-live="polite"></div>
        </form>
        <div id="prHistoryList" class="pr-history-list" aria-live="polite"><div class="pr-empty-state">Cargando tickets…</div></div>
        <x-product-reception-pager target="prHistoryList" label="Páginas de recepciones recientes" />
      </aside>
    </section>

    <dialog id="prScaleDialog" class="pr-dialog pr-scale-dialog" aria-labelledby="prScaleTitle">
      <form id="prScaleForm">
        <header class="pr-dialog-head">
          <div><p>Recibir productos</p><h2 id="prScaleTitle">Ajustes de balanza</h2></div>
          <button type="button" data-pr-close="prScaleDialog" aria-label="Cerrar">×</button>
        </header>
        <div class="pr-scale-monitor">
          <div><span id="prScaleConnection"></span><strong id="prScalePreview">— kg</strong></div>
          <small>Último mensaje de la balanza</small>
          <code id="prScaleRaw">Sin datos</code>
        </div>
        <p id="prScaleHelp" class="pr-dialog-intro"></p>
        <fieldset>
          <legend>Peso recibido</legend>
          <div class="pr-scale-fields">
            <label>Si no indica la unidad
              <select name="unit">
                <option value="kg">Kilogramos (kg)</option><option value="g">Gramos (g)</option>
                <option value="lb">Libras (lb)</option><option value="oz">Onzas (oz)</option>
              </select>
            </label>
            <label>Si no indica el punto decimal
              <select name="decimals">
                <option value="0">Sin cambio · 1250</option><option value="1">1 decimal · 125,0</option>
                <option value="2">2 decimales · 12,50</option><option value="3">3 decimales · 1,250</option>
              </select>
            </label>
          </div>
          <details data-pr-settings="serial">
            <summary>Serial BT/USB</summary>
            <p class="pr-dialog-intro">Para Bluetooth clásico, empareja primero la balanza con el equipo. Usa los parámetros del puerto COM o USB que indique el fabricante.</p>
            <div class="pr-scale-fields">
              <label>Velocidad en baudios
                <select name="baudRate">
                  @foreach ([300, 600, 1200, 2400, 4800, 9600, 14400, 19200, 28800, 38400, 57600, 115200, 230400, 460800, 921600] as $rate)
                    <option value="{{ $rate }}">{{ $rate }}</option>
                  @endforeach
                </select>
              </label>
              <label>Paridad
                <select name="parity"><option value="none">Ninguna</option><option value="even">Par</option><option value="odd">Impar</option></select>
              </label>
              <label>Bits de datos
                <select name="dataBits"><option>8</option><option>7</option></select>
              </label>
              <label>Bits de parada
                <select name="stopBits"><option>1</option><option>2</option></select>
              </label>
              <label>Control de flujo
                <select name="flowControl"><option value="none">Ninguno</option><option value="hardware">Hardware (RTS/CTS)</option></select>
              </label>
            </div>
          </details>
          <details>
            <summary>Formato de los mensajes</summary>
            <div class="pr-scale-fields">
              <label>Envío de la balanza
                <select name="transmission">
                  <option value="continuous">Continuo · confirmar peso</option>
                  <option value="single">Un peso por pulsación</option>
                </select>
              </label>
              <label>Orden de los dígitos
                <select name="order"><option value="normal">Normal</option><option value="reverse">Invertido · 052.1 → 1.250</option></select>
              </label>
              <label>Codificación del texto
                <select name="encoding"><option value="auto">Automática</option><option value="utf-8">ASCII / UTF-8</option><option value="utf-16le">UTF-16 LE</option><option value="utf-16be">UTF-16 BE</option></select>
              </label>
              <label>Fin del mensaje
                <select name="framing">
                  <option value="auto">Automático · cierre o pausa</option>
                  <option value="line">Salto de línea o control</option>
                  <option value="equal">Signo igual (=)</option>
                  <option value="fixed">Longitud fija</option>
                  <option value="ble" data-pr-settings="ble">Una notificación BLE</option>
                </select>
              </label>
              <label id="prScaleWidth" hidden>Caracteres por peso
                <input name="width" type="number" min="1" max="128" step="1" data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual">
              </label>
            </div>
            <p class="pr-dialog-intro">Usa «Un peso por pulsación» solo si la balanza imprime un peso estable al pulsar su botón. Después de cada recepción confirma el cero con dos envíos.</p>
          </details>
          <details data-pr-settings="ble">
            <summary>Perfil BLE personalizado</summary>
            <p class="pr-dialog-intro">Deja los campos vacíos para detectar los perfiles habituales. Si el fabricante indica otros UUID para enviar texto, escríbelos y vuelve a pulsar «Conectar BLE».</p>
            <div class="pr-scale-fields">
              <label>UUID del servicio
                <input name="service" type="text" maxlength="36" placeholder="Ej. FFE0" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
              </label>
              <label>UUID de la característica
                <input name="characteristic" type="text" maxlength="36" placeholder="Ej. FFE1" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
              </label>
            </div>
          </details>
          <p class="pr-dialog-intro">Guarda los cambios y compara el peso con el indicador antes de registrar productos.</p>
          <p id="prScaleError" class="pr-message is-error" role="alert" hidden></p>
          <footer class="pr-dialog-actions">
            <button id="prForgetScale" class="pr-dialog-cancel" type="button">Olvidar balanza</button>
            <button class="pr-dialog-cancel" type="button" data-pr-close="prScaleDialog">Cancelar</button>
            <button class="pr-dialog-save" type="submit">Guardar ajustes</button>
          </footer>
        </fieldset>
      </form>
    </dialog>

    <dialog id="prStickerDialog" class="pr-dialog pr-sticker-dialog" aria-labelledby="prStickerTitle">
      <form id="prStickerForm">
        <fieldset>
          <header class="pr-dialog-head">
            <div><p>Recepción de productos</p><h2 id="prStickerTitle">Configurar etiqueta</h2></div>
            <button type="button" data-pr-close="prStickerDialog" aria-label="Cerrar">×</button>
          </header>
          <p class="pr-dialog-intro">Los cambios se aplican a las etiquetas nuevas y a las reimpresiones de esta sucursal.</p>
          <div class="pr-sticker-editor">
            <div class="pr-sticker-fields">
              <div>
                <div class="pr-sticker-label">
                  <label for="prStickerName">Nombre en la etiqueta</label>
                  <small id="prStickerNameHint">Opcional · 32 caracteres</small>
                </div>
                <input id="prStickerName" name="name" type="text" maxlength="32" autocomplete="off" placeholder="Ej. Avícola San José"
                  aria-describedby="prStickerNameHint" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
              </div>
              <div>
                <div class="pr-sticker-label">
                  <label for="prBarcodeHeight">Alto del código de barras</label>
                  <output for="prBarcodeHeight"></output>
                </div>
                <input id="prBarcodeHeight" name="barcode_height_mm" type="range" min="10" max="30.7" step="0.1">
              </div>
              <div>
                <div class="pr-sticker-label">
                  <label for="prLogoHeight">Alto del logo</label>
                  <output for="prLogoHeight"></output>
                </div>
                <input id="prLogoHeight" name="logo_height_mm" type="range" min="8" max="28.7" step="0.1">
              </div>
              <small>Si falta espacio, se reduce la otra altura para que todo quepa en la etiqueta.</small>
            </div>
            <figure class="pr-sticker-preview">
              <figcaption>Vista previa · 50 × 50 mm</figcaption>
              <div id="prStickerPreview"></div>
              <small>Peso y código de ejemplo</small>
            </figure>
          </div>
          <p id="prStickerStatus" class="pr-message" role="status" aria-live="polite"></p>
          <footer class="pr-dialog-actions">
            <button id="prResetSticker" class="pr-dialog-cancel" type="button">Restablecer</button>
            <button class="pr-dialog-cancel" type="button" data-pr-close="prStickerDialog">Cancelar</button>
            <button class="pr-dialog-save" type="submit">Guardar etiqueta</button>
          </footer>
        </fieldset>
      </form>
    </dialog>

    <dialog id="prProductDialog" class="pr-dialog pr-product-dialog" aria-labelledby="prProductDialogTitle">
      <section>
        <header class="pr-dialog-head">
          <div><p>Catálogo disponible</p><h2 id="prProductDialogTitle">Elegir producto</h2></div>
          <x-product-reception-pager target="prProductGrid" label="Páginas del catálogo" />
          <button type="button" data-pr-close="prProductDialog" aria-label="Cerrar">×</button>
        </header>
        <label class="pr-dialog-search">
          <span aria-hidden="true">⌕</span>
          <input id="prProductSearch" type="search" autocomplete="off" aria-label="Buscar producto" placeholder="Buscar producto por nombre…" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
        </label>
        <div id="prProductGrid" class="pr-product-grid" aria-live="polite"></div>
      </section>
    </dialog>

    <dialog id="prQuickSettingsDialog" class="pr-dialog pr-quick-settings-dialog" aria-labelledby="prQuickSettingsTitle">
      <section>
        <header class="pr-dialog-head">
          <div><p>Acceso rápido para recepción</p><h2 id="prQuickSettingsTitle">Configurar 4 productos</h2></div>
          <x-product-reception-pager target="prQuickResults" label="Páginas de productos para accesos rápidos" />
          <button type="button" data-pr-close="prQuickSettingsDialog" aria-label="Cerrar">×</button>
        </header>
        <p class="pr-dialog-intro">Elige cuatro productos activos. Aparecerán con su imagen en el cuadro principal.</p>
        <div id="prQuickSelection" class="pr-quick-selection" aria-label="Productos principales seleccionados"></div>
        <label class="pr-dialog-search">
          <span aria-hidden="true">⌕</span>
          <input id="prQuickSearch" type="search" autocomplete="off" aria-label="Filtrar productos para accesos rápidos" placeholder="Filtrar productos…" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
        </label>
        <div id="prQuickResults" class="pr-quick-results" aria-live="polite"></div>
        <small id="prQuickStatus" class="pr-quick-status" role="status" aria-live="polite"></small>
        <footer class="pr-dialog-actions">
          <button class="pr-dialog-cancel" type="button" data-pr-close="prQuickSettingsDialog">Cancelar</button>
          <button id="prSaveQuickProducts" class="pr-dialog-save" type="button" disabled>Guardar selección</button>
        </footer>
      </section>
    </dialog>

    @include('partials.product-reception-delete-dialog')
    @include('partials.product-dispatch-keyboards')
    @include('partials.system-credit')
  </main>
  <script type="module" src="{{ asset('js/despacho-productos-recepcion.js') }}?v={{ filemtime(public_path('js/despacho-productos-recepcion.js')) }}"></script>
</body>
</html>
