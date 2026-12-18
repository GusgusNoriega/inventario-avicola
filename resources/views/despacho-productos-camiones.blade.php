<!doctype html>
<html lang="es" class="product-reception-root truck-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Despacho en camiones | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-recepcion.css') }}?v={{ filemtime(public_path('css/despacho-productos-recepcion.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-camiones.css') }}?v={{ filemtime(public_path('css/despacho-productos-camiones.css')) }}">
</head>
<body class="product-reception-page truck-page">
  <svg class="truck-icons" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
    <symbol id="printIcon" viewBox="0 0 24 24"><path d="M6 9V3h12v6M6 18H3V9h18v9h-3M6 14h12v7H6zM17 12h1"/></symbol>
    <symbol id="scanIcon" viewBox="0 0 24 24"><path d="M3 8V4h4m10 0h4v4M3 16v4h4m10 0h4v-4M6 8v8m3-8v8m4-8v8m2-8v8m3-8v8"/></symbol>
    <symbol id="clientIcon" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 6 0 0 1 16 0v2"/></symbol>
    <symbol id="priceIcon" viewBox="0 0 24 24"><path d="M4 16 17 3l4 4L8 20l-5 1zM14 6l4 4"/></symbol>
    <symbol id="restoreIcon" viewBox="0 0 24 24"><path d="M3 4v6h6M3 10a9 9 0 1 1 2 9"/></symbol>
  </svg>

  <main id="truckDispatch" class="pr-shell" data-user-id="{{ auth()->id() }}">
    <header class="pr-header card">
      <div class="pr-brand">
        <span class="pr-brand-mark" aria-hidden="true">DP</span>
        <div>
          <p>Despacho de productos</p>
          <h1>Despacho en camiones</h1>
        </div>
      </div>
      <div class="pr-branch-meta">
        <span id="truckBranch">Cargando sucursal…</span>
        <strong id="truckClock" aria-hidden="true">--:--</strong>
      </div>
      <div class="pr-header-actions">
        <button id="truckTextSize" type="button" class="pr-action-button" aria-label="Letra grande" aria-pressed="false">
          <b aria-hidden="true">Aa</b><span>Letra grande</span>
        </button>
        <button id="truckReprint" class="pr-action-button" type="button" disabled>
          <svg aria-hidden="true"><use href="#printIcon"/></svg>Reimprimir último
        </button>
        <a class="pr-module-link" href="{{ route('despacho-productos.menu') }}" aria-label="Volver al módulo Despacho de productos">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v5H4zM13 14h7v5h-7z"/></svg>Módulo
        </a>
      </div>
    </header>

    <div class="truck-scanner card">
      <label for="truckScanner">
        <svg aria-hidden="true"><use href="#scanIcon"/></svg>
        <span>Escanear para <strong id="truckTarget">Carga 1</strong></span>
      </label>
      <div class="truck-entry">
        {{-- Los lectores USB escriben directamente y pueden enviar varias etiquetas sin Enter. --}}
        <input id="truckScanner" type="text" inputmode="none" data-pdd-keyboard="digits" data-pdd-scanner="true" virtualkeyboardpolicy="manual" autocomplete="off" spellcheck="false" aria-label="Código de barras de recepción" aria-describedby="truckTarget truckMessage" placeholder="Escanea la etiqueta" maxlength="13" minlength="13" pattern="[0-9]{13}" readonly disabled>
        <button type="button" class="pr-action-button" id="truckKeyboard" aria-label="Ingresar un código manualmente" aria-controls="pddNumericKeypad" aria-haspopup="dialog" disabled>
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h.1M10 9h.1M14 9h.1M18 9h.1M6 12h.1M10 12h.1M14 12h.1M18 12h.1M8 15h8"/></svg>
          <span>Digitar código</span>
        </button>
        <input id="truckDigits" type="text" hidden readonly required inputmode="none" virtualkeyboardpolicy="manual" data-pdd-keyboard="digits" maxlength="13" minlength="13" pattern="[0-9]{13}" data-pdd-keypad-label="Etiqueta de recepción" data-pdd-keypad-value-label="Código de barras" data-pdd-keypad-confirm-label="Agregar" data-pdd-keypad-hint="Escribe los 13 dígitos de la etiqueta.">
      </div>
      <div class="truck-feedback">
        <p id="truckMessage" role="status" aria-live="polite">Preparando las cargas…</p>
        <button type="button" class="pr-action-button" id="truckReload" hidden>Reintentar</button>
      </div>
    </div>

    <section class="truck-loads" aria-label="Cargas para despacho">
      @foreach ([1, 2, 3] as $number)
        <article class="truck-load card" data-load="{{ $number }}" aria-labelledby="loadName{{ $number }}">
          <button type="button" class="load-select" data-action="select" aria-controls="loadBody{{ $number }}" aria-pressed="false" disabled>
            <strong id="loadName{{ $number }}">Carga {{ $number }}</strong>
            <span class="load-active"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m5 12 5 5L20 6"/></svg>Activa</span>
            <span class="load-count">0 etiquetas</span>
          </button>
          <div id="loadBody{{ $number }}" class="load-body">
            <button type="button" class="load-destination" data-action="destination" aria-haspopup="dialog" aria-controls="truckDestination" disabled>
              <svg aria-hidden="true"><use href="#clientIcon"/></svg>
              <span><strong>Venta al público</strong><small>Asignar cliente o placa</small></span>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
            </button>
            <div id="loadItems{{ $number }}" class="load-items" aria-live="polite"></div>
            <x-product-reception-pager target="loadItems{{ $number }}" label="Etiquetas de la carga {{ $number }}" />
            <div class="load-totals">
              <span>Peso total<strong data-weight>0,000 kg</strong></span>
              <span>Importe<strong data-amount>—</strong></span>
            </div>
            <div class="load-actions">
              <button type="button" class="pr-action-button" data-action="clear" aria-label="Vaciar carga {{ $number }}" aria-haspopup="dialog" aria-controls="truckConfirm" disabled>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M5 6l1 15h12l1-15M9 6V3h6v3M10 10v7m4-7v7"/></svg><span>Vaciar</span>
              </button>
              <button type="button" class="pr-save-button" data-action="save" aria-label="Imprimir ticket de la carga {{ $number }}" aria-haspopup="dialog" aria-controls="truckConfirm" disabled>
                <svg aria-hidden="true"><use href="#printIcon"/></svg><span>Imprimir ticket</span>
              </button>
            </div>
          </div>
        </article>
      @endforeach
    </section>
    @include('partials.system-credit')

    <dialog id="truckScanIssue" class="truck-modal pr-dialog" aria-labelledby="truckScanTitle" aria-describedby="truckScanReason">
      <div class="truck-scan-review">
        <header class="pr-dialog-head">
          <h2 id="truckScanTitle" tabindex="-1" autofocus></h2>
          <button type="button" data-close aria-label="Cerrar aviso">×</button>
        </header>
        <div class="truck-scan-body">
          <p id="truckScanReason"></p>
          <dl id="truckScanDetails"></dl>
        </div>
        <footer class="pr-dialog-actions">
          <button type="button" class="pr-dialog-save" id="truckScanContinue" data-close>Volver al lector</button>
        </footer>
      </div>
    </dialog>

    <dialog id="truckDestination" class="truck-modal pr-dialog" aria-labelledby="truckDestinationTitle">
      <div class="truck-editor">
        <header class="pr-dialog-head">
          <h2 id="truckDestinationTitle">Destino de la carga</h2>
          <button type="button" data-close aria-label="Cerrar">×</button>
        </header>
        <div class="truck-fields">
          <label>Placa o referencia (opcional)
            <input id="truckReference" type="text" autocomplete="off" maxlength="60" placeholder="Ej. ABC-123 o Ruta norte" data-pdd-keyboard="text" inputmode="none" virtualkeyboardpolicy="manual" readonly>
          </label>
          <label>Buscar cliente
            <input id="truckSearch" type="search" autocomplete="off" placeholder="Nombre, documento o teléfono" data-pdd-keyboard="text" inputmode="none" virtualkeyboardpolicy="manual" readonly>
          </label>
        </div>
        <button id="truckPublic" type="button" class="pr-action-button" data-client="" aria-pressed="true">
          <svg aria-hidden="true"><use href="#clientIcon"/></svg>Venta al público
        </button>
        <div id="truckClients" aria-live="polite"></div>
        <x-product-reception-pager target="truckClients" label="Páginas de clientes" />
        <footer class="pr-dialog-actions">
          <strong id="truckChosen" aria-live="polite"></strong>
          <button type="button" class="pr-dialog-save" id="truckApply">Aplicar destino</button>
        </footer>
      </div>
    </dialog>

    <dialog id="truckConfirm" class="truck-modal pr-dialog" aria-labelledby="truckConfirmTitle" aria-describedby="truckRecipient truckPlate truckSummary truckPrompt">
      <div class="truck-review">
        <header class="pr-dialog-head">
          <h2 id="truckConfirmTitle"></h2>
          <button type="button" data-close aria-label="Cerrar">×</button>
        </header>
        <strong id="truckRecipient"></strong>
        <span id="truckPlate"></span>
        <div id="truckSummary" aria-live="polite"></div>
        <section id="truckPrices" aria-labelledby="truckPricesTitle" hidden>
          <h3 id="truckPricesTitle">Toca el precio del producto para cambiarlo</h3>
          <div id="truckPriceList"></div>
          <x-product-reception-pager target="truckPriceList" label="Precios por producto" />
        </section>
        <p id="truckPrompt" role="status"></p>
        <footer class="pr-dialog-actions">
          <button type="button" class="pr-dialog-cancel" data-close>Cancelar</button>
          <button type="button" class="pr-dialog-save" id="truckProceed"></button>
        </footer>
      </div>
    </dialog>
    <input id="truckUnitPrice" type="number" hidden readonly required inputmode="none" virtualkeyboardpolicy="manual" data-pdd-keyboard="numeric" min="0.0001" max="9999999999.9999" step="0.0001" data-pdd-keypad-confirm-label="Aplicar precio">
    @include('partials.product-dispatch-keyboards')
  </main>
  <script type="module" src="{{ asset('js/despacho-productos-camiones.js') }}?v={{ filemtime(public_path('js/despacho-productos-camiones.js')) }}"></script>
</body>
</html>
