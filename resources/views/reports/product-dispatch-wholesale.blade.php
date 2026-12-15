@php
  $section = $report['section'];
  $incoming = $section === 'receipts';
  $overview = $section === 'summary';
@endphp
@extends('reports.product-dispatch-layout', [
    'subtitle' => match ($section) {
        'receipts' => 'Recepción mayorista · Detalle por etiqueta',
        'dispatches' => 'Despacho en camiones · Detalle por etiqueta',
        default => 'Recepción mayorista y despacho en camiones',
    },
    'activity' => $summary['product_count'].($summary['product_count'] === 1 ? ' producto' : ' productos'),
])

@section('styles')
  .movements { table-layout: fixed; }
  .movements tr td, .movements tr th { overflow-wrap: break-word; }
  .movements .product { font-size: 9px; }
  .movements .money { white-space: normal; }
  .metrics strong { font-size: 16px; overflow-wrap: break-word; }
@endsection

@section('content')
  <table class="metrics">
    <tr>
      @if ($section !== 'dispatches')
        <td><small>ENTRADAS</small><strong>{{ $number($summary['received_weight_kg'], 3) }} kg</strong>
          <span>{{ $number($summary['received_count']) }} {{ $summary['received_count'] === 1 ? 'etiqueta recibida' : 'etiquetas recibidas' }}</span>
        </td>
      @endif
      @if (!$incoming)
        <td><small>SALIDAS</small><strong>{{ $number($summary['dispatched_weight_kg'], 3) }} kg</strong>
          <span>{{ $number($summary['dispatched_count']) }} {{ $summary['dispatched_count'] === 1 ? 'etiqueta despachada' : 'etiquetas despachadas' }}</span>
        </td>
        <td><small>TICKETS DE CAMIONES</small><strong>{{ $number($summary['ticket_count']) }}</strong><span>Tickets vigentes</span></td>
        <td class="amount"><small>IMPORTE DE LAS SALIDAS</small>
          @forelse ($summary['amounts'] as $amount)
            <strong>{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</strong>
          @empty
            <strong>—</strong>
          @endforelse
          <span>Totales por moneda</span>
        </td>
      @else
        <td><small>PRODUCTOS DISTINTOS</small><strong>{{ $number($summary['product_count']) }}</strong><span>En recepción mayorista</span></td>
      @endif
    </tr>
  </table>
  @if (!$report['products'])
    <div class="empty"><strong>Sin movimientos para esta consulta</strong>Prueba con otro producto o amplía el periodo.</div>
  @elseif ($overview)
    <table class="daily movements">
      <thead>
        <tr class="day-heading"><th colspan="6">Movimientos por producto</th></tr>
        <tr>
          <th style="width:28%">Producto</th><th style="width:13%">Etiquetas recibidas</th><th style="width:13%">Entrada (kg)</th>
          <th style="width:15%">Etiquetas despachadas</th><th style="width:13%">Salida (kg)</th><th style="width:18%">Importe de salidas</th>
        </tr>
      </thead>
      <tbody>
        @foreach ([...$report['products'], $summary] as $row)
          <tr @class(['day-total' => $loop->last, 'last-product' => $loop->remaining === 1])>
            <td class="product">{{ $row['product_name'] ?? 'TOTAL DEL PERIODO' }}</td>
            <td>{{ $number($row['received_count']) }}</td><td class="net">{{ $number($row['received_weight_kg'], 3) }}</td>
            <td>{{ $number($row['dispatched_count']) }}</td><td class="net">{{ $number($row['dispatched_weight_kg'], 3) }}</td>
            <td>
              @forelse ($row['amounts'] as $amount)
                <span class="money">{{ $amount['currency'] }} {{ $number($amount['amount'], 2) }}</span>
              @empty
                —
              @endforelse
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endif
  <p class="notes" id="movement-notes">Cada etiqueta se cuenta en la fecha de su recepción o de su despacho en {{ $report['branch']['timezone'] }}. Se excluyen los tickets eliminados.</p>
@endsection
