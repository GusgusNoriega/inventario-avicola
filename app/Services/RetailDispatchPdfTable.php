<?php

namespace App\Services;

use App\Models\Comprobante;
use Carbon\CarbonImmutable;
use DOMElement;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\Frame;

/**
 * El resumen se compone en Blade. Dibujar los tickets directamente evita
 * mantener miles de filas y celdas HTML en memoria durante la paginación.
 */
final class RetailDispatchPdfTable
{
    private const MARGIN = 22.5;

    private const HEADER_HEIGHT = 36;

    private const SIZE = 7.5;

    private readonly Canvas $canvas;

    private readonly string $font;

    private readonly string $bold;

    private readonly float $width;

    public function __construct(private readonly Dompdf $pdf, private readonly array $colors)
    {
        $this->canvas = $pdf->getCanvas();
        $this->font = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
        $this->bold = $pdf->getFontMetrics()->getFont('DejaVu Sans', 'bold');
        $this->width = $this->canvas->get_width() - 2 * self::MARGIN;
    }

    public function render(array $payload): void
    {
        $top = null;
        $this->pdf->setCallbacks([
            ['event' => 'begin_page_render', 'f' => $this->background(...)],
            ['event' => 'end_frame', 'f' => static function (Frame $frame) use (&$top): void {
                $node = $frame->get_node();
                if ($node instanceof DOMElement && $node->getAttribute('id') === 'retail-summary') {
                    $top = $frame->get_position('y') + $frame->get_margin_height();
                }
            }],
        ]);
        $this->pdf->render();

        $y = $top ?? $this->canvas->get_height();
        foreach ($payload['data']['sections'] as $section) {
            $operation = $section['is_return'] ? 'Devoluciones' : 'Salidas';
            foreach ($section['modules'] as $module => $group) {
                $count = $group['totals']['tickets'];
                $title = $module.'   /   '.$operation.'   /   '.($section['currency'] ?: 'Sin comprobante vigente')
                    .'   ·   '.$count.($count === 1 ? ' ticket' : ' tickets');
                $y = $this->tickets($title, $group['rows'], $section['is_return'], ! empty($payload['productNames']), $y + 10);
            }
        }

        $period = CarbonImmutable::parse($payload['from'])->format('d/m/Y').' al '.CarbonImmutable::parse($payload['to'])->format('d/m/Y');
        $this->canvas->page_text(
            self::MARGIN, $this->canvas->get_height() - 21,
            $payload['title'].'   ·   '.$period.'   ·   Página {PAGE_NUM} de {PAGE_COUNT}',
            $this->font, 7, $this->colors['muted_text'],
        );
    }

    private function background(): void
    {
        $this->canvas->filled_rectangle(0, 0, $this->canvas->get_width(), $this->canvas->get_height(), $this->colors['page_background']);
    }

    private function tickets(string $title, iterable $rows, bool $returns, bool $productFiltered, float $y): float
    {
        $columns = [
            'date' => ['Jornada', 7], 'ticket' => ['Ticket / Doc.', 10],
            'customer' => ['Cliente', 14], 'products' => ['Producto', $productFiltered ? 8 : 16],
            'trays' => ['Band.', 4], 'birds' => ['Aves', 4], 'weight' => ['Kg netos', 7],
            ...($productFiltered ? ['product_amount' => ['Imp. filtrado', 8]] : []),
            'total' => [$productFiltered ? 'Total ticket' : 'Importe', 8], 'discount' => ['Dscto.', 6],
            'paid' => [$returns ? 'Reembolsado' : 'Pagado', 8],
            'balance' => [$returns ? 'Por devolver' : 'Por cobrar', 8], 'status' => ['Estado', 8],
        ];
        $weightSeparator = $productFiltered ? "\n" : ' ';
        $header = true;
        foreach ($rows as $index => $row) {
            $products = $row['products']->map(fn ($product) => $product['name'].($row['products']->count() > 1
                ? $weightSeparator.'('.number_format((float) $product['weight'], 3).' kg)' : ''))->implode("\n");
            [$status, $statusColor] = match ($row['status']) {
                Comprobante::STATUS_PAID => [$returns ? 'Reembolsado' : 'Pagado', 'primary'],
                Comprobante::STATUS_PARTIAL => ['Parcial', 'debit'],
                Comprobante::STATUS_PENDING => ['Pendiente', 'credit'],
                default => ['Sin comprobante', 'muted_text'],
            };
            $cells = [
                'date' => [CarbonImmutable::parse($row['date'])->format('d/m/Y')],
                'ticket' => $this->wrap(trim($row['ticket']."\n".$row['document']), $columns['ticket'][1]),
                'customer' => $this->wrap($row['customer'], $columns['customer'][1]),
                'products' => $this->wrap($products, $columns['products'][1]),
                'trays' => [number_format($row['trays'])],
                'birds' => [number_format($row['birds'])],
                'weight' => [number_format((float) $row['weight'], 3)],
                'status' => [$status],
            ];
            foreach (['product_amount', 'total', 'discount', 'paid', 'balance'] as $field) {
                if (! isset($columns[$field])) {
                    continue;
                }
                $cells[$field] = [$row[$field] === null ? '-' : number_format((float) $row[$field], 2)];
            }
            $height = max(array_map('count', $cells)) * 10 + 6;
            if ($y + ($header ? self::HEADER_HEIGHT : 0) + $height > $this->canvas->get_height() - 32) {
                $this->canvas->new_page();
                $this->background();
                $y = self::MARGIN;
                $header = true;
            }
            if ($header) {
                $this->canvas->filled_rectangle(self::MARGIN, $y, $this->width, 19, $this->colors['primary']);
                $this->canvas->text(self::MARGIN + 5, $y + 4, $title, $this->bold, 8, $this->colors['primary_text']);
                $this->canvas->filled_rectangle(self::MARGIN, $y + 19, $this->width, 17, $this->colors['secondary']);
                $y += self::HEADER_HEIGHT;
            }
            if ($index % 2 === 1) {
                $this->canvas->filled_rectangle(self::MARGIN, $y, $this->width, $height, $this->colors['accent']);
            }
            $x = self::MARGIN;
            foreach ($columns as $field => [$label, $percent]) {
                $width = $this->width * $percent / 100;
                $right = ! in_array($field, ['date', 'ticket', 'customer', 'products'], true);
                if ($header) {
                    $this->text($label, $x, $y - 13, $width, $right, 'secondary_text', 7);
                }
                $lineY = $y + ($height - count($cells[$field]) * 10) / 2;
                $color = match ($field) {
                    'paid' => 'primary',
                    'balance' => $row['balance'] > 0 ? 'credit' : 'body_text',
                    'status' => $statusColor,
                    default => 'body_text',
                };
                foreach ($cells[$field] as $line) {
                    $this->text($line, $x, $lineY, $width, $right, $color);
                    $lineY += 10;
                }
                $x += $width;
            }
            $header = false;
            $y += $height;
            $this->canvas->line(self::MARGIN, $y, $x, $y, $this->colors['border'], .5);
        }

        return $y;
    }

    private function text(string $line, float $x, float $y, float $width, bool $right, string $color, float $size = self::SIZE): void
    {
        $font = $color === 'body_text' ? $this->font : $this->bold;
        $length = $this->canvas->get_text_width($line, $font, $size);
        if ($length > $width - 8) {
            $size *= ($width - 8) / $length;
            $length = $width - 8;
        }
        $this->canvas->text($x + ($right ? $width - 4 - $length : 4), $y, $line, $font, $size, $this->colors[$color]);
    }

    /** @return list<string> */
    private function wrap(string $text, int $percent): array
    {
        $width = $this->width * $percent / 100 - 8;
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            while ($this->canvas->get_text_width($line, $this->font, self::SIZE) > $width) {
                $used = 0;
                $length = 0;
                foreach (mb_str_split($line) as $char) {
                    $used += $this->canvas->get_text_width($char, $this->font, self::SIZE);
                    if ($used > $width) {
                        break;
                    }
                    $length++;
                }
                $break = mb_strrpos(mb_substr($line, 0, $length), ' ') ?: max(1, $length);
                $lines[] = mb_substr($line, 0, $break);
                $line = ltrim(mb_substr($line, $break));
            }
            $lines[] = $line;
        }

        return $lines;
    }
}
