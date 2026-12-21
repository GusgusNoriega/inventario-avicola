@extends('reports.product-dispatch-layout', [
    'subtitle' => 'Reporte de salidas por ticket y producto',
    'activity' => 'Despachos cerrados · Fecha de jornada',
])

@section('content')
  <table class="metrics">
    <tr>
      <td><small>Tickets</small><strong>{{ $number($summary['tickets']) }}</strong></td>
      <td><small>Aves</small><strong>{{ $number($summary['birds'] ?? 0) }}</strong></td>
      <td><small>Peso neto (kg)</small><strong>{{ $number($summary['kg'] ?? 0, 3) }}</strong></td>
      <td class="amount"><small>Importe autorizado</small><strong>{{ $summary['amount'] === null ? '—' : 'S/ '.$number($summary['amount'], 2) }}</strong></td>
    </tr>
  </table>
  @if (empty($report['details']))
    <div class="empty"><strong>Sin despachos en este periodo</strong></div>
  @else
    <div class="notes" id="movement-notes">
      @if ($report['products'])
        Precios visibles de {{ implode(', ', $report['products']) }}. La columna «Visible» suma solo los productos autorizados de cada ticket.
        «Parcial» indica que hay otros productos sin importe visible.
      @else
        Este reporte muestra las cantidades y el peso de los productos sin datos de precios.
      @endif
    </div>
  @endif
@endsection
