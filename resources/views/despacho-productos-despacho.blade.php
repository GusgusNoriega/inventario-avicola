<!doctype html>
@php
  $productStation = $productStation ?? 1;
  $secondStation = $productStation === 2;
  $twoStations = app(\App\Services\ModuleAvailabilityService::class)->isEnabled('MODULO_DESPACHO_PRODUCTOS_2');
@endphp
<html lang="es" class="product-dispatch-operation-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Despacho de productos{{ $twoStations ? " · Puesto $productStation" : '' }} | Sistema Pollos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-despacho.css') }}?v={{ filemtime(public_path('css/despacho-productos-despacho.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="pdd-page">
  <main
    id="productDispatchStation"
    class="pdd-station"
    data-user-id="{{ auth()->id() ?? 'anonymous' }}"
    data-station="{{ $productStation }}"
    data-dual="{{ $twoStations ? 1 : 0 }}"
    data-api-base="{{ $secondStation ? '/despacho-productos/despacho-2' : '/despacho-productos' }}"
  >
    <div id="pddZoomSurface" class="pdd-zoom-surface">
    <header class="pdd-topbar">
      <div class="pdd-brand">
        <span class="pdd-brand-mark" aria-hidden="true">DP{{ $twoStations ? $productStation : '' }}</span>
        <div>
          @if ($twoStations)
            <p>Puesto {{ $productStation }} · <a class="pdd-other-station" href="{{ $secondStation ? route('despacho-productos.despacho') : route('despacho-productos.despacho-2') }}" target="_blank" rel="noopener">Abrir puesto {{ $secondStation ? 1 : 2 }} ↗</a></p>
          @else
            <p>Estación de venta avícola</p>
          @endif
          <h1>Despacho de productos</h1>
        </div>
      </div>

      <div class="pdd-branch-meta">
        <span id="pddBranchName">Cargando sucursal…</span>
        <strong id="pddClock" aria-hidden="true">--:--</strong>
      </div>

      <div class="pdd-top-actions">
        <span id="pddScaleStatus" class="pdd-status-chip is-offline">
          <i aria-hidden="true"></i><span>Balanza sin conectar</span>
        </span>
        <button id="pddOpenScaleSettings" class="pdd-icon-action" type="button" aria-haspopup="dialog" aria-controls="pddScaleDialog" disabled>
          <span aria-hidden="true">⚙</span><span>{{ $secondStation ? 'Balanzas' : 'Balanza' }}</span>
        </button>
        <a
          id="pddOpenCustomerDisplay"
          class="pdd-icon-action pdd-customer-display-action"
          href="{{ $secondStation ? route('despacho-productos.despacho-2.pantalla-cliente') : route('despacho-productos.pantalla-cliente') }}"
          target="pantalla-cliente-productos{{ $secondStation ? '-2' : '' }}"
          aria-label="Abrir pantalla del cliente"
        >
          <span aria-hidden="true">▣</span><span>Pantalla</span>
        </a>
        @if ($secondStation)
          <button id="pddToggleCustomerDisplayPrices" class="pdd-icon-action pdd-customer-display-price-action" type="button" aria-pressed="true" aria-label="Ocultar precio del producto actual en la pantalla del cliente" disabled>
            <span aria-hidden="true">$</span><span data-pdd-customer-display-price-label>Ocultar precio</span>
          </button>
        @endif
        <button id="pddOpenViewSettings" class="pdd-icon-action pdd-view-settings-action" type="button" aria-haspopup="dialog" aria-controls="pddViewDialog">
          <span aria-hidden="true">Aa</span>
          <span class="pdd-action-label"><span>Configuración</span><span>Ajustes</span></span>
        </button>
        <a class="pdd-menu-action" href="{{ route('despacho-productos.menu') }}" aria-label="Volver al módulo Despacho de productos">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h7v7H4zM13 5h7v7h-7zM4 14h7v5H4zM13 14h7v5h-7z"></path></svg>
          <span>Módulo</span>
        </a>
      </div>
    </header>

    <section class="pdd-capture-deck" aria-label="Captura de producto y peso">
      <article class="pdd-product-panel pdd-panel">
        @if ($secondStation)
          <div class="pdd-scale-pair" role="group" aria-label="Elige la balanza para capturar el peso">
            @foreach ([1, 2] as $index => $scaleNumber)
              <button type="button" class="pdd-scale-choice" data-pdd-scale="{{ $index }}" aria-pressed="{{ $index === 0 ? 'true' : 'false' }}" aria-controls="pddLiveWeight pddAmountPreview pddCaptureWeight">
                <span class="pdd-scale-choice-head">Balanza {{ $scaleNumber }}<i aria-hidden="true">✓</i></span>
                <span class="pdd-scale-value"><b data-scale-weight>—</b> kg</span>
                <span class="pdd-scale-detail"><span>Bruto</span><span data-scale-status>Sin conexión</span></span>
              </button>
            @endforeach
          </div>
        @endif
        <div class="pdd-product-scale-row">
          <button id="pddProductMedia" class="pdd-product-media" type="button" aria-label="Elegir producto" aria-haspopup="dialog" aria-controls="pddProductDialog">
            <span class="pdd-media-placeholder"><b>?</b><small>Elige un producto</small></span>
          </button>

          <div class="pdd-scale-reading-wrap">
            <div class="pdd-scale-reading-head">
              <span class="pdd-scale-reading-origin">
                <span id="pddWeightSource">Peso neto · Sin lectura</span>
                <button id="pddClearManualWeight" type="button" hidden>Volver a balanza</button>
              </span>
              <span id="pddReadingState">Esperando peso</span>
            </div>
            <output id="pddLiveWeight" class="pdd-live-weight" aria-label="Peso neto actual">---<small>kg</small></output>
            <div class="pdd-amount-preview">
                <span>{{ $secondStation ? 'Importe' : 'Importe de la pesada' }}</span>
              <output id="pddAmountPreview" aria-label="Importe de la pesada actual">S/ --</output>
            </div>
            <div class="pdd-scale-actions">
              <button id="pddManualWeight" class="pdd-secondary-touch" type="button" aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false">
                <span aria-hidden="true">✎</span> Manual
              </button>
              <button id="pddCaptureWeight" class="pdd-capture-touch" type="button" disabled>
                <span aria-hidden="true">◎</span> Capturar<span id="pddCaptureSource"></span>
              </button>
            </div>
          </div>
        </div>
      </article>

      <article class="pdd-config-panel pdd-panel">
        <div class="pdd-config-head">
          <div><span>Pesada</span><strong id="pddSelectedVariantLabel">Producto base</strong></div>
        </div>

        <div class="pdd-fields-grid">
          <label>
            <span class="pdd-field-caption">Cantidad</span>
            <span class="pdd-touch-number-input">
              <input id="pddQuantity" type="number" min="0" max="100000" step="1" inputmode="none" value="0" readonly required data-pdd-keypad-label="Cantidad de aves o elementos" data-pdd-keypad-value-label="Cantidad seleccionada" data-pdd-keypad-confirm-label="Usar cantidad" data-pdd-keypad-value-name="cantidad" aria-label="Cantidad de aves o elementos: 0. Presiona para cambiarla con el teclado táctil." aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual">
              <b aria-hidden="true">und</b>
            </span>
          </label>
          <label class="pdd-price-field">
            <span class="pdd-field-caption">Precio</span>
            <span class="pdd-price-input">
              <b id="pddPriceCurrency" aria-hidden="true">S/</b>
              <input id="pddUnitPrice" type="number" min="0.01" max="9999999999.99" step="0.01" inputmode="none" placeholder="0.00" readonly required data-pdd-keypad-label="Precio de la pesada" data-pdd-keypad-value-label="Precio seleccionado" data-pdd-keypad-confirm-label="Usar precio" data-pdd-keypad-value-name="precio" data-pdd-keypad-value-article="un" aria-label="Precio de la pesada. Presiona para cambiarlo con el teclado táctil." aria-describedby="pddPriceMode pddPriceError" aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" disabled data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual">
            </span>
            <small id="pddPriceMode">Sin producto</small>
          </label>
          <label>
            <span class="pdd-field-caption">Tara</span>
            <span class="pdd-touch-number-input">
              <input id="pddTare" type="number" min="0" max="1000000" step="0.001" inputmode="none" value="0.000" readonly data-pdd-keypad-label="Tara en kilogramos" data-pdd-keypad-value-label="Tara (kg)" data-pdd-keypad-confirm-label="Usar tara" data-pdd-keypad-value-name="tara" data-pdd-keypad-hint="Usa hasta 3 decimales: 1.250 kg equivale a 1 kilo y 250 gramos; 0.050 kg son 50 gramos." aria-label="Tara en kilogramos: 0.000. Presiona para cambiarla con el teclado táctil." aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual">
              <b aria-hidden="true">kg</b>
            </span>
          </label>
          <div class="pdd-gross-preview">
            <span>Peso bruto</span>
            <strong id="pddGrossPreview">--- kg</strong>
          </div>
          <small id="pddPriceError" class="pdd-field-error" role="status" hidden></small>
        </div>

        <div class="pdd-waste-strip">
          <label class="pdd-waste-unit-control">
            <span class="pdd-field-caption">Merma/u</span>
            <span class="pdd-touch-number-input">
              <input id="pddWastePerUnit" type="number" min="0" max="1000000" step="1" inputmode="none" value="0" readonly data-pdd-keypad-label="Merma por unidad en gramos" data-pdd-keypad-value-label="Merma por unidad" data-pdd-keypad-confirm-label="Usar merma" data-pdd-keypad-value-name="merma por unidad" aria-label="Merma por unidad en gramos: 0. Presiona para cambiarla con el teclado táctil." aria-describedby="pddWasteHint" aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual">
              <b aria-hidden="true">g/u</b>
            </span>
          </label>
          <div id="pddWastePresets" class="pdd-waste-presets" role="group" aria-label="Mermas estándar">
            <button type="button" data-pdd-waste-preset="0" aria-pressed="true"><span>M1</span><strong>0 g</strong></button>
            <button type="button" data-pdd-waste-preset="1" aria-pressed="false"><span>M2</span><strong>50 g</strong></button>
            <button type="button" data-pdd-waste-preset="2" aria-pressed="false"><span>M3</span><strong>100 g</strong></button>
            <button type="button" data-pdd-waste-preset="3" aria-pressed="false"><span>M4</span><strong>150 g</strong></button>
          </div>
          <small id="pddWasteHint" class="pdd-waste-hint" aria-live="polite"></small>
        </div>

        <div class="pdd-variations-block">
          <div id="pddVariations" class="pdd-variations-slider" role="listbox" aria-label="Variaciones del producto">
            <span class="pdd-variation-empty">Elige producto</span>
          </div>
        </div>
      </article>

      <article class="pdd-quick-panel pdd-panel" aria-labelledby="pddQuickProductsTitle">
        <div class="pdd-quick-heading">
          <strong id="pddQuickProductsTitle">Rápidos</strong>
          <button id="pddQuickAllProducts" type="button" aria-haspopup="dialog" aria-controls="pddProductDialog">Todos</button>
        </div>
        <div id="pddQuickProducts" class="pdd-quick-products" aria-label="Productos de acceso rápido">
          <span class="pdd-quick-empty">Cargando…</span>
        </div>
      </article>
    </section>

    <section class="pdd-workspace" aria-label="Ocho listas de despacho">
      <div class="pdd-lists-area">
        <div id="pddLists" class="pdd-lists-grid"></div>
      </div>

      <aside class="pdd-action-rail" aria-label="Acciones del ticket activo">
        <button id="pddAssignClient" class="pdd-rail-action is-client" type="button" aria-haspopup="dialog" aria-controls="pddClientDialog">
          <span aria-hidden="true">♙</span><span><b id="pddClientActionLabel">Asignar cliente</b><small id="pddClientActionDetail">Venta al público</small></span>
        </button>
        <div class="pdd-ticket-total">
          <span>Total de la lista</span>
          <strong id="pddTicketTotal">S/ 0.00</strong>
          <small id="pddTicketSummary">0 pesadas · 0.00 kg netos</small>
        </div>
        <button id="pddSave" class="pdd-save-button is-secondary" type="button" disabled>
          <span aria-hidden="true">✓</span><span><b>Guardar</b><small>Sin imprimir</small></span>
        </button>
        <button id="pddSavePrint" class="pdd-save-button is-primary" type="button" disabled>
          <span aria-hidden="true">▣</span><span><b>Guardar e imprimir</b><small>Ticket de despacho</small></span>
        </button>
      </aside>
    </section>

    </div>

    <div class="pdd-notifications">
      <p id="pddMessage" class="pdd-message-live" role="status" aria-live="polite">Preparando la estación de despacho…</p>

      <section id="pddLastTicket" class="pdd-ticket-toast" hidden aria-live="polite">
        <div><strong id="pddLastTicketTitle">Ticket guardado</strong><span id="pddLastTicketDetail"></span></div>
        <button id="pddRetryPrint" type="button" hidden>Reintentar impresión</button>
        <button id="pddDismissTicket" type="button" aria-label="Cerrar aviso">×</button>
      </section>
    </div>
  </main>

  <dialog id="pddProductDialog" class="pdd-dialog pdd-product-dialog" aria-labelledby="pddProductDialogTitle">
    <section>
      <header class="pdd-dialog-head">
        <div><p>Catálogo disponible</p><h2 id="pddProductDialogTitle">Elegir producto</h2></div>
        <button type="button" data-pdd-close="pddProductDialog" aria-label="Cerrar">×</button>
      </header>
      <label class="pdd-dialog-search">
        <span aria-hidden="true">⌕</span>
        <input id="pddProductSearch" type="search" autocomplete="off" aria-label="Buscar producto" placeholder="Buscar por nombre o variación…" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
      </label>
      <div id="pddProductGrid" class="pdd-product-grid"></div>
    </section>
  </dialog>

  <input id="pddManualInput" type="number" min="0.01" max="999999999.99" step="0.01" inputmode="none" readonly required hidden data-pdd-keypad-label="Colocar peso manual" data-pdd-keypad-value-label="Peso neto (kg)" data-pdd-keypad-confirm-label="Mostrar este peso" data-pdd-keypad-value-name="peso" data-pdd-keypad-value-article="un" data-pdd-keypad-hint="El valor se usará directamente como peso neto, sin aplicar merma ni tara." data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual">

  <dialog id="pddClientDialog" class="pdd-dialog pdd-client-dialog" aria-labelledby="pddClientDialogTitle">
    <section>
      <header class="pdd-dialog-head">
        <div><p>Ticket activo</p><h2 id="pddClientDialogTitle">Asignar cliente</h2></div>
        <button type="button" data-pdd-close="pddClientDialog" aria-label="Cerrar">×</button>
      </header>
      <button id="pddPublicSale" class="pdd-public-client" type="button">
        <span aria-hidden="true">👥</span><span><strong>Venta al público</strong><small>Guarda el ticket sin un cliente registrado.</small></span>
      </button>
      <label class="pdd-dialog-search">
        <span aria-hidden="true">⌕</span>
        <input id="pddClientSearch" type="search" autocomplete="off" aria-label="Buscar cliente" placeholder="Buscar nombre, documento o teléfono…" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
      </label>
      <div id="pddClientList" class="pdd-client-list"></div>
    </section>
  </dialog>

  <dialog id="pddEditDialog" class="pdd-dialog pdd-edit-dialog" aria-labelledby="pddEditDialogTitle">
    <form id="pddEditForm">
      <header class="pdd-dialog-head">
        <div><p>Detalle completo</p><h2 id="pddEditDialogTitle">Editar pesada</h2></div>
        <button type="button" data-pdd-close="pddEditDialog" aria-label="Cerrar">×</button>
      </header>
      <div class="pdd-edit-grid">
        <label><span>Producto</span><select id="pddEditProduct" required></select></label>
        <label><span>Variación</span><select id="pddEditVariation"></select></label>
        <label><span>Cantidad</span><input id="pddEditQuantity" type="number" min="0" max="100000" step="1" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
        <label><span>Peso leído (kg)</span><input id="pddEditWeight" type="number" min="0" max="1000000000" step="0.01" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
        <label><span>Tara (kg)</span><input id="pddEditTare" type="number" min="0" max="1000000" step="0.001" inputmode="none" readonly required data-pdd-keypad-label="Tara en kilogramos" data-pdd-keypad-value-label="Tara (kg)" data-pdd-keypad-confirm-label="Usar tara" data-pdd-keypad-value-name="tara" data-pdd-keypad-hint="Usa hasta 3 decimales: 1.250 kg equivale a 1 kilo y 250 gramos; 0.050 kg son 50 gramos." aria-label="Tara en kilogramos. Presiona para cambiarla con el teclado táctil." aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual"></label>
        <label class="pdd-edit-price-field"><span>Precio</span><input id="pddEditPrice" type="number" min="0.01" max="9999999999.99" step="0.01" inputmode="none" readonly required data-pdd-keypad-label="Precio de la pesada" data-pdd-keypad-value-label="Precio seleccionado" data-pdd-keypad-confirm-label="Usar precio" data-pdd-keypad-value-name="precio" data-pdd-keypad-value-article="un" aria-label="Precio de la pesada. Presiona para cambiarlo con el teclado táctil." aria-haspopup="dialog" aria-controls="pddNumericKeypad" aria-expanded="false" title="Presiona para abrir el teclado numérico" data-pdd-keyboard="numeric" virtualkeyboardpolicy="manual"></label>
      </div>
      <div class="pdd-edit-summary">
        <span id="pddEditSource">Origen: manual</span><strong id="pddEditCalculated">Neto 0.00 kg · S/ 0.00</strong>
      </div>
      <footer class="pdd-dialog-actions is-split">
        <button id="pddDeleteWeighing" class="pdd-dialog-delete" type="button">Eliminar pesada</button>
        <span></span>
        <button class="pdd-dialog-cancel" type="button" data-pdd-close="pddEditDialog">Cancelar</button>
        <button class="pdd-dialog-confirm" type="submit">Guardar cambios</button>
      </footer>
    </form>
  </dialog>

  <dialog id="pddScaleDialog" class="pdd-dialog pdd-scale-dialog" aria-labelledby="pddScaleDialogTitle">
    <form id="pddScaleForm">
      <header class="pdd-dialog-head">
        <div><p>Conexión rápida</p><h2 id="pddScaleDialogTitle">{{ $secondStation ? 'Balanzas del puesto 2' : ($twoStations ? 'Balanza del puesto 1' : 'Balanza del despacho') }}</h2></div>
        <button type="button" data-pdd-close="pddScaleDialog" aria-label="Cerrar">×</button>
      </header>
      @if ($secondStation)
        <div class="pdd-scale-pair is-settings" role="group" aria-label="Elige la balanza que quieres configurar">
          @foreach ([1, 2] as $index => $scaleNumber)
            <button type="button" class="pdd-scale-choice" data-pdd-config-scale="{{ $index }}" aria-pressed="{{ $index === 0 ? 'true' : 'false' }}">
              <span class="pdd-scale-choice-head">Balanza {{ $scaleNumber }}<i aria-hidden="true">✓</i></span>
              <span class="pdd-scale-detail"><span data-scale-status>Sin conexión</span><span data-scale-weight>—</span></span>
            </button>
          @endforeach
        </div>
        <p id="pddConfigScaleHint" class="pdd-scale-hint"></p>
      @endif
      <div class="pdd-scale-dialog-status">
        <span id="pddScaleDialogDot"></span><div><strong id="pddScaleDialogStatus">Sin conexión</strong><small id="pddScaleDevice">No hay dispositivo seleccionado</small></div>
      </div>
      <div class="pdd-connect-actions">
        <button id="pddConnectBle" type="button"><span aria-hidden="true">ᛒ</span><b>Conectar Bluetooth</b><small>Ideal para tablet o celular</small></button>
        <button id="pddConnectSerial" type="button"><span aria-hidden="true">USB</span><b>Conectar cable USB</b><small>Puerto serial del equipo</small></button>
      </div>
      <details class="pdd-serial-options">
        <summary>Parámetros de conexión serial</summary>
        <div>
          <label><span>Velocidad</span><select id="pddBaudRate"><option>1200</option><option>2400</option><option>4800</option><option selected>9600</option><option>19200</option><option>38400</option><option>57600</option><option>115200</option></select></label>
          <label><span>Bits de datos</span><select id="pddDataBits"><option>7</option><option selected>8</option></select></label>
          <label><span>Bits de parada</span><select id="pddStopBits"><option selected>1</option><option>2</option></select></label>
          <label><span>Paridad</span><select id="pddParity"><option value="none">Ninguna</option><option value="even">Par</option><option value="odd">Impar</option></select></label>
        </div>
      </details>
      <pre id="pddRawReading" class="pdd-raw-reading">Trama: --</pre>
      <p id="pddScaleMessage" class="pdd-scale-message"></p>
      <footer class="pdd-dialog-actions is-spread">
        <button id="pddDisconnectScale" class="pdd-dialog-delete" type="button">Desconectar y olvidar</button>
        <button class="pdd-dialog-confirm" type="button" data-pdd-close="pddScaleDialog">Listo</button>
      </footer>
    </form>
  </dialog>

  <dialog id="pddViewDialog" class="pdd-dialog pdd-view-dialog" aria-labelledby="pddViewDialogTitle">
    <section>
      <header class="pdd-dialog-head">
        <div><p>Vista y despacho</p><h2 id="pddViewDialogTitle">Configuración</h2></div>
        <button type="button" data-pdd-close="pddViewDialog" aria-label="Cerrar">×</button>
      </header>

      <form id="pddQuickProductForm" class="pdd-quick-product-setting">
        <div class="pdd-quick-product-setting-head">
          <span><strong>Despacho rápido</strong><small id="pddQuickProductCount">0/4</small></span>
          <button id="pddSaveQuickProducts" type="submit">Guardar</button>
        </div>
        <div id="pddQuickProductSelection" class="pdd-quick-product-selection" aria-label="Productos rápidos seleccionados"></div>
        <label class="pdd-quick-product-search">
          <span aria-hidden="true">⌕</span>
          <input id="pddQuickProductSearch" type="search" autocomplete="off" placeholder="Buscar producto" aria-label="Buscar producto rápido" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
        </label>
        <div id="pddQuickProductResults" class="pdd-quick-product-results" aria-live="polite"></div>
        <small id="pddQuickProductStatus" class="pdd-quick-product-status" role="status" aria-live="polite"></small>
      </form>

      <form id="pddCustomerDisplayTitleForm" class="pdd-customer-display-setting">
        <span class="pdd-customer-display-setting-icon" aria-hidden="true">▣</span>
        <label for="pddCustomerDisplayTitle">
          <strong>Pantalla cliente</strong>
          <input
            id="pddCustomerDisplayTitle"
            type="text"
            maxlength="120"
            autocomplete="organization"
            placeholder="Título de la empresa"
            required
            data-pdd-keyboard="text"
            readonly
            inputmode="none"
            virtualkeyboardpolicy="manual"
          >
        </label>
        <button id="pddSaveCustomerDisplayTitle" type="submit">Guardar</button>
        <small id="pddCustomerDisplayTitleStatus" role="status" aria-live="polite"></small>
      </form>

      @if ($secondStation)
      <form id="pddCustomerDisplayImageForm" class="pdd-customer-display-image-setting">
        <div class="pdd-customer-display-image-preview" aria-label="Previsualización del logo de la pantalla cliente">
          <span id="pddCustomerDisplayImageFallback" aria-hidden="true">DP</span>
          <img id="pddCustomerDisplayImagePreview" alt="Previsualización del logo" hidden>
        </div>
        <div class="pdd-customer-display-image-copy">
          <label for="pddCustomerDisplayImage"><strong>Imagen de pantalla cliente 2</strong></label>
          <small>Reemplaza el cuadro DP. JPG, PNG o WEBP, hasta 4 MB.</small>
          <input id="pddCustomerDisplayImage" type="file" accept="image/jpeg,image/png,image/webp">
        </div>
        <button id="pddSaveCustomerDisplayImage" type="submit">Guardar imagen</button>
        <button id="pddRemoveCustomerDisplayImage" class="pdd-customer-display-image-remove" type="button" hidden>Quitar</button>
        <small id="pddCustomerDisplayImageStatus" role="status" aria-live="polite"></small>
      </form>
      @endif

      <div class="pdd-theme-setting">
        <span class="pdd-theme-swatch" aria-hidden="true"><i></i><i></i><i></i></span>
        <span><strong>Tema oscuro</strong><small>Fondo negro con acentos de color para trabajar cómodamente.</small></span>
        <b>Activo</b>
      </div>

      <div class="pdd-zoom-setting">
        <div>
          <span>Tamaño de la aplicación</span>
          <small>Se guarda solamente para este usuario en este navegador.</small>
        </div>
        <div class="pdd-zoom-controls" role="group" aria-label="Cambiar tamaño de la aplicación">
          <button id="pddZoomOut" type="button" aria-label="Disminuir tamaño">−</button>
          <output id="pddZoomValue" aria-live="polite">100%</output>
          <button id="pddZoomIn" type="button" aria-label="Aumentar tamaño">＋</button>
        </div>
        <div class="pdd-zoom-scale" aria-hidden="true"><span>67%</span><i></i><span>150%</span></div>
      </div>

      <div class="pdd-typography-setting">
        <span class="pdd-typography-setting-icon" aria-hidden="true">Aa</span>
        <span>
          <strong>Tipografía detallada</strong>
          <small id="pddTypographySummary">Tamaño estándar · ajustes independientes para toda la vista.</small>
        </span>
        <button
          id="pddOpenTypography"
          type="button"
          aria-controls="pddTypographyPanel"
          aria-expanded="false"
        >Editar tamaños</button>
      </div>

      <form id="pddWastePresetForm" class="pdd-waste-preset-setting">
        <div><strong>Mermas M1–M4</strong><small>Gramos por unidad</small></div>
        <div class="pdd-waste-preset-inputs">
          <label><span>M1</span><input id="pddWastePreset1" type="number" min="0" max="1000000" step="1" value="0" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
          <label><span>M2</span><input id="pddWastePreset2" type="number" min="0" max="1000000" step="1" value="50" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
          <label><span>M3</span><input id="pddWastePreset3" type="number" min="0" max="1000000" step="1" value="100" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
          <label><span>M4</span><input id="pddWastePreset4" type="number" min="0" max="1000000" step="1" value="150" required data-pdd-keyboard="numeric" readonly inputmode="none" virtualkeyboardpolicy="manual"></label>
        </div>
        <button id="pddSaveWastePresets" type="submit">Guardar</button>
        <small id="pddWastePresetStatus" class="pdd-waste-preset-status" role="status" aria-live="polite"></small>
      </form>

      <footer class="pdd-dialog-actions is-spread">
        <button id="pddZoomReset" class="pdd-dialog-cancel" type="button">Restablecer a 100%</button>
        <button class="pdd-dialog-confirm" type="button" data-pdd-close="pddViewDialog">Listo</button>
      </footer>
    </section>
  </dialog>

  <aside
    id="pddTypographyPanel"
    class="pdd-typography-panel"
    role="dialog"
    aria-modal="false"
    aria-hidden="true"
    aria-labelledby="pddTypographyTitle"
    hidden
  >
    <header class="pdd-typography-head">
      <div>
        <p>Vista previa en tiempo real</p>
        <h2 id="pddTypographyTitle">Tipografía detallada</h2>
      </div>
      <button id="pddTypographyClose" type="button" aria-label="Cerrar configuración de tipografía">×</button>
    </header>

    <section class="pdd-typography-toolbar" aria-label="Herramientas de tipografía">
      <div class="pdd-typography-state">
        <span id="pddTypographyProfile">Perfil estándar</span>
        <span id="pddTypographySaveStatus" role="status" aria-live="polite">Guardado automático activo</span>
      </div>
      <p>Modifica cada texto por separado. El resultado se aplica al instante y queda guardado para este usuario en este navegador.</p>

      <div id="pddTypographyPreview" class="pdd-typography-preview" aria-live="polite">
        <span>Vista del ajuste activo</span>
        <strong>Aa 123.45 kg</strong>
        <small>Producto avícola · S/ 98.70</small>
      </div>

      <label class="pdd-typography-search">
        <span aria-hidden="true">⌕</span>
        <input id="pddTypographySearch" type="search" autocomplete="off" placeholder="Buscar: peso, lista, botón, ventana…" aria-label="Buscar un ajuste tipográfico" data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual">
      </label>

      <div class="pdd-typography-presets" role="group" aria-label="Perfiles rápidos de tipografía">
        <button type="button" data-pdd-typography-preset="compact">Compacta</button>
        <button type="button" data-pdd-typography-preset="standard">Estándar</button>
        <button type="button" data-pdd-typography-preset="large">Grande</button>
        <button type="button" data-pdd-typography-preset="accessible">Alta legibilidad</button>
      </div>

      <div class="pdd-typography-group-tools">
        <button id="pddTypographyExpandAll" type="button">Abrir todos</button>
        <button id="pddTypographyCollapseAll" type="button">Cerrar todos</button>
      </div>
    </section>

    <div id="pddTypographyControls" class="pdd-typography-controls"></div>

    <footer class="pdd-typography-footer">
      <button id="pddTypographyResetAll" type="button">Restablecer todo</button>
      <button id="pddTypographyDone" type="button">Cerrar</button>
    </footer>
  </aside>

  @include('partials.product-dispatch-keyboards')
  <script type="module" src="{{ asset('js/despacho-productos-despacho.js') }}?v={{ filemtime(public_path('js/despacho-productos-despacho.js')) }}"></script>
</body>
</html>
