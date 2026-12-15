@php
  $from = $date($report['period']['from']);
  $to = $date($report['period']['to']);
@endphp
<!doctype html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <title>{{ $title }} - Despacho de productos</title>
  <style>
    @page { margin: 13mm 12mm 15mm; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.4; color: {{ $reportPalette['body_text'] }}; background: {{ $reportPalette['page_background'] }}; }
    table { width: 100%; border-collapse: collapse; }
    .masthead { margin-bottom: 14px; background: {{ $reportPalette['primary'] }}; color: {{ $reportPalette['primary_text'] }}; }
    .masthead td { padding: 15px; vertical-align: middle; }
    .masthead .company { width: 55%; }
    .masthead .report-title { width: 45%; text-align: right; }
    .masthead strong { display: block; font-size: 20px; line-height: 1.2; }
    .masthead .company strong { font-size: 15px; }
    .masthead span { display: block; margin-top: 5px; font-size: 9px; }
    .metadata { table-layout: fixed; overflow-wrap: break-word; margin-bottom: 15px; }
    .metadata td { vertical-align: top; width: 50%; }
    .metadata .right { text-align: right; }
    .muted { color: {{ $reportPalette['muted_text'] }}; }
    .metrics { table-layout: fixed; margin-bottom: 17px; }
    .metrics td { width: 25%; padding: 11px 12px; vertical-align: top; background: {{ $reportPalette['accent'] }}; border: 1px solid {{ $reportPalette['border'] }}; }
    .metrics small { display: block; margin-bottom: 5px; color: {{ $reportPalette['muted_text'] }}; font-size: 8px; }
    .metrics strong { display: block; color: {{ $reportPalette['primary'] }}; font-size: 18px; line-height: 1.3; }
    .metrics .amount strong { font-size: 15px; }
    .metrics span { display: block; margin-top: 4px; font-size: 8px; color: {{ $reportPalette['muted_text'] }}; }
    .daily { margin-bottom: 16px; }
    .daily thead { display: table-header-group; }
    .daily tr { page-break-inside: avoid; }
    .daily th { padding: 7px 6px; font-size: 8px; font-weight: bold; text-align: right; background: {{ $reportPalette['accent'] }}; border-bottom: 1px solid {{ $reportPalette['border'] }}; }
    .daily th:first-child, .daily td:first-child { text-align: left; }
    .daily .day-heading th { padding: 10px; background: {{ $reportPalette['primary'] }}; color: {{ $reportPalette['primary_text'] }}; text-align: left; font-size: 13px; }
    .day-heading span { font-size: 8px; font-weight: normal; }
    .daily td { padding: 8px 6px; border-bottom: 1px solid {{ $reportPalette['border'] }}; text-align: right; vertical-align: middle; font-size: 9px; overflow-wrap: break-word; }
    .daily .product { font-size: 10px; font-weight: bold; }
    .daily .product small { display: block; margin-top: 2px; font-size: 7px; font-weight: normal; color: {{ $reportPalette['muted_text'] }}; }
    .daily .net { font-weight: bold; color: {{ $reportPalette['primary'] }}; }
    .daily .money { display: block; white-space: nowrap; }
    .daily .last-product { page-break-after: avoid; }
    .daily .day-total td { padding: 9px 6px; font-weight: bold; border-top: 2px solid {{ $reportPalette['primary'] }}; background: {{ $reportPalette['secondary'] }}; color: {{ $reportPalette['secondary_text'] }}; }
    .empty { padding: 35px 20px; border: 1px solid {{ $reportPalette['border'] }}; background: {{ $reportPalette['accent'] }}; text-align: center; }
    .empty strong { display: block; font-size: 15px; margin-bottom: 6px; }
    .notes { padding-top: 6px; font-size: 8px; color: {{ $reportPalette['muted_text'] }}; }
    @yield('styles')
  </style>
</head>
<body>
  <table class="masthead">
    <tr>
      <td class="company"><strong>{{ $company->nombre_comercial ?: $company->razon_social }}</strong><span>{{ $company->razon_social }}@if ($company->ruc) · RUC {{ $company->ruc }}@endif</span></td>
      <td class="report-title"><strong>{{ $title }}</strong><span>{{ $subtitle }}</span></td>
    </tr>
  </table>
  <table class="metadata">
    <tr>
      <td><strong>{{ $report['branch']['name'] }}</strong>
        @if (!empty($report['client']))
          <br><strong>Cliente · {{ $report['client']['name'] }}</strong>
          @if ($report['client']['document']) · {{ $report['client']['document_type'] }} {{ $report['client']['document'] }}@endif
        @endif
        <br><span class="muted">Periodo · {{ $from === $to ? $from : $from.' al '.$to }}</span>
        @if ($filterProduct)<br>Producto · {{ $filterProduct }}@endif</td>
      <td class="right"><strong>{{ $activity }}</strong><br><span class="muted">Generado · {{ \Carbon\CarbonImmutable::parse($report['generated_at'])->format('d/m/Y H:i') }}</span></td>
    </tr>
  </table>
  @yield('content')
</body>
</html>
