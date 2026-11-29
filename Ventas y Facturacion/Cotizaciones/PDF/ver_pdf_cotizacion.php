<?php
/**
 * ============================================================================
 * Visor / Descarga Directa de PDF de Cotización
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Cotizaciones/PDF/ver_pdf_cotizacion.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/generador_pdf_cotizacion.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo "Acceso denegado. Inicie sesión en el sistema.";
    exit;
}

$cotizacionId = (int) ($_GET['id'] ?? $_GET['cotizacion_id'] ?? 0);
if ($cotizacionId <= 0) {
    http_response_code(400);
    echo "ID de cotización no especificado o inválido.";
    exit;
}

try {
    $stCab = $pdo->prepare("
        SELECT cot.id, cot.numero_cotizacion, cot.estado,
               cot.observaciones,
               cot.monto_subtotal, cot.monto_impuestos, cot.monto_total,
               TO_CHAR(cot.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_emision_fmt,
               TO_CHAR(cot.fecha_vencimiento, 'DD/MM/YYYY')        AS fecha_vencimiento_fmt,
               m.codigo_iso, m.simbolo,
               p.nombre_razon_social AS cliente_nombre,
               p.documento_identidad AS cliente_doc,
               COALESCE(p.telefono_principal, '') AS cliente_telefono,
               COALESCE(p.email, '')              AS cliente_email,
               COALESCE(NULLIF(TRIM(pv.nombre_razon_social), ''), uv.username) AS vendedor_nombre
        FROM ventas.cotizaciones cot
        JOIN identidad.clientes c        ON c.persona_id = cot.cliente_id
        JOIN identidad.personas p        ON p.persona_id = c.persona_id
        LEFT JOIN tesoreria.monedas m    ON m.id = cot.moneda_id
        LEFT JOIN seguridad.usuarios uv  ON uv.usuario_id = cot.vendedor_id
        LEFT JOIN identidad.personas pv  ON pv.persona_id = uv.persona_id
        WHERE cot.id = ?
        LIMIT 1
    ");
    $stCab->execute([$cotizacionId]);
    $cab = $stCab->fetch(PDO::FETCH_ASSOC);

    if (!$cab) {
        http_response_code(404);
        echo "La cotización no fue encontrada.";
        exit;
    }

    $stDet = $pdo->prepare("
        SELECT cd.cantidad, cd.precio_unitario, cd.monto_descuento, cd.monto_impuestos, cd.monto_total,
               pm.sku,
               COALESCE(NULLIF(TRIM(pm.nombre), ''), pcb.descripcion_presentacion, pm.sku) AS producto_nombre,
               COALESCE(pcb.descripcion_presentacion, 'Unidad Base (x1)') AS descripcion_presentacion
        FROM ventas.cotizaciones_detalle cd
        JOIN inventario.productos_maestro pm ON pm.id = cd.producto_maestro_id
        LEFT JOIN inventario.producto_codigos_barra pcb ON pcb.id = cd.codigo_barra_id
        WHERE cd.cotizacion_id = ?
        ORDER BY pm.sku ASC
    ");
    $stDet->execute([$cotizacionId]);
    $detalles = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $pdfBinario = generarPdfCotizacion($cab, $detalles);
    $nombreArchivo = "Cotizacion_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $cab['numero_cotizacion']) . ".pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBinario));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfBinario;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error al generar el PDF de la cotización: " . $e->getMessage();
    exit;
}
