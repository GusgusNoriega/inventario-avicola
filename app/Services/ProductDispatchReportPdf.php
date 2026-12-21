<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\ProductoDespacho;
use Carbon\CarbonImmutable;
use DOMElement;
use Dompdf\Dompdf;
use Dompdf\Frame;
use Dompdf\Options;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class ProductDispatchReportPdf
{
    public function __construct(private readonly ReportPaletteService $reportPalettes) {}

    public function render(int $companyId, array $report, string $view, string $title, string $prefix, bool $preview): Response
    {
        $company = Empresa::query()->findOrFail($companyId);
        $palette = $this->reportPalettes->current($company);
        $html = view($view, [
            'company' => $company,
            'filterProduct' => ! empty($report['product_id']) ? ProductoDespacho::query()
                ->where('empresa_id', $companyId)->whereKey($report['product_id'])->value('nombre') : null,
            'report' => $report,
            'title' => $title,
            'summary' => $report['summary'],
            'number' => self::formatNumber(...),
            'date' => static fn (string $value): string => CarbonImmutable::parse($value)->format('d/m/Y'),
            'reportPalette' => $palette,
        ])->render();

        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('tempDir', storage_path('framework/cache'));
        $pdf = new Dompdf($options);
        $colors = array_map($this->reportPalettes->dompdfColor(...), $palette);
        $callbacks = [[
            'event' => 'begin_page_render',
            'f' => static function (mixed $frame, mixed $canvas) use ($colors): void {
                $canvas->filled_rectangle(0, 0, $canvas->get_width(), $canvas->get_height(), $colors['page_background']);
            },
        ]];
        $detailTop = null;
        if (! empty($report['details'])) {
            $callbacks[] = [
                'event' => 'end_frame',
                'f' => static function (Frame $frame) use (&$detailTop): void {
                    $node = $frame->get_node();
                    if ($node instanceof DOMElement && $node->getAttribute('id') === 'movement-notes') {
                        $detailTop = $frame->get_position('y') + $frame->get_margin_height() + 5;
                    }
                },
            ];
        }
        $pdf->setCallbacks($callbacks);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        if (! empty($report['details'])) {
            // Dibujar el detalle directamente evita miles de filas HTML en memoria.
            $table = new ProductDispatchWholesalePdfTable(
                $pdf->getCanvas(), $font, $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold'), $colors,
            );
            $table->draw($report, $detailTop);
        }
        $area = ($report['section'] ?? null) === 'wholesale_tickets' ? 'Reporte de salidas' : 'Despacho de productos';
        $pdf->getCanvas()->page_text(
            36, 568, $area.'  |  '.$title.'  |  Página {PAGE_NUM} de {PAGE_COUNT}',
            $font, 7, $colors['muted_text'],
        );
        if ($report['client'] ?? null) {
            $name = Str::slug(Str::limit($report['client']['name'], 50, ''));
            $prefix .= '-'.($name ?: 'cliente').'-'.$report['client_id'];
        }
        $filename = $prefix.'-'.$report['period']['from'].'-'.$report['period']['to'].'.pdf';

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($preview ? 'inline' : 'attachment').'; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public static function formatNumber(mixed $value, int $precision = 0): string
    {
        [$integer, $fraction] = array_pad(explode('.', (string) $value, 2), 2, '');
        $grouped = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integer);

        return $grouped.($precision > 0 ? '.'.str_pad(substr($fraction, 0, $precision), $precision, '0') : '');
    }
}
