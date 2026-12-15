@php
  $section = $report['section'];
  $incoming = $section === 'receipts';
  $overview = $section === 'summary';
  $byClient = !empty($report['client_id']);
@endphp
@extends('reports.product-dispatch-layout', [
    'subtitle' => match ($section) {
        'receipts' => 'Recepción mayorista · Detalle por etiqueta',
        'dispatches' => 'Despacho en camiones · Detalle por etiqueta',
        default => $byClient ? 'Despacho en camiones · Resumen por producto' : 'Recepción mayorista y despacho en camiones',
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
      @if ($byClient)
        <td><small>PRODUCTOS DISTINTOS</small><strong>{{ $number($summary['product_count']) }}</strong><span>Despachados al cliente</span></td>
      @elseif ($section !== 'dispatches')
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
  @elseif ($overview || $byClient)
    <table class="daily movements">
      <thead>
        <tr class="day-heading"><th colspan="{{ $byClient ? 4 : 6 }}">{{ $byClient ? 'Despachos por producto' : 'Movimientos por producto' }}</th></tr>
        <tr>
          <th style="width:{{ $byClient ? 38 : 28 }}%">Producto</th>
          @unless ($byClient)
            <th style="width:13%">Etiquetas recibidas</th><th style="width:13%">Entrada (kg)</th>
          @endunless
          <th style="width:{{ $byClient ? 20 : 15 }}%">Etiquetas despachadas</th><th style="width:{{ $byClient ? 18 : 13 }}%">Salida (kg)</th><th style="width:{{ $byClient ? 24 : 18 }}%">Importe de salidas</th>
        </tr>
      </thead>
      <tbody>
        @foreach ([...$report['products'], $summary] as $row)
          <tr @class(['day-total' => $loop->last, 'last-product' => $loop->remaining === 1])>
            <td class="product">{{ $row['product_name'] ?? 'TOTAL DEL PERIODO' }}</td>
            @unless ($byClient)
              <td>{{ $number($row['received_count']) }}</td><td class="net">{{ $number($row['received_weight_kg'], 3) }}</td>
            @endunless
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
  <p class="notes" id="movement-notes">
    @if ($byClient)
      Se incluyen los tickets vigentes del cliente según la fecha de despacho en {{ $report['branch']['timezone'] }}.
    @else
      Cada etiqueta se cuenta en la fecha de su recepción o de su despacho en {{ $report['branch']['timezone'] }}. Se excluyen los tickets eliminados.
    @endif
  </p>
@endsection
