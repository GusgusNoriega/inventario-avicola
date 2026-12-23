@php
  $money = static fn ($amount) => $amount === null ? '-' : number_format((float) $amount, 2);
@endphp
<p class="updated">{{ $data['module'] }} · {{ $data['filter'] }} · Saldos al {{ $generatedAt->format('d/m/Y H:i') }}</p>
<p class="retail-note">El periodo corresponde a la jornada del ticket. Solo se cuentan los pagos aplicados al comprobante, incluidos los posteriores al periodo.</p>

@forelse($data['sections'] as $section)
  @php
    $returns = $section['is_return'];
    $currency = $section['currency'];
    $sectionName = ($returns ? 'Devoluciones' : 'Salidas').' · '.($currency ?: 'Sin comprobante vigente');
    $paidLabel = $returns ? 'Reembolsado' : 'Pagado';
    $balanceLabel = $returns ? 'Por devolver' : 'Por cobrar';
  @endphp
  <table class="report retail" @if($loop->last) id="retail-summary" @endif>
    <thead>
      <tr><th class="retail-title" colspan="{{ $productFiltered ? 10 : 9 }}">{{ $sectionName }}</th></tr>
      <tr>
        <th class="left" style="width: {{ $productFiltered ? 17 : 22 }}%">Módulo</th>
        <th class="num" style="width: 6%">Tickets</th>
        <th class="num" style="width: 8%">Bandejas</th>
        <th class="num" style="width: 7%">Aves</th>
        <th class="num" style="width: 11%">Kg netos</th>
        @if($productFiltered)
          <th class="num">Importe filtrado</th>
        @endif
        <th class="num">{{ $productFiltered ? 'Total cuenta' : 'Importe' }}</th>
        <th class="num">Descuento</th>
        <th class="num">{{ $paidLabel }}</th>
        <th class="num">{{ $balanceLabel }}</th>
      </tr>
    </thead>
    <tbody>
      @php
        $summaries = $section['modules']->map(fn ($module) => $module['totals']);
        if ($summaries->count() > 1) {
            $summaries->put('Total', $section['totals']);
        }
      @endphp
      @foreach($summaries as $name => $summary)
        <tr @class(['retail-total' => $name === 'Total'])>
          <td>{{ $name }}</td>
          <td class="num">{{ number_format($summary['tickets']) }}</td>
          <td class="num">{{ number_format($summary['trays']) }}</td>
          <td class="num">{{ number_format($summary['birds']) }}</td>
          <td class="num">{{ number_format((float) $summary['weight'], 3) }}</td>
          @if($productFiltered)
            <td class="num">{{ $money($summary['product_amount']) }}</td>
          @endif
          <td class="num">{{ $currency ? $money($summary['total']) : '-' }}</td>
          <td class="num">{{ $currency ? $money($summary['discount']) : '-' }}</td>
          <td class="num balance">{{ $currency ? $money($summary['paid']) : '-' }}</td>
          <td @class(['num', 'credit' => $summary['balance'] > 0])>{{ $currency ? $money($summary['balance']) : '-' }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
@empty
  <p class="empty">No hay tickets minoristas para las jornadas y los filtros seleccionados.</p>
@endforelse
