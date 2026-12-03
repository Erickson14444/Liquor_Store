<?php
/**
 * ============================================================================
 * Generador PDF Genérico — Reportes Operativos y Gerenciales
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/ReportesOperativos/PDF/exportar_pdf.php
 * ============================================================================
 * Renderiza cualquier reporte del catálogo usando un solo flujo dinámico
 * (membrete, título, período, columnas y filas) respetando RBAC Capa 2.
 */

define('MODO_LIBRERIA_REPORTES_OP', true);
require_once __DIR__ . '/../generar_reporte.php';
require_once __DIR__ . '/../../FiscalDgii/PDF/MiniPdfLandscape.php';

$params = array_merge($_GET, $_POST);
$reporte = (string) ($params['reporte'] ?? '');
$res = ejecutarReporteOperativo($pdo, $reporte, $params);

if (($res['http_code'] ?? 500) !== 200 || empty($res['payload']['ok'])) {
    http_response_code($res['http_code'] ?? 403);
    header('Content-Type: text/plain; charset=utf-8');
    echo $res['payload']['mensaje'] ?? 'No autorizado o error al generar el PDF.';
    exit;
}

$data = $res['payload'];
$titulo = (string) ($data['titulo'] ?? 'Reporte Operativo');
$periodo = (string) ($data['periodo'] ?? '');
$columnas = is_array($data['columnas'] ?? null) ? $data['columnas'] : [];
$filas = is_array($data['filas'] ?? null) ? $data['filas'] : [];

$pdf = new MiniPdfLandscape();
$margenX = 28.0;
$anchoUtil = 736.0; // 792 - 56

// Calcular anchos de columna dinámicamente según longitud de encabezados y muestra de datos
$pesos = [];
foreach ($columnas as $idx => $colName) {
    $maxLen = max(6, mb_strlen((string) $colName, 'UTF-8'));
    $muestra = array_slice($filas, 0, 40);
    foreach ($muestra as $fila) {
        $celda = (string) ($fila[$idx] ?? '');
        $maxLen = max($maxLen, min(36, mb_strlen($celda, 'UTF-8')));
    }
    $pesos[$idx] = $maxLen;
}
$sumaPesos = max(1, array_sum($pesos));
$anchosCols = [];
foreach ($pesos as $idx => $p) {
    $anchosCols[$idx] = ($p / $sumaPesos) * $anchoUtil;
}

$dibujarEncabezado = function (MiniPdfLandscape $pdf, bool $esPrimera) use ($titulo, $periodo, $margenX, $anchoUtil): float {
    // Membrete corporativo House & Ice (sin tarjetas KPI / dashboard en PDF)
    $pdf->rectanguloRelleno($margenX, 22, $anchoUtil, 48, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno($margenX, 70, $anchoUtil, 3, 0.65, 0.43, 0.18);

    $pdf->texto(40, 42, 'HOUSE & ICE', 'F2', 16, 1, 1, 1);
    $pdf->texto(40, 57, 'REPORTES OPERATIVOS Y GERENCIALES  |  Periodo: ' . $periodo, 'F1', 7.6, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(748, 41, mb_strtoupper($titulo, 'UTF-8'), 'F2', 9.2, 0.96, 0.85, 0.64);
    $pdf->textoDerecha(748, 57, 'Generado: ' . date('d/m/Y H:i'), 'F1', 7.4, 1, 1, 1);

    return 84.0;
};

$dibujarCabeceraTabla = function (MiniPdfLandscape $pdf, float $y) use ($columnas, $anchosCols, $margenX, $anchoUtil): float {
    $pdf->rectanguloRelleno($margenX, $y, $anchoUtil, 20, 0.93, 0.88, 0.80);
    $pdf->rectanguloBorde($margenX, $y, $anchoUtil, 20, 0.80, 0.72, 0.62, 0.8);

    $x = $margenX;
    foreach ($columnas as $idx => $col) {
        $w = $anchosCols[$idx];
        $textoCol = mb_strtoupper((string) $col, 'UTF-8');
        $lineasCol = $pdf->envolverTexto($textoCol, max(20.0, $w - 8.0), 6.8, 'F2');
        $pdf->texto($x + 4, $y + 13, $lineasCol[0] ?? '', 'F2', 6.8, 0.25, 0.18, 0.12);
        $x += $w;
    }

    return $y + 20.0;
};

$y = $dibujarEncabezado($pdf, true);
$y = $dibujarCabeceraTabla($pdf, $y);

if (count($filas) === 0) {
    $pdf->rectanguloRelleno($margenX, $y, $anchoUtil, 26, 0.99, 0.98, 0.96);
    $pdf->rectanguloBorde($margenX, $y, $anchoUtil, 26, 0.88, 0.83, 0.76, 0.5);
    $pdf->textoCentro($margenX + ($anchoUtil / 2.0), $y + 16, 'No se encontraron registros para los filtros seleccionados.', 'F1', 8.2, 0.48, 0.42, 0.36);
} else {
    $limiteY = 562.0;
    $interlineado = 8.6;

    foreach ($filas as $rowIdx => $fila) {
        $celdasEnvueltas = [];
        $maxLineas = 1;
        foreach ($columnas as $colIdx => $_) {
            $val = (string) ($fila[$colIdx] ?? '');
            $wCol = max(24.0, $anchosCols[$colIdx] - 8.0);
            $ln = $pdf->envolverTexto($val, $wCol, 7.0, 'F1');
            $celdasEnvueltas[$colIdx] = $ln;
            $maxLineas = max($maxLineas, count($ln));
        }

        $altoFila = max(16.0, ($maxLineas * $interlineado) + 7.0);

        if (($y + $altoFila) > $limiteY) {
            $pdf->nuevaPagina();
            $y = $dibujarEncabezado($pdf, false);
            $y = $dibujarCabeceraTabla($pdf, $y);
        }

        if ($rowIdx % 2 === 1) {
            $pdf->rectanguloRelleno($margenX, $y, $anchoUtil, $altoFila, 0.985, 0.975, 0.955);
        }
        $pdf->linea($margenX, $y + $altoFila, $margenX + $anchoUtil, $y + $altoFila, 0.90, 0.85, 0.78, 0.45);

        $x = $margenX;
        foreach ($columnas as $colIdx => $_) {
            $pdf->textoMultilinea($x + 4, $y + 10.5, $celdasEnvueltas[$colIdx], $interlineado, 'F1', 7.0, 0.16, 0.12, 0.09);
            $x += $anchosCols[$colIdx];
        }

        $y += $altoFila;
    }
}

$usuarioNom = $_SESSION['usuario']['nombre_completo'] ?? ($_SESSION['usuario']['username'] ?? 'Sistema');
$pdf->agregarPiesDePagina("House & Ice ERP • {$titulo} • Emitido por: {$usuarioNom} • Total registros: " . count($filas));

$binario = $pdf->generar();
$nombreArchivo = preg_replace('/[^a-zA-Z0-9_-]/', '_', $reporte) . '_' . date('Ymd') . '.pdf';

header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
header('Content-Length: ' . strlen($binario));
echo $binario;
exit;
