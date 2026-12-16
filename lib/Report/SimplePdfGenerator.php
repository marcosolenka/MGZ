<?php

namespace Lib\Report;

/**
 * Gerador leve de relatórios em PDF 1.4 (multi-página, suporte a acentuação PT-BR via WinAnsiEncoding).
 */
class SimplePdfGenerator
{
    private float $pageWidth = 595.28;  // A4 portrait (pt)
    private float $pageHeight = 841.89;
    private float $marginX = 36.0;
    private float $marginTop = 40.0;
    private float $marginBottom = 42.0;

    /** @var array<int, string> */
    private array $pages = [];
    private string $currentStream = '';
    private float $cursorY = 0.0;

    private string $reportTitle;
    private string $subtitle;

    public function __construct(string $reportTitle, string $subtitle = '')
    {
        $this->reportTitle = $reportTitle;
        $this->subtitle = $subtitle;
        $this->startNewPage(true);
    }

    private function encode(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $converted);
    }

    private function truncate(string $text, int $maxChars): string
    {
        if (mb_strlen($text, 'UTF-8') <= $maxChars) {
            return $text;
        }
        return mb_substr($text, 0, max(1, $maxChars - 3), 'UTF-8') . '...';
    }

    private function startNewPage(bool $isFirst = false): void
    {
        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
        }
        $this->currentStream = '';
        $this->cursorY = $this->pageHeight - $this->marginTop;

        // Cabeçalho da página
        $bannerHeight = $isFirst ? 54.0 : 32.0;
        $bannerBottom = $this->pageHeight - $this->marginTop - $bannerHeight + 16.0;

        $this->currentStream .= "0.06 0.09 0.16 rg\n";
        $this->currentStream .= sprintf(
            "%.2F %.2F %.2F %.2F re f\n",
            $this->marginX,
            $bannerBottom,
            $this->pageWidth - 2 * $this->marginX,
            $bannerHeight
        );

        $this->currentStream .= "1 1 1 rg\n";
        $this->drawText($this->marginX + 12, $bannerBottom + $bannerHeight - 20, $this->reportTitle, 'F2', $isFirst ? 13 : 10);

        if ($isFirst && $this->subtitle !== '') {
            $this->currentStream .= "0.80 0.84 0.90 rg\n";
            $this->drawText($this->marginX + 12, $bannerBottom + 12, $this->truncate($this->subtitle, 96), 'F1', 8.5);
        }

        $this->currentStream .= "0.06 0.09 0.16 rg\n";
        $this->cursorY = $bannerBottom - 18.0;
    }

    private function ensureSpace(float $neededHeight): void
    {
        if ($this->cursorY - $neededHeight < $this->marginBottom) {
            $this->startNewPage(false);
        }
    }

    private function drawText(float $x, float $y, string $text, string $font = 'F1', float $size = 9.0): void
    {
        $this->currentStream .= sprintf(
            "BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n",
            $font,
            $size,
            $x,
            $y,
            $this->encode($text)
        );
    }

    public function addSectionTitle(string $title): void
    {
        $this->ensureSpace(34.0);
        $this->cursorY -= 6.0;
        $this->currentStream .= "0.88 0.11 0.28 rg\n";
        $this->drawText($this->marginX, $this->cursorY, $title, 'F2', 11.0);
        $this->currentStream .= "0.89 0.91 0.94 RG 0.8 w\n";
        $this->currentStream .= sprintf(
            "%.2F %.2F m %.2F %.2F l S\n",
            $this->marginX,
            $this->cursorY - 4.0,
            $this->pageWidth - $this->marginX,
            $this->cursorY - 4.0
        );
        $this->currentStream .= "0.06 0.09 0.16 rg\n";
        $this->cursorY -= 18.0;
    }

    /**
     * @param array<string, string> $pairs
     */
    public function addSummaryBoxes(array $pairs): void
    {
        if ($pairs === []) {
            return;
        }
        $this->ensureSpace(46.0);
        $usable = $this->pageWidth - 2 * $this->marginX;
        $count = count($pairs);
        $gap = 8.0;
        $boxW = ($usable - $gap * ($count - 1)) / $count;
        $boxH = 38.0;
        $yBottom = $this->cursorY - $boxH;

        $i = 0;
        foreach ($pairs as $label => $value) {
            $x = $this->marginX + $i * ($boxW + $gap);
            $this->currentStream .= "0.96 0.97 0.99 rg\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $x, $yBottom, $boxW, $boxH);
            $this->currentStream .= "0.85 0.88 0.92 RG 0.6 w\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re S\n", $x, $yBottom, $boxW, $boxH);

            $this->currentStream .= "0.39 0.45 0.54 rg\n";
            $this->drawText($x + 8, $yBottom + 24, $this->truncate($label, 26), 'F1', 7.5);
            $this->currentStream .= "0.06 0.09 0.16 rg\n";
            $this->drawText($x + 8, $yBottom + 9, $this->truncate($value, 22), 'F2', 10.5);
            $i++;
        }

        $this->cursorY = $yBottom - 16.0;
    }

    /**
     * @param array<int, array{label: string, width: float}> $columns
     * @param array<int, array<int, string>> $rows
     */
    public function addTable(array $columns, array $rows): void
    {
        $rowHeight = 18.0;
        $usableWidth = $this->pageWidth - 2 * $this->marginX;

        $drawHeader = function () use ($columns, $rowHeight, $usableWidth): void {
            $this->ensureSpace($rowHeight + 8.0);
            $yBottom = $this->cursorY - $rowHeight;
            $this->currentStream .= "0.93 0.95 0.98 rg\n";
            $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $this->marginX, $yBottom, $usableWidth, $rowHeight);
            $this->currentStream .= "0.18 0.24 0.34 rg\n";

            $x = $this->marginX;
            foreach ($columns as $col) {
                $colW = $usableWidth * $col['width'];
                $maxChars = max(6, (int) floor(($colW - 8) / 4.6));
                $this->drawText($x + 4, $yBottom + 5.5, $this->truncate($col['label'], $maxChars), 'F2', 8.0);
                $x += $colW;
            }
            $this->cursorY = $yBottom;
        };

        $drawHeader();

        if ($rows === []) {
            $this->ensureSpace($rowHeight);
            $yBottom = $this->cursorY - $rowHeight;
            $this->currentStream .= "0.45 0.50 0.58 rg\n";
            $this->drawText($this->marginX + 4, $yBottom + 5.5, 'Nenhum registro encontrado para os filtros aplicados.', 'F1', 8.5);
            $this->cursorY = $yBottom - 10.0;
            return;
        }

        foreach ($rows as $idx => $row) {
            if ($this->cursorY - $rowHeight < $this->marginBottom) {
                $this->startNewPage(false);
                $drawHeader();
            }

            $yBottom = $this->cursorY - $rowHeight;
            if ($idx % 2 === 1) {
                $this->currentStream .= "0.98 0.99 1.00 rg\n";
                $this->currentStream .= sprintf("%.2F %.2F %.2F %.2F re f\n", $this->marginX, $yBottom, $usableWidth, $rowHeight);
            }

            $this->currentStream .= "0.90 0.92 0.95 RG 0.4 w\n";
            $this->currentStream .= sprintf("%.2F %.2F m %.2F %.2F l S\n", $this->marginX, $yBottom, $this->marginX + $usableWidth, $yBottom);
            $this->currentStream .= "0.10 0.14 0.22 rg\n";

            $x = $this->marginX;
            foreach ($columns as $cIdx => $col) {
                $colW = $usableWidth * $col['width'];
                $maxChars = max(6, (int) floor(($colW - 8) / 4.4));
                $cellVal = (string) ($row[$cIdx] ?? '');
                $this->drawText($x + 4, $yBottom + 5.5, $this->truncate($cellVal, $maxChars), 'F1', 8.0);
                $x += $colW;
            }
            $this->cursorY = $yBottom;
        }

        $this->cursorY -= 12.0;
    }

    public function output(): string
    {
        if ($this->currentStream !== '') {
            $this->pages[] = $this->currentStream;
            $this->currentStream = '';
        }

        $totalPages = count($this->pages);
        $generatedLabel = 'Gerado em ' . date('d/m/Y H:i');

        // Adiciona rodapé com numeração de páginas
        foreach ($this->pages as $idx => &$stream) {
            $pageNum = $idx + 1;
            $stream .= "0.50 0.55 0.62 rg\n";
            $stream .= sprintf(
                "BT /F1 7.5 Tf %.2F 22.00 Td (%s) Tj ET\n",
                $this->marginX,
                $this->encode($generatedLabel)
            );
            $stream .= sprintf(
                "BT /F1 7.5 Tf %.2F 22.00 Td (%s) Tj ET\n",
                $this->pageWidth - $this->marginX - 60,
                $this->encode("Página {$pageNum} de {$totalPages}")
            );
        }
        unset($stream);

        // Montagem dos objetos PDF 1.4
        // 1: Catalog, 2: Pages, 3: Helvetica, 4: Helvetica-Bold, depois pares (Page, Content)
        $objects = [];
        $pageObjectIds = [];
        $nextId = 5;

        foreach ($this->pages as $stream) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $pageObjectIds[] = $pageId;

            $objects[$pageId] = sprintf(
                "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>",
                $this->pageWidth,
                $this->pageHeight,
                $contentId
            );
            $objects[$contentId] = sprintf(
                "<< /Length %d >>\nstream\n%s\nendstream",
                strlen($stream),
                $stream
            );
        }

        $kidsStr = implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageObjectIds));
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', $kidsStr, count($pageObjectIds));
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $totalObjs = count($objects) + 1;
        $pdf .= "xref\n0 {$totalObjs}\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i < $totalObjs; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size {$totalObjs} /Root 1 0 R >>\n";
        $pdf .= "startxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }
}
