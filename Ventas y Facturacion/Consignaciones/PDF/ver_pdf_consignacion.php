<?php
/**
 * ============================================================================
 * Visor / Descarga Directa de PDF Formato Carta de Consignación
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/PDF/ver_pdf_consignacion.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/generador_pdf_consignacion.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo "Acceso denegado. Inicie sesión en el sistema.";
    exit;
}

$consignacionId = (int) ($_GET['id'] ?? $_GET['consignacion_id'] ?? 0);
if ($consignacionId <= 0) {
    http_response_code(400);
    echo "ID de consignación no especificado o inválido.";
    exit;
}

try {
    $datos = cargarDatosConsignacionPdf($pdo, $consignacionId);
    if (!$datos) {
        http_response_code(404);
        echo "La consignación no fue encontrada.";
        exit;
    }

    $pdfBinario = generarPdfConsignacion($datos);
    $num = (string) ($datos['cabecera']['numero_consignacion'] ?? ('CSG_' . $consignacionId));
    $nombreArchivo = "Consignacion_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $num) . ".pdf";
    $disposition = !empty($_GET['descargar']) ? 'attachment' : 'inline';

    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBinario));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfBinario;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error al generar el PDF de la consignación: " . $e->getMessage();
    exit;
}
