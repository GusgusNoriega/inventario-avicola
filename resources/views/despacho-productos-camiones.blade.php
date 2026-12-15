<!doctype html>
<html lang="es" class="truck-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Despacho en camiones | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  @include('partials.product-dispatch-keyboards-styles')
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-camiones.css') }}?v={{ filemtime(public_path('css/despacho-productos-camiones.css')) }}">
</head>
<body class="truck-page">
  <svg class="truck-icons" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">
    <symbol id="truckIcon" viewBox="0 0 24 24"><path d="M2 17V5h12v12H8m6-9h4l4 5v4h-2m-6 0h2M2 17h2M5 8v5m3-5v5m3-5v5"/><circle cx="6" cy="17" r="2"/><circle cx="18" cy="17" r="2"/></symbol>
    <symbol id="printIcon" viewBox="0 0 24 24"><path d="M6 9V3h12v6M6 18H3V9h18v9h-3M6 14h12v7H6zM17 12h1"/></symbol>
    <symbol id="scanIcon" viewBox="0 0 24 24"><path d="M3 8V4h4m10 0h4v4M3 16v4h4m10 0h4v-4M6 8v8m3-8v8m4-8v8m2-8v8m3-8v8"/></symbol>
    <symbol id="clientIcon" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-2a8 6 0 0 1 16 0v2"/></symbol>
    <symbol id="boxIcon" viewBox="0 0 24 24"><path d="m3 7 9-5 9 5v10l-9 5-9-5zM3 7l9 5 9-5M12 12v10M8 4.25l9 5.1"/></symbol>
  </svg>

  <main id="truckDispatch" data-user-id="{{ auth()->id() }}">
    <header class="truck-header">
      <span class="truck-logo"><svg aria-hidden="true"><use href="#truckIcon"/></svg></span>
      <div class="truck-title">
        <small>Despacho mayorista</small>
        <h1>Despacho en camiones</h1>
      </div>
      <strong id="truckBranch">Cargando sucursal…</strong>
      <button id="truckReprint" type="button" disabled>
        <svg aria-hidden="true"><use href="#printIcon"/></svg>Reimprimir último
      </button>
      <a class="truck-module" href="{{ route('despacho-productos.menu') }}" aria-label="Volver a Despacho de productos">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3h7v7H3zM14 3h7v7h-7zM3 14h7v7H3zM14 14h7v7h-7z"/></svg>Módulo
      </a>
    </header>

    <div class="truck-scanner">
      <label for="truckScanner">
        <svg aria-hidden="true"><use href="#scanIcon"/></svg>
        <span>Escanear para <b id="truckTarget">Carga 1</b></span>
      </label>
      <div class="truck-entry">
        {{-- Los lectores USB escriben directamente y pueden enviar varias etiquetas sin Enter. --}}
        <input id="truckScanner" type="text" inputmode="none" data-pdd-keyboard="digits" data-pdd-scanner="true" virtualkeyboardpolicy="manual" autocomplete="off" spellcheck="false" aria-label="Código de barras de recepción" placeholder="Escanea la etiqueta" maxlength="13" minlength="13" pattern="[0-9]{13}" readonly disabled>
        <button type="button" id="truckKeyboard" aria-label="Ingresar un código manualmente" aria-controls="pddNumericKeypad" aria-haspopup="dialog" disabled>
          <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M6 9h.1M10 9h.1M14 9h.1M18 9h.1M6 12h.1M10 12h.1M14 12h.1M18 12h.1M8 15h8"/></svg>
        </button>
        <input id="truckDigits" type="text" hidden readonly required inputmode="none" virtualkeyboardpolicy="manual" data-pdd-keyboard="digits" maxlength="13" minlength="13" pattern="[0-9]{13}" data-pdd-keypad-label="Etiqueta de recepción" data-pdd-keypad-value-label="Código de barras" data-pdd-keypad-confirm-label="Agregar" data-pdd-keypad-hint="Escribe los 13 dígitos de la etiqueta.">
      </div>
      <p id="truckMessage" role="status" aria-live="polite">Preparando las cargas…</p>
      <button type="button" id="truckReload" hidden>Reintentar</button>
    </div>

    <section class="truck-loads" aria-label="Cargas para despacho">
      @foreach ([1, 2, 3] as $number)
        <article class="truck-load" data-load="{{ $number }}" aria-labelledby="loadName{{ $number }}">
          <div class="load-heading">
            <button type="button" class="load-select" data-action="select" aria-pressed="false" disabled>
              <i></i><strong id="loadName{{ $number }}">Carga {{ $number }}</strong>
              <span class="load-active">Activa</span>
            </button>
            <span class="load-count">0 etiquetas</span>
          </div>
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
            <button type="button" data-action="clear" aria-label="Vaciar carga {{ $number }}" disabled>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M5 6l1 15h12l1-15M9 6V3h6v3M10 10v7m4-7v7"/></svg>
            </button>
            <button type="button" class="truck-primary" data-action="save" disabled>
              <svg aria-hidden="true"><use href="#printIcon"/></svg><span>Imprimir ticket</span>
            </button>
          </div>
        </article>
      @endforeach
    </section>
    @include('partials.system-credit')

    <dialog id="truckDestination" class="truck-modal" aria-labelledby="truckDestinationTitle">
      <div class="truck-editor">
        <header>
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
        <button id="truckPublic" type="button" data-client="" aria-pressed="true">Venta al público</button>
        <div id="truckClients" aria-live="polite"></div>
        <x-product-reception-pager target="truckClients" label="Páginas de clientes" />
        <footer>
          <strong id="truckChosen"></strong>
          <button type="button" class="truck-primary" id="truckApply">Aplicar destino</button>
        </footer>
      </div>
    </dialog>

    <dialog id="truckConfirm" class="truck-modal" aria-labelledby="truckConfirmTitle">
      <div class="truck-review">
        <header>
          <h2 id="truckConfirmTitle"></h2>
          <button type="button" data-close aria-label="Cerrar">×</button>
        </header>
        <strong id="truckRecipient"></strong>
        <span id="truckPlate"></span>
        <div id="truckSummary"></div>
        <p id="truckPrompt"></p>
        <footer>
          <button type="button" data-close>Cancelar</button>
          <button type="button" class="truck-primary" id="truckProceed"></button>
        </footer>
      </div>
    </dialog>
    @include('partials.product-dispatch-keyboards')
  </main>
  <script type="module" src="{{ asset('js/despacho-productos-camiones.js') }}?v={{ filemtime(public_path('js/despacho-productos-camiones.js')) }}"></script>
</body>
</html>
