@inject('catalog', 'App\Services\DispatchProductCatalogService')
@inject('context', 'App\Services\OperationContextService')
@php
  $clients = $catalog->reportClients($context->companyId(request()), $context->branch(request())->id, $stations)->get();
@endphp
<section class="pdgr-query pdgr-panel" aria-labelledby="pdgrFilterTitle">
  <div class="pdgr-query-heading">
    <div>
      <p class="pdgr-eyebrow">Filtros</p>
      <h2 id="pdgrFilterTitle">Consulta por fecha, producto y cliente</h2>
    </div>
    <span id="pdgrBranch" class="pdgr-branch">Cargando sucursal…</span>
  </div>
  <form id="pdgrFilters" class="pdgr-filter-grid" novalidate>
    <label class="pdgr-field" for="pdgrDateFrom">
      <span>Desde <b aria-hidden="true">*</b></span>
      <input id="pdgrDateFrom" name="date_from" type="date" required inputmode="none" virtualkeyboardpolicy="manual" aria-describedby="pdgrDateHint" disabled>
    </label>
    <label class="pdgr-field" for="pdgrDateTo">
      <span>Hasta <small>Opcional</small></span>
      <input id="pdgrDateTo" name="date_to" type="date" inputmode="none" virtualkeyboardpolicy="manual" aria-describedby="pdgrDateHint" disabled>
    </label>
    <label class="pdgr-field pdgr-product-filter" for="pdgrProduct">
      <span>Producto</span>
      <select id="pdgrProduct" name="product_id" disabled>
        <option value="">Todos los productos</option>
        @foreach ($catalog->reportProducts(auth()->user()) as $product)
          <option value="{{ $product->id }}">{{ $product->nombre }}{{ $product->estado === 'INACTIVO' ? ' (inactivo)' : '' }}</option>
        @endforeach
      </select>
    </label>
    <label class="pdgr-field pdgr-client-filter" for="pdgrClient">
      <span>Cliente</span>
      <select id="pdgrClient" name="client_id" disabled>
        <option value="">Todos los clientes</option>
        @foreach ($clients as $client)
          <option value="{{ $client->id }}">{{ $client->nombre_razon_social }} · {{ $client->numero_documento ? trim($client->tipo_documento.' '.$client->numero_documento) : '#'.$client->id }}{{ $client->estado === 'INACTIVO' ? ' (inactivo)' : '' }}</option>
        @endforeach
      </select>
    </label>
    <button id="pdgrToday" class="pdgr-button pdgr-button-soft" type="button" disabled>Hoy</button>
    <button id="pdgrConsult" class="pdgr-button pdgr-button-primary" type="submit" disabled>
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.5"></circle><path d="m15.5 15.5 5 5"></path></svg>
      <span>Consultar</span>
    </button>
  </form>
  <p id="pdgrDateHint" class="pdgr-hint">Para consultar un solo día, selecciona Desde y deja Hasta en blanco.</p>
</section>

<div id="pdgrMessage" class="pdgr-message" role="status" aria-live="polite" hidden></div>
