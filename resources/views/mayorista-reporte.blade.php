@php
  $summary = $report['summary'];
  $filters = ['desde' => $report['period']['from'], 'hasta' => $report['period']['to']];
  $money = static fn ($value) => $value === null ? '—' : 'S/ '.number_format((float) $value, 2);
  $price = static fn ($value) => $value === null ? '—' : number_format((float) $value, 4);
@endphp
<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  @include('partials.pwa')
  <title>Reporte mayorista 1 | Sistema Pollos</title>
  <link rel="stylesheet" href="{{ asset('css/mayorista-reporte.css') }}?v={{ filemtime(public_path('css/mayorista-reporte.css')) }}">
</head>
<body>
  <main>
    <header>
      <div>
        <a class="back" href="{{ route('menu') }}">← Menú principal</a>
        <h1>Reporte de despacho mayorista 1</h1>
        <p>{{ $report['branch']['name'] }} · Despachos cerrados por jornada operativa</p>
      </div>
      @if ($admin)
        <a class="button" href="{{ route('mayorista.permisos') }}">Configurar permisos</a>
      @endif
    </header>

    <form method="get" action="{{ route('mayorista.reporte') }}" class="filters panel">
      <label>Desde<input type="date" name="desde" value="{{ $filters['desde'] }}" required></label>
      <label>Hasta<input type="date" name="hasta" value="{{ $filters['hasta'] }}" required></label>
      <button type="submit" class="primary">Consultar</button>
      <button type="submit" class="pdf" formaction="{{ route('mayorista.reporte.pdf') }}">
        <svg aria-hidden="true" viewBox="0 0 24 24"><path d="M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4"/></svg>
        Descargar PDF
      </button>
    </form>
    @if ($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif

    <dl class="metrics panel">
      <div><dt>Tickets</dt><dd>{{ number_format($summary['tickets']) }}</dd></div>
      <div><dt>Aves</dt><dd>{{ number_format($summary['birds'] ?? 0) }}</dd></div>
      <div><dt>Peso neto (kg)</dt><dd>{{ number_format($summary['kg'] ?? 0, 3) }}</dd></div>
      <div><dt>Importe autorizado</dt><dd>{{ $money($summary['amount']) }}</dd></div>
    </dl>

    <section class="panel" aria-labelledby="detail">
      <div class="heading">
        <h2 id="detail">Tickets y productos</h2>
        <p>
          @if ($report['products'])
            Precios visibles de {{ implode(', ', $report['products']) }}. Los importes parciales solo suman los productos autorizados.
          @else
            Tu rol permite consultar cantidades y pesos sin mostrar precios.
          @endif
        </p>
      </div>
      @if (empty($report['details']))
        <p class="empty">No hay despachos para las fechas seleccionadas.</p>
      @else
        <div class="scroll" role="region" aria-label="Detalle de despachos" tabindex="0">
          <table>
            <thead>
              <tr>
                <th scope="col">Jornada</th><th scope="col">Ticket</th><th scope="col">Destino</th>
                <th scope="col">Producto</th><th scope="col" class="num">Pesadas</th>
                <th scope="col" class="num">Aves</th><th scope="col" class="num">Neto (kg)</th>
                <th scope="col" class="num">S/ por kg</th><th scope="col" class="num">Importe</th>
                <th scope="col" class="num">Monto visible</th>
              </tr>
            </thead>
            @foreach ($report['details'] as $ticket)
              @php($count = count($ticket['products']))
              <tbody>
                @foreach ($ticket['products'] as $product)
                  <tr>
                    @if ($loop->first)
                      <td rowspan="{{ $count }}">{{ \Carbon\CarbonImmutable::parse($ticket['date'])->format('d/m/Y') }}</td>
                      <th scope="rowgroup" rowspan="{{ $count }}">{{ $ticket['code'] }}</th>
                      <td class="destination" rowspan="{{ $count }}">{{ $ticket['destination'] }}</td>
                    @endif
                    <td>{{ $product['name'] }}</td>
                    <td class="num">{{ $product['weighings'] }}</td>
                    <td class="num">{{ number_format($product['birds']) }}</td>
                    <td class="num">{{ number_format($product['kg'], 3) }}</td>
                    <td class="num">{{ $price($product['price']) }}</td>
                    <td class="num">{{ $money($product['amount']) }}</td>
                    @if ($loop->first)
                      <td class="num amount" rowspan="{{ $count }}">
                        {{ $money($ticket['amount']) }}
                        @if ($ticket['partial'] && $ticket['amount'] !== null)<small>Parcial</small>@endif
                      </td>
                    @endif
                  </tr>
                @endforeach
              </tbody>
            @endforeach
          </table>
        </div>
        @if ($report['pages'] > 1)
          <nav aria-label="Páginas del reporte">
            @if ($report['page'] > 1)
              <a class="button" href="{{ route('mayorista.reporte', $filters + ['page' => $report['page'] - 1]) }}">← Anterior</a>
            @endif
            <span>Página {{ $report['page'] }} de {{ $report['pages'] }}</span>
            @if ($report['page'] < $report['pages'])
              <a class="button" href="{{ route('mayorista.reporte', $filters + ['page' => $report['page'] + 1]) }}">Siguiente →</a>
            @endif
          </nav>
        @endif
      @endif
    </section>
  </main>
</body>
</html>
