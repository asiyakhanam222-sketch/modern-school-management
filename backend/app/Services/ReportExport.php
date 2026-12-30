<?php

namespace App\Services;

use Dompdf\Dompdf;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

class ReportExport
{
    public function download(string $name, string $format, array $data, array $range)
    {
        $source = $name === 'finance-collections' ? $data['receipts'] : $data['rows'];
        $rows = collect($source)->map(fn ($row) => array_filter((array) $row, fn ($key) => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY))->values()->all();
        abort_if(! $rows, 422, 'No records in this report.');
        $title = ucwords(str_replace('-', ' ', $name));
        $school = $data['school'] ?? null;
        $subtitle = implode(' · ', array_filter([$school?->name, $school?->currency, ! empty($range['from']) ? 'From '.$range['from'] : null, ! empty($range['to']) ? 'Through '.$range['to'] : null, today()->toDateString()]));
        $totals = $data['totals'] ?? [];
        $columns = array_keys($rows[0]);
        if ($format === 'pdf') {
            $pdf = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
            $wideAttendance = in_array($name, ['student-monthly', 'staff-monthly', 'period-monthly'], true);
            $pdf->setPaper($wideAttendance ? 'A3' : 'A4', count($columns) > 6 ? 'landscape' : 'portrait');
            $brandingType = in_array($name, ['online-result-report', 'online-exams-report', 'online-attempt-report', 'online-rank-report'], true) ? 'online_exam' : 'general_purpose';
            $branding = app(PrintBranding::class)->template($brandingType);
            $pdf->loadHtml(view('exports.report', compact('title', 'subtitle', 'totals', 'columns', 'rows', 'branding'))->render(), 'UTF-8');
            $pdf->render();
            $bytes = $pdf->output();
            $mime = 'application/pdf';
        } else {
            $file = tempnam(sys_get_temp_dir(), 'school-');
            try {
                $options = new Options;
                $options->DEFAULT_COLUMN_WIDTH = 22;
                $writer = new Writer($options);
                $writer->openToFile($file);
                $heading = (new Style)->setFontBold()->setFontColor('FFFFFF')->setBackgroundColor('183760');
                $add = function (array $values, ?Style $style = null) use ($writer) {
                    $cells = [];
                    foreach ($values as $label => $value) {
                        $money = in_array($label, ['Principal', 'Fine', 'Received', 'Discount', 'Charge', 'Paid', 'Balance', 'Amount', 'Net salary'], true);
                        $cells[] = is_int($value) || is_float($value) || ($money && is_numeric($value)) ? Cell::fromValue((float) $value, $style) : new StringCell((string) $value, $style);
                    }
                    $writer->addRow(new Row($cells));
                };
                $add([$title], $heading);
                $add([$subtitle]);
                $add($columns, $heading);
                foreach ($rows as $row) {
                    $add($row);
                }
                $add([]);
                foreach ($totals as $label => $value) {
                    $add([$label, is_numeric($value) ? (float) $value : $value]);
                }
                $writer->close();
                $bytes = file_get_contents($file);
            } finally {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }

        return response($bytes, 200, ['Content-Type' => $mime, 'Content-Disposition' => 'attachment; filename="'.$name.'.'.$format.'"']);
    }
}
