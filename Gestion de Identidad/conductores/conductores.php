<?php
/**
 * ============================================================================
 * Módulo de Conductores: Choferes (Consignaciones) & Repartidores (Delivery)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: identidad.choferes, identidad.repartidores, ventas.vehiculos,
 *         ventas.repartidor_zonas, ventas.zonas_delivery, ventas.repartidor_horarios
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

if (function_exists('requerirAccesoModulo') && function_exists('usuarioPuedeAccederPersonal')) {
  requerirAccesoModulo(usuarioPuedeAccederPersonal(), false, 'Acceso restringido al módulo de Conductores.');
}

$tabActiva = $_GET['tab'] ?? 'choferes';
if (!in_array($tabActiva, ['choferes', 'repartidores'], true)) {
  $tabActiva = 'choferes';
}

$choferes = [];
$empleadosChoferDisponibles = [];
$repartidores = [];
$empleadosRepartidorDisponibles = [];
$vehiculosDeliveryList = [];
$zonasEnvioList = [];
$zonasPorConductor = [];

if ($pdo) {
  try {
    // 1. Zonas de Envío activas (ventas.zonas_delivery)
    $zonasEnvioList = $pdo->query("
        SELECT id, nombre, tarifa_envio, tiempo_promedio_min, activa
        FROM ventas.zonas_delivery
        WHERE activa = TRUE
        ORDER BY nombre ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // Mapa de zonas asignadas en ventas.repartidor_zonas
    $rowsZonasAsig = $pdo->query("
        SELECT rz.repartidor_id, rz.zona_id, rz.es_ruta_principal, z.nombre AS zona_nombre
        FROM ventas.repartidor_zonas rz
        JOIN ventas.zonas_delivery z ON z.id = rz.zona_id
        ORDER BY rz.es_ruta_principal DESC, z.nombre ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rowsZonasAsig as $rz) {
      $empKey = (string) $rz['repartidor_id'];
      $zonasPorConductor[$empKey][] = [
        'zona_id' => (int) $rz['zona_id'],
        'zona_nombre' => $rz['zona_nombre'],
        'es_ruta_principal' => ($rz['es_ruta_principal'] === true || $rz['es_ruta_principal'] === 't' || $rz['es_ruta_principal'] == 1),
      ];
    }

    // 2. Listado de Choferes (identidad.choferes)
    $choferes = $pdo->query("
        SELECT ch.empleado_id, ch.numero_licencia, ch.categoria_licencia,
               ch.fecha_vencimiento_licencia, ch.telefono_movil,
               ch.estado_logistico,
               e.codigo_empleado, e.cargo, e.estado_laboral,
               p.persona_id, p.documento_identidad, p.nombre_razon_social, p.email
        FROM identidad.choferes ch
        JOIN identidad.empleados e ON e.empleado_id = ch.empleado_id
        JOIN identidad.personas p ON p.persona_id = e.persona_id
        ORDER BY p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($choferes as &$ch) {
      $ch['zonas'] = $zonasPorConductor[(string) $ch['empleado_id']] ?? [];
    }
    unset($ch);

    // 3. Empleados disponibles para Chofer (activos con cargo Chofer o Repartidor sin ficha en identidad.choferes)
    $empleadosChoferDisponibles = $pdo->query("
        SELECT e.empleado_id, e.codigo_empleado, e.cargo,
               p.nombre_razon_social, p.documento_identidad, p.telefono_principal
        FROM identidad.empleados e
        JOIN identidad.personas p ON p.persona_id = e.persona_id
        WHERE e.estado_laboral = 'ACTIVO'
          AND (
              LOWER(TRIM(e.cargo)) = 'chofer'
              OR e.cargo ILIKE '%Repartidor%'
              OR e.cargo ILIKE '%Delivery%'
          )
          AND NOT EXISTS (
              SELECT 1 FROM identidad.choferes ch WHERE ch.empleado_id = e.empleado_id
          )
        ORDER BY p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    foreach ($empleadosChoferDisponibles as &$ecd) {
      $ecd['zonas_previas'] = $zonasPorConductor[(string) $ecd['empleado_id']] ?? [];
    }
    unset($ecd);

    // 4. Listado de Repartidores (identidad.repartidores LEFT JOIN ventas.vehiculos)
    $repartidores = $pdo->query("
        SELECT r.empleado_id, r.numero_licencia, r.estado_logistico, r.capacidad_pedidos, r.vehiculo_id,
               v.tipo_vehiculo, v.marca AS vehiculo_marca, v.modelo AS vehiculo_modelo,
               v.placa AS placa_vehiculo, v.tipo_uso AS vehiculo_tipo_uso, v.estado AS vehiculo_estado,
               e.codigo_empleado, e.cargo, e.estado_laboral,
               p.persona_id, p.documento_identidad, p.nombre_razon_social, p.telefono_principal, p.email,
               (
                   SELECT COUNT(*) FROM identidad.repartidores r2
                   WHERE r2.vehiculo_id = r.vehiculo_id AND r.vehiculo_id IS NOT NULL
               ) AS total_en_mismo_vehiculo
        FROM identidad.repartidores r
        JOIN identidad.empleados e ON e.empleado_id = r.empleado_id
        JOIN identidad.personas p ON p.persona_id = e.persona_id
        LEFT JOIN ventas.vehiculos v ON v.id = r.vehiculo_id
        ORDER BY p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // 5. Empleados disponibles para Repartidores Delivery
    $empleadosRepartidorDisponibles = $pdo->query("
        SELECT e.empleado_id, e.codigo_empleado, e.cargo,
               p.nombre_razon_social, p.documento_identidad, p.tipo_documento, p.telefono_principal
        FROM identidad.empleados e
        JOIN identidad.personas p ON p.persona_id = e.persona_id
        WHERE e.estado_laboral = 'ACTIVO'
          AND (e.cargo ILIKE '%Repartidor%' OR e.cargo ILIKE '%Delivery%')
          AND NOT EXISTS (
              SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id
          )
        ORDER BY p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // 6. Vehículos habilitados para Delivery (tipo_uso IN ('DELIVERY', 'AMBOS'))
    $vehiculosDeliveryList = $pdo->query("
        SELECT v.id, v.tipo_vehiculo, v.marca, v.modelo, v.anio, v.placa,
               v.capacidad_max_unidades, v.tipo_uso, v.estado
        FROM ventas.vehiculos v
        WHERE v.tipo_uso IN ('DELIVERY', 'AMBOS')
          AND v.estado <> 'INACTIVO'
        ORDER BY v.placa ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

  } catch (Throwable $e) {
    $errorCarga = $e->getMessage();
  }
}

$iconosVeh = [
  'MOTOCICLETA' => '🛵',
  'PASOLA' => '🛵',
  'FURGONETA' => '🚐',
  'CAMIONETA' => '🛻',
  'CAMION' => '🚚',
];
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>House &amp; Ice • Conductores (Choferes y Repartidores)</title>
  <link rel="stylesheet" href="../styles.css?v=16" />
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
            <?= renderizarPillCajaTopbar() ?>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="app-container">
    <?php include __DIR__ . '/../../sidebar.php'; ?>

    <main class="main-content">

      <!-- ENCABEZADO -->
      <div class="page-header">
        <div>
          <h1 class="page-title">Conductores</h1>
          <p class="page-subtitle">Gestión de choferes de consignaciones a domicilio (categorías INTRANT y zonas) y repartidores de delivery</p>
        </div>

        <button type="button" class="btn btn-gold" id="btnNuevoConductor" onclick="abrirModalSegunTab()">
          <?= ($tabActiva === 'repartidores') ? '+ Nuevo Repartidor' : '+ Nuevo Chofer' ?>
        </button>
      </div>

      <!-- NAVEGACIÓN POR PESTAÑAS (2 PESTAÑAS) -->
      <div class="tab-nav-container">
        <button type="button" class="tab-btn <?= ($tabActiva === 'choferes') ? 'active' : '' ?>" id="tabBtnChoferes"
          onclick="cambiarPestana('choferes')">
          <span>🚚 Choferes</span>
          <span class="tab-badge" id="badgeChoferes"><?= count($choferes) ?></span>
        </button>
        <button type="button" class="tab-btn <?= ($tabActiva === 'repartidores') ? 'active' : '' ?>"
          id="tabBtnRepartidores" onclick="cambiarPestana('repartidores')">
          <span>🛵 Repartidores</span>
          <span class="tab-badge" id="badgeRepartidores"><?= count($repartidores) ?></span>
        </button>
      </div>

      <!-- ======================================================== -->
      <!-- PESTAÑA 1: CHOFERES (identidad.choferes)                 -->
      <!-- ======================================================== -->
      <div class="tab-pane <?= ($tabActiva === 'choferes') ? 'active' : '' ?>" id="paneChoferes">
        <div class="table-card">
          <div class="table-card-top">
            <div class="table-card-info">
              <h2 class="table-card-title">Choferes de Transporte y Consignaciones</h2>
              <span class="badge-count" id="countChoferes"><?= count($choferes) ?> registrados</span>
            </div>

            <div class="search-box-unified">
              <span>🔍</span>
              <input type="text" id="buscarChoferes" placeholder="Buscar por nombre, licencia, categoría o zona..."
                oninput="filtrarChoferes()" style="width: 340px; max-width: 100%;" />
            </div>
          </div>

          <table class="data-table">
            <thead>
              <tr>
                <th>Chofer / Empleado</th>
                <th>Licencia / Categoría INTRANT</th>
                <th>Teléfono Móvil</th>
                <th>Zonas de Envío Asignadas</th>
                <th class="text-center" style="width: 135px;">Estado Logístico</th>
                <th class="text-right" style="width: 120px;">Acciones</th>
              </tr>
            </thead>
            <tbody id="tbodyChoferes">
              <?php if (empty($choferes)): ?>
                <tr>
                  <td colspan="6" class="text-center" style="padding: 32px; color: #8e8071;">
                    No hay choferes registrados. Primero registra un empleado con cargo <strong>Chofer</strong> en Personal y luego haz clic en <strong>+ Nuevo Chofer</strong>.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($choferes as $ch):
                  $estLog = strtoupper($ch['estado_logistico'] ?? 'DISPONIBLE');
                  $zonasCh = $ch['zonas'] ?? [];
                  $nombresZonas = implode(' ', array_map(fn($z) => $z['zona_nombre'], $zonasCh));
                  $textoBusqueda = strtolower($ch['nombre_razon_social'] . ' ' . $ch['codigo_empleado'] . ' ' . $ch['numero_licencia'] . ' ' . $ch['categoria_licencia'] . ' ' . $ch['telefono_movil'] . ' ' . $nombresZonas);
                  ?>
                  <tr class="fila-chofer" data-busqueda="<?= htmlspecialchars($textoBusqueda) ?>">
                    <td>
                      <div style="font-weight: 600; color: #2b1f18;">
                        <?= htmlspecialchars($ch['nombre_razon_social']) ?>
                        <?php if ($estLog === 'INACTIVO'): ?>
                          <span style="font-size: 0.70rem; background: #fbe9e7; color: #c62828; padding: 1px 6px; border-radius: 4px; margin-left: 4px;">INACTIVO</span>
                        <?php endif; ?>
                      </div>
                      <div style="font-size: 0.78rem; color: #7a6b5d; margin-top: 2px;">
                        <span class="code-badge" style="font-size: 0.72rem; padding: 1px 5px;"><?= htmlspecialchars($ch['codigo_empleado']) ?></span>
                        <span style="margin-left: 6px;">Céd.: <?= htmlspecialchars($ch['documento_identidad']) ?></span>
                      </div>
                    </td>
                    <td>
                      <div>
                        <strong style="color: #8c581c;"><?= htmlspecialchars($ch['numero_licencia']) ?></strong>
                        <span class="cond-cat-badge" style="margin-left: 6px;"><?= htmlspecialchars($ch['categoria_licencia']) ?></span>
                      </div>
                      <?php if (!empty($ch['fecha_vencimiento_licencia'])): ?>
                        <?php $vencida = ($ch['fecha_vencimiento_licencia'] < date('Y-m-d')); ?>
                        <div style="font-size: 0.74rem; color: <?= $vencida ? '#c62828' : '#7a6b5d' ?>; margin-top: 2px;">
                          Vence: <?= htmlspecialchars($ch['fecha_vencimiento_licencia']) ?> <?= $vencida ? '(Vencida)' : '' ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <span>📞 <?= htmlspecialchars($ch['telefono_movil']) ?></span>
                    </td>
                    <td>
                      <?php if (empty($zonasCh)): ?>
                        <span style="font-size: 0.78rem; color: #9c8e80; font-style: italic;">Sin zonas asignadas</span>
                      <?php else: ?>
                        <div style="display: flex; flex-wrap: wrap; gap: 2px;">
                          <?php foreach ($zonasCh as $z): ?>
                            <span class="cond-zone-chip <?= $z['es_ruta_principal'] ? 'principal' : '' ?>" title="<?= $z['es_ruta_principal'] ? 'Ruta Principal' : 'Zona Secundaria' ?>">
                              <?= $z['es_ruta_principal'] ? '★' : '📍' ?> <?= htmlspecialchars($z['zona_nombre']) ?>
                            </span>
                          <?php endforeach; ?>
                        </div>
                      <?php endif; ?>
                    </td>
                    <td class="text-center">
                      <?php if ($estLog === 'EN_RUTA'): ?>
                        <span class="cond-est-pill cond-est-EN_RUTA">🚚 EN RUTA</span>
                      <?php else: ?>
                        <label class="toggle-wrap" title="Activar o inactivar chofer">
                          <input type="checkbox" <?= ($estLog === 'DISPONIBLE') ? 'checked' : '' ?>
                            onchange='toggleActivoChofer(<?= json_encode($ch["empleado_id"]) ?>, this.checked, this)' />
                          <span class="toggle-slider"></span>
                          <span class="toggle-text"><?= ($estLog === 'DISPONIBLE') ? 'Disponible' : 'Inactivo' ?></span>
                        </label>
                      <?php endif; ?>
                    </td>
                    <td class="text-right action-btns" style="white-space: nowrap;">
                      <button type="button" class="btn-sm btn-outline"
                        onclick='editarChofer(<?= json_encode($ch, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Editar</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <div class="table-card-footer">
            <span id="footerChoferes">Mostrando <?= count($choferes) ?> de <?= count($choferes) ?> choferes</span>
            <span>House &amp; Ice • Logística de Consignaciones a Domicilio</span>
          </div>
        </div>
      </div>

      <!-- ======================================================== -->
      <!-- PESTAÑA 2: REPARTIDORES DELIVERY (identidad.repartidores) -->
      <!-- ======================================================== -->
      <div class="tab-pane <?= ($tabActiva === 'repartidores') ? 'active' : '' ?>" id="paneRepartidores">
        <div class="table-card">
          <div class="table-card-top">
            <div class="table-card-info">
              <h2 class="table-card-title">Flota Motorizada y Repartidores Delivery</h2>
              <span class="badge-count" id="countRepartidores"><?= count($repartidores) ?> en flota</span>
            </div>

            <div class="search-box-unified">
              <span>🔍</span>
              <input type="text" id="buscarRepartidores" placeholder="Buscar por nombre, licencia, placa o vehículo..."
                oninput="filtrarRepartidores()" style="width: 340px; max-width: 100%;" />
            </div>
          </div>

          <table class="data-table">
            <thead>
              <tr>
                <th>Repartidor / Conductor</th>
                <th>Licencia</th>
                <th>Vehículo Asignado</th>
                <th>Placa</th>
                <th class="text-center">Capacidad</th>
                <th class="text-center" style="width: 145px;">Estado Logístico</th>
                <th class="text-right" style="width: 170px;">Acciones</th>
              </tr>
            </thead>
            <tbody id="tbodyRepartidores">
              <?php if (empty($repartidores)): ?>
                <tr>
                  <td colspan="7" class="text-center" style="padding: 30px; color: #8e8071;">
                    No hay repartidores registrados en la flota. Haz clic en <strong>+ Nuevo Repartidor</strong> para asignar uno.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($repartidores as $rep):
                  $estLog = strtoupper($rep['estado_logistico'] ?? 'BASE');
                  $tipoVeh = strtoupper((string) ($rep['tipo_vehiculo'] ?? ''));
                  $iconoV = $iconosVeh[$tipoVeh] ?? '🛵';
                  $descVeh = !empty($rep['vehiculo_id'])
                    ? trim(($rep['vehiculo_marca'] ?? '') . ' ' . ($rep['vehiculo_modelo'] ?? ''))
                    : 'Sin vehículo';
                  $textoBusqueda = strtolower($rep['nombre_razon_social'] . ' ' . $rep['numero_licencia'] . ' ' . ($rep['placa_vehiculo'] ?? '') . ' ' . $tipoVeh . ' ' . $descVeh . ' ' . $rep['codigo_empleado']);
                  ?>
                  <tr class="fila-repartidor" data-busqueda="<?= htmlspecialchars($textoBusqueda) ?>">
                    <td>
                      <div style="font-weight: 600; color: #2b1f18;"><?= htmlspecialchars($rep['nombre_razon_social']) ?></div>
                      <div style="font-size: 0.78rem; color: #7a6b5d;">
                        <span class="code-badge" style="font-size: 0.72rem; padding: 1px 5px;"><?= htmlspecialchars($rep['codigo_empleado']) ?></span>
                        <span style="margin-left: 6px;">📞 <?= htmlspecialchars($rep['telefono_principal'] ?: 'Sin teléfono') ?></span>
                      </div>
                    </td>
                    <td>
                      <strong style="color: #8c581c;"><?= htmlspecialchars($rep['numero_licencia']) ?></strong>
                    </td>
                    <td>
                      <?php if (!empty($rep['vehiculo_id'])): ?>
                        <div>
                          <span><?= $iconoV ?></span>
                          <strong style="margin-left: 3px;"><?= htmlspecialchars($tipoVeh) ?></strong>
                          <span style="font-size: 0.78rem; color: #7a6b5d;">• <?= htmlspecialchars($descVeh) ?></span>
                        </div>
                        <?php if ((int) $rep['total_en_mismo_vehiculo'] > 1): ?>
                          <span class="shared-veh-tag">🔄 Turno compartido (<?= (int) $rep['total_en_mismo_vehiculo'] ?> repartidores)</span>
                        <?php endif; ?>
                      <?php else: ?>
                        <span style="color: #9c8e80; font-style: italic;">Sin vehículo asignado</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?php if (!empty($rep['placa_vehiculo'])): ?>
                        <span class="plate-badge"><?= htmlspecialchars($rep['placa_vehiculo']) ?></span>
                      <?php else: ?>
                        <span style="color: #9c8e80;">—</span>
                      <?php endif; ?>
                    </td>
                    <td class="text-center">
                      <strong><?= (int) $rep['capacidad_pedidos'] ?></strong>
                      <span style="font-size: 0.78rem; color: #8e8071;">pedidos</span>
                    </td>
                    <td class="text-center">
                      <?php if ($estLog === 'EN_RUTA_CON_ESPACIO'): ?>
                        <span class="cond-est-pill cond-est-EN_RUTA_CON_ESPACIO">🛵 EN RUTA (CON ESPACIO)</span>
                      <?php elseif ($estLog === 'EN_RUTA_LLENO'): ?>
                        <span class="cond-est-pill cond-est-EN_RUTA_LLENO">🛵 EN RUTA (LLENO)</span>
                      <?php else: ?>
                        <label class="toggle-wrap" title="Activar en Base o Inactivar repartidor">
                          <input type="checkbox" <?= ($estLog === 'BASE') ? 'checked' : '' ?>
                            onchange='toggleEstadoRepartidor(<?= json_encode($rep["empleado_id"]) ?>, this.checked, this)' />
                          <span class="toggle-slider"></span>
                          <span class="toggle-text"><?= ($estLog === 'BASE') ? 'En Base' : 'Inactivo' ?></span>
                        </label>
                      <?php endif; ?>
                    </td>
                    <td class="text-right action-btns">
                      <button type="button" class="btn-sm btn-outline"
                        onclick='editarRepartidor(<?= json_encode($rep, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Editar</button>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>

          <div class="table-card-footer">
            <span id="footerRepartidores">Mostrando <?= count($repartidores) ?> de <?= count($repartidores) ?> unidades</span>
            <span>House &amp; Ice • Monitoreo de Despacho &amp; Flota Delivery</span>
          </div>
        </div>
      </div>

    </main>
  </div>

  <!-- ======================================================== -->
  <!-- MODAL 1: NUEVO / EDITAR CHOFER (CON MATRIZ DE ZONAS)     -->
  <!-- ======================================================== -->
  <div id="modalChofer" class="modal-overlay" onclick="if(event.target.id==='modalChofer') cerrarModalChofer()">
    <div class="modal-box modal-lg" style="max-width: 680px;">
      <div class="modal-header">
        <h3 class="modal-title" id="modalTituloChofer">Registrar Ficha de Chofer</h3>
      </div>

      <form id="formChofer" onsubmit="guardarChofer(event)">
        <input type="hidden" name="accion" id="formAccionChofer" value="crear_chofer" />
        <input type="hidden" name="tab" value="choferes" />
        <input type="hidden" name="empleado_id_edit" id="cho_empleado_id_hidden" value="" />

        <div class="modal-body" style="gap: 12px;">
          <div class="form-group" id="grupoSelectEmpleadoChofer">
            <label for="cho_empleado_id" class="form-label">Empleado (Chofer o Repartidor) *</label>
            <select id="cho_empleado_id" name="empleado_id" class="form-control" required
              onchange="alSeleccionarEmpleadoChofer(this)">
              <option value="">-- Selecciona un empleado Chofer o Repartidor --</option>
              <?php foreach ($empleadosChoferDisponibles as $ech): ?>
                <option value="<?= htmlspecialchars($ech['empleado_id']) ?>"
                  data-documento="<?= htmlspecialchars($ech['documento_identidad'] ?? '') ?>"
                  data-telefono="<?= htmlspecialchars($ech['telefono_principal'] ?? '') ?>"
                  data-zonas='<?= htmlspecialchars(json_encode($ech['zonas_previas'] ?? [], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>'>
                  <?= htmlspecialchars($ech['codigo_empleado']) ?> • <?= htmlspecialchars($ech['nombre_razon_social']) ?> (<?= htmlspecialchars($ech['cargo']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div id="infoChoferEditando"
            style="display: none; padding: 9px 12px; background: #fdf4e7; border-radius: 6px; border: 1px solid #e6c89c;">
            <strong id="labelNombreChofer" style="color: #2b1f18; font-size: 0.92rem;"></strong>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="cho_numero_licencia" class="form-label">Número de Licencia *</label>
              <input type="text" id="cho_numero_licencia" name="numero_licencia" class="form-control" required
                maxlength="13" inputmode="numeric" placeholder="000-0000000-0"
                oninput="formatearLicencia(this)" />
            </div>
            <div class="form-group">
              <label for="cho_categoria_licencia" class="form-label">Categoría INTRANT *</label>
              <select id="cho_categoria_licencia" name="categoria_licencia" class="form-control" required>
                <option value="CAT_01">CAT_01 • Motocicletas / Ciclomotores</option>
                <option value="CAT_02" selected>CAT_02 • Vehículos Livianos / Camionetas</option>
                <option value="CAT_03">CAT_03 • Vehículos Pesados / Camiones</option>
                <option value="CAT_04">CAT_04 • Pesados Articulados / Patanas</option>
              </select>
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="cho_fecha_vencimiento" class="form-label">Vencimiento de Licencia</label>
              <input type="date" id="cho_fecha_vencimiento" name="fecha_vencimiento_licencia" class="form-control" />
            </div>
            <div class="form-group">
              <label for="cho_telefono_movil" class="form-label">Teléfono Móvil *</label>
              <input type="text" id="cho_telefono_movil" name="telefono_movil" class="form-control" required
                maxlength="14" inputmode="numeric" placeholder="(809) 000-0000"
                oninput="formatearTelefono(this)" />
            </div>
          </div>

          <div class="form-group">
            <label for="cho_estado_logistico" class="form-label">Estado Logístico *</label>
            <select id="cho_estado_logistico" name="estado_logistico" class="form-control" required>
              <option value="DISPONIBLE">🟢 DISPONIBLE</option>
              <option value="INACTIVO">⚪ INACTIVO</option>
              <option value="EN_RUTA" id="optChoferEnRuta" disabled>🚚 EN RUTA (En Viaje Activo)</option>
            </select>
          </div>

          <!-- MATRIZ DE ZONAS DE ENVÍO Y ZONA PRINCIPAL (CREAR Y EDITAR) -->
          <div class="form-group" style="margin-bottom: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
              <label class="form-label" style="margin: 0; color: #7c4d15; font-weight: 700;">📍 Matriz de Zonas de Envío y Ruta Principal *</label>
              <span id="resumenZonasChoferModal" style="font-size: 0.73rem; color: #7a6b5d; font-weight: 600;">Selecciona su zona principal (★) y zonas adicionales</span>
            </div>
            <div class="cho-zonas-matrix" id="matrizZonasChoferForm">
              <?php if (empty($zonasEnvioList)): ?>
                <div style="grid-column: 1 / -1; padding: 14px; text-align: center; color: #8e8071; font-size: 0.82rem;">
                  No hay Zonas de Envío activas configuradas.
                </div>
              <?php else: ?>
                <?php foreach ($zonasEnvioList as $z): ?>
                  <div class="cho-zona-card" data-zona-id="<?= (int) $z['id'] ?>">
                    <label style="display: flex; align-items: center; gap: 7px; cursor: pointer; flex: 1; min-width: 0; margin: 0;">
                      <input type="checkbox" class="chk-cho-zona" value="<?= (int) $z['id'] ?>" onchange="alCambiarCheckMatrizChofer(this)" />
                      <span style="font-size: 0.82rem; font-weight: 700; color: #2b1f18; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="<?= htmlspecialchars($z['nombre']) ?>">
                        <?= htmlspecialchars($z['nombre']) ?>
                      </span>
                    </label>
                    <button type="button" class="btn-star-principal" data-zona-id="<?= (int) $z['id'] ?>" onclick="marcarZonaPrincipalMatrizChofer(<?= (int) $z['id'] ?>)" title="Definir como Zona / Ruta Principal">
                      ★ Principal
                    </button>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalChofer()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnGuardarChofer">Guardar Chofer</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ======================================================== -->
  <!-- MODAL 2: ASIGNAR ZONAS A CHOFER (ventas.repartidor_zonas) -->
  <!-- ======================================================== -->
  <div id="modalZonasConductor" class="modal-overlay" onclick="if(event.target.id==='modalZonasConductor') cerrarModalZonasConductor()">
    <div class="modal-box" style="max-width: 560px;">
      <div class="modal-header">
        <h3 class="modal-title" id="tituloModalZonas">Asignar Zonas de Envío</h3>
      </div>

      <form id="formZonasConductor" onsubmit="guardarZonasConductor(event)">
        <input type="hidden" id="zon_empleado_id" value="" />
        <div class="modal-body">
          <div id="bannerConductorZonas" style="margin-bottom: 12px; padding: 9px 12px; background: #fdf4e7; border: 1px solid #e6c89c; border-radius: 6px; font-size: 0.86rem; color: #2b1f18;"></div>

          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 0.78rem; font-weight: 700; color: #5a4635; text-transform: uppercase;">Selecciona las zonas cubiertas</span>
            <small style="color: #8e8071; font-size: 0.74rem;">Marca ★ si es su ruta principal</small>
          </div>

          <div class="zonas-grid-modal" id="contenedorZonasChecklist">
            <?php if (empty($zonasEnvioList)): ?>
              <div style="padding: 18px; text-align: center; color: #8e8071; font-size: 0.84rem;">
                No hay Zonas de Envío activas configuradas. Créalas en Configuración → Zonas de Envío.
              </div>
            <?php else: ?>
              <?php foreach ($zonasEnvioList as $z): ?>
                <div class="zona-assign-row" data-zona-row="<?= (int) $z['id'] ?>">
                  <label style="display: flex; align-items: center; gap: 9px; cursor: pointer; flex: 1; margin: 0;">
                    <input type="checkbox" class="chk-zona-asig" value="<?= (int) $z['id'] ?>" onchange="alAlternarCheckZona(this)" />
                    <div>
                      <div style="font-weight: 700; font-size: 0.85rem; color: #2b1f18;"><?= htmlspecialchars($z['nombre']) ?></div>
                      <div style="font-size: 0.73rem; color: #7a6b5d;">Tarifa ref.: RD$ <?= number_format((float) $z['tarifa_envio'], 2) ?> • ~<?= (int) $z['tiempo_promedio_min'] ?> min</div>
                    </div>
                  </label>
                  <label style="display: flex; align-items: center; gap: 5px; font-size: 0.75rem; font-weight: 700; color: #8c581c; cursor: pointer; margin: 0;">
                    <input type="checkbox" class="chk-zona-principal" data-zona-id="<?= (int) $z['id'] ?>" disabled />
                    <span>★ Principal</span>
                  </label>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalZonasConductor()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnGuardarZonasConductor">Guardar Zonas Asignadas</button>
        </div>
      </form>
    </div>
  </div>

  <!-- ======================================================== -->
  <!-- MODAL 3: NUEVO / EDITAR REPARTIDOR DELIVERY              -->
  <!-- ======================================================== -->
  <div id="modalRepartidor" class="modal-overlay" onclick="if(event.target.id==='modalRepartidor') cerrarModalRepartidor()">
    <div class="modal-box" style="max-width: 590px;">
      <div class="modal-header">
        <h3 class="modal-title" id="modalTituloRepartidor">Asignar Repartidor Delivery</h3>
      </div>

      <form id="formRepartidor" onsubmit="guardarRepartidor(event)">
        <input type="hidden" name="accion" id="formAccionRep" value="crear_repartidor" />
        <input type="hidden" name="tab" value="repartidores" />
        <input type="hidden" name="empleado_id_edit" id="rep_empleado_id_hidden" value="" />

        <div class="modal-body">
          <div class="form-group" id="grupoSelectEmpleadoRep">
            <label for="rep_empleado_id" class="form-label">Empleado a Designar *</label>
            <select id="rep_empleado_id" name="empleado_id" class="form-control" required
              onchange="alSeleccionarEmpleadoRepartidor(this)">
              <option value="">-- Selecciona un repartidor disponible --</option>
              <?php foreach ($empleadosRepartidorDisponibles as $ed): ?>
                <option value="<?= htmlspecialchars($ed['empleado_id']) ?>"
                  data-documento="<?= htmlspecialchars($ed['documento_identidad'] ?? '') ?>"
                  data-telefono="<?= htmlspecialchars($ed['telefono_principal'] ?? '') ?>">
                  <?= htmlspecialchars($ed['codigo_empleado']) ?> • <?= htmlspecialchars($ed['nombre_razon_social']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <small style="color: #8e8071; font-size: 0.77rem;">Solo se listan empleados activos con cargo Repartidor Delivery sin ficha asignada</small>
          </div>

          <div id="infoRepartidorEditando"
            style="display: none; margin-bottom: 14px; padding: 10px 12px; background: #fdf4e7; border-radius: 6px; border: 1px solid #e6c89c;">
            <strong id="labelNombreRepartidor" style="color: #2b1f18; font-size: 0.94rem;"></strong>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="rep_numero_licencia" class="form-label">Licencia de Conducir *</label>
              <input type="text" id="rep_numero_licencia" name="numero_licencia" class="form-control" required
                maxlength="13" inputmode="numeric" placeholder="000-0000000-0"
                oninput="formatearLicencia(this)" />
              <small style="color: #8e8071; font-size: 0.75rem;">Formato oficial INTRANT / Cédula</small>
            </div>
            <div class="form-group">
              <label for="rep_telefono_principal" class="form-label">Teléfono Móvil *</label>
              <input type="text" id="rep_telefono_principal" name="telefono_principal" class="form-control" required
                maxlength="14" inputmode="numeric" placeholder="(809) 000-0000"
                oninput="formatearTelefono(this)" />
              <small style="color: #8e8071; font-size: 0.75rem;">Número de contacto en ruta</small>
            </div>
          </div>

          <div class="form-group">
            <label for="rep_vehiculo_id" class="form-label">Vehículo Asignado (Delivery / Ambos) *</label>
            <select id="rep_vehiculo_id" name="vehiculo_id" class="form-control" required>
              <option value="">-- Selecciona un vehículo de la flota --</option>
              <?php foreach ($vehiculosDeliveryList as $v):
                $ic = $iconosVeh[$v['tipo_vehiculo']] ?? '🛵';
                ?>
                <option value="<?= (int) $v['id'] ?>">
                  <?= $ic ?> <?= htmlspecialchars($v['placa']) ?> • <?= htmlspecialchars($v['tipo_vehiculo']) ?> (<?= htmlspecialchars($v['marca'] . ' ' . $v['modelo']) ?> • Uso: <?= htmlspecialchars($v['tipo_uso']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
            <small style="color: #7a6b5d; font-size: 0.75rem;">
              Permite turnos compartidos en la misma unidad siempre que sus horarios en Delivery no se solapen el mismo día.
            </small>
          </div>

          <div class="form-row-2">
            <div class="form-group" style="margin-bottom: 0;">
              <label for="rep_capacidad_pedidos" class="form-label">Capacidad de Pedidos Simultáneos *</label>
              <input type="number" id="rep_capacidad_pedidos" name="capacidad_pedidos" class="form-control" required
                min="1" max="25" value="1" />
            </div>
            <div class="form-group" style="margin-bottom: 0;">
              <label for="rep_estado_logistico" class="form-label">Estado Logístico *</label>
              <select id="rep_estado_logistico" name="estado_logistico" class="form-control" required>
                <option value="BASE">🟢 BASE</option>
                <option value="INACTIVO">⚪ INACTIVO</option>
                <option value="EN_RUTA_CON_ESPACIO" id="optRepEnRutaEspacio" disabled>🛵 EN RUTA CON ESPACIO (Automático)</option>
                <option value="EN_RUTA_LLENO" id="optRepEnRutaLleno" disabled>🛵 EN RUTA LLENO (Automático)</option>
              </select>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalRepartidor()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnGuardarRepartidor">Guardar Repartidor</button>
        </div>
      </form>
    </div>
  </div>

  <!-- TOAST -->
  <div id="toast" class="toast"></div>

  <div id="datosConductores"
    data-choferes="<?= htmlspecialchars(json_encode($choferes, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    data-repartidores="<?= htmlspecialchars(json_encode($repartidores, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    style="display: none;"></div>
  <script src="conductores.js?v=<?= time() ?>"></script>
</body>

</html>