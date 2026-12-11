<?php
/**
 * ============================================================================
 * Generador de PDF Formato Carta para Consignaciones (Nativo PHP)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/PDF/generador_pdf_consignacion.php
 * ============================================================================
 */

require_once __DIR__ . '/MiniPdfConsignacion.php';

/**
 * Carga la cabecera, detalles, métricas de domicilio y factura de una consignación.
 */
function cargarDatosConsignacionPdf(PDO $pdo, int $consignacionId): ?array
{
    if ($consignacionId <= 0) {
        return null;
    }

    $stCab = $pdo->prepare("
        SELECT c.id, c.numero_consignacion, c.nombre_evento, c.responsable_evento,
               c.estado, c.monto_deposito_garantia, c.es_a_domicilio,
               c.direccion_entrega,
               TO_CHAR(c.fecha_despacho, 'DD/MM/YYYY HH12:MI AM') AS fecha_despacho_fmt,
               TO_CHAR(c.fecha_estimada_retorno, 'DD/MM/YYYY')    AS fecha_retorno_fmt,
               zd.nombre AS zona_nombre,
               p.nombre_razon_social AS cliente_nombre,
               COALESCE(p.documento_identidad, '') AS cliente_doc,
               COALESCE(p.telefono_principal, '')  AS cliente_telefono,
               COALESCE(p.email, '')               AS cliente_email,
               COALESCE(NULLIF(TRIM(ps.nombre_razon_social), ''), u.username, 'Supervisor') AS supervisor_nombre
        FROM ventas.consignaciones c
        JOIN identidad.clientes cl     ON cl.persona_id = c.cliente_id
        JOIN identidad.personas p      ON p.persona_id = cl.persona_id
        LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
        LEFT JOIN seguridad.usuarios u ON u.usuario_id = c.supervisor_id
        LEFT JOIN identidad.personas ps ON ps.persona_id = u.persona_id
        WHERE c.id = ?
        LIMIT 1
    ");
    $stCab->execute([$consignacionId]);
    $cab = $stCab->fetch(PDO::FETCH_ASSOC);
    if (!$cab) {
        return null;
    }

    $esDom = ($cab['es_a_domicilio'] === true || $cab['es_a_domicilio'] === 't' || $cab['es_a_domicilio'] === 1 || $cab['es_a_domicilio'] === '1');
    $cab['es_a_domicilio_bool'] = $esDom;

    $stDet = $pdo->prepare("
        SELECT cd.producto_maestro_id, cd.lote_id,
               cd.cantidad_despachada, cd.cantidad_devuelta, cd.cantidad_consumida,
               cd.precio_pactado_unitario,
               pm.sku,
               COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre,
               CASE WHEN cd.lote_id = 0 THEN 'SIN LOTE' ELSE COALESCE(l.numero_lote, 'LOTE #' || cd.lote_id) END AS numero_lote
        FROM ventas.consignaciones_detalle cd
        JOIN inventario.productos_maestro pm ON pm.id = cd.producto_maestro_id
        LEFT JOIN inventario.lotes l         ON l.id = cd.lote_id
        WHERE cd.consignacion_id = ?
        ORDER BY pm.nombre ASC, cd.lote_id ASC
    ");
    $stDet->execute([$consignacionId]);
    $detalles = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Si es a domicilio, enriquecer con cantidades entregadas / retornadas reales en viajes ENTREGADO
    if ($esDom && !empty($detalles)) {
        $stMet = $pdo->prepare("
            SELECT ced.producto_maestro_id, ced.lote_id,
                   COALESCE(SUM(CASE WHEN ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO' THEN ced.cantidad_entregada ELSE 0 END), 0) AS dom_ent,
                   COALESCE(SUM(CASE WHEN ce.tipo_viaje = 'RETORNO'  AND ce.estado = 'ENTREGADO' THEN ced.cantidad_entregada + ced.cantidad_rota_merma ELSE 0 END), 0) AS dom_ret,
                   COALESCE(SUM(CASE WHEN ce.estado = 'ENTREGADO' THEN ced.cantidad_rota_merma ELSE 0 END), 0) AS dom_merma
            FROM ventas.consignacion_envios ce
            JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id
            WHERE ce.consignacion_id = ?
            GROUP BY ced.producto_maestro_id, ced.lote_id
        ");
        $stMet->execute([$consignacionId]);
        $metMap = [];
        foreach ($stMet->fetchAll(PDO::FETCH_ASSOC) ?: [] as $m) {
            $metMap[((int) $m['producto_maestro_id']) . ':' . ((int) $m['lote_id'])] = $m;
        }
        foreach ($detalles as &$d) {
            $k = ((int) $d['producto_maestro_id']) . ':' . ((int) $d['lote_id']);
            $m = $metMap[$k] ?? ['dom_ent' => 0, 'dom_ret' => 0, 'dom_merma' => 0];
            $d['cant_entregada_real'] = (int) $m['dom_ent'];
            $d['cant_retornada_real'] = (int) $m['dom_ret'];
            $d['cant_merma_real'] = (int) $m['dom_merma'];
            $d['cant_consumida_real'] = max(0, (int) $m['dom_ent'] - (int) $m['dom_ret']);
        }
        unset($d);
    } else {
        foreach ($detalles as &$d) {
            $d['cant_entregada_real'] = (int) $d['cantidad_despachada'];
            $d['cant_retornada_real'] = (int) $d['cantidad_devuelta'];
            $d['cant_merma_real'] = 0;
            $d['cant_consumida_real'] = max(0, (int) $d['cantidad_despachada'] - (int) $d['cantidad_devuelta']);
        }
        unset($d);
    }

    $stFac = $pdo->prepare("
        SELECT f.id, f.numero_factura, f.tipo_ncf, COALESCE(f.ncf, 'S/N') AS ncf,
               f.monto_subtotal, f.monto_impuestos, f.monto_total,
               TO_CHAR(f.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_emision_fmt
        FROM ventas.consignacion_facturas cf
        JOIN ventas.facturas f ON f.id = cf.factura_id
        WHERE cf.consignacion_id = ?
        LIMIT 1
    ");
    $stFac->execute([$consignacionId]);
    $factura = $stFac->fetch(PDO::FETCH_ASSOC) ?: null;

    return [
        'cabecera' => $cab,
        'detalles' => $detalles,
        'factura' => $factura,
    ];
}

/**
 * Genera el binario PDF en formato Carta (Letter) para la Consignación.
 */
function generarPdfConsignacion(array $datos): string
{
    $pdf = new MiniPdfConsignacion();
    $cab = $datos['cabecera'] ?? [];
    $detalles = $datos['detalles'] ?? [];
    $factura = $datos['factura'] ?? null;

    $numCsg = (string) ($cab['numero_consignacion'] ?? 'CSG-S/N');
    $estado = strtoupper((string) ($cab['estado'] ?? 'PENDIENTE'));
    $estadoTxt = str_replace('_', ' ', $estado);
    $esLiquidada = ($estado === 'LIQUIDADA');
    $esDom = !empty($cab['es_a_domicilio_bool']);

    $evento = (string) ($cab['nombre_evento'] ?? 'Evento');
    $responsable = (string) ($cab['responsable_evento'] ?? 'No especificado');
    $clienteNom = (string) ($cab['cliente_nombre'] ?? 'Cliente');
    $clienteDoc = (string) ($cab['cliente_doc'] ?: 'S/D');
    $clienteTel = (string) ($cab['cliente_telefono'] ?: 'No especificado');
    $clienteMail = (string) ($cab['cliente_email'] ?: 'No especificado');
    $supervisor = (string) ($cab['supervisor_nombre'] ?: 'Supervisor');
    $fechaDesp = (string) ($cab['fecha_despacho_fmt'] ?? date('d/m/Y'));
    $fechaRet = (string) ($cab['fecha_retorno_fmt'] ?? '—');
    $fianza = (float) ($cab['monto_deposito_garantia'] ?? 0);

    $zona = trim((string) ($cab['zona_nombre'] ?? ''));
    $direccion = trim((string) ($cab['direccion_entrega'] ?? ''));
    $modalidadTxt = $esDom
        ? ('A DOMICILIO' . ($zona !== '' ? " - Zona: {$zona}" : ''))
        : 'RETIRO EN MOSTRADOR';

    $tituloDoc = $esLiquidada ? 'ACTA DE LIQUIDACION - CONSIGNACION' : 'COMPROBANTE DE CONSIGNACION';

    // 1. Encabezado Superior (Banda Oscura + Línea Dorada)
    $pdf->rectanguloRelleno(36, 34, 540, 56, 0.13, 0.09, 0.07);
    $pdf->rectanguloRelleno(36, 90, 540, 3, 0.65, 0.43, 0.18);

    $pdf->texto(50, 56, "HOUSE & ICE", 'F2', 18, 1, 1, 1);
    $pdf->texto(50, 73, "SISTEMA ADMINISTRATIVO  |  VENTAS Y CONSIGNACIONES", 'F1', 8, 0.85, 0.72, 0.52);

    $pdf->textoDerecha(562, 56, $tituloDoc, 'F2', 11.5, 0.85, 0.72, 0.52);
    $pdf->textoDerecha(562, 73, "{$numCsg}  [{$estadoTxt}]", 'F2', 10, 1, 1, 1);

    // 2. Bloque de Datos del Cliente y del Evento
    $yBloque = 104;
    $altoBloque = $esDom && $direccion !== '' ? 102 : 88;
    $pdf->rectanguloRelleno(36, $yBloque, 540, $altoBloque, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yBloque, 540, $altoBloque, 0.88, 0.82, 0.74, 1.0);

    $pdf->texto(48, $yBloque + 16, "DATOS DEL CLIENTE Y EVENTO:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(48, $yBloque + 31, mb_strimwidth($clienteNom, 0, 44, "..."), 'F2', 10.5, 0.13, 0.09, 0.07);
    $pdf->texto(48, $yBloque + 45, "Documento / RNC: {$clienteDoc}  |  Tel: " . mb_strimwidth($clienteTel, 0, 16, ""), 'F1', 8.2, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 58, "Evento: " . mb_strimwidth($evento, 0, 46, "..."), 'F2', 8.5, 0.22, 0.16, 0.12);
    $pdf->texto(48, $yBloque + 71, "Responsable: " . mb_strimwidth($responsable, 0, 42, "..."), 'F1', 8.2, 0.35, 0.28, 0.22);
    $pdf->texto(48, $yBloque + 83, "Modalidad: " . mb_strimwidth($modalidadTxt, 0, 46, "..."), 'F2', 8.0, 0.65, 0.43, 0.18);
    if ($esDom && $direccion !== '') {
        $pdf->texto(48, $yBloque + 96, "Direccion: " . mb_strimwidth($direccion, 0, 82, "..."), 'F1', 7.8, 0.40, 0.32, 0.25);
    }

    $pdf->texto(355, $yBloque + 16, "DETALLES DE LA CONSIGNACION:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(355, $yBloque + 31, "Despacho: {$fechaDesp}", 'F1', 8.2, 0.25, 0.20, 0.15);
    $pdf->texto(355, $yBloque + 45, "Retorno Est.: {$fechaRet}", 'F2', 8.5, 0.65, 0.43, 0.18);
    $pdf->texto(355, $yBloque + 58, "Autorizo: " . mb_strimwidth($supervisor, 0, 26, "..."), 'F1', 8.2, 0.35, 0.28, 0.22);
    $pdf->texto(355, $yBloque + 71, "Email: " . mb_strimwidth($clienteMail, 0, 28, "..."), 'F1', 8.0, 0.45, 0.38, 0.32);
    if ($factura) {
        $pdf->texto(355, $yBloque + 83, "Factura: {$factura['numero_factura']} ({$factura['ncf']})", 'F2', 8.0, 0.18, 0.48, 0.30);
    }

    // 3. Tabla de Artículos
    $yTabla = $yBloque + $altoBloque + 10;
    $altoCab = 22;

    $pdf->rectanguloRelleno(36, $yTabla, 540, $altoCab, 0.93, 0.88, 0.80);
    $pdf->rectanguloBorde(36, $yTabla, 540, $altoCab, 0.82, 0.74, 0.64, 1.0);

    $pdf->texto(42, $yTabla + 15, "SKU", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->texto(104, $yTabla + 15, "PRODUCTO / LOTE", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(322, $yTabla + 15, "CONTR.", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(364, $yTabla + 15, "ENT.", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(404, $yTabla + 15, "RET.", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(444, $yTabla + 15, "CONS.", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(504, $yTabla + 15, "PRECIO", 'F2', 7.5, 0.25, 0.18, 0.12);
    $pdf->textoDerecha(568, $yTabla + 15, "VALOR BASE", 'F2', 7.5, 0.25, 0.18, 0.12);

    $yFila = $yTabla + $altoCab;
    $altoFila = 22;
    $totContr = 0;
    $totEnt = 0;
    $totRet = 0;
    $totCons = 0;
    $valorContratadoBase = 0.0;
    $valorConsumidoBase = 0.0;

    foreach ($detalles as $idx => $ln) {
        $sku = (string) ($ln['sku'] ?? 'N/A');
        $nombre = (string) ($ln['producto_nombre'] ?? 'Producto');
        $lote = (string) ($ln['numero_lote'] ?? '');
        $contr = (int) ($ln['cantidad_despachada'] ?? 0);
        $ent = (int) ($ln['cant_entregada_real'] ?? 0);
        $ret = (int) ($ln['cant_retornada_real'] ?? 0);
        $cons = (int) ($ln['cant_consumida_real'] ?? 0);
        $precio = (float) ($ln['precio_pactado_unitario'] ?? 0);

        $subBase = $esLiquidada ? round($cons * $precio, 2) : round($contr * $precio, 2);

        $totContr += $contr;
        $totEnt += $ent;
        $totRet += $ret;
        $totCons += $cons;
        $valorContratadoBase += round($contr * $precio, 2);
        $valorConsumidoBase += round($cons * $precio, 2);

        if ($idx % 2 === 1) {
            $pdf->rectanguloRelleno(36, $yFila, 540, $altoFila, 0.98, 0.97, 0.95);
        }
        $pdf->rectanguloBorde(36, $yFila, 540, $altoFila, 0.90, 0.85, 0.78, 0.5);

        $descTxt = $lote !== '' ? "{$nombre} [{$lote}]" : $nombre;
        $pdf->texto(42, $yFila + 14, mb_strimwidth($sku, 0, 11, ""), 'F1', 7.6, 0.40, 0.32, 0.25);
        $pdf->texto(104, $yFila + 14, mb_strimwidth($descTxt, 0, 34, "..."), 'F2', 7.9, 0.15, 0.10, 0.08);
        $pdf->textoDerecha(322, $yFila + 14, (string) $contr, 'F2', 8.0, 0.20, 0.15, 0.10);
        $pdf->textoDerecha(364, $yFila + 14, (string) $ent, 'F1', 8.0, 0.25, 0.20, 0.15);
        $pdf->textoDerecha(404, $yFila + 14, (string) $ret, 'F1', 8.0, 0.18, 0.48, 0.30);
        $pdf->textoDerecha(444, $yFila + 14, (string) $cons, 'F2', 8.0, 0.65, 0.22, 0.18);
        $pdf->textoDerecha(504, $yFila + 14, number_format($precio, 2), 'F1', 7.8, 0.30, 0.25, 0.20);
        $pdf->textoDerecha(568, $yFila + 14, number_format($subBase, 2), 'F2', 8.2, 0.65, 0.43, 0.18);

        $yFila += $altoFila;
        if ($yFila > 555) {
            break;
        }
    }

    // 4. Resumen de Unidades y Totales Financieros
    $yTot = $yFila + 8;

    // Caja Izquierda: Resumen de Unidades
    $pdf->rectanguloRelleno(36, $yTot, 255, 68, 0.98, 0.97, 0.95);
    $pdf->rectanguloBorde(36, $yTot, 255, 68, 0.88, 0.82, 0.74, 0.9);
    $pdf->texto(46, $yTot + 16, "RESUMEN DE MERCANCIA:", 'F2', 8, 0.65, 0.43, 0.18);
    $pdf->texto(46, $yTot + 31, "Total Contratado: {$totContr} uds.   |   Entregado: {$totEnt} uds.", 'F1', 8.2, 0.25, 0.20, 0.15);
    $pdf->texto(46, $yTot + 45, "Total Retornado: {$totRet} uds.    |   Consumido: {$totCons} uds.", 'F1', 8.2, 0.25, 0.20, 0.15);
    $pdf->texto(46, $yTot + 59, "Fianza en Garantia: RD$ " . number_format($fianza, 2), 'F2', 8.5, 0.18, 0.48, 0.30);

    // Caja Derecha: Totales Monetarios
    $pdf->rectanguloRelleno(302, $yTot, 274, 68, 0.96, 0.92, 0.86);
    $pdf->rectanguloBorde(302, $yTot, 274, 68, 0.78, 0.65, 0.48, 1.0);

    if ($factura) {
        $totFac = (float) ($factura['monto_total'] ?? 0);
        $saldo = round($totFac - $fianza, 2);
        $lblSaldo = $saldo >= 0 ? 'SALDO PAGADO / COBRADO:' : 'DEVUELTA DE FIANZA:';
        $pdf->texto(314, $yTot + 16, "SUBTOTAL + IMPUESTOS FACTURA:", 'F1', 8.0, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 16, "RD$ " . number_format($totFac, 2), 'F2', 9.0, 0.20, 0.15, 0.10);
        $pdf->texto(314, $yTot + 34, "FIANZA APLICADA:", 'F1', 8.0, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 34, "- RD$ " . number_format($fianza, 2), 'F2', 8.8, 0.18, 0.48, 0.30);
        $pdf->texto(314, $yTot + 55, $lblSaldo, 'F2', 8.8, 0.20, 0.15, 0.10);
        $pdf->textoDerecha(566, $yTot + 55, "RD$ " . number_format(abs($saldo), 2), 'F2', 11.0, 0.65, 0.43, 0.18);
    } elseif ($esLiquidada) {
        $pdf->texto(314, $yTot + 16, "CONSUMO FACTURADO:", 'F1', 8.2, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 16, "RD$ 0.00 (SIN CONSUMO)", 'F2', 8.5, 0.20, 0.15, 0.10);
        $pdf->texto(314, $yTot + 34, "FIANZA RECIBIDA:", 'F1', 8.2, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 34, "RD$ " . number_format($fianza, 2), 'F2', 8.8, 0.20, 0.15, 0.10);
        $pdf->texto(314, $yTot + 55, "DEVOLUCION DE FIANZA:", 'F2', 8.8, 0.20, 0.15, 0.10);
        $pdf->textoDerecha(566, $yTot + 55, "RD$ " . number_format($fianza, 2), 'F2', 11.0, 0.18, 0.48, 0.30);
    } else {
        $pdf->texto(314, $yTot + 16, "VALOR BASE CONTRATADO:", 'F1', 8.2, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 16, "RD$ " . number_format($valorContratadoBase, 2), 'F2', 9.0, 0.20, 0.15, 0.10);
        $pdf->texto(314, $yTot + 34, "FIANZA EN GARANTIA:", 'F1', 8.2, 0.40, 0.32, 0.25);
        $pdf->textoDerecha(566, $yTot + 34, "RD$ " . number_format($fianza, 2), 'F2', 8.8, 0.18, 0.48, 0.30);
        $pdf->texto(314, $yTot + 55, "NOTA:", 'F2', 8.2, 0.20, 0.15, 0.10);
        $pdf->textoDerecha(566, $yTot + 55, "Se factura solo consumo real + imp.", 'F1', 7.8, 0.50, 0.36, 0.20);
    }

    // 5. Condiciones de Consignación
    $yNotas = $yTot + 78;
    $pdf->rectanguloRelleno(36, $yNotas, 540, 48, 0.99, 0.99, 0.98);
    $pdf->rectanguloBorde(36, $yNotas, 540, 48, 0.88, 0.82, 0.74, 0.75);

    $pdf->texto(46, $yNotas + 14, "CONDICIONES DE ENTREGA Y DEVOLUCION:", 'F2', 7.8, 0.65, 0.43, 0.18);
    $pdf->texto(46, $yNotas + 26, "1. Solo se aceptan en retorno botellas selladas de fabrica, sin abrir y con etiquetas en buen estado antes del {$fechaRet}.", 'F1', 7.3, 0.40, 0.34, 0.28);
    $pdf->texto(46, $yNotas + 38, "2. Al finalizar el evento se liquidara unicamente la mercancia consumida (con impuestos vigentes) aplicando la fianza depositada.", 'F1', 7.3, 0.40, 0.34, 0.28);

    // 6. Líneas de Firma (Entrega y Recepción / Revisión Conforme)
    $yFirmas = min($yNotas + 82, 728);
    $pdf->linea(56, $yFirmas, 246, $yFirmas, 0.55, 0.48, 0.40, 1.0);
    $pdf->texto(92, $yFirmas + 13, "Entregado / Autorizado por", 'F1', 8, 0.45, 0.38, 0.32);
    $pdf->texto(112, $yFirmas + 24, "HOUSE & ICE", 'F2', 8, 0.65, 0.43, 0.18);

    $pdf->linea(366, $yFirmas, 556, $yFirmas, 0.55, 0.48, 0.40, 1.0);
    $pdf->texto(392, $yFirmas + 13, "Recibido y Revisado Conforme", 'F1', 8, 0.45, 0.38, 0.32);
    $pdf->texto(388, $yFirmas + 24, "Nombre, Cedula y Firma (Cliente)", 'F2', 7.6, 0.65, 0.43, 0.18);

    // 7. Pie de Página
    $pdf->texto(36, 768, "Documento oficial generado por House & Ice - Sistema Administrativo.", 'F1', 7.5, 0.55, 0.48, 0.42);
    $pdf->textoDerecha(576, 768, "Pagina 1 de 1", 'F1', 7.5, 0.55, 0.48, 0.42);

    return $pdf->compilar();
}
