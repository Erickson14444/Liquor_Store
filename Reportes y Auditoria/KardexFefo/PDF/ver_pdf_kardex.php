<?php
/**
 * Visor / Generador PDF Oficial — Kardex Valorado FEFO e Inventario Total
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/KardexFefo/PDF/ver_pdf_kardex.php
 */

define('MODO_LIBRERIA_KARDEX', true);
require_once __DIR__ . '/../procesar_kardex_fefo.php';
require_once __DIR__ . '/../../FiscalDgii/PDF/MiniPdfLandscape.php';

if (empty($_SESSION['usuario']['usuario_id'])) {
    http_response_code(403);
    echo 'Acceso denegado. Inicie sesión en el sistema.';
    exit;
}

$vista = strtolower(trim((string) ($_GET['vista'] ?? 'inventario')));
if (!in_array($vista, ['inventario', 'kardex', 'fefo'], true)) {
    $vista = 'inventario';
}

try {
    $invData = consultarInventarioConsolidado($pdo, $_GET);
    $kpis = $invData['kpis'];

    $titulos = [
        'inventario' => 'INVENTARIO TOTAL CONSOLIDADO Y VALORIZADO POR PRODUCTO',
        'kardex' => 'LIBRO KARDEX VALORADO DE MOVIMIENTOS',
        'fefo' => 'MATRIZ FEFO - CONTROL DE LOTES Y CADUCIDAD',
    ];

    $subtituloFiltro = '';
    if ($vista === 'kardex') {
        $d = trim((string) ($_GET['fecha_desde'] ?? ''));
        $h = trim((string) ($_GET['fecha_hasta'] ?? ''));
        $subtituloFiltro = ($d || $h) ? "Rango: " . ($d ?: 'Inicio') . " al " . ($h ?: 'Hoy') : "Todo el historial";
    } elseif ($vista === 'fefo') {
        $est = trim((string) ($_GET['estado_fefo'] ?? ''));
        $subtituloFiltro = $est ? "Estado FEFO: {$est}" : "Todos los estados FEFO";
    } else {
        $solo = ((string) ($_GET['solo_con_stock'] ?? '0')) === '1';
        $subtituloFiltro = $solo ? "Solo productos con existencias (> 0)" : "Catalogo completo consolidado";
    }

    $pdf = new MiniPdfLandscape();

    $dibujarEncabezado = function (MiniPdfLandscape $pdf, bool $esPrimera) use ($titulos, $vista, $subtituloFiltro, $kpis): float {
        $pdf->rectanguloRelleno(28, 22, 736, 48, 0.13, 0.09, 0.07);
        $pdf->rectanguloRelleno(28, 70, 736, 3, 0.65, 0.43, 0.18);

        $pdf->texto(40, 42, 'HOUSE & ICE', 'F2', 16, 1, 1, 1);
        $pdf->texto(40, 57, 'KARDEX VALORADO FEFO E INVENTARIO TOTAL  |  ' . $subtituloFiltro, 'F1', 7.6, 0.85, 0.72, 0.52);

        $pdf->textoDerecha(746, 41, $titulos[$vista], 'F2', 9.6, 0.96, 0.85, 0.64);
        $pdf->textoDerecha(746, 57, 'Generado: ' . date('d/m/Y'), 'F1', 7.4, 1, 1, 1);

        if (!$esPrimera) {
            return 84.0;
        }

        // Tarjetas KPI resumen (solo primera página) con ajuste multilínea sin cortes
        $yK = 82.0;
        $cards = [
            ['VALOR INVENTARIO AL COSTO', 'RD$ ' . number_format($kpis['valor_costo_total'], 2), "{$kpis['skus_con_stock']} SKUs con stock | {$kpis['skus_agotados']} agotados", [0.47, 0.29, 0.08]],
            ['VALOR POTENCIAL A VENTA (PVP)', 'RD$ ' . number_format($kpis['valor_venta_total'], 2), 'Margen bruto est.: RD$ ' . number_format($kpis['margen_bruto_est'], 2), [0.18, 0.49, 0.20]],
            ['EXISTENCIAS TOTALES (UDS.)', number_format($kpis['unidades_fisicas']) . ' uds.', number_format($kpis['unidades_disponibles']) . ' disponibles para venta', [0.08, 0.40, 0.75]],
            ['CAPITAL EN RIESGO FEFO (<=30d)', 'RD$ ' . number_format($kpis['valor_riesgo_30d'], 2), "{$kpis['lotes_riesgo_30d']} lote(s) | {$kpis['unidades_riesgo_30d']} unidades", [0.78, 0.16, 0.16]],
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

    $dibujarCabeceraTabla = function (MiniPdfLandscape $pdf, float $y) use ($vista): float {
        $pdf->rectanguloRelleno(28, $y, 736, 20, 0.93, 0.88, 0.80);
        $pdf->rectanguloBorde(28, $y, 736, 20, 0.80, 0.72, 0.62, 0.8);

        if ($vista === 'inventario') {
            $pdf->texto(34, $y + 13, 'SKU / PRODUCTO', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(236, $y + 13, 'ALMACENES', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(420, $y + 13, 'FIS. / DISP.', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(432, $y + 13, 'VENC. FEFO', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(550, $y + 13, 'COSTO PROM.', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(616, $y + 13, 'PVP BASE', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(688, $y + 13, 'VAL. COSTO', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(758, $y + 13, 'VAL. VENTA', 'F2', 7.2, 0.25, 0.18, 0.12);
        } elseif ($vista === 'kardex') {
            $pdf->texto(34, $y + 13, 'FECHA', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->texto(108, $y + 13, 'TIPO / DOC.', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->texto(236, $y + 13, 'PRODUCTO / SKU', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->texto(398, $y + 13, 'LOTE', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(492, $y + 13, 'ENT.', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(532, $y + 13, 'SAL.', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(600, $y + 13, 'COSTO U.', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(674, $y + 13, 'VALOR MOV.', 'F2', 7.1, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(758, $y + 13, 'SALDO UDS/VAL', 'F2', 7.1, 0.25, 0.18, 0.12);
        } else {
            $pdf->texto(34, $y + 13, 'ALMACEN', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(130, $y + 13, 'PRODUCTO / SKU', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(318, $y + 13, 'LOTE', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(410, $y + 13, 'VENCIMIENTO', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->texto(480, $y + 13, 'ESTADO FEFO', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(608, $y + 13, 'FIS. / DISP.', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(680, $y + 13, 'COSTO PROM.', 'F2', 7.2, 0.25, 0.18, 0.12);
            $pdf->textoDerecha(758, $y + 13, 'VALOR LOTE', 'F2', 7.2, 0.25, 0.18, 0.12);
        }
        return $y + 20.0;
    };

    $y = $dibujarEncabezado($pdf, true);
    $y = $dibujarCabeceraTabla($pdf, $y);
    $yMax = 556.0;
    $lineH = 9.0;

    if ($vista === 'inventario') {
        $filas = $invData['items'];
        if (empty($filas)) {
            $pdf->rectanguloBorde(28, $y, 736, 28, 0.88, 0.83, 0.76, 0.6);
            $pdf->textoCentro(396, $y + 17, 'No se encontraron productos con los filtros aplicados.', 'F1', 8.5, 0.45, 0.40, 0.35);
            $y += 30;
        } else {
            foreach ($filas as $i => $it) {
                $almTxt = implode(', ', array_map(fn($a) => "{$a['almacen_nombre']}: {$a['fisico']}", $it['almacenes']));
                if ($almTxt === '') $almTxt = 'Sin stock';

                $nomLineas = $pdf->envolverTexto((string) $it['producto_nombre'], 196.0, 7.2, 'F2');
                $skuLineas = $pdf->envolverTexto($it['sku'] . ' | ' . $it['categoria_nombre'], 196.0, 6.2, 'F1');
                $almLineas = $pdf->envolverTexto($almTxt, 136.0, 6.8, 'F1');

                $totalCol1 = count($nomLineas) + count($skuLineas);
                $maxL = max($totalCol1, count($almLineas));
                $rowH = max(22.0, 9.0 + ($maxL * $lineH));

                if ($y + $rowH > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }
                if ($i % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $rowH, 0.985, 0.975, 0.960);
                }

                $yTxt = $y + 10.5;
                $pdf->textoMultilinea(34, $yTxt, $nomLineas, $lineH, 'F2', 7.2, 0.13, 0.09, 0.07);
                $pdf->textoMultilinea(34, $yTxt + (count($nomLineas) * $lineH), $skuLineas, 8.2, 'F1', 6.2, 0.50, 0.42, 0.34);

                $pdf->textoMultilinea(236, $yTxt, $almLineas, $lineH, 'F1', 6.8, 0.35, 0.26, 0.18);
                $pdf->textoDerecha(420, $yTxt, $it['stock_fisico_total'] . ' / ' . $it['stock_disponible_total'], 'F2', 7.3, 0.13, 0.09, 0.07);
                $pdf->texto(432, $yTxt, $it['proximo_vencimiento'] ?: 'N/A', 'F1', 7.0, 0.30, 0.24, 0.20);

                $pdf->textoDerecha(550, $yTxt, number_format($it['costo_promedio'], 2), 'F1', 7.2, 0.20, 0.16, 0.12);
                $pdf->textoDerecha(616, $yTxt, number_format($it['precio_base_unidad'], 2), 'F1', 7.2, 0.20, 0.16, 0.12);
                $pdf->textoDerecha(688, $yTxt, number_format($it['valor_costo_total'], 2), 'F2', 7.3, 0.47, 0.29, 0.08);
                $pdf->textoDerecha(758, $yTxt, number_format($it['valor_venta_total'], 2), 'F2', 7.3, 0.11, 0.37, 0.13);

                $pdf->linea(28, $y + $rowH, 764, $y + $rowH, 0.92, 0.88, 0.83, 0.4);
                $y += $rowH;
            }
            if ($y + 24 > $yMax) {
                $pdf->nuevaPagina();
                $y = $dibujarEncabezado($pdf, false);
            }
            $pdf->rectanguloRelleno(28, $y + 2, 736, 20, 0.95, 0.91, 0.84);
            $pdf->rectanguloBorde(28, $y + 2, 736, 20, 0.78, 0.65, 0.48, 0.8);
            $pdf->texto(34, $y + 15, 'TOTALES CONSOLIDADOS (' . count($filas) . ' productos)', 'F2', 7.8, 0.13, 0.09, 0.07);
            $pdf->textoDerecha(420, $y + 15, $kpis['unidades_fisicas'] . ' / ' . $kpis['unidades_disponibles'], 'F2', 7.8, 0.13, 0.09, 0.07);
            $pdf->textoDerecha(688, $y + 15, 'RD$ ' . number_format($kpis['valor_costo_total'], 2), 'F2', 7.8, 0.47, 0.29, 0.08);
            $pdf->textoDerecha(758, $y + 15, 'RD$ ' . number_format($kpis['valor_venta_total'], 2), 'F2', 7.8, 0.11, 0.37, 0.13);
        }
    } elseif ($vista === 'kardex') {
        $karData = consultarLibroKardex($pdo, $_GET);
        $movs = $karData['movimientos'];
        $res = $karData['resumen'];

        if (empty($movs)) {
            $pdf->rectanguloBorde(28, $y, 736, 28, 0.88, 0.83, 0.76, 0.6);
            $pdf->textoCentro(396, $y + 17, 'No se encontraron movimientos de Kardex para los filtros seleccionados.', 'F1', 8.5, 0.45, 0.40, 0.35);
            $y += 30;
        } else {
            foreach ($movs as $i => $m) {
                $esEnt = !empty($m['es_entrada']);
                $tipoLineas = $pdf->envolverTexto((string) $m['tipo_movimiento'], 122.0, 6.7, 'F2');
                $docLineas = $pdf->envolverTexto((string) ($m['documento_referencia'] ?? ''), 122.0, 6.2, 'F1');
                $prodLineas = $pdf->envolverTexto((string) $m['producto_nombre'], 156.0, 7.0, 'F2');
                $skuLineas = $pdf->envolverTexto((string) $m['sku'], 156.0, 6.2, 'F1');
                $loteLineas = $pdf->envolverTexto((string) $m['numero_lote'], 66.0, 6.6, 'F1');

                $maxL = max(2, count($tipoLineas) + count($docLineas), count($prodLineas) + count($skuLineas), count($loteLineas));
                $rowH = max(22.0, 9.0 + ($maxL * 8.6));

                if ($y + $rowH > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }
                if ($i % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $rowH, 0.985, 0.975, 0.960);
                }

                $yTxt = $y + 10.0;
                $pdf->texto(34, $yTxt, (string) $m['fecha_fmt'], 'F1', 6.7, 0.20, 0.16, 0.12);
                $pdf->texto(34, $yTxt + 8.6, 'Mov #' . $m['movimiento_id'], 'F1', 6.2, 0.50, 0.42, 0.34);

                $pdf->textoMultilinea(108, $yTxt, $tipoLineas, 8.6, 'F2', 6.7, $esEnt ? 0.11 : 0.72, $esEnt ? 0.37 : 0.11, $esEnt ? 0.13 : 0.11);
                $pdf->textoMultilinea(108, $yTxt + (count($tipoLineas) * 8.6), $docLineas, 8.0, 'F1', 6.2, 0.45, 0.38, 0.32);

                $pdf->textoMultilinea(236, $yTxt, $prodLineas, 8.6, 'F2', 7.0, 0.13, 0.09, 0.07);
                $pdf->textoMultilinea(236, $yTxt + (count($prodLineas) * 8.6), $skuLineas, 8.0, 'F1', 6.2, 0.50, 0.42, 0.34);

                $pdf->textoMultilinea(398, $yTxt, $loteLineas, 8.6, 'F1', 6.6, 0.28, 0.22, 0.18);
                $pdf->textoDerecha(492, $yTxt, $esEnt ? '+' . $m['cantidad_unidades'] : '-', 'F2', 7.2, 0.11, 0.37, 0.13);
                $pdf->textoDerecha(532, $yTxt, !$esEnt ? '-' . $m['cantidad_unidades'] : '-', 'F2', 7.2, 0.72, 0.11, 0.11);
                $pdf->textoDerecha(600, $yTxt, number_format($m['costo_unitario_referencia'], 2), 'F1', 7.1, 0.20, 0.16, 0.12);
                $pdf->textoDerecha(674, $yTxt, number_format($m['valor_movimiento'], 2), 'F2', 7.2, 0.13, 0.09, 0.07);

                $saldoTxt = ($m['saldo_unidades'] !== null) ? ($m['saldo_unidades'] . ' / ' . number_format($m['saldo_valor'], 2)) : '-';
                $pdf->textoDerecha(758, $yTxt, $saldoTxt, 'F1', 6.8, 0.30, 0.24, 0.20);

                $pdf->linea(28, $y + $rowH, 764, $y + $rowH, 0.92, 0.88, 0.83, 0.4);
                $y += $rowH;
            }
            if ($y + 24 > $yMax) {
                $pdf->nuevaPagina();
                $y = $dibujarEncabezado($pdf, false);
            }
            $pdf->rectanguloRelleno(28, $y + 2, 736, 20, 0.95, 0.91, 0.84);
            $pdf->rectanguloBorde(28, $y + 2, 736, 20, 0.78, 0.65, 0.48, 0.8);
            $pdf->texto(34, $y + 15, 'RESUMEN KARDEX (' . $res['total_movimientos'] . ' movs.)', 'F2', 7.6, 0.13, 0.09, 0.07);
            $pdf->textoDerecha(492, $y + 15, '+' . $res['entradas_uds'], 'F2', 7.6, 0.11, 0.37, 0.13);
            $pdf->textoDerecha(532, $y + 15, '-' . $res['salidas_uds'], 'F2', 7.6, 0.72, 0.11, 0.11);
            $pdf->textoDerecha(758, $y + 15, 'Entradas: RD$ ' . number_format($res['entradas_val'], 2) . '  |  Salidas: RD$ ' . number_format($res['salidas_val'], 2), 'F2', 7.2, 0.47, 0.29, 0.08);
        }
    } else {
        $fefoData = consultarMatrizFefo($pdo, $_GET);
        $lotes = $fefoData['lotes'];
        $resF = $fefoData['resumen'];

        if (empty($lotes)) {
            $pdf->rectanguloBorde(28, $y, 736, 28, 0.88, 0.83, 0.76, 0.6);
            $pdf->textoCentro(396, $y + 17, 'No se encontraron lotes en la Matriz FEFO con los filtros aplicados.', 'F1', 8.5, 0.45, 0.40, 0.35);
            $y += 30;
        } else {
            foreach ($lotes as $i => $l) {
                $est = (string) $l['estado_fefo'];
                $colEst = ($est === 'VENCIDO') ? [0.72, 0.11, 0.11] : (($est === 'CRITICO') ? [0.85, 0.32, 0.0] : (($est === 'PROXIMO') ? [0.70, 0.37, 0.04] : [0.11, 0.37, 0.13]));
                $diasTxt = ($l['dias_restantes'] !== null) ? " ({$l['dias_restantes']}d)" : '';

                $almLineas = $pdf->envolverTexto((string) $l['almacen_nombre'], 90.0, 7.1, 'F2');
                $prodLineas = $pdf->envolverTexto((string) $l['producto_nombre'], 182.0, 7.1, 'F2');
                $skuLineas = $pdf->envolverTexto((string) $l['sku'], 182.0, 6.2, 'F1');
                $loteLineas = $pdf->envolverTexto((string) $l['numero_lote'], 86.0, 6.9, 'F2');
                $estLineas = $pdf->envolverTexto($est . $diasTxt, 86.0, 6.9, 'F2');

                $maxL = max(count($almLineas), count($prodLineas) + count($skuLineas), count($loteLineas), count($estLineas));
                $rowH = max(21.0, 9.0 + ($maxL * 8.8));

                if ($y + $rowH > $yMax) {
                    $pdf->nuevaPagina();
                    $y = $dibujarEncabezado($pdf, false);
                    $y = $dibujarCabeceraTabla($pdf, $y);
                }
                if ($i % 2 === 1) {
                    $pdf->rectanguloRelleno(28, $y, 736, $rowH, 0.985, 0.975, 0.960);
                }

                $yTxt = $y + 10.5;
                $pdf->textoMultilinea(34, $yTxt, $almLineas, 8.8, 'F2', 7.1, 0.13, 0.09, 0.07);
                $pdf->textoMultilinea(130, $yTxt, $prodLineas, 8.8, 'F2', 7.1, 0.13, 0.09, 0.07);
                $pdf->textoMultilinea(130, $yTxt + (count($prodLineas) * 8.8), $skuLineas, 8.0, 'F1', 6.2, 0.50, 0.42, 0.34);
                $pdf->textoMultilinea(318, $yTxt, $loteLineas, 8.8, 'F2', 6.9, 0.25, 0.18, 0.12);
                $pdf->texto(410, $yTxt, (string) $l['vencimiento_fmt'], 'F1', 7.1, 0.20, 0.16, 0.12);
                $pdf->textoMultilinea(480, $yTxt, $estLineas, 8.8, 'F2', 6.9, $colEst[0], $colEst[1], $colEst[2]);
                $pdf->textoDerecha(608, $yTxt, $l['stock_fisico_unidades'] . ' / ' . $l['stock_disponible'], 'F2', 7.3, 0.13, 0.09, 0.07);
                $pdf->textoDerecha(680, $yTxt, number_format($l['costo_promedio'], 2), 'F1', 7.2, 0.20, 0.16, 0.12);
                $pdf->textoDerecha(758, $yTxt, number_format($l['valor_lote_costo'], 2), 'F2', 7.4, 0.47, 0.29, 0.08);

                $pdf->linea(28, $y + $rowH, 764, $y + $rowH, 0.92, 0.88, 0.83, 0.4);
                $y += $rowH;
            }
            if ($y + 24 > $yMax) {
                $pdf->nuevaPagina();
                $y = $dibujarEncabezado($pdf, false);
            }
            $pdf->rectanguloRelleno(28, $y + 2, 736, 20, 0.95, 0.91, 0.84);
            $pdf->rectanguloBorde(28, $y + 2, 736, 20, 0.78, 0.65, 0.48, 0.8);
            $pdf->texto(34, $y + 15, 'TOTAL MATRIZ FEFO (' . $resF['total_registros'] . ' lote(s))', 'F2', 7.8, 0.13, 0.09, 0.07);
            $pdf->textoDerecha(608, $y + 15, number_format($resF['total_unidades']) . ' uds.', 'F2', 7.8, 0.13, 0.09, 0.07);
            $pdf->textoDerecha(758, $y + 15, 'RD$ ' . number_format($resF['total_valor_dop'], 2), 'F2', 7.8, 0.47, 0.29, 0.08);
        }
    }

    $pdf->agregarPiesDePagina("House & Ice ERP  |  Kardex Valorado FEFO ({$vista})  |  Documento oficial generado en línea");
    $bytes = $pdf->generar();

    $nombreArchivo = 'Kardex_' . strtoupper($vista) . '_' . date('Ymd_His') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $nombreArchivo . '"');
    header('Content-Length: ' . strlen($bytes));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $bytes;
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Error generando PDF de Kardex Valorado FEFO: ' . $e->getMessage();
    exit;
}
