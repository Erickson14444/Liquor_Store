<?php
/**
 * ============================================================================
 * Visor / Descarga Directa de PDF de Nota de Crédito B04 (Devoluciones)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Devoluciones/PDF/ver_pdf_devolucion.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/generador_pdf_devolucion.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo "Acceso denegado. Inicie sesión en el sistema.";
    exit;
}

$devolucionId = (int) ($_GET['id'] ?? $_GET['devolucion_id'] ?? 0);
if ($devolucionId <= 0) {
    http_response_code(400);
    echo "ID de devolución no especificado o inválido.";
    exit;
}

try {
    $stCab = $pdo->prepare("
        SELECT d.id, d.factura_id, d.ncf_nota_credito, d.ncf_factura_modificada,
               d.monto_total, d.metodo_reembolso, d.justificacion_motivo,
               d.codigo_credito, d.saldo_disponible, d.estado_saldo,
               TO_CHAR(d.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_emision_fmt,
               TO_CHAR(d.fecha_vencimiento_saldo, 'DD/MM/YYYY')  AS fecha_vencimiento_fmt,
               COALESCE(m.simbolo, 'RD$') AS simbolo,
               f.numero_factura, f.condicion_pago,
               COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente_nombre,
               COALESCE(NULLIF(TRIM(f.rnc_cedula_cliente), ''), pc.documento_identidad, '') AS cliente_doc,
               COALESCE(NULLIF(TRIM(ps.nombre_razon_social), ''), us.username, 'Supervisor') AS supervisor_nombre
        FROM ventas.devoluciones d
        JOIN ventas.facturas f          ON f.id = d.factura_id
        LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
        LEFT JOIN tesoreria.monedas m   ON m.id = d.moneda_id
        LEFT JOIN seguridad.usuarios us ON us.usuario_id = d.supervisor_id
        LEFT JOIN identidad.personas ps ON ps.persona_id = us.persona_id
        WHERE d.id = ?
        LIMIT 1
    ");
    $stCab->execute([$devolucionId]);
    $cab = $stCab->fetch(PDO::FETCH_ASSOC);

    if (!$cab) {
        http_response_code(404);
        echo "La Nota de Crédito B04 no fue encontrada.";
        exit;
    }

    $stDet = $pdo->prepare("
        SELECT dd.producto_maestro_id, dd.lote_id, dd.cantidad, dd.monto_reembolsado, dd.reingresado_a_inventario,
               pm.sku, COALESCE(NULLIF(TRIM(pm.nombre), ''), pm.sku) AS producto_nombre,
               COALESCE(l.numero_lote, 'SIN-LOTE') AS numero_lote
        FROM ventas.devoluciones_detalles dd
        JOIN inventario.productos_maestro pm ON pm.id = dd.producto_maestro_id
        LEFT JOIN inventario.lotes l         ON l.id = dd.lote_id
        WHERE dd.nota_credito_id = ?
        ORDER BY pm.sku ASC
    ");
    $stDet->execute([$devolucionId]);
    $detalles = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $pdfBinario = generarPdfDevolucion($cab, $detalles);
    $nombreArchivo = "Nota_Credito_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $cab['ncf_nota_credito']) . ".pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBinario));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfBinario;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error al generar el PDF de la Nota de Crédito: " . $e->getMessage();
    exit;
}
