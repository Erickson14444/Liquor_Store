<?php
/**
 * ============================================================================
 * Visor / Descarga Directa de PDF de Movimiento Bancario
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Tesoreria/MovimientosBancarios/PDF/ver_pdf_movimiento.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/generador_pdf_movimiento.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo "Acceso denegado. Inicie sesión en el sistema.";
    exit;
}

$movId = (int) ($_GET['id'] ?? $_GET['movimiento_id'] ?? 0);
if ($movId <= 0) {
    http_response_code(400);
    echo "ID de movimiento bancario no especificado o inválido.";
    exit;
}

try {
    $stCab = $pdo->prepare("
        SELECT mb.id, mb.tipo_movimiento, mb.monto, mb.referencia, mb.concepto,
               TO_CHAR(mb.fecha_movimiento, 'DD/MM/YYYY') AS fecha_fmt,
               cb.nombre_banco, cb.numero_cuenta, cb.tipo_cuenta,
               COALESCE(m.codigo_iso, 'DOP') AS codigo_iso,
               COALESCE(m.simbolo, 'RD$')    AS simbolo,
               COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), u.username, 'Usuario') AS usuario_nombre
        FROM tesoreria.movimientos_bancarios mb
        JOIN tesoreria.cuentas_bancarias cb ON cb.id = mb.cuenta_bancaria_id
        LEFT JOIN tesoreria.monedas m       ON m.id = cb.moneda_id
        JOIN seguridad.usuarios u           ON u.usuario_id = mb.usuario_id
        LEFT JOIN identidad.personas p      ON p.persona_id = u.persona_id
        WHERE mb.id = ?
        LIMIT 1
    ");
    $stCab->execute([$movId]);
    $cab = $stCab->fetch(PDO::FETCH_ASSOC);

    if (!$cab) {
        http_response_code(404);
        echo "El movimiento bancario no fue encontrado.";
        exit;
    }

    $stArqs = $pdo->prepare("
        SELECT ad.sesion_caja_id,
               ad.monto_declarado_cajero,
               ad.monto_retenido_fondo,
               ROUND(ad.monto_declarado_cajero - ad.monto_retenido_fondo, 2) AS monto_depositado,
               cp.nombre_equipo,
               COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), u.username, 'Cajero') AS cajero_nombre
        FROM ventas.arqueo_detalles ad
        JOIN ventas.sesiones_caja s   ON s.id = ad.sesion_caja_id
        JOIN ventas.cajas_pos cp      ON cp.id = s.caja_id
        JOIN seguridad.usuarios u     ON u.usuario_id = s.cajero_id
        LEFT JOIN identidad.personas p  ON p.persona_id = u.persona_id
        WHERE ad.movimiento_bancario_id = ?
        ORDER BY ad.sesion_caja_id ASC
    ");
    $stArqs->execute([$movId]);
    $arqueos = $stArqs->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $pdfBinario = generarPdfMovimientoBancario($cab, $arqueos);
    $nombreArchivo = "Movimiento_Bancario_" . $movId . ".pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBinario));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfBinario;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error al generar el PDF del movimiento bancario: " . $e->getMessage();
    exit;
}
