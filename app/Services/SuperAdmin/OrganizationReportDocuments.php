<?php

namespace App\Services\SuperAdmin;

use App\Models\Organization;
use App\Support\SpreadsheetExport;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpSpreadsheet\Chart\{Chart, DataSeries, DataSeriesValues, Legend, PlotArea, Title};
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class OrganizationReportDocuments
{
    public const LABELS = [
        'messages' => 'Total messages', 'delivered' => 'Delivered', 'read' => 'Read',
        'failed' => 'Failed', 'delivery_rate' => 'Delivery rate', 'contacts' => 'Total contacts',
        'broadcasts' => 'Broadcasts', 'api' => 'API requests',
    ];

    private const WORKSPACE_LABELS = [
        'messages' => 'Total messages', 'conversations' => 'Conversations', 'inbound' => 'Inbound',
        'outbound' => 'Outbound', 'delivery_rate' => 'Delivery rate', 'delivered' => 'Delivered',
        'read' => 'Read', 'failed' => 'Failed',
    ];

    public function __construct(private readonly OrganizationReport $reports) {}

    public function write(string $destination, object $export, Organization $organization): void
    {
        $report = $this->reports->summary($organization, $export->date_from, $export->date_to);
        if ($export->format === 'pdf') {
            if (file_put_contents($destination, $this->renderPdf($report)) === false) {
                throw new \RuntimeException('Unable to write the report PDF.');
            }
            return;
        }

        SpreadsheetExport::save($destination, [
            'Overview' => static function (): void {},
        ], fn (Spreadsheet $book) => $this->dashboard($book, $report));
    }

    public function workspaceDownload(array $overview, string $name, string $scope, string $format)
    {
        $delivery = $overview['delivery'];
        $delivered = $delivery['delivered'] + $delivery['read'];
        $metrics = array_intersect_key($overview, self::WORKSPACE_LABELS);
        $metrics['delivered'] = $delivered;
        $report = [
            'workspace_scope' => $scope,
            'organization' => ['name' => $name],
            'range' => $overview['range'] + ['timezone' => config('app.timezone')],
            'metrics' => array_map(fn ($value) => ['current' => $value], $metrics),
            'trend' => $overview['trend'],
            'delivery' => ['delivered' => $delivered, 'failed' => $delivery['failed'],
                'awaiting' => max(0, $overview['outbound'] - $delivered - $delivery['failed'])],
            'read_rate' => $delivery['eligible'] > 0 ? round(100 * $delivery['read'] / $delivery['eligible'], 1) : null,
            'channels' => ['Inbound' => $overview['inbound'], 'Outbound' => $overview['outbound']],
        ];
        $filename = 'workspace-overview-'.$report['range']['from'].'-to-'.$report['range']['to'];
        if ($format === 'pdf') {
            $contents = $this->renderPdf($report);
            return response()->streamDownload(static function () use ($contents): void {
                echo $contents;
            }, $filename.'.pdf', ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store']);
        }

        return SpreadsheetExport::workbook($filename, ['Overview' => static function (): void {}],
            fn (Spreadsheet $book) => $this->dashboard($book, $report));
    }

    private function chartRows(array $report): array
    {
        return [
            ['Daily message activity', DataSeries::TYPE_LINECHART, 'A11:H25',
                [['Date', 'Messages'], ...array_map(fn ($row) => [$row['date'], $row['messages']], $report['trend'])]],
            ['Outbound delivery status', DataSeries::TYPE_DOUGHNUTCHART, 'I11:P25',
                [['Status', 'Messages'], ...$this->pairs($report['delivery'])]],
            ['Broadcasts delivered', DataSeries::TYPE_BARCHART, 'A26:H40',
                [['Campaign', 'Delivered'], ...array_map(fn ($row) => [$row['name'], (int) $row['delivered']], $report['broadcasts'] ?? [])]],
            ['Recorded API requests', DataSeries::TYPE_BARCHART, 'I26:P40',
                [['Result', 'Requests'], ...$this->pairs($report['api'] ?? [])]],
            ['Top template usage', DataSeries::TYPE_BARCHART, 'A41:H55',
                [['Template', 'Messages'], ...array_map(fn ($row) => [$row['template_name'], (int) $row['used']], $report['templates'] ?? [])]],
        ];
    }

    private function pairs(array $values): array
    {
        $rows = [];
        foreach ($values as $label => $count) {
            $rows[] = [ucfirst($label), $count];
        }
        return $rows;
    }

    private function dashboard(Spreadsheet $book, array $report): void
    {
        $sheet = $book->getSheet(0);
        $sheet->freezePane('A7')->setSelectedCell('A1');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)->setFitToWidth(1)->setFitToHeight(1)
            ->setHorizontalCentered(true)->setPrintArea('A1:P41');
        foreach (range('A', 'P') as $column) {
            $sheet->getColumnDimension($column)->setWidth(12);
        }
        $sheet->getStyle('A1:P41')->getAlignment()->setVertical('center');
        $sheet->mergeCells('D2:P2')->setCellValue('D2', 'Organization performance overview');
        $sheet->getStyle('A1:P3')->getFill()->setFillType('solid')->getStartColor()->setRGB('064735');
        $sheet->getStyle('D2')->getFont()->setBold(true)->setSize(20)->getColor()->setRGB('FFFFFF');
        $sheet->getRowDimension(2)->setRowHeight(34);
        $logo = new Drawing();
        $logo->setPath(public_path('assets/logo-report.png'))->setHeight(35)->setCoordinates('A2')->setOffsetX(8)->setWorksheet($sheet);
        $organization = $report['organization'];
        $scope = $report['workspace_scope'] ?? 'Organization #'.$organization['id'].'  |  '.ucfirst($organization['status']);
        $sheet->mergeCells('A4:P4')->setCellValueExplicit('A4', $organization['name'].'  |  '.$scope, 's');
        $sheet->mergeCells('A5:P5')->setCellValue('A5', $report['range']['from'].' to '.$report['range']['to'].'  |  '.$report['range']['timezone'].'  |  Generated '.now()->toDateTimeString());
        $sheet->mergeCells('A6:P6')->setCellValue('A6', 'Delivery and read rates use outbound attempts. Delivered includes read messages.');
        $sheet->getStyle('A4:P6')->getFill()->setFillType('solid')->getStartColor()->setRGB('EFF6F2');
        $sheet->getStyle('A4')->getFont()->setBold(true)->setSize(13);
        $sheet->getStyle('A5:A6')->getFont()->setSize(10)->getColor()->setRGB('415950');
        $sheet->getRowDimension(4)->setRowHeight(23);
        $sheet->getRowDimension(8)->setRowHeight(21);
        $labels = isset($report['workspace_scope']) ? self::WORKSPACE_LABELS : self::LABELS;
        foreach (array_chunk(range('A', 'P'), 2) as $index => [$start, $end]) {
            $key = array_keys($labels)[$index];
            $sheet->mergeCells($start.'8:'.$end.'8')->setCellValue($start.'8', $labels[$key]);
            $sheet->mergeCells($start.'9:'.$end.'9');
            $value = $report['metrics'][$key]['current'];
            $sheet->setCellValue($start.'9', $value === null ? 'Unavailable' : ($key === 'delivery_rate' ? $value / 100 : $value));
            $sheet->getStyle($start.'8:'.$end.'9')->getFill()->setFillType('solid')->getStartColor()
                ->setRGB(match ($key) {
                    'failed' => 'FDE8E9', 'broadcasts' => 'FFF2D6', 'read', 'api' => 'E3EFFB',
                    default => $index % 2 ? 'DDF4E9' : 'EDF8F2',
                });
            $sheet->getStyle($start.'8:'.$end.'9')->getAlignment()->setHorizontal('center');
            $sheet->getStyle($start.'8')->getFont()->setBold(true)->setSize(10);
            $sheet->getStyle($start.'9')->getFont()->setBold(true)->setSize(18);
            $sheet->getStyle($start.'9')->getNumberFormat()->setFormatCode($key === 'delivery_rate' ? '0.0%' : '#,##0');
        }
        $sheet->getRowDimension(9)->setRowHeight(29);
        $read = $report['read_rate'] === null ? 'Unavailable' : $report['read_rate'].'%';
        $sheet->mergeCells('A10:P10')->setCellValue('A10', 'Read rate  '.$read.'  |  Messages recorded across '.count($report['trend']).' reporting days');
        $sheet->getStyle('A10')->getFont()->setSize(10)->getColor()->setRGB('415950');
        $sheet->mergeCells('I26:P26')->setCellValue('I26', 'Outbound delivery summary');
        $sheet->getStyle('I26:P26')->getFill()->setFillType('solid')->getStartColor()->setRGB('064735');
        $sheet->getStyle('I26')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        foreach ($this->pairs($report['delivery']) as $index => [$status, $count]) {
            $row = $index + 27;
            $sheet->mergeCells("I{$row}:N{$row}")->setCellValue('I'.$row, $status);
            $sheet->mergeCells("O{$row}:P{$row}")->setCellValue('O'.$row, $count);
            $sheet->getStyle("I{$row}:P{$row}")->getFill()->setFillType('solid')->getStartColor()
                ->setRGB(['DCF4E8', 'FDE8E9', 'FFF2D6'][$index]);
            $sheet->getStyle('O'.$row)->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getRowDimension($row)->setRowHeight(21);
        }

        [$activity, $delivery, , $api] = $this->chartRows($report);
        $thirdChart = isset($report['workspace_scope'])
            ? ['Inbound and outbound', DataSeries::TYPE_BARCHART, 'A26:H40', [['Direction', 'Messages'], ...$this->pairs($report['channels'])]]
            : [$api[0], $api[1], 'A26:H40', $api[3]];
        $sheet->getColumnDimension('R')->setVisible(false);
        $sheet->getColumnDimension('S')->setVisible(false);
        $first = 1;
        foreach ([$activity, $delivery, $thirdChart] as $index => [$name, $type, $position, $rows]) {
            $start = $first + 1;
            $last = $first + count($rows) - 1;
            $sheet->fromArray($rows, null, 'R'.$first, true);
            $first = $last + 1;
            if ($last < $start) {
                continue;
            }
            $size = $last - $start + 1;
            $label = new DataSeriesValues('String', "Overview!\$R\${$start}:\$R\${$last}", null, $size, array_column(array_slice($rows, 1), 0));
            $data = new DataSeriesValues('Number', "Overview!\$S\${$start}:\$S\${$last}", null, $size, array_column(array_slice($rows, 1), 1));
            $donut = $type === DataSeries::TYPE_DOUGHNUTCHART;
            $series = new DataSeries($type, $donut ? null : DataSeries::GROUPING_STANDARD, [0], [], [$label], [$data],
                $type === DataSeries::TYPE_BARCHART ? DataSeries::DIRECTION_COL : null);
            $chart = new Chart('organizationChart'.$index, new Title($name), $donut ? new Legend(Legend::POSITION_RIGHT) : null, new PlotArea(null, [$series]), false);
            [$top, $bottom] = explode(':', $position);
            $chart->setTopLeftPosition($top)->setBottomRightPosition($bottom);
            $sheet->addChart($chart);
        }
    }

    private function renderPdf(array $report): string
    {
        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $pdf = new Dompdf($options);
        $charts = [];
        foreach ($this->chartRows($report) as $index => [, $type, , $rows]) {
            $charts[$index] = $this->svg($type, array_column(array_slice($rows, 1), 1));
        }
        $pdf->loadHtml(view('reports.organization', [
            'report' => $report, 'labels' => isset($report['workspace_scope']) ? self::WORKSPACE_LABELS : self::LABELS, 'charts' => $charts,
            'logo' => 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('assets/logo-report.png'))),
        ])->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();
        $font = $pdf->getFontMetrics()->getFont('DejaVu Sans');
        $canvas = $pdf->getCanvas();
        $canvas->page_text(35, 807, 'CONFIDENTIAL  |  WhatsApp CRM  |  '.now()->toDateTimeString().' '.config('app.timezone'), $font, 8, [0.24, 0.34, 0.31]);
        $canvas->page_text(487, 807, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0.24, 0.34, 0.31]);
        return $pdf->output();
    }

    private function svg(string $type, array $values): string
    {
        $max = max([1, ...$values]);
        $width = 310;
        $height = 82;
        $points = '';
        $shapes = '<path d="M10 73H300 M10 41H300 M10 9H300" stroke="#dce9e3" fill="none"/>';
        if ($type === DataSeries::TYPE_DOUGHNUTCHART) {
            $shapes = '<circle cx="155" cy="41" r="31" stroke="#dce9e3" stroke-width="12" fill="none"/>';
            $offset = 0;
            $total = array_sum($values);
            foreach ($values as $index => $value) {
                $length = $total ? $value / $total * 194.779 : 0;
                $color = ['#0d9660', '#d14e54', '#e4ab32'][$index];
                if ($length > 0) {
                    $shapes .= sprintf('<circle cx="155" cy="41" r="31" stroke="%s" stroke-width="12" fill="none" stroke-dasharray="%.3F 194.779" stroke-dashoffset="%.3F" transform="rotate(-90 155 41)"/>', $color, $length, -$offset);
                }
                $offset += $length;
            }
        } elseif ($type === DataSeries::TYPE_LINECHART) {
            foreach ($values as $index => $value) {
                $points .= sprintf('%.2F,%.2F ', 10 + $index * 288 / max(1, count($values) - 1), 73 - $value * 62 / $max);
            }
            $shapes .= '<polyline points="'.$points.'" stroke="#0b9c62" stroke-width="2.5" fill="none"/>';
            if (count($values) === 1) {
                $shapes .= sprintf('<circle cx="10" cy="%.2F" r="4" fill="#0b9c62"/>', 73 - $values[0] * 62 / $max);
            }
        } else {
            $step = 288 / max(1, count($values));
            foreach ($values as $index => $value) {
                $bar = $value * 62 / $max;
                $shapes .= sprintf('<rect x="%.2F" y="%.2F" width="%.2F" height="%.2F" rx="3" fill="#0b9c62"/>', 15 + $index * $step, 73 - $bar, max(1, $step - 10), $bar);
            }
        }
        return 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 310 82">'.$shapes.'</svg>');
    }
}
