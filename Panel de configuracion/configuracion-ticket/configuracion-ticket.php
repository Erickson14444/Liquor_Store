<?php
/**
 * ============================================================================
 * Panel de Configuración • Configuración y Diseño de Ticket Térmico 80mm
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/ticket_config_helper.php';

$puedeConfig = function_exists('usuarioPuedeAccederConfigTicket')
  ? usuarioPuedeAccederConfigTicket()
  : (function_exists('usuarioEsAdministrador') && usuarioEsAdministrador());

if (!$puedeConfig) {
  header('Location: ../../Login y Menu/menu.php');
  exit;
}

$cfg = obtenerConfiguracionTicket();
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Configuración de Ticket • House &amp; Ice</title>
  <link rel="stylesheet" href="../styles.css?v=12" />
  <style>
    .ticket-cfg-grid {
      display: grid;
      grid-template-columns: minmax(0, 1.35fr) minmax(300px, 380px);
      gap: 20px;
      align-items: start;
    }

    @media (max-width: 1024px) {
      .ticket-cfg-grid {
        grid-template-columns: 1fr;
      }
    }

    .cfg-section-card {
      background: #ffffff;
      border: 1px solid #e6dbc9;
      border-radius: 12px;
      padding: 20px 22px;
      margin-bottom: 18px;
      box-shadow: 0 2px 10px rgba(34, 24, 15, 0.04);
    }

    .cfg-section-card .form-group {
      margin-bottom: 14px;
    }

    .cfg-section-card .form-group:last-child {
      margin-bottom: 0;
    }

    .cfg-section-card .form-label {
      display: block;
      margin-bottom: 6px;
      font-size: 0.74rem;
      font-weight: 700;
      letter-spacing: 0.04em;
      color: #6b5b4d;
    }

    .cfg-subdivider {
      border: 0;
      border-top: 1px dashed #e6dac6;
      margin: 16px 0 14px;
    }

    .cfg-textarea {
      width: 100%;
      box-sizing: border-box;
      padding: 10px 12px;
      border-radius: 8px;
      border: 1.5px solid #dfd2bc;
      background: #fffdf9;
      color: #2b1d12;
      font-family: "Courier New", Courier, monospace;
      font-size: 0.85rem;
      line-height: 1.55;
      resize: vertical;
      min-height: 104px;
    }

    .cfg-textarea:focus {
      outline: none;
      border-color: #a66c27;
      background: #ffffff;
      box-shadow: 0 0 0 3px rgba(166, 108, 39, 0.14);
    }

    .cfg-help-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      gap: 8px;
      margin-top: 6px;
      font-size: 0.75rem;
      color: #7c6c5e;
      flex-wrap: wrap;
    }

    .cfg-section-title {
      font-size: 0.96rem;
      font-weight: 800;
      color: #2b1d12;
      margin: 0 0 4px 0;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .cfg-section-desc {
      font-size: 0.8rem;
      color: #7c6c5e;
      margin: 0 0 14px 0;
    }

    .switch-grid {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      gap: 10px;
    }

    @media (max-width: 600px) {
      .switch-grid {
        grid-template-columns: 1fr;
      }
    }

    .switch-item {
      display: flex;
      flex-direction: column;
      gap: 8px;
      background: #fcf9f4;
      border: 1px solid #e9decb;
      border-radius: 9px;
      padding: 10px 12px;
      user-select: none;
    }

    .switch-item-top {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      cursor: pointer;
    }

    .switch-item-top span {
      font-size: 0.84rem;
      font-weight: 600;
      color: #362619;
    }

    .switch-item-top input[type="checkbox"] {
      width: 18px;
      height: 18px;
      accent-color: #a66c27;
      cursor: pointer;
      flex-shrink: 0;
    }

    .switch-label-input {
      width: 100%;
      box-sizing: border-box;
      height: 32px;
      padding: 0 9px;
      border-radius: 6px;
      border: 1px solid #dfd2bc;
      background: #ffffff;
      color: #2b1d12;
      font-size: 0.8rem;
      font-weight: 600;
      font-family: inherit;
    }

    .switch-label-input:focus {
      outline: none;
      border-color: #a66c27;
      box-shadow: 0 0 0 2px rgba(166, 108, 39, 0.14);
    }

    /* Vista previa de ticket térmico 80mm */
    .preview-sticky {
      position: sticky;
      top: 76px;
    }

    .preview-card-wrap {
      background: #f3ece0;
      border: 1px solid #dfd0b8;
      border-radius: 14px;
      padding: 16px;
      display: flex;
      flex-direction: column;
      align-items: center;
    }

    .preview-label {
      font-size: 0.76rem;
      font-weight: 800;
      color: #794e1c;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      margin-bottom: 12px;
    }

    .ticket-paper {
      width: 100%;
      max-width: 318px;
      background: #ffffff;
      color: #151515;
      font-family: "Courier New", Courier, monospace;
      font-size: 11px;
      line-height: 1.38;
      padding: 18px 14px 20px;
      border-radius: 4px;
      box-shadow: 0 10px 28px rgba(0, 0, 0, 0.14);
      border-top: 3px dashed #d6c8b2;
      border-bottom: 3px dashed #d6c8b2;
      box-sizing: border-box;
    }

    .tk-center {
      text-align: center;
    }

    .tk-bold {
      font-weight: 700;
    }

    .tk-hr {
      border: 0;
      border-top: 1px dashed #666;
      margin: 7px 0;
    }

    .tk-hr-solid {
      border: 0;
      border-top: 1px solid #333;
      margin: 4px 0 6px;
    }

    .tk-row {
      display: flex;
      justify-content: space-between;
      gap: 6px;
    }

    .tk-cols {
      display: grid;
      grid-template-columns: 36px 1fr 1fr 1fr;
      gap: 4px;
      text-align: right;
    }

    .tk-cols span:first-child {
      text-align: left;
    }

    .tk-muted {
      color: #555;
      font-size: 10px;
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
          <h1 class="page-title">Configuración de Ticket Térmico (80mm)</h1>
          <p class="page-subtitle">
            Personaliza el encabezado, las columnas del detalle, la política de devoluciones B04 y el pie del comprobante
          </p>
        </div>
        <div style="display: flex; gap: 10px; flex-wrap: wrap;">
          <button type="button" class="btn btn-secondary" onclick="restaurarDefaults()">
            ↺ Restaurar Predeterminados
          </button>
          <button type="submit" form="formConfigTicket" class="btn btn-gold" id="btnGuardarTicketCfg">
            💾 Guardar Configuración
          </button>
        </div>
      </div>

      <div class="ticket-cfg-grid">
        <!-- COLUMNA IZQUIERDA: FORMULARIO -->
        <form id="formConfigTicket" onsubmit="guardarConfigTicket(event)">
          <!-- SECCIÓN A: ENCABEZADO -->
          <div class="cfg-section-card">
            <h2 class="cfg-section-title">🏪 Sección A — Datos del Encabezado</h2>
            <p class="cfg-section-desc">Información institucional que aparece en la parte superior del ticket.</p>

            <div class="form-group">
              <label class="form-label" for="nombre_negocio">NOMBRE DEL NEGOCIO *</label>
              <input type="text" id="nombre_negocio" name="nombre_negocio" class="form-control" maxlength="60"
                value="<?= htmlspecialchars($cfg['nombre_negocio']) ?>" required oninput="actualizarVistaPrevia()" />
            </div>

            <div class="form-row" style="display: grid; grid-template-columns: 1fr 1.5fr; gap: 12px;">
              <div class="form-group">
                <label class="form-label" for="rnc_negocio">RNC</label>
                <input type="text" id="rnc_negocio" name="rnc_negocio" class="form-control" maxlength="30"
                  value="<?= htmlspecialchars($cfg['rnc_negocio']) ?>" oninput="actualizarVistaPrevia()" />
              </div>
              <div class="form-group">
                <label class="form-label" for="direccion_telefono">DIRECCIÓN Y TELÉFONO</label>
                <input type="text" id="direccion_telefono" name="direccion_telefono" class="form-control" maxlength="80"
                  value="<?= htmlspecialchars($cfg['direccion_telefono']) ?>" oninput="actualizarVistaPrevia()" />
              </div>
            </div>
          </div>

          <!-- SECCIÓN B: COLUMNAS VISIBLES -->
          <div class="cfg-section-card">
            <h2 class="cfg-section-title">📊 Sección B — Columnas del Detalle y Totales</h2>
            <p class="cfg-section-desc">Activa o desactiva las columnas visibles para cada producto en el ticket de 80mm.</p>

            <div class="switch-grid">
              <div class="switch-item">
                <label class="switch-item-top">
                  <span>Mostrar Cantidad</span>
                  <input type="checkbox" id="mostrar_cantidad" name="mostrar_cantidad"
                    <?= !empty($cfg['mostrar_cantidad']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <input type="text" id="etiqueta_cantidad" name="etiqueta_cantidad" class="switch-label-input"
                  maxlength="10" placeholder="Ej. CANT" value="<?= htmlspecialchars($cfg['etiqueta_cantidad']) ?>"
                  oninput="actualizarVistaPrevia()" title="Nombre impreso en el ticket para Cantidad" />
              </div>

              <div class="switch-item">
                <label class="switch-item-top">
                  <span>Mostrar Precio Unitario</span>
                  <input type="checkbox" id="mostrar_precio_unit" name="mostrar_precio_unit"
                    <?= !empty($cfg['mostrar_precio_unit']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <input type="text" id="etiqueta_precio_unit" name="etiqueta_precio_unit" class="switch-label-input"
                  maxlength="10" placeholder="Ej. P.UNIT" value="<?= htmlspecialchars($cfg['etiqueta_precio_unit']) ?>"
                  oninput="actualizarVistaPrevia()" title="Nombre impreso en el ticket para Precio Unitario" />
              </div>

              <div class="switch-item">
                <label class="switch-item-top">
                  <span>Mostrar Impuesto por línea</span>
                  <input type="checkbox" id="mostrar_itbis_linea" name="mostrar_itbis_linea"
                    <?= !empty($cfg['mostrar_itbis_linea']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <input type="text" id="etiqueta_itbis" name="etiqueta_itbis" class="switch-label-input"
                  maxlength="10" placeholder="Ej. ITBIS / IVA" value="<?= htmlspecialchars($cfg['etiqueta_itbis']) ?>"
                  oninput="actualizarVistaPrevia()" title="Nombre impreso en el ticket para el Impuesto (ej. ITBIS, IVA, IMP.)" />
              </div>

              <div class="switch-item">
                <label class="switch-item-top">
                  <span>Mostrar Importe por línea</span>
                  <input type="checkbox" id="mostrar_importe" name="mostrar_importe"
                    <?= !empty($cfg['mostrar_importe']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <input type="text" id="etiqueta_importe" name="etiqueta_importe" class="switch-label-input"
                  maxlength="12" placeholder="Ej. IMPORTE / TOTAL" value="<?= htmlspecialchars($cfg['etiqueta_importe']) ?>"
                  oninput="actualizarVistaPrevia()" title="Nombre impreso en el ticket para Importe" />
              </div>

              <div class="switch-item">
                <label class="switch-item-top">
                  <span>Desglose de Impuestos en totales</span>
                  <input type="checkbox" id="mostrar_desglose_imp" name="mostrar_desglose_imp"
                    <?= !empty($cfg['mostrar_desglose_imp']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <input type="text" id="etiqueta_desglose_imp" name="etiqueta_desglose_imp" class="switch-label-input"
                  maxlength="30" placeholder="Ej. IMPUESTOS (ITBIS/ISC):" value="<?= htmlspecialchars($cfg['etiqueta_desglose_imp']) ?>"
                  oninput="actualizarVistaPrevia()" title="Texto impreso en el resumen de impuestos" />
              </div>

              <div class="switch-item" style="justify-content: center;">
                <label class="switch-item-top">
                  <span>Mostrar Política de Devoluciones B04</span>
                  <input type="checkbox" id="mostrar_politica_b04" name="mostrar_politica_b04"
                    <?= !empty($cfg['mostrar_politica_b04']) ? 'checked' : '' ?> onchange="actualizarVistaPrevia()" />
                </label>
                <div style="font-size: 0.74rem; color: #7c6c5e;">Edita los textos en la Sección C</div>
              </div>
            </div>
          </div>

          <!-- SECCIÓN C: POLÍTICA DE DEVOLUCIONES B04 Y PIE -->
          <?php
            $lineasPolInit = array_values(array_filter([
              trim((string) ($cfg['linea_politica_1'] ?? '')),
              trim((string) ($cfg['linea_politica_2'] ?? '')),
              trim((string) ($cfg['linea_politica_3'] ?? '')),
              trim((string) ($cfg['linea_politica_4'] ?? '')),
            ], static fn($v) => $v !== ''));
            $textoPoliticaInit = implode("\n", $lineasPolInit);
          ?>
          <div class="cfg-section-card">
            <h2 class="cfg-section-title">📜 Sección C — Política de Devoluciones (B04) y Pie</h2>
            <p class="cfg-section-desc">Define el plazo, las condiciones legales de devolución y los mensajes finales del ticket.</p>

            <div class="form-group">
              <label class="form-label" for="titulo_politica">TÍTULO DE POLÍTICA</label>
              <input type="text" id="titulo_politica" name="titulo_politica" class="form-control" maxlength="50"
                value="<?= htmlspecialchars($cfg['titulo_politica']) ?>" oninput="actualizarVistaPrevia()" />
            </div>

            <div class="form-group">
              <label class="form-label" for="texto_politica_b04">CONDICIONES DE DEVOLUCIÓN (1 LÍNEA POR RENGLÓN, MÁX. 4 LÍNEAS)</label>
              <textarea id="texto_politica_b04" class="cfg-textarea" rows="4"
                placeholder="Ej.&#10;Devoluciones hasta 15 dias con factura original.&#10;Se emite Nota de Credito B04 (saldo valido 15 dias).&#10;No se aceptan articulos abiertos, rotos o danados.&#10;El producto debe estar sellado y en buen estado."
                oninput="actualizarVistaPrevia()"><?= htmlspecialchars($textoPoliticaInit) ?></textarea>
              <div class="cfg-help-row">
                <span>💡 Escribe hasta 4 líneas (máx. 56 caracteres por renglón para papel 80mm).</span>
                <span id="contadorLineasPolitica" style="font-weight: 700; color: #794e1c;">4 / 4 líneas</span>
              </div>
            </div>

            <hr class="cfg-subdivider" />

            <div class="form-row" style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="mensaje_verificacion">MENSAJE DE VERIFICACIÓN</label>
                <input type="text" id="mensaje_verificacion" name="mensaje_verificacion" class="form-control" maxlength="56"
                  value="<?= htmlspecialchars($cfg['mensaje_verificacion']) ?>" oninput="actualizarVistaPrevia()" />
              </div>
              <div class="form-group" style="margin-bottom: 0;">
                <label class="form-label" for="mensaje_despedida">MENSAJE FINAL DE DESPEDIDA</label>
                <input type="text" id="mensaje_despedida" name="mensaje_despedida" class="form-control" maxlength="56"
                  value="<?= htmlspecialchars($cfg['mensaje_despedida']) ?>" oninput="actualizarVistaPrevia()" />
              </div>
            </div>
          </div>
        </form>

        <!-- COLUMNA DERECHA: SECCIÓN D — VISTA PREVIA EN VIVO -->
        <div class="preview-sticky">
          <div class="preview-card-wrap">
            <div class="preview-label">🧾 Vista Previa en Vivo (Papel 80mm)</div>
            <div class="ticket-paper" id="ticketPreviewBox"></div>
          </div>
        </div>
      </div>
    </main>
  </div>

  <script src="configuracion-ticket.js?v=<?= time() ?>"></script>
</body>

</html>
