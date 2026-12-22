<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Dompdf\Canvas;

final class ProductDispatchWholesalePdfTable
{
    private const MARGIN = 34;

    private const HEADER_HEIGHT = 44;

    private const FONT_SIZE = 7;

    public function __construct(
        private readonly Canvas $canvas,
        private readonly string $font,
        private readonly string $bold,
        private readonly array $colors,
    ) {}

    public function draw(array $report, ?float $top): void
    {
        $incoming = $report['section'] === 'receipts';
        $from = CarbonImmutable::parse($report['period']['from'])->format('d/m/Y');
        $to = CarbonImmutable::parse($report['period']['to'])->format('d/m/Y');
        $section = match ($report['section']) {
            'quick_dispatch' => 'Detalle por ticket · '.$report['station_name'],
            'wholesale_tickets' => 'Mayorista 1 · Tickets de despacho',
            default => $incoming ? 'Etiquetas recibidas' : 'Etiquetas despachadas',
        };
        $title = $section.'  ·  '.$from.($to !== $from ? ' al '.$to : '');
        $width = $this->canvas->get_width() - 2 * self::MARGIN;
        $columns = $this->columns($report['section'], $width);
        $bottom = $this->canvas->get_height() - 43;
        $y = $top ?? $bottom;
        $needsHeader = true;

        foreach ($report['details'] as $row) {
            if ($report['section'] === 'quick_dispatch') {
                $row = $this->dispatchRow($row);
            } elseif ($report['section'] === 'wholesale_tickets') {
                $row = $this->ticketRow($row);
            } else {
                $row['date_time'] = CarbonImmutable::parse($row['date_time'])->format('d/m/Y H:i:s');
                $row['weight_kg'] = ProductDispatchReportPdf::formatNumber($row['weight_kg'], 3);
                if ($incoming) {
                    $row['weight_source'] = $row['weight_source'] === 'MANUAL' ? 'Manual' : 'Balanza';
                } else {
                    $row['code'] .= "\n".($row['truck_reference'] ?: 'Sin referencia');
                    $row['amount'] = $row['currency'].' '.ProductDispatchReportPdf::formatNumber($row['amount'], 2);
                }
            }

            $cells = [];
            $height = 0;
            foreach ($columns as $field => $column) {
                $cells[$field] = $this->wrap($row[$field] ?? '—', $column['font'], $column['width'] - 12);
                $height = max($height, count($cells[$field]) * 10 + 9);
            }
            if ($y + ($needsHeader ? self::HEADER_HEIGHT : 0) + $height > $bottom) {
                $this->canvas->new_page();
                $this->canvas->filled_rectangle(0, 0, $this->canvas->get_width(), $this->canvas->get_height(), $this->colors['page_background']);
                $y = 37;
                $needsHeader = true;
            }
            if ($needsHeader) {
                $this->drawHeader($columns, $title, $width, $y);
                $y += self::HEADER_HEIGHT;
                $needsHeader = false;
            }

            foreach ($cells as $field => $lines) {
                $lineTop = $y + ($height - count($lines) * 10) / 2;
                foreach ($lines as $line) {
                    $this->text($line, $columns[$field], $lineTop);
                    $lineTop += 10;
                }
            }
            $y += $height;
            $this->canvas->line(self::MARGIN, $y, self::MARGIN + $width, $y, $this->colors['border'], 0.5);
        }
    }

    private function dispatchRow(array $line): array
    {
        $number = ProductDispatchReportPdf::formatNumber(...);
        $code = $line['code']."\n".$line['date_time'];
        if ($line['truck_reference']) {
            $code .= "\nCamión · ".$line['truck_reference'];
        }

        return [
            'code' => $code,
            'product_name' => $line['number'].'. '.$line['product_name'],
            'quantity' => $number($line['quantity']),
            'weight_kg' => $number($line['weight_kg'], 3),
            'price' => $number($line['price'], 4).' / '.$line['unit'],
            'amount' => $line['currency'].' '.$number($line['amount'], 2),
            'ticket_total' => $line['ticket_total'] === null ? '' : $line['currency'].' '.$number($line['ticket_total'], 2),
        ];
    }

    private function ticketRow(array $ticket): array
    {
        $lines = collect($ticket['products']);
        $number = ProductDispatchReportPdf::formatNumber(...);

        return [
            'date_time' => CarbonImmutable::parse($ticket['date'])->format('d/m/Y'),
            'code' => $ticket['code'],
            'client' => $ticket['destination'],
            'product_name' => $lines->implode('name', "\n"),
            'weighings' => $lines->implode('weighings', "\n"),
            'birds' => $lines->implode('birds', "\n"),
            'weight_kg' => $lines->map(fn ($row) => $number($row['kg'], 3))->implode("\n"),
            'price' => $lines->map(fn ($row) => $row['price'] === null ? '—' : $number($row['price'], 4))->implode("\n"),
            'amount' => $lines->map(fn ($row) => $row['amount'] === null ? '—' : $number($row['amount'], 2))->implode("\n"),
            'visible' => $ticket['amount'] === null ? '—'
                : ($ticket['partial'] ? "Parcial\n" : '').$number($ticket['amount'], 2),
        ];
    }

    private function columns(string $section, float $width): array
    {
        $incoming = $section === 'receipts';
        $fields = match ($section) {
            'quick_dispatch' => [
                'code' => ['Ticket / Fecha y hora', 19],
                'product_name' => ['Producto y presentación', 24],
                'quantity' => ['Cantidad', 7],
                'weight_kg' => ['Neto (kg)', 10],
                'price' => ['Precio de venta', 12],
                'amount' => ['Importe', 14],
                'ticket_total' => ['Total del ticket', 14],
            ],
            'wholesale_tickets' => [
                'date_time' => ['Jornada', 9],
                'code' => ['Ticket', 12],
                'client' => ['Destino', 16],
                'product_name' => ['Producto', 13],
                'weighings' => ['Pesadas', 6],
                'birds' => ['Aves', 5],
                'weight_kg' => ['Neto (kg)', 10],
                'price' => ['S/ por kg', 9],
                'amount' => ['Importe S/', 10],
                'visible' => ['Visible S/', 10],
            ],
            default => [
                'date_time' => ['Fecha y hora', $incoming ? 16 : 14],
                'code' => $incoming ? ['Recepción', 18] : ['Ticket / Camión', 16],
                'client' => ['Cliente', $incoming ? 0 : 16],
                'product_name' => ['Producto', $incoming ? 27 : 17],
                'barcode' => ['Código de barras', $incoming ? 15 : 13],
                'weight_source' => ['Origen', $incoming ? 12 : 0],
                'weight_kg' => ['Peso (kg)', $incoming ? 12 : 9],
                'amount' => ['Importe', $incoming ? 0 : 15],
            ],
        };
        $columns = [];
        $x = self::MARGIN;
        foreach ($fields as $field => [$label, $percent]) {
            if ($percent === 0) {
                continue;
            }
            $columns[$field] = [
                'label' => $label, 'x' => $x, 'width' => $width * $percent / 100,
                'font' => in_array($field, ['product_name', 'weight_kg', 'ticket_total'], true) ? $this->bold : $this->font,
                'right' => in_array($field, ['weight_kg', 'amount', 'price', 'weighings', 'birds', 'visible', 'quantity', 'ticket_total'], true),
                'color' => $this->colors[$field === 'weight_kg' ? 'primary' : 'body_text'],
            ];
            $x += $columns[$field]['width'];
        }

        return $columns;
    }

    private function drawHeader(array $columns, string $title, float $width, float $y): void
    {
        $this->canvas->filled_rectangle(self::MARGIN, $y, $width, 24, $this->colors['primary']);
        $this->canvas->text(self::MARGIN + 6, $y + 5, $title, $this->bold, 9, $this->colors['primary_text']);
        $this->canvas->filled_rectangle(self::MARGIN, $y + 24, $width, 20, $this->colors['accent']);
        foreach ($columns as $column) {
            $column['font'] = $this->bold;
            $column['color'] = $this->colors['body_text'];
            $this->text($column['label'], $column, $y + 28);
        }
    }

    private function text(string $value, array $column, float $y): void
    {
        $offset = $column['right'] ? $column['width'] - 6 - $this->canvas->get_text_width($value, $column['font'], self::FONT_SIZE) : 6;
        $this->canvas->text($column['x'] + $offset, $y, $value, $column['font'], self::FONT_SIZE, $column['color']);
    }

    private function wrap(string $value, string $font, float $width): array
    {
        $lines = [];
        foreach (explode("\n", $value) as $line) {
            $line = trim($line);
            while ($this->canvas->get_text_width($line, $font, self::FONT_SIZE) > $width) {
                $length = 0;
                $used = 0;
                foreach (mb_str_split($line) as $char) {
                    $used += $this->canvas->get_text_width($char, $font, self::FONT_SIZE);
                    if ($used > $width) {
                        break;
                    }
                    $length++;
                }
                $fit = mb_substr($line, 0, max(1, $length));
                $break = mb_strrpos($fit, ' ') ?: mb_strlen($fit);
                $lines[] = mb_substr($line, 0, $break);
                $line = ltrim(mb_substr($line, $break));
            }
            $lines[] = $line;
        }

        return $lines;
    }
}
