<?php
/**
 * ============================================================================
 * Generador de PDF de Nota de Crédito B04 / Devolución (Nativo PHP)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Devoluciones/PDF/generador_pdf_devolucion.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfDevolucion.php';

function generarPdfDevolucion(array $cab, array $detalles): string
{
    $pdf = new MiniPdfDevolucion();

    $ncfB04     = (string) ($cab['ncf_nota_credito'] ?? 'B04-S/N');
    $ncfMod     = (string) ($cab['ncf_factura_modificada'] ?? '—');
    $numFac     = (string) ($cab['numero_factura'] ?? '—');
    $condPago   = (string) ($cab['condicion_pago'] ?? 'CONTADO');
    $fechaEm    = (string) ($cab['fecha_emision_fmt'] ?? date('d/m/Y'));
    $metodo     = (string) ($cab['metodo_reembolso'] ?? 'EFECTIVO');
    $motivo     = trim((string) ($cab['justificacion_motivo'] ?? 'Devolución de mercancía'));
    $clienteNom = (string) ($cab['cliente_nombre'] ?? 'Consumidor Final');
    $clienteDoc = (string) ($cab['cliente_doc'] ?: 'S/D');
    $supNom     = (string) ($cab['supervisor_nombre'] ?? 'Supervisor');
    $sim        = (string) ($cab['simbolo'] ?: 'RD$');
    $montoTotal = (float) ($cab['monto_total'] ?? 0);

    // 1. Encabezado Superior
    $pdf->rectanguloRelleno(36, 36, 540, 56, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno(36, 92, 540, 3, 0.65, 0.43, 0.18);

    $pdf->texto(50, 58, "HOUSE & ICE", 'F2', 18, 1, 1, 1);
    $pdf->texto(50, 75, "COMPROBANTE FISCAL MODIFICATORIO DGII  |  DEVOLUCIONES", 'F1', 8, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(562, 58, "NOTA DE CREDITO (B04)", 'F2', 12.5, 0.85, 0.72, 0.52);
    $pdf->textoDerecha(562, 75, $ncfB04, 'F2', 11, 1, 1, 1);

    // 2. Bloque de Datos
    $yBloque = 108;
    $pdf->rectanguloRelleno(36, $yBloque, 540, 82, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yBloque, 540, 82, 0.88, 0.82, 0.74, 1.0);

    $pdf->texto(48, $yBloque + 17, "DATOS DEL CLIENTE Y DOCUMENTO MODIFICADO:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yBloque + 33, mb_strimwidth($clienteNom, 0, 44, "..."), 'F2', 10.5, 0.13, 0.09, 0.07);
    $pdf->texto(48, $yBloque + 48, "RNC / Cedula: {$clienteDoc}", 'F1', 8.5, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 63, "Factura Origen: {$numFac} ({$condPago})", 'F1', 8.5, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 76, "NCF Modificado: {$ncfMod}", 'F2', 8.5, 0.65, 0.43, 0.18);

    $pdf->texto(355, $yBloque + 17, "CONTROL DE DEVOLUCION:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(355, $yBloque + 33, "Emision: {$fechaEm}", 'F1', 8.5, 0.25, 0.20, 0.15);
    $pdf->texto(355, $yBloque + 48, "Metodo Reembolso: {$metodo}", 'F2', 8.5, 0.65, 0.43, 0.18);
    $pdf->texto(355, $yBloque + 63, "Autorizado (PIN): " . mb_strimwidth($supNom, 0, 22, "..."), 'F1', 8.5, 0.35, 0.28, 0.22);
    $pdf->texto(355, $yBloque + 76, "Motivo: " . mb_strimwidth($motivo, 0, 28, "..."), 'F1', 8, 0.45, 0.38, 0.32);

    // 3. Tabla de Productos Devueltos
    $yTabla = 202;
    $altoCab = 22;

    $pdf->rectanguloRelleno(36, $yTabla, 540, $altoCab, 0.93, 0.88, 0.80);
    $pdf->rectanguloBorde(36, $yTabla, 540, $altoCab, 0.82, 0.74, 0.64, 1.0);

    $pdf->texto(44, $yTabla + 15, "SKU", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->texto(112, $yTabla + 15, "PRODUCTO DEVUELTO", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->texto(305, $yTabla + 15, "LOTE", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(402, $yTabla + 15, "CANT.", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->texto(415, $yTabla + 15, "DESTINO FISICO", 'F2', 7.8, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(568, $yTabla + 15, "REEMBOLSO", 'F2', 7.8, 0.25, 0.18, 0.12);

    $yFila = $yTabla + $altoCab;
    $altoFila = 22;
    $totalUds = 0;

    foreach ($detalles as $idx => $d) {
        $sku    = (string) ($d['sku'] ?? 'N/A');
        $nombre = (string) ($d['producto_nombre'] ?? 'Producto');
        $lote   = (string) ($d['numero_lote'] ?? 'SIN-LOTE');
        $cant   = (int) ($d['cantidad'] ?? 0);
        $reing  = ($d['reingresado_a_inventario'] === true || $d['reingresado_a_inventario'] === 't' || $d['reingresado_a_inventario'] == 1);
        $monto  = (float) ($d['monto_reembolsado'] ?? 0);
        $totalUds += $cant;

        if ($idx % 2 === 1) {
            $pdf->rectanguloRelleno(36, $yFila, 540, $altoFila, 0.98, 0.97, 0.95);
        }
        $pdf->rectanguloBorde(36, $yFila, 540, $altoFila, 0.90, 0.85, 0.78, 0.5);

        $pdf->texto(44, $yFila + 14, mb_strimwidth($sku, 0, 12, ""), 'F1', 8, 0.40, 0.32, 0.25);
        $pdf->texto(112, $yFila + 14, mb_strimwidth($nombre, 0, 32, "..."), 'F2', 8.2, 0.15, 0.10, 0.08);
        $pdf->texto(305, $yFila + 14, mb_strimwidth($lote, 0, 14, ""), 'F1', 7.8, 0.35, 0.28, 0.22);
        $pdf->textoDerecha(402, $yFila + 14, (string) $cant, 'F2', 8.5, 0.15, 0.10, 0.08);
        if ($reing) {
            $pdf->texto(415, $yFila + 14, "Reingresado", 'F2', 7.8, 0.18, 0.49, 0.20);
        } else {
            $pdf->texto(415, $yFila + 14, "No reingresa", 'F2', 7.8, 0.75, 0.16, 0.16);
        }
        $pdf->textoDerecha(568, $yFila + 14, "{$sim} " . number_format($monto, 2), 'F2', 8.5, 0.65, 0.43, 0.18);

        $yFila += $altoFila;
        if ($yFila > 560) break;
    }

    // 4. Bloque de Totales
    $yTot = $yFila + 8;
    $pdf->rectanguloRelleno(310, $yTot, 266, 46, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(310, $yTot, 266, 46, 0.78, 0.65, 0.48, 1.0);

    $pdf->texto(322, $yTot + 17, "UNIDADES DEVUELTAS:", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 17, "{$totalUds} und.", 'F2', 9, 0.20, 0.15, 0.10);

    $pdf->texto(322, $yTot + 36, "TOTAL NOTA DE CREDITO:", 'F2', 9.2, 0.20, 0.15, 0.10);
    $pdf->textoDerecha(566, $yTot + 36, "-{$sim} " . number_format($montoTotal, 2), 'F2', 11.5, 0.75, 0.16, 0.16);

    // 5. Bloque Saldo a Favor (si aplica) o Justificación completa
    $yNotas = $yTot + 58;
    $codCred = trim((string) ($cab['codigo_credito'] ?? ''));
    if ($codCred !== '') {
        $saldoDisp = (float) ($cab['saldo_disponible'] ?? 0);
        $venceCred = (string) ($cab['fecha_vencimiento_fmt'] ?? '—');
        $estSaldo  = (string) ($cab['estado_saldo'] ?? 'DISPONIBLE');

        $pdf->rectanguloRelleno(36, $yNotas, 540, 56, 0.93, 0.97, 0.93);
        $pdf->rectanguloBorde(36, $yNotas, 540, 56, 0.40, 0.73, 0.42, 1.0);

        $pdf->texto(46, $yNotas + 16, "CREDITO A FAVOR EN TIENDA (CANJEABLE EN POS):", 'F2', 8.2, 0.11, 0.37, 0.13);
        $pdf->texto(46, $yNotas + 33, "Codigo: {$codCred}   |   Saldo Disponible: {$sim} " . number_format($saldoDisp, 2), 'F2', 10, 0.11, 0.37, 0.13);
        $pdf->texto(46, $yNotas + 47, "Valido hasta: {$venceCred} (15 dias)   |   Estado: {$estSaldo}", 'F1', 8, 0.20, 0.42, 0.22);
    } else {
        $pdf->rectanguloRelleno(36, $yNotas, 540, 48, 0.99, 0.99, 0.98);
        $pdf->rectanguloBorde(36, $yNotas, 540, 48, 0.88, 0.82, 0.74, 0.75);

        $pdf->texto(46, $yNotas + 16, "JUSTIFICACION Y REGISTRO FISCAL:", 'F2', 8, 0.65, 0.43, 0.18);
        $pdf->texto(46, $yNotas + 30, "Motivo: " . mb_strimwidth($motivo, 0, 96, "..."), 'F1', 7.8, 0.35, 0.28, 0.22);
        $pdf->texto(46, $yNotas + 41, "Comprobante reportado en Formato 607 DGII conforme al Reglamento 293-11.", 'F1', 7.5, 0.45, 0.38, 0.32);
    }

    // 6. Firmas
    $yFirmas = min($yNotas + 82, 730);
    $pdf->linea(60, $yFirmas, 240, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(88, $yFirmas + 13, "Autorizado por Supervisor", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(112, $yFirmas + 23, "HOUSE & ICE", 'F2', 8, 0.65, 0.43, 0.18);

    $pdf->linea(372, $yFirmas, 552, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(408, $yFirmas + 13, "Recibido Conforme", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(435, $yFirmas + 23, "CLIENTE", 'F2', 8, 0.65, 0.43, 0.18);

    // 7. Pie de Página
    $pdf->texto(36, 768, "Documento oficial generado por House & Ice - Sistema Administrativo.", 'F1', 7.5, 0.55, 0.48, 0.42);
    $pdf->textoDerecha(576, 768, "Pagina 1 de 1", 'F1', 7.5, 0.55, 0.48, 0.42);

    return $pdf->compilar();
}
