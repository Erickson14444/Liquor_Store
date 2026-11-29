<?php
/**
 * ============================================================================
 * Generador de PDF de Cotización (Nativo PHP sin dependencias)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Cotizaciones/PDF/generador_pdf_cotizacion.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfCotizacion.php';

function generarPdfCotizacion(array $cab, array $detalles): string
{
    $pdf = new MiniPdfCotizacion();

    $numCot        = (string) ($cab['numero_cotizacion'] ?? 'COT-S/N');
    $estado        = strtoupper((string) ($cab['estado'] ?? 'PENDIENTE'));
    $fechaEmision  = (string) ($cab['fecha_emision_fmt'] ?? date('d/m/Y'));
    $fechaVenc     = (string) ($cab['fecha_vencimiento_fmt'] ?? '—');
    $sim           = (string) ($cab['simbolo'] ?: 'RD$');
    $iso           = (string) ($cab['codigo_iso'] ?: 'DOP');
    $clienteNom    = (string) ($cab['cliente_nombre'] ?? 'Cliente General');
    $clienteDoc    = (string) ($cab['cliente_doc'] ?? 'S/D');
    $clienteTel    = (string) ($cab['cliente_telefono'] ?: 'No especificado');
    $clienteMail   = (string) ($cab['cliente_email'] ?: 'No especificado');
    $vendedorNom   = (string) ($cab['vendedor_nombre'] ?: 'Sistema');
    $observaciones = trim((string) ($cab['observaciones'] ?? ''));

    $montoSub   = (float) ($cab['monto_subtotal'] ?? 0);
    $montoImp   = (float) ($cab['monto_impuestos'] ?? 0);
    $montoTotal = (float) ($cab['monto_total'] ?? 0);

    // 1. Encabezado Superior (Banda Oscura y Línea Dorada)
    $pdf->rectanguloRelleno(36, 36, 540, 56, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno(36, 92, 540, 3, 0.65, 0.43, 0.18);

    $pdf->texto(50, 58, "HOUSE & ICE", 'F2', 18, 1, 1, 1);
    $pdf->texto(50, 75, "SISTEMA ADMINISTRATIVO  |  VENTAS Y COTIZACIONES", 'F1', 8, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(562, 58, "COTIZACION COMERCIAL", 'F2', 13, 0.85, 0.72, 0.52);
    $pdf->textoDerecha(562, 75, "{$numCot}  [{$estado}]", 'F2', 10.5, 1, 1, 1);

    // 2. Bloque de Datos (Cliente a la izquierda, Fechas a la derecha)
    $yBloque = 108;
    $pdf->rectanguloRelleno(36, $yBloque, 540, 78, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yBloque, 540, 78, 0.88, 0.82, 0.74, 1.0);

    $pdf->texto(48, $yBloque + 18, "DATOS DEL CLIENTE:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yBloque + 34, mb_strimwidth($clienteNom, 0, 46, "..."), 'F2', 11, 0.13, 0.09, 0.07);
    $pdf->texto(48, $yBloque + 49, "Documento / RNC: {$clienteDoc}", 'F1', 8.8, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 64, "Tel: " . mb_strimwidth($clienteTel, 0, 18, "") . "  |  Email: " . mb_strimwidth($clienteMail, 0, 28, "..."), 'F1', 8.2, 0.45, 0.38, 0.32);

    $pdf->texto(360, $yBloque + 18, "DETALLES DE LA COTIZACION:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(360, $yBloque + 34, "Emision: {$fechaEmision}", 'F1', 8.5, 0.25, 0.20, 0.15);
    $pdf->texto(360, $yBloque + 49, "Valida hasta: {$fechaVenc}", 'F2', 8.8, 0.65, 0.43, 0.18);
    $pdf->texto(360, $yBloque + 64, "Vendedor: " . mb_strimwidth($vendedorNom, 0, 22, "...") . "  ({$iso})", 'F1', 8.2, 0.45, 0.38, 0.32);

    // 3. Tabla de Productos Cotizados
    $yTabla = 198;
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
    $totalUnidades = 0;

    foreach ($detalles as $idx => $ln) {
        $sku    = (string) ($ln['sku'] ?? 'N/A');
        $nombre = (string) ($ln['producto_nombre'] ?? 'Producto');
        $pres   = (string) ($ln['descripcion_presentacion'] ?? '');
        $cant   = (int) ($ln['cantidad'] ?? 0);
        $precio = (float) ($ln['precio_unitario'] ?? 0);
        $desc   = (float) ($ln['monto_descuento'] ?? 0);
        $imp    = (float) ($ln['monto_impuestos'] ?? 0);
        $tot    = (float) ($ln['monto_total'] ?? 0);
        $totalUnidades += $cant;

        if ($idx % 2 === 1) {
            $pdf->rectanguloRelleno(36, $yFila, 540, $altoFila, 0.98, 0.97, 0.95);
        }
        $pdf->rectanguloBorde(36, $yFila, 540, $altoFila, 0.90, 0.85, 0.78, 0.5);

        $descTxt = $pres !== '' && stripos($nombre, $pres) === false ? "{$nombre} ({$pres})" : $nombre;
        $pdf->texto(44, $yFila + 14, mb_strimwidth($sku, 0, 12, ""), 'F1', 8, 0.40, 0.32, 0.25);
        $pdf->texto(112, $yFila + 14, mb_strimwidth($descTxt, 0, 34, "..."), 'F2', 8.2, 0.15, 0.10, 0.08);
        $pdf->textoDerecha(335, $yFila + 14, (string) $cant, 'F2', 8.5, 0.15, 0.10, 0.08);
        $pdf->textoDerecha(405, $yFila + 14, number_format($precio, 2), 'F1', 8, 0.30, 0.25, 0.20);
        $pdf->textoDerecha(462, $yFila + 14, number_format($desc, 2), 'F1', 8, 0.55, 0.25, 0.20);
        $pdf->textoDerecha(512, $yFila + 14, number_format($imp, 2), 'F1', 8, 0.30, 0.25, 0.20);
        $pdf->textoDerecha(568, $yFila + 14, number_format($tot, 2), 'F2', 8.5, 0.65, 0.43, 0.18);

        $yFila += $altoFila;
        if ($yFila > 590) break;
    }

    // 4. Bloque de Totales
    $yTot = $yFila + 8;
    $pdf->rectanguloRelleno(310, $yTot, 266, 62, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(310, $yTot, 266, 62, 0.78, 0.65, 0.48, 1.0);

    $pdf->texto(322, $yTot + 16, "SUBTOTAL NETO ({$totalUnidades} uds.):", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 16, "{$sim} " . number_format($montoSub, 2), 'F2', 9, 0.20, 0.15, 0.10);

    $pdf->texto(322, $yTot + 32, "IMPUESTOS APLICADOS:", 'F1', 8.5, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(566, $yTot + 32, "{$sim} " . number_format($montoImp, 2), 'F2', 9, 0.20, 0.15, 0.10);

    $pdf->texto(322, $yTot + 52, "TOTAL COTIZADO:", 'F2', 9.5, 0.20, 0.15, 0.10);
    $pdf->textoDerecha(566, $yTot + 52, "{$sim} " . number_format($montoTotal, 2), 'F2', 11.5, 0.65, 0.43, 0.18);

    // 5. Notas / Condiciones
    $yNotas = $yTot + 72;
    $pdf->rectanguloRelleno(36, $yNotas, 540, 52, 0.99, 0.99, 0.98);
    $pdf->rectanguloBorde(36, $yNotas, 540, 52, 0.88, 0.82, 0.74, 0.75);

    $pdf->texto(46, $yNotas + 15, "CONDICIONES COMERCIALES Y VIGENCIA:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(46, $yNotas + 28, "1. Esta cotizacion garantiza precios hasta el {$fechaVenc}. No reserva inventario fisico hasta facturar.", 'F1', 7.5, 0.40, 0.34, 0.28);
    $obsLinea = $observaciones !== '' ? "2. Observaciones: " . mb_strimwidth($observaciones, 0, 92, "...") : "2. Sujeto a disponibilidad de inventario al momento de confirmar la compra en caja.";
    $pdf->texto(46, $yNotas + 40, $obsLinea, 'F1', 7.5, 0.40, 0.34, 0.28);

    // 6. Firmas
    $yFirmas = min($yNotas + 74, 730);
    $pdf->linea(60, $yFirmas, 240, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(95, $yFirmas + 13, "Elaborado por Ventas", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(112, $yFirmas + 23, "HOUSE & ICE", 'F2', 8, 0.65, 0.43, 0.18);

    $pdf->linea(372, $yFirmas, 552, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(405, $yFirmas + 13, "Aceptacion del Cliente", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(435, $yFirmas + 23, "CLIENTE", 'F2', 8, 0.65, 0.43, 0.18);

    // 7. Pie de Página
    $pdf->texto(36, 768, "Documento oficial generado por House & Ice - Sistema Administrativo.", 'F1', 7.5, 0.55, 0.48, 0.42);
    $pdf->textoDerecha(576, 768, "Pagina 1 de 1", 'F1', 7.5, 0.55, 0.48, 0.42);

    return $pdf->compilar();
}
