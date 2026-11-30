<?php
/**
 * ============================================================================
 * Módulo 6: Gestión de Promociones • Cupones & Descuentos
 * Ubicación: c:\xampp\htdocs\Liquor_Store\Gestion de Promociones\cupones.php
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: promociones.cupones_descuento, promociones.promociones_campanas, ventas.facturas
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

$cupones = [];
$campanas = [];
$descuentosEnCurso = [];

if ($pdo) {
  try {
    // 1. Auto-mantenimiento preventivo de estados vencidos
    $pdo->exec("UPDATE promociones.cupones_descuento SET estado = 'VENCIDO' WHERE estado = 'DISPONIBLE' AND fecha_vencimiento < CURRENT_DATE");

    // 2. Consulta maestra de cupones con trazabilidad forense
    $stmtCupones = $pdo->query("
            SELECT c.id,
                   c.codigo_cupon,
                   c.promocion_id,
                   c.factura_origen_id,
                   c.factura_canje_id,
                   c.cliente_id,
                   c.monto_credito,
                   c.fecha_vencimiento,
                   c.estado,
                   TO_CHAR(c.fecha_vencimiento, 'DD/MM/YYYY') AS fecha_vencimiento_fmt,
                   (c.fecha_vencimiento - CURRENT_DATE) AS dias_restantes,
                   COALESCE(camp.nombre_promocion, 'Campaña Promocional') AS campana_nombre,
                   camp.tipo_promocion,
                   fo.numero_factura AS factura_origen_numero,
                   fo.ncf AS factura_origen_ncf,
                   TO_CHAR(fo.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS factura_origen_fecha,
                   fc.numero_factura AS factura_canje_numero,
                   fc.ncf AS factura_canje_ncf,
                   TO_CHAR(fc.fecha_emision, 'DD/MM/YYYY HH12:MI AM') AS factura_canje_fecha,
                   cl.codigo_cliente,
                   p.nombre_razon_social AS cliente_nombre,
                   p.documento_identidad AS cliente_documento,
                   p.telefono_principal AS cliente_telefono,
                   p.email AS cliente_email
            FROM promociones.cupones_descuento c
            LEFT JOIN promociones.promociones_campanas camp ON c.promocion_id = camp.id
            LEFT JOIN ventas.facturas fo ON c.factura_origen_id = fo.id
            LEFT JOIN ventas.facturas fc ON c.factura_canje_id = fc.id
            LEFT JOIN identidad.clientes cl ON c.cliente_id = cl.persona_id
            LEFT JOIN identidad.personas p ON cl.persona_id = p.persona_id
            ORDER BY c.fecha_vencimiento ASC, c.id DESC
        ");
    $cupones = $stmtCupones->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // 3. Catálogo de campañas para select de filtros
    $campanas = $pdo->query("
            SELECT id, nombre_promocion, tipo_promocion, estado
            FROM promociones.promociones_campanas
            ORDER BY (CASE WHEN estado = 'ACTIVA' THEN 1 ELSE 2 END), id DESC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];

    // 4. Auditoría de Descuentos & Promociones en curso
    $stmtDescuentos = $pdo->query("
            SELECT pc.id,
                   pc.nombre_promocion,
                   pc.tipo_promocion,
                   pc.fecha_inicio,
                   pc.fecha_fin,
                   pc.monto_minimo_factura,
                   pc.estado,
                   TO_CHAR(pc.fecha_inicio, 'DD/MM/YYYY') AS fecha_inicio_fmt,
                   TO_CHAR(pc.fecha_fin, 'DD/MM/YYYY') AS fecha_fin_fmt,
                   COALESCE((
                       SELECT STRING_AGG(DISTINCT
                           CASE
                               WHEN pd.beneficio_porcentaje > 0 THEN pd.beneficio_porcentaje::text || '% desc.'
                               WHEN pd.beneficio_monto_fijo > 0 THEN 'RD$ ' || pd.beneficio_monto_fijo::text || ' desc.'
                               ELSE 'Combo / Regalo'
                           END, ', ')
                       FROM promociones.promociones_detalles pd
                       WHERE pd.promocion_id = pc.id
                   ), 'Descuento general') AS regla_beneficio
            FROM promociones.promociones_campanas pc
            ORDER BY (CASE WHEN pc.estado = 'ACTIVA' THEN 1 ELSE 2 END), pc.fecha_inicio DESC, pc.id DESC
        ");
    $descuentosEnCurso = $stmtDescuentos->fetchAll(PDO::FETCH_ASSOC) ?: [];

  } catch (Throwable $e) {
    $errorCarga = $e->getMessage();
  }
}

$msg = $_GET['msg'] ?? '';
$tipoMsg = $_GET['tipo'] ?? 'exito';
?>
<!DOCTYPE html>
<html lang="es">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>House &amp; Ice • Gestión de Cupones &amp; Descuentos</title>
  <link rel="stylesheet" href="../styles.css?v=20" />
  <link rel="stylesheet" href="styles.css?v=1" />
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
        <div class="user-avatar"><?= htmlspecialchars($sesionAvatarInitials ?? 'AD') ?></div>
        <div class="user-info-col">
          <div class="user-name"><?= htmlspecialchars($sesionNombreCompleto ?? 'Administrador') ?></div>
          <div class="user-sub-line">
            <span class="user-role-text"><?= htmlspecialchars($sesionRol ?? 'Administrador') ?></span>
            <span class="user-bullet">•</span>
            <?= renderizarPillCajaTopbar() ?>
          </div>
        </div>
      </div>
    </div>
  </header>

  <div class="app-container">
    <!-- MENÚ LATERAL UNIFICADO -->
    <?php include __DIR__ . '/../../sidebar.php'; ?>

    <!-- CONTENIDO PRINCIPAL -->
    <main class="main-content">

      <!-- MENSAJE DE RETROALIMENTACIÓN -->
      <?php if (!empty($msg)): ?>
        <div
          style="margin-bottom: 16px; padding: 12px 18px; border-radius: 8px; font-weight: 500; font-size: 0.9rem; <?= ($tipoMsg === 'exito') ? 'background: #e8f5e9; color: #2e7d32; border: 1px solid #a5d6a7;' : 'background: #ffebee; color: #c62828; border: 1px solid #ef9a9a;' ?>">
          <?= htmlspecialchars($msg) ?>
        </div>
      <?php endif; ?>

      <!-- ENCABEZADO DE PÁGINA -->
      <div class="page-header">
        <div>
          <h1 class="page-title">Gestión de Cupones &amp; Descuentos</h1>
          <p class="page-subtitle">Consulta, auditoría, trazabilidad y control de vigencia de cupones promocionales
            generados en facturación (Módulo 6: Promociones)</p>
        </div>

        <div style="display: flex; gap: 10px; align-items: center;">
          <a href="../promociones/promociones.php" class="btn btn-gold" style="text-decoration: none;">
            🎁 Reglas y Campañas
          </a>
        </div>
      </div>

      <!-- TARJETAS DINÁMICAS KPI (CLICKEABLES PARA FILTRAR) -->
      <div class="kpi-grid-cupones">
        <div class="kpi-card-cupon active-kpi" id="kpiCardTodos" onclick="seleccionarFiltroKpi('TODOS')">
          <div>
            <div class="kpi-lbl-cupon">Total Cupones</div>
            <div class="kpi-val-cupon" id="kpiValTotal">0</div>
            <div class="kpi-sub-cupon" id="kpiSubTotal">RD$ 0.00 emitidos</div>
          </div>
          <span style="font-size: 1.7rem;">🏷️</span>
        </div>

        <div class="kpi-card-cupon" id="kpiCardDisponibles" onclick="seleccionarFiltroKpi('DISPONIBLE')">
          <div>
            <div class="kpi-lbl-cupon" style="color: #2e7d32;">Disponibles (Activos)</div>
            <div class="kpi-val-cupon" style="color: #2e7d32;" id="kpiValDisponibles">0</div>
            <div class="kpi-sub-cupon" id="kpiSubDisponibles">RD$ 0.00 en crédito</div>
          </div>
          <span style="font-size: 1.7rem;">🟢</span>
        </div>

        <div class="kpi-card-cupon" id="kpiCardPorVencer" onclick="seleccionarFiltroKpi('POR_VENCER')">
          <div>
            <div class="kpi-lbl-cupon" style="color: #b25e09;">Alerta Por Vencer (&le; 7d)</div>
            <div class="kpi-val-cupon" style="color: #b25e09;" id="kpiValPorVencer">0</div>
            <div class="kpi-sub-cupon" id="kpiSubPorVencer">RD$ 0.00 por caducar</div>
          </div>
          <span style="font-size: 1.7rem;">🟠</span>
        </div>

        <div class="kpi-card-cupon" id="kpiCardUsados" onclick="seleccionarFiltroKpi('USADO')">
          <div>
            <div class="kpi-lbl-cupon" style="color: #1565c0;">Canjeados (Usados)</div>
            <div class="kpi-val-cupon" style="color: #1565c0;" id="kpiValUsados">0</div>
            <div class="kpi-sub-cupon" id="kpiSubUsados">RD$ 0.00 redimidos</div>
          </div>
          <span style="font-size: 1.7rem;">🔵</span>
        </div>

        <div class="kpi-card-cupon" id="kpiCardVencidos" onclick="seleccionarFiltroKpi('VENCIDO_ANULADO')">
          <div>
            <div class="kpi-lbl-cupon" style="color: #c62828;">Vencidos / Anulados</div>
            <div class="kpi-val-cupon" style="color: #c62828;" id="kpiValVencidos">0</div>
            <div class="kpi-sub-cupon" id="kpiSubVencidos">Caducados o cancelados</div>
          </div>
          <span style="font-size: 1.7rem;">🔴</span>
        </div>
      </div>

      <!-- BARRA DE FILTROS EN TIEMPO REAL -->
      <div class="cupon-toolbar">
        <div style="display: flex; gap: 10px; flex-wrap: wrap; align-items: center; flex: 1;">
          <div class="search-box" style="min-width: 250px; flex: 1;">
            <span class="search-icon">🔍</span>
            <input type="text" id="buscadorCupones"
              placeholder="Buscar por código (CUP-...), cliente, factura o campaña..." oninput="renderizarCupones()" />
          </div>

          <select id="filtroEstado" class="form-control" style="width: 170px; height: 38px;"
            onchange="cambioSelectEstado()">
            <option value="">📋 Todos los Estados</option>
            <option value="DISPONIBLE">🟢 Disponibles</option>
            <option value="POR_VENCER">🟠 Por Vencer (&le; 7 días)</option>
            <option value="USADO">🔵 Canjeados (Usados)</option>
            <option value="VENCIDO">🔴 Vencidos</option>
            <option value="ANULADO">⚪ Anulados</option>
          </select>

          <select id="filtroCampana" class="form-control" style="width: 200px; height: 38px;"
            onchange="renderizarCupones()">
            <option value="">🎁 Todas las Campañas</option>
            <?php foreach ($campanas as $camp): ?>
              <option value="<?= htmlspecialchars((string) $camp['id']) ?>">
                <?= htmlspecialchars($camp['nombre_promocion']) ?>
              </option>
            <?php endforeach; ?>
          </select>

          <select id="ordenarPor" class="form-control" style="width: 180px; height: 38px;"
            onchange="renderizarCupones()">
            <option value="vencimiento_asc">⏳ Vencimiento: Próximos</option>
            <option value="vencimiento_desc">⌛ Vencimiento: Lejanos</option>
            <option value="monto_desc">💰 Monto: Mayor a Menor</option>
            <option value="monto_asc">💵 Monto: Menor a Mayor</option>
            <option value="id_desc">🆕 Registro: Más Recientes</option>
          </select>
        </div>

        <button type="button" class="btn btn-beige" onclick="restablecerFiltros()"
          title="Limpiar todos los filtros aplicados">
          🔄 Restablecer
        </button>
      </div>

      <!-- PESTAÑAS DE VISTA Y AUDITORÍA (2 PESTAÑAS PRINCIPALES) -->
      <div
        style="display: flex; gap: 8px; margin-bottom: 14px; border-bottom: 2px solid #e7dcc8; padding-bottom: 2px; flex-wrap: wrap;">
        <button type="button" class="btn btn-secondary" id="tabBtnAuditCupones"
          onclick="cambiarVistaAuditoria('CUPONES', this)"
          style="padding: 8px 18px; font-weight: 700; border-radius: 8px 8px 0 0; background: #ffffff; color: var(--text-dark); border: 1.5px solid #d4c1a7; border-bottom: none; cursor: pointer;">
          <span>🎟️</span> Cupones de Descuento
        </button>
        <button type="button" class="btn btn-secondary" id="tabBtnAuditDescuentos"
          onclick="cambiarVistaAuditoria('DESCUENTOS', this)"
          style="padding: 8px 18px; font-weight: 700; border-radius: 8px 8px 0 0; background: #fbf9f5; color: var(--text-muted); border: 1px solid var(--border-light); border-bottom: none; cursor: pointer;">
          <span>🏷️</span> Promociones &amp; Descuentos en Curso (<?= count($descuentosEnCurso) ?>)
        </button>
      </div>

      <!-- TABLA DE AUDITORÍA Y TRAZABILIDAD (CUPONES) -->
      <div class="table-card" id="contenedorTablaCupones">
        <div class="table-card-top">
          <div class="table-card-info">
            <h2 class="table-card-title" id="tituloTablaAuditoria">Matriz de Cupones Emitidos</h2>
            <span class="badge-count" id="badgeContadorCupones"><?= count($cupones) ?> registros</span>
          </div>
          <div style="font-size: 0.8rem; color: #8a7b70;" id="subtituloTablaAuditoria">
            Mostrando trazabilidad de emisión automática y canje en facturación
          </div>
        </div>

        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th style="min-width: 140px;">Código / Campaña</th>
                <th style="min-width: 170px;">Cliente Titular</th>
                <th style="min-width: 110px;">Crédito</th>
                <th style="min-width: 120px;">Factura Origen</th>
                <th style="min-width: 130px;">Vigencia / Plazo</th>
                <th class="text-center" style="min-width: 110px;">Estado</th>
                <th style="min-width: 120px;">Canje en Caja</th>
                <th class="text-right" style="min-width: 120px; padding-right: 18px;">Acciones</th>
              </tr>
            </thead>
            <tbody id="tablaCuponesBody">
              <!-- Renderizado dinámico vía JavaScript -->
            </tbody>
          </table>
        </div>
      </div>

      <!-- TABLA DE AUDITORÍA DE DESCUENTOS Y PROMOCIONES EN CURSO -->
      <div class="table-card" id="contenedorTablaDescuentos" style="display: none;">
        <div class="table-card-top">
          <div class="table-card-info">
            <h2 class="table-card-title">Auditoría de Descuentos &amp; Promociones Activas</h2>
            <span class="badge-count"><?= count($descuentosEnCurso) ?> campañas registradas</span>
          </div>
          <div style="font-size: 0.8rem; color: #8a7b70;">
            Políticas comerciales vigentes aplicables en facturación POS y ventas
          </div>
        </div>

        <div class="table-wrapper">
          <table class="data-table">
            <thead>
              <tr>
                <th style="min-width: 200px;">Nombre de la Campaña / Promoción</th>
                <th style="min-width: 140px;">Tipo de Descuento</th>
                <th style="min-width: 180px;">Regla / Beneficio Aplicado</th>
                <th class="text-right" style="min-width: 130px;">Monto Mínimo</th>
                <th class="text-center" style="min-width: 180px;">Período de Vigencia</th>
                <th class="text-center" style="min-width: 100px;">Estado</th>
                <th class="text-center" style="min-width: 110px;">Acción</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($descuentosEnCurso)): ?>
                <tr>
                  <td colspan="7" class="text-center" style="padding: 30px; color: var(--text-muted);">
                    No se han configurado promociones o campañas en curso.
                  </td>
                </tr>
              <?php else: ?>
                <?php foreach ($descuentosEnCurso as $desc): ?>
                  <tr>
                    <td>
                      <strong
                        style="color: var(--text-dark); font-size: 0.90rem;"><?= htmlspecialchars($desc['nombre_promocion']) ?></strong>
                    </td>
                    <td>
                      <span class="badge-status status-usado" style="font-size: 0.72rem;">
                        <?= htmlspecialchars($desc['tipo_promocion']) ?>
                      </span>
                    </td>
                    <td style="font-size: 0.84rem; color: #5a4b3d;">
                      <?= htmlspecialchars($desc['regla_beneficio']) ?>
                    </td>
                    <td class="text-right" style="font-family: monospace; font-weight: 700;">
                      RD$ <?= number_format((float) $desc['monto_minimo_factura'], 2) ?>
                    </td>
                    <td class="text-center" style="font-size: 0.82rem;">
                      <span style="color: #2e7d52;"><?= htmlspecialchars($desc['fecha_inicio_fmt']) ?></span>
                      al
                      <span style="color: #b78103;"><?= htmlspecialchars($desc['fecha_fin_fmt'] ?: 'Sin término') ?></span>
                    </td>
                    <td class="text-center">
                      <?php if ($desc['estado'] === 'ACTIVA'): ?>
                        <span class="badge-status status-disponible">● ACTIVA</span>
                      <?php else: ?>
                        <span class="badge-status status-anulado">INACTIVA</span>
                      <?php endif; ?>
                    </td>
                    <td class="text-center">
                      <a href="../promociones/promociones.php" class="btn btn-action-cupon btn-view" style="text-decoration: none;">
                        ⚙️ Reglas
                      </a>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

    </main>
  </div>

  <!-- ======================================================================== -->
  <!-- MODAL 1: DETALLE Y TRAZABILIDAD COMPLETA DEL CUPÓN                      -->
  <!-- ======================================================================== -->
  <div id="modalDetalle" class="modal-backdrop" style="display: none;">
    <div class="modal-content" style="max-width: 540px;">
      <div class="modal-header">
        <div>
          <h3 class="modal-title">Ficha Técnica del Cupón</h3>
          <p class="modal-subtitle">Detalle forense de origen, cliente y canje en facturación</p>
        </div>
        <button type="button" class="btn-close" onclick="cerrarModalDetalle()">&times;</button>
      </div>

      <div class="modal-body" style="display: flex; flex-direction: column; gap: 14px;">
        <div
          style="background: #fcf9f3; border: 1px dashed #d8b888; border-radius: 8px; padding: 14px; text-align: center;">
          <div style="font-size: 0.76rem; font-weight: 700; color: #8a7b70; text-transform: uppercase;">Código de Cupón
          </div>
          <div id="detCodigoCupon"
            style="font-size: 1.6rem; font-weight: 900; font-family: monospace; color: #794a15; margin: 4px 0;">—</div>
          <div id="detMontoCredito" style="font-size: 1.3rem; font-weight: 800; color: #211813;">RD$ 0.00</div>
          <div style="margin-top: 6px;">
            <span id="detEstado" class="badge-status status-disponible">DISPONIBLE</span>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; font-size: 0.85rem;">
          <div>
            <div style="font-size: 0.74rem; color: #8a7b70; font-weight: 700;">CAMPAÑA ORIGEN</div>
            <div id="detCampana" style="font-weight: 600; color: #211813; margin-top: 2px;">—</div>
          </div>
          <div>
            <div style="font-size: 0.74rem; color: #8a7b70; font-weight: 700;">FECHA VENCIMIENTO</div>
            <div id="detVencimiento" style="font-weight: 600; color: #211813; margin-top: 2px;">—</div>
            <div id="detDiasRestantes" style="font-size: 0.74rem; color: #a66e2e;">—</div>
          </div>
          <div style="grid-column: span 2;">
            <div style="font-size: 0.74rem; color: #8a7b70; font-weight: 700;">CLIENTE ASIGNADO</div>
            <div id="detCliente" style="font-weight: 600; color: #211813; margin-top: 2px;">—</div>
            <div id="detClienteTel" style="font-size: 0.74rem; color: #8a7b70;">—</div>
          </div>
          <div style="grid-column: span 2;">
            <div style="font-size: 0.74rem; color: #8a7b70; font-weight: 700;">FACTURA DE EMISIÓN (ORIGEN)</div>
            <div id="detFacturaOrigen" style="font-weight: 600; color: #211813; margin-top: 2px;">—</div>
          </div>
          <div style="grid-column: span 2;">
            <div style="font-size: 0.74rem; color: #8a7b70; font-weight: 700;">FACTURA DE CANJE (USO EN CAJA)</div>
            <div id="detFacturaCanje" style="font-weight: 600; color: #1565c0; margin-top: 2px;">—</div>
          </div>
        </div>
      </div>

      <div class="modal-footer"
        style="display: flex; justify-content: space-between; align-items: center; margin-top: 14px;">
        <button type="button" id="btnImprimirDesdeDetalle" class="btn btn-beige">
          🖨️ Imprimir Ticket
        </button>
        <button type="button" class="btn btn-gold" onclick="cerrarModalDetalle()">
          Cerrar
        </button>
      </div>
    </div>
  </div>

  <!-- ======================================================================== -->
  <!-- MODAL 2: TICKET TÉRMICO PARA IMPRESIÓN (80mm)                           -->
  <!-- ======================================================================== -->
  <div id="modalTicket" class="modal-backdrop" style="display: none;">
    <div class="modal-content" style="max-width: 400px; padding: 18px;">
      <div class="modal-header modal-actions-print" style="margin-bottom: 12px;">
        <h3 class="modal-title" style="font-size: 1rem;">Vista Previa de Ticket</h3>
        <button type="button" class="btn-close" onclick="cerrarModalTicket()">&times;</button>
      </div>

      <div class="thermal-receipt-container">
        <div class="receipt-header">
          <div class="receipt-title">HOUSE &amp; ICE</div>
          <div style="font-size: 11px;">LICORERÍA &amp; BEBIDAS EXCLUSIVAS</div>
          <div style="font-size: 10px; margin-top: 3px;">RNC: 1-32-45678-9 • Santo Domingo, R.D.</div>
          <div style="font-weight: bold; margin-top: 6px;">*** CUPÓN DE DESCUENTO ***</div>
        </div>

        <div class="receipt-box-code">
          <div style="font-size: 11px; text-transform: uppercase;">Código para Canje</div>
          <div class="receipt-code-val" id="tktCodigo">CUP-000000</div>
          <div style="font-size: 11px; margin-top: 4px;">Valor de Crédito</div>
          <div class="receipt-amount-val" id="tktMonto">RD$ 0.00</div>
        </div>

        <div style="font-size: 11px; margin-bottom: 6px;">
          <div><strong>Beneficiario:</strong> <span id="tktCliente">AL PORTADOR</span></div>
          <div><strong>Campaña:</strong> <span id="tktCampana">PROMOCIÓN</span></div>
          <div><strong>Válido hasta:</strong> <span id="tktVencimiento">31/12/2026</span></div>
        </div>

        <div style="text-align: center; border: 1px solid #ddd; padding: 6px; margin: 8px 0; background: #fafafa;">
          <div style="font-family: monospace; font-size: 18px; letter-spacing: 4px; font-weight: bold;" id="tktBarcode">
            *CUP-000000*
          </div>
          <div style="font-size: 9px; color: #555;">Presentar código de barras en caja</div>
        </div>

        <div class="receipt-footer">
          <div>Canjeable en su próxima compra en House &amp; Ice.</div>
          <div>No transferible por efectivo ni acumulable salvo políticas vigentes.</div>
          <div style="margin-top: 4px; font-weight: bold;">¡Gracias por su preferencia!</div>
        </div>
      </div>

      <div class="modal-actions-print" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px;">
        <button type="button" class="btn btn-beige" onclick="cerrarModalTicket()">Cerrar</button>
        <button type="button" class="btn btn-gold" onclick="ejecutarImpresionTicket()">
          🖨️ Imprimir Ticket (80mm)
        </button>
      </div>
    </div>
  </div>

  <!-- SERIALIZACIÓN DE DATOS PARA JAVASCRIPT -->
  <script>
    window.CUPONES_DATA = <?= json_encode($cupones, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    window.DESCUENTOS_DATA = <?= json_encode($descuentosEnCurso, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  </script>
  <script src="cupones.js?v=22"></script>
</body>

</html>