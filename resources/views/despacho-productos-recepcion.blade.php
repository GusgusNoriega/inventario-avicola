<!doctype html>
<html lang="es" class="product-reception-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Recepción mayorista | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-recepcion.css') }}?v={{ filemtime(public_path('css/despacho-productos-recepcion.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-reception-page">
  <main id="productReception" class="pr-shell" data-api-base="/despacho-productos">
    <header class="pr-header card">
      <div class="pr-brand">
        <span class="pr-brand-mark" aria-hidden="true">DP</span>
        <div>
          <p>Despacho de productos · Recepción mayorista</p>
          <h1>Recibir productos</h1>
        </div>
      </div>
      <div class="pr-branch-meta">
        <span id="prBranchName">Cargando sucursal…</span>
        <strong id="prClock" aria-hidden="true">--:--</strong>
      </div>
      <div class="pr-header-actions">
        <span id="prScaleStatus" class="pr-status-chip is-offline"><i aria-hidden="true"></i><span>Balanza sin conectar</span></span>
        <button id="prConnectBle" class="pr-action-button" type="button">ᛒ <span>Conectar Bluetooth</span></button>
        <button id="prConnectSerial" class="pr-action-button is-secondary" type="button">USB <span>Conectar serial</span></button>
        <button id="prDisconnectScale" class="pr-action-button is-secondary" type="button" hidden>Desconectar</button>
        <a class="pr-module-link" href="{{ route('despacho-productos.menu') }}" aria-label="Volver al módulo Despacho de productos">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v5H4zM13 14h7v5h-7z"></path></svg>
          <span>Módulo</span>
        </a>
      </div>
    </header>

    <section class="pr-main-grid" aria-label="Registro de recepción">
      <article class="pr-weigh-panel card">
        <div class="pr-section-heading">
          <div>
            <p class="eyebrow">Una pesada a la vez</p>
            <h2>Registrar producto recibido</h2>
          </div>
          <span class="pr-single-badge">Recepción</span>
        </div>

        <section class="pr-product-selector" aria-labelledby="prProductSelectorTitle">
          <div class="pr-product-selector-head">
            <div><span>Catálogo de recepción</span><h3 id="prProductSelectorTitle">Productos principales</h3></div>
            <button id="prConfigureProducts" class="pr-configure-products" type="button" disabled>⚙ Configurar 4</button>
          </div>
          <div id="prQuickProducts" class="pr-quick-products" aria-label="Productos principales para recibir">
            <span class="pr-product-loading">Cargando productos…</span>
          </div>
          <div class="pr-product-picker-actions">
            <small>Selecciona un producto para iniciar una pesada.</small>
            <button id="prChooseAllProducts" type="button" aria-haspopup="dialog" aria-controls="prProductDialog">Todos los productos <span aria-hidden="true">⌕</span></button>
          </div>
          <div id="prSelectedProduct" class="pr-selected-product" aria-live="polite">
            <span class="pr-selected-product-placeholder" aria-hidden="true">?</span>
            <span><small>Producto seleccionado</small><strong>Selecciona uno para recibir</strong></span>
          </div>
        </section>

        <div class="pr-mode-switch" role="group" aria-label="Origen del peso">
          <button id="prModeScale" type="button" aria-pressed="true">Balanza</button>
          <button id="prModeManual" type="button" aria-pressed="false">Peso manual</button>
        </div>

        <section id="prScalePanel" class="pr-weight-panel" aria-label="Lectura de balanza">
          <div class="pr-weight-caption"><span id="prWeightOrigin">Peso en vivo · Bluetooth</span><span id="prReadingState">Esperando balanza</span></div>
          <output id="prScaleWeight" class="pr-weight-value" aria-label="Peso estable de la balanza">—<small>kg</small></output>
          <p id="prDeviceName" class="pr-device-name">Conecta la balanza para recibir una lectura estable.</p>
        </section>

        <section id="prManualPanel" class="pr-manual-panel" aria-label="Ingreso manual de peso" hidden>
          <label for="prManualWeight"><span>Peso recibido</span><span class="pr-manual-input-wrap"><input id="prManualWeight" type="number" inputmode="none" autocomplete="off" min="0.001" max="999999999.999" step="0.001" placeholder="0.000" aria-describedby="prManualHelp" required data-pdd-keypad-label="Peso recibido" data-pdd-keypad-value-label="Peso en kilogramos" data-pdd-keypad-hint="Ingresa un peso mayor a cero con hasta tres decimales." data-pdd-keypad-confirm-label="Usar peso" data-pdd-keypad-value-name="peso" data-pdd-keypad-value-article="un"><b>kg</b></span></label>
          <small id="prManualHelp">Toca el campo para abrir el teclado numérico e ingresar el peso en kilogramos.</small>
        </section>

        <div class="pr-registration-note"><span aria-hidden="true">ⓘ</span><p>Cada registro guarda un producto y una pesada con un código de barras para identificar ese ticket.</p></div>
        <button id="prSaveReceipt" class="pr-save-button" type="button" disabled>
          <span aria-hidden="true">▣</span><span id="prSaveLabel">Registrar recepción e imprimir etiqueta</span>
        </button>
        <div id="prMessage" class="pr-message" role="status" aria-live="polite">Cargando catálogo…</div>
        <button id="prRetryPrint" class="pr-retry-print" type="button" hidden>Reimprimir última etiqueta</button>
      </article>

      <aside class="pr-history-panel card">
        <div class="pr-section-heading">
          <div>
            <p class="eyebrow">Tickets guardados</p>
            <h2>Recepciones recientes</h2>
          </div>
          <button id="prRefreshHistory" class="pr-refresh-button" type="button" aria-label="Actualizar recepciones recientes">↻</button>
        </div>
        <p class="pr-history-intro">Escanea el código de barras de la etiqueta para consultar esa pesada o volver a imprimirla.</p>
        <form id="prBarcodeLookupForm" class="pr-barcode-lookup">
          <label for="prBarcodeLookupInput">Buscar pesada por código de barras</label>
          <div class="pr-barcode-lookup-control">
            <input id="prBarcodeLookupInput" type="text" inputmode="numeric" autocomplete="off" autocapitalize="off" spellcheck="false" maxlength="13" pattern="[0-9]{13}" placeholder="Escanea aquí" aria-describedby="prBarcodeLookupHelp">
            <button id="prBarcodeLookupButton" type="submit">Buscar</button>
          </div>
          <small id="prBarcodeLookupHelp">Escanea aquí: al recibir los 13 números, el sistema buscará automáticamente. El código queda visible y seleccionado para el siguiente escaneo.</small>
          <p id="prBarcodeLookupStatus" class="pr-barcode-lookup-status" role="status" aria-live="polite"></p>
          <div id="prBarcodeLookupResult" aria-live="polite"></div>
        </form>
        <div id="prHistoryList" class="pr-history-list" aria-live="polite"><div class="pr-empty-state">Cargando tickets…</div></div>
      </aside>
    </section>

    <dialog id="prProductDialog" class="pr-dialog pr-product-dialog" aria-labelledby="prProductDialogTitle">
      <section>
        <header class="pr-dialog-head">
          <div><p>Catálogo disponible</p><h2 id="prProductDialogTitle">Elegir producto</h2></div>
          <button type="button" data-pr-close="prProductDialog" aria-label="Cerrar">×</button>
        </header>
        <label class="pr-dialog-search">
          <span aria-hidden="true">⌕</span>
          <input id="prProductSearch" type="search" autocomplete="off" aria-label="Buscar producto" placeholder="Buscar producto por nombre…">
        </label>
        <div id="prProductGrid" class="pr-product-grid" aria-live="polite"></div>
      </section>
    </dialog>

    <dialog id="prQuickSettingsDialog" class="pr-dialog pr-quick-settings-dialog" aria-labelledby="prQuickSettingsTitle">
      <section>
        <header class="pr-dialog-head">
          <div><p>Acceso rápido para recepción</p><h2 id="prQuickSettingsTitle">Configurar 4 productos</h2></div>
          <button type="button" data-pr-close="prQuickSettingsDialog" aria-label="Cerrar">×</button>
        </header>
        <p class="pr-dialog-intro">Elige cuatro productos activos. Aparecerán con su imagen en el cuadro principal.</p>
        <div id="prQuickSelection" class="pr-quick-selection" aria-label="Productos principales seleccionados"></div>
        <label class="pr-dialog-search">
          <span aria-hidden="true">⌕</span>
          <input id="prQuickSearch" type="search" autocomplete="off" aria-label="Filtrar productos para accesos rápidos" placeholder="Filtrar productos…">
        </label>
        <div id="prQuickResults" class="pr-quick-results" aria-live="polite"></div>
        <small id="prQuickStatus" class="pr-quick-status" role="status" aria-live="polite"></small>
        <footer class="pr-dialog-actions">
          <button class="pr-dialog-cancel" type="button" data-pr-close="prQuickSettingsDialog">Cancelar</button>
          <button id="prSaveQuickProducts" class="pr-dialog-save" type="button" disabled>Guardar selección</button>
        </footer>
      </section>
    </dialog>

    <x-product-dispatch-numeric-keypad />
    @include('partials.system-credit')
  </main>
  <script type="module" src="{{ asset('js/despacho-productos-recepcion.js') }}?v={{ filemtime(public_path('js/despacho-productos-recepcion.js')) }}"></script>
</body>
</html>
