<?php
/**
 * Mini generador de PDF Nativo en PHP (Landscape Letter 792x612, Multi-página)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 */
class MiniPdfLandscape
{
    public float $ancho = 792.0;
    public float $alto = 612.0;
    private array $paginas = [];
    private int $paginaActual = -1;

    public function __construct()
    {
        $this->nuevaPagina();
    }

    public function nuevaPagina(): void
    {
        $this->paginas[] = '';
        $this->paginaActual = count($this->paginas) - 1;
    }

    public function totalPaginas(): int
    {
        return count($this->paginas);
    }

    private function addCmd(string $cmd): void
    {
        $this->paginas[$this->paginaActual] .= $cmd . "\n";
    }

    private function convY(float $y): float
    {
        return $this->alto - $y;
    }

    private function limpiarTexto(string $txt): string
    {
        $conv = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $txt);
        if ($conv === false) {
            $conv = preg_replace('/[^\x20-\x7E]/', '', $txt);
        }
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $conv);
    }

    public function rectanguloRelleno(float $x, float $y, float $w, float $h, float $r, float $g, float $b): void
    {
        $yPdf = $this->convY($y + $h);
        $this->addCmd(sprintf("q %.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re f Q", $r, $g, $b, $x, $yPdf, $w, $h));
    }

    public function rectanguloBorde(float $x, float $y, float $w, float $h, float $r, float $g, float $b, float $lw = 0.7): void
    {
        $yPdf = $this->convY($y + $h);
        $this->addCmd(sprintf("q %.2f w %.3f %.3f %.3f RG %.2f %.2f %.2f %.2f re S Q", $lw, $r, $g, $b, $x, $yPdf, $w, $h));
    }

    public function linea(float $x1, float $y1, float $x2, float $y2, float $r, float $g, float $b, float $lw = 0.6): void
    {
        $this->addCmd(sprintf("q %.2f w %.3f %.3f %.3f RG %.2f %.2f m %.2f %.2f l S Q", $lw, $r, $g, $b, $x1, $this->convY($y1), $x2, $this->convY($y2)));
    }

    public function texto(float $x, float $y, string $txt, string $font = 'F1', float $size = 8.5, float $r = 0.13, float $g = 0.09, float $b = 0.07): void
    {
        $t = $this->limpiarTexto($txt);
        $this->addCmd(sprintf("BT /%s %.2f Tf %.3f %.3f %.3f rg 1 0 0 1 %.2f %.2f Tm (%s) Tj ET", $font, $size, $r, $g, $b, $x, $this->convY($y), $t));
    }

    public function estimarAncho(string $txt, float $size, string $font = 'F1'): float
    {
        $esBold = ($font === 'F2');
        $len = mb_strlen($txt, 'UTF-8');
        $w = 0.0;
        for ($i = 0; $i < $len; $i++) {
            $ch = mb_substr($txt, $i, 1, 'UTF-8');
            if ($ch === ' ' || $ch === '.' || $ch === ',' || $ch === ':' || $ch === '|' || $ch === 'i' || $ch === 'l' || $ch === 'I' || $ch === '1') {
                $w += $esBold ? 0.30 : 0.28;
            } elseif (preg_match('/[A-ZÁÉÍÓÚÑMW]/u', $ch)) {
                $w += $esBold ? 0.70 : 0.65;
            } else {
                $w += $esBold ? 0.56 : 0.52;
            }
        }
        return $w * $size;
    }

    /**
     * Divide un texto en múltiples líneas para que quepa en $anchoMax sin cortar información.
     * @return string[]
     */
    public function envolverTexto(string $txt, float $anchoMax, float $size = 7.2, string $font = 'F1'): array
    {
        $txt = trim(preg_replace('/\s+/u', ' ', $txt));
        if ($txt === '') {
            return [''];
        }
        if ($this->estimarAncho($txt, $size, $font) <= $anchoMax) {
            return [$txt];
        }

        $palabras = explode(' ', $txt);
        $lineas = [];
        $actual = '';

        foreach ($palabras as $pal) {
            $candidato = ($actual === '') ? $pal : ($actual . ' ' . $pal);
            if ($this->estimarAncho($candidato, $size, $font) <= $anchoMax) {
                $actual = $candidato;
                continue;
            }
            if ($actual !== '') {
                $lineas[] = $actual;
                $actual = '';
            }
            // Si una sola palabra supera el ancho máximo, partirla sin perder caracteres
            if ($this->estimarAncho($pal, $size, $font) > $anchoMax) {
                $trozo = '';
                $lenP = mb_strlen($pal, 'UTF-8');
                for ($i = 0; $i < $lenP; $i++) {
                    $ch = mb_substr($pal, $i, 1, 'UTF-8');
                    if ($trozo !== '' && $this->estimarAncho($trozo . $ch, $size, $font) > $anchoMax) {
                        $lineas[] = $trozo;
                        $trozo = $ch;
                    } else {
                        $trozo .= $ch;
                    }
                }
                $actual = $trozo;
            } else {
                $actual = $pal;
            }
        }
        if ($actual !== '') {
            $lineas[] = $actual;
        }
        return $lineas ?: [''];
    }

    public function textoMultilinea(float $x, float $y, array $lineas, float $interlineado, string $font = 'F1', float $size = 7.2, float $r = 0.13, float $g = 0.09, float $b = 0.07): void
    {
        foreach ($lineas as $idx => $ln) {
            $this->texto($x, $y + ($idx * $interlineado), $ln, $font, $size, $r, $g, $b);
        }
    }

    public function textoDerecha(float $xDerecha, float $y, string $txt, string $font = 'F1', float $size = 8.5, float $r = 0.13, float $g = 0.09, float $b = 0.07): void
    {
        $w = $this->estimarAncho($txt, $size, $font);
        $this->texto(max(10.0, $xDerecha - $w), $y, $txt, $font, $size, $r, $g, $b);
    }

    public function textoCentro(float $xCentro, float $y, string $txt, string $font = 'F1', float $size = 8.5, float $r = 0.13, float $g = 0.09, float $b = 0.07): void
    {
        $w = $this->estimarAncho($txt, $size, $font);
        $this->texto(max(10.0, $xCentro - ($w / 2.0)), $y, $txt, $font, $size, $r, $g, $b);
    }

    public function agregarPiesDePagina(string $textoIzq): void
    {
        $total = count($this->paginas);
        foreach ($this->paginas as $i => $contenido) {
            $this->paginaActual = $i;
            $this->linea(28, 578, 764, 578, 0.85, 0.78, 0.68, 0.6);
            $this->texto(28, 591, $textoIzq, 'F1', 7.5, 0.50, 0.43, 0.36);
            $this->textoDerecha(764, 591, "Pagina " . ($i + 1) . " de {$total}", 'F2', 7.5, 0.50, 0.43, 0.36);
        }
    }

    public function generar(): string
    {
        $objs = [];
        // 1: Catalog, 2: Pages, 3: F1 Helvetica, 4: F2 Helvetica-Bold
        $objs[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objs[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        $kids = [];
        $nextId = 5;
        foreach ($this->paginas as $stream) {
            $contentId = $nextId++;
            $pageId = $nextId++;
            $len = strlen($stream);
            $objs[$contentId] = "<< /Length {$len} >>\nstream\n{$stream}endstream";
            $objs[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 792 612] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentId} 0 R >>";
            $kids[] = "{$pageId} 0 R";
        }

        $objs[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objs[2] = "<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count " . count($kids) . " >>";
        ksort($objs);

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefPos = strlen($pdf);
        $count = count($objs) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";
        return $pdf;
    }
}
