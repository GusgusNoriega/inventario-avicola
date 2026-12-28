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
  <p class="retail-note">El saldo al cierre incluye el saldo anterior y todos los cobros vigentes de Venta público de Minorista 2. Un saldo negativo indica un anticipo.</p>
@endif
@if($data['summaries']->contains('show_net', true))
  <p class="retail-note"><strong>Saldo neto por módulo (sin saldo anterior) = pendiente en tickets − cobros sin asignar del periodo.</strong></p>
  <p class="retail-note">Solo se resta la parte sin aplicar de los cobros con módulo registrado.
    @if($productFiltered) Estos cobros abarcan toda la cuenta seleccionada. @endif
    Cada ticket refleja sus pagos aplicados, incluso los posteriores al periodo.</p>
@elseif(!empty($validated['estado_pago']))
  <p class="retail-note">Cada ticket refleja solo sus pagos aplicados, incluso los posteriores al periodo. Elige «Todos los estados» para incluir los cobros sin asignar en el resumen.</p>
@endif

@forelse($data['summaries'] as $section)
  @php
    $returns = $section['is_return'];
    $currency = $section['currency'];
    $showNet = $section['show_net'];
    $sectionName = ($returns ? 'Devoluciones' : 'Salidas').' · '.($currency ?: 'Sin comprobante vigente');
  @endphp
  <table class="report retail" @if($loop->last) id="retail-summary" @endif>
    <thead>
      <tr><th class="retail-title" colspan="{{ ($productFiltered ? 10 : 9) + ($showNet ? 2 : 0) }}">{{ $sectionName }}</th></tr>
      <tr>
        <th class="left" style="width: {{ $showNet ? 15 : ($productFiltered ? 17 : 22) }}%">Módulo</th>
        <th class="num" style="width: 5%">Tickets</th>
        <th class="num" style="width: 6%">Bandejas</th>
        <th class="num" style="width: 5%">Aves</th>
        <th class="num" style="width: 9%">Kg netos</th>
        @if($productFiltered)
          <th class="num">Importe<br>filtrado</th>
        @endif
        <th class="num">{{ $productFiltered ? 'Total cuenta' : ($returns ? 'Importe' : 'Despachado') }}</th>
        <th class="num">Descuento</th>
        @if($returns)
          <th class="num">Reembolsado</th>
          <th class="num">Por devolver</th>
        @else
          <th class="num">Aplicado<br>a tickets</th>
          <th class="num">Pendiente<br>en tickets</th>
          @if($showNet)
            <th class="num">Cobros<br>sin asignar</th>
            <th class="num">Saldo neto</th>
          @endif
        @endif
      </tr>
    </thead>
    <tbody>
      @foreach($section['rows'] as $name => $summary)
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
          <td @class(['num', 'credit' => !$showNet && $summary['balance'] > 0])>{{ $currency ? $money($summary['balance']) : '-' }}</td>
          @if($showNet)
            <td class="num balance">{{ $money($summary['unapplied']) }}</td>
            <td @class(['num', 'credit' => $summary['net_balance'] > 0, 'balance' => $summary['net_balance'] <= 0])>{{ $money($summary['net_balance']) }}</td>
          @endif
        </tr>
      @endforeach
    </tbody>
  </table>
@empty
  <p class="empty">No hay tickets minoristas para las jornadas y los filtros seleccionados.</p>
@endforelse
