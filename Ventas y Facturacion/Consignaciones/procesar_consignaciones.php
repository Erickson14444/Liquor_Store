<?php
/**
 * ============================================================================
 * Backend Controlador: Proceso 5 - Consignaciones (Eventos y Bodas)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/procesar_consignaciones.php
 * ============================================================================
 */

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/conexion.php';
if (file_exists(__DIR__ . '/../../config/funciones.php')) {
    require_once __DIR__ . '/../../config/funciones.php';
}
require_once __DIR__ . '/../../config/auditoria_helper.php';

function responderCsg(bool $ok, string $mensaje, array $extra = [], int $httpCode = 200): void
{
    http_response_code($httpCode);
    echo json_encode(array_merge([
        'ok' => $ok,
        'status' => $ok ? 'success' : 'error',
        'mensaje' => $mensaje,
        'message' => $mensaje,
    ], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $usuarioId = requerirSesionActiva(true);
} catch (Throwable $e) {
    responderCsg(false, 'Sesión expirada o no válida.', [], 401);
}

$esAdmin = function_exists('usuarioEsAdministrador') && usuarioEsAdministrador();
$puedeGestionarCsg = $esAdmin || (function_exists('usuarioPuedeAccederConsignaciones') && usuarioPuedeAccederConsignaciones());
$puedeVerSegCsg = $puedeGestionarCsg || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CONSIGNACIONES_SEGUIMIENTO_VER'));
$puedeConfirmarViajeCsg = $puedeGestionarCsg || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CONSIGNACIONES_VIAJES_CONFIRMAR'));
$esSoloChoferCsg = !$puedeGestionarCsg && ($puedeVerSegCsg || $puedeConfirmarViajeCsg);

if (!$puedeGestionarCsg && !$puedeVerSegCsg && !$puedeConfirmarViajeCsg) {
    responderCsg(false, 'No posee permisos para operar en el módulo de Consignaciones.', [], 403);
}

$rawInput = file_get_contents('php://input');
$jsonBody = !empty($rawInput) ? json_decode($rawInput, true) : null;
$datos = is_array($jsonBody) ? array_merge($_GET, $jsonBody) : array_merge($_GET, $_POST);
$accion = trim((string) ($datos['accion'] ?? $_POST['accion'] ?? $_GET['accion'] ?? ''));
$personaId = $_SESSION['usuario']['persona_id'] ?? null;

$choferEmpleadoIdActual = null;
if ($esSoloChoferCsg) {
    $accionesPermitidasChofer = ['obtener_detalle_viaje'];
    if ($puedeConfirmarViajeCsg) {
        $accionesPermitidasChofer[] = 'confirmar_viaje_consignacion';
    }
    if (!in_array($accion, $accionesPermitidasChofer, true)) {
        responderCsg(false, 'Tu rol de Chofer solo permite ver y confirmar tus viajes asignados en Seguimiento.', [], 403);
    }
    if ($pdo && !empty($personaId)) {
        $stEmpCh = $pdo->prepare("SELECT empleado_id FROM identidad.empleados WHERE persona_id = ? LIMIT 1");
        $stEmpCh->execute([$personaId]);
        $choferEmpleadoIdActual = $stEmpCh->fetchColumn() ?: null;
    }
    if (empty($choferEmpleadoIdActual)) {
        responderCsg(false, 'Tu usuario no está vinculado a un perfil de chofer activo.', [], 403);
    }
}

// ============================================================================
// FUNCIONES AUXILIARES (IMPUESTOS DINÁMICOS, BANCOS TRIGGER-SAFE, CAJA)
// ============================================================================

function obtenerImpuestosProductoCsg(PDO $pdo, int $productoId): array
{
    static $cache = [];
    static $fallbackItbis = null;

    if (isset($cache[$productoId])) {
        return $cache[$productoId];
    }

    $st = $pdo->prepare("
        SELECT i.id, i.siglas, i.nombre, i.tipo_calculo, i.tasa_o_monto, i.orden_calculo
        FROM inventario.producto_impuestos pi
        JOIN tesoreria.impuestos i ON i.id = pi.impuesto_id
        WHERE pi.producto_maestro_id = ? AND i.activo = TRUE
        ORDER BY i.orden_calculo ASC, i.id ASC
    ");
    $st->execute([$productoId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    if (empty($rows)) {
        if ($fallbackItbis === null) {
            $fallbackItbis = $pdo->query("
                SELECT id, siglas, nombre, tipo_calculo, tasa_o_monto, orden_calculo
                FROM tesoreria.impuestos
                WHERE activo = TRUE AND UPPER(siglas) LIKE 'ITBIS%'
                ORDER BY id ASC LIMIT 1
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $rows = $fallbackItbis;
    }

    $cache[$productoId] = $rows;
    return $rows;
}

function calcularImpuestosLineaCsg(array $impuestosCfg, float $baseNeta, int $cantidadUnidades): array
{
    $niveles = [];
    foreach ($impuestosCfg as $imp) {
        $ord = (int) ($imp['orden_calculo'] ?? 1);
        $niveles[$ord][] = $imp;
    }
    ksort($niveles);

    $baseAcum = max(0.0, $baseNeta);
    $desglose = [];
    $totalImp = 0.0;

    foreach ($niveles as $impuestosNivel) {
        $sumaNivel = 0.0;
        foreach ($impuestosNivel as $imp) {
            $tipo = strtoupper((string) $imp['tipo_calculo']);
            $tasa = (float) $imp['tasa_o_monto'];
            $base = round($baseAcum, 2);

            $monto = ($tipo === 'MONTO_FIJO')
                ? round($tasa * $cantidadUnidades, 2)
                : round($base * ($tasa / 100.0), 2);

            $desglose[] = [
                'impuesto_id' => (int) $imp['id'],
                'siglas' => $imp['siglas'],
                'nombre' => $imp['nombre'],
                'orden_calculo' => (int) $imp['orden_calculo'],
                'tipo_calculo_aplicado' => $tipo,
                'base_imponible' => $base,
                'tasa_aplicada' => $tasa,
                'monto_impuesto' => $monto,
            ];

            $sumaNivel += $monto;
            $totalImp += $monto;
        }
        $baseAcum = round($baseAcum + $sumaNivel, 2);
    }

    return [
        'total_impuestos' => round($totalImp, 2),
        'desglose' => $desglose,
    ];
}

function obtenerSesionCajaAbiertaCsg(PDO $pdo, string $usuarioId, ?string $personaId, bool $forUpdate = false): ?int
{
    $lock = $forUpdate ? 'FOR UPDATE' : '';
    $st = $pdo->prepare("
        SELECT id FROM ventas.sesiones_caja
        WHERE cajero_id IN (?, ?) AND estado = 'ABIERTA'
        ORDER BY id DESC LIMIT 1
        {$lock}
    ");
    $st->execute([$usuarioId, $personaId ?: $usuarioId]);
    $id = $st->fetchColumn();
    return $id ? (int) $id : null;
}

function columnaEsNullable(PDO $pdo, string $schema, string $tabla, string $columna): bool
{
    $st = $pdo->prepare("
        SELECT is_nullable
        FROM information_schema.columns
        WHERE table_schema = ? AND table_name = ? AND column_name = ?
        LIMIT 1
    ");
    $st->execute([$schema, $tabla, $columna]);
    return strtoupper((string) $st->fetchColumn()) === 'YES';
}

function validarCuentaBancariaDop(PDO $pdo, int $cuentaId): array
{
    $st = $pdo->prepare("
        SELECT cb.id, cb.nombre_banco, cb.numero_cuenta, cb.activa, cb.moneda_id,
               COALESCE(m.codigo_iso, 'DOP') AS codigo_iso,
               COALESCE(m.es_moneda_base, TRUE) AS es_moneda_base
        FROM tesoreria.cuentas_bancarias cb
        LEFT JOIN tesoreria.monedas m ON m.id = cb.moneda_id
        WHERE cb.id = ? LIMIT 1
    ");
    $st->execute([$cuentaId]);
    $cta = $st->fetch(PDO::FETCH_ASSOC);
    if (!$cta || !in_array($cta['activa'], [true, 't', 1, '1'], true)) {
        throw new Exception('La cuenta bancaria seleccionada no existe o está inactiva.');
    }
    $esDop = in_array($cta['es_moneda_base'], [true, 't', 1, '1'], true) || strtoupper((string) $cta['codigo_iso']) === 'DOP';
    if (!$esDop) {
        throw new Exception("La cuenta «{$cta['nombre_banco']}» está en {$cta['codigo_iso']}. Seleccione una cuenta en DOP (RD$).");
    }
    return $cta;
}

function verificarReferenciaBancariaLibre(PDO $pdo, int $cuentaId, string $referencia, string $bancoNombre): void
{
    $st = $pdo->prepare("
        SELECT id, TO_CHAR(fecha_movimiento, 'DD/MM/YYYY') AS fecha_fmt
        FROM tesoreria.movimientos_bancarios
        WHERE cuenta_bancaria_id = ? AND UPPER(TRIM(referencia)) = UPPER(?)
        LIMIT 1
    ");
    $st->execute([$cuentaId, $referencia]);
    if ($dup = $st->fetch(PDO::FETCH_ASSOC)) {
        throw new Exception("La referencia «{$referencia}» ya existe en {$bancoNombre} (Movimiento #{$dup['id']} del {$dup['fecha_fmt']}).");
    }
}

function registrarMovimientoBancarioTriggerSafe(
    PDO $pdo,
    int $cuentaId,
    string $tipoMov,
    float $monto,
    string $referencia,
    string $concepto,
    string $usuarioId,
    ?int $detallePagoId
): void {
    $movExistId = 0;
    if ($detallePagoId !== null) {
        $stBus = $pdo->prepare("
            SELECT id FROM tesoreria.movimientos_bancarios
            WHERE detalle_pago_id = ?
               OR (cuenta_bancaria_id = ? AND UPPER(TRIM(referencia)) = UPPER(?))
            ORDER BY id DESC LIMIT 1
        ");
        $stBus->execute([$detallePagoId, $cuentaId, $referencia]);
        $movExistId = (int) ($stBus->fetchColumn() ?: 0);
    }

    $conceptoTrim = mb_substr($concepto, 0, 255, 'UTF-8');

    if ($movExistId > 0) {
        $pdo->prepare("
            UPDATE tesoreria.movimientos_bancarios
            SET tipo_movimiento  = ?,
                monto            = ?,
                concepto         = ?,
                fecha_movimiento = CURRENT_DATE,
                usuario_id       = ?,
                detalle_pago_id  = ?
            WHERE id = ?
        ")->execute([$tipoMov, $monto, $conceptoTrim, $usuarioId, $detallePagoId, $movExistId]);
    } else {
        $pdo->prepare("
            INSERT INTO tesoreria.movimientos_bancarios (
                cuenta_bancaria_id, tipo_movimiento, monto, referencia,
                concepto, fecha_movimiento, usuario_id, detalle_pago_id
            ) VALUES (?, ?, ?, ?, ?, CURRENT_DATE, ?, ?)
        ")->execute([$cuentaId, $tipoMov, $monto, $referencia, $conceptoTrim, $usuarioId, $detallePagoId]);
    }
}

function esBoolPg($val): bool
{
    return $val === true || $val === 't' || $val === 1 || $val === '1';
}

/**
 * Obtiene métricas logísticas acumuladas por (producto_maestro_id:lote_id) desde ventas.consignacion_envios.
 */
function obtenerMetricasDomicilioPorDetalle(PDO $pdo, int $csgId): array
{
    $st = $pdo->prepare("
        SELECT ce.tipo_viaje, ce.estado,
               ced.producto_maestro_id, ced.lote_id,
               ced.cantidad_enviada, ced.cantidad_entregada, ced.cantidad_rota_merma
        FROM ventas.consignacion_envios ce
        JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id
        WHERE ce.consignacion_id = ?
          AND ce.estado <> 'CANCELADO'
    ");
    $st->execute([$csgId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $mapa = [];
    foreach ($rows as $r) {
        $key = ((int) $r['producto_maestro_id']) . ':' . ((int) $r['lote_id']);
        if (!isset($mapa[$key])) {
            $mapa[$key] = [
                'despacho_en_ruta' => 0,
                'despacho_entregado' => 0,
                'despacho_merma' => 0,
                'retorno_en_ruta' => 0,
                'retorno_sano' => 0,
                'retorno_merma' => 0,
            ];
        }
        $tipo = strtoupper((string) $r['tipo_viaje']);
        $est = strtoupper((string) $r['estado']);
        $env = (int) $r['cantidad_enviada'];
        $ent = (int) $r['cantidad_entregada'];
        $mer = (int) $r['cantidad_rota_merma'];

        if ($tipo === 'DESPACHO') {
            if (in_array($est, ['PROGRAMADO', 'EN_RUTA'], true)) {
                $mapa[$key]['despacho_en_ruta'] += $env;
            } elseif ($est === 'ENTREGADO') {
                $mapa[$key]['despacho_entregado'] += $ent;
                $mapa[$key]['despacho_merma'] += $mer;
            }
        } elseif ($tipo === 'RETORNO') {
            if (in_array($est, ['PROGRAMADO', 'EN_RUTA'], true)) {
                $mapa[$key]['retorno_en_ruta'] += $env;
            } elseif ($est === 'ENTREGADO') {
                $mapa[$key]['retorno_sano'] += $ent;
                $mapa[$key]['retorno_merma'] += $mer;
            }
        }
    }

    return $mapa;
}

/**
 * Calcula totales fiscales dinámicos (consolidados por producto_maestro_id) a partir de las líneas de consignación.
 * Si $esDomicilio = true, cobra exclusivamente (total entregado sano al cliente - total retornado), excluyendo mermas en ruta.
 */
function calcularResumenFiscalConsignacion(PDO $pdo, array $detalles, bool $esDomicilio = false, array $metricasDom = []): array
{
    $porProducto = [];
    $totalDesp = 0;
    $totalEntCliente = 0;
    $totalMermaRuta = 0;
    $totalDev = 0;
    $totalRetSano = 0;
    $totalCons = 0;

    foreach ($detalles as $d) {
        $pmId = (int) $d['producto_maestro_id'];
        $loteId = (int) $d['lote_id'];
        $desp = (int) $d['cantidad_despachada'];
        $prec = round((float) $d['precio_pactado_unitario'], 2);
        $cost = round((float) ($d['costo_promedio'] ?? 0), 2);

        if ($esDomicilio) {
            $m = $metricasDom[$pmId . ':' . $loteId] ?? [
                'despacho_entregado' => 0,
                'despacho_merma' => 0,
                'retorno_sano' => 0,
                'retorno_merma' => 0,
            ];
            $ent = (int) $m['despacho_entregado'];
            $retSano = (int) $m['retorno_sano'];
            $dev = $retSano + (int) $m['retorno_merma'];
            $merma = (int) $m['despacho_merma'] + (int) $m['retorno_merma'];
            $cons = max(0, $ent - $dev);

            $totalEntCliente += $ent;
            $totalMermaRuta += $merma;
            $totalRetSano += $retSano;
        } else {
            $dev = (int) $d['cantidad_devuelta'];
            $cons = max(0, $desp - $dev);
            $totalEntCliente += $desp;
            $totalRetSano += $dev;
        }

        $totalDesp += $desp;
        $totalDev += $dev;
        $totalCons += $cons;

        if ($cons <= 0) {
            continue;
        }

        $subLinea = round($cons * $prec, 2);
        if (!isset($porProducto[$pmId])) {
            $porProducto[$pmId] = [
                'producto_maestro_id' => $pmId,
                'cantidad_unidades' => $cons,
                'monto_subtotal' => $subLinea,
                'costo_unitario_hist' => $cost,
                'precio_unitario_his' => $prec,
            ];
        } else {
            $porProducto[$pmId]['cantidad_unidades'] += $cons;
            $porProducto[$pmId]['monto_subtotal'] = round($porProducto[$pmId]['monto_subtotal'] + $subLinea, 2);
            $porProducto[$pmId]['precio_unitario_his'] = round(
                $porProducto[$pmId]['monto_subtotal'] / max(1, $porProducto[$pmId]['cantidad_unidades']),
                2
            );
        }
    }

    $subtotalTotal = 0.00;
    $impuestosTotal = 0.00;
    $resumenImpuestos = [];
    $lineasFactura = [];

    foreach ($porProducto as $pmId => $ln) {
        $impCfg = obtenerImpuestosProductoCsg($pdo, $pmId);
        $resImp = calcularImpuestosLineaCsg($impCfg, $ln['monto_subtotal'], $ln['cantidad_unidades']);

        $ln['monto_impuestos'] = $resImp['total_impuestos'];
        $ln['impuestos_detalle'] = $resImp['desglose'];
        $ln['monto_total'] = round($ln['monto_subtotal'] + $resImp['total_impuestos'], 2);

        $subtotalTotal = round($subtotalTotal + $ln['monto_subtotal'], 2);
        $impuestosTotal = round($impuestosTotal + $resImp['total_impuestos'], 2);

        foreach ($resImp['desglose'] as $di) {
            $sig = $di['siglas'];
            if (!isset($resumenImpuestos[$sig])) {
                $resumenImpuestos[$sig] = ['siglas' => $sig, 'nombre' => $di['nombre'], 'monto' => 0.00];
            }
            $resumenImpuestos[$sig]['monto'] = round($resumenImpuestos[$sig]['monto'] + $di['monto_impuesto'], 2);
        }

        $lineasFactura[] = $ln;
    }

    return [
        'es_a_domicilio' => $esDomicilio,
        'botellas_despachadas' => $totalDesp,
        'botellas_entregadas_cliente' => $totalEntCliente,
        'botellas_merma_ruta' => $totalMermaRuta,
        'botellas_devueltas' => $totalDev,
        'botellas_retornadas_sanas' => $totalRetSano,
        'botellas_consumidas' => $totalCons,
        'subtotal_consumo' => $subtotalTotal,
        'impuestos_consumo' => $impuestosTotal,
        'total_facturar' => round($subtotalTotal + $impuestosTotal, 2),
        'resumen_impuestos' => array_values($resumenImpuestos),
        'lineas_factura' => $lineasFactura,
    ];
}

/**
 * Detecta el almacén de origen de una consignación (columna almacen_id -> auditoría -> inventario_stock comprometido).
 */
function detectarAlmacenOrigenConsignacion(PDO $pdo, array $csg, array $detalles): int
{
    if (!empty($csg['almacen_id'])) {
        return (int) $csg['almacen_id'];
    }

    $enTx = $pdo->inTransaction();
    try {
        if ($enTx) {
            $pdo->exec('SAVEPOINT sp_det_almacen_aud');
        }
        $stAud = $pdo->prepare("
            SELECT (datos_nuevos->>'almacen_id')::int
            FROM seguridad.auditoria
            WHERE accion = 'CREAR_CONSIGNACION'
              AND (datos_nuevos->>'consignacion_id')::int = ?
            ORDER BY auditoria_id DESC LIMIT 1
        ");
        $stAud->execute([(int) $csg['id']]);
        $almAud = (int) ($stAud->fetchColumn() ?: 0);
        if ($enTx) {
            $pdo->exec('RELEASE SAVEPOINT sp_det_almacen_aud');
        }
        if ($almAud > 0) {
            return $almAud;
        }
    } catch (Throwable $e) {
        if ($enTx) {
            try {
                $pdo->exec('ROLLBACK TO SAVEPOINT sp_det_almacen_aud');
            } catch (Throwable $_) {
            }
        }
    }

    if (!empty($detalles)) {
        $d0 = $detalles[0];
        $stStk = $pdo->prepare("
            SELECT almacen_id FROM inventario.inventario_stock
            WHERE producto_maestro_id = ? AND lote_id = ? AND stock_comprometido >= ?
            ORDER BY almacen_id ASC LIMIT 1
        ");
        $stStk->execute([(int) $d0['producto_maestro_id'], (int) $d0['lote_id'], (int) $d0['cantidad_despachada']]);
        $almStk = (int) ($stStk->fetchColumn() ?: 0);
        if ($almStk > 0) {
            return $almStk;
        }
    }

    return (int) ($pdo->query("SELECT id FROM inventario.almacenes WHERE activo = TRUE ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 1);
}

try {
    if (!$pdo) {
        throw new Exception('No hay conexión activa con PostgreSQL.');
    }

    switch ($accion) {

        // ====================================================================
        // 1. BUSCADOR DE PRODUCTOS CON STOCK DISPONIBLE Y LOTES FEFO
        // ====================================================================
        case 'buscar_productos':
            $termino = trim((string) ($datos['termino'] ?? ''));
            $almacenId = (int) ($datos['almacen_id'] ?? 1);

            $params = [$almacenId];
            $where = ['pm.id > 0'];

            if ($termino !== '') {
                $like = "%{$termino}%";
                $where[] = "(
                    pm.nombre ILIKE ? OR pm.sku ILIKE ?
                    OR EXISTS (
                        SELECT 1 FROM inventario.producto_codigos_barra pcb
                        WHERE pcb.producto_maestro_id = pm.id AND pcb.codigo_barra ILIKE ?
                    )
                )";
                array_push($params, $like, $like, $like);
            }

            $sql = "
                SELECT pm.id, pm.sku,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS nombre,
                       pm.precio_base_unidad,
                       COALESCE(SUM(ist.stock_fisico_unidades), 0) AS stock_fisico,
                       COALESCE(SUM(ist.stock_comprometido), 0) AS stock_comprometido,
                       COALESCE(SUM(ist.stock_fisico_unidades - ist.stock_comprometido), 0) AS stock_disponible
                FROM inventario.productos_maestro pm
                LEFT JOIN inventario.inventario_stock ist
                       ON ist.producto_maestro_id = pm.id AND ist.almacen_id = ?
                WHERE " . implode(' AND ', $where) . "
                GROUP BY pm.id, pm.sku, pm.nombre, pm.precio_base_unidad
                HAVING COALESCE(SUM(ist.stock_fisico_unidades - ist.stock_comprometido), 0) > 0
                ORDER BY pm.nombre ASC
                LIMIT 40
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $productos = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $stmtLotes = $pdo->prepare("
                SELECT ist.lote_id,
                       CASE WHEN ist.lote_id = 0 THEN 'SIN LOTE (GENÉRICO)' ELSE COALESCE(l.numero_lote, 'LOTE #' || ist.lote_id) END AS numero_lote,
                       l.fecha_vencimiento,
                       ist.stock_fisico_unidades,
                       ist.stock_comprometido,
                       (ist.stock_fisico_unidades - ist.stock_comprometido) AS disponible
                FROM inventario.inventario_stock ist
                JOIN inventario.lotes l ON l.id = ist.lote_id
                WHERE ist.producto_maestro_id = ?
                  AND ist.almacen_id = ?
                  AND (ist.stock_fisico_unidades - ist.stock_comprometido) > 0
                ORDER BY CASE WHEN ist.lote_id = 0 THEN 1 ELSE 0 END, l.fecha_vencimiento ASC
            ");

            $stmtPresCsg = $pdo->prepare("
                SELECT descripcion_presentacion, factor_multiplicador, precio_venta_presentacion
                FROM inventario.producto_codigos_barra
                WHERE producto_maestro_id = ? AND factor_multiplicador > 0
                ORDER BY factor_multiplicador ASC, id ASC
            ");

            foreach ($productos as &$p) {
                $p['id'] = (int) $p['id'];
                $p['precio_base_unidad'] = round((float) $p['precio_base_unidad'], 2);
                $p['stock_fisico'] = (int) $p['stock_fisico'];
                $p['stock_comprometido'] = (int) $p['stock_comprometido'];
                $p['stock_disponible'] = (int) $p['stock_disponible'];

                $stmtLotes->execute([$p['id'], $almacenId]);
                $p['lotes'] = $stmtLotes->fetchAll(PDO::FETCH_ASSOC) ?: [];

                $stmtPresCsg->execute([$p['id']]);
                $presRows = $stmtPresCsg->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $listaPres = [];
                $vistosPres = [];
                $tieneBase = false;
                foreach ($presRows as $pr) {
                    $fac = max(1, (int) $pr['factor_multiplicador']);
                    if ($fac === 1) $tieneBase = true;
                    $desc = trim((string) ($pr['descripcion_presentacion'] ?? ''));
                    if ($desc === '') $desc = $fac === 1 ? 'Unidad' : "Paquete x{$fac}";
                    $yaTieneFac = (bool) preg_match('/x\s*' . $fac . '\b/i', $desc);
                    $etiq = ($yaTieneFac || $fac === 1)
                        ? ($fac === 1 && stripos($desc, 'unidad') === false ? "{$desc} (x1)" : ($fac === 1 ? 'Unidad (x1)' : $desc))
                        : "{$desc} (x{$fac})";
                    $dk = $fac . '|' . mb_strtolower($etiq, 'UTF-8');
                    if (!isset($vistosPres[$dk])) {
                        $vistosPres[$dk] = true;
                        $listaPres[] = [
                            'nombre' => $etiq,
                            'nombre_corto' => $fac === 1 ? 'Ud' : $desc,
                            'factor' => $fac,
                            'precio_venta' => round((float) ($pr['precio_venta_presentacion'] ?? 0), 2),
                        ];
                    }
                }
                if (!$tieneBase) {
                    array_unshift($listaPres, [
                        'nombre' => 'Unidad (x1)',
                        'nombre_corto' => 'Ud',
                        'factor' => 1,
                        'precio_venta' => $p['precio_base_unidad'],
                    ]);
                }
                $p['presentaciones'] = $listaPres;
            }
            unset($p);

            responderCsg(true, 'OK', ['data' => $productos]);
            break;

        // ====================================================================
        // 2. FASE 1: CREAR CONSIGNACIÓN, FIANZA Y RESERVAR STOCK COMPROMETIDO
        // ====================================================================
        case 'crear_consignacion':
            $clienteId = trim((string) ($datos['cliente_id'] ?? ''));
            $nombreEvento = trim((string) ($datos['nombre_evento'] ?? ''));
            $responsableEvento = trim((string) ($datos['responsable_evento'] ?? ''));
            $fechaRetorno = trim((string) ($datos['fecha_estimada_retorno'] ?? ''));
            $almacenId = (int) ($datos['almacen_id'] ?? 1);
            $montoGarantia = round((float) ($datos['monto_deposito_garantia'] ?? 0), 2);
            $metodoGarantiaId = (int) ($datos['metodo_garantia_id'] ?? 0);
            $fianzaDatos = is_array($datos['fianza_datos'] ?? null) ? $datos['fianza_datos'] : [];
            $items = is_array($datos['items'] ?? null) ? $datos['items'] : [];
            $supervisorId = trim((string) ($datos['supervisor_id'] ?? ''));
            $pinAutorizacion = trim((string) ($datos['pin_autorizacion'] ?? ''));
            $esADomicilio = !empty($datos['es_a_domicilio']);
            $zonaId = !empty($datos['zona_id']) ? (int) $datos['zona_id'] : null;
            $direccionEntrega = trim((string) ($datos['direccion_entrega'] ?? ''));

            if ($clienteId === '')
                throw new Exception('Debe seleccionar un cliente registrado para la consignación.');
            if ($nombreEvento === '')
                throw new Exception('Debe especificar el nombre del evento.');
            if ($responsableEvento === '')
                throw new Exception('Debe especificar el responsable del evento.');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaRetorno) || $fechaRetorno < date('Y-m-d')) {
                throw new Exception('La fecha estimada de retorno debe ser igual o posterior a hoy.');
            }
            if ($montoGarantia < 0)
                throw new Exception('El monto de depósito de garantía no puede ser negativo.');
            if (empty($items))
                throw new Exception('Debe incluir al menos un artículo para el despacho.');

            $zonaNombreLog = null;
            if ($esADomicilio) {
                if (!$zonaId || $zonaId <= 0) {
                    throw new Exception('Para una consignación a domicilio debe seleccionar la Zona de Envío.');
                }
                if ($direccionEntrega === '') {
                    throw new Exception('Para una consignación a domicilio debe ingresar la Dirección de Entrega.');
                }
                $stZona = $pdo->prepare("SELECT id, nombre FROM ventas.zonas_delivery WHERE id = ? AND activa = TRUE LIMIT 1");
                $stZona->execute([$zonaId]);
                $zRow = $stZona->fetch(PDO::FETCH_ASSOC);
                if (!$zRow) {
                    throw new Exception('La Zona de Envío seleccionada no existe o está inactiva.');
                }
                $zonaNombreLog = $zRow['nombre'];
            } else {
                $zonaId = null;
                $direccionEntrega = null;
            }

            // Validar cliente real (no Consumidor Final CLI-000)
            $stCli = $pdo->prepare("
                SELECT c.persona_id, c.codigo_cliente, p.nombre_razon_social
                FROM identidad.clientes c
                JOIN identidad.personas p ON p.persona_id = c.persona_id
                WHERE c.persona_id = ? LIMIT 1
            ");
            $stCli->execute([$clienteId]);
            $cliRow = $stCli->fetch(PDO::FETCH_ASSOC);
            if (!$cliRow || $cliRow['codigo_cliente'] === 'CLI-000') {
                throw new Exception('Las consignaciones requieren un cliente formal registrado (no Consumidor Final).');
            }
            $clienteNombre = (string) $cliRow['nombre_razon_social'];

            // Validar PIN del supervisor
            $supValido = validarPinSupervisor($pdo, $supervisorId, $pinAutorizacion);
            $supervisorIdValido = $supValido['usuario_id'];

            // Consolidar ítems por (producto_maestro_id, lote_id) y ordenarlos para evitar deadlocks
            $itemsAgrupados = [];
            foreach ($items as $it) {
                $pmId = (int) ($it['producto_maestro_id'] ?? 0);
                $loteId = (int) ($it['lote_id'] ?? 0);
                $factor = max(1, (int) ($it['factor_multiplicador'] ?? 1));
                $cantPres = isset($it['cantidad_presentacion']) ? (float) $it['cantidad_presentacion'] : (float) ($it['cantidad_despachada'] ?? 0);
                $cantBase = isset($it['cantidad_despachada']) ? (int) round((float) $it['cantidad_despachada']) : (int) round($cantPres * $factor);
                $precioBase = round((float) ($it['precio_pactado_unitario'] ?? 0), 4);
                $presNombre = trim((string) ($it['presentacion_usada'] ?? 'Unidad (x1)')) ?: 'Unidad (x1)';

                if ($pmId <= 0 || $cantBase <= 0 || $cantPres <= 0 || $precioBase < 0) {
                    throw new Exception('Datos de artículo inválidos en el listado de despacho.');
                }

                $subLinea = isset($it['subtotal_linea']) && (float) $it['subtotal_linea'] >= 0
                    ? round((float) $it['subtotal_linea'], 2)
                    : round($cantBase * $precioBase, 2);

                $key = $pmId . ':' . $loteId;
                if (!isset($itemsAgrupados[$key])) {
                    $itemsAgrupados[$key] = [
                        'producto_maestro_id' => $pmId,
                        'lote_id' => $loteId,
                        'cantidad_despachada' => 0,
                        'subtotal_acum' => 0.0,
                        'presentaciones' => [],
                    ];
                }
                $itemsAgrupados[$key]['cantidad_despachada'] += $cantBase;
                $itemsAgrupados[$key]['subtotal_acum'] += $subLinea;
                $itemsAgrupados[$key]['presentaciones'][] = [
                    'nombre' => $presNombre,
                    'cantidad' => $cantPres,
                ];
            }

            $itemsConsolidados = [];
            foreach ($itemsAgrupados as $ag) {
                $udsTot = (int) $ag['cantidad_despachada'];
                $precioPond = round($ag['subtotal_acum'] / max(1, $udsTot), 2);
                if (count($ag['presentaciones']) === 1) {
                    $presFinal = mb_substr($ag['presentaciones'][0]['nombre'], 0, 50, 'UTF-8');
                    $cantPresFinal = round((float) $ag['presentaciones'][0]['cantidad'], 2);
                } else {
                    $partes = array_map(static function (array $p): string {
                        $c = (floor($p['cantidad']) == $p['cantidad']) ? (string) (int) $p['cantidad'] : (string) $p['cantidad'];
                        return "{$c} {$p['nombre']}";
                    }, $ag['presentaciones']);
                    $presFinal = mb_substr(implode(' + ', $partes), 0, 50, 'UTF-8');
                    $cantPresFinal = (float) $udsTot;
                }
                $itemsConsolidados[] = [
                    'producto_maestro_id' => $ag['producto_maestro_id'],
                    'lote_id' => $ag['lote_id'],
                    'cantidad_despachada' => $udsTot,
                    'precio_pactado_unitario' => $precioPond,
                    'presentacion_usada' => $presFinal,
                    'cantidad_presentacion' => $cantPresFinal,
                ];
            }
            usort($itemsConsolidados, fn($a, $b) => [$a['producto_maestro_id'], $a['lote_id']] <=> [$b['producto_maestro_id'], $b['lote_id']]);

            // Validar método de fianza si montoGarantia > 0
            $codMetodoFianza = '';
            $ctaFianzaRow = null;
            if ($montoGarantia > 0) {
                $stMp = $pdo->prepare("SELECT id, codigo, descripcion FROM ventas.metodos_pago WHERE id = ? AND activo = TRUE LIMIT 1");
                $stMp->execute([$metodoGarantiaId]);
                $mpRow = $stMp->fetch(PDO::FETCH_ASSOC);
                if (!$mpRow) {
                    throw new Exception('Método de pago de fianza no válido o inactivo.');
                }
                $codMetodoFianza = strtoupper((string) $mpRow['codigo']);
                if (!in_array($codMetodoFianza, ['EFECTIVO', 'TARJETA', 'TRANSFERENCIA', 'CHEQUE'], true)) {
                    throw new Exception("El método '{$codMetodoFianza}' no está permitido para recibir fianza de garantía.");
                }

                if ($codMetodoFianza === 'TRANSFERENCIA') {
                    $ctaId = (int) ($fianzaDatos['cuenta_bancaria_id'] ?? 0);
                    $refTrf = trim((string) ($fianzaDatos['numero_referencia'] ?? ''));
                    if ($ctaId <= 0 || $refTrf === '') {
                        throw new Exception('Para fianza por Transferencia debe seleccionar la cuenta bancaria DOP e indicar el número de referencia.');
                    }
                    $ctaFianzaRow = validarCuentaBancariaDop($pdo, $ctaId);
                    verificarReferenciaBancariaLibre($pdo, $ctaId, $refTrf, $ctaFianzaRow['nombre_banco']);
                } elseif ($codMetodoFianza === 'TARJETA') {
                    $ult4 = preg_replace('/\D/', '', (string) ($fianzaDatos['ultimos_4'] ?? ''));
                    $aut = trim((string) ($fianzaDatos['numero_autorizacion'] ?? ''));
                    if (strlen($ult4) !== 4 || $aut === '') {
                        throw new Exception('Para fianza con Tarjeta debe ingresar los últimos 4 dígitos y el N° de autorización del Verifone.');
                    }
                } elseif ($codMetodoFianza === 'CHEQUE') {
                    $numCh = trim((string) ($fianzaDatos['numero_cheque'] ?? ''));
                    $banCh = trim((string) ($fianzaDatos['banco_emisor'] ?? ''));
                    $ctaId = (int) ($fianzaDatos['cuenta_bancaria_id'] ?? 0);
                    if ($numCh === '' || $banCh === '') {
                        throw new Exception('Para fianza con Cheque debe indicar el banco emisor y el número de cheque.');
                    }
                    if ($ctaId > 0) {
                        $ctaFianzaRow = validarCuentaBancariaDop($pdo, $ctaId);
                        verificarReferenciaBancariaLibre($pdo, $ctaId, $numCh, $ctaFianzaRow['nombre_banco']);
                    }
                }
            }

            $pdo->beginTransaction();

            $sesionCajaId = obtenerSesionCajaAbiertaCsg($pdo, $usuarioId, $personaId, false);
            if ($montoGarantia > 0 && in_array($codMetodoFianza, ['EFECTIVO', 'TARJETA'], true) && !$sesionCajaId) {
                throw new Exception('Para recibir una fianza en Efectivo o Tarjeta debes tener un turno de caja ABIERTO en Control de Caja.');
            }

            // 1. Generar correlativo de consignación
            $seqName = $pdo->query("SELECT pg_get_serial_sequence('ventas.consignaciones', 'id')")->fetchColumn()
                ?: 'ventas.consignaciones_id_seq';
            $seqId = (int) $pdo->query("SELECT nextval('{$seqName}')")->fetchColumn();
            $numConsignacion = 'CSG-' . date('Y') . '-' . str_pad((string) $seqId, 4, '0', STR_PAD_LEFT);

            // 2. Insertar cabecera (guarda almacen_id y campos de domicilio)
            $estadoInicialCsg = $esADomicilio ? 'PENDIENTE_DESPACHO' : 'DESPACHADA';
            $colsCsg = obtenerColumnasTabla($pdo, 'ventas', 'consignaciones');
            $cCols = [
                'id',
                'numero_consignacion',
                'cliente_id',
                'responsable_evento',
                'nombre_evento',
                'fecha_despacho',
                'fecha_estimada_retorno',
                'monto_deposito_garantia',
                'estado',
                'supervisor_id',
                'sesion_caja_id',
                'moneda_id',
                'tasa_cambio',
                'es_a_domicilio',
                'zona_id',
                'direccion_entrega'
            ];
            $cPh = ['?', '?', '?', '?', '?', 'CURRENT_TIMESTAMP', '?', '?', '?', '?', '?', '1', '1.0000', '?', '?', '?'];
            $cVals = [
                $seqId,
                $numConsignacion,
                $clienteId,
                $responsableEvento,
                $nombreEvento,
                $fechaRetorno,
                $montoGarantia,
                $estadoInicialCsg,
                $supervisorIdValido,
                $sesionCajaId,
                $esADomicilio ? 'true' : 'false',
                $zonaId,
                $direccionEntrega
            ];
            if (isset($colsCsg['almacen_id'])) {
                $cCols[] = 'almacen_id';
                $cPh[] = '?';
                $cVals[] = $almacenId;
            }
            $pdo->prepare("INSERT INTO ventas.consignaciones (" . implode(', ', $cCols) . ") VALUES (" . implode(', ', $cPh) . ")")
                ->execute($cVals);

            // 3. Registrar Fianza / Depósito de Garantía con subtipos 1:1 (sin doble conteo en Arqueo Ciego)
            if ($montoGarantia > 0) {
                // Efectivo se asienta en ventas.movimiento_caja (INGRESO), por eso detalles_pago.sesion_caja_id = NULL
                // Tarjeta se controla por vouchers del turno -> sesion_caja_id = $sesionCajaId
                $sesPagoFianza = ($codMetodoFianza === 'TARJETA') ? $sesionCajaId : null;

                $stDp = $pdo->prepare("
                    INSERT INTO tesoreria.detalles_pago (
                        metodo_pago_id, moneda_id, tasa_cambio, monto_pagado, monto_devuelta, sesion_caja_id
                    ) VALUES (?, 1, 1.0000, ?, 0.00, ?)
                    RETURNING id
                ");
                $stDp->execute([$metodoGarantiaId, $montoGarantia, $sesPagoFianza]);
                $detallePagoId = (int) $stDp->fetchColumn();

                $pdo->prepare("INSERT INTO ventas.consignacion_garantia_pagos (consignacion_id, detalle_pago_id) VALUES (?, ?)")
                    ->execute([$seqId, $detallePagoId]);

                if ($codMetodoFianza === 'EFECTIVO') {
                    $pdo->prepare("
                        INSERT INTO ventas.movimiento_caja (sesion_caja_id, tipo_movimiento, monto, concepto, supervisor_id)
                        VALUES (?, 'INGRESO', ?, ?, ?)
                    ")->execute([
                                $sesionCajaId,
                                $montoGarantia,
                                mb_substr("Fianza garantía consignación {$numConsignacion} ({$nombreEvento})", 0, 255, 'UTF-8'),
                                $supervisorIdValido
                            ]);
                } elseif ($codMetodoFianza === 'TARJETA') {
                    $tipoTj = in_array(strtoupper((string) ($fianzaDatos['tipo_tarjeta'] ?? 'CREDITO')), ['CREDITO', 'DEBITO'], true)
                        ? strtoupper((string) $fianzaDatos['tipo_tarjeta']) : 'CREDITO';
                    $marcaTj = in_array(strtoupper((string) ($fianzaDatos['marca_tarjeta'] ?? 'VISA')), ['VISA', 'MASTERCARD', 'AMEX', 'OTRA'], true)
                        ? strtoupper((string) $fianzaDatos['marca_tarjeta']) : 'VISA';
                    $ult4 = preg_replace('/\D/', '', (string) ($fianzaDatos['ultimos_4'] ?? '0000'));
                    $aut = trim((string) ($fianzaDatos['numero_autorizacion'] ?? ''));

                    $pdo->prepare("
                        INSERT INTO tesoreria.pago_tarjeta (
                            detalle_pago_id, tipo_tarjeta, marca_tarjeta, ultimos_4_digitos, numero_autorizacion, numero_lote
                        ) VALUES (?, ?, ?, ?, ?, NULL)
                    ")->execute([$detallePagoId, $tipoTj, $marcaTj, $ult4, $aut]);
                } elseif ($codMetodoFianza === 'TRANSFERENCIA') {
                    $cuentaId = (int) $ctaFianzaRow['id'];
                    $refTrf = trim((string) $fianzaDatos['numero_referencia']);
                    $banOrig = trim((string) ($fianzaDatos['banco_origen'] ?? '')) ?: 'Banco del Cliente';

                    $pdo->prepare("
                        INSERT INTO tesoreria.pago_transferencia (
                            detalle_pago_id, banco_origen, cuenta_bancaria_id, numero_referencia, fecha_transferencia, titular_origen
                        ) VALUES (?, ?, ?, ?, CURRENT_DATE, ?)
                    ")->execute([$detallePagoId, $banOrig, $cuentaId, $refTrf, $clienteNombre]);

                    registrarMovimientoBancarioTriggerSafe(
                        $pdo,
                        $cuentaId,
                        'TRANSFERENCIA_ENTRADA',
                        $montoGarantia,
                        $refTrf,
                        "Fianza Consignación {$numConsignacion} ({$clienteNombre} • {$nombreEvento})",
                        $usuarioId,
                        $detallePagoId
                    );
                } elseif ($codMetodoFianza === 'CHEQUE') {
                    $numChq = trim((string) $fianzaDatos['numero_cheque']);
                    $banEmis = trim((string) $fianzaDatos['banco_emisor']);
                    $cuentaId = $ctaFianzaRow ? (int) $ctaFianzaRow['id'] : null;

                    $colsCh = obtenerColumnasTabla($pdo, 'tesoreria', 'pago_cheque');
                    $chCols = ['detalle_pago_id', 'numero_cheque', 'banco_emisor', 'cuenta_bancaria_id', 'estado_cheque'];
                    $chVals = [$detallePagoId, $numChq, $banEmis, $cuentaId, 'RECIBIDO'];
                    if (isset($colsCh['titular_cheque'])) {
                        $chCols[] = 'titular_cheque';
                        $chVals[] = $clienteNombre;
                    }
                    if (isset($colsCh['fecha_emision'])) {
                        $chCols[] = 'fecha_emision';
                        $chVals[] = date('Y-m-d');
                    }
                    if (isset($colsCh['fecha_deposito'])) {
                        $chCols[] = 'fecha_deposito';
                        $chVals[] = $cuentaId ? date('Y-m-d') : null;
                    }
                    $phCh = implode(', ', array_fill(0, count($chCols), '?'));
                    $pdo->prepare("INSERT INTO tesoreria.pago_cheque (" . implode(', ', $chCols) . ") VALUES ({$phCh})")
                        ->execute($chVals);

                    if ($cuentaId !== null && $cuentaId > 0) {
                        registrarMovimientoBancarioTriggerSafe(
                            $pdo,
                            $cuentaId,
                            'CHEQUE_ENTRADA',
                            $montoGarantia,
                            $numChq,
                            "Cheque Fianza Consignación {$numConsignacion} ({$clienteNombre})",
                            $usuarioId,
                            $detallePagoId
                        );
                    }
                }
            }

            // 4. Reservar stock en stock_comprometido con reparto FEFO automático multi-lote (sin rebajar físico todavía)
            $stmtInsDet = $pdo->prepare("
                INSERT INTO ventas.consignaciones_detalle (
                    consignacion_id, producto_maestro_id, lote_id,
                    cantidad_despachada, cantidad_devuelta, precio_pactado_unitario,
                    presentacion_usada, cantidad_presentacion
                ) VALUES (?, ?, ?, ?, 0, ?, ?, ?)
            ");
            $stmtLockLotesFefo = $pdo->prepare("
                SELECT ist.id, ist.lote_id, ist.stock_fisico_unidades, ist.stock_comprometido
                FROM inventario.inventario_stock ist
                LEFT JOIN inventario.lotes l ON l.id = ist.lote_id
                WHERE ist.almacen_id = ?
                  AND ist.producto_maestro_id = ?
                  AND (ist.stock_fisico_unidades - ist.stock_comprometido) > 0
                ORDER BY
                    CASE WHEN ist.lote_id = ? THEN 0 ELSE 1 END ASC,
                    CASE WHEN ist.lote_id = 0 THEN 1 ELSE 0 END ASC,
                    l.fecha_vencimiento ASC NULLS LAST,
                    ist.lote_id ASC
                FOR UPDATE OF ist
            ");
            $stmtSumComp = $pdo->prepare("
                UPDATE inventario.inventario_stock
                SET stock_comprometido = stock_comprometido + ?
                WHERE id = ?
            ");

            $totalArticulosDespachados = 0;
            $detallesPorLote = [];

            foreach ($itemsConsolidados as $item) {
                $pmId = (int) $item['producto_maestro_id'];
                $lotePref = (int) $item['lote_id'];
                $faltante = (int) $item['cantidad_despachada'];
                $cantOrig = max(1, $faltante);
                $cantPresOrig = (float) $item['cantidad_presentacion'];

                $stmtLockLotesFefo->execute([$almacenId, $pmId, $lotePref]);
                $lotesDisp = $stmtLockLotesFefo->fetchAll(PDO::FETCH_ASSOC) ?: [];

                $totalDispProd = 0;
                foreach ($lotesDisp as $lr) {
                    $totalDispProd += max(0, (int) $lr['stock_fisico_unidades'] - (int) $lr['stock_comprometido']);
                }
                if ($totalDispProd < $faltante) {
                    throw new Exception("Stock insuficiente para producto #{$pmId} en el almacén seleccionado. Disponible total: {$totalDispProd}, Solicitado: {$faltante}.");
                }

                $lotesUsados = [];
                foreach ($lotesDisp as $lr) {
                    if ($faltante <= 0) {
                        break;
                    }
                    $dispLote = max(0, (int) $lr['stock_fisico_unidades'] - (int) $lr['stock_comprometido']);
                    if ($dispLote <= 0) {
                        continue;
                    }
                    $tomar = min($faltante, $dispLote);
                    $stmtSumComp->execute([$tomar, (int) $lr['id']]);
                    $lotesUsados[] = [
                        'lote_id' => (int) $lr['lote_id'],
                        'unidades' => $tomar,
                    ];
                    $faltante -= $tomar;
                    $totalArticulosDespachados += $tomar;
                }

                $esMultiLote = (count($lotesUsados) > 1);
                foreach ($lotesUsados as $lu) {
                    $kDet = $pmId . ':' . $lu['lote_id'];
                    $cantPresLote = $esMultiLote
                        ? round(($lu['unidades'] / $cantOrig) * $cantPresOrig, 2)
                        : $cantPresOrig;
                    if (!isset($detallesPorLote[$kDet])) {
                        $detallesPorLote[$kDet] = [
                            'producto_maestro_id' => $pmId,
                            'lote_id' => $lu['lote_id'],
                            'cantidad_despachada' => 0,
                            'precio_pactado_unitario' => $item['precio_pactado_unitario'],
                            'presentacion_usada' => $item['presentacion_usada'],
                            'cantidad_presentacion' => 0.0,
                        ];
                    }
                    $detallesPorLote[$kDet]['cantidad_despachada'] += $lu['unidades'];
                    $detallesPorLote[$kDet]['cantidad_presentacion'] = round($detallesPorLote[$kDet]['cantidad_presentacion'] + $cantPresLote, 2);
                }
            }

            foreach ($detallesPorLote as $detRow) {
                $stmtInsDet->execute([
                    $seqId,
                    $detRow['producto_maestro_id'],
                    $detRow['lote_id'],
                    $detRow['cantidad_despachada'],
                    $detRow['precio_pactado_unitario'],
                    $detRow['presentacion_usada'],
                    $detRow['cantidad_presentacion']
                ]);
            }

            registrarAuditoria(
                $pdo,
                $usuarioId,
                $supervisorIdValido,
                'CREAR_CONSIGNACION',
                'ventas.consignaciones',
                null,
                [
                    'consignacion_id' => $seqId,
                    'numero_consignacion' => $numConsignacion,
                    'cliente_id' => $clienteId,
                    'nombre_evento' => $nombreEvento,
                    'fecha_estimada_retorno' => $fechaRetorno,
                    'monto_deposito_garantia' => $montoGarantia,
                    'metodo_fianza' => $codMetodoFianza ?: 'SIN_FIANZA',
                    'total_articulos_despachados' => $totalArticulosDespachados,
                    'almacen_id' => $almacenId,
                    'es_a_domicilio' => $esADomicilio,
                    'zona_id' => $zonaId,
                    'zona_nombre' => $zonaNombreLog,
                    'direccion_entrega' => $direccionEntrega,
                    'chofer_preferido_id' => $esADomicilio && !empty($datos['chofer_preferido_id']) ? trim((string) $datos['chofer_preferido_id']) : null,
                    'vehiculo_preferido_id' => $esADomicilio && !empty($datos['vehiculo_preferido_id']) ? (int) $datos['vehiculo_preferido_id'] : null,
                    'estado_inicial' => $estadoInicialCsg
                ]
            );

            $pdo->commit();

            // Envío opcional de correo electrónico al cliente (solo si el usuario marcó el check)
            $enviarCorreoCsg = filter_var($datos['enviar_correo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $resCorreoCsg = ['ok' => false, 'omitido' => true];
            if ($enviarCorreoCsg) {
                try {
                    require_once __DIR__ . '/correo/enviar_correo_consignacion.php';
                    $resCorreoCsg = enviarCorreoConsignacionAlCliente($pdo, $seqId);
                } catch (Throwable $eMail) {
                    $resCorreoCsg = ['ok' => false, 'mensaje' => $eMail->getMessage()];
                }
            }

            $msgCreacion = $esADomicilio
                ? "Consignación a domicilio {$numConsignacion} creada en estado PENDIENTE_DESPACHO y stock comprometido. Ya puedes programar sus viajes de despacho."
                : "Consignación {$numConsignacion} despachada y stock comprometido exitosamente.";
            if ($enviarCorreoCsg && !empty($resCorreoCsg['ok'])) {
                $msgCreacion .= " 📧 Correo enviado a {$resCorreoCsg['correo_destinatario']}.";
            } elseif ($enviarCorreoCsg && !empty($resCorreoCsg['mensaje'])) {
                $msgCreacion .= " (Aviso correo: {$resCorreoCsg['mensaje']})";
            }

            responderCsg(true, $msgCreacion, [
                'consignacion_id' => $seqId,
                'numero_consignacion' => $numConsignacion,
                'es_a_domicilio' => $esADomicilio,
                'estado' => $estadoInicialCsg,
                'correo' => $resCorreoCsg,
            ]);
            break;

        // ====================================================================
        // 3. CONSULTAR DETALLE COMPLETO + RESUMEN FISCAL DINÁMICO (ITBIS/ISC)
        // ====================================================================
        case 'obtener_detalle_consignacion':
            $csgId = (int) ($datos['id'] ?? 0);
            if ($csgId <= 0) {
                throw new Exception('ID de consignación inválido.');
            }

            $stmtCsg = $pdo->prepare("
                SELECT c.*,
                       p.nombre_razon_social AS cliente_nombre,
                       p.documento_identidad AS cliente_rnc,
                       p.tipo_documento AS cliente_tipo_doc,
                       p.telefono_principal AS cliente_telefono,
                       COALESCE(p.email, '') AS cliente_email,
                       u.username AS supervisor_username,
                       m.simbolo AS moneda_simbolo,
                       zd.nombre AS zona_nombre,
                       zd.tarifa_envio AS zona_tarifa_ref
                FROM ventas.consignaciones c
                JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
                JOIN identidad.personas p ON p.persona_id = cl.persona_id
                JOIN tesoreria.monedas m ON m.id = c.moneda_id
                JOIN seguridad.usuarios u ON u.usuario_id = c.supervisor_id
                LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
                WHERE c.id = ?
            ");
            $stmtCsg->execute([$csgId]);
            $consignacion = $stmtCsg->fetch(PDO::FETCH_ASSOC);

            if (!$consignacion) {
                throw new Exception("Consignación #{$csgId} no encontrada.");
            }

            $stmtDet = $pdo->prepare("
                SELECT cd.producto_maestro_id, cd.lote_id,
                       cd.cantidad_despachada, cd.cantidad_devuelta, cd.cantidad_consumida,
                       cd.precio_pactado_unitario,
                       COALESCE(cd.presentacion_usada, 'Unidad (x1)') AS presentacion_usada,
                       COALESCE(cd.cantidad_presentacion, cd.cantidad_despachada) AS cantidad_presentacion,
                       (cd.cantidad_consumida * cd.precio_pactado_unitario) AS subtotal_consumido,
                       (cd.cantidad_despachada * cd.precio_pactado_unitario) AS subtotal_despachado,
                       pm.sku, pm.costo_promedio,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre,
                       CASE WHEN cd.lote_id = 0 THEN 'SIN LOTE (GENÉRICO)' ELSE COALESCE(l.numero_lote, 'LOTE #' || cd.lote_id) END AS numero_lote,
                       l.fecha_vencimiento,
                       (
                           SELECT MAX(pcb.factor_multiplicador)
                           FROM inventario.producto_codigos_barra pcb
                           WHERE pcb.producto_maestro_id = cd.producto_maestro_id AND pcb.factor_multiplicador > 1
                       ) AS factor_caja_ref,
                       COALESCE((
                           SELECT JSON_AGG(
                               json_build_object(
                                   'nombre', COALESCE(NULLIF(TRIM(pcb.descripcion_presentacion), ''), 'Empaque x' || pcb.factor_multiplicador),
                                   'factor', pcb.factor_multiplicador
                               ) ORDER BY pcb.factor_multiplicador ASC, pcb.id ASC
                           )
                           FROM inventario.producto_codigos_barra pcb
                           WHERE pcb.producto_maestro_id = cd.producto_maestro_id
                             AND pcb.factor_multiplicador > 1
                       ), '[]'::json) AS presentaciones_json
                FROM ventas.consignaciones_detalle cd
                JOIN inventario.productos_maestro pm ON pm.id = cd.producto_maestro_id
                LEFT JOIN inventario.lotes l ON l.id = cd.lote_id
                WHERE cd.consignacion_id = ?
                ORDER BY pm.nombre ASC, cd.lote_id ASC
            ");
            $stmtDet->execute([$csgId]);
            $detalles = $stmtDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $esDomCsg = esBoolPg($consignacion['es_a_domicilio'] ?? false);
            $consignacion['es_a_domicilio'] = $esDomCsg;
            $metricasDom = $esDomCsg ? obtenerMetricasDomicilioPorDetalle($pdo, $csgId) : [];

            foreach ($detalles as &$detRow) {
                $keyM = ((int) $detRow['producto_maestro_id']) . ':' . ((int) $detRow['lote_id']);
                $m = $metricasDom[$keyM] ?? [
                    'despacho_en_ruta' => 0,
                    'despacho_entregado' => 0,
                    'despacho_merma' => 0,
                    'retorno_en_ruta' => 0,
                    'retorno_sano' => 0,
                    'retorno_merma' => 0,
                ];
                $detRow['despacho_en_ruta'] = (int) $m['despacho_en_ruta'];
                $detRow['entregado_cliente'] = $esDomCsg ? (int) $m['despacho_entregado'] : (int) $detRow['cantidad_despachada'];
                $detRow['merma_despacho'] = (int) $m['despacho_merma'];
                $detRow['retorno_en_ruta'] = (int) $m['retorno_en_ruta'];
                $detRow['retorno_sano'] = $esDomCsg ? (int) $m['retorno_sano'] : (int) $detRow['cantidad_devuelta'];
                $detRow['merma_retorno'] = (int) $m['retorno_merma'];
                $detRow['merma_total'] = (int) $m['despacho_merma'] + (int) $m['retorno_merma'];

                if ($esDomCsg) {
                    $retTot = (int) $m['retorno_sano'] + (int) $m['retorno_merma'];
                    $consReal = max(0, (int) $m['despacho_entregado'] - $retTot);
                    $detRow['cantidad_devuelta'] = $retTot;
                    $detRow['cantidad_consumida'] = $consReal;
                    $detRow['subtotal_consumido'] = round($consReal * (float) $detRow['precio_pactado_unitario'], 2);
                }
            }
            unset($detRow);

            $resumenFiscal = calcularResumenFiscalConsignacion($pdo, $detalles, $esDomCsg, $metricasDom);
            $almacenOrigenId = detectarAlmacenOrigenConsignacion($pdo, $consignacion, $detalles);

            // Viajes asociados si es a domicilio
            $enviosList = [];
            if ($esDomCsg) {
                $stEnv = $pdo->prepare("
                    SELECT ce.id, ce.consignacion_id, ce.numero_viaje, ce.tipo_viaje, ce.estado,
                           ce.fecha_salida, ce.fecha_confirmacion, ce.observaciones,
                           ce.recibido_por, ce.calificacion_viaje,
                           ce.chofer_id, p.nombre_razon_social AS chofer_nombre, e.codigo_empleado AS chofer_codigo,
                           ch.categoria_licencia, ch.telefono_movil AS chofer_telefono,
                           ce.vehiculo_id, v.placa AS vehiculo_placa, v.tipo_vehiculo, v.marca AS vehiculo_marca,
                           v.modelo AS vehiculo_modelo, v.capacidad_max_unidades,
                           COALESCE(SUM(ced.cantidad_enviada), 0) AS total_enviada,
                           COALESCE(SUM(ced.cantidad_entregada), 0) AS total_entregada,
                           COALESCE(SUM(ced.cantidad_rota_merma), 0) AS total_merma
                    FROM ventas.consignacion_envios ce
                    JOIN identidad.choferes ch ON ch.empleado_id = ce.chofer_id
                    JOIN identidad.empleados e ON e.empleado_id = ch.empleado_id
                    JOIN identidad.personas p ON p.persona_id = e.persona_id
                    JOIN ventas.vehiculos v ON v.id = ce.vehiculo_id
                    LEFT JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id
                    WHERE ce.consignacion_id = ?
                    GROUP BY ce.id, p.nombre_razon_social, e.codigo_empleado, ch.categoria_licencia,
                             ch.telefono_movil, v.placa, v.tipo_vehiculo, v.marca, v.modelo, v.capacidad_max_unidades
                    ORDER BY ce.id ASC
                ");
                $stEnv->execute([$csgId]);
                $enviosList = $stEnv->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }

            $stmtFac = $pdo->prepare("
                SELECT f.id, f.numero_factura, f.tipo_ncf, f.ncf, f.monto_subtotal, f.monto_impuestos, f.monto_total, f.fecha_emision, f.estado
                FROM ventas.consignacion_facturas cf
                JOIN ventas.facturas f ON f.id = cf.factura_id
                WHERE cf.consignacion_id = ? LIMIT 1
            ");
            $stmtFac->execute([$csgId]);
            $factura = $stmtFac->fetch(PDO::FETCH_ASSOC) ?: null;

            $stmtPagos = $pdo->prepare("
                SELECT dp.id, dp.monto_pagado, dp.fecha_pago, mp.codigo AS metodo_codigo, mp.descripcion AS metodo_nombre
                FROM ventas.consignacion_garantia_pagos cgp
                JOIN tesoreria.detalles_pago dp ON dp.id = cgp.detalle_pago_id
                JOIN ventas.metodos_pago mp ON mp.id = dp.metodo_pago_id
                WHERE cgp.consignacion_id = ?
            ");
            $stmtPagos->execute([$csgId]);
            $pagosGarantia = $stmtPagos->fetchAll(PDO::FETCH_ASSOC) ?: [];

            responderCsg(true, 'OK', [
                'data' => [
                    'consignacion' => $consignacion,
                    'detalles' => $detalles,
                    'resumen_fiscal' => $resumenFiscal,
                    'almacen_origen_id' => $almacenOrigenId,
                    'factura' => $factura,
                    'pagos_garantia' => $pagosGarantia,
                    'envios' => $enviosList,
                ],
            ]);
            break;

        // ====================================================================
        // 3B. OPCIONES Y SALDOS PARA PROGRAMAR VIAJE (DESPACHO O RETORNO)
        // ====================================================================
        case 'consultar_recursos_zona':
            $zonaId = (int) ($datos['zona_id'] ?? 0);
            if ($zonaId <= 0) {
                throw new Exception('Seleccione una Zona de Envío válida.');
            }

            $stChoZ = $pdo->prepare("
                SELECT ch.empleado_id, ch.numero_licencia, ch.categoria_licencia, ch.telefono_movil,
                       e.codigo_empleado, p.nombre_razon_social, rz.es_ruta_principal,
                       EXISTS (
                           SELECT 1
                           FROM identidad.empleado_horario eh
                           WHERE eh.empleado_id = ch.empleado_id
                             AND eh.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                             AND CURRENT_TIME BETWEEN eh.hora_inicio AND eh.hora_fin
                       ) AS en_horario_activo,
                       EXISTS (
                           SELECT 1
                           FROM identidad.empleado_horario eh2
                           WHERE eh2.empleado_id = ch.empleado_id
                       ) AS tiene_horario_configurado
                FROM identidad.choferes ch
                JOIN identidad.empleados e ON e.empleado_id = ch.empleado_id
                JOIN identidad.personas p ON p.persona_id = e.persona_id
                JOIN ventas.repartidor_zonas rz ON rz.repartidor_id = ch.empleado_id
                WHERE rz.zona_id = ?
                  AND e.estado_laboral = 'ACTIVO'
                  AND ch.estado_logistico = 'DISPONIBLE'
                ORDER BY
                    EXISTS (
                        SELECT 1
                        FROM identidad.empleado_horario eh3
                        WHERE eh3.empleado_id = ch.empleado_id
                          AND eh3.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                          AND CURRENT_TIME BETWEEN eh3.hora_inicio AND eh3.hora_fin
                    ) DESC,
                    rz.es_ruta_principal DESC,
                    p.nombre_razon_social ASC
            ");
            $stChoZ->execute([$zonaId]);
            $choferesZ = $stChoZ->fetchAll(PDO::FETCH_ASSOC) ?: [];

            $stVehZ = $pdo->query("
                SELECT v.id, v.tipo_vehiculo, v.marca, v.modelo, v.anio, v.placa, v.color,
                       v.capacidad_max_unidades, v.tipo_uso
                FROM ventas.vehiculos v
                WHERE v.tipo_uso IN ('CONSIGNACION', 'AMBOS')
                  AND v.estado = 'DISPONIBLE'
                  AND NOT EXISTS (
                      SELECT 1
                      FROM identidad.repartidores r
                      JOIN identidad.empleados er ON er.empleado_id = r.empleado_id
                      JOIN ventas.repartidor_horarios rh ON rh.repartidor_id = r.empleado_id
                      WHERE r.vehiculo_id = v.id
                        AND er.estado_laboral = 'ACTIVO'
                        AND r.estado_logistico <> 'INACTIVO'
                        AND rh.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                        AND CURRENT_TIME BETWEEN rh.hora_inicio AND rh.hora_fin
                  )
                ORDER BY v.capacidad_max_unidades DESC, v.placa ASC
            ");
            $vehiculosZ = $stVehZ ? ($stVehZ->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];

            echo json_encode([
                'ok' => true,
                'data' => [
                    'choferes' => $choferesZ,
                    'vehiculos' => $vehiculosZ,
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;

        case 'obtener_opciones_viaje':
            $csgId = (int) ($datos['consignacion_id'] ?? 0);
            $tipoViaje = strtoupper(trim((string) ($datos['tipo_viaje'] ?? 'DESPACHO')));
            $iniciarRetorno = !empty($datos['iniciar_retorno']);

            if ($csgId <= 0 || !in_array($tipoViaje, ['DESPACHO', 'RETORNO'], true)) {
                throw new Exception('Parámetros de programación de viaje inválidos.');
            }

            $stCsg = $pdo->prepare("
                SELECT c.*, p.nombre_razon_social AS cliente_nombre,
                       zd.nombre AS zona_nombre
                FROM ventas.consignaciones c
                JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
                JOIN identidad.personas p ON p.persona_id = cl.persona_id
                LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
                WHERE c.id = ?
                LIMIT 1
            ");
            $stCsg->execute([$csgId]);
            $csg = $stCsg->fetch(PDO::FETCH_ASSOC);
            if (!$csg) {
                throw new Exception("Consignación #{$csgId} no encontrada.");
            }
            if (!esBoolPg($csg['es_a_domicilio'])) {
                throw new Exception('Esta consignación no es a domicilio.');
            }

            $zonaId = (int) ($csg['zona_id'] ?? 0);
            if ($zonaId <= 0) {
                throw new Exception('La consignación no tiene una Zona de Envío asignada.');
            }

            if ($tipoViaje === 'DESPACHO') {
                if (!in_array($csg['estado'], ['PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'EN_RETORNO'], true)) {
                    throw new Exception("No se pueden programar nuevos viajes de despacho en estado {$csg['estado']}.");
                }
            } else {
                // RETORNO: verificar que no existan despachos activos en ruta y que exista al menos 1 despacho entregado
                $stActDesp = $pdo->prepare("
                    SELECT COUNT(*) FILTER (WHERE tipo_viaje = 'DESPACHO' AND estado IN ('PROGRAMADO', 'EN_RUTA')) AS desp_activos,
                           COUNT(*) FILTER (WHERE tipo_viaje = 'DESPACHO' AND estado = 'ENTREGADO') AS desp_entregados
                    FROM ventas.consignacion_envios
                    WHERE consignacion_id = ?
                ");
                $stActDesp->execute([$csgId]);
                $chkDesp = $stActDesp->fetch(PDO::FETCH_ASSOC);
                if ((int) ($chkDesp['desp_activos'] ?? 0) > 0) {
                    throw new Exception('Aún hay viajes de DESPACHO en ruta sin confirmar. Confírmalos antes de iniciar el retorno.');
                }
                if ((int) ($chkDesp['desp_entregados'] ?? 0) <= 0) {
                    throw new Exception('No se ha confirmado ningún viaje de despacho entregado al cliente todavía.');
                }
                if (!in_array($csg['estado'], ['DESPACHADA', 'EN_RETORNO', 'DESPACHO_PARCIAL'], true)) {
                    throw new Exception("La consignación en estado {$csg['estado']} no admite viajes de retorno.");
                }
            }

            // Filtro de Choferes: activos + DISPONIBLE + asignados a la zona de la consignación en ventas.repartidor_zonas
            $stChoferes = $pdo->prepare("
                SELECT ch.empleado_id, ch.numero_licencia, ch.categoria_licencia, ch.telefono_movil,
                       e.codigo_empleado, p.nombre_razon_social, rz.es_ruta_principal,
                       EXISTS (
                           SELECT 1
                           FROM identidad.empleado_horario eh
                           WHERE eh.empleado_id = ch.empleado_id
                             AND eh.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                             AND CURRENT_TIME BETWEEN eh.hora_inicio AND eh.hora_fin
                       ) AS en_horario_activo,
                       EXISTS (
                           SELECT 1
                           FROM identidad.empleado_horario eh2
                           WHERE eh2.empleado_id = ch.empleado_id
                       ) AS tiene_horario_configurado
                FROM identidad.choferes ch
                JOIN identidad.empleados e ON e.empleado_id = ch.empleado_id
                JOIN identidad.personas p ON p.persona_id = e.persona_id
                JOIN ventas.repartidor_zonas rz ON rz.repartidor_id = ch.empleado_id
                WHERE rz.zona_id = ?
                  AND e.estado_laboral = 'ACTIVO'
                  AND ch.estado_logistico = 'DISPONIBLE'
                ORDER BY
                    EXISTS (
                        SELECT 1
                        FROM identidad.empleado_horario eh3
                        WHERE eh3.empleado_id = ch.empleado_id
                          AND eh3.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                          AND CURRENT_TIME BETWEEN eh3.hora_inicio AND eh3.hora_fin
                    ) DESC,
                    rz.es_ruta_principal DESC,
                    p.nombre_razon_social ASC
            ");
            $stChoferes->execute([$zonaId]);
            $choferesDisp = $stChoferes->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Filtro de Vehículos: activos + CONSIGNACION o AMBOS + DISPONIBLE + NO ocupados por repartidor en turno horario actual
            $stVehiculos = $pdo->query("
                SELECT v.id, v.tipo_vehiculo, v.marca, v.modelo, v.anio, v.placa, v.color,
                       v.capacidad_max_unidades, v.tipo_uso
                FROM ventas.vehiculos v
                WHERE v.tipo_uso IN ('CONSIGNACION', 'AMBOS')
                  AND v.estado = 'DISPONIBLE'
                  AND NOT EXISTS (
                      SELECT 1
                      FROM identidad.repartidores r
                      JOIN identidad.empleados er ON er.empleado_id = r.empleado_id
                      JOIN ventas.repartidor_horarios rh ON rh.repartidor_id = r.empleado_id
                      WHERE r.vehiculo_id = v.id
                        AND er.estado_laboral = 'ACTIVO'
                        AND r.estado_logistico <> 'INACTIVO'
                        AND rh.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                        AND CURRENT_TIME BETWEEN rh.hora_inicio AND rh.hora_fin
                  )
                ORDER BY v.capacidad_max_unidades DESC, v.placa ASC
            ");
            $vehiculosDisp = $stVehiculos ? ($stVehiculos->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];

            // Detalles y saldos pendientes por enviar o recoger
            $stDet = $pdo->prepare("
                SELECT cd.producto_maestro_id, cd.lote_id, cd.cantidad_despachada,
                       cd.presentacion_usada, cd.precio_pactado_unitario,
                       pm.sku,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre,
                       CASE WHEN cd.lote_id = 0 THEN 'SIN LOTE (GENÉRICO)' ELSE COALESCE(l.numero_lote, 'LOTE #' || cd.lote_id) END AS numero_lote
                FROM ventas.consignaciones_detalle cd
                JOIN inventario.productos_maestro pm ON pm.id = cd.producto_maestro_id
                LEFT JOIN inventario.lotes l ON l.id = cd.lote_id
                WHERE cd.consignacion_id = ?
                ORDER BY pm.nombre ASC, cd.lote_id ASC
            ");
            $stDet->execute([$csgId]);
            $detRows = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $metricas = obtenerMetricasDomicilioPorDetalle($pdo, $csgId);

            $itemsViaje = [];
            foreach ($detRows as $dr) {
                $k = ((int) $dr['producto_maestro_id']) . ':' . ((int) $dr['lote_id']);
                $m = $metricas[$k] ?? [
                    'despacho_en_ruta' => 0,
                    'despacho_entregado' => 0,
                    'despacho_merma' => 0,
                    'retorno_en_ruta' => 0,
                    'retorno_sano' => 0,
                    'retorno_merma' => 0,
                ];

                if ($tipoViaje === 'DESPACHO') {
                    $yaComprometido = (int) $m['despacho_en_ruta'] + (int) $m['despacho_entregado'] + (int) $m['despacho_merma'];
                    $saldo = max(0, (int) $dr['cantidad_despachada'] - $yaComprometido);
                    if ($saldo > 0) {
                        $dr['ya_gestionado'] = $yaComprometido;
                        $dr['saldo_disponible_viaje'] = $saldo;
                        $itemsViaje[] = $dr;
                    }
                } else {
                    $entregadoCli = (int) $m['despacho_entregado'];
                    $yaRetorno = (int) $m['retorno_en_ruta'] + (int) $m['retorno_sano'] + (int) $m['retorno_merma'];
                    $maxRecoger = max(0, $entregadoCli - $yaRetorno);
                    if ($maxRecoger > 0) {
                        $dr['entregado_cliente'] = $entregadoCli;
                        $dr['ya_gestionado'] = $yaRetorno;
                        $dr['saldo_disponible_viaje'] = $maxRecoger;
                        $itemsViaje[] = $dr;
                    }
                }
            }

            $stNextNum = $pdo->prepare("
                SELECT COALESCE(MAX(numero_viaje), 0) + 1
                FROM ventas.consignacion_envios
                WHERE consignacion_id = ? AND tipo_viaje = ?
            ");
            $stNextNum->execute([$csgId, $tipoViaje]);
            $nextViaje = (int) $stNextNum->fetchColumn();

            // Recuperar Chofer y Vehículo preseleccionados al crear la consignación (o del último viaje)
            $choferPrefId = null;
            $vehiculoPrefId = null;
            try {
                $stPrefAud = $pdo->prepare("
                    SELECT datos_nuevos->>'chofer_preferido_id' AS chofer_pref,
                           (datos_nuevos->>'vehiculo_preferido_id')::int AS vehiculo_pref
                    FROM seguridad.auditoria
                    WHERE accion = 'CREAR_CONSIGNACION'
                      AND (datos_nuevos->>'consignacion_id')::int = ?
                    ORDER BY auditoria_id DESC
                    LIMIT 1
                ");
                $stPrefAud->execute([$csgId]);
                $prefRow = $stPrefAud->fetch(PDO::FETCH_ASSOC);
                if ($prefRow) {
                    $choferPrefId = !empty($prefRow['chofer_pref']) ? (string) $prefRow['chofer_pref'] : null;
                    $vehiculoPrefId = !empty($prefRow['vehiculo_pref']) ? (int) $prefRow['vehiculo_pref'] : null;
                }
            } catch (Throwable $_) {
            }
            if (!$choferPrefId || !$vehiculoPrefId) {
                $stLastEnv = $pdo->prepare("
                    SELECT chofer_id, vehiculo_id
                    FROM ventas.consignacion_envios
                    WHERE consignacion_id = ?
                    ORDER BY id DESC
                    LIMIT 1
                ");
                $stLastEnv->execute([$csgId]);
                $lastEnv = $stLastEnv->fetch(PDO::FETCH_ASSOC);
                if ($lastEnv) {
                    if (!$choferPrefId && !empty($lastEnv['chofer_id'])) $choferPrefId = (string) $lastEnv['chofer_id'];
                    if (!$vehiculoPrefId && !empty($lastEnv['vehiculo_id'])) $vehiculoPrefId = (int) $lastEnv['vehiculo_id'];
                }
            }

            responderCsg(true, 'OK', [
                'data' => [
                    'consignacion' => $csg,
                    'tipo_viaje' => $tipoViaje,
                    'siguiente_numero_viaje' => $nextViaje,
                    'chofer_preferido_id' => $choferPrefId,
                    'vehiculo_preferido_id' => $vehiculoPrefId,
                    'choferes' => $choferesDisp,
                    'vehiculos' => $vehiculosDisp,
                    'items' => $itemsViaje,
                ],
            ]);
            break;

        // ====================================================================
        // 3C. PROGRAMAR Y DESPACHAR VIAJE (DESPACHO O RETORNO -> EN_RUTA)
        // ====================================================================
        case 'programar_viaje_consignacion':
            $csgId = (int) ($datos['consignacion_id'] ?? 0);
            $tipoViaje = strtoupper(trim((string) ($datos['tipo_viaje'] ?? 'DESPACHO')));
            $choferId = trim((string) ($datos['chofer_id'] ?? ''));
            $vehiculoId = (int) ($datos['vehiculo_id'] ?? 0);
            $observaciones = trim((string) ($datos['observaciones'] ?? ''));
            $itemsIn = is_array($datos['items'] ?? null) ? $datos['items'] : [];

            if ($csgId <= 0 || !in_array($tipoViaje, ['DESPACHO', 'RETORNO'], true)) {
                throw new Exception('Datos de viaje inválidos.');
            }
            if ($choferId === '' || $vehiculoId <= 0) {
                throw new Exception('Debe seleccionar un Chofer disponible y un Vehículo disponible.');
            }

            $pdo->beginTransaction();

            // 1. Bloquear consignación
            $stCsg = $pdo->prepare("SELECT * FROM ventas.consignaciones WHERE id = ? FOR UPDATE");
            $stCsg->execute([$csgId]);
            $csg = $stCsg->fetch(PDO::FETCH_ASSOC);
            if (!$csg || !esBoolPg($csg['es_a_domicilio'])) {
                throw new Exception('Consignación a domicilio no válida.');
            }
            $zonaId = (int) ($csg['zona_id'] ?? 0);

            if ($tipoViaje === 'DESPACHO' && !in_array($csg['estado'], ['PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'EN_RETORNO'], true)) {
                throw new Exception("La consignación se encuentra en estado {$csg['estado']} y no admite más viajes de despacho.");
            }
            if ($tipoViaje === 'RETORNO' && !in_array($csg['estado'], ['DESPACHADA', 'EN_RETORNO', 'DESPACHO_PARCIAL'], true)) {
                throw new Exception("La consignación en estado {$csg['estado']} no admite viajes de retorno.");
            }

            // 2. Bloquear y validar Chofer (DISPONIBLE + cargo activo + asignado a zona_id)
            $stCho = $pdo->prepare("
                SELECT ch.empleado_id, ch.estado_logistico,
                       e.estado_laboral, p.nombre_razon_social
                FROM identidad.choferes ch
                JOIN identidad.empleados e ON e.empleado_id = ch.empleado_id
                JOIN identidad.personas p ON p.persona_id = e.persona_id
                WHERE ch.empleado_id = ?
                FOR UPDATE OF ch
            ");
            $stCho->execute([$choferId]);
            $choRow = $stCho->fetch(PDO::FETCH_ASSOC);
            if (!$choRow || strtoupper((string) $choRow['estado_laboral']) !== 'ACTIVO') {
                throw new Exception('El chofer seleccionado no está activo.');
            }
            if ($choRow['estado_logistico'] !== 'DISPONIBLE') {
                throw new Exception("El chofer {$choRow['nombre_razon_social']} ya no está DISPONIBLE (estado actual: {$choRow['estado_logistico']}).");
            }
            $stChoZona = $pdo->prepare("SELECT 1 FROM ventas.repartidor_zonas WHERE repartidor_id = ? AND zona_id = ? LIMIT 1");
            $stChoZona->execute([$choferId, $zonaId]);
            if (!$stChoZona->fetchColumn()) {
                throw new Exception("El chofer {$choRow['nombre_razon_social']} no tiene asignada la zona de esta consignación.");
            }

            // 3. Bloquear y validar Vehículo (DISPONIBLE + CONSIGNACION/AMBOS + sin turno activo de repartidor ahora)
            $stVeh = $pdo->prepare("SELECT * FROM ventas.vehiculos WHERE id = ? FOR UPDATE");
            $stVeh->execute([$vehiculoId]);
            $vehRow = $stVeh->fetch(PDO::FETCH_ASSOC);
            if (!$vehRow || strtoupper((string) $vehRow['estado']) === 'INACTIVO') {
                throw new Exception('El vehículo seleccionado no existe o está inactivo.');
            }
            if (!in_array(strtoupper((string) $vehRow['tipo_uso']), ['CONSIGNACION', 'AMBOS'], true)) {
                throw new Exception("El vehículo {$vehRow['placa']} no está habilitado para Consignaciones.");
            }
            if ($vehRow['estado'] !== 'DISPONIBLE') {
                throw new Exception("El vehículo {$vehRow['placa']} no está DISPONIBLE (estado actual: {$vehRow['estado']}).");
            }

            $stTurnoRep = $pdo->prepare("
                SELECT p.nombre_razon_social, TO_CHAR(rh.hora_inicio, 'HH24:MI') AS ini, TO_CHAR(rh.hora_fin, 'HH24:MI') AS fin
                FROM identidad.repartidores r
                JOIN identidad.empleados er ON er.empleado_id = r.empleado_id
                JOIN identidad.personas p ON p.persona_id = er.persona_id
                JOIN ventas.repartidor_horarios rh ON rh.repartidor_id = r.empleado_id
                WHERE r.vehiculo_id = ?
                  AND er.estado_laboral = 'ACTIVO'
                  AND r.estado_logistico <> 'INACTIVO'
                  AND rh.dia_semana = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                  AND CURRENT_TIME BETWEEN rh.hora_inicio AND rh.hora_fin
                LIMIT 1
            ");
            $stTurnoRep->execute([$vehiculoId]);
            if ($repOcup = $stTurnoRep->fetch(PDO::FETCH_ASSOC)) {
                throw new Exception("El vehículo {$vehRow['placa']} está reservado en el turno activo del repartidor {$repOcup['nombre_razon_social']} ({$repOcup['ini']} - {$repOcup['fin']}).");
            }

            // 4. Validar carga y capacidad máxima del vehículo
            $stDetCsg = $pdo->prepare("
                SELECT producto_maestro_id, lote_id, cantidad_despachada
                FROM ventas.consignaciones_detalle
                WHERE consignacion_id = ?
            ");
            $stDetCsg->execute([$csgId]);
            $mapaDetCsg = [];
            foreach ($stDetCsg->fetchAll(PDO::FETCH_ASSOC) as $dc) {
                $mapaDetCsg[((int) $dc['producto_maestro_id']) . ':' . ((int) $dc['lote_id'])] = (int) $dc['cantidad_despachada'];
            }
            $metricas = obtenerMetricasDomicilioPorDetalle($pdo, $csgId);

            $lineasCarga = [];
            $totalCargaUnidades = 0;
            foreach ($itemsIn as $it) {
                $pmId = (int) ($it['producto_maestro_id'] ?? 0);
                $loteId = (int) ($it['lote_id'] ?? 0);
                $cant = (int) ($it['cantidad_enviada'] ?? 0);
                if ($cant <= 0) {
                    continue;
                }
                $k = $pmId . ':' . $loteId;
                if (!isset($mapaDetCsg[$k])) {
                    throw new Exception("El artículo #{$pmId} (lote #{$loteId}) no pertenece a esta consignación.");
                }
                $m = $metricas[$k] ?? [
                    'despacho_en_ruta' => 0,
                    'despacho_entregado' => 0,
                    'despacho_merma' => 0,
                    'retorno_en_ruta' => 0,
                    'retorno_sano' => 0,
                    'retorno_merma' => 0,
                ];

                if ($tipoViaje === 'DESPACHO') {
                    $saldoMax = max(0, $mapaDetCsg[$k] - ((int) $m['despacho_en_ruta'] + (int) $m['despacho_entregado'] + (int) $m['despacho_merma']));
                } else {
                    $saldoMax = max(0, (int) $m['despacho_entregado'] - ((int) $m['retorno_en_ruta'] + (int) $m['retorno_sano'] + (int) $m['retorno_merma']));
                }

                if ($cant > $saldoMax) {
                    throw new Exception("La cantidad indicada ({$cant}) supera el saldo disponible ({$saldoMax}) para el producto #{$pmId}.");
                }

                if (isset($lineasCarga[$k])) {
                    $lineasCarga[$k]['cantidad_enviada'] += $cant;
                    if ($lineasCarga[$k]['cantidad_enviada'] > $saldoMax) {
                        throw new Exception("La cantidad acumulada supera el saldo pendiente para el producto #{$pmId}.");
                    }
                } else {
                    $lineasCarga[$k] = [
                        'producto_maestro_id' => $pmId,
                        'lote_id' => $loteId,
                        'cantidad_enviada' => $cant,
                    ];
                }
                $totalCargaUnidades += $cant;
            }

            if ($totalCargaUnidades <= 0 || empty($lineasCarga)) {
                throw new Exception('Debe asignar al menos 1 unidad de mercancía para programar el viaje.');
            }

            $capMax = (int) $vehRow['capacidad_max_unidades'];
            if ($totalCargaUnidades > $capMax) {
                throw new Exception("Capacidad excedida: estás cargando {$totalCargaUnidades} unidades y el vehículo {$vehRow['placa']} soporta máximo {$capMax} unidades.");
            }

            // 5. Calcular numero_viaje e insertar viaje en EN_RUTA
            $stNum = $pdo->prepare("
                SELECT COALESCE(MAX(numero_viaje), 0) + 1
                FROM ventas.consignacion_envios
                WHERE consignacion_id = ? AND tipo_viaje = ?
            ");
            $stNum->execute([$csgId, $tipoViaje]);
            $numViaje = (int) $stNum->fetchColumn();

            $stInsEnv = $pdo->prepare("
                INSERT INTO ventas.consignacion_envios (
                    consignacion_id, numero_viaje, tipo_viaje, chofer_id, vehiculo_id,
                    estado, fecha_salida, observaciones
                ) VALUES (?, ?, ?, ?, ?, 'EN_RUTA', CURRENT_TIMESTAMP, ?)
                RETURNING id
            ");
            $stInsEnv->execute([
                $csgId,
                $numViaje,
                $tipoViaje,
                $choferId,
                $vehiculoId,
                $observaciones !== '' ? $observaciones : null
            ]);
            $envioId = (int) $stInsEnv->fetchColumn();

            $stInsEnvDet = $pdo->prepare("
                INSERT INTO ventas.consignacion_envio_detalles (
                    envio_id, producto_maestro_id, lote_id,
                    cantidad_enviada, cantidad_entregada, cantidad_rota_merma
                ) VALUES (?, ?, ?, ?, 0, 0)
            ");
            foreach ($lineasCarga as $lc) {
                $stInsEnvDet->execute([
                    $envioId,
                    $lc['producto_maestro_id'],
                    $lc['lote_id'],
                    $lc['cantidad_enviada']
                ]);
            }

            // 6. Pasar Chofer y Vehículo automáticamente a EN_RUTA
            $pdo->prepare("UPDATE identidad.choferes SET estado_logistico = 'EN_RUTA' WHERE empleado_id = ?")->execute([$choferId]);
            $pdo->prepare("UPDATE ventas.vehiculos SET estado = 'EN_RUTA' WHERE id = ?")->execute([$vehiculoId]);

            // 7. Actualizar estado de la consignación
            if ($tipoViaje === 'DESPACHO') {
                $metricasPost = obtenerMetricasDomicilioPorDetalle($pdo, $csgId);
                $pendienteRestante = 0;
                foreach ($mapaDetCsg as $k => $cantTotalDet) {
                    $mp = $metricasPost[$k] ?? ['despacho_en_ruta' => 0, 'despacho_entregado' => 0, 'despacho_merma' => 0];
                    $pendienteRestante += max(0, $cantTotalDet - ((int) $mp['despacho_en_ruta'] + (int) $mp['despacho_entregado'] + (int) $mp['despacho_merma']));
                }
                $nuevoEstadoCsg = ($pendienteRestante > 0) ? 'DESPACHO_PARCIAL' : 'DESPACHADA';
            } else {
                $nuevoEstadoCsg = 'EN_RETORNO';
            }

            $pdo->prepare("UPDATE ventas.consignaciones SET estado = ? WHERE id = ?")->execute([$nuevoEstadoCsg, $csgId]);

            // Auditoría Momento 1: Programación de viaje (DESPACHO o RETORNO)
            registrarAuditoria(
                $pdo,
                $usuarioId,
                $csg['supervisor_id'],
                'PROGRAMAR_VIAJE_CONSIGNACION',
                'ventas.consignacion_envios',
                ['estado_consignacion' => $csg['estado']],
                [
                    'usuario_programo' => $usuarioId,
                    'envio_id' => $envioId,
                    'consignacion_id' => $csgId,
                    'numero_consignacion' => $csg['numero_consignacion'],
                    'tipo_viaje' => $tipoViaje,
                    'numero_viaje' => $numViaje,
                    'chofer_id' => $choferId,
                    'chofer_nombre' => $choRow['nombre_razon_social'],
                    'vehiculo_id' => $vehiculoId,
                    'vehiculo_placa' => $vehRow['placa'],
                    'unidades_cargadas' => $totalCargaUnidades,
                    'nuevo_estado_consignacion' => $nuevoEstadoCsg,
                ]
            );

            // Auditoría Momento 2: Inicio de ruta (EN_RUTA) dentro de la misma transacción
            registrarAuditoria(
                $pdo,
                $usuarioId,
                $csg['supervisor_id'],
                'INICIAR_RUTA_CONSIGNACION',
                'ventas.consignacion_envios',
                ['estado' => 'PROGRAMADO'],
                [
                    'usuario_inicio_ruta' => $usuarioId,
                    'envio_id' => $envioId,
                    'consignacion_id' => $csgId,
                    'numero_consignacion' => $csg['numero_consignacion'],
                    'tipo_viaje' => $tipoViaje,
                    'numero_viaje' => $numViaje,
                    'estado' => 'EN_RUTA',
                    'fecha_hora_salida' => date('Y-m-d H:i:s'),
                    'chofer_id' => $choferId,
                    'vehiculo_placa' => $vehRow['placa'],
                ]
            );

            $pdo->commit();

            responderCsg(
                true,
                "Viaje #{$numViaje} de {$tipoViaje} en ruta con {$choRow['nombre_razon_social']} ({$vehRow['placa']} • {$totalCargaUnidades} uds.). Estado consignación: {$nuevoEstadoCsg}.",
                [
                    'envio_id' => $envioId,
                    'nuevo_estado' => $nuevoEstadoCsg,
                    'numero_viaje' => $numViaje,
                    'tipo_viaje' => $tipoViaje,
                ]
            );
            break;

        // ====================================================================
        // 3D. DETALLE DE UN VIAJE PARA CONFIRMAR ENTREGA / INCIDENCIAS
        // ====================================================================
        case 'obtener_detalle_viaje':
            $envioId = (int) ($datos['envio_id'] ?? 0);
            if ($envioId <= 0) {
                throw new Exception('Identificador de viaje inválido.');
            }

            $stEnv = $pdo->prepare("
                SELECT ce.*,
                       c.numero_consignacion, c.nombre_evento, c.responsable_evento,
                       c.direccion_entrega, c.estado AS consignacion_estado,
                       pc.nombre_razon_social AS cliente_nombre,
                       zd.nombre AS zona_nombre,
                       pch.nombre_razon_social AS chofer_nombre, ech.codigo_empleado AS chofer_codigo,
                       ch.telefono_movil AS chofer_telefono, ch.categoria_licencia,
                       v.placa AS vehiculo_placa, v.tipo_vehiculo, v.marca AS vehiculo_marca,
                       v.modelo AS vehiculo_modelo, v.capacidad_max_unidades
                FROM ventas.consignacion_envios ce
                JOIN ventas.consignaciones c ON c.id = ce.consignacion_id
                JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
                JOIN identidad.personas pc ON pc.persona_id = cl.persona_id
                LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
                JOIN identidad.choferes ch ON ch.empleado_id = ce.chofer_id
                JOIN identidad.empleados ech ON ech.empleado_id = ch.empleado_id
                JOIN identidad.personas pch ON pch.persona_id = ech.persona_id
                JOIN ventas.vehiculos v ON v.id = ce.vehiculo_id
                WHERE ce.id = ?
                LIMIT 1
            ");
            $stEnv->execute([$envioId]);
            $envio = $stEnv->fetch(PDO::FETCH_ASSOC);
            if (!$envio) {
                throw new Exception('Viaje no encontrado.');
            }
            if ($esSoloChoferCsg && (string) $envio['chofer_id'] !== (string) $choferEmpleadoIdActual) {
                throw new Exception('Solo puedes consultar viajes asignados a ti.');
            }

            $stDet = $pdo->prepare("
                SELECT ced.producto_maestro_id, ced.lote_id,
                       ced.cantidad_enviada, ced.cantidad_entregada,
                       ced.cantidad_rota_merma, ced.observacion_incidencia,
                       pm.sku,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre,
                       CASE WHEN ced.lote_id = 0 THEN 'SIN LOTE (GENÉRICO)' ELSE COALESCE(l.numero_lote, 'LOTE #' || ced.lote_id) END AS numero_lote
                FROM ventas.consignacion_envio_detalles ced
                JOIN inventario.productos_maestro pm ON pm.id = ced.producto_maestro_id
                LEFT JOIN inventario.lotes l ON l.id = ced.lote_id
                WHERE ced.envio_id = ?
                ORDER BY pm.nombre ASC, ced.lote_id ASC
            ");
            $stDet->execute([$envioId]);
            $items = $stDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

            responderCsg(true, 'OK', [
                'data' => [
                    'envio' => $envio,
                    'items' => $items,
                ],
            ]);
            break;

        // ====================================================================
        // 3E. CONFIRMAR ENTREGA / LLEGADA DE VIAJE Y REGISTRAR MERMA_ROTURA
        // ====================================================================
        case 'confirmar_viaje_consignacion':
            $envioId = (int) ($datos['envio_id'] ?? 0);
            $detallesIn = is_array($datos['items'] ?? null) ? $datos['items'] : [];
            $recibidoPor = trim((string) ($datos['recibido_por'] ?? ''));
            $calificacionRaw = $datos['calificacion_viaje'] ?? null;
            $calificacionViaje = ($calificacionRaw !== null && $calificacionRaw !== '') ? (int) $calificacionRaw : null;
            $obsViajeConf = trim((string) ($datos['observaciones'] ?? ''));

            if ($envioId <= 0 || empty($detallesIn)) {
                throw new Exception('Datos de confirmación de viaje incompletos.');
            }
            if (mb_strlen($recibidoPor, 'UTF-8') < 2) {
                throw new Exception('Debe indicar el nombre de quien recibió la mercancía (mínimo 2 caracteres).');
            }
            $recibidoPor = mb_substr($recibidoPor, 0, 120, 'UTF-8');
            if ($calificacionViaje !== null && ($calificacionViaje < 1 || $calificacionViaje > 5)) {
                throw new Exception('La calificación del viaje debe estar entre 1 y 5 estrellas.');
            }
            $obsViajeConf = $obsViajeConf !== '' ? mb_substr($obsViajeConf, 0, 500, 'UTF-8') : null;

            $pdo->beginTransaction();

            $stEnv = $pdo->prepare("SELECT * FROM ventas.consignacion_envios WHERE id = ? FOR UPDATE");
            $stEnv->execute([$envioId]);
            $envio = $stEnv->fetch(PDO::FETCH_ASSOC);
            if (!$envio) {
                throw new Exception('Viaje no encontrado.');
            }
            if ($esSoloChoferCsg && (string) $envio['chofer_id'] !== (string) $choferEmpleadoIdActual) {
                throw new Exception('Solo puedes confirmar viajes asignados a ti.');
            }
            if (!in_array($envio['estado'], ['EN_RUTA', 'PROGRAMADO'], true)) {
                throw new Exception("Este viaje ya fue procesado (estado actual: {$envio['estado']}).");
            }

            $csgId = (int) $envio['consignacion_id'];
            $tipoViaje = strtoupper((string) $envio['tipo_viaje']);
            $numViaje = (int) $envio['numero_viaje'];
            $choferId = (string) $envio['chofer_id'];
            $vehiculoId = (int) $envio['vehiculo_id'];

            $stCsg = $pdo->prepare("SELECT * FROM ventas.consignaciones WHERE id = ? FOR UPDATE");
            $stCsg->execute([$csgId]);
            $csg = $stCsg->fetch(PDO::FETCH_ASSOC);
            if (!$csg) {
                throw new Exception('Consignación asociada no encontrada.');
            }

            $stOrigDet = $pdo->prepare("
                SELECT ced.producto_maestro_id, ced.lote_id, ced.cantidad_enviada,
                       pm.sku, pm.costo_promedio,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre
                FROM ventas.consignacion_envio_detalles ced
                JOIN inventario.productos_maestro pm ON pm.id = ced.producto_maestro_id
                WHERE ced.envio_id = ?
                ORDER BY ced.producto_maestro_id ASC, ced.lote_id ASC
                FOR UPDATE OF ced
            ");
            $stOrigDet->execute([$envioId]);
            $origRows = $stOrigDet->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $mapaOrig = [];
            foreach ($origRows as $or) {
                $mapaOrig[((int) $or['producto_maestro_id']) . ':' . ((int) $or['lote_id'])] = $or;
            }

            $mapaInput = [];
            foreach ($detallesIn as $din) {
                $k = ((int) ($din['producto_maestro_id'] ?? 0)) . ':' . ((int) ($din['lote_id'] ?? 0));
                $mapaInput[$k] = $din;
            }

            $stUpdEnvDet = $pdo->prepare("
                UPDATE ventas.consignacion_envio_detalles
                SET cantidad_entregada = ?,
                    cantidad_rota_merma = ?,
                    observacion_incidencia = ?
                WHERE envio_id = ? AND producto_maestro_id = ? AND lote_id = ?
            ");

            $lineasMerma = [];
            $lineasRetornoSano = [];
            $totalEntregadasViaje = 0;
            $totalMermasViaje = 0;

            foreach ($mapaOrig as $k => $orig) {
                if (!isset($mapaInput[$k])) {
                    throw new Exception("Falta el conteo de confirmación para {$orig['producto_nombre']}.");
                }
                $in = $mapaInput[$k];
                $enviada = (int) $orig['cantidad_enviada'];
                $entregada = (int) ($in['cantidad_entregada'] ?? 0);
                $rota = (int) ($in['cantidad_rota_merma'] ?? 0);
                $obsInc = trim((string) ($in['observacion_incidencia'] ?? ''));

                if ($entregada < 0 || $rota < 0) {
                    throw new Exception("Las cantidades no pueden ser negativas en {$orig['producto_nombre']}.");
                }
                if (($entregada + $rota) > $enviada) {
                    throw new Exception("En {$orig['producto_nombre']}: entregadas ({$entregada}) + rotas ({$rota}) no puede superar lo enviado ({$enviada}).");
                }
                if ($rota > 0 && $obsInc === '') {
                    throw new Exception("Debe especificar la observación de incidencia para las {$rota} unidades rotas de {$orig['producto_nombre']}.");
                }

                $stUpdEnvDet->execute([
                    $entregada,
                    $rota,
                    $obsInc !== '' ? $obsInc : null,
                    $envioId,
                    (int) $orig['producto_maestro_id'],
                    (int) $orig['lote_id']
                ]);

                $totalEntregadasViaje += $entregada;
                $totalMermasViaje += $rota;

                if ($rota > 0) {
                    $lineasMerma[] = [
                        'producto_maestro_id' => (int) $orig['producto_maestro_id'],
                        'lote_id' => (int) $orig['lote_id'],
                        'cantidad' => $rota,
                        'costo' => round((float) ($orig['costo_promedio'] ?? 0), 2),
                        'obs' => $obsInc,
                        'sku' => $orig['sku'],
                    ];
                }

                if ($tipoViaje === 'RETORNO' && $entregada > 0) {
                    $lineasRetornoSano[] = [
                        'producto_maestro_id' => (int) $orig['producto_maestro_id'],
                        'lote_id' => (int) $orig['lote_id'],
                        'cantidad' => $entregada,
                    ];
                }
            }

            // Marcar viaje como ENTREGADO, guardar recepción/calificación y liberar Chofer y Vehículo a DISPONIBLE
            $pdo->prepare("
                UPDATE ventas.consignacion_envios
                SET estado = 'ENTREGADO',
                    fecha_confirmacion = CURRENT_TIMESTAMP,
                    recibido_por = ?,
                    calificacion_viaje = ?,
                    observaciones = COALESCE(?, observaciones)
                WHERE id = ?
            ")->execute([$recibidoPor, $calificacionViaje, $obsViajeConf, $envioId]);

            $pdo->prepare("UPDATE identidad.choferes SET estado_logistico = 'DISPONIBLE' WHERE empleado_id = ? AND estado_logistico = 'EN_RUTA'")
                ->execute([$choferId]);
            $pdo->prepare("UPDATE ventas.vehiculos SET estado = 'DISPONIBLE' WHERE id = ? AND estado = 'EN_RUTA'")
                ->execute([$vehiculoId]);

            // Obtener detalles de la consignación para detectar almacén y sincronizar
            $stDetCsg = $pdo->prepare("SELECT * FROM ventas.consignaciones_detalle WHERE consignacion_id = ? ORDER BY producto_maestro_id ASC, lote_id ASC");
            $stDetCsg->execute([$csgId]);
            $csgDetalles = $stDetCsg->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $almacenOrigenId = detectarAlmacenOrigenConsignacion($pdo, $csg, $csgDetalles);

            // Si hubo roturas en ruta -> registrar MERMA_ROTURA en Kardex y rebajar físico + comprometido + lote
            $movMermaId = null;
            if (!empty($lineasMerma)) {
                $obsResumen = implode('; ', array_map(fn($lm) => "{$lm['sku']} (-{$lm['cantidad']}): {$lm['obs']}", $lineasMerma));
                $justMerma = mb_substr(
                    "Merma por rotura en ruta ({$tipoViaje} Viaje #{$numViaje}) • Consignación {$csg['numero_consignacion']}. {$obsResumen}",
                    0,
                    500,
                    'UTF-8'
                );

                $colsMov = obtenerColumnasTabla($pdo, 'inventario', 'movimientos_inventario');
                $mCols = ['tipo_movimiento', 'justificacion', 'supervisor_id', 'documento_referencia_id'];
                $mVals = ['MERMA_ROTURA', $justMerma, $csg['supervisor_id'], $csgId];
                if (isset($colsMov['almacen_id'])) {
                    $mCols[] = 'almacen_id';
                    $mVals[] = $almacenOrigenId;
                }
                if (isset($colsMov['usuario_id'])) {
                    $mCols[] = 'usuario_id';
                    $mVals[] = $usuarioId;
                }
                $phM = implode(', ', array_fill(0, count($mCols), '?'));
                $stMovCab = $pdo->prepare("INSERT INTO inventario.movimientos_inventario (" . implode(', ', $mCols) . ") VALUES ({$phM}) RETURNING id");
                $stMovCab->execute($mVals);
                $movMermaId = (int) $stMovCab->fetchColumn();

                $stMovDet = $pdo->prepare("
                    INSERT INTO inventario.movimiento_inventario_detalles (
                        movimiento_id, producto_maestro_id, lote_id, cantidad_unidades, costo_unitario_referencia
                    ) VALUES (?, ?, ?, ?, ?)
                ");
                $stLockStkMerma = $pdo->prepare("
                    SELECT id, stock_fisico_unidades, stock_comprometido
                    FROM inventario.inventario_stock
                    WHERE producto_maestro_id = ? AND lote_id = ? AND stock_fisico_unidades >= ?
                    ORDER BY CASE WHEN almacen_id = ? THEN 0 ELSE 1 END, id ASC
                    LIMIT 1
                    FOR UPDATE
                ");
                $stUpdStkMerma = $pdo->prepare("
                    UPDATE inventario.inventario_stock
                    SET stock_fisico_unidades = stock_fisico_unidades - ?,
                        stock_comprometido = GREATEST(0, stock_comprometido - ?)
                    WHERE id = ?
                ");
                $stUpdLoteMerma = $pdo->prepare("
                    UPDATE inventario.lotes
                    SET cantidad_actual = GREATEST(0, cantidad_actual - ?)
                    WHERE id = ?
                ");

                foreach ($lineasMerma as $lm) {
                    $stMovDet->execute([
                        $movMermaId,
                        $lm['producto_maestro_id'],
                        $lm['lote_id'],
                        $lm['cantidad'],
                        $lm['costo']
                    ]);

                    $stLockStkMerma->execute([
                        $lm['producto_maestro_id'],
                        $lm['lote_id'],
                        $lm['cantidad'],
                        $almacenOrigenId
                    ]);
                    $stkRow = $stLockStkMerma->fetch(PDO::FETCH_ASSOC);
                    if (!$stkRow) {
                        throw new Exception("Stock físico insuficiente en almacén para asentar la merma de {$lm['sku']}.");
                    }
                    $stUpdStkMerma->execute([$lm['cantidad'], $lm['cantidad'], (int) $stkRow['id']]);
                    $stUpdLoteMerma->execute([$lm['cantidad'], $lm['lote_id']]);
                }
            }

            // Si es RETORNO y regresó mercancía sana -> liberar inmediatamente al stock disponible
            if ($tipoViaje === 'RETORNO' && !empty($lineasRetornoSano)) {
                $stLockStkRet = $pdo->prepare("
                    SELECT id, stock_comprometido
                    FROM inventario.inventario_stock
                    WHERE producto_maestro_id = ? AND lote_id = ? AND stock_comprometido > 0
                    ORDER BY CASE WHEN almacen_id = ? THEN 0 ELSE 1 END, id ASC
                    LIMIT 1
                    FOR UPDATE
                ");
                $stLibStkRet = $pdo->prepare("
                    UPDATE inventario.inventario_stock
                    SET stock_comprometido = GREATEST(0, stock_comprometido - ?)
                    WHERE id = ?
                ");

                foreach ($lineasRetornoSano as $lrs) {
                    $stLockStkRet->execute([$lrs['producto_maestro_id'], $lrs['lote_id'], $almacenOrigenId]);
                    if ($stkR = $stLockStkRet->fetch(PDO::FETCH_ASSOC)) {
                        $stLibStkRet->execute([$lrs['cantidad'], (int) $stkR['id']]);
                    }
                }
            }

            // Recalcular métricas y sincronizar estado de consignación / cantidad_devuelta
            $metricasFin = obtenerMetricasDomicilioPorDetalle($pdo, $csgId);
            if ($tipoViaje === 'DESPACHO') {
                $pendienteDesp = 0;
                foreach ($csgDetalles as $cd) {
                    $k = ((int) $cd['producto_maestro_id']) . ':' . ((int) $cd['lote_id']);
                    $m = $metricasFin[$k] ?? ['despacho_en_ruta' => 0, 'despacho_entregado' => 0, 'despacho_merma' => 0];
                    $pendienteDesp += max(0, (int) $cd['cantidad_despachada'] - ((int) $m['despacho_en_ruta'] + (int) $m['despacho_entregado'] + (int) $m['despacho_merma']));
                }
                if (in_array($csg['estado'], ['PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'DESPACHADA'], true)) {
                    $nuevoEstCsg = ($pendienteDesp > 0) ? 'DESPACHO_PARCIAL' : 'DESPACHADA';
                    $pdo->prepare("UPDATE ventas.consignaciones SET estado = ? WHERE id = ?")->execute([$nuevoEstCsg, $csgId]);
                }
            } else {
                $stSyncDev = $pdo->prepare("
                    UPDATE ventas.consignaciones_detalle
                    SET cantidad_devuelta = ?
                    WHERE consignacion_id = ? AND producto_maestro_id = ? AND lote_id = ?
                ");
                foreach ($csgDetalles as $cd) {
                    $k = ((int) $cd['producto_maestro_id']) . ':' . ((int) $cd['lote_id']);
                    $m = $metricasFin[$k] ?? ['retorno_sano' => 0, 'retorno_merma' => 0];
                    $devSync = min((int) $cd['cantidad_despachada'], (int) $m['retorno_sano'] + (int) $m['retorno_merma']);
                    $stSyncDev->execute([$devSync, $csgId, (int) $cd['producto_maestro_id'], (int) $cd['lote_id']]);
                }
            }

            $stViajesAct = $pdo->prepare("
                SELECT COUNT(*) FROM ventas.consignacion_envios
                WHERE consignacion_id = ? AND estado IN ('PROGRAMADO', 'EN_RUTA')
            ");
            $stViajesAct->execute([$csgId]);
            $quedanViajesActivos = ((int) $stViajesAct->fetchColumn() > 0);

            // Auditoría Momento 3: Confirmación de entrega / incidencias (ENTREGADO)
            registrarAuditoria(
                $pdo,
                $usuarioId,
                $csg['supervisor_id'],
                'CONFIRMAR_VIAJE_CONSIGNACION',
                'ventas.consignacion_envios',
                ['estado' => $envio['estado']],
                [
                    'usuario_confirmo' => $usuarioId,
                    'envio_id' => $envioId,
                    'consignacion_id' => $csgId,
                    'tipo_viaje' => $tipoViaje,
                    'numero_viaje' => $numViaje,
                    'estado' => 'ENTREGADO',
                    'fecha_hora_confirmacion' => date('Y-m-d H:i:s'),
                    'unidades_sanas' => $totalEntregadasViaje,
                    'hubo_merma_rotura' => ($totalMermasViaje > 0),
                    'unidades_merma_rotura' => $totalMermasViaje,
                    'movimiento_merma_id' => $movMermaId,
                    'recibido_por' => $recibidoPor,
                    'calificacion_viaje' => $calificacionViaje,
                ]
            );

            $pdo->commit();

            $msgConf = ($tipoViaje === 'RETORNO')
                ? "Retorno Viaje #{$numViaje} confirmado en almacén ({$totalEntregadasViaje} uds. sanas liberadas al stock" . ($totalMermasViaje > 0 ? ", {$totalMermasViaje} uds. en MERMA_ROTURA" : '') . "). Chofer y vehículo DISPONIBLES."
                : "Entrega Viaje #{$numViaje} confirmada ({$totalEntregadasViaje} uds. entregadas al cliente" . ($totalMermasViaje > 0 ? ", {$totalMermasViaje} uds. registradas en MERMA_ROTURA" : '') . "). Chofer y vehículo DISPONIBLES.";

            responderCsg(true, $msgConf, [
                'consignacion_id' => $csgId,
                'tipo_viaje' => $tipoViaje,
                'merma_registrada' => $totalMermasViaje,
                'listo_para_liquidar' => ($tipoViaje === 'RETORNO' && !$quedanViajesActivos),
            ]);
            break;

        // ====================================================================
        // 4. FASE 2: REGISTRAR RETORNO POST-EVENTO (CONTEO FÍSICO)
        // ====================================================================
        case 'registrar_retorno':
            $csgId = (int) ($datos['consignacion_id'] ?? 0);
            $retornos = is_array($datos['retornos'] ?? null) ? $datos['retornos'] : [];
            $supervisorId = trim((string) ($datos['supervisor_id'] ?? ''));
            $pinAutorizacion = trim((string) ($datos['pin_autorizacion'] ?? ''));

            if ($csgId <= 0 || empty($retornos)) {
                throw new Exception('Debe especificar la consignación y las cantidades de retorno.');
            }

            $supValido = validarPinSupervisor($pdo, $supervisorId, $pinAutorizacion);
            $supervisorIdValido = $supValido['usuario_id'];

            $pdo->beginTransaction();

            $stmtLock = $pdo->prepare("SELECT id, estado, numero_consignacion FROM ventas.consignaciones WHERE id = ? FOR UPDATE");
            $stmtLock->execute([$csgId]);
            $csg = $stmtLock->fetch(PDO::FETCH_ASSOC);

            if (!$csg)
                throw new Exception("Consignación #{$csgId} no encontrada.");
            if ($csg['estado'] !== 'DESPACHADA') {
                throw new Exception("Solo se pueden registrar retornos en consignaciones DESPACHADAS (Estado actual: {$csg['estado']}).");
            }

            $stmtUpdRet = $pdo->prepare("
                UPDATE ventas.consignaciones_detalle
                SET cantidad_devuelta = ?
                WHERE consignacion_id = ? AND producto_maestro_id = ? AND lote_id = ?
            ");
            $stmtGetDet = $pdo->prepare("
                SELECT cantidad_despachada FROM ventas.consignaciones_detalle
                WHERE consignacion_id = ? AND producto_maestro_id = ? AND lote_id = ?
            ");

            $cambiosRetorno = [];
            foreach ($retornos as $ret) {
                $prodId = (int) ($ret['producto_maestro_id'] ?? 0);
                $loteId = (int) ($ret['lote_id'] ?? 0);
                $cantDev = (int) ($ret['cantidad_devuelta'] ?? 0);

                if ($cantDev < 0)
                    throw new Exception('La cantidad devuelta no puede ser negativa.');

                $stmtGetDet->execute([$csgId, $prodId, $loteId]);
                $cantDesp = $stmtGetDet->fetchColumn();
                if ($cantDesp === false) {
                    throw new Exception("El producto #{$prodId} (lote #{$loteId}) no pertenece a esta consignación.");
                }
                if ($cantDev > (int) $cantDesp) {
                    throw new Exception("La cantidad devuelta ({$cantDev}) no puede superar lo despachado ({$cantDesp}) en producto #{$prodId}.");
                }

                $stmtUpdRet->execute([$cantDev, $csgId, $prodId, $loteId]);
                $cambiosRetorno[] = [
                    'producto_maestro_id' => $prodId,
                    'lote_id' => $loteId,
                    'cantidad_devuelta' => $cantDev,
                    'cantidad_consumida' => ((int) $cantDesp - $cantDev),
                ];
            }

            registrarAuditoria(
                $pdo,
                $usuarioId,
                $supervisorIdValido,
                'REGISTRAR_RETORNO_CONSIGNACION',
                'ventas.consignaciones_detalle',
                null,
                [
                    'consignacion_id' => $csgId,
                    'numero_consignacion' => $csg['numero_consignacion'],
                    'detalles_retorno' => $cambiosRetorno,
                ]
            );

            $pdo->commit();

            responderCsg(true, 'Conteo físico y retorno de mercancía asentados correctamente.');
            break;

        // ====================================================================
        // 5. FASE 3: LIQUIDACIÓN FINANCIERA, FACTURA FISCAL (CON IMPUESTOS) Y SPLIT
        // ====================================================================
        case 'liquidar_consignacion':
            $csgId = (int) ($datos['consignacion_id'] ?? 0);
            $tipoNcf = strtoupper(trim((string) ($datos['tipo_ncf'] ?? 'B02')));
            $almacenIdIn = (int) ($datos['almacen_id'] ?? 0);
            $pagosDiferencia = is_array($datos['pagos_diferencia'] ?? null) ? $datos['pagos_diferencia'] : [];
            $reembolsoModo = strtoupper(trim((string) ($datos['reembolso_metodo'] ?? 'EFECTIVO')));
            $reembolsoCtaId = (int) ($datos['reembolso_cuenta_id'] ?? 0);
            $reembolsoRef = trim((string) ($datos['reembolso_referencia'] ?? ''));
            $supervisorId = trim((string) ($datos['supervisor_id'] ?? ''));
            $pinAutorizacion = trim((string) ($datos['pin_autorizacion'] ?? ''));

            if ($csgId <= 0)
                throw new Exception('ID de consignación inválido.');
            if (!in_array($tipoNcf, ['B01', 'B02'], true))
                $tipoNcf = 'B02';

            $supValido = validarPinSupervisor($pdo, $supervisorId, $pinAutorizacion);
            $supervisorIdValido = $supValido['usuario_id'];

            $pdo->beginTransaction();

            // 1. Bloquear consignación
            $stmtLock = $pdo->prepare("
                SELECT c.*, p.documento_identidad, p.nombre_razon_social
                FROM ventas.consignaciones c
                JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
                JOIN identidad.personas p ON p.persona_id = cl.persona_id
                WHERE c.id = ?
                FOR UPDATE OF c
            ");
            $stmtLock->execute([$csgId]);
            $csg = $stmtLock->fetch(PDO::FETCH_ASSOC);

            if (!$csg)
                throw new Exception("Consignación #{$csgId} no encontrada.");

            $esDomLiq = esBoolPg($csg['es_a_domicilio'] ?? false);
            if ($esDomLiq) {
                if (!in_array($csg['estado'], ['DESPACHADA', 'EN_RETORNO', 'DESPACHO_PARCIAL'], true)) {
                    throw new Exception("Esta consignación a domicilio no puede liquidarse en estado {$csg['estado']}.");
                }
                $stChkEnvLiq = $pdo->prepare("
                    SELECT COUNT(*) FILTER (WHERE estado IN ('PROGRAMADO', 'EN_RUTA')) AS activos,
                           COUNT(*) FILTER (WHERE tipo_viaje = 'DESPACHO' AND estado = 'ENTREGADO') AS desp_entregados
                    FROM ventas.consignacion_envios
                    WHERE consignacion_id = ?
                ");
                $stChkEnvLiq->execute([$csgId]);
                $envLiqRow = $stChkEnvLiq->fetch(PDO::FETCH_ASSOC);
                if ((int) ($envLiqRow['activos'] ?? 0) > 0) {
                    throw new Exception('Existen viajes EN RUTA o PROGRAMADOS pendientes de confirmar en Seguimiento antes de liquidar.');
                }
                if ((int) ($envLiqRow['desp_entregados'] ?? 0) <= 0) {
                    throw new Exception('No se puede liquidar una consignación a domicilio sin haber entregado al menos un viaje de despacho.');
                }
            } else {
                if ($csg['estado'] !== 'DESPACHADA') {
                    throw new Exception("Esta consignación ya fue liquidada o cancelada (Estado: {$csg['estado']}).");
                }
            }

            $montoFianza = round((float) $csg['monto_deposito_garantia'], 2);
            $clienteId = $csg['cliente_id'];
            $clienteNombre = trim((string) ($csg['nombre_razon_social'] ?: 'Cliente Consignación'));
            $clienteDoc = trim((string) ($csg['documento_identidad'] ?? ''));
            $numConsignacion = $csg['numero_consignacion'];

            // 2. Obtener detalles y calcular impuestos dinámicos (ITBIS / ISC)
            $stmtDet = $pdo->prepare("
                SELECT cd.producto_maestro_id, cd.lote_id,
                       cd.cantidad_despachada, cd.cantidad_devuelta, cd.cantidad_consumida,
                       cd.precio_pactado_unitario,
                       pm.sku, pm.costo_promedio,
                       COALESCE(NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'), pm.sku) AS producto_nombre
                FROM ventas.consignaciones_detalle cd
                JOIN inventario.productos_maestro pm ON pm.id = cd.producto_maestro_id
                WHERE cd.consignacion_id = ?
                ORDER BY cd.producto_maestro_id ASC, cd.lote_id ASC
            ");
            $stmtDet->execute([$csgId]);
            $detalles = $stmtDet->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if (empty($detalles)) {
                throw new Exception('La consignación no posee artículos registrados.');
            }

            $almacenOrigenId = ($almacenIdIn > 0) ? $almacenIdIn : detectarAlmacenOrigenConsignacion($pdo, $csg, $detalles);
            $metricasDomLiq = $esDomLiq ? obtenerMetricasDomicilioPorDetalle($pdo, $csgId) : [];
            $fiscal = calcularResumenFiscalConsignacion($pdo, $detalles, $esDomLiq, $metricasDomLiq);

            $subtotalConsumo = $fiscal['subtotal_consumo'];
            $impuestosConsumo = $fiscal['impuestos_consumo'];
            $totalFacturar = $fiscal['total_facturar'];

            if ($totalFacturar > 0 && $tipoNcf === 'B01' && $clienteDoc === '') {
                throw new Exception('El comprobante B01 exige que el cliente posea RNC o Cédula registrada.');
            }

            // 3. Validar Split de diferencia si totalFacturar > montoFianza
            $diferenciaPagar = round(max(0.0, $totalFacturar - $montoFianza), 2);
            $excedenteFianza = round(max(0.0, $montoFianza - $totalFacturar), 2);
            $pagosValidos = [];
            $requiereCaja = false;

            if ($diferenciaPagar > 0) {
                $stMet = $pdo->prepare("SELECT id, codigo, descripcion FROM ventas.metodos_pago WHERE id = ? AND activo = TRUE LIMIT 1");
                $refsUsadas = [];
                $totalCubierto = 0.00;

                foreach ($pagosDiferencia as $idxP => $pDif) {
                    $numP = $idxP + 1;
                    $metodoId = (int) ($pDif['metodo_pago_id'] ?? 0);
                    $montoP = round((float) ($pDif['monto'] ?? 0), 2);
                    $devuelta = round(max(0.0, (float) ($pDif['monto_devuelta'] ?? 0)), 2);
                    if ($montoP <= 0)
                        continue;

                    $stMet->execute([$metodoId]);
                    $mpRow = $stMet->fetch(PDO::FETCH_ASSOC);
                    if (!$mpRow)
                        throw new Exception("Pago diferencia #{$numP}: método de pago no válido.");
                    $cod = strtoupper((string) $mpRow['codigo']);
                    if (!in_array($cod, ['EFECTIVO', 'TARJETA', 'TRANSFERENCIA', 'CHEQUE'], true)) {
                        throw new Exception("Método '{$cod}' no permitido para pagar diferencia de consignación.");
                    }

                    if ($cod !== 'EFECTIVO') {
                        $devuelta = 0.00;
                    } elseif ($devuelta >= $montoP) {
                        throw new Exception("Pago #{$numP} (Efectivo): la devuelta no puede ser mayor o igual al monto entregado.");
                    }

                    $neto = round($montoP - $devuelta, 2);
                    if (in_array($cod, ['EFECTIVO', 'TARJETA'], true)) {
                        $requiereCaja = true;
                    }

                    $pgItem = [
                        'metodo_id' => $metodoId,
                        'codigo' => $cod,
                        'monto' => $montoP,
                        'devuelta' => $devuelta,
                        'neto' => $neto,
                        'cuenta' => null,
                        'referencia' => '',
                        'banco_origen' => trim((string) ($pDif['banco_origen'] ?? '')) ?: 'Banco del Cliente',
                        'num_cheque' => '',
                        'banco_emisor' => trim((string) ($pDif['banco_emisor'] ?? '')),
                        'tipo_tarjeta' => 'CREDITO',
                        'marca_tarjeta' => 'VISA',
                        'ultimos_4' => '',
                        'autorizacion' => '',
                        'lote' => trim((string) ($pDif['numero_lote'] ?? '')) ?: null,
                    ];

                    if ($cod === 'TARJETA') {
                        $ult4 = preg_replace('/\D/', '', (string) ($pDif['ultimos_4'] ?? $pDif['ultimos_cuatro'] ?? ''));
                        $aut = trim((string) ($pDif['numero_autorizacion'] ?? ''));
                        if (strlen($ult4) !== 4 || $aut === '') {
                            throw new Exception("Pago #{$numP} (Tarjeta): ingrese los últimos 4 dígitos y el N° de autorización.");
                        }
                        $tipoTj = strtoupper(trim((string) ($pDif['tipo_tarjeta'] ?? 'CREDITO')));
                        $marcaTj = strtoupper(trim((string) ($pDif['marca_tarjeta'] ?? 'VISA')));
                        $pgItem['tipo_tarjeta'] = in_array($tipoTj, ['CREDITO', 'DEBITO'], true) ? $tipoTj : 'CREDITO';
                        $pgItem['marca_tarjeta'] = in_array($marcaTj, ['VISA', 'MASTERCARD', 'AMEX', 'OTRA'], true) ? $marcaTj : 'OTRA';
                        $pgItem['ultimos_4'] = $ult4;
                        $pgItem['autorizacion'] = $aut;
                    } elseif ($cod === 'TRANSFERENCIA') {
                        $ctaId = (int) ($pDif['cuenta_bancaria_id'] ?? 0);
                        $refTrf = trim((string) ($pDif['numero_referencia'] ?? ''));
                        if ($ctaId <= 0 || $refTrf === '') {
                            throw new Exception("Pago #{$numP} (Transferencia): seleccione cuenta bancaria DOP y número de referencia.");
                        }
                        $ctaRow = validarCuentaBancariaDop($pdo, $ctaId);
                        $claveR = $ctaId . '|' . strtoupper($refTrf);
                        if (in_array($claveR, $refsUsadas, true)) {
                            throw new Exception("La referencia «{$refTrf}» está repetida en dos líneas del pago.");
                        }
                        $refsUsadas[] = $claveR;
                        verificarReferenciaBancariaLibre($pdo, $ctaId, $refTrf, $ctaRow['nombre_banco']);
                        $pgItem['cuenta'] = $ctaRow;
                        $pgItem['referencia'] = $refTrf;
                    } elseif ($cod === 'CHEQUE') {
                        $numCh = trim((string) ($pDif['numero_cheque'] ?? $pDif['numero_referencia'] ?? ''));
                        $banCh = trim((string) ($pDif['banco_emisor'] ?? ''));
                        $ctaId = (int) ($pDif['cuenta_bancaria_id'] ?? 0);
                        if ($numCh === '' || $banCh === '') {
                            throw new Exception("Pago #{$numP} (Cheque): indique banco emisor y número de cheque.");
                        }
                        if ($ctaId > 0) {
                            $ctaRow = validarCuentaBancariaDop($pdo, $ctaId);
                            $claveR = $ctaId . '|' . strtoupper($numCh);
                            if (in_array($claveR, $refsUsadas, true)) {
                                throw new Exception("El cheque «{$numCh}» está repetido en el pago.");
                            }
                            $refsUsadas[] = $claveR;
                            verificarReferenciaBancariaLibre($pdo, $ctaId, $numCh, $ctaRow['nombre_banco']);
                            $pgItem['cuenta'] = $ctaRow;
                        }
                        $pgItem['num_cheque'] = $numCh;
                        $pgItem['banco_emisor'] = $banCh;
                    }

                    $totalCubierto = round($totalCubierto + $neto, 2);
                    $pagosValidos[] = $pgItem;
                }

                // Consolidar múltiples líneas de EFECTIVO en una sola
                $consolidados = [];
                $idxEf = null;
                foreach ($pagosValidos as $pg) {
                    if ($pg['codigo'] === 'EFECTIVO') {
                        if ($idxEf === null) {
                            $idxEf = count($consolidados);
                            $consolidados[] = $pg;
                        } else {
                            $consolidados[$idxEf]['monto'] = round($consolidados[$idxEf]['monto'] + $pg['monto'], 2);
                            $consolidados[$idxEf]['devuelta'] = round($consolidados[$idxEf]['devuelta'] + $pg['devuelta'], 2);
                            $consolidados[$idxEf]['neto'] = round($consolidados[$idxEf]['neto'] + $pg['neto'], 2);
                        }
                    } else {
                        $consolidados[] = $pg;
                    }
                }
                $pagosValidos = $consolidados;

                if (abs($totalCubierto - $diferenciaPagar) > 0.02) {
                    throw new Exception(
                        'El total neto en métodos de pago (RD$ ' . number_format($totalCubierto, 2) .
                        ') debe cuadrar exactamente con la diferencia a cobrar (RD$ ' . number_format($diferenciaPagar, 2) . ').'
                    );
                }
            }

            // Validar reembolso de excedente de fianza
            $ctaReembolso = null;
            if ($excedenteFianza > 0) {
                if ($reembolsoModo === 'TRANSFERENCIA') {
                    if ($reembolsoCtaId <= 0 || $reembolsoRef === '') {
                        throw new Exception('Para reembolsar el excedente por Transferencia Bancaria debe elegir la cuenta DOP y la referencia.');
                    }
                    $ctaReembolso = validarCuentaBancariaDop($pdo, $reembolsoCtaId);
                    verificarReferenciaBancariaLibre($pdo, $reembolsoCtaId, $reembolsoRef, $ctaReembolso['nombre_banco']);
                } else {
                    $reembolsoModo = 'EFECTIVO';
                    $requiereCaja = true;
                }
            }

            // Verificar sesión de caja abierta
            $sesionCajaId = obtenerSesionCajaAbiertaCsg($pdo, $usuarioId, $personaId, $requiereCaja);
            $facSesNullable = columnaEsNullable($pdo, 'ventas', 'facturas', 'sesion_caja_id');

            if ($requiereCaja && !$sesionCajaId) {
                throw new Exception('Para cobros o reembolsos en Efectivo/Tarjeta debes tener una sesión de caja ABIERTA en Control de Caja.');
            }
            if ($totalFacturar > 0 && !$sesionCajaId && !$facSesNullable) {
                throw new Exception('Debes tener una sesión de caja ABIERTA en Control de Caja para emitir la factura fiscal de liquidación.');
            }

            $facturaIdGenerada = null;
            $numeroFacturaGenerada = null;
            $ncfGenerado = null;

            // 4. Emisión de Factura Fiscal si hubo consumo
            if ($totalFacturar > 0) {
                $stmtSec = $pdo->prepare("
                    SELECT id, secuencia_actual, secuencia_hasta, fecha_vencimiento
                    FROM ventas.secuencias_fiscales_dgii
                    WHERE tipo_comprobante = ? AND estado = 'ACTIVO'
                    ORDER BY id ASC LIMIT 1 FOR UPDATE
                ");
                $stmtSec->execute([$tipoNcf]);
                $secRow = $stmtSec->fetch(PDO::FETCH_ASSOC);

                if (!$secRow) {
                    throw new Exception("No existe una secuencia fiscal DGII activa para {$tipoNcf}. Configúrala en Secuencias Fiscales.");
                }
                if ($secRow['fecha_vencimiento'] < date('Y-m-d')) {
                    $pdo->prepare("UPDATE ventas.secuencias_fiscales_dgii SET estado = 'VENCIDO' WHERE id = ?")->execute([$secRow['id']]);
                    throw new Exception("La secuencia fiscal {$tipoNcf} venció el {$secRow['fecha_vencimiento']}.");
                }

                $secuenciaDgiiId = (int) $secRow['id'];
                $secActual = (int) $secRow['secuencia_actual'];
                $secHasta = (int) $secRow['secuencia_hasta'];

                if ($secActual > $secHasta) {
                    $pdo->prepare("UPDATE ventas.secuencias_fiscales_dgii SET estado = 'AGOTADO' WHERE id = ?")->execute([$secuenciaDgiiId]);
                    throw new Exception("La secuencia fiscal {$tipoNcf} está agotada.");
                }

                $ncfGenerado = $tipoNcf . str_pad((string) $secActual, 8, '0', STR_PAD_LEFT);
                if ($secActual < $secHasta) {
                    $pdo->prepare("UPDATE ventas.secuencias_fiscales_dgii SET secuencia_actual = secuencia_actual + 1 WHERE id = ?")->execute([$secuenciaDgiiId]);
                } else {
                    $pdo->prepare("UPDATE ventas.secuencias_fiscales_dgii SET estado = 'AGOTADO' WHERE id = ?")->execute([$secuenciaDgiiId]);
                }

                $facSeq = $pdo->query("SELECT pg_get_serial_sequence('ventas.facturas', 'id')")->fetchColumn() ?: 'ventas.facturas_id_seq';
                $facturaIdGenerada = (int) $pdo->query("SELECT nextval('{$facSeq}')")->fetchColumn();
                $numeroFacturaGenerada = 'FAC-' . date('Ymd') . '-' . str_pad((string) $facturaIdGenerada, 5, '0', STR_PAD_LEFT);

                $pdo->prepare("
                    INSERT INTO ventas.facturas (
                        id, numero_factura, sesion_caja_id, cliente_id, vendedor_id,
                        secuencia_dgii_id, tipo_ncf, ncf, condicion_pago,
                        monto_subtotal, monto_descuento, monto_impuestos, monto_total,
                        estado, fecha_emision, origen_venta, rnc_cedula_cliente, razon_social_cliente,
                        moneda_id, tasa_cambio
                    ) VALUES (
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, 'CONTADO',
                        ?, 0.00, ?, ?,
                        'PAGADA', CURRENT_TIMESTAMP, 'CONSIGNACION', ?, ?,
                        1, 1.0000
                    )
                ")->execute([
                            $facturaIdGenerada,
                            $numeroFacturaGenerada,
                            $sesionCajaId,
                            $clienteId,
                            $usuarioId,
                            $secuenciaDgiiId,
                            $tipoNcf,
                            $ncfGenerado,
                            $subtotalConsumo,
                            $impuestosConsumo,
                            $totalFacturar,
                            $clienteDoc !== '' ? $clienteDoc : null,
                            $clienteNombre
                        ]);

                // Insertar factura_detalle y factura_detalle_impuestos (consolidados por producto_maestro_id)
                $stFacDet = $pdo->prepare("
                    INSERT INTO ventas.factura_detalle (
                        factura_id, producto_maestro_id, cantidad_unidades, precio_unitario_his,
                        codigo_barra_id, factor_conversion, cantidad_presentacion, costo_unitario_hist,
                        promocion_aplicada, monto_descuento, monto_impuestos, monto_subtotal
                    ) VALUES (?, ?, ?, ?, NULL, 1, ?, ?, NULL, 0.00, ?, ?)
                ");
                $stFacDetImp = $pdo->prepare("
                    INSERT INTO ventas.factura_detalle_impuestos (
                        factura_id, producto_maestro_id, impuesto_id, base_imponible,
                        tipo_calculo_aplicado, tasa_aplicada, monto_impuesto
                    ) VALUES (?, ?, ?, ?, ?, ?, ?)
                ");

                foreach ($fiscal['lineas_factura'] as $ln) {
                    $stFacDet->execute([
                        $facturaIdGenerada,
                        $ln['producto_maestro_id'],
                        $ln['cantidad_unidades'],
                        $ln['precio_unitario_his'],
                        $ln['cantidad_unidades'],
                        $ln['costo_unitario_hist'],
                        $ln['monto_impuestos'],
                        $ln['monto_subtotal']
                    ]);

                    foreach ($ln['impuestos_detalle'] as $di) {
                        $stFacDetImp->execute([
                            $facturaIdGenerada,
                            $ln['producto_maestro_id'],
                            $di['impuesto_id'],
                            $di['base_imponible'],
                            $di['tipo_calculo_aplicado'],
                            $di['tasa_aplicada'],
                            $di['monto_impuesto']
                        ]);
                    }
                }

                $pdo->prepare("INSERT INTO ventas.consignacion_facturas (consignacion_id, factura_id) VALUES (?, ?)")
                    ->execute([$csgId, $facturaIdGenerada]);

                // 5. Aplicar Fianza como SALDO_FAVOR (sesion_caja_id = NULL)
                $fianzaAplicada = round(min($totalFacturar, $montoFianza), 2);
                if ($fianzaAplicada > 0) {
                    $metodoSaldoFavorId = (int) ($pdo->query("SELECT id FROM ventas.metodos_pago WHERE UPPER(codigo) = 'SALDO_FAVOR' LIMIT 1")->fetchColumn() ?: 5);

                    $stDpF = $pdo->prepare("
                        INSERT INTO tesoreria.detalles_pago (
                            metodo_pago_id, moneda_id, tasa_cambio, monto_pagado, monto_devuelta, sesion_caja_id
                        ) VALUES (?, 1, 1.0000, ?, 0.00, NULL)
                        RETURNING id
                    ");
                    $stDpF->execute([$metodoSaldoFavorId, $fianzaAplicada]);
                    $detFianzaId = (int) $stDpF->fetchColumn();

                    $pdo->prepare("
                        INSERT INTO tesoreria.pago_saldo_favor (detalle_pago_id, cliente_id, origen_saldo, documento_origen_id)
                        VALUES (?, ?, 'CONSIGNACION_GARANTIA', ?)
                    ")->execute([$detFianzaId, $clienteId, $csgId]);

                    $pdo->prepare("INSERT INTO ventas.factura_pagos (factura_id, detalle_pago_id) VALUES (?, ?)")
                        ->execute([$facturaIdGenerada, $detFianzaId]);
                }

                // 6. Registrar pagos de diferencia (Split Universal con subtipos correctos y trigger-safe)
                $colsCh = obtenerColumnasTabla($pdo, 'tesoreria', 'pago_cheque');
                foreach ($pagosValidos as $pg) {
                    $sesPagoDif = in_array($pg['codigo'], ['EFECTIVO', 'TARJETA'], true) ? $sesionCajaId : null;
                    $stInsDif = $pdo->prepare("
                        INSERT INTO tesoreria.detalles_pago (
                            metodo_pago_id, moneda_id, tasa_cambio, monto_pagado, monto_devuelta, sesion_caja_id
                        ) VALUES (?, 1, 1.0000, ?, ?, ?)
                        RETURNING id
                    ");
                    $stInsDif->execute([$pg['metodo_id'], $pg['monto'], $pg['devuelta'], $sesPagoDif]);
                    $detDifId = (int) $stInsDif->fetchColumn();

                    $pdo->prepare("INSERT INTO ventas.factura_pagos (factura_id, detalle_pago_id) VALUES (?, ?)")
                        ->execute([$facturaIdGenerada, $detDifId]);

                    if ($pg['codigo'] === 'TARJETA') {
                        $pdo->prepare("
                            INSERT INTO tesoreria.pago_tarjeta (
                                detalle_pago_id, tipo_tarjeta, marca_tarjeta, ultimos_4_digitos, numero_autorizacion, numero_lote
                            ) VALUES (?, ?, ?, ?, ?, ?)
                        ")->execute([
                                    $detDifId,
                                    $pg['tipo_tarjeta'],
                                    $pg['marca_tarjeta'],
                                    $pg['ultimos_4'],
                                    $pg['autorizacion'],
                                    $pg['lote']
                                ]);
                    } elseif ($pg['codigo'] === 'TRANSFERENCIA') {
                        $ctaId = (int) $pg['cuenta']['id'];
                        $pdo->prepare("
                            INSERT INTO tesoreria.pago_transferencia (
                                detalle_pago_id, banco_origen, cuenta_bancaria_id, numero_referencia, fecha_transferencia, titular_origen
                            ) VALUES (?, ?, ?, ?, CURRENT_DATE, ?)
                        ")->execute([$detDifId, $pg['banco_origen'], $ctaId, $pg['referencia'], $clienteNombre]);

                        registrarMovimientoBancarioTriggerSafe(
                            $pdo,
                            $ctaId,
                            'TRANSFERENCIA_ENTRADA',
                            $pg['neto'],
                            $pg['referencia'],
                            "Liquidación Consignación {$numConsignacion} • {$numeroFacturaGenerada} ({$clienteNombre})",
                            $usuarioId,
                            $detDifId
                        );
                    } elseif ($pg['codigo'] === 'CHEQUE') {
                        $ctaId = $pg['cuenta'] ? (int) $pg['cuenta']['id'] : null;
                        $chCols = ['detalle_pago_id', 'numero_cheque', 'banco_emisor', 'cuenta_bancaria_id', 'estado_cheque'];
                        $chVals = [$detDifId, $pg['num_cheque'], $pg['banco_emisor'], $ctaId, 'RECIBIDO'];
                        if (isset($colsCh['titular_cheque'])) {
                            $chCols[] = 'titular_cheque';
                            $chVals[] = $clienteNombre;
                        }
                        if (isset($colsCh['fecha_emision'])) {
                            $chCols[] = 'fecha_emision';
                            $chVals[] = date('Y-m-d');
                        }
                        if (isset($colsCh['fecha_deposito'])) {
                            $chCols[] = 'fecha_deposito';
                            $chVals[] = $ctaId ? date('Y-m-d') : null;
                        }
                        $phCh = implode(', ', array_fill(0, count($chCols), '?'));
                        $pdo->prepare("INSERT INTO tesoreria.pago_cheque (" . implode(', ', $chCols) . ") VALUES ({$phCh})")
                            ->execute($chVals);

                        if ($ctaId !== null && $ctaId > 0) {
                            registrarMovimientoBancarioTriggerSafe(
                                $pdo,
                                $ctaId,
                                'CHEQUE_ENTRADA',
                                $pg['neto'],
                                $pg['num_cheque'],
                                "Cheque Liquidación Consignación {$numConsignacion} • {$numeroFacturaGenerada}",
                                $usuarioId,
                                $detDifId
                            );
                        }
                    }
                }

                // 7. Kardex SALIDA_VENTA (con almacen_id y usuario_id si existen)
                $colsMov = obtenerColumnasTabla($pdo, 'inventario', 'movimientos_inventario');
                $mCols = ['tipo_movimiento', 'justificacion', 'supervisor_id', 'documento_referencia_id'];
                $mVals = ['SALIDA_VENTA', "Salida por liquidación consignación {$numConsignacion} ({$numeroFacturaGenerada})", $supervisorIdValido, $facturaIdGenerada];
                if (isset($colsMov['almacen_id'])) {
                    $mCols[] = 'almacen_id';
                    $mVals[] = $almacenOrigenId;
                }
                if (isset($colsMov['usuario_id'])) {
                    $mCols[] = 'usuario_id';
                    $mVals[] = $usuarioId;
                }
                $phM = implode(', ', array_fill(0, count($mCols), '?'));
                $stKCab = $pdo->prepare("INSERT INTO inventario.movimientos_inventario (" . implode(', ', $mCols) . ") VALUES ({$phM}) RETURNING id");
                $stKCab->execute($mVals);
                $kardexId = (int) $stKCab->fetchColumn();

                $stKDet = $pdo->prepare("
                    INSERT INTO inventario.movimiento_inventario_detalles (
                        movimiento_id, producto_maestro_id, lote_id, cantidad_unidades, costo_unitario_referencia
                    ) VALUES (?, ?, ?, ?, ?)
                ");
                foreach ($detalles as $d) {
                    $pmK = (int) $d['producto_maestro_id'];
                    $ltK = (int) $d['lote_id'];
                    if ($esDomLiq) {
                        $mK = $metricasDomLiq[$pmK . ':' . $ltK] ?? ['despacho_entregado' => 0, 'retorno_sano' => 0, 'retorno_merma' => 0];
                        $cons = max(0, (int) $mK['despacho_entregado'] - ((int) $mK['retorno_sano'] + (int) $mK['retorno_merma']));
                    } else {
                        $cons = max(0, (int) $d['cantidad_despachada'] - (int) $d['cantidad_devuelta']);
                    }
                    if ($cons > 0) {
                        $stKDet->execute([
                            $kardexId,
                            $pmK,
                            $ltK,
                            $cons,
                            round((float) $d['costo_promedio'], 2)
                        ]);
                    }
                }
            }

            // 8. Reembolso de excedente de fianza (tanto si hubo consumo menor como si consumo = 0)
            if ($excedenteFianza > 0) {
                $conceptoReem = ($totalFacturar > 0)
                    ? "Devolución excedente fianza consignación {$numConsignacion} ({$clienteNombre})"
                    : "Reembolso total fianza consignación sin consumo {$numConsignacion} ({$clienteNombre})";

                if ($reembolsoModo === 'TRANSFERENCIA' && $ctaReembolso) {
                    registrarMovimientoBancarioTriggerSafe(
                        $pdo,
                        (int) $ctaReembolso['id'],
                        'TRANSFERENCIA_SALIDA',
                        $excedenteFianza,
                        $reembolsoRef,
                        $conceptoReem,
                        $usuarioId,
                        null
                    );
                } else {
                    $pdo->prepare("
                        INSERT INTO ventas.movimiento_caja (sesion_caja_id, tipo_movimiento, monto, concepto, supervisor_id)
                        VALUES (?, 'EGRESO', ?, ?, ?)
                    ")->execute([$sesionCajaId, $excedenteFianza, mb_substr($conceptoReem, 0, 255, 'UTF-8'), $supervisorIdValido]);
                }
            }

            // 9. Descarga y liberación segura de inventario_stock + lotes (detecta el almacén exacto con stock_comprometido)
            $stLockAlm = $pdo->prepare("
                SELECT id, almacen_id, stock_fisico_unidades, stock_comprometido
                FROM inventario.inventario_stock
                WHERE producto_maestro_id = ? AND lote_id = ?
                  AND stock_comprometido >= ?
                ORDER BY CASE WHEN almacen_id = ? THEN 0 ELSE 1 END, id ASC
                LIMIT 1
                FOR UPDATE
            ");
            $stUpdStock = $pdo->prepare("
                UPDATE inventario.inventario_stock
                SET stock_fisico_unidades = stock_fisico_unidades - ?,
                    stock_comprometido    = stock_comprometido - ?
                WHERE id = ?
            ");
            $stUpdLote = $pdo->prepare("
                UPDATE inventario.lotes
                SET cantidad_actual = GREATEST(0, cantidad_actual - ?)
                WHERE id = ? AND id > 0
            ");

            foreach ($detalles as $d) {
                $prodId = (int) $d['producto_maestro_id'];
                $loteId = (int) $d['lote_id'];
                $desp = (int) $d['cantidad_despachada'];

                if ($esDomLiq) {
                    // En domicilio: las mermas ya se rebajaron de físico/comprometido/lote (MERMA_ROTURA)
                    // y el retorno sano ya se liberó de stock_comprometido al llegar al almacén.
                    $mD = $metricasDomLiq[$prodId . ':' . $loteId] ?? [
                        'despacho_entregado' => 0,
                        'despacho_merma' => 0,
                        'retorno_sano' => 0,
                        'retorno_merma' => 0,
                    ];
                    $cons = max(0, (int) $mD['despacho_entregado'] - ((int) $mD['retorno_sano'] + (int) $mD['retorno_merma']));
                    $yaLiberadoOMermado = (int) $mD['despacho_merma'] + (int) $mD['retorno_merma'] + (int) $mD['retorno_sano'];
                    $compALiberar = max(0, $desp - $yaLiberadoOMermado);
                } else {
                    $dev = (int) $d['cantidad_devuelta'];
                    $cons = max(0, $desp - $dev);
                    $compALiberar = $desp;
                }

                if ($cons <= 0 && $compALiberar <= 0) {
                    continue;
                }

                $stLockAlm->execute([$prodId, $loteId, $compALiberar, $almacenOrigenId]);
                $stkRow = $stLockAlm->fetch(PDO::FETCH_ASSOC);

                if (!$stkRow) {
                    throw new Exception("No se encontró el stock comprometido ({$compALiberar} uds.) del producto #{$prodId} (lote #{$loteId}) para liberar/descargar.");
                }
                if ($cons > (int) $stkRow['stock_fisico_unidades']) {
                    throw new Exception("Stock físico insuficiente en almacén #{$stkRow['almacen_id']} para descargar {$cons} uds. del producto #{$prodId}.");
                }

                $stUpdStock->execute([$cons, $compALiberar, (int) $stkRow['id']]);
                if ($cons > 0 && $loteId > 0) {
                    $stUpdLote->execute([$cons, $loteId]);
                }
            }

            // 10. Marcar consignación como LIQUIDADA
            $pdo->prepare("UPDATE ventas.consignaciones SET estado = 'LIQUIDADA' WHERE id = ?")->execute([$csgId]);

            registrarAuditoria(
                $pdo,
                $usuarioId,
                $supervisorIdValido,
                'LIQUIDAR_CONSIGNACION',
                'ventas.consignaciones',
                ['estado' => 'DESPACHADA'],
                [
                    'consignacion_id' => $csgId,
                    'numero_consignacion' => $numConsignacion,
                    'estado_final' => 'LIQUIDADA',
                    'subtotal_consumo' => $subtotalConsumo,
                    'impuestos_consumo' => $impuestosConsumo,
                    'total_facturado' => $totalFacturar,
                    'monto_fianza' => $montoFianza,
                    'excedente_reembolso' => $excedenteFianza,
                    'reembolso_modo' => $excedenteFianza > 0 ? $reembolsoModo : null,
                    'factura_id' => $facturaIdGenerada,
                    'numero_factura' => $numeroFacturaGenerada,
                    'ncf' => $ncfGenerado,
                    'botellas_consumidas' => $fiscal['botellas_consumidas'],
                    'botellas_devueltas' => $fiscal['botellas_devueltas'],
                ]
            );

            $pdo->commit();

            $msgFin = $facturaIdGenerada
                ? "Consignación {$numConsignacion} liquidada. Factura {$numeroFacturaGenerada} (NCF: {$ncfGenerado}) por RD$ " . number_format($totalFacturar, 2) . "."
                : "Consignación {$numConsignacion} cerrada sin consumo. Inventario liberado y fianza reembolsada.";

            responderCsg(true, $msgFin, [
                'total_consumido' => $totalFacturar,
                'factura_numero' => $numeroFacturaGenerada,
                'ncf' => $ncfGenerado,
                'factura_id' => $facturaIdGenerada,
            ]);
            break;

        // ====================================================================
        // 6. ENVÍO OPCIONAL DE CORREO ELECTRÓNICO CON PDF CARTA ADJUNTO
        // ====================================================================
        case 'enviar_correo_consignacion':
            $csgId = (int) ($datos['consignacion_id'] ?? $datos['id'] ?? 0);
            $emailDest = trim((string) ($datos['email'] ?? ''));
            $asuntoPer = trim((string) ($datos['asunto'] ?? ''));
            $notaAdic  = trim((string) ($datos['nota_adicional'] ?? ''));

            if ($csgId <= 0) {
                throw new Exception('Identificador de consignación inválido.');
            }

            require_once __DIR__ . '/correo/enviar_correo_consignacion.php';
            $resMail = enviarCorreoConsignacionAlCliente($pdo, $csgId, $emailDest, $asuntoPer, $notaAdic);

            if (!empty($resMail['ok'])) {
                registrarAuditoria(
                    $pdo,
                    $usuarioId,
                    null,
                    'ENVIAR_CORREO_CONSIGNACION',
                    'ventas.consignaciones',
                    null,
                    [
                        'consignacion_id' => $csgId,
                        'correo_destinatario' => $resMail['correo_destinatario'] ?? $emailDest,
                        'asunto' => $asuntoPer,
                        'tiene_nota' => ($notaAdic !== '')
                    ]
                );
                responderCsg(true, $resMail['mensaje'] ?? 'Correo enviado exitosamente.', [
                    'correo_destinatario' => $resMail['correo_destinatario'] ?? $emailDest
                ]);
            }

            responderCsg(false, $resMail['mensaje'] ?? 'No se pudo enviar el correo.', [
                'correo_destinatario' => $resMail['correo_destinatario'] ?? $emailDest
            ], 400);
            break;

        default:
            throw new Exception("Acción no reconocida: '{$accion}'.");
    }

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $msgDb = $e->getMessage();
    $msg = 'Error PostgreSQL [' . $e->getCode() . ']: ' . $msgDb;
    if ($e->getCode() === '23505') {
        $msg = (stripos($msgDb, 'uk_movbanco_ref') !== false)
            ? 'Ese número de referencia bancaria o cheque ya existe en la cuenta seleccionada.'
            : 'Registro duplicado detectado en la base de datos.';
    } elseif ($e->getCode() === '23514') {
        $msg = 'Validación CHECK [23514]: ' . $msgDb;
    }
    responderCsg(false, $msg, ['detalle_tecnico' => $msgDb], 400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    responderCsg(false, $e->getMessage(), [], 400);
}