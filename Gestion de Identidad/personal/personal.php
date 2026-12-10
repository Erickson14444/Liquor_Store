<?php
/**
 * ============================================================================
 * Mantenimiento de Personal (Empleados Generales)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: identidad.empleados, identidad.personas
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

if (function_exists('requerirAccesoModulo') && function_exists('usuarioPuedeAccederPersonal')) {
  requerirAccesoModulo(usuarioPuedeAccederPersonal(), false, 'Acceso restringido al módulo de Personal.');
}

if (($_GET['tab'] ?? '') === 'repartidores') {
  header('Location: ../conductores/conductores.php?tab=repartidores');
  exit;
}

$empleados = [];

if ($pdo) {
  try {
    $stmtEmp = $pdo->query("
            SELECT e.empleado_id, e.persona_id, e.codigo_empleado, e.cargo, 
                   e.fecha_ingreso, e.estado_laboral, e.creado_en,
                   p.tipo_documento, p.documento_identidad, p.nombre_razon_social, 
                   p.nombre_comercial, p.email, p.telefono_principal, p.fecha_nacimiento, p.tipo_persona,
                   (SELECT COUNT(*) FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id) AS es_repartidor,
                   (SELECT COUNT(*) FROM identidad.choferes ch WHERE ch.empleado_id = e.empleado_id) AS es_chofer
            FROM identidad.empleados e
            JOIN identidad.personas p ON e.persona_id = p.persona_id
            ORDER BY e.codigo_empleado ASC
        ");
    $empleados = $stmtEmp->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
  <title>House &amp; Ice • Personal</title>
  <link rel="stylesheet" href="../styles.css?v=15" />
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
            <?= renderizarPillCajaTopbar() ?>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="app-container">
    <!-- MENÚ LATERAL -->
    <?php include __DIR__ . '/../../sidebar.php'; ?>

    <!-- CONTENIDO PRINCIPAL -->
    <main class="main-content">

      <!-- ENCABEZADO -->
      <div class="page-header">
        <div>
          <h1 class="page-title">Personal</h1>
          <p class="page-subtitle">Gestión centralizada del personal administrativo, cajeros, supervisores, choferes y cargos operativos</p>
        </div>

        <button type="button" class="btn btn-gold" id="btnNuevoRegistro" onclick="abrirModalEmpleado()">
          + Nuevo Empleado
        </button>
      </div>

      <!-- LISTADO DE PERSONAL / EMPLEADOS -->
      <div class="table-card">
        <div class="table-card-top">
          <div class="table-card-info">
            <h2 class="table-card-title">Listado de Empleados del Sistema</h2>
            <span class="badge-count" id="countPersonal"><?= count($empleados) ?> registrados</span>
          </div>

          <div class="search-box-unified">
            <span>🔍</span>
            <input type="text" id="buscarPersonal" placeholder="Buscar por código, cédula, nombre o cargo..."
              oninput="filtrarPersonal()" style="width: 360px; max-width: 100%;" />
          </div>
        </div>

        <table class="data-table">
          <thead>
            <tr>
              <th style="width: 105px;">Código</th>
              <th>Documento</th>
              <th>Nombre Completo</th>
              <th>Cargo / Puesto</th>
              <th>Teléfono / Contacto</th>
              <th class="text-center" style="width: 130px;">Estado</th>
              <th class="text-right" style="width: 160px;">Acciones</th>
            </tr>
          </thead>
          <tbody id="tbodyPersonal">
            <?php if (empty($empleados)): ?>
              <tr>
                <td colspan="7" class="text-center" style="padding: 30px; color: #8e8071;">
                  No hay empleados registrados. Haz clic en <strong>+ Nuevo Empleado</strong> para comenzar.
                </td>
              </tr>
            <?php else: ?>
              <?php foreach ($empleados as $emp):
                $est = strtoupper($emp['estado_laboral'] ?? 'ACTIVO');
                $textoBusqueda = strtolower($emp['codigo_empleado'] . ' ' . $emp['documento_identidad'] . ' ' . $emp['nombre_razon_social'] . ' ' . $emp['cargo'] . ' ' . $emp['telefono_principal']);
                ?>
                <tr class="fila-personal" data-busqueda="<?= htmlspecialchars($textoBusqueda) ?>">
                  <td><span class="code-badge"><?= htmlspecialchars($emp['codigo_empleado']) ?></span></td>
                  <td>
                    <strong><?= htmlspecialchars($emp['documento_identidad']) ?></strong>
                    <div style="font-size: 0.75rem; color: #8e8071;">
                      <?= htmlspecialchars($emp['tipo_documento'] ?? 'CEDULA') ?>
                    </div>
                  </td>
                  <td>
                    <div style="font-weight: 600; color: #2b1f18;"><?= htmlspecialchars($emp['nombre_razon_social']) ?>
                    </div>
                    <?php if (!empty($emp['email'])): ?>
                      <div style="font-size: 0.78rem; color: #7a6b5d;"><?= htmlspecialchars($emp['email']) ?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div style="font-weight: 600; color: #8c581c;"><?= htmlspecialchars($emp['cargo']) ?></div>
                    <?php if (!empty($emp['es_chofer']) && $emp['es_chofer'] > 0): ?>
                      <div style="margin-top: 4px;">
                        <a href="../conductores/conductores.php?tab=choferes" style="text-decoration: none;">
                          <span
                            style="display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; font-size: 0.72rem; background: #fdf5ea; color: #9c621e; padding: 2px 8px; border-radius: 4px; border: 1px solid #eccca2; font-weight: 600;">🚚
                            Ficha Chofer</span>
                        </a>
                      </div>
                    <?php endif; ?>
                    <?php if (!empty($emp['es_repartidor']) && $emp['es_repartidor'] > 0): ?>
                      <div style="margin-top: 4px;">
                        <a href="../conductores/conductores.php?tab=repartidores" style="text-decoration: none;">
                          <span
                            style="display: inline-flex; align-items: center; gap: 4px; white-space: nowrap; font-size: 0.72rem; background: #e8f4fd; color: #0277bd; padding: 2px 8px; border-radius: 4px; border: 1px solid #b3e5fc; font-weight: 600;">🛵
                            Delivery</span>
                        </a>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span>📞 <?= htmlspecialchars($emp['telefono_principal'] ?: 'No registrado') ?></span>
                  </td>
                  <td class="text-center">
                    <span class="status-pill <?= strtolower($est) ?>"><?= htmlspecialchars($est) ?></span>
                  </td>
                  <td class="text-right action-btns">
                    <button type="button" class="btn-sm btn-outline"
                      onclick='editarEmpleado(<?= json_encode($emp, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>Editar</button>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>

        <div class="table-card-footer">
          <span id="footerPersonal">Mostrando <?= count($empleados) ?> de <?= count($empleados) ?> empleados</span>
          <span>House &amp; Ice • Módulo 1: Gestión de Identidad</span>
        </div>
      </div>

    </main>
  </div>

  <!-- ======================================================== -->
  <!-- MODAL: NUEVO / EDITAR EMPLEADO                           -->
  <!-- ======================================================== -->
  <div id="modalEmpleado" class="modal-overlay" onclick="cerrarSiFondoEmpleado(event)">
    <div class="modal-box" style="max-width: 640px;">
      <div class="modal-header">
        <h3 class="modal-title" id="modalTituloEmpleado">Nuevo Empleado</h3>
      </div>

      <form id="formEmpleado" onsubmit="guardarEmpleado(event)">
        <input type="hidden" name="accion" id="formAccionEmp" value="crear_empleado" />
        <input type="hidden" name="empleado_id" id="emp_empleado_id" value="" />
        <input type="hidden" name="persona_id" id="emp_persona_id" value="" />

        <div class="modal-body">
          <div class="form-row-2">
            <div class="form-group">
              <label for="emp_codigo_empleado" class="form-label">Código de Empleado *</label>
              <input type="text" id="emp_codigo_empleado" name="codigo_empleado" class="form-control" required
                placeholder="Ej. EMP-001" style="text-transform: uppercase;"
                oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9-]/g, ''); verificarEmpleadoPorCodigo(this.value);"
                onblur="verificarEmpleadoPorCodigo(this.value)" readonly />
              <small style="color: #8e8071; font-size: 0.78rem;">Identificador único interno de nómina</small>
            </div>
            <div class="form-group">
              <label for="emp_cargo" class="form-label">Cargo / Puesto de Trabajo *</label>
              <select id="emp_cargo" name="cargo" class="form-control" required onchange="actualizarRequisitoTelefonoCargo()">
                <option value="Cajero">Cajero</option>
                <option value="Supervisor de Turno">Supervisor de Turno</option>
                <option value="Encargado de Almacén">Encargado de Almacén</option>
                <option value="Chofer">Chofer</option>
                <option value="Repartidor Delivery">Repartidor Delivery</option>
                <option value="Asesor">Asesor</option>
                <option value="Gerente de Tienda">Gerente de Tienda</option>
                <option value="Contador">Contador</option>
                <option value="Seguridad">Seguridad</option>
              </select>
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="emp_tipo_documento" class="form-label">Tipo de Documento *</label>
              <select id="emp_tipo_documento" name="tipo_documento" class="form-control"
                onchange="aplicarMascaraDocumento()">
                <option value="CEDULA">Cédula Dominicana</option>
                <option value="PASAPORTE">Pasaporte Extranjero</option>
              </select>
            </div>
            <div class="form-group">
              <label for="emp_documento_identidad" class="form-label">Número de Documento *</label>
              <input type="text" id="emp_documento_identidad" name="documento_identidad" class="form-control" required
                placeholder="000-0000000-0"
                onkeydown="if(document.getElementById('emp_tipo_documento').value === 'CEDULA' && !['Backspace','Delete','Tab','Escape','Enter','ArrowLeft','ArrowRight','Home','End'].includes(event.key) && !event.ctrlKey && !event.metaKey && !/^[0-9]$/.test(event.key)) { event.preventDefault(); return false; }"
                oninput="formatearDocumento(this); verificarTerceroLive(this.value);" />
              <small id="feedbackTercero"
                style="display: none; color: var(--accent-gold); font-size: 0.76rem; margin-top: 3px; font-weight: 600;"></small>
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="emp_nombre_razon_social" class="form-label">Nombre Completo *</label>
              <input type="text" id="emp_nombre_razon_social" name="nombre_razon_social" class="form-control" required
                placeholder="Ej. Juan Carlos Pérez Morales" onblur="verificarTerceroPorNombre(this.value)" />
            </div>
            <div class="form-group">
              <label for="emp_fecha_nacimiento" class="form-label">Fecha de Nacimiento (&ge; 18 años) *</label>
              <input type="date" id="emp_fecha_nacimiento" name="fecha_nacimiento" class="form-control"
                max="<?= date('Y-m-d', strtotime('-18 years')) ?>" required />
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="emp_telefono_principal" class="form-label" id="lblEmpTelefono">Teléfono Móvil</label>
              <input type="text" id="emp_telefono_principal" name="telefono_principal" class="form-control"
                placeholder="(809) 000-0000" maxlength="14" inputmode="numeric"
                onkeydown="if(!['Backspace','Delete','Tab','Escape','Enter','ArrowLeft','ArrowRight','Home','End'].includes(event.key) && !event.ctrlKey && !event.metaKey && !/^[0-9]$/.test(event.key)) { event.preventDefault(); return false; }"
                oninput="formatearTelefono(this)" />
            </div>
            <div class="form-group">
              <label for="emp_email" class="form-label">Correo Electrónico</label>
              <input type="email" id="emp_email" name="email" class="form-control"
                placeholder="empleado@houseandice.do" />
            </div>
          </div>

          <div class="form-row-2">
            <div class="form-group">
              <label for="emp_fecha_ingreso" class="form-label">Fecha de Ingreso *</label>
              <input type="date" id="emp_fecha_ingreso" name="fecha_ingreso" class="form-control" required
                value="<?= date('Y-m-d') ?>" />
            </div>
            <div class="form-group">
              <label for="emp_estado_laboral" class="form-label">Estado Laboral *</label>
              <select id="emp_estado_laboral" name="estado_laboral" class="form-control" required>
                <option value="ACTIVO">ACTIVO</option>
                <option value="VACACIONES">VACACIONES</option>
                <option value="SUSPENDIDO">SUSPENDIDO</option>
                <option value="INACTIVO">INACTIVO</option>
              </select>
            </div>
          </div>
        </div>

        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" onclick="cerrarModalEmpleado()">Cancelar</button>
          <button type="submit" class="btn btn-gold" id="btnGuardarEmpleado">Guardar Empleado</button>
        </div>
      </form>
    </div>
  </div>

  <!-- TOAST DE NOTIFICACIONES -->
  <div id="toast" class="toast"></div>

  <script src="personal.js?v=<?= time() ?>"></script>
</body>

</html>
