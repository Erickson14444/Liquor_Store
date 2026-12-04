<?php
/**
 * ============================================================================
 * Mantenimiento de Horarios de Empleados (Excluye Repartidores / Delivery)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: identidad.empleado_horario, identidad.empleados, identidad.personas
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

$esAdmin = function_exists('usuarioEsAdministrador') ? usuarioEsAdministrador() : false;
$esSupervisor = !empty($sesionEsSupervisor);
$puedeGestionar = $esAdmin
  || $esSupervisor
  || (function_exists('usuarioPuedeAccederPersonal') && usuarioPuedeAccederPersonal());

if (!$puedeGestionar) {
  header('Location: ../../Login y Menu/menu.php');
  exit;
}

$empleadosElegibles = [];
$horarios = [];
$errorCarga = '';

if ($pdo) {
  try {
    // Empleados ACTIVOS cuyo cargo NO sea Repartidor / Delivery y que no estén en identidad.repartidores
    $empleadosElegibles = $pdo->query("
      SELECT e.empleado_id,
             e.codigo_empleado,
             e.cargo,
             e.estado_laboral,
             p.nombre_razon_social
      FROM identidad.empleados e
      JOIN identidad.personas p ON p.persona_id = e.persona_id
      WHERE e.estado_laboral = 'ACTIVO'
        AND e.cargo NOT ILIKE '%repartidor%'
        AND e.cargo NOT ILIKE '%delivery%'
        AND NOT EXISTS (
            SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id
        )
      ORDER BY p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
    $errorCarga = $e->getMessage();
  }

  try {
    $horarios = $pdo->query("
      SELECT h.empleado_id,
             h.dia_semana,
             TO_CHAR(h.hora_inicio, 'HH24:MI') AS hora_inicio,
             TO_CHAR(h.hora_fin, 'HH24:MI')    AS hora_fin,
             e.codigo_empleado,
             e.cargo,
             e.estado_laboral,
             p.nombre_razon_social
      FROM identidad.empleado_horario h
      JOIN identidad.empleados e ON e.empleado_id = h.empleado_id
      JOIN identidad.personas p  ON p.persona_id = e.persona_id
      WHERE e.cargo NOT ILIKE '%repartidor%'
        AND e.cargo NOT ILIKE '%delivery%'
        AND NOT EXISTS (
            SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id
        )
      ORDER BY h.dia_semana ASC, h.hora_inicio ASC, p.nombre_razon_social ASC
    ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
  } catch (Throwable $e) {
    $errorCarga = $e->getMessage();
  }
}
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Horarios de Empleados | House &amp; Ice</title>
  <link rel="stylesheet" href="../styles.css?v=15" />
  <style>
    /* Selector visual de días (mismo diseño que Horarios de Delivery) */
    .days-header-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      margin-bottom: 8px;
      flex-wrap: wrap;
    }

    .days-quick-actions {
      display: flex;
      align-items: center;
      gap: 6px;
      flex-wrap: wrap;
    }

    .btn-day-preset {
      background: #f6efe2;
      border: 1px solid #e2d4bc;
      color: #6e491f;
      font-family: var(--font-sans);
      font-size: 0.73rem;
      font-weight: 600;
      padding: 3px 9px;
      border-radius: 999px;
      cursor: pointer;
      transition: all 0.15s ease;
    }

    .btn-day-preset:hover {
      background: var(--accent-gold);
      border-color: var(--accent-gold);
      color: #ffffff;
    }

    .days-check-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 8px;
    }

    @media (max-width: 520px) {
      .days-check-grid {
        grid-template-columns: repeat(2, 1fr);
      }
    }

    .day-check-card {
      display: flex;
      align-items: center;
      gap: 8px;
      padding: 9px 11px;
      border-radius: var(--radius-sm);
      border: 1.5px solid var(--border-input);
      background-color: #ffffff;
      cursor: pointer;
      user-select: none;
      transition: all 0.16s ease;
    }

    .day-check-card:hover {
      border-color: #c89654;
      background-color: #fcf9f4;
    }

    .day-check-card input[type="checkbox"] {
      display: none;
    }

    .day-check-box {
      width: 18px;
      height: 18px;
      border-radius: 4px;
      border: 1.5px solid #cbbba4;
      background-color: #ffffff;
      color: transparent;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 0.74rem;
      font-weight: 800;
      flex-shrink: 0;
      transition: all 0.15s ease;
    }

    .day-check-name {
      font-size: 0.84rem;
      font-weight: 600;
      color: var(--text-body);
      line-height: 1.1;
    }

    .day-check-card.checked,
    .day-check-card:has(input:checked) {
      border-color: var(--accent-gold);
      background-color: #fdf6ec;
      box-shadow: 0 2px 6px rgba(166, 110, 46, 0.12);
    }

    .day-check-card.checked .day-check-box,
    .day-check-card:has(input:checked) .day-check-box {
      background-color: var(--accent-gold);
      border-color: var(--accent-gold);
      color: #ffffff;
    }

    .day-check-card.checked .day-check-name,
    .day-check-card:has(input:checked) .day-check-name {
      color: var(--text-dark);
      font-weight: 700;
    }

    .badge-dia-horario {
      display: inline-block;
      background: #f6efe2;
      border: 1px solid #e2d4bc;
      color: #5a3818;
      font-weight: 600;
      font-size: 0.8rem;
      padding: 4px 11px;
      border-radius: 999px;
    }

    .info-nota-delivery {
      background: #fdf6ec;
      border: 1px solid #e6cfa8;
      color: #6e491f;
      border-radius: 8px;
      padding: 10px 14px;
      font-size: 0.82rem;
      margin-bottom: 16px;
      display: flex;
      align-items: center;
      gap: 8px;
    }
  </style>
</head>

<body>

  <!-- BARRA SUPERIOR -->
  <header class="topbar">
    <div style="display: flex; align-items: center; gap: 10px;">
      <button type="button" class="mobile-toggle-btn" onclick="toggleMobileSidebar()" aria-label="Abrir Menú">
        <span></span>
        <span></span>
        <span></span>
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
          <h1 class="page-title">Horarios de Empleados</h1>
          <p class="page-subtitle">
            Asignación y control de días y turnos laborales para cajeros, supervisores, almacenistas y personal administrativo
          </p>
        </div>
        <div style="display: flex; gap: 10px;">
          <button type="button" class="btn btn-gold" id="btnNuevoHorario" onclick="abrirModalNuevo()">
            + Asignar Horario de Trabajo
          </button>
        </div>
      </div>

      <?php if ($errorCarga !== ''): ?>
        <div style="background: #fdeeee; border: 1px solid #f5b7b1; color: #922b21; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; font-size: 0.86rem;">
          <strong>Aviso de Base de Datos:</strong> <?= htmlspecialchars($errorCarga) ?>
        </div>
      <?php endif; ?>

      <div class="info-nota-delivery">
        <span>ℹ️</span>
        <span>
          Los empleados con cargo de <strong>Repartidor / Delivery</strong> están excluidos de este mantenimiento; sus turnos se configuran en
          <a href="../../Ventas y Facturacion/Delivery/delivery.php" style="color: #9f6728; font-weight: 700; text-decoration: underline;">Despacho Delivery</a>.
        </span>
      </div>

      <!-- TARJETA PRINCIPAL DE TABLA -->
      <div class="table-card">
        <div class="table-card-top" style="flex-wrap: wrap; gap: 10px;">
          <div class="table-card-info">
            <h2 class="table-card-title">Turnos y Horarios Asignados</h2>
            <span class="badge-count" id="badgeCount"><?= count($horarios) ?> horarios</span>
          </div>

          <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <select id="filtroDiaSemana" class="form-control" style="width: 165px; height: 38px;" onchange="filtrarDatos()">
              <option value="">Todos los días</option>
              <option value="1">Lunes</option>
              <option value="2">Martes</option>
              <option value="3">Miércoles</option>
              <option value="4">Jueves</option>
              <option value="5">Viernes</option>
              <option value="6">Sábado</option>
              <option value="7">Domingo</option>
            </select>

            <div class="search-box">
              <span class="search-icon">🔍</span>
              <input type="text" id="inputBuscar"
                placeholder="Buscar por empleado, código, cargo, día u hora..." oninput="filtrarDatos()" />
            </div>
          </div>
        </div>

        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th>EMPLEADO</th>
                <th>CARGO / ESTADO</th>
                <th class="text-center">DÍA DE LA SEMANA</th>
                <th class="text-center">HORA DE INICIO</th>
                <th class="text-center">HORA DE FIN</th>
                <th style="text-align: right;">ACCIONES</th>
              </tr>
            </thead>
            <tbody id="tablaBody"></tbody>
          </table>
        </div>

        <div class="table-card-footer">
          <span id="footerCount">Cargando registros...</span>
          <span style="color: var(--text-muted); font-size: 0.82rem;">
            House &amp; Ice • Mantenimiento de Horarios del Personal
          </span>
        </div>
      </div>
    </main>
  </div>

  <!-- ========================================================================= -->
  <!-- MODAL: ASIGNAR / EDITAR HORARIO DE EMPLEADO                               -->
  <!-- ========================================================================= -->
  <div class="modal-overlay" id="modalHorario"
    onclick="if(event.target.id==='modalHorario') cerrarModalHorario()">
    <div class="modal-box" style="max-width: 560px;">
      <div class="modal-header">
        <div>
          <h2 class="modal-title" id="modalHorarioTitle">Asignar Horario de Trabajo</h2>
          <p class="modal-subtitle" style="font-size: 0.78rem; color: var(--text-muted); margin-top: 2px;">
            Configura los días laborales y el turno asignado al empleado (excluye repartidores)
          </p>
        </div>
      </div>

      <form id="formHorario" onsubmit="guardarHorario(event)">
        <div class="modal-body">
          <input type="hidden" id="horOrigEmpleadoId" value="" />
          <input type="hidden" id="horOrigDiaSemana" value="" />
          <input type="hidden" id="horOrigHoraInicio" value="" />

          <div class="form-group">
            <label class="form-label" for="horEmpleadoId">EMPLEADO *</label>
            <select id="horEmpleadoId" class="form-control" required>
              <option value="">-- Seleccione el Empleado --</option>
              <?php foreach ($empleadosElegibles as $emp): ?>
                <option value="<?= htmlspecialchars($emp['empleado_id']) ?>">
                  <?= htmlspecialchars($emp['nombre_razon_social']) ?>
                  (<?= htmlspecialchars($emp['codigo_empleado']) ?> • <?= htmlspecialchars($emp['cargo']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group">
            <div class="days-header-row">
              <label class="form-label" style="margin-bottom: 0;">DÍAS DE LA SEMANA *</label>
              <div class="days-quick-actions">
                <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([1,2,3,4,5])">Lun–Vie</button>
                <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([1,2,3,4,5,6])">Lun–Sáb</button>
                <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([6,7])">Fin Sem.</button>
                <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([1,2,3,4,5,6,7])">Todos</button>
                <button type="button" class="btn-day-preset" onclick="seleccionarDiasPreset([])">Limpiar</button>
              </div>
            </div>

            <div class="days-check-grid" id="gridDiasSemana">
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="1" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Lunes</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="2" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Martes</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="3" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Miércoles</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="4" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Jueves</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="5" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Viernes</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="6" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Sábado</span>
              </label>
              <label class="day-check-card">
                <input type="checkbox" class="chk-dia-horario" value="7" onchange="actualizarEstiloDias()" />
                <span class="day-check-box">✓</span>
                <span class="day-check-name">Domingo</span>
              </label>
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

  <div id="datosHorarios"
    data-horarios="<?= htmlspecialchars(json_encode($horarios, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>"
    style="display: none;"></div>

  <script src="horarios.js?v=<?= time() ?>"></script>
</body>

</html>
