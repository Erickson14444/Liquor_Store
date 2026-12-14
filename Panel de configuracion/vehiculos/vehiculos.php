<?php
/**
 * Mantenimiento de Flota de Vehículos
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tabla afectada: ventas.vehiculos
 */

require_once __DIR__ . '/../../config/conexion.php';

if (function_exists('requerirAccesoModulo')) {
    $puedeVehiculos = (function_exists('usuarioPuedeAccederConfigInfraestructura') && usuarioPuedeAccederConfigInfraestructura())
        || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('GESTIONAR_VEHICULOS'));
    requerirAccesoModulo($puedeVehiculos, false, 'Acceso restringido: no posees permiso GESTIONAR_VEHICULOS para gestionar la flota.');
}

$vehiculosDb = [];
if ($pdo) {
    try {
        $vehiculosDb = $pdo->query("
            SELECT v.id,
                   v.tipo_vehiculo,
                   v.marca,
                   v.modelo,
                   v.anio,
                   v.placa,
                   v.color,
                   v.capacidad_max_unidades,
                   v.tipo_uso,
                   v.estado,
                   (SELECT COUNT(*) FROM identidad.repartidores r WHERE r.vehiculo_id = v.id) AS repartidores_asignados
            FROM ventas.vehiculos v
            ORDER BY v.id ASC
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
  <title>House &amp; Ice • Vehículos</title>
  <link rel="stylesheet" href="../styles.css?v=14" />
  <style>
    .veh-filters-bar {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }
    .veh-plate-badge {
      display: inline-block;
      font-family: var(--font-mono, monospace);
      font-weight: 800;
      font-size: 0.84rem;
      letter-spacing: 0.6px;
      padding: 3px 9px;
      border-radius: 5px;
      background: #fff8eb;
      color: #5c3b11;
      border: 1.5px solid #dfc192;
    }
    .veh-uso-pill {
      display: inline-flex;
      align-items: center;
      padding: 2px 8px;
      border-radius: 999px;
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.3px;
    }
    .veh-uso-DELIVERY { background: #e8f4fd; color: #0277bd; border: 1px solid #b3e5fc; }
    .veh-uso-CONSIGNACION { background: #fdf5ea; color: #9c621e; border: 1px solid #eccca2; }
    .veh-uso-AMBOS { background: #eef8f2; color: #2e7d52; border: 1px solid #c2e5d1; }

    .veh-estado-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 3px 9px;
      border-radius: 6px;
      font-size: 0.73rem;
      font-weight: 700;
    }
    .veh-estado-DISPONIBLE { background: #eef8f2; color: #2e7d52; border: 1px solid #c2e5d1; }
    .veh-estado-EN_RUTA { background: #e8f4fd; color: #0277bd; border: 1px solid #b3e5fc; }
    .veh-estado-MANTENIMIENTO { background: #fff3e0; color: #b25e09; border: 1px solid #ffe082; }
    .veh-estado-INACTIVO { background: #f3f1ee; color: #6f655c; border: 1px solid #dcd5cb; }

    .veh-estado-select {
      height: 28px;
      padding: 2px 8px;
      font-size: 0.75rem;
      font-weight: 700;
      border-radius: 6px;
      border: 1px solid #dfd5c6;
      background: #fff;
      color: #2b1f18;
      cursor: pointer;
    }

    /* Estilos limpios del modal de Vehículo */
    #modalVehiculo .modal-box {
      max-width: 650px;
      border-radius: 10px;
      border: 1px solid #e4ddd3;
    }
    #modalVehiculo .modal-header {
      padding: 15px 22px;
      background: #ffffff;
      border-bottom: 1px solid #ebe4d8;
    }
    #modalVehiculo .modal-footer {
      background: #ffffff;
      border-top: 1px solid #ebe4d8;
    }
    .veh-modal-sub {
      font-size: 0.77rem;
      color: #7c6f62;
      margin-top: 2px;
    }
    .veh-grid-3 {
      display: grid;
      grid-template-columns: 1fr 1.15fr 1.2fr;
      gap: 12px;
    }
    @media (max-width: 640px) {
      .veh-grid-3 {
        grid-template-columns: 1fr;
      }
    }
    .veh-plate-input {
      text-transform: uppercase;
      font-family: var(--font-mono, monospace) !important;
      font-weight: 700 !important;
      letter-spacing: 0.8px;
      background-color: #ffffff !important;
      color: #251c16 !important;
    }
  </style>
</head>
<body>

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
            <?= renderizarPillCajaTopbar() ?>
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
          <h1 class="page-title">Vehículos</h1>
          <p class="page-subtitle">Flota vehicular propia y logística para despachos de consignaciones a domicilio y delivery</p>
        </div>
        <button type="button" class="btn btn-gold" onclick="abrirModalVehiculo()">+ Nuevo Vehículo</button>
      </div>

      <div class="table-card">
        <div class="table-card-top" style="flex-wrap: wrap; gap: 12px;">
          <div class="table-card-info">
            <h2 class="table-card-title">Flota Registrada</h2>
            <span class="badge-count" id="badgeCount"><?= count($vehiculosDb) ?> unidades</span>
          </div>

          <div class="veh-filters-bar">
            <select id="filtroUso" class="form-control" style="width: 165px; height: 36px; font-size: 0.82rem;" onchange="renderizarTabla()">
              <option value="">Uso: Todos</option>
              <option value="DELIVERY">Solo Delivery</option>
              <option value="CONSIGNACION">Solo Consignación</option>
              <option value="AMBOS">Ambos Usos</option>
            </select>

            <select id="filtroEstado" class="form-control" style="width: 170px; height: 36px; font-size: 0.82rem;" onchange="renderizarTabla()">
              <option value="">Estado: Todos</option>
              <option value="DISPONIBLE">Disponible</option>
              <option value="EN_RUTA">En Ruta</option>
              <option value="MANTENIMIENTO">Mantenimiento</option>
              <option value="INACTIVO">Inactivo</option>
            </select>

            <div class="search-box">
              <span class="search-icon">🔍</span>
              <input type="text" id="inputBuscar" placeholder="Placa, marca, modelo o color..." oninput="renderizarTabla()" />
            </div>
          </div>
        </div>

        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th style="width: 125px;">PLACA</th>
                <th>VEHÍCULO / ESPECIFICACIÓN</th>
                <th class="text-center" style="width: 145px;">CAPACIDAD MÁX.</th>
                <th class="text-center" style="width: 145px;">TIPO DE USO</th>
                <th class="text-center" style="width: 185px;">ESTADO OPERATIVO</th>
                <th class="text-right" style="width: 95px;">ACCIONES</th>
              </tr>
            </thead>
            <tbody id="tablaVehiculos"></tbody>
          </table>
        </div>

        <div class="table-card-footer">
          <span id="footerCount">Mostrando <?= count($vehiculosDb) ?> vehículos</span>
          <span class="cell-sub">House &amp; Ice • Panel de Configuración</span>
        </div>
      </div>
    </main>
  </div>

  <!-- MODAL CREAR / EDITAR VEHÍCULO -->
  <div id="modalVehiculo" class="modal-overlay" onclick="if(event.target.id==='modalVehiculo') cerrarModalVehiculo()">
    <div class="modal-box modal-lg">
      <div class="modal-header">
        <div>
          <h2 id="modalTitulo" class="modal-title">Nuevo Vehículo</h2>
          <div class="veh-modal-sub">Registro de unidad, capacidad de carga y asignación operativa</div>
        </div>
      </div>

      <form id="formVehiculo" onsubmit="guardarVehiculo(event)" autocomplete="off">
        <div class="modal-body" style="padding: 18px 22px; gap: 14px;">

          <div class="form-section-bar" style="margin-top: 0;">
            <span class="form-section-label">1. Identificación y Ficha Técnica</span>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="veh_placa">PLACA ÚNICA *</label>
              <input type="text" id="veh_placa" class="form-control veh-plate-input" maxlength="8"
                placeholder="Ej. K031222 o M1234567" required
                oninput="formatearPlacaVehiculo(this)" />
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_tipo_vehiculo">TIPO DE VEHÍCULO *</label>
              <select id="veh_tipo_vehiculo" class="form-control" required>
                <option value="MOTOCICLETA">🛵 Motocicleta</option>
                <option value="PASOLA">🛵 Pasola</option>
                <option value="FURGONETA">🚐 Furgoneta</option>
                <option value="CAMIONETA">🛻 Camioneta</option>
                <option value="CAMION">🚚 Camión</option>
              </select>
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="veh_marca">MARCA *</label>
              <input type="text" id="veh_marca" class="form-control" maxlength="60" placeholder="Ej. Toyota, Hyundai, Honda..." required />
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_modelo">MODELO *</label>
              <input type="text" id="veh_modelo" class="form-control" maxlength="60" placeholder="Ej. Hilux, H-100, CG-150..." required />
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="veh_anio">AÑO</label>
              <input type="number" id="veh_anio" class="form-control" min="1980" max="<?= (int) date('Y') + 1 ?>" step="1" placeholder="Ej. <?= date('Y') ?>" />
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_color">COLOR</label>
              <input type="text" id="veh_color" class="form-control" maxlength="40" placeholder="Ej. Blanco, Gris, Rojo..."
                oninput="sanitizarColorVehiculo(this)" />
            </div>
          </div>

          <div class="veh-grid-3">
            <div class="form-group">
              <label class="form-label" for="veh_calc_cajas">CANTIDAD DE CAJAS</label>
              <input type="number" id="veh_calc_cajas" class="form-control" min="1" step="1" placeholder="Ej. 10"
                oninput="calcularCapacidadDesdeCajas()" />
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_calc_factor">REFERENCIA POR CAJA</label>
              <select id="veh_calc_factor" class="form-control" onchange="calcularCapacidadDesdeCajas()">
                <option value="24" selected>Caja x24 (24 uds.)</option>
                <option value="12">Caja x12 (12 uds.)</option>
                <option value="6">Caja x6 (6 uds.)</option>
                <option value="4">Pack x4 (4 uds.)</option>
                <option value="1">Botella suelta (x1)</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_capacidad">CAPACIDAD MÁX. (UNIDADES) *</label>
              <input type="number" id="veh_capacidad" class="form-control" min="1" step="1" placeholder="Ej. 240" required
                style="font-family: var(--font-mono); font-weight: 700;"
                oninput="alEditarCapacidadManual()" />
            </div>
          </div>

          <div class="form-section-bar" style="margin-top: 4px;">
            <span class="form-section-label">2. Uso Logístico y Disponibilidad</span>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label class="form-label" for="veh_tipo_uso">TIPO DE USO LOGÍSTICO *</label>
              <select id="veh_tipo_uso" class="form-control" required>
                <option value="AMBOS">🔄 Ambos (Delivery y Consignación)</option>
                <option value="CONSIGNACION">🍾 Solo Consignación</option>
                <option value="DELIVERY">🛵 Solo Delivery</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label" for="veh_estado">ESTADO OPERATIVO *</label>
              <select id="veh_estado" class="form-control" required>
                <option value="DISPONIBLE">🟢 DISPONIBLE</option>
                <option value="MANTENIMIENTO">🔧 MANTENIMIENTO</option>
                <option value="INACTIVO">⚪ INACTIVO</option>
                <option value="EN_RUTA" id="optEstadoEnRuta" disabled>🚚 EN RUTA (En Viaje)</option>
              </select>
            </div>
          </div>
          <small id="vehAvisoEnRuta" style="display: none; color: #0277bd; font-size: 0.76rem; font-weight: 600;">
            ℹ️ Este vehículo se encuentra actualmente EN RUTA. Volverá a DISPONIBLE automáticamente al confirmar el viaje.
          </small>

        </div>

        <div class="modal-footer" style="padding: 12px 22px;">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalVehiculo()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnGuardarVehiculo">Guardar Vehículo</button>
        </div>
      </form>
    </div>
  </div>

  <div id="toast" class="toast">Guardado correctamente</div>

  <div id="datosVehiculos" data-vehiculos="<?= htmlspecialchars(json_encode($vehiculosDb, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?>" style="display:none;"></div>
  <script src="vehiculos.js?v=<?= time() ?>"></script>
</body>
</html>
