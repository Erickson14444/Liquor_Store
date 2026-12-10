<?php
/**
 * ============================================================================
 * CONTROLADOR BACKEND: PROCESO DE DELIVERY (PEDIDOS EN VIVO, RETORNO/MERMA, HORARIOS Y ZONAS)
 * Archivo: Ventas y Facturacion/Delivery/procesar_delivery.php
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas afectadas:
 *   - ventas.pedidos_delivery    (Fases 3 y 4: Despacho, Acta de Entrega, Retorno Fallido e Incidencias)
 *   - ventas.facturas            (EMITIDA -> EN_TRANSITO -> ENTREGADA | ANULADA)
 *   - inventario.movimientos_inventario / inventario_stock / lotes (AJUSTE_ENTRADA + MERMA_ROTURA)
 *   - identidad.repartidores     (estado_logistico: BASE / EN_RUTA_CON_ESPACIO)
 *   - ventas.repartidor_horarios (Horarios de trabajo)
 *   - ventas.repartidor_zonas    (Asignación de zonas de cobertura)
 *   - seguridad.auditoria        (Bitácora forense JSONB, incidencias y métricas de eficiencia)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';

header('Content-Type: application/json; charset=utf-8');

if (!$pdo) {
    echo json_encode(['status' => 'error', 'message' => 'No hay conexión activa con PostgreSQL.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$usuarioSesionId = requerirSesionActiva(true);

if (function_exists('usuarioPuedeAccederDelivery') && !usuarioPuedeAccederDelivery()) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Acceso restringido: no posees permisos para el módulo de Delivery.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Admin y Supervisor pueden configurar horarios/zonas; Cajero además puede ver y operar todos los pedidos del local
$puedeGestionarConfig = (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador())
    || !empty($_SESSION['usuario']['es_supervisor']);

$puedeVerTodosPedidos = $puedeGestionarConfig
    || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CREAR_FACTURA'));

$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = trim((string) ($_POST['action'] ?? $_GET['action'] ?? ''));

/**
 * Resuelve el empleado_id del usuario autenticado si es repartidor.
 */
function obtenerMiEmpleadoId(PDO $pdo, string $usuarioId): ?string
{
    $stmt = $pdo->prepare("
        SELECT e.empleado_id
        FROM seguridad.usuarios u
        JOIN identidad.empleados e ON e.persona_id = u.persona_id
        WHERE u.usuario_id = ?
        LIMIT 1
    ");
    $stmt->execute([$usuarioId]);
    $empId = $stmt->fetchColumn();
    return $empId ? (string) $empId : null;
}

/**
 * Sincroniza identidad.repartidores.estado_logistico según pedidos EN_CAMINO y capacidad.
 */
function sincronizarEstadoLogisticoRepartidor(PDO $pdo, string $repartidorId): string
{
    $stmtCap = $pdo->prepare("
        SELECT r.capacidad_pedidos,
               (
                   SELECT COUNT(*)
                   FROM ventas.pedidos_delivery pd
                   WHERE pd.repartidor_id = r.empleado_id
                     AND pd.estado_delivery = 'EN_CAMINO'
               ) AS en_camino
        FROM identidad.repartidores r
        WHERE r.empleado_id = ?
        FOR UPDATE
    ");
    $stmtCap->execute([$repartidorId]);
    $row = $stmtCap->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return 'BASE';
    }

    $enCamino = intval($row['en_camino']);
    $capacidad = max(1, intval($row['capacidad_pedidos']));

    if ($enCamino <= 0) {
        $pdo->prepare("UPDATE identidad.repartidores SET estado_logistico = 'BASE' WHERE empleado_id = ?")
            ->execute([$repartidorId]);
        return 'BASE';
    }

    if ($enCamino < $capacidad) {
        $pdo->prepare("UPDATE identidad.repartidores SET estado_logistico = 'EN_RUTA_CON_ESPACIO' WHERE empleado_id = ?")
            ->execute([$repartidorId]);
        return 'EN_RUTA_CON_ESPACIO';
    }

    foreach (['EN_RUTA_LLENO', 'EN_RUTA', 'OCUPADO', 'EN_RUTA_CON_ESPACIO'] as $candidato) {
        $pdo->exec("SAVEPOINT sp_rep_estado_log");
        try {
            $pdo->prepare("UPDATE identidad.repartidores SET estado_logistico = ? WHERE empleado_id = ?")
                ->execute([$candidato, $repartidorId]);
            $pdo->exec("RELEASE SAVEPOINT sp_rep_estado_log");
            return $candidato;
        } catch (Throwable $e) {
            $pdo->exec("ROLLBACK TO SAVEPOINT sp_rep_estado_log");
        }
    }

    return 'EN_RUTA_CON_ESPACIO';
}

/**
 * Devuelve la lista actualizada de pedidos de delivery (con acta de cierre, cobro e incidencias).
 */
function consultarPedidosDelivery(PDO $pdo, bool $verTodos, ?string $miEmpleadoId): array
{
    $where = '';
    $params = [];
    if (!$verTodos) {
        if ($miEmpleadoId === null) {
            return [];
        }
        $where = 'WHERE pd.repartidor_id = ?';
        $params[] = $miEmpleadoId;
    }

    $colsPd = obtenerColumnasTabla($pdo, 'ventas', 'pedidos_delivery');
    $tieneActa = isset($colsPd['resultado_entrega'], $colsPd['estado_cobro'], $colsPd['observaciones_entrega']);

    $selActa = $tieneActa
        ? "pd.resultado_entrega,
           pd.tipo_incidencia,
           pd.estado_cobro,
           COALESCE(pd.monto_cobrado, 0) AS monto_cobrado,
           COALESCE(pd.diferencia_cobro, 0) AS diferencia_cobro,
           COALESCE(pd.recibido_por, '') AS recibido_por,
           COALESCE(pd.observaciones_entrega, '') AS observaciones_entrega,"
        : "NULL::varchar AS resultado_entrega,
           NULL::varchar AS tipo_incidencia,
           NULL::varchar AS estado_cobro,
           0::numeric AS monto_cobrado,
           0::numeric AS diferencia_cobro,
           ''::varchar AS recibido_por,
           ''::text AS observaciones_entrega,";

    $sql = "
        SELECT pd.id,
               pd.factura_id,
               pd.repartidor_id,
               pd.direccion_destino,
               pd.zona_id,
               pd.estado_delivery,
               {$selActa}
               TO_CHAR(pd.hora_despacho, 'DD/MM/YYYY HH12:MI AM') AS hora_despacho_fmt,
               TO_CHAR(pd.hora_entrega,  'DD/MM/YYYY HH12:MI AM') AS hora_entrega_fmt,
               CASE
                   WHEN pd.hora_despacho IS NOT NULL AND pd.hora_entrega IS NOT NULL
                       THEN ROUND(EXTRACT(EPOCH FROM (pd.hora_entrega - pd.hora_despacho)) / 60.0, 1)
                   WHEN pd.hora_despacho IS NOT NULL AND pd.estado_delivery = 'EN_CAMINO'
                       THEN ROUND(EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - pd.hora_despacho)) / 60.0, 1)
                   ELSE NULL
               END AS minutos_viaje,
               f.numero_factura,
               f.tipo_ncf,
               COALESCE(f.ncf, 'S/C') AS ncf,
               f.condicion_pago,
               f.monto_total,
               f.estado AS estado_factura,
               TO_CHAR(f.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_factura_fmt,
               COALESCE((
                   SELECT STRING_AGG(DISTINCT mp.codigo, ', ')
                   FROM ventas.factura_pagos fp
                   JOIN tesoreria.detalles_pago dp ON dp.id = fp.detalle_pago_id
                   JOIN ventas.metodos_pago mp ON mp.id = dp.metodo_pago_id
                   WHERE fp.factura_id = f.id
               ), CASE WHEN f.condicion_pago = 'CREDITO' THEN 'CREDITO' ELSE '' END) AS metodos_pago_resumen,
               COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente_nombre,
               COALESCE(pc.telefono_principal, '') AS cliente_telefono,
               z.nombre AS zona_nombre,
               z.tarifa_envio,
               z.tiempo_promedio_min,
               e.codigo_empleado AS repartidor_codigo,
               pr.nombre_razon_social AS repartidor_nombre,
               COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
               COALESCE(v.placa, '') AS placa_vehiculo,
               r.estado_logistico
        FROM ventas.pedidos_delivery pd
        JOIN ventas.facturas f          ON f.id = pd.factura_id
        LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
        JOIN ventas.zonas_delivery z    ON z.id = pd.zona_id
        JOIN identidad.repartidores r   ON r.empleado_id = pd.repartidor_id
        LEFT JOIN ventas.vehiculos v    ON v.id = r.vehiculo_id
        JOIN identidad.empleados e      ON e.empleado_id = r.empleado_id
        JOIN identidad.personas pr      ON pr.persona_id = e.persona_id
        {$where}
        ORDER BY CASE pd.estado_delivery
                     WHEN 'PENDIENTE' THEN 0
                     WHEN 'EN_CAMINO' THEN 1
                     WHEN 'ENTREGADO' THEN 2
                     ELSE 3
                 END ASC,
                 pd.id DESC
        LIMIT 150
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

try {
    // =========================================================================
    // CONSULTA GET: DETALLE DE PRODUCTOS, RUTA Y ACTA DE ENTREGA
    // =========================================================================
    if ($metodo === 'GET' && $action === 'detalle_pedido') {
        $pedidoId = intval($_GET['pedido_id'] ?? 0);
        if ($pedidoId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Identificador de pedido inválido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $colsPd = obtenerColumnasTabla($pdo, 'ventas', 'pedidos_delivery');
        $tieneActa = isset($colsPd['resultado_entrega'], $colsPd['estado_cobro'], $colsPd['observaciones_entrega']);
        $tieneUsrCierre = isset($colsPd['usuario_cierre_id']);

        $selActa = $tieneActa
            ? "pd.resultado_entrega,
               pd.tipo_incidencia,
               pd.estado_cobro,
               COALESCE(pd.monto_cobrado, 0) AS monto_cobrado,
               COALESCE(pd.diferencia_cobro, 0) AS diferencia_cobro,
               COALESCE(pd.recibido_por, '') AS recibido_por,
               COALESCE(pd.observaciones_entrega, '') AS observaciones_entrega,"
            : "NULL::varchar AS resultado_entrega,
               NULL::varchar AS tipo_incidencia,
               NULL::varchar AS estado_cobro,
               0::numeric AS monto_cobrado,
               0::numeric AS diferencia_cobro,
               ''::varchar AS recibido_por,
               ''::text AS observaciones_entrega,";

        $selCierre = $tieneUsrCierre
            ? "COALESCE(NULLIF(TRIM(puc.nombre_razon_social), ''), uc.username, '') AS usuario_cierre_nombre,"
            : "''::varchar AS usuario_cierre_nombre,";
        $joinCierre = $tieneUsrCierre
            ? "LEFT JOIN seguridad.usuarios uc ON uc.usuario_id = pd.usuario_cierre_id
               LEFT JOIN identidad.personas puc ON puc.persona_id = uc.persona_id"
            : "";

        $stmtCab = $pdo->prepare("
            SELECT pd.id, pd.factura_id, pd.repartidor_id, pd.direccion_destino, pd.estado_delivery,
                   {$selActa}
                   {$selCierre}
                   TO_CHAR(pd.hora_despacho, 'DD/MM/YYYY HH12:MI AM') AS hora_despacho_fmt,
                   TO_CHAR(pd.hora_entrega,  'DD/MM/YYYY HH12:MI AM') AS hora_entrega_fmt,
                   CASE
                       WHEN pd.hora_despacho IS NOT NULL AND pd.hora_entrega IS NOT NULL
                           THEN ROUND(EXTRACT(EPOCH FROM (pd.hora_entrega - pd.hora_despacho)) / 60.0, 1)
                       WHEN pd.hora_despacho IS NOT NULL AND pd.estado_delivery = 'EN_CAMINO'
                           THEN ROUND(EXTRACT(EPOCH FROM (CURRENT_TIMESTAMP - pd.hora_despacho)) / 60.0, 1)
                       ELSE NULL
                   END AS minutos_viaje,
                   f.numero_factura, f.tipo_ncf, COALESCE(f.ncf, 'S/C') AS ncf, f.condicion_pago, f.monto_total, f.estado AS estado_factura,
                   TO_CHAR(f.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS fecha_factura_fmt,
                   COALESCE((
                       SELECT STRING_AGG(DISTINCT mp.codigo, ', ')
                       FROM ventas.factura_pagos fp
                       JOIN tesoreria.detalles_pago dp ON dp.id = fp.detalle_pago_id
                       JOIN ventas.metodos_pago mp ON mp.id = dp.metodo_pago_id
                       WHERE fp.factura_id = f.id
                   ), CASE WHEN f.condicion_pago = 'CREDITO' THEN 'CREDITO' ELSE '' END) AS metodos_pago_resumen,
                   COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente_nombre,
                   COALESCE(pc.telefono_principal, 'No registrado') AS cliente_telefono,
                   z.nombre AS zona_nombre, z.tarifa_envio, z.tiempo_promedio_min,
                   e.codigo_empleado AS repartidor_codigo, pr.nombre_razon_social AS repartidor_nombre,
                   COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo, COALESCE(v.placa, '') AS placa_vehiculo
            FROM ventas.pedidos_delivery pd
            JOIN ventas.facturas f          ON f.id = pd.factura_id
            LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
            JOIN ventas.zonas_delivery z    ON z.id = pd.zona_id
            JOIN identidad.repartidores r   ON r.empleado_id = pd.repartidor_id
            LEFT JOIN ventas.vehiculos v    ON v.id = r.vehiculo_id
            JOIN identidad.empleados e      ON e.empleado_id = r.empleado_id
            JOIN identidad.personas pr      ON pr.persona_id = e.persona_id
            {$joinCierre}
            WHERE pd.id = ?
            LIMIT 1
        ");
        $stmtCab->execute([$pedidoId]);
        $cab = $stmtCab->fetch(PDO::FETCH_ASSOC);

        if (!$cab) {
            echo json_encode(['status' => 'error', 'message' => 'Pedido de delivery no encontrado.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (!$puedeVerTodosPedidos) {
            $miEmp = obtenerMiEmpleadoId($pdo, $usuarioSesionId);
            if ($miEmp === null || $miEmp !== (string) $cab['repartidor_id']) {
                http_response_code(403);
                echo json_encode(['status' => 'error', 'message' => 'Solo puedes consultar los pedidos asignados a tu ruta.'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        $stmtDet = $pdo->prepare("
            SELECT fd.producto_maestro_id,
                   fd.cantidad_presentacion, fd.factor_conversion, fd.cantidad_unidades,
                   fd.precio_unitario_his, fd.monto_total,
                   pm.sku,
                   COALESCE(NULLIF(TRIM(pm.nombre), ''), pcb.descripcion_presentacion, pm.sku) AS producto_nombre,
                   COALESCE(pcb.descripcion_presentacion, 'Unidad Base (x1)') AS presentacion
            FROM ventas.factura_detalle fd
            JOIN inventario.productos_maestro pm ON pm.id = fd.producto_maestro_id
            LEFT JOIN inventario.producto_codigos_barra pcb ON pcb.id = fd.codigo_barra_id
            WHERE fd.factura_id = ?
            ORDER BY pm.sku ASC
        ");
        $stmtDet->execute([intval($cab['factura_id'])]);
        $detalles = $stmtDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

        echo json_encode([
            'status' => 'success',
            'pedido' => $cab,
            'detalles' => $detalles,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($metodo !== 'POST') {
        echo json_encode(['status' => 'error', 'message' => 'Método no permitido. Use POST.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // FASE 3: DESPACHAR PEDIDO (PENDIENTE -> EN_CAMINO | FACTURA -> EN_TRANSITO)
    // =========================================================================
    if ($action === 'despachar_pedido') {
        $pedidoId = intval($_POST['pedido_id'] ?? 0);
        if ($pedidoId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Pedido inválido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $miEmp = obtenerMiEmpleadoId($pdo, $usuarioSesionId);

        $pdo->beginTransaction();

        $stmtPd = $pdo->prepare("
            SELECT pd.id, pd.factura_id, pd.repartidor_id, pd.estado_delivery,
                   f.numero_factura, f.estado AS estado_factura
            FROM ventas.pedidos_delivery pd
            JOIN ventas.facturas f ON f.id = pd.factura_id
            WHERE pd.id = ?
            FOR UPDATE OF pd, f
        ");
        $stmtPd->execute([$pedidoId]);
        $pd = $stmtPd->fetch(PDO::FETCH_ASSOC);

        if (!$pd) {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Pedido de delivery no encontrado.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!$puedeVerTodosPedidos && ($miEmp === null || $miEmp !== (string) $pd['repartidor_id'])) {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Solo el repartidor asignado, cajero o supervisor puede despachar este pedido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (strtoupper((string) $pd['estado_delivery']) !== 'PENDIENTE') {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => "El pedido ya fue procesado (estado actual: {$pd['estado_delivery']})."], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (strtoupper((string) $pd['estado_factura']) === 'ANULADA') {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => "La factura {$pd['numero_factura']} está ANULADA y no puede despacharse."], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->prepare("
            UPDATE ventas.pedidos_delivery
            SET estado_delivery = 'EN_CAMINO',
                hora_despacho   = CURRENT_TIMESTAMP
            WHERE id = ?
        ")->execute([$pedidoId]);

        $pdo->prepare("
            UPDATE ventas.facturas
            SET estado = 'EN_TRANSITO'
            WHERE id = ?
        ")->execute([intval($pd['factura_id'])]);

        $estadoRepNuevo = sincronizarEstadoLogisticoRepartidor($pdo, (string) $pd['repartidor_id']);

        registrarAuditoria(
            $pdo,
            $usuarioSesionId,
            $puedeGestionarConfig ? $usuarioSesionId : null,
            'DELIVERY_DESPACHAR_PEDIDO',
            'ventas.pedidos_delivery',
            [
                'estado_delivery' => 'PENDIENTE',
                'estado_factura' => $pd['estado_factura'],
            ],
            [
                'pedido_id' => $pedidoId,
                'factura_id' => intval($pd['factura_id']),
                'numero_factura' => $pd['numero_factura'],
                'repartidor_id' => $pd['repartidor_id'],
                'estado_delivery' => 'EN_CAMINO',
                'estado_factura' => 'EN_TRANSITO',
                'estado_logistico' => $estadoRepNuevo,
            ]
        );

        $pdo->commit();

        $pedidosActualizados = consultarPedidosDelivery($pdo, $puedeVerTodosPedidos, $miEmp);

        echo json_encode([
            'status' => 'success',
            'message' => "Pedido de {$pd['numero_factura']} despachado (EN_CAMINO). Factura bloqueada en EN_TRANSITO.",
            'pedidos' => $pedidosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // FASE 4: REGISTRAR CIERRE DETALLADO DE ENTREGA (COBRO, RECEPTOR, INCIDENCIAS)
    // =========================================================================
    if ($action === 'marcar_entregado') {
        $pedidoId = intval($_POST['pedido_id'] ?? 0);
        $resultadoEntrega = strtoupper(trim((string) ($_POST['resultado_entrega'] ?? 'CONFORME')));
        $tipoIncidencia = strtoupper(trim((string) ($_POST['tipo_incidencia'] ?? 'NINGUNA')));
        $estadoCobro = strtoupper(trim((string) ($_POST['estado_cobro'] ?? 'COBRADO_COMPLETO')));
        $montoCobradoIn = round(floatval($_POST['monto_cobrado'] ?? 0), 2);
        $recibidoPor = trim((string) ($_POST['recibido_por'] ?? ''));
        $observaciones = trim((string) ($_POST['observaciones_entrega'] ?? ''));

        if ($pedidoId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Pedido inválido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!in_array($resultadoEntrega, ['CONFORME', 'CON_INCIDENCIA'], true)) {
            echo json_encode(['status' => 'error', 'message' => 'Resultado de entrega no válido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $tiposIncValidos = [
            'NINGUNA',
            'DISGUSTO_CLIENTE',
            'RETRASO_ENTREGA',
            'PRODUCTO_DANADO',
            'DIFERENCIA_PAGO',
            'DIRECCION_INCORRECTA',
            'ACCIDENTE_RUTA',
            'RECHAZO_CLIENTE',
            'CLIENTE_AUSENTE',
            'OTRO'
        ];
        if (!in_array($tipoIncidencia, $tiposIncValidos, true)) {
            $tipoIncidencia = ($resultadoEntrega === 'CON_INCIDENCIA') ? 'OTRO' : 'NINGUNA';
        }
        if ($resultadoEntrega === 'CONFORME') {
            $tipoIncidencia = 'NINGUNA';
        } elseif ($tipoIncidencia === 'NINGUNA') {
            echo json_encode(['status' => 'error', 'message' => 'Selecciona el tipo de inconveniente reportado en la entrega.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $estadosCobroValidos = ['COBRADO_COMPLETO', 'COBRADO_PARCIAL', 'PAGADO_EN_CAJA', 'CREDITO_CXC', 'NO_COBRADO'];
        if (!in_array($estadoCobro, $estadosCobroValidos, true)) {
            echo json_encode(['status' => 'error', 'message' => 'Estado de cobro no válido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (mb_strlen($recibidoPor, 'UTF-8') < 2) {
            echo json_encode(['status' => 'error', 'message' => 'Indica el nombre de la persona que recibió el pedido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (mb_strlen($recibidoPor, 'UTF-8') > 120) {
            $recibidoPor = mb_substr($recibidoPor, 0, 120, 'UTF-8');
        }
        if ($montoCobradoIn < 0) {
            echo json_encode(['status' => 'error', 'message' => 'El monto cobrado no puede ser negativo.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $huboProblemaCobro = in_array($estadoCobro, ['COBRADO_PARCIAL', 'NO_COBRADO'], true);
        if (($resultadoEntrega === 'CON_INCIDENCIA' || $huboProblemaCobro) && mb_strlen($observaciones, 'UTF-8') < 8) {
            echo json_encode([
                'status' => 'error',
                'message' => 'Debes detallar en las observaciones qué ocurrió con la entrega o con el cobro (mínimo 8 caracteres).'
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $miEmp = obtenerMiEmpleadoId($pdo, $usuarioSesionId);

        $pdo->beginTransaction();

        $stmtPd = $pdo->prepare("
            SELECT pd.id, pd.factura_id, pd.repartidor_id, pd.estado_delivery, pd.hora_despacho,
                   f.numero_factura, f.estado AS estado_factura, f.condicion_pago, f.monto_total,
                   z.nombre AS zona_nombre, z.tiempo_promedio_min
            FROM ventas.pedidos_delivery pd
            JOIN ventas.facturas f       ON f.id = pd.factura_id
            JOIN ventas.zonas_delivery z ON z.id = pd.zona_id
            WHERE pd.id = ?
            FOR UPDATE OF pd, f
        ");
        $stmtPd->execute([$pedidoId]);
        $pd = $stmtPd->fetch(PDO::FETCH_ASSOC);

        if (!$pd) {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Pedido de delivery no encontrado.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!$puedeVerTodosPedidos && ($miEmp === null || $miEmp !== (string) $pd['repartidor_id'])) {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => 'Solo el repartidor asignado, cajero o supervisor puede cerrar esta entrega.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (strtoupper((string) $pd['estado_delivery']) !== 'EN_CAMINO') {
            $pdo->rollBack();
            echo json_encode(['status' => 'error', 'message' => "Solo se pueden marcar como entregados los pedidos EN_CAMINO (actual: {$pd['estado_delivery']})."], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $montoFactura = round(floatval($pd['monto_total'] ?? 0), 2);
        $montoCobradoFinal = 0.00;
        $diferenciaCobro = 0.00;

        if ($estadoCobro === 'COBRADO_COMPLETO') {
            $montoCobradoFinal = ($montoCobradoIn > 0) ? $montoCobradoIn : $montoFactura;
            if ($montoCobradoFinal + 0.01 < $montoFactura) {
                $pdo->rollBack();
                echo json_encode([
                    'status' => 'error',
                    'message' => 'El monto cobrado (RD$ ' . number_format($montoCobradoFinal, 2) . ') es menor al total de la factura (RD$ ' . number_format($montoFactura, 2) . '). Marca el cobro como "Cobrado Parcial" y explica la diferencia.'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $diferenciaCobro = round($montoCobradoFinal - $montoFactura, 2);
        } elseif ($estadoCobro === 'COBRADO_PARCIAL') {
            if ($montoCobradoIn <= 0 || $montoCobradoIn >= $montoFactura) {
                $pdo->rollBack();
                echo json_encode([
                    'status' => 'error',
                    'message' => 'Para "Cobrado Parcial" el monto recibido debe ser mayor a RD$ 0.00 y menor al total de la factura (RD$ ' . number_format($montoFactura, 2) . ').'
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $montoCobradoFinal = $montoCobradoIn;
            $diferenciaCobro = round($montoCobradoFinal - $montoFactura, 2);
            if ($resultadoEntrega === 'CONFORME') {
                $resultadoEntrega = 'CON_INCIDENCIA';
                $tipoIncidencia = 'DIFERENCIA_PAGO';
            }
        } elseif ($estadoCobro === 'NO_COBRADO') {
            $montoCobradoFinal = 0.00;
            $diferenciaCobro = round(-$montoFactura, 2);
            if ($resultadoEntrega === 'CONFORME') {
                $resultadoEntrega = 'CON_INCIDENCIA';
                $tipoIncidencia = 'DIFERENCIA_PAGO';
            }
        } else {
            $montoCobradoFinal = 0.00;
            $diferenciaCobro = 0.00;
        }

        $colsPd = obtenerColumnasTabla($pdo, 'ventas', 'pedidos_delivery');
        $tieneActa = isset($colsPd['resultado_entrega'], $colsPd['estado_cobro'], $colsPd['observaciones_entrega']);

        if ($tieneActa) {
            $sqlEnt = "
                UPDATE ventas.pedidos_delivery
                SET estado_delivery       = 'ENTREGADO',
                    hora_despacho         = COALESCE(hora_despacho, CURRENT_TIMESTAMP),
                    hora_entrega          = CURRENT_TIMESTAMP,
                    resultado_entrega     = ?,
                    tipo_incidencia       = ?,
                    estado_cobro          = ?,
                    monto_cobrado         = ?,
                    diferencia_cobro      = ?,
                    recibido_por          = ?,
                    observaciones_entrega = ?" .
                (isset($colsPd['usuario_cierre_id']) ? ", usuario_cierre_id = ?" : "") . "
                WHERE id = ?
                RETURNING ROUND(EXTRACT(EPOCH FROM (hora_entrega - hora_despacho)) / 60.0, 1) AS minutos_reales
            ";
            $paramsEnt = [
                $resultadoEntrega,
                $tipoIncidencia,
                $estadoCobro,
                $montoCobradoFinal,
                $diferenciaCobro,
                $recibidoPor,
                ($observaciones !== '') ? $observaciones : null,
            ];
            if (isset($colsPd['usuario_cierre_id'])) {
                $paramsEnt[] = $usuarioSesionId;
            }
            $paramsEnt[] = $pedidoId;
            $stmtEnt = $pdo->prepare($sqlEnt);
            $stmtEnt->execute($paramsEnt);
        } else {
            $stmtEnt = $pdo->prepare("
                UPDATE ventas.pedidos_delivery
                SET estado_delivery = 'ENTREGADO',
                    hora_despacho   = COALESCE(hora_despacho, CURRENT_TIMESTAMP),
                    hora_entrega    = CURRENT_TIMESTAMP
                WHERE id = ?
                RETURNING ROUND(EXTRACT(EPOCH FROM (hora_entrega - hora_despacho)) / 60.0, 1) AS minutos_reales
            ");
            $stmtEnt->execute([$pedidoId]);
        }
        $minutosReales = floatval($stmtEnt->fetchColumn() ?: 0);

        $metaMin = max(1, intval($pd['tiempo_promedio_min'] ?? 30));
        $diferenciaMin = round($minutosReales - $metaMin, 1);
        $cumplioMeta = ($minutosReales <= $metaMin);
        $estadoEfic = $cumplioMeta ? 'A_TIEMPO' : 'RETRASO';

        $pdo->prepare("
            UPDATE ventas.facturas
            SET estado = 'ENTREGADA'
            WHERE id = ?
        ")->execute([intval($pd['factura_id'])]);

        $estadoRepNuevo = sincronizarEstadoLogisticoRepartidor($pdo, (string) $pd['repartidor_id']);

        $accionAud = ($resultadoEntrega === 'CON_INCIDENCIA' || $huboProblemaCobro)
            ? 'DELIVERY_ENTREGA_CON_INCIDENCIA'
            : ($cumplioMeta ? 'DELIVERY_ENTREGA_A_TIEMPO' : 'DELIVERY_ENTREGA_CON_RETRASO');

        registrarAuditoria(
            $pdo,
            $usuarioSesionId,
            $puedeGestionarConfig ? $usuarioSesionId : null,
            $accionAud,
            'ventas.pedidos_delivery',
            [
                'estado_delivery' => 'EN_CAMINO',
                'estado_factura' => $pd['estado_factura'],
            ],
            [
                'pedido_id' => $pedidoId,
                'factura_id' => intval($pd['factura_id']),
                'numero_factura' => $pd['numero_factura'],
                'repartidor_id' => $pd['repartidor_id'],
                'zona_nombre' => $pd['zona_nombre'],
                'estado_delivery' => 'ENTREGADO',
                'estado_factura' => 'ENTREGADA',
                'estado_logistico' => $estadoRepNuevo,
                'resultado_entrega' => $resultadoEntrega,
                'tipo_incidencia' => $tipoIncidencia,
                'estado_cobro' => $estadoCobro,
                'monto_factura' => $montoFactura,
                'monto_cobrado' => $montoCobradoFinal,
                'diferencia_cobro' => $diferenciaCobro,
                'recibido_por' => $recibidoPor,
                'observaciones_entrega' => $observaciones,
                'tiempo_promedio_min' => $metaMin,
                'minutos_reales' => $minutosReales,
                'diferencia_min' => $diferenciaMin,
                'eficiencia' => $estadoEfic,
            ]
        );

        $pdo->commit();

        $pedidosActualizados = consultarPedidosDelivery($pdo, $puedeVerTodosPedidos, $miEmp);

        $msgEficiencia = $cumplioMeta
            ? "A tiempo ({$minutosReales} min vs meta de {$metaMin} min)."
            : "Con retraso de +{$diferenciaMin} min ({$minutosReales} min vs meta de {$metaMin} min).";
        $msgNovedad = ($resultadoEntrega === 'CON_INCIDENCIA')
            ? " Registrada con incidencia ({$tipoIncidencia})."
            : " Entrega conforme.";

        echo json_encode([
            'status' => 'success',
            'message' => "Entrega de {$pd['numero_factura']} cerrada.{$msgNovedad} {$msgEficiencia}",
            'pedidos' => $pedidosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // FASE 4B: RETORNO FALLIDO / CANCELAR EN RUTA (ACCIDENTE O RECHAZO TOTAL)
    //   1) Valida PIN de Supervisor
    //   2) Reintegra 100% de los lotes despachados (AJUSTE_ENTRADA)
    //   3) Da de baja definitiva solo las unidades rotas/dañadas (MERMA_ROTURA)
    //   4) Anula la factura y revierte caja / CxC / B04 / banco / cupones
    //   5) Marca pedido CANCELADO, libera al repartidor y audita en JSONB
    // =========================================================================
    if ($action === 'cancelar_retorno_pedido') {
        $pedidoId = intval($_POST['pedido_id'] ?? 0);
        $tipoIncidencia = strtoupper(trim((string) ($_POST['tipo_incidencia'] ?? 'ACCIDENTE_RUTA')));
        $observaciones = trim((string) ($_POST['observaciones_entrega'] ?? ''));
        $supervisorIn = trim((string) ($_POST['supervisor_id'] ?? ''));
        $pinIngresado = trim((string) ($_POST['pin_supervisor'] ?? ''));
        $danadosJson = (string) ($_POST['danados_json'] ?? '[]');

        if ($pedidoId <= 0) {
            throw new Exception('Pedido de delivery inválido.');
        }

        $tiposRetornoValidos = [
            'ACCIDENTE_RUTA',
            'PRODUCTO_DANADO',
            'RECHAZO_CLIENTE',
            'CLIENTE_AUSENTE',
            'DIRECCION_INCORRECTA',
            'OTRO'
        ];
        if (!in_array($tipoIncidencia, $tiposRetornoValidos, true)) {
            $tipoIncidencia = 'OTRO';
        }
        if (mb_strlen($observaciones, 'UTF-8') < 8) {
            throw new Exception('Debes detallar qué ocurrió durante el recorrido o el motivo del retorno (mínimo 8 caracteres).');
        }
        if ($pinIngresado === '') {
            throw new Exception('El PIN de supervisor es obligatorio para cancelar un pedido en ruta y reingresar inventario.');
        }

        $supInfo = validarPinSupervisor($pdo, $supervisorIn, $pinIngresado);
        $supervisorId = $supInfo['usuario_id'];

        $danadosRaw = json_decode($danadosJson, true);
        $danadosPorProd = [];
        if (is_array($danadosRaw)) {
            foreach ($danadosRaw as $itemD) {
                $pmId = intval($itemD['producto_maestro_id'] ?? 0);
                $cantD = intval($itemD['cantidad_danada'] ?? 0);
                if ($pmId > 0 && $cantD > 0) {
                    $danadosPorProd[$pmId] = ($danadosPorProd[$pmId] ?? 0) + $cantD;
                }
            }
        }

        $miEmp = obtenerMiEmpleadoId($pdo, $usuarioSesionId);

        $pdo->beginTransaction();

        // 1. Bloquear pedido y factura
        $stmtPd = $pdo->prepare("
            SELECT pd.id, pd.factura_id, pd.repartidor_id, pd.estado_delivery, pd.hora_despacho,
                   f.numero_factura, f.estado AS estado_factura, f.condicion_pago, f.monto_total,
                   f.cupon_aplicado_id, f.moneda_id, f.tasa_cambio,
                   z.nombre AS zona_nombre
            FROM ventas.pedidos_delivery pd
            JOIN ventas.facturas f       ON f.id = pd.factura_id
            JOIN ventas.zonas_delivery z ON z.id = pd.zona_id
            WHERE pd.id = ?
            FOR UPDATE OF pd, f
        ");
        $stmtPd->execute([$pedidoId]);
        $pd = $stmtPd->fetch(PDO::FETCH_ASSOC);

        if (!$pd) {
            throw new Exception('Pedido de delivery no encontrado.');
        }
        if (!$puedeVerTodosPedidos && ($miEmp === null || $miEmp !== (string) $pd['repartidor_id'])) {
            throw new Exception('Solo el repartidor asignado, cajero o supervisor puede registrar el retorno de este pedido.');
        }
        if (strtoupper((string) $pd['estado_delivery']) !== 'EN_CAMINO') {
            throw new Exception("Solo se puede registrar retorno fallido para pedidos EN_CAMINO (estado actual: {$pd['estado_delivery']}).");
        }
        if (strtoupper((string) $pd['estado_factura']) === 'ANULADA') {
            throw new Exception("La factura {$pd['numero_factura']} ya se encuentra ANULADA.");
        }

        $facturaId = intval($pd['factura_id']);
        $montoFactura = round(floatval($pd['monto_total'] ?? 0), 2);

        $chkDev = $pdo->prepare("SELECT 1 FROM ventas.devoluciones WHERE factura_id = ? LIMIT 1");
        $chkDev->execute([$facturaId]);
        if ($chkDev->fetchColumn()) {
            throw new Exception("La factura {$pd['numero_factura']} ya posee una Nota de Crédito B04 asociada y no puede cancelarse por retorno.");
        }

        // 2. Recuperar movimiento SALIDA_VENTA original y almacén exacto desde auditoría
        $stmtOrigMov = $pdo->prepare("
            SELECT id
            FROM inventario.movimientos_inventario
            WHERE tipo_movimiento = 'SALIDA_VENTA' AND documento_referencia_id = ?
            ORDER BY id DESC
            LIMIT 1
        ");
        $stmtOrigMov->execute([$facturaId]);
        $origMovId = intval($stmtOrigMov->fetchColumn() ?: 0);

        $stAlmAud = $pdo->prepare("
            SELECT (datos_nuevos->>'almacen_id')::int
            FROM seguridad.auditoria
            WHERE accion = 'POS_EMITIR_FACTURA'
              AND (datos_nuevos->>'factura_id')::int = ?
            ORDER BY auditoria_id DESC
            LIMIT 1
        ");
        $stAlmAud->execute([$facturaId]);
        $almacenRest = intval($stAlmAud->fetchColumn() ?: 0);

        if ($almacenRest <= 0) {
            $almacenRest = (int) $pdo->query("
                SELECT id FROM inventario.almacenes
                WHERE activo = TRUE
                ORDER BY CASE WHEN LOWER(nombre) LIKE '%mostrador%' THEN 0 ELSE 1 END, id ASC
                LIMIT 1
            ")->fetchColumn();
        }

        $detsOrig = [];
        if ($origMovId > 0) {
            $stmtOrigDets = $pdo->prepare("
                SELECT d.producto_maestro_id, d.lote_id, d.cantidad_unidades, d.costo_unitario_referencia,
                       pm.sku, COALESCE(NULLIF(TRIM(pm.nombre), ''), pm.sku) AS producto_nombre
                FROM inventario.movimiento_inventario_detalles d
                JOIN inventario.productos_maestro pm ON pm.id = d.producto_maestro_id
                WHERE d.movimiento_id = ?
                ORDER BY d.producto_maestro_id ASC, d.lote_id ASC
            ");
            $stmtOrigDets->execute([$origMovId]);
            $detsOrig = $stmtOrigDets->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        // Validar cantidades dañadas contra el total despachado por producto
        $despachadoPorProd = [];
        foreach ($detsOrig as $d) {
            $pmId = intval($d['producto_maestro_id']);
            $despachadoPorProd[$pmId] = ($despachadoPorProd[$pmId] ?? 0) + intval($d['cantidad_unidades']);
        }
        foreach ($danadosPorProd as $pmId => $cantD) {
            $maxUds = $despachadoPorProd[$pmId] ?? 0;
            if ($cantD > $maxUds) {
                throw new Exception("Las unidades dañadas ({$cantD}) superan las unidades despachadas ({$maxUds}) para el producto #{$pmId}.");
            }
        }

        // 3. Reintegrar 100% del despacho original (AJUSTE_ENTRADA) + dar de baja rotas/dañadas (MERMA_ROTURA)
        $revMovId = null;
        $mermaMovId = null;
        $totalDespachadas = 0;
        $totalDanadas = 0;
        $detalleUnidadesAud = [];

        if (!empty($detsOrig) && $almacenRest > 0) {
            $stRevCab = $pdo->prepare("
                INSERT INTO inventario.movimientos_inventario
                    (tipo_movimiento, justificacion, supervisor_id, documento_referencia_id)
                VALUES ('AJUSTE_ENTRADA', ?, ?, ?)
                RETURNING id
            ");
            $stRevCab->execute([
                "Reintegro por retorno delivery fallido {$pd['numero_factura']} ({$tipoIncidencia}): {$observaciones}",
                $supervisorId,
                $facturaId
            ]);
            $revMovId = intval($stRevCab->fetchColumn());

            $stInsMovDet = $pdo->prepare("
                INSERT INTO inventario.movimiento_inventario_detalles
                    (movimiento_id, producto_maestro_id, lote_id, cantidad_unidades, costo_unitario_referencia)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stSumLote = $pdo->prepare("UPDATE inventario.lotes SET cantidad_actual = cantidad_actual + ? WHERE id = ?");
            $stRestarLote = $pdo->prepare("UPDATE inventario.lotes SET cantidad_actual = GREATEST(0, cantidad_actual - ?) WHERE id = ?");
            $stUpStock = $pdo->prepare("
                INSERT INTO inventario.inventario_stock
                    (almacen_id, producto_maestro_id, lote_id, stock_fisico_unidades, stock_comprometido)
                VALUES (?, ?, ?, ?, 0)
                ON CONFLICT (almacen_id, producto_maestro_id, lote_id)
                DO UPDATE SET stock_fisico_unidades = inventario.inventario_stock.stock_fisico_unidades + EXCLUDED.stock_fisico_unidades
            ");
            $stRestarStock = $pdo->prepare("
                UPDATE inventario.inventario_stock
                SET stock_fisico_unidades = GREATEST(0, stock_fisico_unidades - ?)
                WHERE almacen_id = ? AND producto_maestro_id = ? AND lote_id = ?
            ");

            // 3A. Reintegro completo de los lotes originales
            foreach ($detsOrig as $d) {
                $pmId = intval($d['producto_maestro_id']);
                $loteId = intval($d['lote_id']);
                $qty = intval($d['cantidad_unidades']);
                $costo = floatval($d['costo_unitario_referencia']);

                $stInsMovDet->execute([$revMovId, $pmId, $loteId, $qty, $costo]);
                if ($loteId > 0) {
                    $stSumLote->execute([$qty, $loteId]);
                }
                $stUpStock->execute([$almacenRest, $pmId, $loteId, $qty]);
                $totalDespachadas += $qty;
            }

            // 3B. Si hubo unidades rotas/dañadas, asentar MERMA_ROTURA sobre esos mismos lotes
            $pendDanadoPorProd = $danadosPorProd;
            $lineasMerma = [];

            foreach ($detsOrig as $d) {
                $pmId = intval($d['producto_maestro_id']);
                $loteId = intval($d['lote_id']);
                $qty = intval($d['cantidad_unidades']);
                $costo = floatval($d['costo_unitario_referencia']);
                $pendD = intval($pendDanadoPorProd[$pmId] ?? 0);

                $tomarMerma = min($qty, $pendD);
                if ($tomarMerma > 0) {
                    $lineasMerma[] = [
                        'producto_maestro_id' => $pmId,
                        'lote_id' => $loteId,
                        'cantidad' => $tomarMerma,
                        'costo' => $costo,
                    ];
                    $pendDanadoPorProd[$pmId] = $pendD - $tomarMerma;
                    $totalDanadas += $tomarMerma;
                }

                $detalleUnidadesAud[] = [
                    'producto_maestro_id' => $pmId,
                    'sku' => $d['sku'],
                    'producto' => $d['producto_nombre'],
                    'lote_id' => $loteId,
                    'despachadas' => $qty,
                    'reintegradas_sanas' => $qty - $tomarMerma,
                    'merma_rotura' => $tomarMerma,
                ];
            }

            if (!empty($lineasMerma)) {
                $stMermaCab = $pdo->prepare("
                    INSERT INTO inventario.movimientos_inventario
                        (tipo_movimiento, justificacion, supervisor_id, documento_referencia_id)
                    VALUES ('MERMA_ROTURA', ?, ?, ?)
                    RETURNING id
                ");
                $stMermaCab->execute([
                    "Merma por {$tipoIncidencia} en retorno delivery {$pd['numero_factura']}: {$observaciones}",
                    $supervisorId,
                    $facturaId
                ]);
                $mermaMovId = intval($stMermaCab->fetchColumn());

                foreach ($lineasMerma as $lm) {
                    $stInsMovDet->execute([$mermaMovId, $lm['producto_maestro_id'], $lm['lote_id'], $lm['cantidad'], $lm['costo']]);
                    $stRestarStock->execute([$lm['cantidad'], $almacenRest, $lm['producto_maestro_id'], $lm['lote_id']]);
                    if ($lm['lote_id'] > 0) {
                        $stRestarLote->execute([$lm['cantidad'], $lm['lote_id']]);
                    }
                }
            }
        }

        $totalSanas = max(0, $totalDespachadas - $totalDanadas);

        // 4. Anular la factura y revertir CxC / Caja / B04 / Banco / Cupones
        $pdo->prepare("
            UPDATE ventas.facturas
            SET estado = 'ANULADA', supervisor_anulacion_id = ?
            WHERE id = ?
        ")->execute([$supervisorId, $facturaId]);

        if (strtoupper((string) $pd['condicion_pago']) === 'CREDITO') {
            $stCxc = $pdo->prepare("SELECT id, monto_original, saldo_pendiente, estado FROM ventas.cuentas_por_cobrar WHERE factura_id = ? FOR UPDATE");
            $stCxc->execute([$facturaId]);
            $cxc = $stCxc->fetch(PDO::FETCH_ASSOC);
            if ($cxc) {
                if (floatval($cxc['saldo_pendiente']) < floatval($cxc['monto_original'])) {
                    throw new Exception('No se puede cancelar una factura a crédito que ya posee abonos registrados en CxC.');
                }
                $pdo->prepare("
                    INSERT INTO ventas.ajustes_cxc
                        (cuenta_por_cobrar_id, tipo_ajuste, moneda_id, tasa_cambio, monto_ajuste, saldo_anterior, saldo_restante, justificacion, supervisor_id)
                    VALUES (?, 'ANULACION_FACTURA', ?, ?, ?, ?, 0.00, ?, ?)
                ")->execute([
                            $cxc['id'],
                            intval($pd['moneda_id'] ?? 1),
                            floatval($pd['tasa_cambio'] ?? 1.0),
                            $cxc['saldo_pendiente'],
                            $cxc['saldo_pendiente'],
                            "Retorno delivery fallido {$pd['numero_factura']} ({$tipoIncidencia}): {$observaciones}",
                            $supervisorId,
                        ]);
                $stCxcVerif = $pdo->prepare("SELECT estado FROM ventas.cuentas_por_cobrar WHERE id = ?");
                $stCxcVerif->execute([$cxc['id']]);
                if (strtoupper((string) $stCxcVerif->fetchColumn()) !== 'ANULADA') {
                    $pdo->prepare("UPDATE ventas.cuentas_por_cobrar SET saldo_pendiente = 0.00, estado = 'ANULADA' WHERE id = ?")
                        ->execute([$cxc['id']]);
                }
            }
        } else {
            $stPags = $pdo->prepare("
                SELECT dp.id, mp.codigo, dp.monto_pagado, dp.monto_devuelta, dp.tasa_cambio, dp.sesion_caja_id,
                       psf.origen_saldo, psf.documento_origen_id
                FROM ventas.factura_pagos fp
                JOIN tesoreria.detalles_pago dp ON dp.id = fp.detalle_pago_id
                JOIN ventas.metodos_pago mp ON mp.id = dp.metodo_pago_id
                LEFT JOIN tesoreria.pago_saldo_favor psf ON psf.detalle_pago_id = dp.id
                WHERE fp.factura_id = ?
            ");
            $stPags->execute([$facturaId]);
            foreach ($stPags->fetchAll(PDO::FETCH_ASSOC) ?: [] as $pg) {
                $netoPag = round((floatval($pg['monto_pagado']) - floatval($pg['monto_devuelta'])) * floatval($pg['tasa_cambio']), 2);
                if ($pg['codigo'] === 'EFECTIVO' && !empty($pg['sesion_caja_id']) && $netoPag > 0) {
                    $stSesEst = $pdo->prepare("SELECT estado FROM ventas.sesiones_caja WHERE id = ?");
                    $stSesEst->execute([$pg['sesion_caja_id']]);
                    if ($stSesEst->fetchColumn() === 'ABIERTA') {
                        $pdo->prepare("
                            INSERT INTO ventas.movimiento_caja (sesion_caja_id, tipo_movimiento, monto, concepto, supervisor_id)
                            VALUES (?, 'EGRESO', ?, ?, ?)
                        ")->execute([
                                    $pg['sesion_caja_id'],
                                    $netoPag,
                                    "Reversión efectivo por retorno delivery {$pd['numero_factura']} ({$tipoIncidencia}): {$observaciones}",
                                    $supervisorId,
                                ]);
                    }
                } elseif ($pg['codigo'] === 'SALDO_FAVOR' && $pg['origen_saldo'] === 'DEVOLUCION_B04' && !empty($pg['documento_origen_id'])) {
                    $montoRestaurar = round(floatval($pg['monto_pagado']), 2);
                    $pdo->prepare("
                        UPDATE ventas.devoluciones
                        SET saldo_disponible = LEAST(monto_total, saldo_disponible + ?),
                            estado_saldo = CASE
                                WHEN fecha_vencimiento_saldo < CURRENT_DATE THEN 'VENCIDO'
                                WHEN (saldo_disponible + ?) >= monto_total THEN 'DISPONIBLE'
                                ELSE 'USADO_PARCIAL'
                            END
                        WHERE id = ?
                    ")->execute([$montoRestaurar, $montoRestaurar, intval($pg['documento_origen_id'])]);
                } elseif (in_array($pg['codigo'], ['TRANSFERENCIA', 'CHEQUE'], true)) {
                    // Contra-asiento bancario si existe movimiento espejo y REVERSION_ENTRADA está habilitado
                    $stMovB = $pdo->prepare("
                        SELECT id, cuenta_bancaria_id, monto, referencia
                        FROM tesoreria.movimientos_bancarios
                        WHERE detalle_pago_id = ?
                          AND tipo_movimiento IN ('TRANSFERENCIA_ENTRADA', 'CHEQUE_ENTRADA')
                        LIMIT 1
                    ");
                    $stMovB->execute([intval($pg['id'])]);
                    $movB = $stMovB->fetch(PDO::FETCH_ASSOC);
                    if ($movB) {
                        $pdo->exec("SAVEPOINT sp_rev_banco_deliv");
                        try {
                            $refRev = mb_substr('REV-' . $movB['id'] . '-' . $movB['referencia'], 0, 100, 'UTF-8');
                            $concRev = mb_substr("Reversión por retorno delivery {$pd['numero_factura']} ({$tipoIncidencia})", 0, 255, 'UTF-8');
                            $colsMb = obtenerColumnasTabla($pdo, 'tesoreria', 'movimientos_bancarios');
                            if (isset($colsMb['movimiento_origen_id'])) {
                                $pdo->prepare("
                                    INSERT INTO tesoreria.movimientos_bancarios
                                        (cuenta_bancaria_id, tipo_movimiento, monto, referencia, concepto, fecha_movimiento, usuario_id, detalle_pago_id, movimiento_origen_id)
                                    VALUES (?, 'REVERSION_ENTRADA', ?, ?, ?, CURRENT_DATE, ?, NULL, ?)
                                ")->execute([
                                            intval($movB['cuenta_bancaria_id']),
                                            $movB['monto'],
                                            $refRev,
                                            $concRev,
                                            $supervisorId,
                                            intval($movB['id']),
                                        ]);
                            }
                            $pdo->exec("RELEASE SAVEPOINT sp_rev_banco_deliv");
                        } catch (Throwable $eRevB) {
                            $pdo->exec("ROLLBACK TO SAVEPOINT sp_rev_banco_deliv");
                        }
                    }
                }
            }
        }

        // Restaurar cupón redimido y anular cupón cashback generado por esta factura
        if (!empty($pd['cupon_aplicado_id'])) {
            $pdo->prepare("
                UPDATE promociones.cupones_descuento
                SET estado = CASE WHEN fecha_vencimiento < CURRENT_DATE THEN 'VENCIDO' ELSE 'DISPONIBLE' END,
                    factura_canje_id = NULL
                WHERE id = ?
            ")->execute([intval($pd['cupon_aplicado_id'])]);
        }
        $pdo->prepare("
            UPDATE promociones.cupones_descuento
            SET estado = 'ANULADO'
            WHERE factura_origen_id = ? AND estado = 'DISPONIBLE'
        ")->execute([$facturaId]);

        // 5. Marcar pedido_delivery como CANCELADO con registro completo del incidente
        $colsPd = obtenerColumnasTabla($pdo, 'ventas', 'pedidos_delivery');
        $tieneActa = isset($colsPd['resultado_entrega'], $colsPd['estado_cobro'], $colsPd['observaciones_entrega']);

        if ($tieneActa) {
            $sqlCan = "
                UPDATE ventas.pedidos_delivery
                SET estado_delivery       = 'CANCELADO',
                    hora_despacho         = COALESCE(hora_despacho, CURRENT_TIMESTAMP),
                    hora_entrega          = CURRENT_TIMESTAMP,
                    resultado_entrega     = 'CON_INCIDENCIA',
                    tipo_incidencia       = ?,
                    estado_cobro          = 'NO_COBRADO',
                    monto_cobrado         = 0.00,
                    diferencia_cobro      = ?,
                    recibido_por          = 'Retorno a Local (Cancelado)',
                    observaciones_entrega = ?" .
                (isset($colsPd['usuario_cierre_id']) ? ", usuario_cierre_id = ?" : "") . "
                WHERE id = ?
            ";
            $paramsCan = [$tipoIncidencia, round(-$montoFactura, 2), $observaciones];
            if (isset($colsPd['usuario_cierre_id'])) {
                $paramsCan[] = $usuarioSesionId;
            }
            $paramsCan[] = $pedidoId;
            $pdo->prepare($sqlCan)->execute($paramsCan);
        } else {
            $pdo->prepare("
                UPDATE ventas.pedidos_delivery
                SET estado_delivery = 'CANCELADO',
                    hora_despacho   = COALESCE(hora_despacho, CURRENT_TIMESTAMP),
                    hora_entrega    = CURRENT_TIMESTAMP
                WHERE id = ?
            ")->execute([$pedidoId]);
        }

        // 6. Liberar al repartidor
        $estadoRepNuevo = sincronizarEstadoLogisticoRepartidor($pdo, (string) $pd['repartidor_id']);

        // 7. Auditoría forense JSONB
        registrarAuditoria(
            $pdo,
            $usuarioSesionId,
            $supervisorId,
            'DELIVERY_RETORNO_CANCELADO',
            'ventas.pedidos_delivery',
            [
                'estado_delivery' => 'EN_CAMINO',
                'estado_factura' => $pd['estado_factura'],
                'monto_factura' => $montoFactura,
            ],
            [
                'pedido_id' => $pedidoId,
                'factura_id' => $facturaId,
                'numero_factura' => $pd['numero_factura'],
                'repartidor_id' => $pd['repartidor_id'],
                'zona_nombre' => $pd['zona_nombre'],
                'estado_delivery' => 'CANCELADO',
                'estado_factura' => 'ANULADA',
                'estado_logistico' => $estadoRepNuevo,
                'tipo_incidencia' => $tipoIncidencia,
                'observaciones_entrega' => $observaciones,
                'supervisor_nombre' => $supInfo['nombre_completo'],
                'almacen_id' => $almacenRest,
                'movimiento_reintegro_id' => $revMovId,
                'movimiento_merma_id' => $mermaMovId,
                'total_unidades_despachadas' => $totalDespachadas,
                'total_unidades_sanas' => $totalSanas,
                'total_unidades_danadas' => $totalDanadas,
                'detalle_unidades' => $detalleUnidadesAud,
            ]
        );

        $pdo->commit();

        $pedidosActualizados = consultarPedidosDelivery($pdo, $puedeVerTodosPedidos, $miEmp);
        $msgMerma = ($totalDanadas > 0)
            ? " {$totalSanas} ud(s). reintegradas sanas y {$totalDanadas} ud(s). registradas como MERMA_ROTURA."
            : " {$totalSanas} ud(s). reintegradas sanas a inventario.";

        echo json_encode([
            'status' => 'success',
            'message' => "Retorno de {$pd['numero_factura']} procesado por {$supInfo['nombre_completo']}. Factura anulada.{$msgMerma}",
            'pedidos' => $pedidosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // ACCIONES DE PARAMETRIZACIÓN (HORARIOS Y ZONAS — SOLO ADMIN / SUPERVISOR)
    // =========================================================================
    if (!$puedeGestionarConfig) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Solo Supervisores y Administradores pueden modificar horarios y zonas de repartidores.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 1. GUARDAR / EDITAR HORARIO DE TRABAJO (SOPORTA UNO O MÚLTIPLES DÍAS)
    // -------------------------------------------------------------------------
    if ($action === 'guardar_horario') {
        $repartidorId = trim($_POST['repartidor_id'] ?? '');
        $horaInicio = trim($_POST['hora_inicio'] ?? '');
        $horaFin = trim($_POST['hora_fin'] ?? '');

        $diasRaw = $_POST['dias_semana'] ?? ($_POST['dia_semana'] ?? '');
        $diasInput = is_array($diasRaw) ? $diasRaw : explode(',', (string) $diasRaw);

        $diasSeleccionados = [];
        foreach ($diasInput as $d) {
            $dInt = intval(trim((string) $d));
            if ($dInt >= 1 && $dInt <= 7 && !in_array($dInt, $diasSeleccionados, true)) {
                $diasSeleccionados[] = $dInt;
            }
        }
        sort($diasSeleccionados);

        $origRepartidorId = trim($_POST['orig_repartidor_id'] ?? '');
        $origDiaSemana = intval($_POST['orig_dia_semana'] ?? 0);
        $origDiasRaw = trim($_POST['orig_dias_semana'] ?? '');
        $origHoraInicio = trim($_POST['orig_hora_inicio'] ?? '');

        $origDias = [];
        if ($origDiasRaw !== '') {
            foreach (explode(',', $origDiasRaw) as $od) {
                $odNum = intval(trim($od));
                if ($odNum >= 1 && $odNum <= 7 && !in_array($odNum, $origDias, true)) {
                    $origDias[] = $odNum;
                }
            }
        } elseif ($origDiaSemana >= 1 && $origDiaSemana <= 7) {
            $origDias[] = $origDiaSemana;
        }

        if ($repartidorId === '' || empty($diasSeleccionados) || $horaInicio === '' || $horaFin === '') {
            echo json_encode(['status' => 'error', 'message' => 'Seleccione el Repartidor, al menos un Día de la semana, la Hora de Inicio y la Hora de Fin.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (strtotime($horaFin) <= strtotime($horaInicio)) {
            echo json_encode(['status' => 'error', 'message' => "La Hora de Fin ({$horaFin}) debe ser posterior a la Hora de Inicio ({$horaInicio})."], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $esEdicion = ($origRepartidorId !== '' && !empty($origDias) && $origHoraInicio !== '');
        $diasNombres = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];
        $conflictos = [];

        foreach ($diasSeleccionados as $dia) {
            $sqlCheck = "
                SELECT dia_semana, TO_CHAR(hora_inicio, 'HH24:MI') AS ini, TO_CHAR(hora_fin, 'HH24:MI') AS fin
                FROM ventas.repartidor_horarios
                WHERE repartidor_id = :rep AND dia_semana = :dia
            ";
            $paramsCheck = [':rep' => $repartidorId, ':dia' => $dia];

            if ($esEdicion && in_array($dia, $origDias, true)) {
                $sqlCheck .= " AND NOT (repartidor_id = :orig_rep AND dia_semana = :orig_dia AND TO_CHAR(hora_inicio, 'HH24:MI') = :orig_ini)";
                $paramsCheck[':orig_rep'] = $origRepartidorId;
                $paramsCheck[':orig_dia'] = $dia;
                $paramsCheck[':orig_ini'] = substr($origHoraInicio, 0, 5);
            }

            $stmtCheck = $pdo->prepare($sqlCheck);
            $stmtCheck->execute($paramsCheck);
            foreach ($stmtCheck->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                $nomDia = $diasNombres[$ex['dia_semana']] ?? ('Día ' . $ex['dia_semana']);
                $conflictos[] = "{$nomDia} ({$ex['ini']} - {$ex['fin']})";
            }
        }

        if (!empty($conflictos)) {
            echo json_encode([
                'status' => 'error',
                'message' => 'El repartidor ya tiene un horario existente para: ' . implode(', ', array_unique($conflictos)) . '.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();

        if ($esEdicion) {
            $stmtDelOrig = $pdo->prepare("
                DELETE FROM ventas.repartidor_horarios
                WHERE repartidor_id = :orig_rep
                  AND dia_semana    = :orig_dia
                  AND TO_CHAR(hora_inicio, 'HH24:MI') = :orig_ini
            ");
            foreach ($origDias as $od) {
                $stmtDelOrig->execute([
                    ':orig_rep' => $origRepartidorId,
                    ':orig_dia' => $od,
                    ':orig_ini' => substr($origHoraInicio, 0, 5),
                ]);
            }
        }

        $stmtIns = $pdo->prepare("
            INSERT INTO ventas.repartidor_horarios (repartidor_id, dia_semana, hora_inicio, hora_fin)
            VALUES (:rep, :dia, :ini, :fin)
        ");
        foreach ($diasSeleccionados as $dia) {
            $stmtIns->execute([':rep' => $repartidorId, ':dia' => $dia, ':ini' => $horaInicio, ':fin' => $horaFin]);
        }

        $pdo->commit();

        $horariosActualizados = $pdo->query("
            SELECT h.repartidor_id,
                   h.dia_semana,
                   TO_CHAR(h.hora_inicio, 'HH24:MI') AS hora_inicio,
                   TO_CHAR(h.hora_fin, 'HH24:MI')    AS hora_fin,
                   COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
                   COALESCE(v.placa, '') AS placa_vehiculo,
                   r.estado_logistico,
                   e.codigo_empleado,
                   p.nombre_razon_social
            FROM ventas.repartidor_horarios h
            JOIN identidad.repartidores r ON r.empleado_id = h.repartidor_id
            LEFT JOIN ventas.vehiculos v  ON v.id = r.vehiculo_id
            JOIN identidad.empleados e    ON e.empleado_id = r.empleado_id
            JOIN identidad.personas p     ON p.persona_id = e.persona_id
            ORDER BY h.dia_semana ASC, h.hora_inicio ASC, p.nombre_razon_social ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $cantDias = count($diasSeleccionados);
        echo json_encode([
            'status' => 'success',
            'message' => $esEdicion
                ? 'Horario de trabajo actualizado correctamente.'
                : ($cantDias > 1 ? "Se asignaron {$cantDias} días de horario correctamente." : 'Horario de trabajo asignado correctamente.'),
            'horarios' => $horariosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 2. ELIMINAR HORARIO DE TRABAJO
    // -------------------------------------------------------------------------
    if ($action === 'eliminar_horario') {
        $repartidorId = trim($_POST['repartidor_id'] ?? '');
        $diaSemana = intval($_POST['dia_semana'] ?? 0);
        $diasRaw = trim($_POST['dias_semana'] ?? '');
        $horaInicio = trim($_POST['hora_inicio'] ?? '');

        $diasEliminar = [];
        if ($diasRaw !== '') {
            foreach (explode(',', $diasRaw) as $d) {
                $dn = intval(trim($d));
                if ($dn >= 1 && $dn <= 7 && !in_array($dn, $diasEliminar, true)) {
                    $diasEliminar[] = $dn;
                }
            }
        } elseif ($diaSemana >= 1 && $diaSemana <= 7) {
            $diasEliminar[] = $diaSemana;
        }

        if ($repartidorId === '' || empty($diasEliminar) || $horaInicio === '') {
            echo json_encode(['status' => 'error', 'message' => 'Parámetros incompletos para eliminar el horario.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmtDel = $pdo->prepare("
            DELETE FROM ventas.repartidor_horarios
            WHERE repartidor_id = :rep AND dia_semana = :dia AND TO_CHAR(hora_inicio, 'HH24:MI') = :ini
        ");
        foreach ($diasEliminar as $dn) {
            $stmtDel->execute([':rep' => $repartidorId, ':dia' => $dn, ':ini' => substr($horaInicio, 0, 5)]);
        }

        echo json_encode(['status' => 'success', 'message' => 'Horario eliminado correctamente.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 3B. GUARDAR MATRIZ COMPLETA DE ZONAS PARA UN REPARTIDOR
    // -------------------------------------------------------------------------
    if ($action === 'guardar_zonas_matriz') {
        $repartidorId = trim((string) ($_POST['repartidor_id'] ?? ''));
        $zonasRaw = json_decode((string) ($_POST['zonas_json'] ?? '[]'), true);
        if (!is_array($zonasRaw)) {
            $zonasRaw = [];
        }

        if ($repartidorId === '') {
            echo json_encode(['status' => 'error', 'message' => 'Seleccione un repartidor válido.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stRep = $pdo->prepare("SELECT 1 FROM identidad.repartidores WHERE empleado_id = ? LIMIT 1");
        $stRep->execute([$repartidorId]);
        if (!$stRep->fetchColumn()) {
            echo json_encode(['status' => 'error', 'message' => 'El repartidor seleccionado no existe.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $limpias = [];
        $tienePrincipal = false;
        foreach ($zonasRaw as $item) {
            $zId = intval($item['zona_id'] ?? 0);
            if ($zId <= 0 || isset($limpias[$zId])) continue;
            $esPrin = !empty($item['es_ruta_principal']);
            if ($esPrin && $tienePrincipal) {
                $esPrin = false;
            } elseif ($esPrin) {
                $tienePrincipal = true;
            }
            $limpias[$zId] = $esPrin;
        }
        if (!empty($limpias) && !$tienePrincipal) {
            $primerId = array_key_first($limpias);
            $limpias[$primerId] = true;
        }

        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = ?")->execute([$repartidorId]);

        if (!empty($limpias)) {
            $stIns = $pdo->prepare("INSERT INTO ventas.repartidor_zonas (repartidor_id, zona_id, es_ruta_principal) VALUES (:rep, :zon, :prin)");
            foreach ($limpias as $zId => $esPrin) {
                $stIns->bindValue(':rep', $repartidorId, PDO::PARAM_STR);
                $stIns->bindValue(':zon', (int) $zId, PDO::PARAM_INT);
                $stIns->bindValue(':prin', (bool) $esPrin, PDO::PARAM_BOOL);
                $stIns->execute();
            }
        }

        $zonasActualizadas = $pdo->query("
            SELECT rz.repartidor_id, rz.zona_id, rz.es_ruta_principal,
                   COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
                   COALESCE(v.placa, '') AS placa_vehiculo,
                   r.estado_logistico, r.capacidad_pedidos,
                   e.codigo_empleado, p.nombre_razon_social,
                   z.nombre AS zona_nombre, z.tarifa_envio AS zona_tarifa,
                   z.tiempo_promedio_min AS zona_tiempo, z.activa AS zona_activa
            FROM ventas.repartidor_zonas rz
            JOIN identidad.repartidores r ON r.empleado_id = rz.repartidor_id
            LEFT JOIN ventas.vehiculos v  ON v.id = r.vehiculo_id
            JOIN identidad.empleados e    ON e.empleado_id = r.empleado_id
            JOIN identidad.personas p     ON p.persona_id = e.persona_id
            JOIN ventas.zonas_delivery z  ON z.id = rz.zona_id
            ORDER BY p.nombre_razon_social ASC, rz.es_ruta_principal DESC, z.nombre ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $pdo->commit();

        $cant = count($limpias);
        echo json_encode([
            'status' => 'success',
            'message' => $cant > 0
                ? "Se actualizaron {$cant} zona(s) asignada(s) al repartidor."
                : 'Se removieron todas las zonas asignadas del repartidor.',
            'zonas_asignadas' => $zonasActualizadas,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 3. GUARDAR / EDITAR ASIGNACIÓN DE ZONA
    // -------------------------------------------------------------------------
    if ($action === 'guardar_zona') {
        $repartidorId = trim($_POST['repartidor_id'] ?? '');
        $zonaId = intval($_POST['zona_id'] ?? 0);
        $esRutaPrincipal = filter_var($_POST['es_ruta_principal'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $origRepartidorId = trim($_POST['orig_repartidor_id'] ?? '');
        $origZonaId = intval($_POST['orig_zona_id'] ?? 0);

        if ($repartidorId === '' || $zonaId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Seleccione tanto el Repartidor como la Zona de Delivery.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();
        $esEdicion = ($origRepartidorId !== '' && $origZonaId > 0);

        if ($esEdicion) {
            if ($origRepartidorId !== $repartidorId || $origZonaId !== $zonaId) {
                $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM ventas.repartidor_zonas WHERE repartidor_id = :rep AND zona_id = :zon");
                $stmtDup->execute([':rep' => $repartidorId, ':zon' => $zonaId]);
                if ((int) $stmtDup->fetchColumn() > 0) {
                    $pdo->rollBack();
                    echo json_encode(['status' => 'error', 'message' => 'Este repartidor ya tiene asignada esa zona de delivery.'], JSON_UNESCAPED_UNICODE);
                    exit;
                }
            }

            $stmtUpd = $pdo->prepare("
                UPDATE ventas.repartidor_zonas
                SET repartidor_id = :rep, zona_id = :zon, es_ruta_principal = :prin
                WHERE repartidor_id = :orig_rep AND zona_id = :orig_zon
            ");
            $stmtUpd->bindValue(':rep', $repartidorId, PDO::PARAM_STR);
            $stmtUpd->bindValue(':zon', $zonaId, PDO::PARAM_INT);
            $stmtUpd->bindValue(':prin', $esRutaPrincipal, PDO::PARAM_BOOL);
            $stmtUpd->bindValue(':orig_rep', $origRepartidorId, PDO::PARAM_STR);
            $stmtUpd->bindValue(':orig_zon', $origZonaId, PDO::PARAM_INT);
            $stmtUpd->execute();
        } else {
            $stmtDup = $pdo->prepare("SELECT COUNT(*) FROM ventas.repartidor_zonas WHERE repartidor_id = :rep AND zona_id = :zon");
            $stmtDup->execute([':rep' => $repartidorId, ':zon' => $zonaId]);
            if ((int) $stmtDup->fetchColumn() > 0) {
                $pdo->rollBack();
                echo json_encode(['status' => 'error', 'message' => 'Esta zona ya se encuentra asignada a este repartidor.'], JSON_UNESCAPED_UNICODE);
                exit;
            }

            $stmtIns = $pdo->prepare("INSERT INTO ventas.repartidor_zonas (repartidor_id, zona_id, es_ruta_principal) VALUES (:rep, :zon, :prin)");
            $stmtIns->bindValue(':rep', $repartidorId, PDO::PARAM_STR);
            $stmtIns->bindValue(':zon', $zonaId, PDO::PARAM_INT);
            $stmtIns->bindValue(':prin', $esRutaPrincipal, PDO::PARAM_BOOL);
            $stmtIns->execute();
        }

        $stmtRow = $pdo->prepare("
            SELECT rz.repartidor_id, rz.zona_id, rz.es_ruta_principal,
                   COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
                   COALESCE(v.placa, '') AS placa_vehiculo,
                   r.estado_logistico, r.capacidad_pedidos,
                   e.codigo_empleado, p.nombre_razon_social,
                   z.nombre AS zona_nombre, z.tarifa_envio AS zona_tarifa,
                   z.tiempo_promedio_min AS zona_tiempo, z.activa AS zona_activa
            FROM ventas.repartidor_zonas rz
            JOIN identidad.repartidores r ON r.empleado_id = rz.repartidor_id
            LEFT JOIN ventas.vehiculos v  ON v.id = r.vehiculo_id
            JOIN identidad.empleados e    ON e.empleado_id = r.empleado_id
            JOIN identidad.personas p     ON p.persona_id = e.persona_id
            JOIN ventas.zonas_delivery z  ON z.id = rz.zona_id
            WHERE rz.repartidor_id = :rep AND rz.zona_id = :zon
            LIMIT 1
        ");
        $stmtRow->execute([':rep' => $repartidorId, ':zon' => $zonaId]);
        $registro = $stmtRow->fetch(PDO::FETCH_ASSOC);

        $pdo->commit();

        echo json_encode([
            'status' => 'success',
            'message' => $esEdicion ? 'Asignación de zona actualizada correctamente.' : 'Zona de delivery asignada al repartidor correctamente.',
            'registro' => $registro,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 4. TOGGLE RUTA PRINCIPAL
    // -------------------------------------------------------------------------
    if ($action === 'toggle_ruta_principal') {
        $repartidorId = trim($_POST['repartidor_id'] ?? '');
        $zonaId = intval($_POST['zona_id'] ?? 0);
        $esRutaPrincipal = filter_var($_POST['es_ruta_principal'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($repartidorId === '' || $zonaId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Datos incompletos.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmtToggle = $pdo->prepare("UPDATE ventas.repartidor_zonas SET es_ruta_principal = :prin WHERE repartidor_id = :rep AND zona_id = :zon");
        $stmtToggle->bindValue(':prin', $esRutaPrincipal, PDO::PARAM_BOOL);
        $stmtToggle->bindValue(':rep', $repartidorId, PDO::PARAM_STR);
        $stmtToggle->bindValue(':zon', $zonaId, PDO::PARAM_INT);
        $stmtToggle->execute();

        echo json_encode([
            'status' => 'success',
            'es_ruta_principal' => $esRutaPrincipal,
            'message' => $esRutaPrincipal ? 'Marcada como Ruta Principal.' : 'Cambiada a Ruta Secundaria.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // -------------------------------------------------------------------------
    // 5. ELIMINAR ASIGNACIÓN DE ZONA
    // -------------------------------------------------------------------------
    if ($action === 'eliminar_zona') {
        $repartidorId = trim($_POST['repartidor_id'] ?? '');
        $zonaId = intval($_POST['zona_id'] ?? 0);

        if ($repartidorId === '' || $zonaId <= 0) {
            echo json_encode(['status' => 'error', 'message' => 'Parámetros incompletos.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = :rep AND zona_id = :zon")
            ->execute([':rep' => $repartidorId, ':zon' => $zonaId]);

        echo json_encode(['status' => 'success', 'message' => 'Asignación de zona eliminada correctamente.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Acción no reconocida: ' . htmlspecialchars($action)], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}