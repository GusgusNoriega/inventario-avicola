<!doctype html>
<html lang="es" class="product-dispatch-root">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  @include('partials.pwa')
  <title>Despacho de productos | Sistema Pollos</title>
  <link rel="stylesheet" href="{{ asset('css/style.css') }}">
  <link rel="stylesheet" href="{{ asset('css/despacho-productos.css') }}?v={{ filemtime(public_path('css/despacho-productos.css')) }}">
  @include('partials.product-dispatch-keyboards-styles')
</head>
<body class="product-dispatch-menu-page">
  <main class="product-dispatch-shell product-dispatch-menu-shell">
    <header class="product-dispatch-header card">
      <div>
        <p class="eyebrow">Nuevo módulo de venta</p>
        <h1>Despacho de productos</h1>
        <p>Administra y vende huevos, gallinas, pavos y otros productos avícolas sin usar javas ni bandejas.</p>
      </div>

      <a class="menu-return-btn" href="{{ route('menu') }}" aria-label="Volver al menú principal">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
          <path d="M4 6h7v7H4z"></path>
          <path d="M13 6h7v7h-7z"></path>
          <path d="M4 15h7v3H4z"></path>
          <path d="M13 15h7v3h-7z"></path>
        </svg>
        <span>Menú principal</span>
      </a>
    </header>

    <section class="product-dispatch-menu-section" aria-labelledby="productDispatchOptionsTitle">
      <div class="product-dispatch-section-heading">
        <div>
          <p class="eyebrow">Áreas del módulo</p>
          <h2 id="productDispatchOptionsTitle">¿Qué necesitas hacer?</h2>
        </div>
        <p>Primero configura los productos, sus variaciones, precios, mermas e imágenes. Luego estarán disponibles para vender.</p>
      </div>

      @php($twoStations = app(\App\Services\ModuleAvailabilityService::class)->isEnabled('MODULO_DESPACHO_PRODUCTOS_2'))
      <nav class="product-dispatch-menu-grid" data-dual="{{ $twoStations ? 1 : 0 }}" aria-label="Vistas de Despacho de productos">
        <a class="product-dispatch-menu-card card is-catalog" href="{{ route('despacho-productos.productos') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 5h16v15H4z"></path>
              <path d="M8 9h8M8 13h5M8 17h7"></path>
              <path d="M17 12v4M15 14h4"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Catálogo de venta</small>
            <strong>Administrar productos</strong>
            <span>Agrega, edita o elimina productos y configura cada una de sus variaciones.</span>
          </span>
          <span class="product-dispatch-menu-action">Administrar <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-reception" href="{{ route('despacho-productos.recepcion') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 5h16v14H4z"></path>
              <path d="M8 8h8M8 12h5"></path>
              <path d="M12 15v5M9 18h6"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Recepción mayorista · Una pesada por producto</small>
            <strong>Recibir productos</strong>
            <span>Registra el peso por balanza o a mano. Configura, imprime y reimprime etiquetas con código de barras.</span>
          </span>
          <span class="product-dispatch-menu-action">Abrir recepción <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-dispatch" href="{{ route('despacho-productos.camiones') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M2 17V5h12v12H8m6-9h4l4 5v4h-2m-6 0h2M2 17h2M5 8v5m3-5v5m3-5v5"></path>
              <circle cx="6" cy="17" r="2"></circle><circle cx="18" cy="17" r="2"></circle>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Despacho mayorista · Lector de códigos</small>
            <strong>Despacho en camiones</strong>
            <span>Escanea las etiquetas de recepción, organiza tres cargas por cliente e imprime un ticket para cada una.</span>
          </span>
          <span class="product-dispatch-menu-action">Abrir camiones <span aria-hidden="true">→</span></span>
        </a>

        @foreach ($twoStations ? [1, 2] : [1] as $station)
        <a class="product-dispatch-menu-card card is-dispatch" href="{{ $station === 2 ? route('despacho-productos.despacho-2') : route('despacho-productos.despacho') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 6h16v12H4z"></path>
              <path d="M8 10h8M8 14h4"></path>
              <path d="M17 13v6M14 16h6"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>{{ $twoStations ? ($station === 2 ? 'Puesto 2 · Dos balanzas' : 'Puesto 1 · Una balanza') : 'Venta por cantidad y peso' }}</small>
            <strong>Despachar productos{{ $twoStations ? " $station" : '' }}</strong>
            <span>{{ $station === 2 ? 'Consulta ambos pesos en vivo y elige la balanza A o B para cada pesada.' : 'Selecciona productos, registra cantidades, captura el peso y genera la venta.' }}</span>
          </span>
          <span class="product-dispatch-menu-action">Abrir despacho <span aria-hidden="true">→</span></span>
        </a>
        @endforeach

        <a class="product-dispatch-menu-card card is-clients" href="{{ route('despacho-productos.clientes') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <circle cx="9" cy="8" r="3.5"></circle>
              <path d="M3.5 19c.6-3.5 2.4-5.2 5.5-5.2s4.9 1.7 5.5 5.2M17 8v6M14 11h6"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Registro rápido</small>
            <strong>Agregar clientes</strong>
            <span>Registra y edita clientes externos y agrega su teléfono de WhatsApp para enviarles reportes.</span>
          </span>
          <span class="product-dispatch-menu-action">Gestionar clientes <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-clients" href="{{ route('despacho-productos.pagos') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M3 6h18v13H3zM3 10h18M7 15h3"></path>
              <path d="M16 13v4M14 15h4"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Ingresos de clientes</small>
            <strong>Pagos de clientes</strong>
            <span>Registra, consulta, edita o elimina pagos recibidos por la empresa. El número de transacción es opcional.</span>
          </span>
          <span class="product-dispatch-menu-action">Gestionar pagos <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-ticket" href="{{ route('despacho-productos.configuracion-ticket') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M6 3h12v18l-2-1.4L14 21l-2-1.4L10 21l-2-1.4L6 21z"></path>
              <path d="M9 8h6M9 12h6M9 16h4"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Comprobante exclusivo</small>
            <strong>Configurar ticket</strong>
            <span>Define el encabezado que se imprimirá únicamente en los tickets de este despacho.</span>
          </span>
          <span class="product-dispatch-menu-action">Configurar <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-ticket" href="{{ route('despacho-productos.configuracion-logo-ticket') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 6h16v12H4z"></path>
              <circle cx="9" cy="10" r="2"></circle>
              <path d="m5 16 4-3 3 2 3-3 4 4M7 3h10M7 21h10"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Solo para Despacho de productos</small>
            <strong>Logo de los tickets</strong>
            <span>Sube el logo de este módulo y activa su impresión por puesto o al verificar tickets.</span>
          </span>
          <span class="product-dispatch-menu-action">Configurar logo <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-history" href="{{ route('despacho-productos.tickets') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M6 3h12v18l-2-1.4L14 21l-2-1.4L10 21l-2-1.4L6 21z"></path>
              <path d="M9 8h6M9 12h4M9 16h3"></path>
              <circle cx="16.5" cy="15.5" r="2.5"></circle>
              <path d="m18.3 17.3 2.2 2.2"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Consulta y corrección</small>
            <strong>Tickets de despacho</strong>
            <span>Busca, revisa, edita por completo o vuelve a imprimir cualquier ticket de productos.</span>
          </span>
          <span class="product-dispatch-menu-action">Ver tickets <span aria-hidden="true">→</span></span>
        </a>

        <a class="product-dispatch-menu-card card is-statement" href="{{ route('despacho-productos.estado-cuenta') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M5 3h14v18H5z"></path>
              <path d="M8 7h8M8 11h4M8 15h3"></path>
              <path d="M14 14h2.5a2 2 0 0 1 0 4H14zM15.5 13v6"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Consulta y reporte PDF</small>
            <strong>Estado de cuenta</strong>
            <span>Revisa las ventas y abonos de cada cliente en este módulo, consulta su deuda y prepara el reporte para enviarlo.</span>
          </span>
          <span class="product-dispatch-menu-action">Consultar cuenta <span aria-hidden="true">→</span></span>
        </a>
        <a class="product-dispatch-menu-card card is-statement" href="{{ route('despacho-productos.reportes-rapidos') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M5 2h9l5 5v5M14 2v6h5M5 2v19h5M8 11h5M8 15h2M12 16l10-4-4 10-1.5-4.5zM16.5 17.5 22 12"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>PDF por cliente · WhatsApp</small>
            <strong>Reportes rápidos</strong>
            <span>Revisa los tickets y productos de cada cliente. Descarga el PDF o comparte un enlace de un solo uso.</span>
          </span>
          <span class="product-dispatch-menu-action">Abrir reportes <span aria-hidden="true">→</span></span>
        </a>
        <a class="product-dispatch-menu-card card is-statement" href="{{ route('despacho-productos.reporte-general') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 3h16v18H4zM8 7h8M8 17v-4M12 17V9M16 17v-6"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Despacho de productos 1 y 2</small>
            <strong>Reporte general</strong>
            <span>Consulta cantidades, pesos e importes por día y producto de los puestos 1 y 2. Descarga el PDF.</span>
          </span>
          <span class="product-dispatch-menu-action">Ver reporte <span aria-hidden="true">→</span></span>
        </a>
        <a class="product-dispatch-menu-card card is-statement" href="{{ route('despacho-productos.reporte-mayorista') }}">
          <span class="product-dispatch-menu-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" focusable="false">
              <path d="M4 3h16v18H4zM9 7v10m-3-3 3 3 3-3M15 17V7m-3 3 3-3 3 3"></path>
            </svg>
          </span>
          <span class="product-dispatch-menu-copy">
            <small>Recepción y camiones</small>
            <strong>Reporte mayorista</strong>
            <span>Compara entradas y salidas por producto, revisa cada etiqueta y descarga los reportes en PDF.</span>
          </span>
          <span class="product-dispatch-menu-action">Ver movimientos <span aria-hidden="true">→</span></span>
        </a>
      </nav>
    </section>

    @include('partials.system-credit')
  </main>
  @include('partials.product-dispatch-keyboards')
</body>
</html>
