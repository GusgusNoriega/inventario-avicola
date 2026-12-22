<!doctype html>
<html lang="es" class="product-dispatch-general-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  @include('partials.pwa')
  <title>Reportes rápidos | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-reporte-general.css') }}?v={{ filemtime(public_path('css/despacho-productos-reporte-general.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos-reportes-rapidos.css') }}?v={{ filemtime(public_path('css/despacho-productos-reportes-rapidos.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-dispatch-general-page">
  @php
    $query = \Illuminate\Support\Arr::only($filters, ['station', 'date_from', 'date_to']);
    $from = \Carbon\CarbonImmutable::parse($filters['date_from'])->format('d/m/Y');
    $to = \Carbon\CarbonImmutable::parse($filters['date_to'])->format('d/m/Y');
  @endphp
  <main class="pdgr-shell quick-reports">
    <header class="pdgr-header">
      <div>
        <p class="pdgr-eyebrow">Despacho de productos <span aria-hidden="true">/</span> {{ $branch->nombre }}</p>
        <h1>Reportes rápidos</h1>
      </div>
      <a class="pdgr-button pdgr-back" href="{{ route('despacho-productos.menu') }}">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 5-7 7 7 7M3 12h19"></path></svg>
        Volver al módulo
      </a>
    </header>

    <form id="quickFilters" method="get" action="{{ route('despacho-productos.reportes-rapidos') }}" class="pdgr-panel quick-filters">
      <label class="pdgr-field quick-station">
        Módulo
        <select name="station">
          @foreach ($stations as $id => $name)
            <option value="{{ $id }}" @selected((int) $filters['station'] === $id)>{{ $name }}</option>
          @endforeach
        </select>
      </label>
      <label class="pdgr-field">Desde
        <input type="date" name="date_from" value="{{ $filters['date_from'] }}" required>
      </label>
      <label class="pdgr-field">Hasta
        <input type="date" name="date_to" value="{{ $filters['date_to'] }}" required>
      </label>
      <label class="pdgr-field quick-search">Cliente
        <input name="buscar" type="search" placeholder="Nombre, DNI o RUC" maxlength="100" value="{{ $filters['buscar'] ?? '' }}"
          data-pdd-keyboard="text" readonly inputmode="none" virtualkeyboardpolicy="manual" autocomplete="off">
      </label>
      <a id="quickToday" class="pdgr-button pdgr-button-soft" href="{{ route('despacho-productos.reportes-rapidos', ['station' => $filters['station']]) }}">Hoy</a>
      <button class="pdgr-button pdgr-button-primary" type="submit">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10.5" cy="10.5" r="6.5"></circle><path d="m15.5 15.5 5 5"></path></svg>
        Consultar
      </button>
    </form>
    @if ($errors->any())
      <p class="pdgr-message is-error" role="alert">{{ $errors->first() }}</p>
    @endif
    <p class="quick-alert" id="quickDirty" role="status" hidden>Los filtros cambiaron. Pulsa Consultar para actualizar los reportes.</p>

    <div id="quickResults" class="quick-results">
      <section class="pdgr-panel quick-clients" aria-labelledby="quickClientsTitle">
        <header>
          <h2 id="quickClientsTitle">Clientes</h2>
          <span>{{ $clients->total() }} {{ $clients->total() === 1 ? 'resultado' : 'resultados' }}</span>
        </header>
        <div class="quick-list">
          @forelse ($clients as $client)
            <button type="button" class="quick-client" aria-pressed="false" aria-controls="quickPreview"
              data-pdf="{{ route('despacho-productos.reportes-rapidos.pdf', ['cliente' => $client->id] + $query) }}"
              data-share="{{ route('despacho-productos.reportes-rapidos.whatsapp', ['cliente' => $client->id] + $query) }}"
              data-phone="{{ $client->phone }}"
              @if (!$client->es_cliente_interno && $client->estado === \App\Models\Tercero::STATUS_ACTIVE)
                data-edit="{{ route('despacho-productos.clientes', ['documento' => $client->document]) }}"
              @endif
            >
              <strong>{{ $client->name }}</strong>
              <span class="quick-count">{{ $client->ticket_count }} {{ $client->ticket_count == 1 ? 'ticket' : 'tickets' }}</span>
              <span>{{ $client->document_type }} {{ $client->document }}</span>
              <span class="quick-phone">{{ $client->phone ? '+'.$client->phone : 'Sin teléfono' }}</span>
            </button>
          @empty
            <p class="quick-empty">No hay clientes con despachos para estos filtros.</p>
          @endforelse
        </div>
        @if ($clients->hasPages())
          <nav class="quick-pages" aria-label="Páginas de clientes">
            @if ($clients->onFirstPage())
              <button class="pdgr-button" disabled>Anterior</button>
            @else
              <a class="pdgr-button" href="{{ $clients->previousPageUrl() }}">Anterior</a>
            @endif
            <span>{{ $clients->currentPage() }} de {{ $clients->lastPage() }}</span>
            @if ($clients->hasMorePages())
              <a class="pdgr-button" href="{{ $clients->nextPageUrl() }}">Siguiente</a>
            @else
              <button class="pdgr-button" disabled>Siguiente</button>
            @endif
          </nav>
        @endif
      </section>
      <section class="pdgr-panel quick-preview" id="quickPreview" aria-labelledby="quickTitle" data-enabled="{{ (int) $sharingEnabled }}">
        <header>
          <div>
            <p class="pdgr-eyebrow">Vista previa del PDF</p>
            <h2 id="quickTitle" aria-live="polite">Resumen de despachos</h2>
            <p>{{ $stations[$filters['station']] }} · {{ $from === $to ? $from : "$from al $to" }}</p>
          </div>
          <div class="quick-actions">
            <a class="pdgr-button" id="quickDownload" download aria-disabled="true">
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4"></path></svg>
              Descargar PDF
            </a>
            <button type="button" class="pdgr-button pdgr-button-primary" id="quickShare" disabled>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 11.5a9 9 0 0 1-13.4 7.9L3 21l1.5-4.6A9 9 0 1 1 21 11.5Z"></path><path d="M9 7.5c-3 1 1.5 8.5 6 8.5l1-2-2.5-1-1 1a8 8 0 0 1-3-3l1-1L9 7.5Z"></path></svg>
              Enviar por WhatsApp
            </button>
          </div>
        </header>
        @if ($clients->isNotEmpty())
          <div class="quick-info">
            <span id="quickRecipient"></span>
            <a id="quickEdit" hidden>Agregar teléfono</a>
            @if ($sharingEnabled)
              <span>Cada envío abre WhatsApp Web con un enlace nuevo para una descarga en {{ $hours }} horas.</span>
            @else
              <span class="quick-warning">Para enviar por WhatsApp, configura la dirección pública HTTPS del sistema.</span>
            @endif
          </div>
        @endif
        <p id="quickMessage" class="pdgr-message" role="status" hidden></p>
        <a id="quickOpen" class="pdgr-button" target="_blank" rel="noopener noreferrer" hidden>Abrir WhatsApp Web</a>
        <div id="quickStatus" class="quick-empty" role="status">
          @if ($clients->isEmpty())
            <strong>Sin despachos para mostrar</strong>
            <p>Prueba con otro módulo, cliente o periodo.</p>
          @else
            Preparando el reporte…
          @endif
        </div>
        <div id="quickViewer" class="quick-viewer" hidden>
          <div class="quick-toolbar" role="group" aria-label="Controles del PDF">
            <button type="button" id="quickPrev" aria-label="Página anterior del PDF">‹</button>
            <span id="quickPage" aria-live="polite"></span>
            <button type="button" id="quickNext" aria-label="Página siguiente del PDF">›</button>
            <button type="button" id="quickSmaller" aria-label="Reducir vista previa">−</button>
            <button type="button" id="quickFit" aria-label="Ajustar al ancho">100%</button>
            <button type="button" id="quickLarger" aria-label="Ampliar vista previa">+</button>
          </div>
          <div id="quickPaper" role="region" aria-label="Vista previa del reporte de despacho" tabindex="0"></div>
        </div>
      </section>
    </div>
    @include('partials.system-credit')
  </main>
  @include('partials.product-dispatch-keyboards')
  <script type="module" src="{{ asset('js/despacho-productos-reportes-rapidos.js') }}?v={{ filemtime(public_path('js/despacho-productos-reportes-rapidos.js')) }}"></script>
</body>
</html>
