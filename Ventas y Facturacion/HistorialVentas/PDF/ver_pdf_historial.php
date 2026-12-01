<?php
/**
 * ============================================================================
 * Visor / Generador PDF Oficial — Reporte General de Historial de Ventas
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/HistorialVentas/PDF/ver_pdf_historial.php
 * ============================================================================
 */

require_once __DIR__ . '/../../../config/conexion.php';
require_once __DIR__ . '/../../../config/auditoria_helper.php';
require_once __DIR__ . '/../../../Reportes y Auditoria/FiscalDgii/PDF/MiniPdfLandscape.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo 'Acceso denegado. Inicie sesión en el sistema.';
    exit;
}

if (function_exists('usuarioPuedeAccederFacturacion') && !usuarioPuedeAccederFacturacion()) {
    http_response_code(403);
    echo 'Acceso restringido: no posees permisos para consultar el Historial de Ventas.';
    exit;
}

if (!$pdo) {
    http_response_code(500);
    echo 'No hay conexión activa con PostgreSQL.';
    exit;
}

try {
    $where = ['1=1'];
    $params = [];

    $fechaDesde = trim((string) ($_GET['fecha_desde'] ?? ''));
    $fechaHasta = trim((string) ($_GET['fecha_hasta'] ?? ''));
    $q          = trim((string) ($_GET['q'] ?? ''));
    $tipoNcf    = strtoupper(trim((string) ($_GET['tipo_ncf'] ?? '')));
    $condicion  = strtoupper(trim((string) ($_GET['condicion_pago'] ?? '')));
    $origen     = strtoupper(trim((string) ($_GET['origen_venta'] ?? '')));
    $estado     = strtoupper(trim((string) ($_GET['estado'] ?? '')));
    $vendedorId = trim((string) ($_GET['vendedor_id'] ?? ''));
    $metodoId   = intval($_GET['metodo_pago_id'] ?? 0);

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaDesde)) {
        $where[] = 'f.fecha_emision::date >= ?';
        $params[] = $fechaDesde;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaHasta)) {
        $where[] = 'f.fecha_emision::date <= ?';
        $params[] = $fechaHasta;
    }
    if (in_array($tipoNcf, ['B01', 'B02', 'CONSUMO_INTERNO'], true)) {
        $where[] = 'f.tipo_ncf = ?';
        $params[] = $tipoNcf;
    }
    if (in_array($condicion, ['CONTADO', 'CREDITO'], true)) {
        $where[] = 'f.condicion_pago = ?';
        $params[] = $condicion;
    }
    if (in_array($origen, ['MOSTRADOR', 'DELIVERY'], true)) {
        $where[] = 'f.origen_venta = ?';
        $params[] = $origen;
    }
    if (in_array($estado, ['PAGADA', 'EMITIDA', 'EN_TRANSITO', 'ENTREGADA', 'ANULADA'], true)) {
        $where[] = 'f.estado = ?';
        $params[] = $estado;
    }
    if ($vendedorId !== '' && preg_match('/^[0-9a-f-]{36}$/i', $vendedorId)) {
        $where[] = 'f.vendedor_id = ?';
        $params[] = $vendedorId;
    }
    if ($metodoId > 0) {
        $where[] = "EXISTS (
            SELECT 1
            FROM ventas.factura_pagos fp2
            JOIN tesoreria.detalles_pago dp2 ON dp2.id = fp2.detalle_pago_id
            WHERE fp2.factura_id = f.id
              AND dp2.metodo_pago_id = ?
        )";
        $params[] = $metodoId;
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(
            f.numero_factura ILIKE ?
            OR COALESCE(f.ncf, '') ILIKE ?
            OR COALESCE(f.razon_social_cliente, '') ILIKE ?
            OR COALESCE(f.rnc_cedula_cliente, '') ILIKE ?
            OR COALESCE(pc.nombre_razon_social, '') ILIKE ?
            OR COALESCE(pc.documento_identidad, '') ILIKE ?
            OR COALESCE(pv.nombre_razon_social, '') ILIKE ?
            OR COALESCE(uv.username, '') ILIKE ?
            OR EXISTS (
                SELECT 1
                FROM ventas.factura_detalle fd2
                JOIN inventario.productos_maestro pm2 ON pm2.id = fd2.producto_maestro_id
                WHERE fd2.factura_id = f.id
                  AND (pm2.sku ILIKE ? OR COALESCE(pm2.nombre, '') ILIKE ?)
            )
        )";
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }

    $whereSql = implode(' AND ', $where);
    $joinsBase = "
        FROM ventas.facturas f
        LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
        LEFT JOIN seguridad.usuarios uv ON uv.usuario_id = f.vendedor_id
        LEFT JOIN identidad.personas pv ON pv.persona_id = uv.persona_id
        LEFT JOIN tesoreria.monedas m   ON m.id = f.moneda_id
        LEFT JOIN ventas.sesiones_caja sc ON sc.id = f.sesion_caja_id
        LEFT JOIN ventas.cajas_pos cp     ON cp.id = sc.caja_id
    ";

    // Listado de facturas
    $stList = $pdo->prepare("
        SELECT f.numero_factura,
               f.tipo_ncf,
               COALESCE(f.ncf, 'S/C') AS ncf,
               f.condicion_pago,
               f.origen_venta,
               f.estado,
               f.monto_impuestos,
               f.monto_total,
               COALESCE(m.simbolo, 'RD$') AS simbolo,
               TO_CHAR(f.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_fmt,
               COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente_nombre,
               COALESCE(NULLIF(TRIM(f.rnc_cedula_cliente), ''), pc.documento_identidad, '') AS cliente_doc,
               COALESCE(NULLIF(TRIM(pv.nombre_razon_social), ''), uv.username, '-') AS vendedor_nombre,
               COALESCE(cp.nombre_equipo, 'Caja') AS caja_nombre,
               COALESCE((
                   SELECT STRING_AGG(DISTINCT mp.codigo, ' + ' ORDER BY mp.codigo)
                   FROM ventas.factura_pagos fp
                   JOIN tesoreria.detalles_pago dp ON dp.id = fp.detalle_pago_id
                   JOIN ventas.metodos_pago mp ON mp.id = dp.metodo_pago_id
                   WHERE fp.factura_id = f.id
               ), CASE WHEN f.condicion_pago = 'CREDITO' THEN 'CXC' ELSE '-' END) AS metodos_pago_txt,
               COALESCE((
                   SELECT SUM(d.monto_total)
                   FROM ventas.devoluciones d
                   WHERE d.factura_id = f.id
               ), 0) AS monto_devuelto
        {$joinsBase}
        WHERE {$whereSql}
        ORDER BY f.fecha_emision DESC, f.id DESC
        LIMIT 1000
    ");
    $stList->execute($params);
    $rows = $stList->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $rangoTxt = ($fechaDesde || $fechaHasta)
        ? 'Rango: ' . ($fechaDesde ?: 'Inicio') . ' al ' . ($fechaHasta ?: 'Hoy')
        : 'Todo el historial';

    $pdf = new MiniPdfLandscape();

    $dibujarEncabezado = function (MiniPdfLandscape $pdf) use ($rangoTxt): float {
        $pdf->rectanguloRelleno(28, 22, 736, 48, 0.13, 0.09, 0.07);
        $pdf->rectanguloRelleno(28, 70, 736, 3, 0.65, 0.43, 0.18);

        $pdf->texto(40, 42, 'HOUSE & ICE', 'F2', 16, 1, 1, 1);
        $pdf->texto(40, 57, 'HISTORIAL DE VENTAS Y COMPROBANTES FISCALES  |  ' . $rangoTxt, 'F1', 7.6, 0.85, 0.72, 0.52);

        $pdf->textoDerecha(746, 41, 'REPORTE OPERATIVO Y FISCAL DGII', 'F2', 9.8, 0.96, 0.85, 0.64);
        $pdf->textoDerecha(746, 57, 'Generado: ' . date('d/m/Y H:i'), 'F1', 7.4, 1, 1, 1);

        return 84.0;
    };

    $dibujarCabeceraTabla = function (MiniPdfLandscape $pdf, float $y): float {
        $pdf->rectanguloRelleno(28, $y, 736, 20, 0.93, 0.88, 0.80);
        $pdf->rectanguloBorde(28, $y, 736, 20, 0.80, 0.72, 0.62, 0.8);

        $pdf->texto(34, $y + 13, 'FACTURA / FECHA', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->texto(138, $y + 13, 'NCF / TIPO', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->texto(236, $y + 13, 'CLIENTE', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->texto(390, $y + 13, 'CAJERO / CAJA', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->texto(496, $y + 13, 'CONDICION / PAGO', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(638, $y + 13, 'IMPUESTOS', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(704, $y + 13, 'TOTAL', 'F2', 7.3, 0.25, 0.18, 0.12);
        $pdf->texto(712, $y + 13, 'ESTADO', 'F2', 7.3, 0.25, 0.18, 0.12);

        return $y + 20.0;
    };

    $y = $dibujarEncabezado($pdf);
    $y = $dibujarCabeceraTabla($pdf, $y);

    if (empty($rows)) {
        $pdf->rectanguloRelleno(28, $y, 736, 26, 0.99, 0.99, 0.98);
        $pdf->rectanguloBorde(28, $y, 736, 26, 0.88, 0.84, 0.78, 0.6);
        $pdf->texto(38, $y + 16, 'No se encontraron facturas con los filtros seleccionados.', 'F1', 8.2, 0.45, 0.40, 0.34);
    } else {
        $maxY = 562.0;
        foreach ($rows as $idx => $r) {
            $rowH = 24.0;
            if ($y + $rowH > $maxY) {
                $pdf->nuevaPagina();
                $y = $dibujarEncabezado($pdf);
                $y = $dibujarCabeceraTabla($pdf, $y);
            }

            $esAnulada = (strtoupper((string) $r['estado']) === 'ANULADA');
            if ($esAnulada) {
                $pdf->rectanguloRelleno(28, $y, 736, $rowH, 1.0, 0.96, 0.96);
            } elseif ($idx % 2 === 1) {
                $pdf->rectanguloRelleno(28, $y, 736, $rowH, 0.985, 0.975, 0.96);
            }
            $pdf->linea(28, $y + $rowH, 764, $y + $rowH, 0.90, 0.86, 0.80, 0.5);

            $sim = (string) ($r['simbolo'] ?: 'RD$');
            $clienteLinea = mb_substr((string) $r['cliente_nombre'], 0, 28, 'UTF-8');
            $vendedorLinea = mb_substr((string) $r['vendedor_nombre'], 0, 20, 'UTF-8');
            $cajaLinea = mb_substr((string) $r['caja_nombre'], 0, 22, 'UTF-8');
            $pagoLinea = mb_substr((string) $r['metodos_pago_txt'], 0, 20, 'UTF-8');

            $pdf->texto(34, $y + 10, (string) $r['numero_factura'], 'F2', 7.3, 0.47, 0.29, 0.08);
            $pdf->texto(34, $y + 19, (string) $r['fecha_fmt'], 'F1', 6.4, 0.45, 0.40, 0.34);

            $pdf->texto(138, $y + 10, (string) $r['ncf'], 'F2', 7.2, 0.15, 0.12, 0.10);
            $pdf->texto(138, $y + 19, (string) $r['tipo_ncf'], 'F1', 6.4, 0.45, 0.40, 0.34);

            $pdf->texto(236, $y + 10, $clienteLinea, 'F2', 7.2, 0.15, 0.12, 0.10);
            $pdf->texto(236, $y + 19, (string) ($r['cliente_doc'] ?: 'Consumidor Final'), 'F1', 6.4, 0.45, 0.40, 0.34);

            $pdf->texto(390, $y + 10, $vendedorLinea, 'F1', 7.1, 0.15, 0.12, 0.10);
            $pdf->texto(390, $y + 19, $cajaLinea, 'F1', 6.4, 0.45, 0.40, 0.34);

            $pdf->texto(496, $y + 10, $r['condicion_pago'] . ' / ' . $r['origen_venta'], 'F1', 6.8, 0.15, 0.12, 0.10);
            $pdf->texto(496, $y + 19, $pagoLinea, 'F1', 6.4, 0.45, 0.40, 0.34);

            $pdf->textoDerecha(638, $y + 14, $sim . ' ' . number_format((float) $r['monto_impuestos'], 2), 'F1', 7.1, 0.35, 0.30, 0.26);
            $pdf->textoDerecha(704, $y + 14, $sim . ' ' . number_format((float) $r['monto_total'], 2), 'F2', 7.4, $esAnulada ? 0.78 : 0.13, $esAnulada ? 0.16 : 0.09, $esAnulada ? 0.16 : 0.07);

            $estColor = $esAnulada ? [0.78, 0.16, 0.16] : [0.18, 0.49, 0.20];
            $pdf->texto(712, $y + 14, (string) $r['estado'], 'F2', 6.6, $estColor[0], $estColor[1], $estColor[2]);

            $y += $rowH;
        }
    }

    $pdf->agregarPiesDePagina('House & Ice • Historial de Ventas y Comprobantes DGII');
    $bin = $pdf->generar();
    $filename = 'Historial_Ventas_' . date('Ymd_His') . '.pdf';

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bin));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');
    echo $bin;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Error al generar el PDF del Historial de Ventas: ' . $e->getMessage();
    exit;
}
