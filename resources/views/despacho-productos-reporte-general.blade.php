<!doctype html>
<html lang="es" class="product-dispatch-general-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Reporte general | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-reporte-general.css') }}?v={{ filemtime(public_path('css/despacho-productos-reporte-general.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-dispatch-general-page">
  <main id="productDispatchGeneralReport" class="pdgr-shell"
    data-api-base="/despacho-productos/reporte-general"
    data-pdf-url="{{ route('despacho-productos.reporte-general.pdf') }}">
    <header class="pdgr-header">
      <div class="pdgr-heading-copy">
        <p class="pdgr-eyebrow">Despacho de productos <span aria-hidden="true">/</span> Reportes</p>
        <h1>Reporte general</h1>
        <p>Despachos de los puestos 1 y 2 por día, producto y subproducto.</p>
      </div>
      <a class="pdgr-button pdgr-back" href="{{ route('despacho-productos.menu') }}">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m9 5-7 7 7 7M3 12h19"></path></svg>
        Volver al módulo
      </a>
    </header>

    @include('partials.product-dispatch-report-filters', ['stations' => \App\Models\TicketDespachoProducto::GENERAL_REPORT_STATIONS])

    <section id="pdgrReport" class="pdgr-report" aria-labelledby="pdgrReportTitle" aria-busy="true">
      @include('partials.product-dispatch-report-heading', ['title' => 'Los despachos de hoy'])

      <div id="pdgrSummary" class="pdgr-summary" aria-label="Totales del periodo">
        <article class="pdgr-summary-card pdgr-panel">
          <span>Cantidad despachada</span>
          <strong id="pdgrQuantity">—</strong>
          <small id="pdgrProductCount">Productos del periodo</small>
        </article>
        <article class="pdgr-summary-card pdgr-panel">
          <span>Peso neto total</span>
          <strong><span id="pdgrNetWeight">—</span> <em>kg</em></strong>
          <small id="pdgrWeighingCount">Peso final despachado</small>
        </article>
        <article class="pdgr-summary-card pdgr-panel is-amount">
          <span>Importe total</span>
          <strong id="pdgrAmounts">—</strong>
          <small>Importes separados por moneda</small>
        </article>
        <article class="pdgr-summary-card pdgr-panel">
          <span>Tickets registrados</span>
          <strong id="pdgrTicketCount">—</strong>
          <small id="pdgrDayCount">Días con despachos</small>
        </article>
      </div>

      <div class="pdgr-detail-heading">
        <h3>Detalle por día</h3>
        <p>Cada producto y subproducto aparece en una fila independiente.</p>
      </div>
      <div id="pdgrDays" class="pdgr-days"></div>
      <div id="pdgrStatus" class="pdgr-status pdgr-panel" role="status">
        <span id="pdgrSpinner" class="pdgr-spinner" aria-hidden="true"></span>
        <strong id="pdgrStatusTitle">Preparando el reporte…</strong>
        <p id="pdgrStatusDetail">Estamos reuniendo los productos y sus totales.</p>
        <button id="pdgrRetry" class="pdgr-button pdgr-button-soft" type="button" hidden>Volver a intentar</button>
      </div>
      <footer class="pdgr-report-footer">
        <p>Los días corresponden a la fecha de registro del ticket en la sucursal.</p>
        <p id="pdgrGeneratedAt"></p>
      </footer>
    </section>
    @include('partials.system-credit')
  </main>
  @include('partials.product-dispatch-keyboards')
  <script type="module" src="{{ asset('js/despacho-productos-reporte-general.js') }}?v={{ filemtime(public_path('js/despacho-productos-reporte-general.js')) }}"></script>
</body>
</html>
