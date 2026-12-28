@php
  $money = static fn ($amount) => $amount === null ? '-' : number_format((float) $amount, 2);
@endphp
<p class="updated">{{ $data['module'] }} · {{ $data['filter'] }} · Saldos al {{ $generatedAt->format('d/m/Y H:i') }}</p>
@if(!empty($data['public_balances']))
  <table class="report retail">
    <thead>
      <tr><th class="retail-title" colspan="5">Venta público · Minorista 2 · Despachos sin cliente</th></tr>
      <tr>
        <th>Moneda</th><th>Saldo anterior</th><th>Despachado en el periodo</th><th>Cobrado en el periodo</th><th>Saldo al cierre</th>
      </tr>
    </thead>
    <tbody>
      @foreach($data['public_balances'] as $currency => $amounts)
        <tr>
          <td>{{ $currency }}</td>
          <td class="num">{{ $money($amounts['opening']) }}</td>
          <td class="num">{{ $money($amounts['sales']) }}</td>
          <td class="num">{{ $money($amounts['payments']) }}</td>
          <td class="num balance">{{ $money($amounts['balance']) }}</td>
        </tr>
      @endforeach
    </tbody>
  </table>
  <p class="retail-note">El saldo al cierre se calcula con los movimientos vigentes, incluidos los cobros sin asignar a un ticket. Un saldo negativo indica un anticipo.
    @if($productFiltered) El resumen abarca toda la cuenta seleccionada. El detalle muestra los tickets con los productos elegidos. @endif
  </p>
@endif
<p class="retail-note">El detalle por ticket usa la jornada del despacho. Solo descuenta pagos aplicados al comprobante, incluidos los posteriores al periodo.</p>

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
