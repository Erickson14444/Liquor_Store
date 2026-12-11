<?php
/**
 * ============================================================================
 * Vista Principal: Proceso 5 - Consignaciones (Eventos, Bodas y Logística a Domicilio)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Ventas y Facturacion/Consignaciones/consignaciones.php
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
if (file_exists(__DIR__ . '/../../config/funciones.php')) {
    require_once __DIR__ . '/../../config/funciones.php';
}
require_once __DIR__ . '/../../config/auditoria_helper.php';

$usuarioId = requerirSesionActiva(false, '../../Login y Menu/login.php');

$esAdmin = function_exists('usuarioEsAdministrador') && usuarioEsAdministrador();
$puedeGestionarCsg = $esAdmin || (function_exists('usuarioPuedeAccederConsignaciones') && usuarioPuedeAccederConsignaciones());
$puedeVerSegCsg = $puedeGestionarCsg || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CONSIGNACIONES_SEGUIMIENTO_VER'));
$puedeConfirmarViajeCsg = $puedeGestionarCsg || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CONSIGNACIONES_VIAJES_CONFIRMAR'));
$esSoloChoferCsg = !$puedeGestionarCsg && ($puedeVerSegCsg || $puedeConfirmarViajeCsg);

if (!$puedeGestionarCsg && !$puedeVerSegCsg && !$puedeConfirmarViajeCsg) {
    header("Location: ../../Login y Menu/menu.php?error=" . urlencode("Acceso restringido: no posees permisos para Consignaciones."));
    exit;
}

$tabInicial = $esSoloChoferCsg ? 'seguimiento' : ($_GET['tab'] ?? 'activas');
if (!in_array($tabInicial, ['activas', 'seguimiento', 'pendientes', 'liquidadas'], true)) {
    $tabInicial = $esSoloChoferCsg ? 'seguimiento' : 'activas';
}

$personaId = $_SESSION['usuario']['persona_id'] ?? null;
$choferEmpleadoIdActual = null;
if ($esSoloChoferCsg && $pdo && !empty($personaId)) {
    try {
        $stEmpCh = $pdo->prepare("SELECT empleado_id FROM identidad.empleados WHERE persona_id = ? LIMIT 1");
        $stEmpCh->execute([$personaId]);
        $choferEmpleadoIdActual = $stEmpCh->fetchColumn() ?: null;
    } catch (Throwable $e) {
    }
}

$kpiActivasCnt = 0;
$kpiComprometidasCnt = 0;
$kpiFianzaTotalMto = 0.00;
$kpiLiquidadasMesCnt = 0;

$listaActivas = [];
$listaEnvios = [];
$enviosEnRutaCnt = 0;
$listaPendientes = [];
$listaLiquidadas = [];
$clientesList = [];
$almacenesList = [];
$zonasEnvioList = [];
$metodosPagoList = [];
$cuentasBancariasDop = [];
$supervisoresList = [];
$sesionCajaActiva = null;

if ($pdo) {
    // 1. KPIs Financieros y Operativos (todos los estados en curso)
    try {
        $stmtKpi1 = $pdo->query("
            SELECT COUNT(*) AS activas_cnt, COALESCE(SUM(monto_deposito_garantia), 0) AS fianza_total
            FROM ventas.consignaciones
            WHERE estado IN ('PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'DESPACHADA', 'EN_RETORNO')
        ");
        $kRow1 = $stmtKpi1 ? $stmtKpi1->fetch(PDO::FETCH_ASSOC) : null;
        if ($kRow1) {
            $kpiActivasCnt = (int) $kRow1['activas_cnt'];
            $kpiFianzaTotalMto = (float) $kRow1['fianza_total'];
        }
    } catch (Throwable $e) {
    }

    try {
        $stmtKpi2 = $pdo->query("
            SELECT COALESCE(SUM(
                CASE
                    WHEN c.es_a_domicilio = TRUE THEN GREATEST(0, cd.cantidad_despachada - COALESCE((
                        SELECT SUM(
                            CASE
                                WHEN ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO' THEN ced.cantidad_rota_merma
                                WHEN ce.tipo_viaje = 'RETORNO'  AND ce.estado = 'ENTREGADO' THEN (ced.cantidad_entregada + ced.cantidad_rota_merma)
                                ELSE 0
                            END
                        )
                        FROM ventas.consignacion_envios ce
                        JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id
                        WHERE ce.consignacion_id = c.id
                          AND ced.producto_maestro_id = cd.producto_maestro_id
                          AND ced.lote_id = cd.lote_id
                          AND ce.estado <> 'CANCELADO'
                    ), 0))
                    ELSE (cd.cantidad_despachada - cd.cantidad_devuelta)
                END
            ), 0)
            FROM ventas.consignaciones_detalle cd
            JOIN ventas.consignaciones c ON c.id = cd.consignacion_id
            WHERE c.estado IN ('PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'DESPACHADA', 'EN_RETORNO')
        ");
        $kpiComprometidasCnt = $stmtKpi2 ? (int) $stmtKpi2->fetchColumn() : 0;
    } catch (Throwable $e) {
    }

    try {
        $stmtKpi3 = $pdo->query("
            SELECT COUNT(*) FROM ventas.consignaciones
            WHERE estado = 'LIQUIDADA' AND DATE_TRUNC('month', fecha_despacho) = DATE_TRUNC('month', CURRENT_DATE)
        ");
        $kpiLiquidadasMesCnt = $stmtKpi3 ? (int) $stmtKpi3->fetchColumn() : 0;
    } catch (Throwable $e) {
    }

    // 2. Sesión de caja ABIERTA del usuario actual
    try {
        $stmtSes = $pdo->prepare("
            SELECT sc.id, sc.caja_id, c.nombre_equipo
            FROM ventas.sesiones_caja sc
            JOIN ventas.cajas_pos c ON c.id = sc.caja_id
            WHERE sc.cajero_id IN (?, ?) AND sc.estado = 'ABIERTA'
            ORDER BY sc.id DESC LIMIT 1
        ");
        $stmtSes->execute([$usuarioId, $personaId ?: $usuarioId]);
        $sesionCajaActiva = $stmtSes->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
    }

    // 3. Catálogos auxiliares (excluyendo CLI-000 Consumidor Final)
    try {
        $stmtCl = $pdo->query("
            SELECT c.persona_id, c.codigo_cliente, c.categoria_cliente,
                   p.nombre_razon_social, p.documento_identidad, p.tipo_documento, p.telefono_principal
            FROM identidad.clientes c
            JOIN identidad.personas p ON p.persona_id = c.persona_id
            WHERE (p.estado = TRUE OR p.estado IS NULL)
              AND c.codigo_cliente <> 'CLI-000'
              AND p.documento_identidad <> '00000000000'
            ORDER BY p.nombre_razon_social ASC
        ");
        $clientesList = $stmtCl ? $stmtCl->fetchAll(PDO::FETCH_ASSOC) : [];
    } catch (Throwable $e) {
    }

    try {
        $almacenesList = $pdo->query("SELECT id, nombre FROM inventario.almacenes WHERE activo = TRUE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $zonasEnvioList = $pdo->query("
            SELECT id, nombre, tarifa_envio, tiempo_promedio_min
            FROM ventas.zonas_delivery
            WHERE activa = TRUE
            ORDER BY nombre ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $metodosPagoList = $pdo->query("
            SELECT id, codigo, descripcion
            FROM ventas.metodos_pago
            WHERE activo = TRUE AND UPPER(codigo) IN ('EFECTIVO', 'TARJETA', 'TRANSFERENCIA', 'CHEQUE')
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $cuentasBancariasDop = $pdo->query("
            SELECT cb.id, cb.nombre_banco, cb.numero_cuenta, cb.tipo_cuenta,
                   COALESCE(m.codigo_iso, 'DOP') AS moneda_iso
            FROM tesoreria.cuentas_bancarias cb
            LEFT JOIN tesoreria.monedas m ON m.id = cb.moneda_id
            WHERE cb.activa = TRUE
              AND (COALESCE(m.es_moneda_base, TRUE) = TRUE OR UPPER(COALESCE(m.codigo_iso, 'DOP')) = 'DOP')
            ORDER BY cb.nombre_banco ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $supervisoresList = obtenerSupervisoresAutorizados($pdo);
    } catch (Throwable $e) {
    }

    // 4. Consignaciones Activas (Mostrador + Domicilio en todos sus estados operativos)
    try {
        $listaActivas = $pdo->query("
            SELECT c.id, c.numero_consignacion, c.nombre_evento, c.responsable_evento,
                   c.fecha_despacho, c.fecha_estimada_retorno, c.monto_deposito_garantia, c.estado,
                   c.es_a_domicilio, c.zona_id, c.direccion_entrega,
                   zd.nombre AS zona_nombre,
                   p.nombre_razon_social AS cliente_nombre, p.documento_identidad AS cliente_rnc, p.telefono_principal AS cliente_telefono,
                   u.username AS supervisor_username,
                   (SELECT COALESCE(SUM(cantidad_despachada), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_despachado,
                   (SELECT COALESCE(SUM(cantidad_devuelta), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_devuelto,
                   (SELECT COALESCE(SUM(cantidad_consumida), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_consumido,
                   (SELECT COUNT(*) FROM ventas.consignacion_envios ce WHERE ce.consignacion_id = c.id AND ce.estado IN ('PROGRAMADO', 'EN_RUTA')) AS viajes_activos_cnt,
                   (SELECT COUNT(*) FROM ventas.consignacion_envios ce WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO') AS despachos_entregados_cnt,
                   (SELECT COALESCE(SUM(ced.cantidad_enviada), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'DESPACHO' AND ce.estado IN ('PROGRAMADO', 'EN_RUTA')) AS dom_en_ruta_desp,
                   (SELECT COALESCE(SUM(ced.cantidad_entregada), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO') AS dom_entregado_cli,
                   (SELECT COALESCE(SUM(ced.cantidad_rota_merma), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO') AS dom_merma_desp,
                   (SELECT COALESCE(SUM(ced.cantidad_entregada + ced.cantidad_rota_merma), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'RETORNO' AND ce.estado = 'ENTREGADO') AS dom_retornado_cli,
                   (c.fecha_estimada_retorno - CURRENT_DATE) AS dias_restantes
            FROM ventas.consignaciones c
            JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
            JOIN identidad.personas p ON p.persona_id = cl.persona_id
            JOIN seguridad.usuarios u ON u.usuario_id = c.supervisor_id
            LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
            WHERE c.estado IN ('PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'DESPACHADA', 'EN_RETORNO')
            ORDER BY c.fecha_estimada_retorno ASC, c.id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    foreach ($listaActivas as $a) {
        if ((int) $a['dias_restantes'] <= 3) {
            $listaPendientes[] = $a;
        }
    }

    // 5. Seguimiento en Vivo de Viajes (DESPACHO y RETORNO)
    try {
        $whereChoferSeg = $esSoloChoferCsg ? 'WHERE ce.chofer_id = ?' : '';
        $sqlEnviosSeg = "
            SELECT ce.id, ce.consignacion_id, ce.numero_viaje, ce.tipo_viaje, ce.estado,
                   ce.fecha_salida, ce.fecha_confirmacion, ce.observaciones,
                   c.numero_consignacion, c.nombre_evento, c.direccion_entrega, c.estado AS consignacion_estado,
                   pc.nombre_razon_social AS cliente_nombre,
                   zd.nombre AS zona_nombre,
                   pch.nombre_razon_social AS chofer_nombre, ech.codigo_empleado AS chofer_codigo,
                   ch.categoria_licencia, ch.telefono_movil AS chofer_telefono,
                   v.placa AS vehiculo_placa, v.tipo_vehiculo, v.marca AS vehiculo_marca,
                   v.modelo AS vehiculo_modelo, v.capacidad_max_unidades,
                   COALESCE(SUM(ced.cantidad_enviada), 0) AS total_enviada,
                   COALESCE(SUM(ced.cantidad_entregada), 0) AS total_entregada,
                   COALESCE(SUM(ced.cantidad_rota_merma), 0) AS total_merma,
                   COUNT(ced.producto_maestro_id) AS total_lineas
            FROM ventas.consignacion_envios ce
            JOIN ventas.consignaciones c ON c.id = ce.consignacion_id
            JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
            JOIN identidad.personas pc ON pc.persona_id = cl.persona_id
            LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
            JOIN identidad.choferes ch ON ch.empleado_id = ce.chofer_id
            JOIN identidad.empleados ech ON ech.empleado_id = ch.empleado_id
            JOIN identidad.personas pch ON pch.persona_id = ech.persona_id
            JOIN ventas.vehiculos v ON v.id = ce.vehiculo_id
            LEFT JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id
            {$whereChoferSeg}
            GROUP BY ce.id, c.numero_consignacion, c.nombre_evento, c.direccion_entrega, c.estado,
                     pc.nombre_razon_social, zd.nombre, pch.nombre_razon_social, ech.codigo_empleado,
                     ch.categoria_licencia, ch.telefono_movil, v.placa, v.tipo_vehiculo,
                     v.marca, v.modelo, v.capacidad_max_unidades
            ORDER BY CASE WHEN ce.estado IN ('EN_RUTA', 'PROGRAMADO') THEN 0 ELSE 1 END ASC,
                     ce.id DESC
            LIMIT 120
        ";
        if ($esSoloChoferCsg) {
            if (!empty($choferEmpleadoIdActual)) {
                $stSegCh = $pdo->prepare($sqlEnviosSeg);
                $stSegCh->execute([$choferEmpleadoIdActual]);
                $listaEnvios = $stSegCh->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } else {
                $listaEnvios = [];
            }
        } else {
            $listaEnvios = $pdo->query($sqlEnviosSeg)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        foreach ($listaEnvios as $ev) {
            if (in_array($ev['estado'], ['EN_RUTA', 'PROGRAMADO'], true)) {
                $enviosEnRutaCnt++;
            }
        }
    } catch (Throwable $e) {
    }

    // 6. Consignaciones Liquidadas
    try {
        $listaLiquidadas = $pdo->query("
            SELECT c.id, c.numero_consignacion, c.nombre_evento, c.responsable_evento,
                   c.fecha_despacho, c.monto_deposito_garantia, c.estado, c.es_a_domicilio,
                   zd.nombre AS zona_nombre,
                   p.nombre_razon_social AS cliente_nombre,
                   f.numero_factura, f.tipo_ncf, f.ncf, f.monto_total AS monto_facturado,
                   (SELECT COALESCE(SUM(cantidad_despachada), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_despachado,
                   (SELECT COALESCE(SUM(cantidad_devuelta), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_devuelto,
                   (SELECT COALESCE(SUM(cantidad_consumida), 0) FROM ventas.consignaciones_detalle WHERE consignacion_id = c.id) AS total_consumido,
                   (SELECT COALESCE(SUM(ced.cantidad_entregada), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'DESPACHO' AND ce.estado = 'ENTREGADO') AS dom_entregado,
                   (SELECT COALESCE(SUM(ced.cantidad_entregada + ced.cantidad_rota_merma), 0) FROM ventas.consignacion_envios ce JOIN ventas.consignacion_envio_detalles ced ON ced.envio_id = ce.id WHERE ce.consignacion_id = c.id AND ce.tipo_viaje = 'RETORNO' AND ce.estado = 'ENTREGADO') AS dom_retornado
            FROM ventas.consignaciones c
            JOIN identidad.clientes cl ON cl.persona_id = c.cliente_id
            JOIN identidad.personas p ON p.persona_id = cl.persona_id
            LEFT JOIN ventas.zonas_delivery zd ON zd.id = c.zona_id
            LEFT JOIN ventas.consignacion_facturas cf ON cf.consignacion_id = c.id
            LEFT JOIN ventas.facturas f ON f.id = cf.factura_id
            WHERE c.estado = 'LIQUIDADA'
            ORDER BY c.id DESC
            LIMIT 60
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>House &amp; Ice • Consignaciones para Eventos y Bodas</title>
    <link rel="stylesheet" href="../styles.css?v=32" />
    <link rel="stylesheet" href="styles.css?v=<?= time() ?>" />
</head>

<body>

    <header class="topbar">
        <div style="display: flex; align-items: center; gap: 10px;">
            <button type="button" class="mobile-toggle-btn" onclick="toggleMobileSidebar()" aria-label="Abrir Menú">
                <span></span><span></span><span></span>
            </button>
            <a href="../../Login y Menu/menu.php" class="topbar-brand" style="text-decoration: none;">
                <span class="brand-title">HOUSE &amp; ICE</span>
                <span class="brand-dot">•</span>
                <span class="brand-subtitle">Sistema Administrativo</span>
            </a>
        </div>
        <div class="topbar-actions">
            <div class="topbar-user">
                <div class="user-avatar"><?= htmlspecialchars($sesionAvatarInitials ?? 'AD') ?></div>
                <div class="user-info-col">
                    <div class="user-name"><?= htmlspecialchars($sesionNombreCompleto ?? 'Usuario') ?></div>
                    <div class="user-sub-line">
                        <span class="user-role-text"><?= htmlspecialchars($sesionRol ?? 'Administrador') ?></span>
                        <?php if (function_exists('renderizarPillCajaTopbar')): ?>
                                <span class="user-bullet">•</span>
                                <?= renderizarPillCajaTopbar() ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <div class="app-container">
        <?php include_once __DIR__ . '/../../sidebar.php'; ?>

        <main class="main-content">
            <div class="page-header" style="align-items: center;">
                <div>
                    <h1 class="page-title"><?= $esSoloChoferCsg ? '🚚 Mis Viajes de Consignación (Seguimiento)' : '🍾 Control de Consignaciones (Eventos y Bodas)' ?></h1>
                    <p class="page-subtitle"><?= $esSoloChoferCsg ? 'Consulta tus despachos y retornos asignados, y confirma la entrega o incidencias en ruta.' : 'Préstamos de mercancía en custodia, envíos a domicilio en múltiples viajes, control de roturas en ruta y liquidación fiscal DGII.' ?></p>
                </div>
                <?php if (!$esSoloChoferCsg): ?>
                <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
                    <button type="button" class="btn btn-primary" onclick="abrirModalNuevaConsignacion()">
                        <span>➕</span> Nueva Consignación (Despacho)
                    </button>
                </div>
                <?php endif; ?>
            </div>

            <?php if (!$esSoloChoferCsg): ?>
            <!-- KPIs -->
            <div class="csg-kpi-container">
                <div class="csg-kpi-card">
                    <div class="csg-kpi-icon gold">🍾</div>
                    <div class="csg-kpi-data">
                        <h4>Consignaciones en Curso</h4>
                        <div class="csg-kpi-value"><?= $kpiActivasCnt ?> eventos</div>
                        <div class="csg-kpi-sub">Mostrador y a domicilio</div>
                    </div>
                </div>
                <div class="csg-kpi-card">
                    <div class="csg-kpi-icon blue">📦</div>
                    <div class="csg-kpi-data">
                        <h4>Mercancía Comprometida</h4>
                        <div class="csg-kpi-value" style="color: #1e6091;"><?= number_format($kpiComprometidasCnt) ?> botellas</div>
                        <div class="csg-kpi-sub">Reservadas en inventario</div>
                    </div>
                </div>
                <div class="csg-kpi-card">
                    <div class="csg-kpi-icon green">🛡️</div>
                    <div class="csg-kpi-data">
                        <h4>Fianzas en Custodia</h4>
                        <div class="csg-kpi-value" style="color: #2e7d52;">RD$ <?= number_format($kpiFianzaTotalMto, 2) ?></div>
                        <div class="csg-kpi-sub">Depósitos de garantía activos</div>
                    </div>
                </div>
                <div class="csg-kpi-card">
                    <div class="csg-kpi-icon purple">🧾</div>
                    <div class="csg-kpi-data">
                        <h4>Liquidadas del Mes</h4>
                        <div class="csg-kpi-value" style="color: #6a1b9a;"><?= $kpiLiquidadasMesCnt ?> eventos</div>
                        <div class="csg-kpi-sub">Facturadas y cerradas</div>
                    </div>
                </div>
            </div>

            <!-- TABS -->
            <div class="csg-tabs">
                <?php if (!$esSoloChoferCsg): ?>
                <button type="button" class="csg-tab-btn <?= $tabInicial === 'activas' ? 'active' : '' ?>" onclick="cambiarTabConsignacion('activas', this)">
                    📋 En Curso / Activas (<?= count($listaActivas) ?>)
                </button>
                <?php endif; ?>
                <button type="button" class="csg-tab-btn <?= $tabInicial === 'seguimiento' ? 'active' : '' ?>" onclick="cambiarTabConsignacion('seguimiento', this)">
                    🚚 Seguimiento en Vivo (<?= $enviosEnRutaCnt ?> activos)
                </button>
                <?php if (!$esSoloChoferCsg): ?>
                <button type="button" class="csg-tab-btn <?= $tabInicial === 'pendientes' ? 'active' : '' ?>" onclick="cambiarTabConsignacion('pendientes', this)">
                    ⚠️ Retornos Próximos / En Mora (<?= count($listaPendientes) ?>)
                </button>
                <button type="button" class="csg-tab-btn <?= $tabInicial === 'liquidadas' ? 'active' : '' ?>" onclick="cambiarTabConsignacion('liquidadas', this)">
                    📜 Historial de Liquidadas (<?= count($listaLiquidadas) ?>)
                </button>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <div class="csg-tabs">
                <button type="button" class="csg-tab-btn active" onclick="cambiarTabConsignacion('seguimiento', this)">
                    🚚 Mis Viajes Asignados (<?= $enviosEnRutaCnt ?> activos)
                </button>
            </div>
            <?php endif; ?>

            <!-- TAB 1: ACTIVAS -->
            <div id="tab-activas" class="csg-tab-content <?= $tabInicial === 'activas' ? 'active' : '' ?>">
                <div class="table-card">
                    <div class="table-card-top">
                        <div class="table-card-info">
                            <h2 class="table-card-title">Expedientes Activos en Custodia y Despacho</h2>
                            <span class="badge-count" id="badgeTotalActivas"><?= count($listaActivas) ?> eventos</span>
                        </div>
                        <input type="text" id="filtroTextoActivas" class="form-control" placeholder="Buscar por cliente, evento, zona o No..." oninput="filtrarTablaActivas()" style="width: 280px;" />
                    </div>

                    <div class="table-wrapper csg-table-wrap">
                        <table class="data-table csg-table-compact" id="tablaActivas">
                            <thead>
                                <tr>
                                    <th>Consignación / Modalidad</th>
                                    <th>Cliente / Evento</th>
                                    <th>Retorno Previsto</th>
                                    <th class="text-center">Botellas</th>
                                    <th class="text-right">Fianza / Estado</th>
                                    <th class="text-center" style="width: 235px;">Acciones</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($listaActivas)): ?>
                                        <tr><td colspan="6" style="text-align: center; padding: 36px; color: var(--text-muted);">No hay consignaciones activas en este momento.</td></tr>
                                <?php else: ?>
                                        <?php foreach ($listaActivas as $csg):
                                            $esDom = ($csg['es_a_domicilio'] === true || $csg['es_a_domicilio'] === 't' || $csg['es_a_domicilio'] == 1);
                                            $estCsg = strtoupper((string) $csg['estado']);
                                            $diasRest = (int) $csg['dias_restantes'];
                                            $alertaRetorno = ($diasRest < 0)
                                                ? '<span class="badge-mora">' . abs($diasRest) . 'd Vencida</span>'
                                                : (($diasRest === 0) ? '<span class="badge-hoy">Vence Hoy</span>' : '<span class="badge-plazo">' . $diasRest . 'd rest.</span>');

                                            $totDesp = (int) $csg['total_despachado'];
                                            $pendDespDom = max(0, $totDesp - ((int) $csg['dom_en_ruta_desp'] + (int) $csg['dom_entregado_cli'] + (int) $csg['dom_merma_desp']));
                                            $viajesActCnt = (int) $csg['viajes_activos_cnt'];
                                            $despEntCnt = (int) $csg['despachos_entregados_cnt'];
                                            ?>
                                                <tr class="fila-csg"
                                                    data-id="<?= (int) $csg['id'] ?>"
                                                    data-numero="<?= htmlspecialchars($csg['numero_consignacion']) ?>"
                                                    data-cliente="<?= htmlspecialchars($csg['cliente_nombre']) ?>"
                                                    data-evento="<?= htmlspecialchars($csg['nombre_evento'] . ' ' . ($csg['zona_nombre'] ?? '')) ?>">
                                                    <td style="white-space: nowrap;">
                                                        <span class="code-inline" style="font-weight: 700;"><?= htmlspecialchars($csg['numero_consignacion']) ?></span>
                                                        <?php if ($esDom): ?>
                                                            <div style="margin-top: 3px;">
                                                                <span style="font-size: 0.67rem; font-weight: 800; background: #e8f4fd; color: #0277bd; border: 1px solid #b3e5fc; padding: 1px 6px; border-radius: 4px;">🚚 A DOMICILIO</span>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="cell-sub">Desp.: <?= htmlspecialchars(substr((string) $csg['fecha_despacho'], 0, 10)) ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($csg['cliente_nombre']) ?></strong>
                                                        <span class="cell-sub" style="margin-left: 4px;">(<?= htmlspecialchars($csg['cliente_rnc'] ?: 'S/D') ?>)</span>
                                                        <div class="cell-sub"><strong><?= htmlspecialchars($csg['nombre_evento']) ?></strong> • Resp.: <?= htmlspecialchars($csg['responsable_evento']) ?></div>
                                                        <?php if ($esDom): ?>
                                                            <div class="cell-sub" style="color: #1e6091; font-weight: 600;">
                                                                📍 <?= htmlspecialchars($csg['zona_nombre'] ?: 'Zona') ?>: <?= htmlspecialchars(mb_strimwidth((string) $csg['direccion_entrega'], 0, 58, '...')) ?>
                                                            </div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td style="white-space: nowrap;">
                                                        <div style="font-size: 0.81rem; font-weight: 600;"><?= htmlspecialchars($csg['fecha_estimada_retorno']) ?></div>
                                                        <div style="margin-top: 2px;"><?= $alertaRetorno ?></div>
                                                    </td>
                                                    <td class="text-center" style="white-space: nowrap;">
                                                        <?php if ($esDom): ?>
                                                            <span class="badge badge-info" title="Contratadas / Entregadas al cliente / Retornadas">
                                                                📦 <?= $totDesp ?> • Ent: <?= (int) $csg['dom_entregado_cli'] ?> • Ret: <?= (int) $csg['dom_retornado_cli'] ?>
                                                            </span>
                                                            <?php if ($viajesActCnt > 0): ?>
                                                                <div style="font-size: 0.69rem; color: #0277bd; font-weight: 700; margin-top: 2px;">🚚 <?= $viajesActCnt ?> viaje(s) en ruta</div>
                                                            <?php endif; ?>
                                                        <?php else: ?>
                                                            <span class="badge badge-info">📦 <?= $totDesp ?> / <?= (int) $csg['total_devuelto'] ?></span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-right" style="font-family: var(--font-mono); white-space: nowrap;">
                                                        <div style="font-weight: 700; color: #2e7d52;">RD$ <?= number_format((float) $csg['monto_deposito_garantia'], 2) ?></div>
                                                        <div style="margin-top: 3px;">
                                                            <span class="csg-state-pill csg-state-<?= htmlspecialchars($estCsg) ?>">
                                                                <?= htmlspecialchars(str_replace('_', ' ', $estCsg)) ?>
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td class="text-center">
                                                        <div class="csg-actions-cell">
                                                            <button type="button" class="btn btn-sm btn-outline" onclick="abrirModalDetalle(<?= (int) $csg['id'] ?>)" title="Ver expediente completo">🔍</button>

                                                            <?php if ($esDom): ?>
                                                                <?php if (in_array($estCsg, ['PENDIENTE_DESPACHO', 'DESPACHO_PARCIAL', 'EN_RETORNO'], true) && $pendDespDom > 0): ?>
                                                                    <button type="button" class="btn btn-sm btn-primary" onclick="abrirModalProgramarViaje(<?= (int) $csg['id'] ?>, 'DESPACHO')" title="Programar viaje de despacho (<?= $pendDespDom ?> uds. pendientes)">
                                                                        🚚 Despachar (<?= $pendDespDom ?>)
                                                                    </button>
                                                                <?php endif; ?>

                                                                <?php if ($viajesActCnt === 0 && $despEntCnt > 0 && in_array($estCsg, ['DESPACHADA', 'EN_RETORNO', 'DESPACHO_PARCIAL'], true)): ?>
                                                                    <button type="button" class="btn btn-sm btn-secondary" onclick="abrirModalProgramarViaje(<?= (int) $csg['id'] ?>, 'RETORNO', false)" title="Programar viaje de recogida / retorno al almacén">
                                                                        🔄 Retorno
                                                                    </button>
                                                                    <button type="button" class="btn btn-sm btn-gold" onclick="abrirModalLiquidacion(<?= (int) $csg['id'] ?>)" style="background: #2e7d52; color: #fff; border-color: #2e7d52;" title="Liquidar y Facturar Consumo Real">
                                                                        💰 Liquidar
                                                                    </button>
                                                                <?php endif; ?>
                                                            <?php else: ?>
                                                                <button type="button" class="btn btn-sm btn-secondary" onclick="abrirModalRetorno(<?= (int) $csg['id'] ?>)" title="Registrar conteo físico de retorno">📦 Retorno</button>
                                                                <button type="button" class="btn btn-sm btn-gold" onclick="abrirModalLiquidacion(<?= (int) $csg['id'] ?>)" style="background: #2e7d52; color: #fff; border-color: #2e7d52;" title="Liquidar y Facturar">💰 Liquidar</button>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                </tr>
                                        <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 2 (NUEVA): SEGUIMIENTO EN VIVO DE VIAJES Y ROTURAS EN RUTA -->
            <div id="tab-seguimiento" class="csg-tab-content <?= $tabInicial === 'seguimiento' ? 'active' : '' ?>">
                <div class="table-card">
                    <div class="table-card-top" style="flex-wrap: wrap; gap: 10px;">
                        <div class="table-card-info">
                            <h2 class="table-card-title">🚚 Seguimiento en Vivo de Envíos y Retornos</h2>
                            <span class="badge-count" id="badgeTotalSeguimiento"><?= count($listaEnvios) ?> <?= count($listaEnvios) === 1 ? 'viaje' : 'viajes' ?></span>
                        </div>

                        <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                            <select id="filtroEstadoViaje" class="form-control" style="width: 155px; height: 34px; font-size: 0.80rem;" onchange="filtrarTablaSeguimiento()">
                                <option value="">Estado: Todos</option>
                                <option value="EN_RUTA">🚚 En Ruta</option>
                                <option value="ENTREGADO">✅ Entregados</option>
                                <option value="PROGRAMADO">🕒 Programados</option>
                            </select>
                            <select id="filtroTipoViaje" class="form-control" style="width: 150px; height: 34px; font-size: 0.80rem;" onchange="filtrarTablaSeguimiento()">
                                <option value="">Tipo: Todos</option>
                                <option value="DESPACHO">Despachos</option>
                                <option value="RETORNO">Retornos</option>
                            </select>
                            <input type="text" id="filtroTextoSeguimiento" class="form-control" placeholder="Consignación, cliente, chofer, placa..." oninput="filtrarTablaSeguimiento()" style="width: 250px; height: 34px; font-size: 0.80rem;" />
                        </div>
                    </div>

                    <div class="table-wrapper csg-table-wrap">
                        <table class="data-table csg-table-compact" id="tablaSeguimiento">
                            <thead>
                                <tr>
                                    <th>Consignación / Cliente</th>
                                    <th>Zona / Dirección</th>
                                    <th>Chofer y Vehículo</th>
                                    <th class="text-center">Carga</th>
                                    <th class="text-center">Estado / Hora</th>
                                    <th class="text-right" style="width: 145px;">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($listaEnvios)): ?>
                                    <tr>
                                        <td colspan="6" style="text-align: center; padding: 38px; color: var(--text-muted);">
                                            Aún no se han programado viajes de consignación a domicilio. Crea una consignación con <strong>Entrega a Domicilio</strong> y pulsa <strong>🚚 Despachar</strong>.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($listaEnvios as $ev):
                                        $estEv = strtoupper((string) $ev['estado']);
                                        $tipoEv = strtoupper((string) $ev['tipo_viaje']);
                                        $busqEv = strtolower($ev['numero_consignacion'] . ' ' . $ev['cliente_nombre'] . ' ' . $ev['nombre_evento'] . ' ' . ($ev['zona_nombre'] ?? '') . ' ' . $ev['chofer_nombre'] . ' ' . $ev['vehiculo_placa']);
                                        $horaRef = $ev['fecha_confirmacion']
                                            ? 'Conf. ' . substr((string) $ev['fecha_confirmacion'], 11, 5)
                                            : ($ev['fecha_salida'] ? 'Sal. ' . substr((string) $ev['fecha_salida'], 11, 5) : '—');
                                        ?>
                                        <tr class="fila-seguimiento"
                                            data-estado="<?= htmlspecialchars($estEv) ?>"
                                            data-tipo="<?= htmlspecialchars($tipoEv) ?>"
                                            data-busqueda="<?= htmlspecialchars($busqEv) ?>">
                                            <td style="min-width: 225px;">
                                                <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                    <strong style="color: #251c16; font-size: 0.86rem; line-height: 1.25;">
                                                        <?= htmlspecialchars($ev['cliente_nombre']) ?>
                                                    </strong>
                                                    <span class="viaje-tipo-pill viaje-tipo-<?= htmlspecialchars($tipoEv) ?>" style="font-size: 0.65rem; padding: 1px 7px;">
                                                        <?= $tipoEv === 'RETORNO' ? '🔄 Retorno' : '🚚 Despacho' ?>
                                                    </span>
                                                </div>
                                                <div style="margin-top: 3px; display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                                    <span class="code-inline" style="font-size: 0.69rem; padding: 1px 6px; white-space: nowrap;"><?= htmlspecialchars($ev['numero_consignacion']) ?></span>
                                                    <span class="cell-sub" style="margin: 0; color: #5c4a39; font-weight: 600;" title="<?= htmlspecialchars($ev['nombre_evento']) ?>">
                                                        <?= htmlspecialchars(mb_strimwidth((string) $ev['nombre_evento'], 0, 34, '...')) ?>
                                                    </span>
                                                </div>
                                            </td>
                                            <td style="min-width: 170px;">
                                                <div><span class="seg-zona-chip">📍 <?= htmlspecialchars($ev['zona_nombre'] ?: 'Zona') ?></span></div>
                                                <div style="font-size: 0.74rem; color: #5c4a39; margin-top: 4px; line-height: 1.3;"><?= htmlspecialchars(mb_strimwidth((string) $ev['direccion_entrega'], 0, 50, '...')) ?></div>
                                            </td>
                                            <td style="white-space: nowrap;">
                                                <div style="font-weight: 700; color: #2b1f18; font-size: 0.84rem;"><?= htmlspecialchars($ev['chofer_nombre']) ?></div>
                                                <div style="margin-top: 4px; display: flex; align-items: center; gap: 6px; font-size: 0.74rem; color: #6f6256;">
                                                    <span class="csg-pick-plate" style="margin-left: 0; font-size: 0.72rem; padding: 1px 6px;"><?= htmlspecialchars($ev['vehiculo_placa']) ?></span>
                                                    <span><?= htmlspecialchars($ev['vehiculo_marca'] . ' ' . $ev['vehiculo_modelo']) ?></span>
                                                </div>
                                            </td>
                                            <td class="text-center" style="white-space: nowrap;">
                                                <?php if ($estEv === 'ENTREGADO'): ?>
                                                    <span class="seg-carga-pill">
                                                        📦 <strong style="color:#2e7d52;"><?= (int) $ev['total_entregada'] ?></strong>/<?= (int) $ev['total_enviada'] ?> sanas
                                                    </span>
                                                    <?php if ((int) $ev['total_merma'] > 0): ?>
                                                        <div style="margin-top: 3px;">
                                                            <span class="badge-mora">💔 Merma: <?= (int) $ev['total_merma'] ?></span>
                                                        </div>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span class="seg-carga-pill">📦 <strong><?= (int) $ev['total_enviada'] ?></strong> uds.</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center" style="white-space: nowrap;">
                                                <div>
                                                    <span class="viaje-est-pill viaje-est-<?= htmlspecialchars($estEv) ?>" style="white-space: nowrap;">
                                                        <?= $estEv === 'EN_RUTA' ? '🚚 EN RUTA' : ($estEv === 'ENTREGADO' ? '✅ ENTREGADO' : htmlspecialchars($estEv)) ?>
                                                    </span>
                                                </div>
                                                <div class="cell-sub" style="margin-top: 3px; font-size: 0.72rem;"><?= htmlspecialchars($horaRef) ?></div>
                                            </td>
                                            <td class="text-right" style="white-space: nowrap;">
                                                <?php if (in_array($estEv, ['EN_RUTA', 'PROGRAMADO'], true) && $puedeConfirmarViajeCsg): ?>
                                                    <button type="button" class="btn btn-sm btn-primary"
                                                        onclick="abrirModalConfirmarViaje(<?= (int) $ev['id'] ?>)">
                                                        ✓ Confirmar
                                                    </button>
                                                <?php else: ?>
                                                    <button type="button" class="btn btn-sm btn-outline" onclick="abrirModalConfirmarViaje(<?= (int) $ev['id'] ?>, true)">
                                                        🔍 Ver Acta
                                                    </button>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 3: RETORNOS PRÓXIMOS / MORA -->
            <div id="tab-pendientes" class="csg-tab-content <?= $tabInicial === 'pendientes' ? 'active' : '' ?>">
                <div class="table-card">
                    <div class="table-card-top">
                        <div class="table-card-info">
                            <h2 class="table-card-title">Retornos Próximos o Vencidos (Semáforo de Custodia)</h2>
                            <span class="badge-count"><?= count($listaPendientes) ?> eventos críticos</span>
                        </div>
                    </div>
                    <div class="table-wrapper csg-table-wrap">
                        <table class="data-table csg-table-compact">
                            <thead>
                                <tr>
                                    <th>Consignación</th><th>Cliente / Evento</th><th>Contacto / Tel.</th>
                                    <th>Retorno / Semáforo</th><th class="text-right">Fianza</th><th class="text-center">Acción</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($listaPendientes)): ?>
                                        <tr><td colspan="6" style="text-align: center; padding: 36px; color: var(--text-muted);">No hay consignaciones vencidas ni próximas a vencer.</td></tr>
                                <?php else: ?>
                                        <?php foreach ($listaPendientes as $pnd):
                                            $esDomPnd = ($pnd['es_a_domicilio'] === true || $pnd['es_a_domicilio'] === 't' || $pnd['es_a_domicilio'] == 1);
                                            ?>
                                                <tr>
                                                    <td style="white-space: nowrap;"><span class="code-inline" style="font-weight: 700;"><?= htmlspecialchars($pnd['numero_consignacion']) ?></span></td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($pnd['cliente_nombre']) ?></strong>
                                                        <div class="cell-sub"><?= htmlspecialchars($pnd['nombre_evento']) ?></div>
                                                    </td>
                                                    <td>
                                                        <div><?= htmlspecialchars($pnd['responsable_evento']) ?></div>
                                                        <div class="cell-sub"><?= htmlspecialchars($pnd['cliente_telefono'] ?: 'Sin Tel.') ?></div>
                                                    </td>
                                                    <td style="white-space: nowrap;">
                                                        <div style="font-weight: 600;"><?= htmlspecialchars($pnd['fecha_estimada_retorno']) ?></div>
                                                        <div style="margin-top: 2px;">
                                                            <?php if ((int) $pnd['dias_restantes'] < 0): ?>
                                                                    <span class="badge-mora"><?= abs((int) $pnd['dias_restantes']) ?>d VENCIDO</span>
                                                            <?php elseif ((int) $pnd['dias_restantes'] === 0): ?>
                                                                    <span class="badge-hoy">VENCE HOY</span>
                                                            <?php else: ?>
                                                                    <span class="badge-alerta">VENCE EN <?= (int) $pnd['dias_restantes'] ?>d</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </td>
                                                    <td class="text-right" style="font-family: var(--font-mono); font-weight: 700; white-space: nowrap;">RD$ <?= number_format((float) $pnd['monto_deposito_garantia'], 2) ?></td>
                                                    <td class="text-center">
                                                        <?php if ($esDomPnd): ?>
                                                            <button type="button" class="btn btn-sm btn-secondary" onclick="abrirModalProgramarViaje(<?= (int) $pnd['id'] ?>, 'RETORNO', true)">🔄 Retorno</button>
                                                        <?php else: ?>
                                                            <button type="button" class="btn btn-sm btn-secondary" onclick="abrirModalRetorno(<?= (int) $pnd['id'] ?>)">📦 Retorno</button>
                                                        <?php endif; ?>
                                                    </td>
                                                </tr>
                                        <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- TAB 4: HISTORIAL LIQUIDADAS -->
            <div id="tab-liquidadas" class="csg-tab-content <?= $tabInicial === 'liquidadas' ? 'active' : '' ?>">
                <div class="table-card">
                    <div class="table-card-top">
                        <div class="table-card-info">
                            <h2 class="table-card-title">Historial de Consignaciones Liquidadas</h2>
                            <span class="badge-count"><?= count($listaLiquidadas) ?> liquidadas</span>
                        </div>
                    </div>
                    <div class="table-wrapper csg-table-wrap">
                        <table class="data-table csg-table-compact">
                            <thead>
                                <tr>
                                    <th>Consignación</th><th>Cliente / Evento</th>
                                    <th class="text-center">Entreg. / Ret. / Cons.</th>
                                    <th>Factura Fiscal</th><th class="text-right">Facturado / Fianza</th><th class="text-center">Detalle</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($listaLiquidadas)): ?>
                                        <tr><td colspan="6" style="text-align: center; padding: 36px; color: var(--text-muted);">Aún no se han liquidado consignaciones.</td></tr>
                                <?php else: ?>
                                        <?php foreach ($listaLiquidadas as $liq):
                                            $esDomLiq = ($liq['es_a_domicilio'] === true || $liq['es_a_domicilio'] === 't' || $liq['es_a_domicilio'] == 1);
                                            $colDesp = $esDomLiq ? (int) $liq['dom_entregado'] : (int) $liq['total_despachado'];
                                            $colDev  = $esDomLiq ? (int) $liq['dom_retornado'] : (int) $liq['total_devuelto'];
                                            $colCons = $esDomLiq ? max(0, $colDesp - $colDev) : (int) $liq['total_consumido'];
                                            ?>
                                                <tr>
                                                    <td style="white-space: nowrap;">
                                                        <span class="code-inline" style="font-weight: 700;"><?= htmlspecialchars($liq['numero_consignacion']) ?></span>
                                                        <?php if ($esDomLiq): ?>
                                                            <div style="font-size: 0.67rem; color: #0277bd; font-weight: 700;">🚚 <?= htmlspecialchars($liq['zona_nombre'] ?: 'Domicilio') ?></div>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <strong><?= htmlspecialchars($liq['cliente_nombre']) ?></strong>
                                                        <div class="cell-sub"><?= htmlspecialchars($liq['nombre_evento']) ?></div>
                                                    </td>
                                                    <td class="text-center" style="white-space: nowrap; font-family: var(--font-mono);">
                                                        <span><?= $colDesp ?></span> /
                                                        <span style="color: #2e7d52; font-weight: 700;"><?= $colDev ?></span> /
                                                        <span style="color: #b53d32; font-weight: 700;"><?= $colCons ?></span>
                                                    </td>
                                                    <td>
                                                        <?php if ($liq['numero_factura']): ?>
                                                                <span class="code-inline" style="color: #1e6091; font-weight: 700;"><?= htmlspecialchars($liq['numero_factura']) ?></span>
                                                                <div class="cell-sub"><?= htmlspecialchars($liq['ncf'] ?: 'S/C') ?></div>
                                                        <?php else: ?>
                                                                <span class="badge badge-info">SIN CONSUMO</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td class="text-right" style="font-family: var(--font-mono); white-space: nowrap;">
                                                        <div style="font-weight: 700; color: #1e6091;">RD$ <?= number_format((float) ($liq['monto_facturado'] ?? 0), 2) ?></div>
                                                        <div class="cell-sub">Fianza: RD$ <?= number_format((float) $liq['monto_deposito_garantia'], 2) ?></div>
                                                    </td>
                                                    <td class="text-center"><button type="button" class="btn btn-sm btn-outline" onclick="abrirModalDetalle(<?= (int) $liq['id'] ?>)">🔍 Ver</button></td>
                                                </tr>
                                        <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </main>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 1: NUEVA CONSIGNACIÓN (CON BOTÓN Y AVISO COMPACTO A DOMICILIO)      -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalNuevaConsignacion" style="padding: 10px;">
        <div class="modal-dialog modal-xl" style="width: 98vw; max-width: 1580px; max-height: 95vh;">
            <div class="modal-header">
                <h3><span>🍾</span> Nueva Consignación (Despacho para Eventos y Bodas)</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalNuevaConsignacion')">&times;</button>
            </div>
            <form id="formNuevaConsignacion" onsubmit="guardarNuevaConsignacion(event)">
                <div class="modal-body" style="padding: 10px 16px;">
                    <!-- CABECERA DEL PEDIDO DE CONSIGNACIÓN -->
                    <div style="background: #faf8f5; border: 1px solid #eae3d5; border-radius: 8px; padding: 9px 12px; display: grid; grid-template-columns: 2.35fr 0.95fr; gap: 12px; align-items: start; margin-bottom: 8px;">
                        <div style="display: flex; flex-direction: column; gap: 7px;">
                            <!-- Fila 1: Cliente, Nombre Evento y Responsable más amplios -->
                            <div style="display: grid; grid-template-columns: 1.25fr 1fr 1fr; gap: 8px; align-items: end;">
                                <div class="form-group" style="margin: 0; position: relative; min-width: 0;">
                                    <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Cliente Registrado <span style="color:red;">*</span></label>
                                    <input type="hidden" id="csgCliente" name="cliente_id" value="" required />
                                    <div id="boxBusquedaClienteCsg" style="position: relative;">
                                        <input type="text" id="inputBuscarClienteCsg" class="form-control" placeholder="🔍 Escriba nombre o RNC..." autocomplete="off" oninput="filtrarClientesCsg(this.value)" onfocus="abrirDropdownClientesCsg()" style="height: 30px; font-size: 0.80rem; width: 100%;" />
                                        <div id="dropdownClientesCsg" style="display: none; position: absolute; top: 100%; left: 0; right: 0; max-height: 180px; overflow-y: auto; background: #ffffff; border: 1.5px solid #d4c1a7; border-radius: 6px; box-shadow: 0 4px 14px rgba(0,0,0,0.15); z-index: 1050; margin-top: 2px;"></div>
                                    </div>
                                    <div id="badgeClienteElegidoCsg" style="display: none; background: #fdf5ea; border: 1px solid #dfcaa4; border-radius: 6px; padding: 2px 8px; align-items: center; justify-content: space-between; height: 30px;">
                                        <div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 0.78rem; color: #211813;">
                                            <strong id="txtNombreClienteCsg">—</strong>
                                            <small id="txtDetalleClienteCsg" style="color: #7a6b5d; margin-left: 6px;"></small>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-secondary" onclick="limpiarClienteSeleccionadoCsg()" style="padding: 1px 6px; font-size: 0.68rem; height: 20px; flex-shrink: 0;">✕ Cambiar</button>
                                    </div>
                                </div>

                                <div class="form-group" style="margin: 0; min-width: 0;">
                                    <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Nombre del Evento <span style="color:red;">*</span></label>
                                    <input type="text" id="csgNombreEvento" class="form-control" placeholder="Ej: Boda Martínez - Gómez" required style="height: 30px; font-size: 0.80rem;" />
                                </div>

                                <div class="form-group" style="margin: 0; min-width: 0;">
                                    <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Responsable / Contacto <span style="color:red;">*</span></label>
                                    <input type="text" id="csgResponsable" class="form-control" placeholder="Ej: Lic. Martínez (809-555-0192)" required style="height: 30px; font-size: 0.80rem;" />
                                </div>
                            </div>

                            <!-- Fila 2: Misma grilla 3 columnas que Fila 1 (Fecha+Almacén bajo Cliente | Fianza bajo Evento | Domicilio bajo Responsable) -->
                            <div style="display: grid; grid-template-columns: 1.25fr 1fr 1fr; gap: 8px; align-items: end;">
                                <div style="display: grid; grid-template-columns: 0.92fr 1.08fr; gap: 8px; min-width: 0;">
                                    <div class="form-group" style="margin: 0; min-width: 0;">
                                        <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Fecha Est. Retorno <span style="color:red;">*</span></label>
                                        <input type="date" id="csgFechaRetorno" class="form-control" min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+7 days')) ?>" required style="height: 30px; font-size: 0.80rem;" />
                                    </div>
                                    <div class="form-group" style="margin: 0; min-width: 0;">
                                        <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Almacén de Despacho <span style="color:red;">*</span></label>
                                        <select id="csgAlmacen" class="form-control" onchange="limpiarCarritoDespacho(); cargarCatalogoAlmacenCsg();" style="height: 30px; font-size: 0.80rem;">
                                            <?php foreach ($almacenesList as $alm): ?>
                                                    <option value="<?= (int) $alm['id'] ?>"><?= htmlspecialchars($alm['nombre']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-group" style="margin: 0; min-width: 0;">
                                    <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px;">Fianza / Garantía (DOP)</label>
                                    <div style="display: flex; gap: 6px;">
                                        <input type="number" step="0.01" min="0" id="csgMontoFianza" class="form-control" value="0.00" style="font-family: var(--font-mono); font-weight: 700; width: 115px; flex-shrink: 0; padding: 0 6px; height: 30px; font-size: 0.80rem;" oninput="actualizarSubpanelFianza()" />
                                        <select id="csgMetodoFianza" class="form-control" style="flex: 1; min-width: 0; height: 30px; font-size: 0.80rem;" onchange="actualizarSubpanelFianza()">
                                            <?php foreach ($metodosPagoList as $mp): ?>
                                                    <option value="<?= (int) $mp['id'] ?>" data-codigo="<?= htmlspecialchars(strtoupper($mp['codigo'])) ?>"><?= htmlspecialchars($mp['descripcion']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-group" style="margin: 0; min-width: 0;">
                                    <label class="form-label" style="font-size: 0.70rem; font-weight: 700; margin-bottom: 2px; visibility: hidden;">Envío</label>
                                    <button type="button" id="btnToggleModalDomicilioCsg" class="csg-dom-btn" onclick="abrirModalDomicilioCsg()" title="Configurar entrega a domicilio (Zona y Dirección)" style="width: 100%; justify-content: space-between;">
                                        <span>🚚 ¿Entrega a Domicilio?</span>
                                        <span class="dom-pill-state" id="pillEstadoDomBtn">NO</span>
                                    </button>
                                </div>
                            </div>

                            <!-- Subpanel dinámico de datos de Fianza (solo si monto > 0) -->
                            <div id="csgSubpanelFianza" style="display: none; background: #fff; border: 1px solid #dfcaa4; border-radius: 6px; padding: 6px 10px; font-size: 0.78rem;"></div>
                        </div>

                        <!-- Autorización Supervisor -->
                        <div style="background: #fff8eb; border: 1.5px solid #f0d8a8; border-radius: 6px; padding: 8px 10px; display: flex; flex-direction: column; gap: 5px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #fae8c8; padding-bottom: 3px;">
                                <span style="font-size: 0.70rem; font-weight: 700; color: #7a5216; text-transform: uppercase;">🛡️ Autorización Supervisor</span>
                                <small style="color: #9a6828; font-size: 0.65rem; font-weight: 600;">Obligatorio</small>
                            </div>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" style="font-size: 0.68rem; font-weight: 700; margin-bottom: 1px;">Supervisor Autorizado <span style="color:red;">*</span></label>
                                <select id="csgSupervisor" class="form-control" required style="height: 28px; font-size: 0.78rem; padding: 2px 6px;">
                                    <option value="">-- Seleccionar Supervisor --</option>
                                    <?php foreach ($supervisoresList as $sup): ?>
                                            <option value="<?= htmlspecialchars($sup['usuario_id']) ?>"><?= htmlspecialchars($sup['nombre_completo']) ?> (<?= htmlspecialchars($sup['username']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" style="font-size: 0.68rem; font-weight: 700; margin-bottom: 1px;">PIN Numérico <span style="color:red;">*</span></label>
                                <input type="password" id="csgPin" class="form-control" maxlength="6" placeholder="PIN de 4 a 6 dígitos" required autocomplete="off" style="height: 28px; font-size: 0.78rem; padding: 2px 6px;" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6);" />
                            </div>
                        </div>
                    </div>

                    <!-- AVISO COMPACTO Y LARGO DE ENTREGA A DOMICILIO (ESTILO FACTURACIÓN) -->
                    <div id="bannerDomicilioActivoCsg" class="csg-domicilio-summary-bar" style="display: none;">
                        <div class="csg-domicilio-summary-left">
                            <span style="font-size: 1rem; flex-shrink: 0;">🚚</span>
                            <div class="csg-domicilio-summary-text" id="textoResumenDomicilioCsg"></div>
                        </div>
                        <div class="csg-domicilio-summary-actions">
                            <button type="button" class="btn btn-sm btn-outline" style="padding: 2px 8px; font-size: 0.72rem; height: 23px;" onclick="abrirModalDomicilioCsg()">Editar</button>
                            <button type="button" class="btn btn-sm btn-secondary" style="padding: 2px 8px; font-size: 0.72rem; height: 23px; color: #b53d32; border-color: #e2b4af;" onclick="quitarConfiguracionDomicilioCsg()">Cambiar a Mostrador</button>
                        </div>
                    </div>

                    <!-- CATÁLOGO Y CARRITO (Un poco más compactos para dar espacio limpio a la cabecera y aviso) -->
                    <div class="grid-split-consignacion" style="display: grid; grid-template-columns: 0.9fr 1.5fr; gap: 14px; align-items: stretch;">
                        <div style="background: #faf8f5; border: 1.5px solid #dfcaa4; border-radius: 8px; padding: 9px 11px; display: flex; flex-direction: column; height: clamp(360px, 46vh, 505px); gap: 7px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #ebdcc5; padding-bottom: 4px;">
                                <span style="font-size: 0.74rem; font-weight: 700; color: var(--accent-gold); text-transform: uppercase;">Catálogo de Artículos</span>
                                <span style="font-size: 0.70rem; color: var(--text-muted); font-weight: 600;">Con stock disponible</span>
                            </div>
                            <input type="text" id="inputBuscarCatalogoCsg" class="form-control" placeholder="🔍 Buscar licor, whisky, vino o SKU..." oninput="alFiltrarCatalogoCsg(this.value)" style="height: 32px; font-size: 0.81rem; flex-shrink: 0;" />
                            <div id="panelResultadosCatalogoCsg" style="flex: 1; min-height: 0; overflow-y: auto; background: #ffffff; border: 1px solid #dfcaa4; border-radius: 6px; padding: 5px; display: flex; flex-direction: column; gap: 5px;"></div>
                        </div>

                        <div style="background: #faf8f5; border: 1.5px solid #dfcaa4; border-radius: 8px; padding: 9px 11px; display: flex; flex-direction: column; height: clamp(360px, 46vh, 505px); gap: 7px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #ebdcc5; padding-bottom: 2px;">
                                <span style="font-size: 0.74rem; font-weight: 700; color: var(--accent-gold); text-transform: uppercase;">Mercancía en la Consignación</span>
                                <small style="color: var(--text-muted); font-size: 0.70rem; font-weight: 600;">Precio base (pre-impuestos)</small>
                            </div>
                            <div style="flex: 1; min-height: 0; overflow-y: auto; background: #ffffff; border: 1px solid #dfcaa4; border-radius: 6px;">
                                <table class="data-table" style="font-size: 0.78rem; margin: 0; width: 100%; border-collapse: collapse;">
                                    <thead style="position: sticky; top: 0; z-index: 5;">
                                        <tr style="background: #f6efe4; white-space: nowrap;">
                                            <th style="width: 34%; padding: 5px 6px; font-size: 0.68rem;">Producto</th>
                                            <th style="width: 20%; padding: 5px 4px; font-size: 0.68rem;">Lote (FEFO)</th>
                                            <th style="width: 12%; text-align: center; padding: 5px 4px; font-size: 0.68rem;">Cant. *</th>
                                            <th style="width: 16%; text-align: right; padding: 5px 4px; font-size: 0.68rem;">Precio Base *</th>
                                            <th style="width: 14%; text-align: right; padding: 5px 6px; font-size: 0.68rem;">Subtotal</th>
                                            <th style="width: 4%; text-align: center; padding: 5px 2px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="csgTbodyCarrito">
                                        <tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-muted); font-size: 0.80rem;">Haz clic en <strong>+ Agregar</strong> en el catálogo de la izquierda.</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div style="background: #ffffff; border: 1px solid #dfcaa4; border-radius: 6px; padding: 5px 10px; display: flex; justify-content: space-between; align-items: center; font-weight: 700; flex-shrink: 0;">
                                <span style="font-size: 0.76rem; color: #5a3e24;">Total Botellas: <strong id="csgTxtTotalBotellas" style="color: #1e6091; font-family: var(--font-mono);">0</strong> u.</span>
                                <span style="font-size: 0.84rem; font-family: var(--font-mono); color: var(--accent-gold);">Subtotal Base: <strong id="csgTxtTotalValor">RD$ 0.00</strong></span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer" style="padding: 9px 16px; display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                    <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.85rem; font-weight: 700; color: #5a3818; background: #fff8eb; border: 1.5px solid #d9b67e; padding: 6px 13px; border-radius: 8px; user-select: none;">
                        <input type="checkbox" id="chkEnviarCorreoNuevaCsg" style="width: 17px; height: 17px; accent-color: #a66e2e; cursor: pointer;" />
                        <span>📧 Enviar comprobante PDF por correo al cliente (Opcional)</span>
                    </label>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalNuevaConsignacion')">Cancelar</button>
                        <button type="submit" class="btn btn-primary" id="btnGuardarNuevaConsignacion" style="padding: 7px 20px;">📦 Despachar y Reservar Stock</button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 1B: CONFIGURACIÓN DE ENTREGA A DOMICILIO (SWITCH, ZONA Y DIRECCIÓN) -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalDomicilioConsignacion" style="z-index: 2150;">
        <div class="modal-dialog modal-lg" style="max-width: 980px; width: 95vw;">
            <div class="modal-header">
                <h3><span>🚚</span> Entrega a Domicilio de Consignación</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalDomicilioConsignacion')">&times;</button>
            </div>
            <form id="formDomicilioConsignacion" onsubmit="confirmarModalDomicilioCsg(event)">
                <div class="modal-body" style="padding: 16px 20px;">
                    <div class="csg-switch-row" style="margin-bottom: 14px;">
                        <div>
                            <div style="font-weight: 800; font-size: 0.90rem; color: #251c16;">¿Entrega a Domicilio?</div>
                            <div style="font-size: 0.76rem; color: #7a6b5d;">Actívalo para seleccionar zona, chofer disponible, vehículo de la flota y dirección exacta.</div>
                        </div>
                        <label class="csg-switch-toggle">
                            <input type="checkbox" id="chkSwitchDomicilioModal" onchange="alAlternarSwitchDomicilioModal()" />
                            <span class="csg-switch-slider"></span>
                        </label>
                    </div>

                    <div id="camposDomicilioModalWrap" class="csg-dom-modal-grid">
                        <!-- COLUMNA IZQUIERDA: ZONA + DIRECCIÓN -->
                        <div class="csg-dom-col">
                            <div class="form-group" style="margin-bottom: 0;">
                                <label class="form-label" style="font-size: 0.76rem; font-weight: 700;">1. ZONA DE ENVÍO *</label>
                                <input type="text" id="inputBuscarZonaCsg" class="form-control" placeholder="🔍 Filtrar zona por nombre..." oninput="filtrarZonasModalCsg()" style="margin-bottom: 7px; height: 34px; font-size: 0.82rem;" />
                                <input type="hidden" id="domZonaIdSeleccionada" value="" />
                                <div class="csg-zona-pick-grid" id="gridZonasDomicilioCsg">
                                    <?php if (empty($zonasEnvioList)): ?>
                                        <div style="padding: 12px; color: #8c8173; font-size: 0.80rem;">No hay Zonas de Envío activas configuradas.</div>
                                    <?php else: ?>
                                        <?php foreach ($zonasEnvioList as $z): ?>
                                            <button type="button" class="csg-zona-pick-btn"
                                                data-zona-id="<?= (int) $z['id'] ?>"
                                                data-zona-nombre="<?= htmlspecialchars($z['nombre'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-zona-buscar="<?= htmlspecialchars(mb_strtolower($z['nombre'], 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>"
                                                onclick='seleccionarZonaDomicilioCsg(<?= (int) $z['id'] ?>, <?= json_encode($z['nombre'], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>
                                                <span style="font-weight: 700; font-size: 0.82rem; color: #251c16;">📍 <?= htmlspecialchars($z['nombre']) ?></span>
                                                <span style="font-size: 0.72rem; color: #7a6b5d;">~<?= (int) $z['tiempo_promedio_min'] ?> min est.</span>
                                            </button>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <label class="form-label" for="domDireccionEntregaInput" style="font-size: 0.76rem; font-weight: 700;">4. DIRECCIÓN EXACTA DEL EVENTO / ENTREGA *</label>
                                <textarea id="domDireccionEntregaInput" class="form-control" rows="4" maxlength="300" placeholder="Salón de eventos, calle, número, sector y punto de referencia..."></textarea>
                            </div>
                        </div>

                        <!-- COLUMNA DERECHA: CHOFERES + VEHÍCULOS -->
                        <div class="csg-dom-col">
                            <div class="form-group" style="margin-bottom: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                                    <label class="form-label" style="font-size: 0.76rem; font-weight: 700; margin: 0;">2. CHOFER DISPONIBLE EN LA ZONA</label>
                                    <small id="domAvisoChofer" style="font-size: 0.71rem; color: #7a6b5d;">Selecciona una zona a la izquierda</small>
                                </div>
                                <input type="hidden" id="domChoferId" value="" />
                                <div class="csg-pick-list" id="listaChoferesDomCsg">
                                    <div class="csg-pick-empty">Selecciona una zona de envío para ver los choferes disponibles.</div>
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
                                    <label class="form-label" style="font-size: 0.76rem; font-weight: 700; margin: 0;">3. VEHÍCULO DISPONIBLE (CONSIGNACIÓN / AMBOS)</label>
                                    <small id="domAvisoVehiculo" style="font-size: 0.71rem; color: #7a6b5d;">Flota disponible</small>
                                </div>
                                <input type="hidden" id="domVehiculoId" value="" />
                                <div class="csg-pick-list" id="listaVehiculosDomCsg">
                                    <div class="csg-pick-empty">Selecciona una zona de envío para ver los vehículos disponibles.</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalDomicilioConsignacion')">Cancelar</button>
                    <button type="submit" class="btn btn-primary">Confirmar Entrega a Domicilio</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 1C: PROGRAMAR VIAJE (DESPACHO O RETORNO CON CONTROL DE CAPACIDAD)   -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalProgramarViaje">
        <div class="modal-dialog modal-lg" style="max-width: 960px;">
            <div class="modal-header">
                <h3 id="tituloModalProgramarViaje"><span>🚚</span> Programar Viaje de Despacho</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalProgramarViaje')">&times;</button>
            </div>
            <form id="formProgramarViaje" onsubmit="guardarViajeProgramado(event)">
                <input type="hidden" id="viajeConsignacionId" value="" />
                <input type="hidden" id="viajeTipoInput" value="DESPACHO" />

                <div class="modal-body">
                    <div id="viajeBannerInfo" style="background: #fdfaf6; border: 1px solid #e6dac8; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; font-size: 0.83rem;"></div>

                    <div id="viajeSeccionSelectores">
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" style="font-weight: 700;">1. Chofer Disponible en la Zona <span style="color:red;">*</span></label>
                                <select id="viajeChoferId" class="form-control" required></select>
                                <small id="viajeAvisoChofer" style="font-size: 0.73rem; color: #7a6b5d;"></small>
                            </div>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" style="font-weight: 700;">2. Vehículo Disponible (Consignación / Ambos) <span style="color:red;">*</span></label>
                                <select id="viajeVehiculoId" class="form-control" required onchange="recalcularCapacidadViaje()"></select>
                                <small id="viajeAvisoVehiculo" style="font-size: 0.73rem; color: #7a6b5d;"></small>
                            </div>
                        </div>

                        <!-- Medidor de capacidad máxima del vehículo -->
                        <div class="cap-meter-wrap">
                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                                <div style="font-size: 0.82rem; font-weight: 700; color: #251c16;">
                                    📦 Carga del Viaje: <strong id="txtUnidadesCargadasViaje" style="color: #1e6091; font-family: var(--font-mono);">0</strong>
                                    / <span id="txtCapacidadMaxViaje" style="font-family: var(--font-mono);">0</span> uds. máx.
                                </div>
                                <div style="display: flex; gap: 6px;">
                                    <button type="button" class="btn btn-sm btn-outline" style="padding: 2px 8px; font-size: 0.73rem;" onclick="autoCargarHastaCapacidadViaje()">⚡ Cargar hasta capacidad</button>
                                    <button type="button" class="btn btn-sm btn-secondary" style="padding: 2px 8px; font-size: 0.73rem;" onclick="limpiarCargaViaje()">Limpiar</button>
                                </div>
                            </div>
                            <div class="cap-progress-track">
                                <div class="cap-progress-fill" id="barraCapacidadViaje" style="width: 0%;"></div>
                            </div>
                        </div>

                        <div class="table-wrapper" style="max-height: 250px; overflow-y: auto; margin-bottom: 12px;">
                            <table class="data-table" style="font-size: 0.83rem;">
                                <thead>
                                    <tr>
                                        <th>Producto</th>
                                        <th>Lote</th>
                                        <th class="text-center" id="thColReferenciaViaje">Contratadas</th>
                                        <th class="text-center" id="thColPendienteViaje">Saldo Pendiente</th>
                                        <th class="text-center" style="width: 145px;">Unidades en este Viaje *</th>
                                    </tr>
                                </thead>
                                <tbody id="tbodyItemsProgramarViaje"></tbody>
                            </table>
                        </div>

                        <div class="form-group" style="margin-bottom: 0;">
                            <label class="form-label" style="font-size: 0.78rem; font-weight: 700;">Observaciones de Salida (Opcional)</label>
                            <input type="text" id="viajeObservaciones" class="form-control" maxlength="240" placeholder="Ej: Entregar en recepción del salón principal..." />
                        </div>
                    </div>

                    <!-- Panel especial si es RETORNO y el cliente consumió el 100% (0 botellas por recoger) -->
                    <div id="viajePanelSinSaldoRetorno" style="display: none; text-align: center; padding: 24px 16px; background: #eef8f2; border: 1px solid #c2e5d1; border-radius: 8px;">
                        <div style="font-size: 1.8rem; margin-bottom: 6px;">🍾</div>
                        <h4 style="color: #2e7d52; margin-bottom: 6px;">No quedan botellas pendientes por recoger</h4>
                        <p style="font-size: 0.84rem; color: #4a5d50; margin-bottom: 14px;">
                            Todas las botellas entregadas fueron consumidas o ya retornaron al almacén. Puedes proceder directamente a la liquidación fiscal.
                        </p>
                        <button type="button" class="btn btn-primary" style="background: #2e7d52 !important; border-color: #2e7d52 !important;" onclick="irDirectoALiquidarDesdeViaje()">
                            💰 Ir Directo a Liquidar y Facturar Consumo
                        </button>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalProgramarViaje')">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="btnConfirmarSalidaViaje">🚚 Confirmar Salida y Poner EN RUTA</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 1D: CONFIRMAR ENTREGA / LLEGADA Y ROTURAS EN RUTA (SEGUIMIENTO)     -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalConfirmarViaje">
        <div class="modal-dialog modal-lg" style="max-width: 1020px; width: 95vw;">
            <div class="modal-header">
                <h3 id="tituloModalConfirmarViaje"><span>✅</span> Confirmar Entrega e Incidencias de Ruta</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalConfirmarViaje')">&times;</button>
            </div>
            <form id="formConfirmarViaje" onsubmit="guardarConfirmacionViaje(event)">
                <input type="hidden" id="confEnvioId" value="" />
                <input type="hidden" id="confTipoViaje" value="DESPACHO" />

                <div class="modal-body" style="padding: 16px 20px;">
                    <div id="confBannerViaje" style="background: linear-gradient(90deg, #fdf6e9 0%, #faf6ef 100%); border: 1.5px solid #e4d1b4; border-left: 4px solid #a66e2e; border-radius: 8px; padding: 11px 15px; margin-bottom: 14px; font-size: 0.83rem;"></div>

                    <div class="table-wrapper" style="max-height: 300px; overflow-y: auto; margin-bottom: 14px; border: 1px solid #e7dccb; border-radius: 8px;">
                        <table class="data-table" style="font-size: 0.82rem;">
                            <thead>
                                <tr>
                                    <th style="min-width: 240px;">Producto / Lote</th>
                                    <th class="text-center" style="width: 90px;">Enviadas</th>
                                    <th class="text-center" style="width: 135px;" id="thConfEntregadas">Entregadas Sanas *</th>
                                    <th class="text-center" style="width: 125px;">Rotura / Merma</th>
                                    <th style="min-width: 230px;">Observación de Incidencia</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyConfirmarViaje"></tbody>
                        </table>
                    </div>

                    <div id="confResumenTotalesBar" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; background: #faf6ef; border: 1px solid #e5d6be; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px;">
                        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap; font-size: 0.83rem;">
                            <span style="display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; background: #eef8f2; border: 1px solid #c2e5d1; color: #2e7d52; font-weight: 700;">
                                ✓ Sanas: <strong id="confTxtTotalSanas">0</strong> uds.
                            </span>
                            <span style="display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; background: #fdf0ee; border: 1px solid #efc7c2; color: #b53d32; font-weight: 700;">
                                💔 Rotas (Merma): <strong id="confTxtTotalRotas">0</strong> uds.
                            </span>
                        </div>
                        <div id="confAvisoMermaAuto" style="display: none; font-size: 0.77rem; font-weight: 700; color: #c62828;">
                            ⚠️ Se asentará automáticamente MERMA_ROTURA en Kardex (no se cobrarán al cliente).
                        </div>
                    </div>

                    <!-- ACTA DE RECEPCIÓN: RECIBIDO POR, CALIFICACIÓN Y OBSERVACIONES RÁPIDAS -->
                    <div style="display: grid; grid-template-columns: 1.25fr 1fr; gap: 12px; margin-bottom: 10px;">
                        <div class="form-group" style="margin: 0;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                <label class="form-label" for="confRecibidoPor" style="font-size: 0.75rem; font-weight: 700; margin: 0;">RECIBIDO POR (NOMBRE / RELACIÓN) <span style="color:red;">*</span></label>
                                <button type="button" id="btnConfUsarResponsable" class="csg-chip-btn" onclick="usarResponsableEventoReceptor()">Usar responsable</button>
                            </div>
                            <input type="text" id="confRecibidoPor" class="form-control" required minlength="2" maxlength="120"
                                placeholder="Ej. Responsable del evento, recepción del salón, encargado..." style="height: 36px; font-size: 0.82rem;" />
                        </div>

                        <div class="form-group" style="margin: 0;">
                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                                <label class="form-label" style="font-size: 0.75rem; font-weight: 700; margin: 0;">CALIFICACIÓN DEL VIAJE (OPCIONAL)</label>
                                <button type="button" id="btnConfLimpiarEstrellas" class="csg-chip-btn" onclick="seleccionarCalificacionViaje(0)" style="display: none;">Quitar</button>
                            </div>
                            <input type="hidden" id="confCalificacionViaje" value="" />
                            <div class="csg-star-bar" id="confEstrellasBar" style="width: 100%; justify-content: space-between;">
                                <div style="display: inline-flex; align-items: center; gap: 2px;">
                                    <button type="button" class="csg-star-btn" data-star="1" onclick="seleccionarCalificacionViaje(1)" title="1 estrella">★</button>
                                    <button type="button" class="csg-star-btn" data-star="2" onclick="seleccionarCalificacionViaje(2)" title="2 estrellas">★</button>
                                    <button type="button" class="csg-star-btn" data-star="3" onclick="seleccionarCalificacionViaje(3)" title="3 estrellas">★</button>
                                    <button type="button" class="csg-star-btn" data-star="4" onclick="seleccionarCalificacionViaje(4)" title="4 estrellas">★</button>
                                    <button type="button" class="csg-star-btn" data-star="5" onclick="seleccionarCalificacionViaje(5)" title="5 estrellas">★</button>
                                </div>
                                <span id="confLblCalificacion" style="font-size: 0.74rem; font-weight: 600; color: #7a6b5d;">Sin calificar</span>
                            </div>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom: 0;">
                        <label class="form-label" for="confObservacionesViaje" style="font-size: 0.75rem; font-weight: 700; margin-bottom: 4px;">OBSERVACIONES DEL VIAJE (OPCIONAL)</label>
                        <textarea id="confObservacionesViaje" class="form-control" rows="2" maxlength="500"
                            placeholder="Ej. Entregado completo en el salón y cliente conforme..." style="font-size: 0.81rem;"></textarea>
                        <div id="confChipsObsWrap" style="display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px;">
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Entregado completo y cliente conforme.')">Cliente conforme</button>
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Entrega puntual y sin novedades en ruta.')">Entrega puntual</button>
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Botella rota en ruta por frenazo brusco.')">Botella rota por frenazo</button>
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Caja golpeada durante la descarga en el salón.')">Caja golpeada en descarga</button>
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Demora en recepción del salón del evento.')">Demora en recepción</button>
                            <button type="button" class="csg-chip-btn" onclick="agregarObsRapidaViaje('Retorno revisado y botellas selladas en perfecto estado.')">Retorno sellado OK</button>
                        </div>
                    </div>

                    <div id="confWrapIrALiquidar" style="display: none; margin-top: 10px; padding: 9px 12px; background: #eef8f2; border: 1px solid #c2e5d1; border-radius: 7px;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.83rem; font-weight: 700; color: #2e7d52; margin: 0;">
                            <input type="checkbox" id="chkAbrirLiquidacionTrasRetorno" checked />
                            <span>Abrir inmediatamente la Liquidación y Facturación Fiscal (total entregado − total retornado) al confirmar llegada</span>
                        </label>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalConfirmarViaje')">Cerrar</button>
                    <button type="submit" class="btn btn-primary" id="btnGuardarConfirmacionViaje" style="background: #2e7d52 !important; border-color: #2e7d52 !important;">
                        ✅ Confirmar y Liberar Chofer / Vehículo
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 2: REGISTRAR RETORNO FÍSICO MOSTRADOR (FASE 2 TRADICIONAL)          -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalRetornoFisico">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <h3><span>📦</span> Conteo Físico y Retorno de Mercancía Post-Evento</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalRetornoFisico')">&times;</button>
            </div>
            <form id="formRetornoFisico" onsubmit="guardarRetornoFisico(event)">
                <input type="hidden" id="retConsignacionId" />
                <div class="modal-body">
                    <div id="retCabeceraInfo" style="background: #fdfaf6; border: 1px solid var(--border-light); border-radius: 8px; padding: 12px 16px; margin-bottom: 14px;"></div>

                    <p style="font-size: 0.84rem; color: var(--text-muted); margin-bottom: 10px;">
                        Digita las botellas que regresaron <strong>selladas e intactas</strong> al almacén. El consumo base se calcula automáticamente:
                    </p>

                    <div class="table-wrapper" style="max-height: 280px; overflow-y: auto; margin-bottom: 14px;">
                        <table class="data-table" style="font-size: 0.84rem;">
                            <thead>
                                <tr>
                                    <th>Producto Maestro</th><th>Lote</th><th class="text-center">Despachadas</th>
                                    <th class="text-center" style="width: 130px;">Devueltas</th><th class="text-center" style="width: 130px;">Consumidas</th>
                                    <th class="text-right">Precio Pactado</th><th class="text-right">Subtotal Base</th>
                                </tr>
                            </thead>
                            <tbody id="retTbodyArticulos"></tbody>
                        </table>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center; background: #faf7f2; border: 1px solid var(--border-light); border-radius: 8px; padding: 12px 16px; margin-bottom: 14px; flex-wrap: wrap; gap: 8px;">
                        <div>
                            <span>Total Devueltas: <strong id="retTxtTotalDevueltas" style="color: #2e7d52;">0</strong></span>
                            <span style="margin-left: 14px;">Total Consumidas: <strong id="retTxtTotalConsumidas" style="color: #b53d32;">0</strong></span>
                        </div>
                        <div>
                            <span>Subtotal Consumo (antes de imp.):</span>
                            <strong id="retTxtTotalConsumoMonto" style="font-size: 1.12rem; font-family: var(--font-mono); color: var(--text-dark); margin-left: 6px;">RD$ 0.00</strong>
                        </div>
                    </div>

                    <div style="background: #fff8eb; border: 1px solid #f0d8a8; border-radius: 8px; padding: 12px 16px;">
                        <h4 style="font-size: 0.84rem; font-weight: 700; color: #7a5216; margin-bottom: 8px;">🛡️ Auditoría del Conteo Físico por Supervisor</h4>
                        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 12px;">
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label">Supervisor <span style="color:red;">*</span></label>
                                <select id="retSupervisor" class="form-control" required>
                                    <option value="">-- Seleccionar Supervisor --</option>
                                    <?php foreach ($supervisoresList as $sup): ?>
                                            <option value="<?= htmlspecialchars($sup['usuario_id']) ?>"><?= htmlspecialchars($sup['nombre_completo']) ?> (<?= htmlspecialchars($sup['username']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label">PIN Numérico <span style="color:red;">*</span></label>
                                <input type="password" id="retPin" class="form-control" maxlength="6" placeholder="PIN de 4 a 6 dígitos" required autocomplete="off" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6);" />
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalRetornoFisico')">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="btnGuardarRetorno" style="background: #1e6091 !important; border-color: #1e6091 !important;">💾 Asentar Conteo y Actualizar Consumo</button>
                </div>
            </form>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 3: LIQUIDACIÓN FINANCIERA, FACTURA FISCAL Y SPLIT                   -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalLiquidacionFinanciera">
        <div class="modal-dialog modal-lg">
            <div class="modal-header">
                <h3><span>💰</span> Liquidación Financiera, Facturación Fiscal y Split</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalLiquidacionFinanciera')">&times;</button>
            </div>
            <form id="formLiquidacionFinanciera" onsubmit="guardarLiquidacionFinanciera(event)">
                <input type="hidden" id="liqConsignacionId" />
                <div class="modal-body">
                    <div id="liqBannerConteo" style="background: #fdfaf6; border: 1px solid var(--border-light); border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; font-size: 0.82rem;"></div>

                    <div class="csg-liquidacion-grid" style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin-bottom: 14px;">
                        <div class="csg-liq-box">
                            <small>Subtotal Consumo</small>
                            <strong id="liqTxtSubtotal" style="color: #251c16;">RD$ 0.00</strong>
                        </div>
                        <div class="csg-liq-box">
                            <small>Impuestos (ITBIS / ISC)</small>
                            <strong id="liqTxtImpuestos" style="color: #a66e2e;">RD$ 0.00</strong>
                            <div id="liqPillsImpuestos" style="font-size: 0.68rem; color: #7a6b5d; margin-top: 2px;"></div>
                        </div>
                        <div class="csg-liq-box">
                            <small>Total Factura vs Fianza</small>
                            <strong id="liqTxtTotalConsumido" style="color: #b53d32;">RD$ 0.00</strong>
                            <div style="font-size: 0.72rem; color: #2e7d52; font-weight: 700;">Fianza: <span id="liqTxtMontoFianza">RD$ 0.00</span></div>
                        </div>
                        <div class="csg-liq-box" id="liqBoxBalance">
                            <small id="liqLblBalance">Diferencia a Cobrar</small>
                            <strong id="liqTxtBalanceDiferencia" style="color: var(--text-dark);">RD$ 0.00</strong>
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 14px;">
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label">Comprobante Fiscal (DGII) <span style="color:red;">*</span></label>
                            <select id="liqTipoNcf" class="form-control" required>
                                <option value="B02">B02 • Consumo Final</option>
                                <option value="B01">B01 • Crédito Fiscal</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin: 0;">
                            <label class="form-label">Almacén de Origen (Descarga / Liberación)</label>
                            <select id="liqAlmacen" class="form-control">
                                <?php foreach ($almacenesList as $alm): ?>
                                        <option value="<?= (int) $alm['id'] ?>"><?= htmlspecialchars($alm['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div id="liqSeccionSplitDiferencia" style="display: none; background: #faf7f2; border: 1px solid var(--border-light); border-radius: 8px; padding: 12px 16px; margin-bottom: 14px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 8px;">
                            <h4 style="font-size: 0.86rem; font-weight: 700; color: var(--text-dark); margin: 0;">
                                💳 Split de Cobro para Diferencia Restante (<span id="liqTxtMontoDiferenciaSpan">RD$ 0.00</span>)
                            </h4>
                            <button type="button" class="btn btn-sm btn-secondary" onclick="agregarFilaSplitLiq()">+ Agregar Instrumento</button>
                        </div>
                        <div id="liqContenedorSplit"></div>
                        <div style="background: #fff; border: 1px solid #eae3d5; border-radius: 6px; padding: 8px 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-top: 8px;">
                            <div>
                                <span style="font-size: 0.80rem; color: var(--text-muted);">Total Neto en Instrumentos:</span>
                                <strong id="liqLblTotalSplit" style="font-family: var(--font-mono); margin-left: 6px;">RD$ 0.00</strong>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <button type="button" class="btn btn-sm btn-secondary" onclick="autoCuadrarSplitLiq()" style="font-size: 0.74rem; padding: 3px 8px;">⚖️ Ajustar</button>
                                <span id="liqLblEstadoCuadre" style="font-size: 0.82rem; font-weight: 700;"></span>
                            </div>
                        </div>
                    </div>

                    <div id="liqSeccionReembolso" style="display: none; background: #eef8f2; border: 1px solid #c2e5d1; border-radius: 8px; padding: 12px 16px; margin-bottom: 14px;">
                        <h4 style="font-size: 0.86rem; font-weight: 700; color: #2e7d52; margin-bottom: 6px;">
                            💵 Reembolso de Excedente de Fianza: <strong id="liqTxtReembolsoMonto" style="font-family: var(--font-mono);">RD$ 0.00</strong>
                        </h4>
                        <div style="display: grid; grid-template-columns: 1fr 1.2fr 1fr; gap: 8px; align-items: end;">
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label" style="font-size: 0.74rem;">Vía de Reembolso *</label>
                                <select id="liqReembolsoMetodo" class="form-control" onchange="alCambiarReembolsoMetodo()" style="height: 34px; font-size: 0.82rem;">
                                    <option value="EFECTIVO">Efectivo (Egreso Caja POS)</option>
                                    <option value="TRANSFERENCIA">Transferencia Bancaria (DOP)</option>
                                </select>
                            </div>
                            <div class="form-group" id="liqReemCuentaWrap" style="margin: 0; display: none;">
                                <label class="form-label" style="font-size: 0.74rem;">Cuenta Bancaria Salida (DOP) *</label>
                                <select id="liqReembolsoCuenta" class="form-control" style="height: 34px; font-size: 0.82rem;">
                                    <?php foreach ($cuentasBancariasDop as $b): ?>
                                            <option value="<?= (int) $b['id'] ?>"><?= htmlspecialchars($b['nombre_banco'] . ' (' . $b['numero_cuenta'] . ')') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" id="liqReemRefWrap" style="margin: 0; display: none;">
                                <label class="form-label" style="font-size: 0.74rem;">No. Referencia Transferencia *</label>
                                <input type="text" id="liqReembolsoRef" class="form-control" placeholder="TRF-REEM-001" style="height: 34px; font-size: 0.82rem; font-family: var(--font-mono);" />
                            </div>
                        </div>
                    </div>

                    <div style="background: #fff8eb; border: 1px solid #f0d8a8; border-radius: 8px; padding: 12px 16px;">
                        <h4 style="font-size: 0.84rem; font-weight: 700; color: #7a5216; margin-bottom: 8px;">🛡️ Autorización de Supervisor para Liquidación y Emisión Fiscal</h4>
                        <div style="display: grid; grid-template-columns: 1.2fr 1fr; gap: 12px;">
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label">Supervisor <span style="color:red;">*</span></label>
                                <select id="liqSupervisor" class="form-control" required>
                                    <option value="">-- Seleccionar Supervisor --</option>
                                    <?php foreach ($supervisoresList as $sup): ?>
                                            <option value="<?= htmlspecialchars($sup['usuario_id']) ?>"><?= htmlspecialchars($sup['nombre_completo']) ?> (<?= htmlspecialchars($sup['username']) ?>)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group" style="margin: 0;">
                                <label class="form-label">PIN Numérico <span style="color:red;">*</span></label>
                                <input type="password" id="liqPin" class="form-control" maxlength="6" placeholder="PIN de 4 a 6 dígitos" required autocomplete="off" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6);" />
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalLiquidacionFinanciera')">Cancelar</button>
                    <button type="submit" class="btn btn-primary" id="btnProcesarLiquidacion" style="background: #2e7d52 !important; border-color: #2e7d52 !important;">
                        🧾 Emitir Factura Fiscal y Cerrar Consignación
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL 4: EXPEDIENTE / DETALLE -->
    <div class="modal-overlay" id="modalDetalleConsignacion">
        <div class="modal-dialog modal-xl">
            <div class="modal-header">
                <h3><span>🔍</span> Expediente de Consignación</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalDetalleConsignacion')">&times;</button>
            </div>
            <div class="modal-body" id="bodyDetalleConsignacion"></div>
            <div class="modal-footer" style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <a id="btnVerPdfDetalleCsg" href="#" target="_blank" class="btn btn-outline" title="Abrir comprobante en formato Carta (PDF)">📄 Ver PDF</a>
                    <button type="button" id="btnImprimirDetalleCsg" class="btn btn-outline" onclick="imprimirPdfConsignacion()" title="Imprimir comprobante en formato Carta">🖨️ Imprimir</button>
                    <a id="btnVerTicketDetalleCsg" href="#" target="_blank" class="btn btn-outline" style="display: none;" title="Imprimir ticket térmico 80mm de la factura">🧾 Ticket</a>
                    <button type="button" id="btnAbrirCorreoDetalleCsg" class="btn btn-gold" onclick="abrirModalCorreoConsignacion()" title="Enviar comprobante PDF por correo (opcional)">📧 Correo</button>
                </div>
                <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalDetalleConsignacion')">Cerrar</button>
            </div>
        </div>
    </div>

    <!-- MODAL 5: ENVIAR CORREO OPCIONAL DE CONSIGNACIÓN (CON NOTA ADICIONAL) -->
    <div class="modal-overlay" id="modalCorreoConsignacion" style="z-index: 2250;">
        <div class="modal-dialog" style="max-width: 560px; width: 95vw;">
            <div class="modal-header">
                <h3><span>📧</span> Enviar Consignación por Correo</h3>
                <button type="button" class="modal-close-btn" onclick="cerrarModal('modalCorreoConsignacion')">&times;</button>
            </div>
            <form id="formCorreoConsignacion" onsubmit="enviarCorreoConsignacion(event)">
                <input type="hidden" id="correoCsgId" value="" />
                <div class="modal-body">
                    <div id="correoCsgResumen" style="background: #faf6ef; border: 1px solid #e5d5bc; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; font-size: 0.84rem; color: #3b2a1c;"></div>

                    <div class="form-group" style="margin-bottom: 10px;">
                        <label class="form-label" style="font-weight: 700;">Correo Destinatario <span style="color:red;">*</span></label>
                        <input type="email" id="correoCsgDestinatario" class="form-control" required placeholder="cliente@correo.com" />
                    </div>

                    <div class="form-group" style="margin-bottom: 10px;">
                        <label class="form-label" style="font-weight: 700;">Asunto</label>
                        <input type="text" id="correoCsgAsunto" class="form-control" maxlength="160" placeholder="Consignación CSG-... - House & Ice" />
                    </div>

                    <div class="form-group" style="margin-bottom: 8px;">
                        <label class="form-label" style="font-weight: 700;">Mensaje Adicional (Opcional)</label>
                        <textarea id="correoCsgNota" class="form-control" rows="4" maxlength="1000" placeholder="Escribe aquí alguna indicación adicional para el cliente (ej. horario de entrega, instrucciones de recepción o firma)..." style="resize: vertical; font-size: 0.85rem;"></textarea>
                    </div>

                    <div style="font-size: 0.77rem; color: #7a6b5d; background: #fdfaf5; border: 1px dashed #dcc7a8; border-radius: 6px; padding: 7px 10px;">
                        📎 Se adjuntará automáticamente el <strong>PDF en formato Carta</strong> con los artículos, fianza y líneas de firma.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" onclick="cerrarModal('modalCorreoConsignacion')">Cancelar</button>
                    <button type="submit" class="btn btn-gold" id="btnEnviarCorreoCsg">📧 Enviar Correo</button>
                </div>
            </form>
        </div>
    </div>

    <div id="toast" class="toast"></div>

    <script>
        const CLIENTES_LISTA     = <?= json_encode($clientesList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        const CATALOGO_METODOS   = <?= json_encode($metodosPagoList, JSON_UNESCAPED_UNICODE) ?>;
        const CATALOGO_BANCOS    = <?= json_encode($cuentasBancariasDop, JSON_UNESCAPED_UNICODE) ?>;
        const ZONAS_ENVIO_LISTA  = <?= json_encode($zonasEnvioList, JSON_UNESCAPED_UNICODE) ?>;
        const SESION_CAJA_ACTIVA = <?= json_encode($sesionCajaActiva, JSON_UNESCAPED_UNICODE) ?>;
    </script>
    <script src="consignaciones.js?v=<?= time() ?>"></script>
</body>

</html>
