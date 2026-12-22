@extends('reports.product-dispatch-layout', [
    'subtitle' => $report['station_name'],
    'activity' => count($report['products']).(count($report['products']) === 1 ? ' producto' : ' productos y presentaciones'),
])

@section('styles')
  .daily { table-layout: fixed; margin-bottom: 4px; }
  .daily .money { white-space: normal; }
  .metrics strong, .masthead td { overflow-wrap: break-word; }
  .notes { margin: 0 0 5px; }
@endsection

@section('content')
  <table class="metrics">
    <tr>
      <td><small>TICKETS</small><strong>{{ $number($summary['ticket_count']) }}</strong></td>
      <td><small>CANTIDAD TOTAL</small><strong>{{ $number($summary['quantity']) }}</strong></td>
      <td><small>PESO NETO</small><strong>{{ $number($summary['net_weight_kg'], 3) }} kg</strong></td>
      <td class="amount"><small>IMPORTE TOTAL</small>
        @foreach ($summary['amounts'] as $amount)
          <strong>{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</strong>
        @endforeach
      </td>
    </tr>
  </table>

  <table class="daily">
    <thead>
      <tr class="day-heading"><th colspan="7">Resumen por producto</th></tr>
      <tr>
        <th style="width:28%">Producto y presentación</th>
        <th style="width:8%">Cantidad</th>
        <th style="width:12%">Peso leído (kg)</th>
        <th style="width:10%">Merma (kg)</th>
        <th style="width:10%">Tara (kg)</th>
        <th style="width:14%">Peso neto (kg)</th>
        <th style="width:18%">Importe</th>
      </tr>
    </thead>
    <tbody>
      @foreach ([...$report['products'], $summary] as $row)
        <tr @class(['day-total' => $loop->last, 'last-product' => $loop->remaining === 1])>
          <td class="product">{{ $row['display_name'] ?? 'TOTAL DEL PERIODO' }}</td>
          <td>{{ $number($row['quantity']) }}</td>
          <td>{{ $number($row['read_weight_kg'], 3) }}</td>
          <td>{{ $number($row['waste_weight_kg'], 3) }}</td>
          <td>{{ $number($row['tare_weight_kg'], 3) }}</td>
          <td class="net">{{ $number($row['net_weight_kg'], 3) }}</td>
          <td>
            @foreach ($row['amounts'] as $amount)
              <span class="money">{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</span>
            @endforeach
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
  <p class="notes" id="movement-notes">El detalle muestra cada pesada con su precio por kilogramo (kg) o por unidad (ud). El total de cada ticket figura en su última línea.</p>
@endsection
