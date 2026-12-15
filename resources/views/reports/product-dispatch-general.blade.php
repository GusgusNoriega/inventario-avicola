@extends('reports.product-dispatch-layout', [
    'subtitle' => 'Despacho de productos · Puestos 1 y 2',
    'activity' => $summary['day_count'].($summary['day_count'] === 1 ? ' día con despachos' : ' días con despachos'),
])

@section('content')
  <table class="metrics">
    <tr>
      <td><small>PRODUCTOS DISTINTOS</small><strong>{{ $number($summary['product_count']) }}</strong><span>{{ $number($summary['ticket_count']) }} tickets · {{ $number($summary['weighing_count']) }} pesadas</span></td>
      <td><small>CANTIDAD TOTAL</small><strong>{{ $number($summary['quantity']) }}</strong><span>Aves o elementos registrados</span></td>
      <td><small>PESO NETO TOTAL</small><strong>{{ $number($summary['net_weight_kg'], 3) }}</strong><span>Kilogramos</span></td>
      <td class="amount"><small>IMPORTE TOTAL DEL PERIODO</small>@forelse ($summary['amounts'] as $amount)<strong>{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</strong>@empty<strong>0.00</strong>@endforelse<span>Importes separados por moneda</span></td>
    </tr>
  </table>
  @forelse ($report['days'] as $day)
    <table class="daily">
      <colgroup><col style="width:28%"><col style="width:8%"><col style="width:12%"><col style="width:11%"><col style="width:11%"><col style="width:13%"><col style="width:17%"></colgroup>
      <thead>
        <tr class="day-heading"><th colspan="7">{{ $date($day['date']) }} <span> · {{ $day['product_count'] }} productos · {{ $day['ticket_count'] }} tickets</span></th></tr>
        <tr><th style="width:28%">Producto</th><th style="width:8%">Cantidad</th><th style="width:12%">Peso leído (kg)</th><th style="width:11%">Merma (kg)</th><th style="width:11%">Tara (kg)</th><th style="width:13%">Peso neto (kg)</th><th style="width:17%">Importe</th></tr>
      </thead>
      <tbody>
        @foreach ($day['products'] as $product)
          <tr @class(['last-product' => $loop->last])>
            <td class="product">{{ $product['display_name'] }}<small>{{ $product['weighing_count'] }} {{ $product['weighing_count'] === 1 ? 'pesada' : 'pesadas' }}</small></td>
            <td>{{ $number($product['quantity']) }}</td><td>{{ $number($product['read_weight_kg'], 3) }}</td><td>{{ $number($product['waste_weight_kg'], 3) }}</td><td>{{ $number($product['tare_weight_kg'], 3) }}</td><td class="net">{{ $number($product['net_weight_kg'], 3) }}</td>
            <td>@foreach ($product['amounts'] as $amount)<span class="money">{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</span>@endforeach</td>
          </tr>
        @endforeach
        <tr class="day-total"><td>TOTAL DEL DÍA</td><td>{{ $number($day['quantity']) }}</td><td>{{ $number($day['read_weight_kg'], 3) }}</td><td>{{ $number($day['waste_weight_kg'], 3) }}</td><td>{{ $number($day['tare_weight_kg'], 3) }}</td><td>{{ $number($day['net_weight_kg'], 3) }}</td><td>@foreach ($day['amounts'] as $amount)<span class="money">{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</span>@endforeach</td></tr>
      </tbody>
    </table>
  @empty
    <div class="empty"><strong>Sin despachos en este periodo</strong>No hay tickets de los puestos 1 y 2 para los filtros seleccionados.</div>
  @endforelse
  <p class="notes">
    Solo puestos 1 y 2. Agrupado por fecha de registro del ticket en {{ $report['branch']['timezone'] }}.
    {{ !empty($report['client_id']) ? 'Incluye únicamente los despachos del cliente indicado.' : 'Incluye ventas al público y a clientes registrados.' }}
    Cada producto y subproducto se desglosa en una fila independiente. Se excluyen tickets eliminados. Los importes de monedas diferentes se presentan por separado.
  </p>
@endsection
