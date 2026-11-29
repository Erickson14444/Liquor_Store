<?php
/**
 * ============================================================================
 * Generador de PDF de Comprobante / Volante de Movimiento Bancario (Nativo PHP)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Tesoreria/MovimientosBancarios/PDF/generador_pdf_movimiento.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfMovimientoBancario.php';

function generarPdfMovimientoBancario(array $cab, array $arqueos = []): string
{
    $pdf = new MiniPdfMovimientoBancario();

    $movId      = (int) ($cab['id'] ?? 0);
    $tipo       = strtoupper((string) ($cab['tipo_movimiento'] ?? 'MOVIMIENTO'));
    $monto      = (float) ($cab['monto'] ?? 0);
    $ref        = (string) ($cab['referencia'] ?: 'S/REFERENCIA');
    $concepto   = trim((string) ($cab['concepto'] ?: 'Movimiento bancario registrado'));
    $fechaFmt   = (string) ($cab['fecha_fmt'] ?? date('d/m/Y'));
    $banco      = (string) ($cab['nombre_banco'] ?? 'Banco');
    $numCuenta  = (string) ($cab['numero_cuenta'] ?? '—');
    $tipoCuenta = (string) ($cab['tipo_cuenta'] ?? '');
    $sim        = (string) ($cab['simbolo'] ?: 'RD$');
    $iso        = (string) ($cab['codigo_iso'] ?: 'DOP');
    $usuario    = (string) ($cab['usuario_nombre'] ?? 'Usuario');

    $esSalida = (strpos($tipo, 'SALIDA') !== false || strpos($tipo, 'RETIRO') !== false);

    // 1. Encabezado Superior
    $pdf->rectanguloRelleno(36, 36, 540, 56, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno(36, 92, 540, 3, 0.65, 0.43, 0.18);

    $pdf->texto(50, 58, "HOUSE & ICE", 'F2', 18, 1, 1, 1);
    $pdf->texto(50, 75, "TESORERIA Y BANCOS  |  COMPROBANTE DE MOVIMIENTO", 'F1', 8, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(562, 58, "VOLANTE BANCARIO #{$movId}", 'F2', 12.5, 0.85, 0.72, 0.52);
    $pdf->textoDerecha(562, 75, str_replace('_', ' ', $tipo), 'F2', 10, 1, 1, 1);

    // 2. Bloque de Datos de Cuenta y Operación
    $yBloque = 108;
    $pdf->rectanguloRelleno(36, $yBloque, 540, 82, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yBloque, 540, 82, 0.88, 0.82, 0.74, 1.0);

    $pdf->texto(48, $yBloque + 17, "CUENTA BANCARIA INSTITUCIONAL:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yBloque + 33, mb_strimwidth($banco, 0, 40, "..."), 'F2', 11, 0.13, 0.09, 0.07);
    $pdf->texto(48, $yBloque + 49, "No. Cuenta: {$numCuenta} ({$tipoCuenta})", 'F1', 8.8, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 64, "Moneda: {$iso} ({$sim})", 'F1', 8.5, 0.45, 0.38, 0.32);

    $pdf->texto(345, $yBloque + 17, "DETALLES DEL VOLANTE:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(345, $yBloque + 33, "Fecha: {$fechaFmt}", 'F1', 8.8, 0.25, 0.20, 0.15);
    $pdf->texto(345, $yBloque + 49, "Referencia: " . mb_strimwidth($ref, 0, 26, "..."), 'F2', 8.8, 0.65, 0.43, 0.18);
    $pdf->texto(345, $yBloque + 64, "Registrado por: " . mb_strimwidth($usuario, 0, 24, "..."), 'F1', 8.5, 0.45, 0.38, 0.32);

    // 3. Bloque de Monto y Concepto
    $yConcepto = 202;
    $pdf->rectanguloRelleno(36, $yConcepto, 540, 62, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(36, $yConcepto, 540, 62, 0.78, 0.65, 0.48, 1.0);

    $pdf->texto(48, $yConcepto + 18, "CONCEPTO / DESCRIPCION:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yConcepto + 34, mb_strimwidth($concepto, 0, 62, "..."), 'F1', 8.8, 0.20, 0.15, 0.10);
    if (mb_strlen($concepto) > 62) {
        $pdf->texto(48, $yConcepto + 48, mb_strimwidth(mb_substr($concepto, 62), 0, 62, "..."), 'F1', 8.5, 0.35, 0.28, 0.22);
    }

    $signo = $esSalida ? '-' : '+';
    $rM = $esSalida ? 0.75 : 0.18;
    $gM = $esSalida ? 0.16 : 0.49;
    $bM = $esSalida ? 0.16 : 0.20;
    $pdf->textoDerecha(564, $yConcepto + 22, "MONTO DEL MOVIMIENTO:", 'F2', 7.8, 0.40, 0.32, 0.25);
    $pdf->textoDerecha(564, $yConcepto + 44, "{$signo}{$sim} " . number_format($monto, 2), 'F2', 14, $rM, $gM, $bM);

    // 4. Tabla de Arqueos Respaldados (si es depósito de caja)
    $yActual = $yConcepto + 78;
    if (!empty($arqueos)) {
        $pdf->texto(36, $yActual, "ARQUEOS DE CAJA RESPALDADOS POR ESTE VOLANTE:", 'F2', 8.5, 0.65, 0.43, 0.18);
        $yTabla = $yActual + 10;
        $altoCab = 22;

        $pdf->rectanguloRelleno(36, $yTabla, 540, $altoCab, 0.93, 0.88, 0.80);
        $pdf->rectanguloBorde(36, $yTabla, 540, $altoCab, 0.82, 0.74, 0.64, 1.0);

        $pdf->texto(44, $yTabla + 15, "SESION / CAJA", 'F2', 7.8, 0.25, 0.18, 0.12);
        $pdf->texto(160, $yTabla + 15, "CAJERO", 'F2', 7.8, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(380, $yTabla + 15, "DECLARADO", 'F2', 7.8, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(470, $yTabla + 15, "RETENIDO", 'F2', 7.8, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(566, $yTabla + 15, "DEPOSITADO", 'F2', 7.8, 0.25, 0.18, 0.12);

        $yFila = $yTabla + $altoCab;
        $altoFila = 22;
        foreach ($arqueos as $idx => $a) {
            if ($idx % 2 === 1) {
                $pdf->rectanguloRelleno(36, $yFila, 540, $altoFila, 0.98, 0.97, 0.95);
            }
            $pdf->rectanguloBorde(36, $yFila, 540, $altoFila, 0.90, 0.85, 0.78, 0.5);

            $sesTxt = "#" . (int) $a['sesion_caja_id'] . " - " . mb_strimwidth((string) ($a['nombre_equipo'] ?? ''), 0, 14, "");
            $cajTxt = mb_strimwidth((string) ($a['cajero_nombre'] ?? 'Cajero'), 0, 26, "...");
            $pdf->texto(44, $yFila + 14, $sesTxt, 'F2', 8, 0.15, 0.10, 0.08);
            $pdf->texto(160, $yFila + 14, $cajTxt, 'F1', 8, 0.30, 0.25, 0.20);
            $pdf->textoDerecha(380, $yFila + 14, number_format((float) $a['monto_declarado_cajero'], 2), 'F1', 8.2, 0.30, 0.25, 0.20);
            $pdf->textoDerecha(470, $yFila + 14, number_format((float) $a['monto_retenido_fondo'], 2), 'F1', 8.2, 0.55, 0.35, 0.15);
            $pdf->textoDerecha(566, $yFila + 14, number_format((float) $a['monto_depositado'], 2), 'F2', 8.5, 0.18, 0.49, 0.20);

            $yFila += $altoFila;
            if ($yFila > 610) break;
        }
        $yActual = $yFila + 24;
    } else {
        $pdf->rectanguloRelleno(36, $yActual, 540, 44, 0.99, 0.99, 0.98);
        $pdf->rectanguloBorde(36, $yActual, 540, 44, 0.88, 0.82, 0.74, 0.75);
        $pdf->texto(46, $yActual + 17, "TRAZABILIDAD BANCARIA:", 'F2', 8, 0.65, 0.43, 0.18);
        $pdf->texto(46, $yActual + 31, "Asiento formal registrado en la bitacora de tesoreria.movimientos_bancarios (independiente del arqueo POS).", 'F1', 7.8, 0.40, 0.34, 0.28);
        $yActual += 72;
    }

    // 5. Firmas
    $yFirmas = min($yActual + 40, 725);
    $pdf->linea(60, $yFirmas, 240, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(90, $yFirmas + 13, "Elaborado / Tesoreria", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(112, $yFirmas + 23, "HOUSE & ICE", 'F2', 8, 0.65, 0.43, 0.18);

    $pdf->linea(372, $yFirmas, 552, $yFirmas, 0.65, 0.58, 0.50, 1.0);
    $pdf->texto(398, $yFirmas + 13, "Verificado / Gerencia", 'F1', 8, 0.50, 0.42, 0.36);
    $pdf->texto(422, $yFirmas + 23, "AUDITORIA", 'F2', 8, 0.65, 0.43, 0.18);

    // 6. Pie de Página
    $pdf->texto(36, 768, "Comprobante oficial generado por House & Ice - Sistema Administrativo.", 'F1', 7.5, 0.55, 0.48, 0.42);
    $pdf->textoDerecha(576, 768, "Pagina 1 de 1", 'F1', 7.5, 0.55, 0.48, 0.42);

    return $pdf->compilar();
}
