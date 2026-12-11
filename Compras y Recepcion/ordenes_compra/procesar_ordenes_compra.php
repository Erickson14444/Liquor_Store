<?php
/**
 * ============================================================================
 * Backend API: Órdenes de Compra
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Compras y Recepcion/ordenes_compra/procesar_ordenes_compra.php
 * ============================================================================
 */

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/conexion.php';
if (file_exists(__DIR__ . '/../../config/auditoria_helper.php')) {
    require_once __DIR__ . '/../../config/auditoria_helper.php';
}

if (empty($_SESSION['usuario']['usuario_id'])) {
    echo json_encode([
        'ok' => false,
        'status' => 'error',
        'mensaje' => 'Sesión expirada o no iniciada.'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Soporte universal para GET, POST form-data y POST JSON (php://input)
$rawInput = file_get_contents('php://input');
$jsonBody = !empty($rawInput) ? json_decode($rawInput, true) : null;
$datos = is_array($jsonBody) ? array_merge($_GET, $jsonBody) : array_merge($_GET, $_POST);
$accion = trim((string) ($datos['accion'] ?? $_REQUEST['accion'] ?? ''));

try {
    switch ($accion) {

        // ====================================================================
        // 1. Obtener siguiente número sugerido para la orden (Secuencia limpia 0001, 0002...)
        // ====================================================================
        case 'obtener_siguiente_numero':
            $prefix = 'OC-' . date('Ymd') . '-';
            // Buscar todas las órdenes que comiencen con el prefijo de hoy
            $stmt = $pdo->prepare("
                SELECT numero_orden 
                FROM compras.ordenes_compra 
                WHERE numero_orden LIKE ?
            ");
            $stmt->execute([$prefix . '%']);
            $ordenesHoy = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

            $maxSecuencia = 0;
            foreach ($ordenesHoy as $num) {
                $partes = explode('-', (string) $num);
                $sec = (int) end($partes);
                if ($sec > $maxSecuencia) {
                    $maxSecuencia = $sec;
                }
            }

            $siguienteSecuencia = $maxSecuencia + 1;
            $numeroSugerido = $prefix . str_pad((string) $siguienteSecuencia, 4, '0', STR_PAD_LEFT);

            // Doble comprobación de seguridad
            $checkStmt = $pdo->prepare("SELECT 1 FROM compras.ordenes_compra WHERE numero_orden = ?");
            $checkStmt->execute([$numeroSugerido]);
            while ($checkStmt->fetch()) {
                $siguienteSecuencia++;
                $numeroSugerido = $prefix . str_pad((string) $siguienteSecuencia, 4, '0', STR_PAD_LEFT);
                $checkStmt->execute([$numeroSugerido]);
            }

            echo json_encode([
                'ok' => true,
                'numero_orden' => $numeroSugerido
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ====================================================================
        // 1.1. Buscar productos en catálogo (escalable para miles de SKUs)
        // ====================================================================
        case 'buscar_productos':
            $q = trim((string) ($_GET['q'] ?? ''));
            $limit = max(1, min(50, (int) ($_GET['limit'] ?? 20)));

            $params = [];
            $where = "WHERE pm.id > 0";
            if ($q !== '') {
                $where .= " AND (
                    pm.nombre ILIKE ? 
                    OR pm.sku ILIKE ? 
                    OR EXISTS (
                        SELECT 1 FROM inventario.producto_codigos_barra pcb 
                        WHERE pcb.producto_maestro_id = pm.id 
                          AND (pcb.codigo_barra ILIKE ? OR pcb.descripcion_presentacion ILIKE ?)
                    )
                )";
                $searchTerm = '%' . $q . '%';
                $params = [$searchTerm, $searchTerm, $searchTerm, $searchTerm];
            }

            $query = "
                SELECT pm.id,
                       pm.sku,
                       COALESCE(
                           NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'),
                           (SELECT descripcion_presentacion FROM inventario.producto_codigos_barra WHERE producto_maestro_id = pm.id ORDER BY factor_multiplicador ASC LIMIT 1),
                           pm.sku
                       ) AS nombre,
                       COALESCE(pm.costo_promedio, 0) AS costo_promedio,
                       COALESCE(pm.precio_base_unidad, 0) AS precio_base_unidad
                FROM inventario.productos_maestro pm
                {$where}
                ORDER BY pm.nombre ASC, pm.sku ASC
                LIMIT {$limit}
            ";
            $stmt = $pdo->prepare($query);
            $stmt->execute($params);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Conteo total para saber si hay más coincidencias
            $countQuery = "
                SELECT COUNT(*) 
                FROM inventario.productos_maestro pm
                {$where}
            ";
            $stmtCount = $pdo->prepare($countQuery);
            $stmtCount->execute($params);
            $totalCoincidencias = (int) $stmtCount->fetchColumn();

            echo json_encode([
                'ok' => true,
                'productos' => $items,
                'total_mostrados' => count($items),
                'total_coincidencias' => $totalCoincidencias
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ====================================================================
        // 2. Obtener detalle de orden de compra y seguimiento
        // ====================================================================
        case 'obtener_detalle':
            $ordenId = (int) ($_GET['orden_id'] ?? 0);
            if ($ordenId <= 0) {
                throw new Exception("ID de orden de compra inválido.");
            }

            // Cabecera
            $stmtOrd = $pdo->prepare("
                SELECT oc.id,
                       oc.numero_orden,
                       oc.proveedor_id,
                       oc.usuario_id,
                       oc.estado,
                       oc.monto_total_estimado,
                       oc.fecha_emision,
                       oc.fecha_esperada,
                       oc.moneda_id,
                       oc.tasa_cambio,
                       pr.codigo_proveedor,
                       pr.dias_credito_habitual,
                       p.nombre_razon_social AS proveedor_nombre,
                       p.nombre_comercial AS proveedor_comercial,
                       p.documento_identidad AS proveedor_rnc,
                       p.telefono_principal AS proveedor_telefono,
                       p.email AS proveedor_email,
                       u.username AS usuario_creador,
                       COALESCE(emp_p.nombre_razon_social, u.username) AS usuario_nombre_completo
                FROM compras.ordenes_compra oc
                JOIN identidad.proveedores pr ON pr.persona_id = oc.proveedor_id
                JOIN identidad.personas p ON p.persona_id = pr.persona_id
                JOIN seguridad.usuarios u ON u.usuario_id = oc.usuario_id
                LEFT JOIN identidad.personas emp_p ON emp_p.persona_id = u.persona_id
                WHERE oc.id = ?
                LIMIT 1
            ");
            $stmtOrd->execute([$ordenId]);
            $orden = $stmtOrd->fetch(PDO::FETCH_ASSOC);

            if (!$orden) {
                throw new Exception("La orden de compra solicitada no existe.");
            }

            // Líneas de detalle
            $stmtDet = $pdo->prepare("
                SELECT d.orden_compra_id,
                       d.producto_maestro_id,
                       d.cantidad_ordenada,
                       d.cantidad_recibida_total,
                       d.cantidad_pendiente,
                       d.costo_pactado_unitario,
                       COALESCE(d.presentacion_usada, 'Unidad (x1)') AS presentacion_usada,
                       COALESCE(d.cantidad_presentacion, d.cantidad_ordenada) AS cantidad_presentacion,
                       (d.cantidad_ordenada * d.costo_pactado_unitario) AS subtotal_estimado,
                       pm.sku,
                       COALESCE(
                           NULLIF(NULLIF(TRIM(pm.nombre), ''), 'Producto sin nombre asignado'),
                           (SELECT descripcion_presentacion FROM inventario.producto_codigos_barra WHERE producto_maestro_id = pm.id ORDER BY factor_multiplicador ASC LIMIT 1),
                           pm.sku
                       ) AS producto_nombre,
                       pm.costo_promedio
                FROM compras.orden_compra_detalles d
                JOIN inventario.productos_maestro pm ON pm.id = d.producto_maestro_id
                WHERE d.orden_compra_id = ?
                ORDER BY pm.nombre ASC, d.producto_maestro_id ASC
            ");
            $stmtDet->execute([$ordenId]);
            $lineas = $stmtDet->fetchAll(PDO::FETCH_ASSOC) ?: [];

            // Facturas / Recepciones vinculadas a esta orden
            $stmtRec = $pdo->prepare("
                SELECT rc.id AS recepcion_id,
                       rc.numero_factura_proveedor,
                       rc.ncf_proveedor,
                       rc.monto_total_factura,
                       rc.fecha_recepcion,
                       rc.condicion_pago,
                       u.username AS usuario_receptor,
                       COALESCE(p.nombre_razon_social, u.username) AS receptor_nombre_completo,
                       (
                           SELECT COUNT(DISTINCT rcd.producto_maestro_id)
                           FROM compras.recepcion_compra_detalles rcd
                           WHERE rcd.recepcion_id = rc.id
                       ) AS total_items_recibidos,
                       (
                           SELECT COALESCE(SUM(rcd.cantidad_recibida_buena), 0)
                           FROM compras.recepcion_compra_detalles rcd
                           WHERE rcd.recepcion_id = rc.id
                       ) AS total_unidades_recibidas
                FROM compras.recepciones_compra rc
                JOIN seguridad.usuarios u ON u.usuario_id = rc.usuario_recepcion_id
                LEFT JOIN identidad.personas p ON p.persona_id = u.persona_id
                WHERE rc.orden_compra_id = ?
                ORDER BY rc.fecha_recepcion DESC, rc.id DESC
            ");
            $stmtRec->execute([$ordenId]);
            $recepciones = $stmtRec->fetchAll(PDO::FETCH_ASSOC) ?: [];

            echo json_encode([
                'ok' => true,
                'orden' => $orden,
                'detalles' => $lineas,
                'recepciones' => $recepciones
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ====================================================================
        // 3. Crear nueva orden de compra
        // ====================================================================
        case 'crear_orden':
            if (!usuarioPuedeCrearOrdenCompra()) {
                throw new Exception("No cuenta con permisos autorizados (CREAR_ORDEN_COMPRA) para emitir órdenes de compra.");
            }

            // Captura de datos
            $input = is_array($jsonBody) ? $jsonBody : $_POST;

            $proveedor_id = trim((string) ($input['proveedor_id'] ?? ''));
            $numero_orden = trim((string) ($input['numero_orden'] ?? ''));
            $fecha_esperada = trim((string) ($input['fecha_esperada'] ?? ''));
            $detalles = $input['detalles'] ?? [];

            if (is_string($detalles)) {
                $detalles = json_decode($detalles, true) ?: [];
            }

            // Validaciones de Cabecera
            if (empty($proveedor_id)) {
                throw new Exception("Debe seleccionar un proveedor válido.");
            }

            // Verificar existencia del proveedor y obtener razón social para auditoría
            $stmtPrvCheck = $pdo->prepare("
                SELECT pr.persona_id, p.nombre_razon_social
                FROM identidad.proveedores pr
                JOIN identidad.personas p ON p.persona_id = pr.persona_id
                WHERE pr.persona_id = ?
                LIMIT 1
            ");
            $stmtPrvCheck->execute([$proveedor_id]);
            $provRow = $stmtPrvCheck->fetch(PDO::FETCH_ASSOC);
            if (!$provRow) {
                throw new Exception("El proveedor seleccionado no existe en el sistema.");
            }
            $proveedorNombre = (string) ($provRow['nombre_razon_social'] ?? 'Proveedor');

            if (empty($numero_orden)) {
                throw new Exception("El número de orden es obligatorio.");
            }
            if (strlen($numero_orden) > 30) {
                throw new Exception("El número de orden no puede superar los 30 caracteres.");
            }

            // Validar unicidad del número de orden
            $stmtNumCheck = $pdo->prepare("SELECT id FROM compras.ordenes_compra WHERE UPPER(numero_orden) = UPPER(?)");
            $stmtNumCheck->execute([$numero_orden]);
            if ($stmtNumCheck->fetch()) {
                throw new Exception("El número de orden '{$numero_orden}' ya está registrado. Por favor elija otro.");
            }

            $fechaEsperadaValida = null;
            if (!empty($fecha_esperada)) {
                $dt = DateTime::createFromFormat('Y-m-d', $fecha_esperada);
                if (!$dt || $dt->format('Y-m-d') !== $fecha_esperada) {
                    throw new Exception("La fecha esperada tiene un formato no válido (debe ser AAAA-MM-DD).");
                }
                $fechaEsperadaValida = $fecha_esperada;
            }

            // Validaciones de Detalle
            if (!is_array($detalles) || count($detalles) === 0) {
                throw new Exception("Debe incluir al menos un producto en la orden de compra.");
            }

            $consolidadoPorProd = [];
            $montoTotalEstimado = 0.00;
            $totalUnidadesOrdenadas = 0;

            foreach ($detalles as $idx => $fila) {
                $numFila = $idx + 1;
                $prodId = (int) ($fila['producto_maestro_id'] ?? 0);
                $factor = max(1, (int) ($fila['factor_multiplicador'] ?? 1));
                $cantPres = isset($fila['cantidad_presentacion']) ? (float) $fila['cantidad_presentacion'] : (float) ($fila['cantidad_ordenada'] ?? 0);
                $cantBase = isset($fila['cantidad_ordenada']) ? (int) round((float) $fila['cantidad_ordenada']) : (int) round($cantPres * $factor);
                $costoBase = (float) ($fila['costo_pactado_unitario'] ?? 0);
                $presNombre = trim((string) ($fila['presentacion_usada'] ?? 'Unidad (x1)')) ?: 'Unidad (x1)';

                if ($prodId <= 0) {
                    throw new Exception("Fila {$numFila}: Debe seleccionar un producto maestro válido.");
                }
                if ($cantBase <= 0 || $cantPres <= 0) {
                    throw new Exception("Fila {$numFila}: La cantidad ordenada debe ser mayor a cero.");
                }
                if ($costoBase <= 0) {
                    throw new Exception("Fila {$numFila}: El costo pactado unitario debe ser mayor a cero.");
                }

                $subtotal = isset($fila['subtotal_linea']) && (float) $fila['subtotal_linea'] > 0
                    ? round((float) $fila['subtotal_linea'], 2)
                    : round($cantBase * $costoBase, 2);

                if (!isset($consolidadoPorProd[$prodId])) {
                    $consolidadoPorProd[$prodId] = [
                        'producto_maestro_id' => $prodId,
                        'cantidad_ordenada' => 0,
                        'subtotal_acum' => 0.0,
                        'presentaciones' => [],
                    ];
                }
                $consolidadoPorProd[$prodId]['cantidad_ordenada'] += $cantBase;
                $consolidadoPorProd[$prodId]['subtotal_acum'] += $subtotal;
                $consolidadoPorProd[$prodId]['presentaciones'][] = [
                    'nombre' => $presNombre,
                    'cantidad' => $cantPres,
                ];

                $montoTotalEstimado += $subtotal;
                $totalUnidadesOrdenadas += $cantBase;
            }

            $lineasValidadas = [];
            foreach ($consolidadoPorProd as $prodId => $agrup) {
                $udsTot = (int) $agrup['cantidad_ordenada'];
                $costoPond = round($agrup['subtotal_acum'] / max(1, $udsTot), 2);
                if (count($agrup['presentaciones']) === 1) {
                    $presFinal = mb_substr($agrup['presentaciones'][0]['nombre'], 0, 50, 'UTF-8');
                    $cantPresFinal = round((float) $agrup['presentaciones'][0]['cantidad'], 2);
                } else {
                    $partes = array_map(static function (array $p): string {
                        $c = (floor($p['cantidad']) == $p['cantidad']) ? (string) (int) $p['cantidad'] : (string) $p['cantidad'];
                        $nom = trim((string) $p['nombre']);
                        // Si se combinan varias presentaciones, compactar para que quepa completo en VARCHAR(50)
                        if (preg_match('/^([^\(\/]+).*(\(x\d+\))/u', $nom, $m)) {
                            $primeraPal = trim(explode(' ', trim($m[1]))[0]);
                            $nom = "{$primeraPal} {$m[2]}";
                        }
                        return "{$c} {$nom}";
                    }, $agrup['presentaciones']);
                    $presFinal = mb_substr(implode(' + ', $partes), 0, 50, 'UTF-8');
                    $cantPresFinal = (float) $udsTot;
                }
                $lineasValidadas[] = [
                    'producto_maestro_id' => $prodId,
                    'cantidad_ordenada' => $udsTot,
                    'costo_pactado_unitario' => $costoPond,
                    'presentacion_usada' => $presFinal,
                    'cantidad_presentacion' => $cantPresFinal,
                ];
            }

            $montoTotalEstimado = round($montoTotalEstimado, 2);
            $usuarioId = $_SESSION['usuario']['usuario_id'];

            // INSERCIÓN DENTRO DE TRANSACCIÓN ATÓMICA
            $pdo->beginTransaction();

            $stmtInsCab = $pdo->prepare("
                INSERT INTO compras.ordenes_compra (
                    numero_orden,
                    proveedor_id,
                    usuario_id,
                    estado,
                    monto_total_estimado,
                    fecha_emision,
                    fecha_esperada,
                    moneda_id,
                    tasa_cambio
                ) VALUES (
                    ?, ?, ?, 'PENDIENTE', ?,
                    CURRENT_TIMESTAMP, ?, 1, 1.0000
                ) RETURNING id
            ");
            $stmtInsCab->execute([
                $numero_orden,
                $proveedor_id,
                $usuarioId,
                $montoTotalEstimado,
                $fechaEsperadaValida
            ]);
            $ordenId = (int) $stmtInsCab->fetchColumn();

            $stmtInsDet = $pdo->prepare("
                INSERT INTO compras.orden_compra_detalles (
                    orden_compra_id,
                    producto_maestro_id,
                    cantidad_ordenada,
                    cantidad_recibida_total,
                    costo_pactado_unitario,
                    presentacion_usada,
                    cantidad_presentacion
                ) VALUES (?, ?, ?, 0, ?, ?, ?)
            ");

            foreach ($lineasValidadas as $linea) {
                $stmtInsDet->execute([
                    $ordenId,
                    $linea['producto_maestro_id'],
                    $linea['cantidad_ordenada'],
                    $linea['costo_pactado_unitario'],
                    $linea['presentacion_usada'],
                    $linea['cantidad_presentacion']
                ]);
            }

            if (function_exists('registrarAuditoria')) {
                registrarAuditoria(
                    $pdo,
                    $usuarioId,
                    null,
                    'COMPRAS_CREAR_ORDEN',
                    'compras.ordenes_compra',
                    null,
                    [
                        'orden_id' => $ordenId,
                        'numero_orden' => $numero_orden,
                        'proveedor_id' => $proveedor_id,
                        'proveedor' => $proveedorNombre,
                        'estado' => 'PENDIENTE',
                        'fecha_esperada' => $fechaEsperadaValida,
                        'monto_total_estimado' => $montoTotalEstimado,
                        'total_lineas' => count($lineasValidadas),
                        'total_unidades' => $totalUnidadesOrdenadas,
                        'detalles' => $lineasValidadas
                    ]
                );
            }

            $pdo->commit();

            // Envío opcional de correo al proveedor (solo si el usuario marcó el check)
            $enviarCorreoOrden = filter_var($datos['enviar_correo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $resCorreo = ['ok' => false, 'omitido' => true, 'mensaje' => 'Envío de correo omitido por el usuario.'];
            if ($enviarCorreoOrden) {
                try {
                    require_once __DIR__ . '/correo/enviar_correo_orden.php';
                    $resCorreo = enviarCorreoOrdenAlProveedor($pdo, $ordenId);
                } catch (Throwable $eMail) {
                    $resCorreo = ['ok' => false, 'mensaje' => $eMail->getMessage()];
                }
            }

            echo json_encode([
                'ok' => true,
                'mensaje' => "Orden de compra {$numero_orden} creada exitosamente.",
                'orden_id' => $ordenId,
                'numero_orden' => $numero_orden,
                'correo' => $resCorreo
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ====================================================================
        // 4. Cancelar Orden de Compra (solo si está PENDIENTE sin recepciones)
        // ====================================================================
        case 'cancelar_orden':
            if (!usuarioPuedeCrearOrdenCompra()) {
                throw new Exception("No cuenta con permisos autorizados para cancelar órdenes.");
            }

            $ordenId = (int) ($datos['orden_id'] ?? $_POST['orden_id'] ?? 0);
            if ($ordenId <= 0) {
                throw new Exception("ID de orden inválido.");
            }

            $usuarioId = $_SESSION['usuario']['usuario_id'];

            $pdo->beginTransaction();

            $stmtVerif = $pdo->prepare("
                SELECT oc.id, oc.numero_orden, oc.estado, oc.monto_total_estimado,
                       p.nombre_razon_social AS proveedor_nombre
                FROM compras.ordenes_compra oc
                JOIN identidad.personas p ON p.persona_id = oc.proveedor_id
                WHERE oc.id = ?
                FOR UPDATE OF oc
            ");
            $stmtVerif->execute([$ordenId]);
            $ordActual = $stmtVerif->fetch(PDO::FETCH_ASSOC);

            if (!$ordActual) {
                throw new Exception("La orden de compra no existe.");
            }
            if ($ordActual['estado'] !== 'PENDIENTE') {
                throw new Exception("Solo se pueden cancelar órdenes que estén en estado 'PENDIENTE' sin recepciones iniciadas.");
            }

            $stmtCancel = $pdo->prepare("UPDATE compras.ordenes_compra SET estado = 'CANCELADA' WHERE id = ?");
            $stmtCancel->execute([$ordenId]);

            if (function_exists('registrarAuditoria')) {
                registrarAuditoria(
                    $pdo,
                    $usuarioId,
                    null,
                    'COMPRAS_CANCELAR_ORDEN',
                    'compras.ordenes_compra',
                    [
                        'orden_id' => $ordenId,
                        'numero_orden' => $ordActual['numero_orden'],
                        'estado' => $ordActual['estado'],
                        'monto_total_estimado' => (float) $ordActual['monto_total_estimado']
                    ],
                    [
                        'orden_id' => $ordenId,
                        'numero_orden' => $ordActual['numero_orden'],
                        'proveedor' => $ordActual['proveedor_nombre'],
                        'estado' => 'CANCELADA'
                    ]
                );
            }

            $pdo->commit();

            echo json_encode([
                'ok' => true,
                'mensaje' => "La orden de compra {$ordActual['numero_orden']} ha sido cancelada."
            ], JSON_UNESCAPED_UNICODE);
            break;

        // ====================================================================
        // 5. Enviar / Reenviar correo de la orden al proveedor
        // ====================================================================
        case 'enviar_correo_orden':
            if (!usuarioPuedeCrearOrdenCompra()) {
                throw new Exception("No cuenta con permisos autorizados para enviar correos de órdenes.");
            }

            $ordenId = (int) ($datos['orden_id'] ?? $_GET['orden_id'] ?? 0);
            if ($ordenId <= 0) {
                throw new Exception("ID de orden no válido.");
            }

            require_once __DIR__ . '/correo/enviar_correo_orden.php';
            $resCorreo = enviarCorreoOrdenAlProveedor($pdo, $ordenId);

            echo json_encode($resCorreo, JSON_UNESCAPED_UNICODE);
            break;

        default:
            throw new Exception("Acción no reconocida: " . htmlspecialchars($accion));
    }

} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $mensaje = 'No se pudo completar la operación en Órdenes de Compra. Verifica los datos e intenta nuevamente.';
    if ($e->getCode() === '23505') {
        $mensaje = 'Ya existe una orden de compra con ese número o un producto repetido en la orden.';
    }

    echo json_encode([
        'ok' => false,
        'status' => 'error',
        'mensaje' => $mensaje
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode([
        'ok' => false,
        'status' => 'error',
        'mensaje' => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}