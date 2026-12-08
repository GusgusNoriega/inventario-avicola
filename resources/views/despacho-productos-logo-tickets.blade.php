<!doctype html>
<html lang="es" class="journey-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  @include('partials.pwa')
  <title>Logo de tickets | Despacho de productos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/logo-tickets.css') }}?v={{ filemtime(public_path('css/logo-tickets.css')) }}">
</head>
<body class="journey-page logo-page product-logo-page">
  <main class="journey-shell">
    <header class="journey-hero card">
      <div>
        <p class="eyebrow">Despacho de productos</p>
        <h1>Logo de tickets</h1>
        <p>Este logo solo se usa en los tickets de Despacho de productos. No cambia el logo de los demás módulos.</p>
      </div>
      <a class="menu-return-btn" href="{{ route('despacho-productos.menu') }}">Volver al módulo</a>
    </header>

    <form id="logoForm" class="card" aria-busy="true" data-api-endpoint="/despacho-productos/logo-tickets">
      <fieldset id="logoControls" disabled>
        <div class="logo-editor">
          <div>
            <h2>Imagen del encabezado</h2>
            <p id="fileHelp">Usa un PNG de hasta 2 MB y 3000 × 3000 píxeles. Para impresoras térmicas, elige un diseño negro sobre fondo blanco o transparente.</p>
          </div>
          <div class="logo-upload">
            <input type="file" id="logoFile" accept="image/png,.png" aria-describedby="fileHelp">
            <label for="logoFile">
              <svg aria-hidden="true" viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M12 16V3m-5 5 5-5 5 5M4 15v5h16v-5"/>
              </svg>
              Seleccionar PNG
            </label>
            <span id="logoName"></span>
          </div>
          <div class="logo-size">
            <label for="logoWidth">Ancho de impresión</label>
            <output id="widthLabel" for="logoWidth">20 mm</output>
            <input type="range" id="logoWidth" min="10" max="55" step="1" value="20">
            <small>10 mm</small><small>55 mm</small>
          </div>
          <button class="restore-logo" id="restoreLogo" type="button">Restaurar logo original</button>
        </div>

        <section class="logo-preview" aria-labelledby="previewTitle">
          <h2 id="previewTitle">Vista previa</h2>
          <div class="logo-paper">
            <img id="previewLogo" alt="Logo del ticket" src="{{ asset('images/logo-avicola-negro.png') }}">
            <strong>DESPACHO DE PRODUCTOS</strong>
            <div>CONTROL DE DESPACHO</div>
          </div>
          <small>Ejemplo de ticket de 80 mm</small>
        </section>

        <section class="logo-view-settings" aria-labelledby="logoViewsTitle">
          <div>
            <h2 id="logoViewsTitle">Imprimir logo en estas vistas</h2>
            <p>Activa o desactiva el logo de manera independiente para los dos puestos de despacho y la verificación o reimpresión de tickets.</p>
          </div>
          <div class="logo-view-grid" role="group" aria-labelledby="logoViewsTitle">
            <label class="logo-view-option">
              <input type="checkbox" data-logo-view="despacho_1" checked>
              <span><strong>Despachar productos 1</strong><small>Tickets impresos desde el puesto 1</small></span>
            </label>
            <label class="logo-view-option">
              <input type="checkbox" data-logo-view="despacho_2" checked>
              <span><strong>Despachar productos 2</strong><small>Tickets impresos desde el puesto 2</small></span>
            </label>
            <label class="logo-view-option">
              <input type="checkbox" data-logo-view="tickets" checked>
              <span><strong>Verificación de tickets</strong><small>Reimpresiones desde Tickets de despacho</small></span>
            </label>
          </div>
        </section>
      </fieldset>

      <div class="journey-price-actions">
        <p id="logoStatus" class="journey-message" role="status">Cargando configuración…</p>
        <button id="discardLogo" type="button" class="btn btn-ghost" disabled>Descartar cambios</button>
        <button id="saveLogo" type="submit" class="btn btn-success" disabled>Guardar cambios</button>
      </div>
    </form>
  </main>
  <script type="module" src="{{ asset('js/logo-tickets.js') }}?v={{ filemtime(public_path('js/logo-tickets.js')) }}"></script>
</body>
</html>
