<?php
/**
 * ============================================================================
 * PROCESO DE DELIVERY: MONITOR DE DESPACHO EN VIVO, RETORNO/MERMA, HORARIOS Y ZONAS
 * Carpeta: Ventas y Facturacion/Delivery/
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';

$usuarioActualId = requerirSesionActiva(false, '../../Login y Menu/login.php');

if (function_exists('usuarioPuedeAccederDelivery') && !usuarioPuedeAccederDelivery()) {
  header("Location: ../../Login y Menu/menu.php?error=" . urlencode("Acceso restringido: no posees permisos para Despacho Delivery."));
  exit;
}

$puedeGestionarConfig = (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador())
  || !empty($_SESSION['usuario']['es_supervisor']);

$puedeVerTodosPedidos = $puedeGestionarConfig
  || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('CREAR_FACTURA'));

$puedeDevoluciones = (function_exists('usuarioPuedeAccederDevoluciones') && usuarioPuedeAccederDevoluciones())
  || $puedeGestionarConfig;

$repartidores = [];
$zonasDelivery = [];
$horarios = [];
$zonasAsignadas = [];
$pedidos = [];
$supervisoresAutorizados = [];
$miEmpleadoId = null;

if ($pdo) {
  try {
    $supervisoresAutorizados = obtenerSupervisoresAutorizados($pdo);
  } catch (Throwable $e) {
  }

  try {
    if (!$puedeVerTodosPedidos) {
      $stEmpMe = $pdo->prepare("
                SELECT e.empleado_id
                FROM seguridad.usuarios u
                JOIN identidad.empleados e ON e.persona_id = u.persona_id
                WHERE u.usuario_id = ?
                LIMIT 1
            ");
      $stEmpMe->execute([$usuarioActualId]);
      $miEmpleadoId = $stEmpMe->fetchColumn() ?: null;
    }

    // 1. Pedidos de Delivery en Vivo (Fases 3 y 4 + Acta de Entrega, Retornos e Incidencias)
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

    $wherePed = (!$puedeVerTodosPedidos && $miEmpleadoId) ? "WHERE pd.repartidor_id = ?" : "";
    $paramsPed = (!$puedeVerTodosPedidos && $miEmpleadoId) ? [$miEmpleadoId] : [];

    $stmtPed = $pdo->prepare("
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
            {$wherePed}
            ORDER BY CASE pd.estado_delivery
                         WHEN 'PENDIENTE' THEN 0
                         WHEN 'EN_CAMINO' THEN 1
                         WHEN 'ENTREGADO' THEN 2
                         ELSE 3
                     END ASC,
                     pd.id DESC
            LIMIT 150
        ");
    $stmtPed->execute($paramsPed);
    $pedidos = $stmtPed->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
  }

  if ($puedeGestionarConfig) {
    try {
      $repartidores = $pdo->query("
                SELECT r.empleado_id, r.numero_licencia,
                       COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
                       COALESCE(v.placa, '') AS placa_vehiculo,
                       r.estado_logistico, r.capacidad_pedidos, e.codigo_empleado, e.cargo,
                       e.estado_laboral, p.nombre_razon_social, p.documento_identidad, p.telefono_principal
                FROM identidad.repartidores r
                LEFT JOIN ventas.vehiculos v ON v.id = r.vehiculo_id
                JOIN identidad.empleados e   ON e.empleado_id = r.empleado_id
                JOIN identidad.personas p    ON p.persona_id = e.persona_id
                ORDER BY p.nombre_razon_social ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
      $zonasDelivery = $pdo->query("
                SELECT id, nombre, tarifa_envio, tiempo_promedio_min, activa
                FROM ventas.zonas_delivery
                ORDER BY activa DESC, nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
      $horarios = $pdo->query("
                SELECT h.repartidor_id, h.dia_semana,
                       TO_CHAR(h.hora_inicio, 'HH24:MI') AS hora_inicio,
                       TO_CHAR(h.hora_fin, 'HH24:MI')    AS hora_fin,
                       COALESCE(v.tipo_vehiculo, '') AS tipo_vehiculo,
                       COALESCE(v.placa, '') AS placa_vehiculo,
                       r.estado_logistico,
                       e.codigo_empleado, p.nombre_razon_social
                FROM ventas.repartidor_horarios h
                JOIN identidad.repartidores r ON r.empleado_id = h.repartidor_id
                LEFT JOIN ventas.vehiculos v  ON v.id = r.vehiculo_id
                JOIN identidad.empleados e    ON e.empleado_id = r.empleado_id
                JOIN identidad.personas p     ON p.persona_id = e.persona_id
                ORDER BY h.dia_semana ASC, h.hora_inicio ASC, p.nombre_razon_social ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
      $zonasAsignadas = $pdo->query("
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
    } catch (Throwable $e) {
    }
  }
}

$kpiPendientes = 0;
$kpiEnCamino = 0;
$kpiEntregados = 0;
$kpiRetrasos = 0;
$kpiIncidencias = 0;

foreach ($pedidos as $p) {
  $est = strtoupper((string) $p['estado_delivery']);
  $resEnt = strtoupper((string) ($p['resultado_entrega'] ?? ''));
  $estCob = strtoupper((string) ($p['estado_cobro'] ?? ''));

  if ($est === 'PENDIENTE') {
    $kpiPendientes++;
  } elseif ($est === 'EN_CAMINO') {
    $kpiEnCamino++;
  } elseif ($est === 'ENTREGADO') {
    $kpiEntregados++;
    if ($p['minutos_viaje'] !== null && floatval($p['minutos_viaje']) > floatval($p['tiempo_promedio_min'] ?? 30)) {
      $kpiRetrasos++;
    }
    if ($resEnt === 'CON_INCIDENCIA' || in_array($estCob, ['COBRADO_PARCIAL', 'NO_COBRADO'], true)) {
      $kpiIncidencias++;
    }
  } elseif ($est === 'CANCELADO' && $resEnt === 'CON_INCIDENCIA') {
    $kpiIncidencias++;
  }
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Despacho Delivery • Pedidos, Horarios y Zonas | House &amp; Ice</title>
  <link rel="stylesheet" href="../styles.css?v=18" />
  <style>
    .deliv-chip-btn {
      padding: 3px 9px;
      border-radius: 99px;
      border: 1px solid #dcc7a8;
      background: #faf6ef;
      color: #5a3818;
      font-size: 0.74rem;
      font-weight: 600;
      cursor: pointer;
    }

    .deliv-chip-btn:hover {
      background: #f2e4cc;
      border-color: #a66e2e;
    }

    .deliv-badge-inc {
      display: inline-block;
      margin-top: 3px;
      padding: 2px 7px;
      border-radius: 99px;
      font-size: 0.7rem;
      font-weight: 800;
      background: #fff3e0;
      color: #b25e09;
      border: 1px solid #ffcc80;
    }

    .deliv-badge-cobro-ok {
      display: inline-block;
      margin-top: 3px;
      padding: 2px 7px;
      border-radius: 99px;
      font-size: 0.7rem;
      font-weight: 700;
      background: #edf7ed;
      color: #1b5e20;
      border: 1px solid #c8e6c9;
    }

    .deliv-badge-cobro-warn {
      display: inline-block;
      margin-top: 3px;
      padding: 2px 7px;
      border-radius: 99px;
      font-size: 0.7rem;
      font-weight: 800;
      background: #ffebee;
      color: #c62828;
      border: 1px solid #ef9a9a;
    }

    .ret-pin-box {
      background: #fff8e1;
      border: 1.5px dashed #e6c280;
      border-radius: 8px;
      padding: 12px;
    }
  </style>
</head>

<body>

  <!-- BARRA SUPERIOR -->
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
        <div class="user-avatar"><?= htmlspecialchars($sesionAvatarInitials) ?></div>
        <div class="user-info-col">
          <div class="user-name"><?= htmlspecialchars($sesionNombreCompleto) ?></div>
          <div class="user-sub-line">
            <span class="user-role-text"><?= htmlspecialchars($sesionRol) ?></span>
            <span class="user-bullet">•</span>
            <?php if (function_exists('renderizarPillCajaTopbar')): ?>
              <?= renderizarPillCajaTopbar() ?>
            <?php else: ?>
              <span class="user-caja-pill open"><span class="pill-dot green"></span> Caja
                0<?= htmlspecialchars((string) $sesionCajaId) ?></span>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="app-container">
    <?php include __DIR__ . '/../../sidebar.php'; ?>

    <main class="main-content">
      <div class="page-header">
        <div>
          <h1 class="page-title">Despacho Delivery • Pedidos, Horarios y Zonas</h1>
          <p class="page-subtitle" id="pageSubtitle">
            Monitor de salidas y entregas en vivo con acta de cobro, retornos por accidente/incidencia, auditoría de
            tiempos y cobertura por zona
          </p>
        </div>
        <div style="display: flex; gap: 10px;">
          <button type="button" class="btn btn-gold" id="btnNuevo" onclick="abrirModalNuevo()" style="display: none;">
            + Asignar Horario de Trabajo
          </button>
        </div>
      </div>

      <!-- RESUMEN KPI DEL MONITOR DE PEDIDOS -->
      <div id="kpiGridDelivery"
        style="display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 12px; margin-bottom: 18px;">
        <div style="background: #fff; border: 1px solid #ffe0b2; border-radius: 10px; padding: 14px 16px;">
          <div style="font-size: 0.74rem; color: #e65100; font-weight: 700;">PENDIENTES EN PUERTA</div>
          <div id="kpiValPendientes" style="font-size: 1.5rem; font-weight: 800; color: #e65100; margin-top: 4px;">
            <?= $kpiPendientes ?>
          </div>
        </div>
        <div style="background: #fff; border: 1px solid #bbdefb; border-radius: 10px; padding: 14px 16px;">
          <div style="font-size: 0.74rem; color: #1565c0; font-weight: 700;">EN CAMINO (EN RUTA)</div>
          <div id="kpiValEnCamino" style="font-size: 1.5rem; font-weight: 800; color: #1565c0; margin-top: 4px;">
            <?= $kpiEnCamino ?>
          </div>
        </div>
        <div style="background: #fff; border: 1px solid #c8e6c9; border-radius: 10px; padding: 14px 16px;">
          <div style="font-size: 0.74rem; color: #2e7d32; font-weight: 700;">ENTREGADOS</div>
          <div id="kpiValEntregados" style="font-size: 1.5rem; font-weight: 800; color: #2e7d32; margin-top: 4px;">
            <?= $kpiEntregados ?>
          </div>
        </div>
        <div style="background: #fff; border: 1px solid #ffcdd2; border-radius: 10px; padding: 14px 16px;">
          <div style="font-size: 0.74rem; color: #c62828; font-weight: 700;">ENTREGAS CON RETRASO</div>
          <div id="kpiValRetrasos" style="font-size: 1.5rem; font-weight: 800; color: #c62828; margin-top: 4px;">
            <?= $kpiRetrasos ?>
          </div>
        </div>
        <div style="background: #fff; border: 1px solid #ffcc80; border-radius: 10px; padding: 14px 16px;">
          <div style="font-size: 0.74rem; color: #b25e09; font-weight: 700;">CON INCIDENCIA / NOVEDAD</div>
          <div id="kpiValIncidencias" style="font-size: 1.5rem; font-weight: 800; color: #b25e09; margin-top: 4px;">
            <?= $kpiIncidencias ?>
          </div>
        </div>
      </div>

      <!-- PESTAÑAS (3 TABS: PEDIDOS EN VIVO + HORARIOS + ZONAS) -->
      <div class="tab-nav">
        <button type="button" class="tab-btn active" id="tabPedidos" onclick="cambiarPestana('pedidos')">
          <span>🛵 Pedidos y Despacho en Vivo</span>
          <span class="tab-badge" id="badgeTabPedidos"><?= count($pedidos) ?></span>
        </button>
        <?php if ($puedeGestionarConfig): ?>
          <button type="button" class="tab-btn" id="tabHorarios" onclick="cambiarPestana('horarios')">
            <span>🕒 Asignar Horario de Trabajo</span>
            <span class="tab-badge" id="badgeTabHorarios"><?= count($horarios) ?></span>
          </button>
          <button type="button" class="tab-btn" id="tabZonas" onclick="cambiarPestana('zonas')">
            <span>📍 Asignar Zona de Delivery</span>
            <span class="tab-badge" id="badgeTabZonas"><?= count($zonasAsignadas) ?></span>
          </button>
        <?php endif; ?>
      </div>

      <!-- TARJETA PRINCIPAL DE TABLA DINÁMICA -->
      <div class="table-card">
        <div class="table-card-top" style="flex-wrap: wrap; gap: 10px;">
          <div class="table-card-info">
            <h2 class="table-card-title" id="cardTitle">Monitor de Pedidos a Domicilio</h2>
            <span class="badge-count" id="badgeCount"><?= count($pedidos) ?> pedidos</span>
          </div>

          <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <select id="filtroEstadoPedido" class="form-control" style="width: 215px; height: 38px;"
              onchange="filtrarDatos()">
              <option value="">Todos los estados</option>
              <option value="PENDIENTE">PENDIENTE</option>
              <option value="EN_CAMINO">EN CAMINO</option>
              <option value="ENTREGADO">ENTREGADO</option>
              <option value="CON_INCIDENCIA">⚠️ CON INCIDENCIA / NOVEDAD</option>
              <option value="CANCELADO">CANCELADO / RETORNO</option>
            </select>

            <div class="search-box">
              <span class="search-icon">🔍</span>
              <input type="text" id="inputBuscar"
                placeholder="Buscar por factura, cliente, zona, dirección o motorista..." oninput="filtrarDatos()" />
            </div>
          </div>
        </div>

        <div class="table-wrapper">
          <table class="data-table">
            <thead id="tablaHead"></thead>
            <tbody id="tablaBody"></tbody>
          </table>
        </div>

        <div class="table-card-footer">
          <span id="footerCount">Cargando registros...</span>
          <span id="footerSchema" style="color: var(--text-muted); font-size: 0.82rem;">
            House &amp; Ice • Monitor de Despacho y Eficiencia Delivery
          </span>
        </div>
      </div>
    </main>
  </div>

  <!-- ========================================================================= -->
  <!-- MODAL 0: DETALLE DEL PEDIDO DELIVERY (PRODUCTOS, RUTA Y ACTA DE ENTREGA)  -->
  <!-- ========================================================================= -->
  <div class="modal-overlay" id="modalDetallePedido"
    onclick="if(event.target.id==='modalDetallePedido') cerrarModalDetallePedido()">
    <div class="modal-box modal-lg" style="max-width: 980px; width: 94vw;">
      <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center;">
        <div>
          <h2 class="modal-title" id="detPedTitulo" style="margin: 0;">Detalle del Pedido Delivery</h2>
          <p class="modal-subtitle" id="detPedSub"
            style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">Hoja de ruta, artículos y reporte de
            cierre
          </p>
        </div>
        <button type="button" class="btn-sm btn-secondary" onclick="cerrarModalDetallePedido()">✕</button>
      </div>
      <div class="modal-body" id="detPedBody" style="max-height: 74vh; overflow-y: auto;">
        <p style="color: #888;">Consultando información del pedido...</p>
      </div>
      <div class="modal-footer" id="detPedFooter">
        <button type="button" class="btn btn-secondary" onclick="cerrarModalDetallePedido()">Cerrar</button>
      </div>
    </div>
  </div>

  <!-- ========================================================================= -->
  <!-- MODAL 0B: ACTA DETALLADA DE CIERRE DE ENTREGA (COBRO E INCIDENCIAS)       -->
  <!-- ========================================================================= -->
  <div class="modal-overlay" id="modalConfirmarEntrega"
    onclick="if(event.target.id==='modalConfirmarEntrega') cerrarModalConfirmarEntrega()">
    <div class="modal-box" style="max-width: 620px; width: 94vw;">
      <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center;">
        <div>
          <h2 class="modal-title" id="entTituloModal" style="margin: 0;">✅ Registrar Cierre de Entrega</h2>
          <p class="modal-subtitle" id="entSubtituloModal"
            style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">
            Detalla el dinero recibido, quién recibió el pedido y si hubo algún inconveniente
          </p>
        </div>
        <button type="button" class="btn-sm btn-secondary" onclick="cerrarModalConfirmarEntrega()">✕</button>
      </div>

      <form id="formConfirmarEntrega" onsubmit="enviarConfirmacionEntrega(event)">
        <input type="hidden" id="entPedidoId" value="" />
        <div class="modal-body"
          style="display: flex; flex-direction: column; gap: 12px; max-height: 72vh; overflow-y: auto;">
          <!-- Resumen de la factura / cliente -->
          <div id="entResumenPedidoBox"
            style="background: #faf7f2; border: 1px solid #e7dcc8; border-radius: 8px; padding: 10px 12px; font-size: 0.84rem; color: #3d2c1e;">
          </div>

          <!-- Quién recibió el pedido -->
          <div class="form-group" style="margin: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
              <label class="form-label" for="entRecibidoPor" style="margin: 0;">RECIBIDO POR (NOMBRE / RELACIÓN)
                *</label>
              <button type="button" class="deliv-chip-btn" onclick="usarNombreClienteReceptor()">Usar nombre del
                cliente</button>
            </div>
            <input type="text" id="entRecibidoPor" class="form-control" required minlength="2" maxlength="120"
              placeholder="Ej. El mismo cliente, recepción del residencial, familiar..." />
          </div>

          <!-- Verificación de dinero / cobro -->
          <div style="background: #fff; border: 1px solid #e7dcc8; border-radius: 8px; padding: 12px;">
            <div style="font-size: 0.78rem; font-weight: 800; color: #5a3818; margin-bottom: 8px;">💵 VERIFICACIÓN DE
              COBRO / DINERO</div>
            <div class="form-row" style="display: grid; grid-template-columns: 1.35fr 1fr; gap: 10px;">
              <div class="form-group" style="margin: 0;">
                <label class="form-label" for="entEstadoCobro">ESTADO DEL PAGO EN ENTREGA *</label>
                <select id="entEstadoCobro" class="form-control" onchange="alCambiarEstadoCobroEntrega()">
                  <option value="COBRADO_COMPLETO">✅ Cobrado Completo</option>
                  <option value="COBRADO_PARCIAL">⚠️ Cobrado Parcial (Faltante)</option>
                  <option value="PAGADO_EN_CAJA">🏦 Ya Pagado en Caja / Transferencia</option>
                  <option value="CREDITO_CXC">📋 Factura a Crédito (CxC)</option>
                  <option value="NO_COBRADO">❌ No Cobrado (Inconveniente)</option>
                </select>
              </div>
              <div class="form-group" id="grupoEntMontoCobrado" style="margin: 0;">
                <label class="form-label" for="entMontoCobrado">MONTO RECIBIDO (RD$) *</label>
                <input type="number" step="0.01" min="0" id="entMontoCobrado" class="form-control"
                  style="font-family: monospace; font-weight: 800;" oninput="actualizarDiferenciaCobroEntrega()" />
              </div>
            </div>
            <div id="entDiferenciaCobroInfo"
              style="display: none; margin-top: 8px; padding: 7px 10px; border-radius: 6px; font-size: 0.8rem; font-weight: 700;">
            </div>
          </div>

          <!-- Resultado de la entrega e incidencias -->
          <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px;">
            <div class="form-group" style="margin: 0;">
              <label class="form-label" for="entResultadoEntrega">RESULTADO DE LA ENTREGA *</label>
              <select id="entResultadoEntrega" class="form-control" onchange="alCambiarResultadoEntrega()">
                <option value="CONFORME">✅ Entrega Conforme (Sin novedades)</option>
                <option value="CON_INCIDENCIA">⚠️ Con Incidencia / Entrega Parcial</option>
              </select>
            </div>
            <div class="form-group" id="grupoEntTipoIncidencia" style="margin: 0; display: none;">
              <label class="form-label" for="entTipoIncidencia">TIPO DE INCONVENIENTE *</label>
              <select id="entTipoIncidencia" class="form-control">
                <option value="PRODUCTO_DANADO">🍾 Producto dañado / incompleto (Devolución parcial)</option>
                <option value="ACCIDENTE_RUTA">💥 Accidente en ruta (Entrega parcial)</option>
                <option value="DISGUSTO_CLIENTE">😠 Disgusto / queja del cliente</option>
                <option value="RETRASO_ENTREGA">⏱️ Retraso en la entrega</option>
                <option value="DIFERENCIA_PAGO">💵 Diferencia o problema de pago</option>
                <option value="DIRECCION_INCORRECTA">📍 Dirección incorrecta / difícil acceso</option>
                <option value="OTRO">📝 Otro inconveniente</option>
              </select>
            </div>
          </div>

          <!-- Observaciones detalladas -->
          <div class="form-group" style="margin: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
              <label class="form-label" for="entObservaciones" style="margin: 0;">OBSERVACIONES / DETALLE DE LA
                ENTREGA</label>
              <span id="entObsRequeridoBadge"
                style="font-size: 0.72rem; font-weight: 700; color: #7a6b5d;">Opcional</span>
            </div>
            <textarea id="entObservaciones" class="form-control" rows="3" maxlength="500"
              placeholder="Ej. Pedido entregado en mano sin novedad, o detalle de las botellas devueltas/dañadas..."></textarea>
            <div style="display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px;">
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObservacionRapidaEntrega('Entregado completo y cliente conforme.')">Cliente
                conforme</button>
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObservacionRapidaEntrega('Entrega parcial: regresaron unidades para procesar Nota de Crédito B04.')">Entrega
                parcial (B04)</button>
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObservacionRapidaEntrega('Cliente expresó disgusto por el tiempo de espera.')">Disgusto
                por demora</button>
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObservacionRapidaEntrega('Se entregó con diferencia en el pago; requiere seguimiento en caja.')">Diferencia
                en pago</button>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalConfirmarEntrega()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnConfirmarEntregaFinal"
            style="background: #2e7d32; border-color: #2e7d32; color: #fff;">
            ✅ Guardar Acta y Cerrar Entrega
          </button>
        </div>
      </form>
    </div>
  </div>

  <!-- ========================================================================= -->
  <!-- MODAL 0C: RETORNO FALLIDO / CANCELAR EN RUTA (SANAS VS. ROTAS + PIN)      -->
  <!-- ========================================================================= -->
  <div class="modal-overlay" id="modalRetornoPedido"
    onclick="if(event.target.id==='modalRetornoPedido') cerrarModalRetornoPedido()">
    <div class="modal-box modal-lg" style="max-width: 760px; width: 94vw;">
      <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center;">
        <div>
          <h2 class="modal-title" id="retTituloModal" style="margin: 0; color: #b71c1c;">↩️ Retorno Fallido / Cancelar
            en Ruta</h2>
          <p class="modal-subtitle" id="retSubtituloModal"
            style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">
            Anula la entrega no completada, reingresa las botellas sanas a su lote original y registra merma por las
            rotas
          </p>
        </div>
        <button type="button" class="btn-sm btn-secondary" onclick="cerrarModalRetornoPedido()">✕</button>
      </div>

      <form id="formRetornoPedido" onsubmit="enviarRetornoPedido(event)">
        <input type="hidden" id="retPedidoId" value="" />
        <div class="modal-body"
          style="display: flex; flex-direction: column; gap: 12px; max-height: 74vh; overflow-y: auto;">

          <div id="retResumenPedidoBox"
            style="background: #faf7f2; border: 1px solid #e7dcc8; border-radius: 8px; padding: 10px 12px; font-size: 0.84rem; color: #3d2c1e;">
          </div>

          <div
            style="background: #ffebee; border: 1px solid #ef9a9a; border-radius: 8px; padding: 9px 12px; font-size: 0.8rem; color: #7f1d1d; line-height: 1.4;">
            ⚠️ <strong>Cancelación total del envío:</strong> Usa esta opción cuando el pedido <strong>no se entregó al
              cliente</strong> (accidente en ruta, rechazo total o cliente ausente).
            Se anulará la factura, las unidades <strong>sanas</strong> regresarán a su almacén y lote original
            (<code>AJUSTE_ENTRADA</code>), y las <strong>rotas/dañadas</strong> se descargarán automáticamente como
            <code>MERMA_ROTURA</code>.
            <em>Si el cliente sí recibió una parte del pedido, ciérralo con <strong>✅ Registrar Entrega</strong> y luego
              emite una <strong>Nota de Crédito B04</strong>.</em>
          </div>

          <div class="form-group" style="margin: 0;">
            <label class="form-label" for="retTipoIncidencia">CAUSA DEL RETORNO / INCIDENTE *</label>
            <select id="retTipoIncidencia" class="form-control" required>
              <option value="ACCIDENTE_RUTA">💥 Accidente en ruta / caída del motorista</option>
              <option value="PRODUCTO_DANADO">🍾 Mercancía rota o dañada en traslado</option>
              <option value="RECHAZO_CLIENTE">🚫 Cliente rechazó el pedido al llegar</option>
              <option value="CLIENTE_AUSENTE">🚪 Cliente ausente / no respondió llamadas</option>
              <option value="DIRECCION_INCORRECTA">📍 Dirección incorrecta o inaccesible</option>
              <option value="OTRO">📝 Otro motivo de retorno</option>
            </select>
          </div>

          <!-- Tabla de inspección física: Sanas vs Rotas -->
          <div style="background: #fff; border: 1px solid #e7dcc8; border-radius: 8px; padding: 10px 12px;">
            <div
              style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
              <div style="font-size: 0.78rem; font-weight: 800; color: #5a3818;">📦 INSPECCIÓN FÍSICA DE MERCANCÍA QUE
                REGRESA</div>
              <div style="display: flex; gap: 6px;">
                <button type="button" class="deliv-chip-btn" onclick="marcarTodasRetorno(false)">✅ Todas sanas</button>
                <button type="button" class="deliv-chip-btn"
                  style="color: #b71c1c; border-color: #ef9a9a; background: #fff5f5;"
                  onclick="marcarTodasRetorno(true)">💥 Todas rotas (Merma total)</button>
              </div>
            </div>

            <div class="table-wrapper"
              style="max-height: 220px; overflow-y: auto; border: 1px solid #eee5d8; border-radius: 6px;">
              <table class="carrito-reglas-table" style="font-size: 0.82rem;">
                <thead>
                  <tr>
                    <th>SKU / Producto</th>
                    <th style="text-align: center; width: 95px;">Despachadas</th>
                    <th style="text-align: center; width: 135px;">Rotas / Merma</th>
                    <th style="text-align: center; width: 120px;">Sanas (Reingresan)</th>
                  </tr>
                </thead>
                <tbody id="retTablaProductosBody">
                  <tr>
                    <td colspan="4" style="text-align: center; padding: 16px; color: #888;">Cargando productos del
                      pedido...</td>
                  </tr>
                </tbody>
              </table>
            </div>

            <div id="retResumenUnidades"
              style="margin-top: 8px; font-size: 0.8rem; font-weight: 700; color: #5a3818; display: flex; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
              <span>Cargando resumen...</span>
            </div>
          </div>

          <!-- Observaciones obligatorias -->
          <div class="form-group" style="margin: 0;">
            <label class="form-label" for="retObservaciones">EXPLICACIÓN DETALLADA DE LO OCURRIDO (OBLIGATORIO, MÍN. 8
              CARACTERES) *</label>
            <textarea id="retObservaciones" class="form-control" rows="2" required minlength="8" maxlength="500"
              placeholder="Ej. Motorista sufrió deslizamiento en Av. Juan Pablo Duarte; se rompieron 2 botellas y regresaron 4 selladas al mostrador."></textarea>
            <div style="display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px;">
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObsRetorno('Accidente de tránsito en ruta; mercancía inspeccionada en puerta al regresar.')">Accidente
                en ruta</button>
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObsRetorno('Cliente rechazó el pedido al llegar; mercancía devuelta intacta al almacén.')">Rechazo
                del cliente</button>
              <button type="button" class="deliv-chip-btn"
                onclick="agregarObsRetorno('No se localizó al cliente en la dirección tras múltiples llamadas; pedido retornado completo.')">Cliente
                ausente</button>
            </div>
          </div>

          <!-- Autorización Supervisor + PIN -->
          <div class="ret-pin-box">
            <div style="font-weight: 800; color: #794a15; font-size: 0.8rem; margin-bottom: 8px;">
              🔐 AUTORIZACIÓN OBLIGATORIA DE SUPERVISOR (REINGRESO, MERMA Y ANULACIÓN)
            </div>
            <div class="form-row" style="display: grid; grid-template-columns: 1.3fr 1fr; gap: 10px;">
              <div class="form-group" style="margin: 0;">
                <label class="form-label" for="retSupervisorId">Supervisor que Autoriza *</label>
                <select id="retSupervisorId" class="form-control" required style="background: #fff;">
                  <option value="">-- Seleccionar Supervisor --</option>
                  <?php foreach ($supervisoresAutorizados as $sup): ?>
                    <option value="<?= htmlspecialchars($sup['usuario_id']) ?>">
                      <?= htmlspecialchars($sup['nombre_completo'] . ' (' . $sup['username'] . ')') ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="form-group" style="margin: 0;">
                <label class="form-label" for="retPinSupervisor">PIN de Supervisor *</label>
                <input type="password" id="retPinSupervisor" class="form-control" required inputmode="numeric"
                  maxlength="6" placeholder="••••••"
                  style="background: #fff; font-family: monospace; letter-spacing: 5px; font-weight: 800; text-align: center;"
                  oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6);" />
              </div>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalRetornoPedido()">Cancelar</button>
          <button type="submit" class="btn btn-danger" id="btnConfirmarRetornoFinal" style="font-weight: 700;">
            ↩️ Confirmar Retorno y Actualizar Inventario
          </button>
        </div>
      </form>
    </div>
  </div>

  <?php if ($puedeGestionarConfig): ?>
    <!-- ========================================================================= -->
    <!-- MODAL 1: ASIGNAR / EDITAR HORARIO DE TRABAJO                              -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalHorario">
      <div class="modal-box" style="max-width: 560px;">
        <div class="modal-header">
          <div>
            <h2 class="modal-title" id="modalHorarioTitle">Asignar Horario de Trabajo</h2>
            <p class="modal-subtitle" style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">Configura el
              día laboral y el turno asignado al repartidor</p>
          </div>
        </div>

        <form id="formHorario" onsubmit="guardarHorario(event)">
          <div class="modal-body">
            <input type="hidden" id="horOrigRepartidorId" value="" />
            <input type="hidden" id="horOrigDiaSemana" value="" />
            <input type="hidden" id="horOrigHoraInicio" value="" />

            <div class="form-group">
              <label class="form-label" for="horRepartidorId">REPARTIDOR *</label>
              <select id="horRepartidorId" class="form-control" required>
                <option value="">-- Seleccione el Repartidor --</option>
                <?php foreach ($repartidores as $rep): ?>
                  <option value="<?= htmlspecialchars($rep['empleado_id']) ?>">
                    <?= htmlspecialchars($rep['nombre_razon_social']) ?> (<?= htmlspecialchars($rep['codigo_empleado']) ?> •
                    <?= htmlspecialchars($rep['tipo_vehiculo']) ?>
                    <?= !empty($rep['placa_vehiculo']) ? ' [' . htmlspecialchars($rep['placa_vehiculo']) . ']' : '' ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group">
              <div class="days-header-row">
                <label class="form-label" style="margin-bottom: 0;">DÍAS DE LA SEMANA *</label>
                <div class="days-quick-actions">
                  <button type="button" class="btn-day-preset"
                    onclick="seleccionarDiasPreset([1,2,3,4,5])">Lun–Vie</button>
                  <button type="button" class="btn-day-preset"
                    onclick="seleccionarDiasPreset([1,2,3,4,5,6])">Lun–Sáb</button>
                  <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([6,7])">Fin Sem.</button>
                  <button type="button" class="btn-day-preset"
                    onclick="seleccionarDiasPreset([1,2,3,4,5,6,7])">Todos</button>
                  <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([])">Limpiar</button>
                </div>
              </div>

              <div class="days-check-grid" id="gridDiasSemana">
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="1"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Lunes</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="2"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Martes</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="3"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Miércoles</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="4"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Jueves</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="5"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Viernes</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="6"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Sábado</span></label>
                <label class="day-check-card"><input type="checkbox" class="chk-dia-horario" value="7"
                    onchange="actualizarEstiloDias()" /><span class="day-check-box">✓</span><span
                    class="day-check-name">Domingo</span></label>
              </div>
            </div>

            <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
              <div class="form-group">
                <label class="form-label" for="horHoraInicio">HORA DE INICIO *</label>
                <input type="time" id="horHoraInicio" class="form-control" required />
              </div>
              <div class="form-group">
                <label class="form-label" for="horHoraFin">HORA DE FIN *</label>
                <input type="time" id="horHoraFin" class="form-control" required />
              </div>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="cerrarModalHorario()">Cancelar</button>
            <button type="submit" class="btn btn-gold" id="btnGuardarHorario">Guardar Horario</button>
          </div>
        </form>
      </div>
    </div>

    <!-- ========================================================================= -->
    <!-- MODAL 2: ASIGNAR / EDITAR ZONAS DE DELIVERY (MATRIZ INTERACTIVA)          -->
    <!-- ========================================================================= -->
    <div class="modal-overlay" id="modalZonaAsignacion">
      <div class="modal-box" style="max-width: 660px;">
        <div class="modal-header">
          <div>
            <h2 class="modal-title" id="modalZonaTitle">Asignar Zonas de Delivery</h2>
            <p class="modal-subtitle" style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">Selecciona el repartidor y marca sus zonas cubiertas junto a su ruta principal (★)</p>
          </div>
        </div>

        <form id="formZonaAsignacion" onsubmit="guardarZonaAsignacion(event)">
          <div class="modal-body">
            <input type="hidden" id="zonOrigRepartidorId" value="" />
            <input type="hidden" id="zonOrigZonaId" value="" />

            <div class="form-group">
              <label class="form-label" for="zonRepartidorId">REPARTIDOR *</label>
              <select id="zonRepartidorId" class="form-control" required onchange="alCambiarRepartidorMatrizZonas()">
                <option value="">-- Seleccione el Repartidor --</option>
                <?php foreach ($repartidores as $rep): ?>
                  <option value="<?= htmlspecialchars($rep['empleado_id']) ?>">
                    <?= htmlspecialchars($rep['nombre_razon_social']) ?> (<?= htmlspecialchars($rep['codigo_empleado']) ?> •
                    <?= htmlspecialchars($rep['tipo_vehiculo']) ?> • Cap: <?= intval($rep['capacidad_pedidos']) ?> ped.)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="form-group" style="margin-bottom: 0;">
              <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 6px;">
                <label class="form-label" style="margin: 0; color: #7c4d15; font-weight: 700;">📍 Matriz de Zonas de Delivery y Ruta Principal *</label>
                <span id="resumenZonasDeliveryModal" style="font-size: 0.73rem; color: #7a6b5d; font-weight: 600;">Selecciona su zona principal (★) y zonas adicionales</span>
              </div>

              <div class="deliv-zonas-matrix" id="matrizZonasDeliveryForm">
                <?php if (empty($zonasDelivery)): ?>
                  <div style="grid-column: 1 / -1; padding: 14px; text-align: center; color: #8e8071; font-size: 0.82rem;">
                    No hay Zonas de Envío configuradas.
                  </div>
                <?php else: ?>
                  <?php foreach ($zonasDelivery as $z):
                    $esActivaZ = ($z['activa'] === true || $z['activa'] === 't' || $z['activa'] === 1 || $z['activa'] === '1');
                    if (!$esActivaZ) continue;
                    ?>
                    <div class="deliv-zona-card" data-zona-id="<?= intval($z['id']) ?>">
                      <label style="display: flex; align-items: center; gap: 7px; cursor: pointer; flex: 1; min-width: 0; margin: 0;">
                        <input type="checkbox" class="chk-deliv-zona" value="<?= intval($z['id']) ?>" onchange="alCambiarCheckMatrizDelivery(this)" />
                        <div style="min-width: 0;">
                          <div style="font-size: 0.82rem; font-weight: 700; color: #2b1f18; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="<?= htmlspecialchars($z['nombre']) ?>">
                            <?= htmlspecialchars($z['nombre']) ?>
                          </div>
                          <div style="font-size: 0.70rem; color: #7a6b5d;">
                            RD$ <?= number_format((float) $z['tarifa_envio'], 2) ?> • ~<?= intval($z['tiempo_promedio_min']) ?> min
                          </div>
                        </div>
                      </label>
                      <button type="button" class="deliv-btn-star-principal" data-zona-id="<?= intval($z['id']) ?>" onclick="marcarZonaPrincipalMatrizDelivery(<?= intval($z['id']) ?>)" title="Definir como Ruta Principal">
                        ★ Principal
                      </button>
                    </div>
                  <?php endforeach; ?>
                <?php endif; ?>
              </div>
            </div>
          </div>

          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" onclick="cerrarModalZona()">Cancelar</button>
            <button type="submit" class="btn btn-gold" id="btnGuardarZona">Guardar Zonas</button>
          </div>
        </form>
      </div>
    </div>
  <?php endif; ?>

  <div class="toast" id="toast">Operación exitosa</div>

  <div id="datosDelivery" data-puede-config="<?= $puedeGestionarConfig ? '1' : '0' ?>"
    data-puede-devoluciones="<?= $puedeDevoluciones ? '1' : '0' ?>"
    data-pedidos="<?= htmlspecialchars(json_encode($pedidos, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    data-horarios="<?= htmlspecialchars(json_encode($horarios, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    data-zonas-asignadas="<?= htmlspecialchars(json_encode($zonasAsignadas, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    style="display: none;"></div>

  <script src="delivery.js?v=<?= filemtime(__DIR__ . '/delivery.js') ?>"></script>
</body>

</html>