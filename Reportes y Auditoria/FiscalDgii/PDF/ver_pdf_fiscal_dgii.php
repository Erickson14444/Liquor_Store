<?php
/**
 * Visor / Generador PDF Oficial — Reportes Fiscales DGII (607 / 606 / 608)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/FiscalDgii/PDF/ver_pdf_fiscal_dgii.php
 */

define('MODO_LIBRERIA_DGII', true);
require_once __DIR__ . '/../procesar_fiscal_dgii.php';
require_once __DIR__ . '/MiniPdfLandscape.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo 'Acceso denegado. Inicie sesión en el sistema.';
    exit;
}

$formato = trim((string) ($_GET['formato'] ?? '607'));
if (!in_array($formato, ['607', '606', '608'], true)) {
    $formato = '607';
}
$rncEmpresa = trim((string) ($_GET['rnc_empresa'] ?? '131000000')) ?: '131000000';

try {
    $data = generarDatasetsDgii($pdo, $_GET);
    $kpis = $data['kpis'];
    $per = $data['periodo'];
    $ymFmt = substr($per['fecha_desde'], 0, 7);

    $titulos = [
        '607' => 'FORMATO 607 - VENTAS DE BIENES Y SERVICIOS (DOP)',
        '606' => 'FORMATO 606 - COMPRAS, SERVICIOS Y RETENCIONES (DOP)',
        '608' => 'FORMATO 608 - COMPROBANTES FISCALES ANULADOS',
    ];

    $pdf = new MiniPdfLandscape();

    $dibujarEncabezado = function (MiniPdfLandscape $pdf, bool $esPrimera) use ($titulos, $formato, $ymFmt, $per, $rncEmpresa, $kpis): float {
        // Banda superior institucional
        $pdf->rectanguloRelleno(28, 22, 736, 48, 0.13, 0.09, 0.07);
        $pdf->rectanguloRelleno(28, 70, 736, 3, 0.65, 0.43, 0.18);

        $pdf->texto(40, 42, 'HOUSE & ICE', 'F2', 16, 1, 1, 1);
        $pdf->texto(40, 57, 'REPORTES FISCALES DGII (NORMA GENERAL 07-18)  |  RNC EMISOR: ' . $rncEmpresa, 'F1', 7.6, 0.85, 0.72, 0.52);

        $pdf->textoDerecha(746, 41, $titulos[$formato], 'F2', 10.0, 0.96, 0.85, 0.64);
        $pdf->textoDerecha(746, 57, "Periodo: {$ymFmt} ({$per['fecha_desde']} al {$per['fecha_hasta']})  |  Generado: " . date('d/m/Y'), 'F1', 7.4, 1, 1, 1);

        if (!$esPrimera) {
            return 84.0;
        }

        // Tarjetas KPI resumen (solo primera página) con ajuste multilínea sin cortes
        $yK = 82.0;
        $cards = [
            ['607 VENTAS NETAS (BASE)', 'RD$ ' . number_format($kpis['ventas_base_607'], 2), "{$kpis['cant_607']} comprobante(s) | Total c/imp.: RD$ " . number_format($kpis['ventas_netas_607'], 2), [0.18, 0.49, 0.20]],
            ['607 ITBIS + ISC FACTURADO', 'RD$ ' . number_format($kpis['itbis_607'] + $kpis['isc_607'], 2), 'ITBIS: RD$ ' . number_format($kpis['itbis_607'], 2) . ' | ISC: RD$ ' . number_format($kpis['isc_607'], 2), [0.47, 0.29, 0.08]],
            ['606 COMPRAS REPORTABLES', 'RD$ ' . number_format($kpis['compras_606_tot'], 2), "{$kpis['cant_606']} comp. | Bienes: RD$ " . number_format($kpis['compras_bienes'], 2) . " | Serv.: RD$ " . number_format($kpis['compras_serv'], 2), [0.08, 0.40, 0.75]],
            ['606 RETENCIONES / 608 ANUL.', 'RD$ ' . number_format($kpis['ret_total_606'], 2), "ITBIS Ret: RD$ " . number_format($kpis['ret_itbis_606'], 2) . " | ISR: RD$ " . number_format($kpis['ret_isr_606'], 2) . " | {$kpis['cant_608']} anulado(s)", [0.78, 0.16, 0.16]],
        ];

        $cw = 178.0;
        $gap = 8.0;
        $maxSubLineas = 1;
        $subsEnvueltos = [];
        foreach ($cards as $idx => $c) {
            $subsEnvueltos[$idx] = $pdf->envolverTexto($c[2], $cw - 16.0, 6.4, 'F1');
            $maxSubLineas = max($maxSubLineas, count($subsEnvueltos[$idx]));
        }
        $ch = 38.0 + ($maxSubLineas * 8.0);

        foreach ($cards as $idx => $c) {
            $cx = 28.0 + $idx * ($cw + $gap);
            $pdf->rectanguloRelleno($cx, $yK, $cw, $ch, 0.99, 0.98, 0.96);
            $pdf->rectanguloBorde($cx, $yK, $cw, $ch, 0.85, 0.79, 0.70, 0.7);
            $pdf->texto($cx + 8, $yK + 13, $c[0], 'F2', 6.8, $c[3][0], $c[3][1], $c[3][2]);
            $pdf->texto($cx + 8, $yK + 27, $c[1], 'F2', 10.5, $c[3][0], $c[3][1], $c[3][2]);
            $pdf->textoMultilinea($cx + 8, $yK + 38, $subsEnvueltos[$idx], 8.0, 'F1', 6.4, 0.45, 0.40, 0.34);
        }

        return $yK + $ch + 10.0;
    };

    $dibujarCabeceraTabla = function (MiniPdfLandscape $pdf, float $y) use ($formato): float {
        $pdf->rectanguloRelleno(28, $y, 736, 20, 0.93, 0.88, 0.80);
        $pdf->rectanguloBorde(28, $y, 736, 20, 0.80, 0.72, 0.62, 0.8);

        if ($formato === '607') {
            $pdf->texto(34, $y + 13, 'NCF', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(114, $y + 13, 'FECHA', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(166, $y + 13, 'RNC / CEDULA', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(244, $y + 13, 'CLIENTE / DOCUMENTO', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(466, $y + 13, 'BASE NETA', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(530, $y + 13, 'ITBIS', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(588, $y + 13, 'ISC', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(666, $y + 13, 'TOTAL DOP', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(682, $y + 13, 'FORMA PAGO', 'F2', 7.3, 0.25, 0.18, 0.12);
        } elseif ($formato === '606') {
            $pdf->texto(34, $y + 13, 'NCF', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(114, $y + 13, 'FECHA COMP.', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(176, $y + 13, 'PROVEEDOR / RNC', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(368, $y + 13, 'TIPO', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(482, $y + 13, 'BIENES / SERV.', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(556, $y + 13, 'TOTAL DOP', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(618, $y + 13, 'RET. ITBIS', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(676, $y + 13, 'RET. ISR', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(686, $y + 13, 'PAGO', 'F2', 7.3, 0.25, 0.18, 0.12);
        } else {
            $pdf->texto(34, $y + 13, 'NCF ANULADO', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(126, $y + 13, 'FECHA', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(186, $y + 13, 'TIPO ANULACION DGII', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(364, $y + 13, 'FACTURA', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(456, $y + 13, 'CLIENTE', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->texto(586, $y + 13, 'AUTORIZO (PIN)', 'F2', 7.3, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(758, $y + 13, 'MONTO ORIGINAL', 'F2', 7.3, 0.25, 0.18, 0.12);
        }
        return $y + 20.0;
    };

    $y = $dibujarEncabezado($pdf, true);
    $y = $dibujarCabeceraTabla($pdf, $y);
    $yMax = 556.0;
    $lineH = 9.0;

    $rows = ($formato === '606') ? $data['registros_606'] : (($formato === '608') ? $data['registros_608'] : $data['registros_607']);

    if (empty($rows)) {
        $pdf->rectanguloBorde(28, $y, 736, 28, 0.88, 0.83, 0.76, 0.6);
        $pdf->textoCentro(396, $y + 17, "Sin comprobantes registrados para el Formato {$formato} en este periodo.", 'F1', 8.5, 0.48, 0.42, 0.36);
        $y += 28.0;
    } else {
        foreach ($rows as $idx => $r) {
            if ($formato === '607') {
                $esNC = ((int) $r['signo']) < 0;
                $pref = $esNC ? '-' : '';
                $pagos = [];
                if ($r['pag_efectivo'] > 0) $pagos[] = 'Efectivo';
                if ($r['pag_banco'] > 0) $pagos[] = 'Transf/Chq';
                if ($r['pag_tarjeta'] > 0) $pagos[] = 'Tarjeta';
                if ($r['pag_credito'] > 0) $pagos[] = 'Credito';
                if ($r['pag_bono'] > 0) $pagos[] = 'B04';

                $ncfLineas = [(string) $r['ncf']];
                if (!empty($r['ncf_modificado'])) {
                    $ncfLineas[] = 'Mod: ' . $r['ncf_modificado'];
                }
                $rncLineas = $pdf->envolverTexto(($r['rnc_cedula'] ?: 'Consumidor') . " (T{$r['tipo_id']})", 74.0, 7.0, 'F1');
                $cliLineas = $pdf->envolverTexto($r['cliente_nombre'] . ' • ' . $r['documento'], 162.0, 7.2, 'F1');
                $pagLineas = $pdf->envolverTexto(implode(' + ', $pagos) ?: '-', 76.0, 6.9, 'F1');

                $maxL = max(count($ncfLineas), count($rncLineas), count($cliLineas), count($pagLineas));
                $altoFila = max(19.0, 10.0 + ($maxL * $lineH));

                if ($y + $altoFila > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }

                if ($idx % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $altoFila, 0.985, 0.975, 0.96);
                }
                $pdf->rectanguloBorde(28, $y, 736, $altoFila, 0.90, 0.85, 0.78, 0.4);

                $yTxt = $y + 11.5;
                $pdf->texto(34, $yTxt, $ncfLineas[0], 'F2', 7.3, $esNC ? 0.72 : 0.13, $esNC ? 0.11 : 0.35, $esNC ? 0.11 : 0.15);
                if (isset($ncfLineas[1])) {
                    $pdf->texto(34, $yTxt + $lineH, $ncfLineas[1], 'F1', 6.3, 0.48, 0.42, 0.36);
                }
                $pdf->texto(114, $yTxt, (string) $r['fecha_fmt'], 'F1', 7.2, 0.25, 0.20, 0.15);
                $pdf->textoMultilinea(166, $yTxt, $rncLineas, $lineH, 'F1', 7.0, 0.30, 0.25, 0.20);
                $pdf->textoMultilinea(244, $yTxt, $cliLineas, $lineH, 'F1', 7.2, 0.15, 0.10, 0.08);
                $pdf->textoDerecha(466, $yTxt, $pref . number_format((float) $r['monto_facturado'], 2), 'F1', 7.3, 0.20, 0.15, 0.10);
                $pdf->textoDerecha(530, $yTxt, $pref . number_format((float) $r['itbis_facturado'], 2), 'F1', 7.3, 0.20, 0.15, 0.10);
                $pdf->textoDerecha(588, $yTxt, $pref . number_format((float) $r['isc_facturado'], 2), 'F1', 7.3, 0.20, 0.15, 0.10);
                $pdf->textoDerecha(666, $yTxt, $pref . 'RD$ ' . number_format((float) $r['total_dop'], 2), 'F2', 7.4, $esNC ? 0.78 : 0.13, $esNC ? 0.16 : 0.09, $esNC ? 0.16 : 0.07);
                $pdf->textoMultilinea(682, $yTxt, $pagLineas, $lineH, 'F1', 6.9, 0.38, 0.28, 0.16);
            } elseif ($formato === '606') {
                $esServ = ($r['origen_compra'] === 'SERVICIO');
                $bsTxt = $esServ ? ('Serv: ' . number_format((float) $r['monto_servicios_dop'], 2)) : ('Bienes: ' . number_format((float) $r['monto_bienes_dop'], 2));

                $ncfLineas = $pdf->envolverTexto((string) ($r['ncf'] ?: 'SIN NCF'), 76.0, 7.2, 'F2');
                $provLineas = $pdf->envolverTexto($r['proveedor_nombre'] . ' (' . ($r['rnc_cedula'] ?: 'S/RNC') . ')', 186.0, 7.2, 'F1');
                $pagLineas = $pdf->envolverTexto($r['cod_forma_pago_dgii'] . ' - ' . $r['forma_pago_txt'], 74.0, 6.8, 'F1');

                $maxL = max(count($ncfLineas), count($provLineas), count($pagLineas));
                $altoFila = max(19.0, 10.0 + ($maxL * $lineH));

                if ($y + $altoFila > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }

                if ($idx % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $altoFila, 0.985, 0.975, 0.96);
                }
                $pdf->rectanguloBorde(28, $y, 736, $altoFila, 0.90, 0.85, 0.78, 0.4);

                $yTxt = $y + 11.5;
                $pdf->textoMultilinea(34, $yTxt, $ncfLineas, $lineH, 'F2', 7.2, 0.47, 0.29, 0.08);
                $pdf->texto(114, $yTxt, (string) $r['fecha_fmt'], 'F1', 7.2, 0.25, 0.20, 0.15);
                $pdf->textoMultilinea(176, $yTxt, $provLineas, $lineH, 'F1', 7.2, 0.15, 0.10, 0.08);
                $pdf->texto(368, $yTxt, $r['tipo_bienes_servicios'] . ($esServ ? ' SERV' : ' BIEN'), 'F2', 6.9, $esServ ? 0.37 : 0.11, $esServ ? 0.21 : 0.37, $esServ ? 0.69 : 0.13);
                $pdf->textoDerecha(482, $yTxt, $bsTxt, 'F1', 7.1, 0.25, 0.20, 0.15);
                $pdf->textoDerecha(556, $yTxt, 'RD$ ' . number_format((float) $r['monto_total_dop'], 2), 'F2', 7.3, 0.13, 0.09, 0.07);
                $pdf->textoDerecha(618, $yTxt, number_format((float) $r['itbis_retenido_dop'], 2), 'F1', 7.2, $r['itbis_retenido_dop'] > 0 ? 0.78 : 0.45, 0.18, 0.18);
                $pdf->textoDerecha(676, $yTxt, number_format((float) $r['isr_retenido_dop'], 2), 'F1', 7.2, $r['isr_retenido_dop'] > 0 ? 0.78 : 0.45, 0.18, 0.18);
                $pdf->textoMultilinea(686, $yTxt, $pagLineas, $lineH, 'F1', 6.8, 0.35, 0.28, 0.20);
            } else {
                $tipoLineas = $pdf->envolverTexto((string) $r['tipo_anulacion'], 172.0, 7.2, 'F1');
                $facLineas = $pdf->envolverTexto((string) $r['numero_factura'], 86.0, 7.2, 'F2');
                $cliLineas = $pdf->envolverTexto((string) $r['cliente_nombre'], 124.0, 7.2, 'F1');
                $supLineas = $pdf->envolverTexto((string) $r['supervisor_nombre'], 96.0, 7.2, 'F1');

                $maxL = max(count($tipoLineas), count($facLineas), count($cliLineas), count($supLineas));
                $altoFila = max(19.0, 10.0 + ($maxL * $lineH));

                if ($y + $altoFila > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }

                if ($idx % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $altoFila, 0.985, 0.975, 0.96);
                }
                $pdf->rectanguloBorde(28, $y, 736, $altoFila, 0.90, 0.85, 0.78, 0.4);

                $yTxt = $y + 11.5;
                $pdf->texto(34, $yTxt, (string) $r['ncf'], 'F2', 7.4, 0.72, 0.11, 0.11);
                $pdf->texto(126, $yTxt, (string) $r['fecha_fmt'], 'F1', 7.3, 0.25, 0.20, 0.15);
                $pdf->textoMultilinea(186, $yTxt, $tipoLineas, $lineH, 'F1', 7.2, 0.35, 0.22, 0.10);
                $pdf->textoMultilinea(364, $yTxt, $facLineas, $lineH, 'F2', 7.2, 0.15, 0.10, 0.08);
                $pdf->textoMultilinea(456, $yTxt, $cliLineas, $lineH, 'F1', 7.2, 0.15, 0.10, 0.08);
                $pdf->textoMultilinea(586, $yTxt, $supLineas, $lineH, 'F1', 7.2, 0.30, 0.25, 0.20);
                $pdf->textoDerecha(758, $yTxt, 'RD$ ' . number_format((float) $r['monto_anulado_dop'], 2), 'F2', 7.5, 0.78, 0.16, 0.16);
            }

            $y += $altoFila;
        }
    }

    // Fila de Totales
    if ($y + 26 > 568) {
        $pdf->nuevaPagina();
        $y = $dibujarEncabezado($pdf, false);
    }
    $y += 4;
    $pdf->rectanguloRelleno(28, $y, 736, 22, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(28, $y, 736, 22, 0.78, 0.65, 0.48, 0.9);
    if ($formato === '607') {
        $pdf->texto(36, $y + 14, "TOTALES FORMATO 607 ({$kpis['cant_607']} comprobantes):", 'F2', 8.0, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(466, $y + 14, 'RD$ ' . number_format($kpis['ventas_base_607'], 2), 'F2', 7.8, 0.13, 0.09, 0.07);
        $pdf->textoDerecha(530, $y + 14, 'RD$ ' . number_format($kpis['itbis_607'], 2), 'F2', 7.8, 0.13, 0.09, 0.07);
        $pdf->textoDerecha(588, $y + 14, 'RD$ ' . number_format($kpis['isc_607'], 2), 'F2', 7.8, 0.13, 0.09, 0.07);
        $pdf->textoDerecha(666, $y + 14, 'RD$ ' . number_format($kpis['ventas_netas_607'], 2), 'F2', 8.2, 0.65, 0.43, 0.18);
    } elseif ($formato === '606') {
        $pdf->texto(36, $y + 14, "TOTALES FORMATO 606 ({$kpis['cant_606']} comprobantes):", 'F2', 8.0, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(556, $y + 14, 'RD$ ' . number_format($kpis['compras_606_tot'], 2), 'F2', 8.2, 0.65, 0.43, 0.18);
        $pdf->textoDerecha(618, $y + 14, 'RD$ ' . number_format($kpis['ret_itbis_606'], 2), 'F2', 7.8, 0.78, 0.16, 0.16);
        $pdf->textoDerecha(676, $y + 14, 'RD$ ' . number_format($kpis['ret_isr_606'], 2), 'F2', 7.8, 0.78, 0.16, 0.16);
    } else {
        $totAnul = array_sum(array_column($rows, 'monto_anulado_dop'));
        $pdf->texto(36, $y + 14, "TOTALES FORMATO 608 ({$kpis['cant_608']} comprobantes anulados):", 'F2', 8.0, 0.25, 0.18, 0.12);
        $pdf->textoDerecha(758, $y + 14, 'RD$ ' . number_format($totAnul, 2), 'F2', 8.4, 0.78, 0.16, 0.16);
    }

    $pdf->agregarPiesDePagina("House & Ice • Reporte Fiscal DGII Formato {$formato} • Periodo {$ymFmt} • Moneda Base: Pesos Dominicanos (DOP)");

    $bin = $pdf->generar();
    $filename = "DGII_Formato_{$formato}_{$per['periodo_ym']}.pdf";

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($bin));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $bin;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Error al generar PDF Fiscal DGII: ' . $e->getMessage();
    exit;
}
