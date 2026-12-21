<?php

namespace App\Services;

use DateTimeInterface;
use Illuminate\Support\Collection;

class StockReportPdf
{
    public function render(Collection $rows, Collection $standDetails, DateTimeInterface $generatedAt, bool $showInvestment): string
    {
        $pages = [];
        $totals = [];
        foreach (['warehouse_full', 'warehouse_damaged', 'warehouse_empty', 'stands_full', 'stands_empty', 'supplier_empty', 'in_transit', 'company_total', 'investment_cents'] as $key) {
            $totals[$key] = $rows->sum($key);
        }

        $commands = $this->header('RELATÓRIO GERAL DE ESTOQUE', 'Resumo por tipo de botija', $generatedAt, $totals, true, $showInvestment);
        $y = 394;
        if ($rows->isEmpty()) $this->text($commands, 'Não existem produtos registados.', 38, $y, 11);
        foreach ($rows as $row) {
            if ($y < 115) {
                $pages[] = $commands;
                $commands = $this->header('RELATÓRIO GERAL DE ESTOQUE', 'Resumo por tipo de botija · continuação', $generatedAt, $totals, true, $showInvestment);
                $y = 394;
            }
            $this->productRow($commands, $row, $y, $showInvestment);
            $y -= 21;
        }
        if ($y < 115) {
            $pages[] = $commands;
            $commands = $this->header('RELATÓRIO GERAL DE ESTOQUE', 'Totais por tipo de botija', $generatedAt, $totals, true, $showInvestment);
            $y = 394;
        }
        $this->productRow($commands, ['product' => 'TOTAL', ...$totals], $y, $showInvestment, true);
        $this->text($commands, 'Gás nas bancas inclui as avariadas. O total da empresa inclui as botijas no fornecedor e em trânsito.', 38, 73, 8, false, 105);
        $pages[] = $commands;

        if ($standDetails->isNotEmpty()) {
            $commands = $this->header('ESTOQUE POR BANCA', 'Detalhe por local e produto', $generatedAt, $totals, false, $showInvestment);
            $y = 394;
            foreach ($standDetails as $row) {
                if ($y < 95) {
                    $pages[] = $commands;
                    $commands = $this->header('ESTOQUE POR BANCA', 'Detalhe por local e produto · continuação', $generatedAt, $totals, false, $showInvestment);
                    $y = 394;
                }
                $this->standRow($commands, $row, $y);
                $y -= 21;
            }
            $this->text($commands, 'Dívidas não entram no total físico. Gás na banca inclui as botijas avariadas indicadas à parte.', 38, 73, 8, false, 110);
            $pages[] = $commands;
        }

        foreach ($pages as $index => &$page) {
            $this->text($page, 'Gerado em '.$generatedAt->format('d/m/Y H:i'), 38, 24, 8, false, 40);
            $this->text($page, 'Página '.($index + 1).' de '.count($pages), 744, 24, 8, false, 18);
        }
        unset($page);

        return $this->build(array_map(fn (array $page) => implode("\n", $page)."\n", $pages));
    }

    private function header(string $title, string $subtitle, DateTimeInterface $date, array $totals, bool $products, bool $showInvestment): array
    {
        $commands = [
            '0.06 0.17 0.27 rg 0 508 842 87 re f',
            '0.04 0.56 0.65 rg 38 503 766 3 re f',
            '0.93 0.97 0.96 rg 38 446 766 43 re f',
            '0.91 0.94 0.94 rg 38 413 766 26 re f',
        ];
        $this->text($commands, $title, 38, 555, 21, true, 65, [1, 1, 1]);
        $this->text($commands, $subtitle, 38, 532, 10, false, 75, [0.8, 0.91, 0.94]);
        $this->text($commands, 'Em '.$date->format('d/m/Y H:i'), 674, 552, 9, false, 23, [0.8, 0.91, 0.94]);
        $this->text($commands, 'ARMAZÉM: '.number_format($totals['warehouse_full'] + $totals['warehouse_damaged'] + $totals['warehouse_empty'], 0, ',', '.'), 50, 464, 12, true);
        $this->text($commands, 'BANCAS: '.number_format($totals['stands_full'] + $totals['stands_empty'], 0, ',', '.'), 265, 464, 12, true);
        $this->text($commands, 'FORNECEDOR: '.number_format($totals['supplier_empty'], 0, ',', '.'), 456, 464, 12, true);
        $this->text($commands, 'EMPRESA: '.number_format($totals['company_total'], 0, ',', '.'), 655, 464, 12, true);

        if ($products) {
            foreach ([['PRODUTO', 38], ['GÁS ARM.', 217], ['AVAR.', 278], ['VAZ. ARM.', 336], ['GÁS BANC.', 395], ['VAZ. BANC.', 455], ['FORNEC.', 517], ['TRÂNS.', 577], ['TOTAL', 640]] as [$label, $x]) {
                $this->text($commands, $label, $x, 422, 8, true);
            }
            if ($showInvestment) $this->text($commands, 'INVEST.', 703, 422, 8, true);
        } else {
            foreach ([['LOCAL DE VENDA', 38], ['PRODUTO', 260], ['COM GÁS', 499], ['AVARIADAS', 573], ['VAZIAS', 650], ['DÍVIDA', 727]] as [$label, $x]) {
                $this->text($commands, $label, $x, 422, 8, true);
            }
        }

        return $commands;
    }

    private function productRow(array &$commands, array $row, int $y, bool $showInvestment, bool $total = false): void
    {
        if ($total) $commands[] = '0.90 0.96 0.93 rg 38 '.($y - 7).' 766 21 re f';
        $color = $total ? [0.04, 0.45, 0.35] : [0.09, 0.19, 0.28];
        $this->text($commands, $row['product'], 38, $y, 8, true, 30, $color);
        foreach ([['warehouse_full', 217], ['warehouse_damaged', 278], ['warehouse_empty', 336], ['stands_full', 395], ['stands_empty', 455], ['supplier_empty', 517], ['in_transit', 577], ['company_total', 640]] as [$key, $x]) {
            $this->text($commands, number_format((int) $row[$key], 0, ',', '.'), $x, $y, 8, $total, 10, $color);
        }
        if ($showInvestment) $this->text($commands, number_format($row['investment_cents'] / 100, 2, ',', '.').' MT', 703, $y, 8, $total, 17, $color);
        if (! $total) $commands[] = '0.88 0.92 0.91 RG 0.5 w 38 '.($y - 7).' m 804 '.($y - 7).' l S';
    }

    private function standRow(array &$commands, array $row, int $y): void
    {
        $this->text($commands, $row['location'], 38, $y, 8, true, 32);
        $this->text($commands, $row['product'], 260, $y, 8, false, 32);
        foreach ([['full', 499], ['damaged', 573], ['empty', 650], ['debt', 727]] as [$key, $x]) {
            $this->text($commands, number_format($row[$key], 0, ',', '.'), $x, $y, 8, false, 10);
        }
        $commands[] = '0.88 0.92 0.91 RG 0.5 w 38 '.($y - 7).' m 804 '.($y - 7).' l S';
    }

    private function text(array &$commands, string $value, int $x, int $y, int $size, bool $bold = false, int $maxWidth = 43, array $color = [0.09, 0.19, 0.28]): void
    {
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT', mb_strimwidth($value, 0, $maxWidth, '...'));
        $escaped = str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\)', ' ', ' '], $encoded ?: '');
        $commands[] = sprintf('%.2F %.2F %.2F rg BT /%s %d Tf %d %d Td (%s) Tj ET', $color[0], $color[1], $color[2], $bold ? 'F2' : 'F1', $size, $x, $y, $escaped);
    }

    private function build(array $pages): string
    {
        $pageIds = [];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        foreach ($pages as $stream) {
            $pageId = count($objects) + 1;
            $contentId = $pageId + 1;
            $pageIds[] = $pageId;
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents '.$contentId.' 0 R >>';
            $objects[$contentId] = '<< /Length '.strlen($stream).' >>' . "\nstream\n" . $stream . 'endstream';
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', array_map(fn ($id) => $id.' 0 R', $pageIds)).'] /Count '.count($pages).' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $number => $object) {
            $offsets[$number] = strlen($pdf);
            $pdf .= $number." 0 obj\n".$object."\nendobj\n";
        }
        $start = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf('%010d 00000 n '."\n", $offset);
        }

        return $pdf.'trailer'."\n".'<< /Size '.(count($objects) + 1).' /Root 1 0 R >>'."\n".'startxref'."\n".$start."\n%%EOF\n";
    }
}
