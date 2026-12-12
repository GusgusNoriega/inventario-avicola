<!doctype html>
<html lang="es" class="product-reception-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Recepción mayorista | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-recepcion.css') }}?v={{ filemtime(public_path('css/despacho-productos-recepcion.css')) }}">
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

        <label class="pr-product-field" for="prProduct">
          <span>Producto</span>
          <select id="prProduct" required disabled>
            <option value="">Cargando productos…</option>
          </select>
          <small id="prProductHelp">Elige un producto activo del catálogo de Despacho de productos.</small>
        </label>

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
          <label for="prManualWeight"><span>Peso recibido</span><span class="pr-manual-input-wrap"><input id="prManualWeight" type="text" inputmode="decimal" autocomplete="off" maxlength="14" placeholder="0.000" aria-describedby="prManualHelp"><b>kg</b></span></label>
          <small id="prManualHelp">Ingresa el peso neto en kilogramos. Puedes usar coma o punto decimal.</small>
        </section>

        <div class="pr-registration-note"><span aria-hidden="true">ⓘ</span><p>Cada registro contiene un solo producto y una sola pesada. Al guardarlo se conserva el ticket y se abre la impresión de su etiqueta QR.</p></div>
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
        <p class="pr-history-intro">Vuelve a imprimir una etiqueta sin registrar de nuevo la pesada.</p>
        <div id="prHistoryList" class="pr-history-list" aria-live="polite"><div class="pr-empty-state">Cargando tickets…</div></div>
      </aside>
    </section>

    @include('partials.system-credit')
  </main>
  <script type="module" src="{{ asset('js/despacho-productos-recepcion.js') }}?v={{ filemtime(public_path('js/despacho-productos-recepcion.js')) }}"></script>
</body>
</html>
