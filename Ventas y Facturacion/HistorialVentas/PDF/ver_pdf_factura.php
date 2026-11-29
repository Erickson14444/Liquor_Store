<?php
/**
 * ============================================================================
 * Visor / Descarga Directa de PDF de Factura de Venta (Carta y Ticket 80mm)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/HistorialVentas/PDF/ver_pdf_factura.php
 * Parámetros:
 *   - id (o factura_id): ID de la factura
 *   - formato: 'carta' (por defecto, hoja 8.5x11") | 'ticket' (tirilla térmica 80mm)
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/generador_pdf_factura.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo "Acceso denegado. Inicie sesión en el sistema.";
    exit;
}

$facturaId = (int) ($_GET['id'] ?? $_GET['factura_id'] ?? 0);
$formato   = strtolower(trim((string) ($_GET['formato'] ?? 'carta')));
if ($formato === 'ticket') {
    require __DIR__ . '/../../Facturacion/ticket/ver_ticket_factura.php';
    exit;
}

if ($facturaId <= 0) {
    http_response_code(400);
    echo "ID de factura no especificado o inválido.";
    exit;
}

try {
    $stCab = $pdo->prepare("
        SELECT f.id, f.numero_factura, f.tipo_ncf, COALESCE(f.ncf, 'SIN NCF') AS ncf,
               f.condicion_pago, f.origen_venta, f.estado,
               f.monto_subtotal, f.monto_descuento, f.monto_impuestos, f.monto_total,
               COALESCE(m.simbolo, 'RD$') AS simbolo,
               TO_CHAR(f.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_fmt,
               COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente_nombre,
               COALESCE(NULLIF(TRIM(f.rnc_cedula_cliente), ''), pc.documento_identidad, '') AS cliente_doc,
               COALESCE(NULLIF(TRIM(pv.nombre_razon_social), ''), uv.username, '—') AS vendedor_nombre,
               COALESCE(cp.nombre_equipo, 'Caja') AS caja_nombre,
               cup.codigo_cupon AS cupon_redimido_codigo,
               cot.numero_cotizacion AS cotizacion_numero
        FROM ventas.facturas f
        LEFT JOIN tesoreria.monedas m        ON m.id = f.moneda_id
        LEFT JOIN identidad.personas pc      ON pc.persona_id = f.cliente_id
        LEFT JOIN seguridad.usuarios uv      ON uv.usuario_id = f.vendedor_id
        LEFT JOIN identidad.personas pv      ON pv.persona_id = uv.persona_id
        LEFT JOIN ventas.sesiones_caja sc    ON sc.id = f.sesion_caja_id
        LEFT JOIN ventas.cajas_pos cp        ON cp.id = sc.caja_id
        LEFT JOIN promociones.cupones_descuento cup ON cup.id = f.cupon_aplicado_id
        LEFT JOIN ventas.cotizaciones cot    ON cot.id = f.cotizacion_origen
        WHERE f.id = ?
        LIMIT 1
    ");
    $stCab->execute([$facturaId]);
    $cab = $stCab->fetch(PDO::FETCH_ASSOC);

    if (!$cab) {
        http_response_code(404);
        echo "La factura no fue encontrada.";
        exit;
    }

    $stDet = $pdo->prepare("
        SELECT fd.cantidad_presentacion, fd.cantidad_unidades, fd.precio_unitario_his,
               fd.monto_descuento, fd.monto_impuestos,
               (fd.monto_subtotal - fd.monto_descuento + fd.monto_impuestos) AS monto_total,
               pm.sku,
               COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pcb.descripcion_presentacion, pm.sku) AS producto_nombre,
               COALESCE(pcb.descripcion_presentacion, 'Unidad Base (x1)') AS presentacion
        FROM ventas.factura_detalle fd
        JOIN inventario.productos_maestro pm ON pm.id = fd.producto_maestro_id
        LEFT JOIN inventario.producto_codigos_barra pcb ON pcb.id = fd.codigo_barra_id
        WHERE fd.factura_id = ?
        ORDER BY pm.sku ASC
    ");
    $stDet->execute([$facturaId]);
    $detalles = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $stPag = $pdo->prepare("
        SELECT mp.codigo AS metodo_codigo, dp.monto_pagado, dp.monto_devuelta
        FROM ventas.factura_pagos fp
        JOIN tesoreria.detalles_pago dp ON dp.id = fp.detalle_pago_id
        JOIN ventas.metodos_pago mp     ON mp.id = dp.metodo_pago_id
        WHERE fp.factura_id = ?
        ORDER BY dp.id ASC
    ");
    $stPag->execute([$facturaId]);
    $pagos = $stPag->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $pdfBinario = generarPdfFactura($cab, $detalles, $pagos);
    $nombreArchivo = "Factura_" . preg_replace('/[^A-Za-z0-9_-]/', '_', $cab['numero_factura']) . ".pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($pdfBinario));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');

    echo $pdfBinario;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo "Error al generar el PDF de la factura: " . $e->getMessage();
    exit;
}
