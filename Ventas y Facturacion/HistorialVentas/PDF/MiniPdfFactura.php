<?php
/**
 * ============================================================================
 * Generador de PDF ligero y nativo en PHP puro (Sin dependencias externas)
 * Soporta tamaño Carta (612x792) y Ticket Térmico 80mm (226.77 x alto dinámico)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/HistorialVentas/PDF/MiniPdfFactura.php
 * ============================================================================
 */
class MiniPdfFactura
{
    private string $buffer = '';
    private int $n = 0;
    private array $offsets = [];

    private float $ancho = 612;
    private float $alto = 792;
    private string $streamPagina = '';

    public function __construct(float $ancho = 612, float $alto = 792)
    {
        $this->ancho = $ancho;
        $this->alto = $alto;
        $this->buffer = "%PDF-1.4\n";
    }

    public function getAncho(): float
    {
        return $this->ancho;
    }

    private function agregarObjeto(): int
    {
        $this->n++;
        $this->offsets[$this->n] = strlen($this->buffer);
        $this->buffer .= "{$this->n} 0 obj\n";
        return $this->n;
    }

    private function escribirStream(string $s): void
    {
        $this->streamPagina .= $s . "\n";
    }

    public function rectanguloRelleno(float $x, float $y, float $w, float $h, float $r, float $g, float $b): void
    {
        $yPdf = $this->alto - $y - $h;
        $this->escribirStream(sprintf("%.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re f", $r, $g, $b, $x, $yPdf, $w, $h));
    }

    public function rectanguloBorde(float $x, float $y, float $w, float $h, float $r, float $g, float $b, float $anchoLinea = 1.0): void
    {
        $yPdf = $this->alto - $y - $h;
        $this->escribirStream(sprintf("%.2f w [] 0 d %.3f %.3f %.3f RG %.2f %.2f %.2f %.2f re S", $anchoLinea, $r, $g, $b, $x, $yPdf, $w, $h));
    }

    public function rectanguloPunteado(float $x, float $y, float $w, float $h, float $r = 0.2, float $g = 0.2, float $b = 0.2, float $anchoLinea = 0.9): void
    {
        $yPdf = $this->alto - $y - $h;
        $this->escribirStream(sprintf("%.2f w [3 2] 0 d %.3f %.3f %.3f RG %.2f %.2f %.2f %.2f re S [] 0 d", $anchoLinea, $r, $g, $b, $x, $yPdf, $w, $h));
    }

    public function linea(float $x1, float $y1, float $x2, float $y2, float $r, float $g, float $b, float $anchoLinea = 1.0): void
    {
        $y1Pdf = $this->alto - $y1;
        $y2Pdf = $this->alto - $y2;
        $this->escribirStream(sprintf("%.2f w [] 0 d %.3f %.3f %.3f RG %.2f %.2f m %.2f %.2f l S", $anchoLinea, $r, $g, $b, $x1, $y1Pdf, $x2, $y2Pdf));
    }

    public function lineaPunteada(float $x1, float $y1, float $x2, float $y2, float $r = 0.35, float $g = 0.35, float $b = 0.35, float $anchoLinea = 0.7): void
    {
        $y1Pdf = $this->alto - $y1;
        $y2Pdf = $this->alto - $y2;
        $this->escribirStream(sprintf("%.2f w [2 2] 0 d %.3f %.3f %.3f RG %.2f %.2f m %.2f %.2f l S [] 0 d", $anchoLinea, $r, $g, $b, $x1, $y1Pdf, $x2, $y2Pdf));
    }

    private function escaparTexto(string $texto): string
    {
        $texto = str_replace(
            ['•', '·', '—', '–', '“', '”', '‘', '’', '→'],
            [' - ', ' - ', '-', '-', '"', '"', "'", "'", '->'],
            $texto
        );

        $win = @iconv('UTF-8', 'windows-1252//TRANSLIT', $texto);
        if ($win === false || $win === '') {
            $win = mb_convert_encoding($texto, 'ISO-8859-1', 'UTF-8');
        }

        return strtr($win, [
            '\\' => '\\\\',
            '(' => '\\(',
            ')' => '\\)'
        ]);
    }

    public function texto(float $x, float $y, string $texto, string $fuente = 'F1', float $tam = 10, float $r = 0, float $g = 0, float $b = 0): void
    {
        $yPdf = $this->alto - $y;
        $txtEsc = $this->escaparTexto($texto);
        $this->escribirStream(sprintf(
            "BT /%s %.2f Tf %.3f %.3f %.3f rg 1 0 0 1 %.2f %.2f Tm (%s) Tj ET",
            $fuente,
            $tam,
            $r,
            $g,
            $b,
            $x,
            $yPdf,
            $txtEsc
        ));
    }

    private function estimarAncho(string $texto, string $fuente, float $tam, ?float $factor = null): float
    {
        $len = strlen(mb_convert_encoding($texto, 'ISO-8859-1', 'UTF-8'));
        if ($factor === null) {
            if ($fuente === 'F3' || $fuente === 'F4') {
                $factor = 0.60; // Courier monoespaciado exacto
            } else {
                $factor = ($fuente === 'F2') ? 0.62 : 0.54;
            }
        }
        return $len * $tam * $factor;
    }

    public function textoDerecha(float $xFin, float $y, string $texto, string $fuente = 'F1', float $tam = 10, float $r = 0, float $g = 0, float $b = 0, ?float $factor = null): void
    {
        $x = $xFin - $this->estimarAncho($texto, $fuente, $tam, $factor);
        if ($x < 0) $x = 0;
        $this->texto($x, $y, $texto, $fuente, $tam, $r, $g, $b);
    }

    public function textoCentrado(float $y, string $texto, string $fuente = 'F3', float $tam = 9, float $r = 0, float $g = 0, float $b = 0, ?float $factor = null): void
    {
        $w = $this->estimarAncho($texto, $fuente, $tam, $factor);
        $x = ($this->ancho - $w) / 2.0;
        if ($x < 4) $x = 4;
        $this->texto($x, $y, $texto, $fuente, $tam, $r, $g, $b);
    }

    public function compilar(): string
    {
        $idFontRegular = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>\nendobj\n";

        $idFontBold = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>\nendobj\n";

        $idFontMono = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>\nendobj\n";

        $idFontMonoBold = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>\nendobj\n";

        $idContenido = $this->agregarObjeto();
        $lenStream = strlen($this->streamPagina);
        $this->buffer .= "<< /Length {$lenStream} >>\nstream\n" . $this->streamPagina . "endstream\nendobj\n";

        $idPagina = $this->agregarObjeto();
        $idPaginasNum = $idPagina + 1;
        $this->buffer .= "<< /Type /Page /Parent {$idPaginasNum} 0 R /MediaBox [0 0 {$this->ancho} {$this->alto}] ";
        $this->buffer .= "/Resources << /Font << /F1 {$idFontRegular} 0 R /F2 {$idFontBold} 0 R /F3 {$idFontMono} 0 R /F4 {$idFontMonoBold} 0 R >> >> ";
        $this->buffer .= "/Contents {$idContenido} 0 R >>\nendobj\n";

        $idPaginas = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Pages /Kids [{$idPagina} 0 R] /Count 1 >>\nendobj\n";

        $idCatalogo = $this->agregarObjeto();
        $this->buffer .= "<< /Type /Catalog /Pages {$idPaginas} 0 R >>\nendobj\n";

        $startXref = strlen($this->buffer);
        $totalObjs = $this->n + 1;
        $this->buffer .= "xref\n0 {$totalObjs}\n";
        $this->buffer .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $this->n; $i++) {
            $this->buffer .= sprintf("%010d 00000 n \n", $this->offsets[$i]);
        }

        $this->buffer .= "trailer\n<< /Size {$totalObjs} /Root {$idCatalogo} 0 R >>\n";
        $this->buffer .= "startxref\n{$startXref}\n%%EOF";

        return $this->buffer;
    }
}
