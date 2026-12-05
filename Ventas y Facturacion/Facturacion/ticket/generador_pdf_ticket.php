<?php
/**
 * ============================================================================
 * Generador de PDF Ticket Térmico 80mm para Factura POS (Nativo PHP)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Facturacion/ticket/generador_pdf_ticket.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfTicket.php';
require_once __DIR__ . '/../../../config/ticket_config_helper.php';

function generarPdfTicketFactura(array $cab, array $detalles, array $pagos = [], ?array $cuponGenerado = null): string
{
    $cfgTicket = obtenerConfiguracionTicket();
    $mostrarCant = !empty($cfgTicket['mostrar_cantidad']);
    $mostrarPUnit = !empty($cfgTicket['mostrar_precio_unit']);
    $mostrarItbis = !empty($cfgTicket['mostrar_itbis_linea']);
    $mostrarImporte = !empty($cfgTicket['mostrar_importe']);
    $mostrarDesgloseImp = !empty($cfgTicket['mostrar_desglose_imp']);
    $mostrarPoliticaB04 = !empty($cfgTicket['mostrar_politica_b04']);
    $lblCant = (string) ($cfgTicket['etiqueta_cantidad'] ?: 'CANT');
    $lblPUnit = (string) ($cfgTicket['etiqueta_precio_unit'] ?: 'P.UNIT');
    $lblItbis = (string) ($cfgTicket['etiqueta_itbis'] ?: 'ITBIS');
    $lblImporte = (string) ($cfgTicket['etiqueta_importe'] ?: 'IMPORTE');
    $lblDesgloseImp = (string) ($cfgTicket['etiqueta_desglose_imp'] ?: 'IMPUESTOS (ITBIS/ISC):');
    $ancho = 226.77; // 80mm en puntos PDF (80 * 72 / 25.4)
    $mIzq = 12.0;
    $mDer = $ancho - 12.0;

    $numLineas = max(1, count($detalles));
    $numPagos  = max(1, count($pagos));
    $altoBase  = 352.0;
    $altoItems = $numLineas * 27.0;
    $altoPagos = $numPagos * 13.0;
    $altoCupon = !empty($cuponGenerado) ? 88.0 : 0.0;
    $altoTotal = max(420.0, $altoBase + $altoItems + $altoPagos + $altoCupon);

    $pdf = new MiniPdfTicket($ancho, $altoTotal);

    $numFac     = (string) ($cab['numero_factura'] ?? 'FAC-S/N');
    $ncf        = (string) ($cab['ncf'] ?? 'SIN NCF');
    $tipoNcf    = strtoupper((string) ($cab['tipo_ncf'] ?? 'B02'));
    $estado     = strtoupper((string) ($cab['estado'] ?? 'EMITIDA'));
    $fechaFmt   = (string) ($cab['fecha_fmt'] ?? date('d/m/Y h:i A'));
    $condPago   = (string) ($cab['condicion_pago'] ?? 'CONTADO');
    $cajaNom    = (string) ($cab['caja_nombre'] ?? 'Caja POS');
    $vendedor   = (string) ($cab['vendedor_nombre'] ?? 'Cajero');
    $clienteNom = (string) ($cab['cliente_nombre'] ?? 'Consumidor Final');
    $clienteDoc = (string) ($cab['cliente_doc'] ?: 'Consumidor Final');
    $sim        = (string) ($cab['simbolo'] ?: 'RD$');

    $montoSub   = (float) ($cab['monto_subtotal'] ?? 0);
    $montoDesc  = (float) ($cab['monto_descuento'] ?? 0);
    $montoImp   = (float) ($cab['monto_impuestos'] ?? 0);
    $montoTotal = (float) ($cab['monto_total'] ?? 0);

    $tituloNcf = ($tipoNcf === 'B01')
        ? 'FACTURA DE CREDITO FISCAL'
        : (($tipoNcf === 'B02') ? 'FACTURA DE CONSUMO FINAL' : "COMPROBANTE ({$tipoNcf})");

    $y = 22.0;

    // 1. Encabezado centrado estilo tirilla térmica (configurable)
    $nomNegocio = (string) ($cfgTicket['nombre_negocio'] ?: 'HOUSE & ICE');
    $rncNegocio = trim((string) ($cfgTicket['rnc_negocio'] ?? ''));
    $dirTelNeg  = trim((string) ($cfgTicket['direccion_telefono'] ?? ''));

    $pdf->textoCentrado($y, $nomNegocio, 'F4', 12, 0, 0, 0);
    $y += 13;
    if ($rncNegocio !== '') {
        $pdf->textoCentrado($y, "RNC: {$rncNegocio}", 'F3', 7.2, 0.2, 0.2, 0.2);
        $y += 10;
    }
    if ($dirTelNeg !== '') {
        $pdf->textoCentrado($y, mb_strimwidth($dirTelNeg, 0, 48, ''), 'F3', 6.8, 0.25, 0.25, 0.25);
        $y += 11;
    }
    $pdf->textoCentrado($y, "*** {$tituloNcf} ***", 'F4', 7.5, 0, 0, 0);
    $y += 8;
    $pdf->lineaPunteada($mIzq, $y, $mDer, $y);
    $y += 12;

    // 2. Metadatos de factura
    $pdf->texto($mIzq, $y, "Factura: {$numFac}", 'F4', 8, 0, 0, 0);
    if ($estado === 'ANULADA') {
        $pdf->textoDerecha($mDer, $y, "[ANULADA]", 'F4', 8, 0.75, 0.1, 0.1);
    }
    $y += 11;
    $pdf->texto($mIzq, $y, "NCF: {$ncf}", 'F4', 8, 0, 0, 0);
    $y += 11;
    $pdf->texto($mIzq, $y, "Fecha: {$fechaFmt}", 'F3', 7.5, 0.15, 0.15, 0.15);
    $y += 10;
    $pdf->texto($mIzq, $y, "Caja: " . mb_strimwidth($cajaNom, 0, 26, ""), 'F3', 7.5, 0.15, 0.15, 0.15);
    $y += 10;
    $pdf->texto($mIzq, $y, "Cajero: " . mb_strimwidth($vendedor, 0, 25, "..."), 'F3', 7.5, 0.15, 0.15, 0.15);
    $y += 10;
    $pdf->texto($mIzq, $y, "Cliente: " . mb_strimwidth($clienteNom, 0, 24, "..."), 'F3', 7.5, 0.1, 0.1, 0.1);
    $y += 10;
    $pdf->texto($mIzq, $y, "RNC/Ced: " . mb_strimwidth($clienteDoc, 0, 24, ""), 'F3', 7.5, 0.15, 0.15, 0.15);
    $y += 8;
    $pdf->lineaPunteada($mIzq, $y, $mDer, $y);
    $y += 11;

    // 3. Cabecera de productos (4 columnas alineadas según configuración)
    $colPUnit = 100.0;
    $colItbis = 154.0;

    $pdf->texto($mIzq, $y, "DESCRIPCION", 'F4', 7.2, 0, 0, 0);
    $y += 9;
    if ($mostrarCant) {
        $pdf->texto($mIzq, $y, $lblCant, 'F4', 7.0, 0.15, 0.15, 0.15);
    }
    if ($mostrarPUnit) {
        $pdf->textoDerecha($colPUnit, $y, $lblPUnit, 'F4', 7.0, 0.15, 0.15, 0.15);
    }
    if ($mostrarItbis) {
        $pdf->textoDerecha($colItbis, $y, $lblItbis, 'F4', 7.0, 0.15, 0.15, 0.15);
    }
    if ($mostrarImporte) {
        $pdf->textoDerecha($mDer, $y, $lblImporte, 'F4', 7.0, 0, 0, 0);
    }
    $y += 5;
    $pdf->linea($mIzq, $y, $mDer, $y, 0.25, 0.25, 0.25, 0.6);
    $y += 10;

    // 4. Filas de productos
    foreach ($detalles as $d) {
        $cant   = (int) ($d['cantidad_presentacion'] ?? 1);
        $nombre = (string) ($d['producto_nombre'] ?? 'Producto');
        $precio = (float) ($d['precio_unitario_his'] ?? 0);
        $desc   = (float) ($d['monto_descuento'] ?? 0);
        $imp    = (float) ($d['monto_impuestos'] ?? 0);
        $tot    = (float) ($d['monto_total'] ?? 0);

        $lineaNom = mb_strimwidth($nombre, 0, 42, "..");
        $pdf->texto($mIzq, $y, $lineaNom, 'F4', 7.2, 0.05, 0.05, 0.05);
        $y += 10;

        if ($mostrarCant) {
            $pdf->texto($mIzq, $y, "{$cant}x", 'F3', 7.0, 0.2, 0.2, 0.2);
        }
        if ($mostrarPUnit) {
            $pdf->textoDerecha($colPUnit, $y, number_format($precio, 2), 'F3', 7.0, 0.2, 0.2, 0.2);
        }
        if ($mostrarItbis) {
            $pdf->textoDerecha($colItbis, $y, number_format($imp, 2), 'F3', 7.0, 0.2, 0.2, 0.2);
        }
        if ($mostrarImporte) {
            $pdf->textoDerecha($mDer, $y, number_format($tot, 2), 'F4', 7.2, 0.05, 0.05, 0.05);
        }
        $y += 10;

        if ($desc > 0) {
            $pdf->texto($mIzq, $y, "  Desc. aplicado: -{$sim} " . number_format($desc, 2), 'F3', 6.5, 0.35, 0.35, 0.35);
            $y += 9;
        }
        $y += 3;
    }

    $pdf->lineaPunteada($mIzq, $y - 3, $mDer, $y - 3);
    $y += 10;

    // 5. Totales
    $pdf->texto($mIzq, $y, "SUBTOTAL:", 'F3', 8, 0.15, 0.15, 0.15);
    $pdf->textoDerecha($mDer, $y, "{$sim} " . number_format($montoSub, 2), 'F3', 8, 0.15, 0.15, 0.15);
    $y += 11;

    if ($montoDesc > 0) {
        $pdf->texto($mIzq, $y, "DESCUENTOS:", 'F3', 8, 0.15, 0.15, 0.15);
        $pdf->textoDerecha($mDer, $y, "-{$sim} " . number_format($montoDesc, 2), 'F3', 8, 0.15, 0.15, 0.15);
        $y += 11;
    }

    if ($mostrarDesgloseImp) {
        $pdf->texto($mIzq, $y, $lblDesgloseImp, 'F3', 8, 0.15, 0.15, 0.15);
        $pdf->textoDerecha($mDer, $y, "{$sim} " . number_format($montoImp, 2), 'F3', 8, 0.15, 0.15, 0.15);
        $y += 14;
    } else {
        $y += 4;
    }

    $pdf->texto($mIzq, $y, "TOTAL A PAGAR:", 'F4', 9.5, 0, 0, 0);
    $pdf->textoDerecha($mDer, $y, "{$sim} " . number_format($montoTotal, 2), 'F4', 9.5, 0, 0, 0);
    $y += 8;
    $pdf->lineaPunteada($mIzq, $y, $mDer, $y);
    $y += 11;

    // 6. Detalle de pago
    $pdf->texto($mIzq, $y, "FORMA DE PAGO ({$condPago}):", 'F4', 7.5, 0, 0, 0);
    $y += 11;
    if (empty($pagos)) {
        $pdf->texto($mIzq, $y, ($condPago === 'CREDITO' ? "Cargo a Cuenta por Cobrar" : "Pago registrado"), 'F3', 7.5, 0.2, 0.2, 0.2);
        $y += 11;
    } else {
        foreach ($pagos as $p) {
            $mCod = (string) ($p['metodo_codigo'] ?? 'PAGO');
            $mPag = (float) ($p['monto_pagado'] ?? 0);
            $mDev = (float) ($p['monto_devuelta'] ?? 0);
            $pdf->texto($mIzq, $y, $mCod . ":", 'F3', 7.5, 0.15, 0.15, 0.15);
            $pdf->textoDerecha($mDer, $y, "{$sim} " . number_format($mPag, 2), 'F3', 7.5, 0.15, 0.15, 0.15);
            $y += 10;
            if ($mDev > 0) {
                $pdf->texto($mIzq, $y, "DEVUELTA / CAMBIO:", 'F4', 7.5, 0, 0, 0);
                $pdf->textoDerecha($mDer, $y, "{$sim} " . number_format($mDev, 2), 'F4', 7.5, 0, 0, 0);
                $y += 10;
            }
        }
    }

    // 7. Bloque Cupón Cashback generado (si existe)
    if (!empty($cuponGenerado) && !empty($cuponGenerado['codigo_cupon'])) {
        $y += 6;
        $pdf->rectanguloPunteado($mIzq, $y, $mDer - $mIzq, 64, 0.15, 0.15, 0.15, 0.9);
        $pdf->textoCentrado($y + 13, "*** CUPON CASHBACK GANADO ***", 'F4', 7.5, 0, 0, 0);
        $pdf->textoCentrado($y + 28, (string) $cuponGenerado['codigo_cupon'], 'F4', 11.5, 0, 0, 0);
        $pdf->textoCentrado($y + 42, "Valor: {$sim} " . number_format((float) ($cuponGenerado['monto_credito'] ?? 0), 2), 'F4', 8.5, 0, 0, 0);
        $pdf->textoCentrado($y + 55, "Valido hasta: " . (string) ($cuponGenerado['vence_fmt'] ?? '—'), 'F3', 7, 0.25, 0.25, 0.25);
        $y += 74;
    }

    // 8. Política de Devoluciones (Nota de Crédito B04) y Pie de Ticket (configurable)
    $y += 6;
    $pdf->lineaPunteada($mIzq, $y, $mDer, $y);
    $y += 12;
    if ($mostrarPoliticaB04) {
        $titPol = trim((string) ($cfgTicket['titulo_politica'] ?? ''));
        if ($titPol !== '') {
            $pdf->textoCentrado($y, $titPol, 'F4', 7, 0.1, 0.1, 0.1);
            $y += 10;
        }
        foreach (['linea_politica_1', 'linea_politica_2', 'linea_politica_3', 'linea_politica_4'] as $kPol) {
            $txtPol = trim((string) ($cfgTicket[$kPol] ?? ''));
            if ($txtPol !== '') {
                $pdf->textoCentrado($y, $txtPol, 'F3', 6.5, 0.25, 0.25, 0.25);
                $y += 9;
            }
        }
        $y += 2;
    }
    $msgVerif = trim((string) ($cfgTicket['mensaje_verificacion'] ?? ''));
    if ($msgVerif !== '') {
        $pdf->textoCentrado($y, $msgVerif, 'F3', 7, 0.25, 0.25, 0.25);
        $y += 11;
    }
    $msgDesp = trim((string) ($cfgTicket['mensaje_despedida'] ?? 'Gracias por su preferencia!'));
    if ($msgDesp !== '') {
        $pdf->textoCentrado($y, $msgDesp, 'F4', 8, 0, 0, 0);
    }

    return $pdf->compilar();
}
