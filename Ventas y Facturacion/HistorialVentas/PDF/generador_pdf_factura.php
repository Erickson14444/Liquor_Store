<?php
/**
 * ============================================================================
 * Generador de PDF de Factura / Comprobante Fiscal (Nativo PHP)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/HistorialVentas/PDF/generador_pdf_factura.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfFactura.php';

function generarPdfFactura(array $cab, array $detalles, array $pagos = []): string
{
    $pdf = new MiniPdfFactura();

    $numFac     = (string) ($cab['numero_factura'] ?? 'FAC-S/N');
    $ncf        = (string) ($cab['ncf'] ?? 'SIN NCF');
    $tipoNcf    = (string) ($cab['tipo_ncf'] ?? 'B02');
    $estado     = strtoupper((string) ($cab['estado'] ?? 'EMITIDA'));
    $fechaFmt   = (string) ($cab['fecha_fmt'] ?? date('d/m/Y'));
    $condPago   = (string) ($cab['condicion_pago'] ?? 'CONTADO');
    $origen     = (string) ($cab['origen_venta'] ?? 'MOSTRADOR');
    $cajaNom    = (string) ($cab['caja_nombre'] ?? 'Caja');
    $vendedor   = (string) ($cab['vendedor_nombre'] ?? '—');
    $clienteNom = (string) ($cab['cliente_nombre'] ?? 'Consumidor Final');
    $clienteDoc = (string) ($cab['cliente_doc'] ?: 'Consumidor Final');
    $sim        = (string) ($cab['simbolo'] ?: 'RD$');

    $montoSub   = (float) ($cab['monto_subtotal'] ?? 0);
    $montoDesc  = (float) ($cab['monto_descuento'] ?? 0);
    $montoImp   = (float) ($cab['monto_impuestos'] ?? 0);
    $montoTotal = (float) ($cab['monto_total'] ?? 0);

    // 1. Encabezado Superior
    $pdf->rectanguloRelleno(36, 36, 540, 56, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno(36, 92, 540, 3, 0.65, 0.43, 0.18);

    $pdf->texto(50, 58, "HOUSE & ICE", 'F2', 18, 1, 1, 1);
    $pdf->texto(50, 75, "COMPROBANTE FISCAL DGII ({$tipoNcf})  |  {$cajaNom}", 'F1', 8, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(562, 56, "FACTURA DE VENTA", 'F2', 12.5, 0.85, 0.72, 0.52);
    $pdf->textoDerecha(562, 71, "{$numFac}  [{$estado}]", 'F2', 10.2, 1, 1, 1);
    $pdf->textoDerecha(562, 84, "NCF: {$ncf}", 'F1', 8.5, 0.92, 0.85, 0.74);

    // 2. Bloque de Datos
    $yBloque = 106;
    $pdf->rectanguloRelleno(36, $yBloque, 540, 76, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yBloque, 540, 76, 0.88, 0.82, 0.74, 1.0);

    $pdf->texto(48, $yBloque + 17, "DATOS DEL CLIENTE:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yBloque + 33, mb_strimwidth($clienteNom, 0, 44, "..."), 'F2', 10.5, 0.13, 0.09, 0.07);
    $pdf->texto(48, $yBloque + 48, "RNC / Cedula: {$clienteDoc}", 'F1', 8.5, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 63, "Canal: {$origen}   |   Condicion: {$condPago}", 'F1', 8.5, 0.45, 0.38, 0.32);

    $pdf->texto(355, $yBloque + 17, "INFORMACION DE EMISION:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(355, $yBloque + 33, "Fecha: {$fechaFmt}", 'F1', 8.5, 0.25, 0.20, 0.15);
    $pdf->texto(355, $yBloque + 48, "Vendedor: " . mb_strimwidth($vendedor, 0, 26, "..."), 'F1', 8.5, 0.35, 0.28, 0.22);
    $extraTxt = !empty($cab['cotizacion_numero'])
        ? "Cot. Origen: {$cab['cotizacion_numero']}"
        : (!empty($cab['cupon_redimido_codigo']) ? "Cupon: {$cab['cupon_redimido_codigo']}" : "Terminal: {$cajaNom}");
    $pdf->texto(355, $yBloque + 63, mb_strimwidth($extraTxt, 0, 34, "..."), 'F1', 8.2, 0.45, 0.38, 0.32);

    // 3. Tabla de Productos Facturados
    $yTabla = 194;
    $altoCab = 22;

    $pdf->rectanguloRelleno(36, $yTabla, 540, $altoCab, 0.93, 0.88, 0.80);
    $pdf->rectanguloBorde(36, $yTabla, 540, $altoCab, 0.82, 0.74, 0.64, 1.0);

    $pdf->texto(44, $yTabla + 15, "SKU", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->texto(112, $yTabla + 15, "DESCRIPCION / PRESENTACION", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(335, $yTabla + 15, "CANT.", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(405, $yTabla + 15, "PRECIO", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(462, $yTabla + 15, "DESC.", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(512, $yTabla + 15, "IMP.", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(568, $yTabla + 15, "TOTAL", 'F2', 7.8, 0.25, 0.18, 0.12);

    $yFila = $yTabla + $altoCab;
    $altoFila = 22;
    $totalUds = 0;

    foreach ($detalles as $idx => $d) {
        $sku    = (string) ($d['sku'] ?? 'N/A');
        $nombre = (string) ($d['producto_nombre'] ?? 'Producto');
        $pres   = (string) ($d['presentacion'] ?? '');
        $cant   = (int) ($d['cantidad_presentacion'] ?? 0);
        $precio = (float) ($d['precio_unitario_his'] ?? 0);
        $desc   = (float) ($d['monto_descuento'] ?? 0);
        $imp    = (float) ($d['monto_impuestos'] ?? 0);
        $tot    = (float) ($d['monto_total'] ?? 0);
        $totalUds += (int) ($d['cantidad_unidades'] ?? $cant);

        if ($idx % 2 === 1) {
            $pdf->rectanguloRelleno(36, $yFila, 540, $altoFila, 0.98, 0.97, 0.95);
        }
        $pdf->rectanguloBorde(36, $yFila, 540, $altoFila, 0.90, 0.85, 0.78, 0.5);

        $descTxt = $pres !== '' && stripos($nombre, $pres) === false ? "{$nombre} ({$pres})" : $nombre;
        $pdf->texto(44, $yFila + 14, mb_strimwidth($sku, 0, 12, ""), 'F1', 8, 0.40, 0.32, 0.25);
        $pdf->texto(112, $yFila + 14, mb_strimwidth($descTxt, 0, 34, "..."), 'F2', 8.2, 0.15, 0.10, 0.08);
        $pdf->textoDerecha(335, $yFila + 14, (string) $cant, 'F2', 8.5, 0.15, 0.10, 0.08);
        $pdf->textoDerecha(405, $yFila + 14, number_format($precio, 2), 'F1', 8, 0.30, 0.25, 0.20);
        $pdf->textoDerecha(462, $yFila + 14, number_format($desc, 2), 'F1', 8, 0.18, 0.49, 0.20);
        $pdf->textoDerecha(512, $yFila + 14, number_format($imp, 2), 'F1', 8, 0.30, 0.25, 0.20);
        $pdf->textoDerecha(568, $yFila + 14, number_format($tot, 2), 'F2', 8.5, 0.65, 0.43, 0.18);

        $yFila += $altoFila;
        if ($yFila > 560) break;
    }

    // 4. Bloque de Pagos (Izquierda) + Totales (Derecha)
    $yTot = $yFila + 8;

    // Caja de pagos Split a la izquierda
    $pdf->rectanguloRelleno(36, $yTot, 264, 76, 0.99, 0.99, 0.98);
    $pdf->rectanguloBorde(36, $yTot, 264, 76, 0.88, 0.82, 0.74, 0.8);
    $pdf->texto(46, $yTot + 15, "FORMA DE PAGO / SPLIT:", 'F2', 8, 0.65, 0.43, 0.18);
    if (empty($pagos)) {
        $pdf->texto(46, $yTot + 31, ($condPago === 'CREDITO' ? "Venta a Credito (Cuenta por Cobrar)" : "Pago registrado en caja"), 'F1', 8, 0.40, 0.34, 0.28);
    } else {
        $yp = $yTot + 30;
        foreach (array_slice($pagos, 0, 3) as $p) {
            $mCod = (string) ($p['metodo_codigo'] ?? 'PAGO');
            $mPag = (float) ($p['monto_pagado'] ?? 0);
            $mDev = (float) ($p['monto_devuelta'] ?? 0);
            $lineaP = "{$mCod}: {$sim} " . number_format($mPag, 2);
            if ($mDev > 0) $lineaP .= " (Dev: " . number_format($mDev, 2) . ")";
            $pdf->texto(46, $yp, mb_strimwidth($lineaP, 0, 42, "..."), 'F1', 8, 0.25, 0.20, 0.15);
            $yp += 13;
        }
    }

    // Caja de Totales a la derecha
    $pdf->rectanguloRelleno(310, $yTot, 266, 76, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(310, $yTot, 266, 76, 0.78, 0.65, 0.48, 1.0);

    $pdf->texto(322, $yTot + 16, "SUBTOTAL ({$totalUds} uds.):", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 16, "{$sim} " . number_format($montoSub, 2), 'F2', 9, 0.20, 0.15, 0.10);

    $pdf->texto(322, $yTot + 31, "DESCUENTOS:", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 31, "-{$sim} " . number_format($montoDesc, 2), 'F2', 9, 0.18, 0.49, 0.20);

    $pdf->texto(322, $yTot + 46, "IMPUESTOS (DGII):", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 46, "{$sim} " . number_format($montoImp, 2), 'F2', 9, 0.20, 0.15, 0.10);

    $pdf->texto(322, $yTot + 65, "TOTAL FACTURADO:", 'F2', 9.5, 0.20, 0.15, 0.10);
    $pdf->textoDerecha(566, $yTot + 65, "{$sim} " . number_format($montoTotal, 2), 'F2', 11.5, 0.65, 0.43, 0.18);

    // 5. Firmas
    $yFirmas = min($yTot + 118, 730);
    $pdf->linea(60, $yFirmas, 240, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(95, $yFirmas + 13, "Despachado / Cajero", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(112, $yFirmas + 23, "HOUSE & ICE", 'F2', 8, 0.65, 0.43, 0.18);

    $pdf->linea(372, $yFirmas, 552, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(408, $yFirmas + 13, "Recibido Conforme", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(435, $yFirmas + 23, "CLIENTE", 'F2', 8, 0.65, 0.43, 0.18);

    // 6. Pie de Página
    $pdf->texto(36, 768, "Comprobante generado por House & Ice - Sistema Administrativo.", 'F1', 7.5, 0.55, 0.48, 0.42);
    $pdf->textoDerecha(576, 768, "Pagina 1 de 1", 'F1', 7.5, 0.55, 0.48, 0.42);

    return $pdf->compilar();
}
