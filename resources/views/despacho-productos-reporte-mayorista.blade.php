<!doctype html>
<html lang="es" class="product-dispatch-general-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Reporte mayorista | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-reporte-general.css') }}?v={{ filemtime(public_path('css/despacho-productos-reporte-general.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-reporte-mayorista.css') }}?v={{ filemtime(public_path('css/despacho-productos-reporte-mayorista.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/product-reception-delete.css') }}?v={{ filemtime(public_path('css/product-reception-delete.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-dispatch-general-page">
  <main id="productDispatchWholesaleReport" class="pdgr-shell pdwr-shell"
    data-api-base="/despacho-productos/reporte-mayorista"
    data-pdf-url="{{ route('despacho-productos.reporte-mayorista.pdf') }}">
    <header class="pdgr-header">
      <div class="pdgr-heading-copy">
        <p class="pdgr-eyebrow">Despacho de productos <span aria-hidden="true">/</span> Reportes</p>
        <h1>Reporte mayorista</h1>
        <p>Compara lo recibido en recepción mayorista con lo despachado en camiones.</p>
      </div>
      <a class="pdgr-button pdgr-back" href="{{ route('despacho-productos.menu') }}">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m9 5-7 7 7 7M3 12h19"></path></svg>
        Volver al módulo
      </a>
    </header>

    @include('partials.product-dispatch-report-filters', ['stations' => [\App\Models\TicketDespachoProducto::TRUCK_STATION]])
    <p id="pdwrClientHint" class="pdgr-hint" hidden>El filtro de cliente muestra solo despachos de camiones. Para consultar las entradas, elige Todos los clientes.</p>

    <section id="pdgrReport" class="pdgr-report" aria-labelledby="pdgrReportTitle" aria-busy="true">
      <div class="pdwr-sections" role="group" aria-label="Sección del reporte">
        <button type="button" data-section="summary" aria-pressed="true" disabled>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v16H4zM4 10h16M10 10v10"/></svg>
          <span>Resumen por producto</span>
        </button>
        <button type="button" data-section="receipts" aria-pressed="false" disabled>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 14v6h16v-6"/></svg>
          <span>Entradas <small>Recepción mayorista</small></span>
        </button>
        <button type="button" data-section="dispatches" aria-pressed="false" disabled>
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 17V5h12v12H8m6-9h4l4 5v4h-2m-6 0h2M2 17h2"/><circle cx="6" cy="17" r="2"/><circle cx="18" cy="17" r="2"/></svg>
          <span>Salidas <small>Despacho en camiones</small></span>
        </button>
      </div>
      @include('partials.product-dispatch-report-heading', ['title' => 'Resumen por producto'])

      <div id="pdwrActionStatus" class="pdgr-message" role="status" hidden></div>
      <div id="pdgrSummary" class="pdgr-summary" aria-label="Totales del periodo" hidden></div>
      <div class="pdgr-detail-heading">
        <h3 id="pdwrDetailTitle">Movimientos por producto</h3>
        <p id="pdwrDetailHint"></p>
      </div>
      <div id="pdgrDays" class="pdgr-day pdgr-panel" hidden></div>
      <nav id="pdwrPager" class="pdwr-pager" aria-label="Páginas de movimientos" hidden>
        <button id="pdwrPrevious" type="button" class="pdgr-button">Anterior</button>
        <span id="pdwrPage"></span>
        <button id="pdwrNext" type="button" class="pdgr-button">Siguiente</button>
      </nav>
      <div id="pdgrStatus" class="pdgr-status pdgr-panel" role="status">
        <span id="pdgrSpinner" class="pdgr-spinner" aria-hidden="true"></span>
        <strong id="pdgrStatusTitle">Preparando el reporte…</strong>
        <p id="pdgrStatusDetail">Estamos reuniendo los productos y sus totales.</p>
        <button id="pdgrRetry" class="pdgr-button pdgr-button-soft" type="button" hidden>Volver a intentar</button>
      </div>
      <footer class="pdgr-report-footer">
        <p id="pdwrScope">Cada movimiento cuenta en su fecha de recepción o de despacho en la sucursal. Se excluyen los tickets eliminados.</p>
        <p id="pdgrGeneratedAt"></p>
      </footer>
    </section>
    @include('partials.product-reception-delete-dialog')
    @include('partials.system-credit')
  </main>
  @include('partials.product-dispatch-keyboards')
  <script type="module" src="{{ asset('js/despacho-productos-reporte-mayorista.js') }}?v={{ filemtime(public_path('js/despacho-productos-reporte-mayorista.js')) }}"></script>
</body>
</html>
