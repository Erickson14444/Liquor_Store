<?php
/**
 * ============================================================================
 * Módulo 4: Ventas • Reporte: Historial de Ventas (Vista Principal)
 * Ubicación: Ventas y Facturacion/HistorialVentas/historial_ventas.php
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';

requerirSesionActiva(false, '../../Login y Menu/login.php');

if (function_exists('usuarioPuedeAccederFacturacion')) {
    requerirAccesoModulo(
        usuarioPuedeAccederFacturacion(),
        false,
        'Acceso restringido: no posees permisos para consultar el Historial de Ventas.'
    );
}

$vendedores = [];
$metodosPago = [];
$supervisoresAutorizados = [];

if ($pdo) {
    try {
        $vendedores = $pdo->query("
            SELECT DISTINCT u.usuario_id,
                   COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), u.username) AS nombre_completo,
                   u.username
            FROM ventas.facturas f
            JOIN seguridad.usuarios u ON u.usuario_id = f.vendedor_id
            LEFT JOIN identidad.personas p ON p.persona_id = u.persona_id
            ORDER BY nombre_completo ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $metodosPago = $pdo->query("
            SELECT id, codigo, descripcion
            FROM ventas.metodos_pago
            WHERE activo = TRUE
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
    }

    try {
        $supervisoresAutorizados = obtenerSupervisoresAutorizados($pdo);
    } catch (Throwable $e) {
    }
}

$hoy = date('Y-m-d');
$inicioDeMes = date('Y-m-01');
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>House &amp; Ice • Historial de Ventas</title>
    <link rel="stylesheet" href="../styles.css?v=24" />
    <link rel="stylesheet" href="styles.css?v=1" />
</head>

<body>

    <!-- BARRA SUPERIOR -->
    <header class="topbar">
        <div class="hv-topbar-left">
            <button type="button" class="mobile-toggle-btn" onclick="toggleMobileSidebar()" aria-label="Abrir Menú">
                <span></span><span></span><span></span>
            </button>
            <a href="../../Login y Menu/menu.php" class="topbar-brand hv-brand-link">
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

            <!-- ENCABEZADO -->
            <div class="page-header">
                <div>
                    <h1 class="page-title">Historial de Ventas y Comprobantes</h1>
                    <p class="page-subtitle">Consulta histórica de facturas, auditoría fiscal DGII, reimpresión de
                        comprobantes, exportación a Excel y anulaciones con PIN</p>
                </div>
                <div class="no-print hv-header-actions">
                    <button type="button" class="btn btn-beige" onclick="imprimirPdfHistorial()">
                        🖨️ Imprimir
                    </button>
                    <button type="button" class="btn btn-beige" onclick="abrirPdfHistorial()">
                        📄 PDF
                    </button>
                    <button type="button" class="btn btn-gold" onclick="exportarHistorialCsv()">
                        📥 Exportar CSV (Excel)
                    </button>
                </div>
            </div>

            <!-- TARJETAS KPI MINIMALISTAS (ARRIBA) -->
            <div class="hv-kpi-grid">
                <div class="hv-kpi-card hv-kpi-card--green">
                    <div class="hv-kpi-title">Ventas Netas (DOP)</div>
                    <div class="hv-kpi-val" id="kpiVentasNetas">RD$ 0.00</div>
                    <div class="hv-kpi-sub" id="kpiVentasSub">0 facturas válidas • Ticket prom.: RD$ 0.00</div>
                </div>

                <div class="hv-kpi-card hv-kpi-card--gold">
                    <div class="hv-kpi-title">Impuestos DGII / Descuentos</div>
                    <div class="hv-kpi-val" id="kpiImpuestos">RD$ 0.00</div>
                    <div class="hv-kpi-sub" id="kpiDescuentosSub">Descuentos y cupones: RD$ 0.00</div>
                </div>

                <div class="hv-kpi-card hv-kpi-card--blue">
                    <div class="hv-kpi-title">Contado vs. Crédito</div>
                    <div class="hv-kpi-val" id="kpiContado">RD$ 0.00</div>
                    <div class="hv-kpi-sub" id="kpiCreditoSub">Crédito (CxC): RD$ 0.00</div>
                </div>

                <div class="hv-kpi-card hv-kpi-card--red">
                    <div class="hv-kpi-title">Devoluciones (B04) y Anuladas</div>
                    <div class="hv-kpi-val" id="kpiDevoluciones">RD$ 0.00</div>
                    <div class="hv-kpi-sub" id="kpiAnuladasSub">0 anuladas (RD$ 0.00)</div>
                </div>
            </div>

            <!-- PANEL DE FILTROS (ABAJO DEL DASHBOARD) -->
            <div class="hv-filters-card">
                <div class="hv-presets-row">
                    <div class="hv-filters-heading">🔎 Filtros del Reporte</div>
                    <div class="hv-preset-group">
                        <button type="button" class="hv-preset-btn" data-preset="hoy"
                            onclick="aplicarPresetFecha('hoy')">Hoy</button>
                        <button type="button" class="hv-preset-btn" data-preset="7d"
                            onclick="aplicarPresetFecha('7d')">Últimos 7 días</button>
                        <button type="button" class="hv-preset-btn active" data-preset="mes"
                            onclick="aplicarPresetFecha('mes')">Este mes</button>
                        <button type="button" class="hv-preset-btn" data-preset="todo"
                            onclick="aplicarPresetFecha('todo')">Todo el historial</button>
                    </div>
                </div>

                <div class="hv-filters-grid">
                    <div class="form-group hv-filter-field hv-filter-field--wide">
                        <label for="hv_q" class="form-label">Buscar (Factura, NCF, Cliente, RNC, Cajero o SKU)</label>
                        <input type="text" id="hv_q" class="form-control"
                            placeholder="Ej. FAC-..., B02..., Juan, RON-BRU..." oninput="programarCargaHistorial()" />
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_fecha_desde" class="form-label">Desde</label>
                        <input type="date" id="hv_fecha_desde" class="form-control"
                            value="<?= htmlspecialchars($inicioDeMes) ?>" onchange="alCambiarFechaManual()" />
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_fecha_hasta" class="form-label">Hasta</label>
                        <input type="date" id="hv_fecha_hasta" class="form-control"
                            value="<?= htmlspecialchars($hoy) ?>" onchange="alCambiarFechaManual()" />
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_tipo_ncf" class="form-label">Tipo NCF</label>
                        <select id="hv_tipo_ncf" class="form-control" onchange="cargarHistorialVentas()">
                            <option value="">Todos</option>
                            <option value="B02">B02 • Consumo Final</option>
                            <option value="B01">B01 • Crédito Fiscal</option>
                            <option value="CONSUMO_INTERNO">Consumo Interno</option>
                        </select>
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_condicion" class="form-label">Condición</label>
                        <select id="hv_condicion" class="form-control" onchange="cargarHistorialVentas()">
                            <option value="">Todas</option>
                            <option value="CONTADO">Contado</option>
                            <option value="CREDITO">Crédito (CxC)</option>
                        </select>
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_origen" class="form-label">Canal / Origen</label>
                        <select id="hv_origen" class="form-control" onchange="cargarHistorialVentas()">
                            <option value="">Todos</option>
                            <option value="MOSTRADOR">Mostrador (POS)</option>
                            <option value="DELIVERY">Delivery</option>
                        </select>
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_estado" class="form-label">Estado</label>
                        <select id="hv_estado" class="form-control" onchange="cargarHistorialVentas()">
                            <option value="">Todos</option>
                            <option value="PAGADA">PAGADA</option>
                            <option value="EMITIDA">EMITIDA</option>
                            <option value="EN_TRANSITO">EN TRÁNSITO</option>
                            <option value="ENTREGADA">ENTREGADA</option>
                            <option value="ANULADA">ANULADA</option>
                        </select>
                    </div>

                    <div class="form-group hv-filter-field">
                        <label for="hv_metodo" class="form-label">Método de Pago</label>
                        <select id="hv_metodo" class="form-control" onchange="cargarHistorialVentas()">
                            <option value="0">Todos</option>
                            <?php foreach ($metodosPago as $mp): ?>
                                <option value="<?= (int) $mp['id'] ?>"><?= htmlspecialchars($mp['descripcion']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="hv-vendedor-limpiar-wrap">
                        <div class="form-group hv-vendedor-field">
                            <label for="hv_vendedor" class="form-label">Cajero / Vendedor</label>
                            <select id="hv_vendedor" class="form-control" onchange="cargarHistorialVentas()">
                                <option value="">Todos</option>
                                <?php foreach ($vendedores as $v): ?>
                                    <option value="<?= htmlspecialchars($v['usuario_id']) ?>">
                                        <?= htmlspecialchars($v['nombre_completo']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="button" class="btn btn-beige btn-limpiar-filtro"
                            onclick="limpiarFiltrosHistorial()">✕ Limpiar</button>
                    </div>
                </div>
            </div>

            <!-- TABLA DE FACTURAS -->
            <div class="table-card">
                <div class="table-card-top">
                    <div class="table-card-info">
                        <h2 class="table-card-title">Listado de Facturas Emitidas</h2>
                        <span class="badge-count" id="hvBadgeTotal">0 facturas</span>
                    </div>
                    <div id="hvMargenBanner" class="hv-margen-banner"></div>
                </div>

                <div class="table-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Factura / Fecha</th>
                                <th>Comprobante (NCF)</th>
                                <th>Cliente</th>
                                <th>Cajero / Terminal</th>
                                <th>Condición / Pago</th>
                                <th class="text-right">Total / Imp.</th>
                                <th class="text-center">Estado</th>
                                <th class="text-right no-print hv-th-actions">Acciones</th>
                            </tr>
                        </thead>
                        <tbody id="hvTablaBody">
                            <tr>
                                <td colspan="8" class="text-center hv-table-empty">
                                    Cargando historial de ventas...
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div class="table-card-footer">
                    <span id="hvFooterInfo">Mostrando 0 facturas</span>
                    <span>House &amp; Ice • Reporte Operativo y Fiscal DGII</span>
                </div>
            </div>

        </main>
    </div>

    <!-- ======================================================================== -->
    <!-- MODAL 1: VER / REIMPRIMIR COMPROBANTE DE FACTURA                         -->
    <!-- ======================================================================== -->
    <div id="modalComprobanteVenta" class="modal-overlay"
        onclick="if(event.target.id==='modalComprobanteVenta') cerrarModal('modalComprobanteVenta')">
        <div class="modal-box modal-lg hv-modal-comprobante">
            <div class="modal-header no-print">
                <h3 class="modal-title" id="detFacTitulo">Detalle de Comprobante</h3>
                <button type="button" class="btn-close" onclick="cerrarModal('modalComprobanteVenta')">&times;</button>
            </div>
            <div class="modal-body hv-modal-body-scroll" id="areaImpresionFactura">
                <p class="hv-modal-loading">Consultando factura...</p>
            </div>
            <div class="modal-footer no-print">
                <a id="btnTicketModalFac" href="#" target="_blank" class="btn btn-outline hv-modal-link-btn" title="Ver / Imprimir Ticket Térmico 80mm">🧾 Ticket 80mm</a>
                <a id="btnPdfModalFac" href="#" target="_blank" class="btn btn-outline hv-modal-link-btn" title="Ver / Descargar Factura Tamaño Carta">📄 PDF Carta</a>
                <button type="button" class="btn btn-outline" onclick="imprimirPdfDirecto(document.getElementById('btnPdfModalFac').getAttribute('href'))">🖨️ Imprimir</button>
                <button type="button" class="btn btn-secondary"
                    onclick="cerrarModal('modalComprobanteVenta')">Cerrar</button>
            </div>
        </div>
    </div>

    <!-- ======================================================================== -->
    <!-- MODAL 2: ANULAR FACTURA CON PIN DE SUPERVISOR                            -->
    <!-- ======================================================================== -->
    <div id="modalAnularHistorial" class="modal-overlay hv-modal-anular-overlay">
        <div class="modal-box hv-modal-anular-box">
            <div class="modal-header">
                <h3 class="modal-title">Anular Factura (Requiere PIN)</h3>
                <button type="button" class="btn-close" onclick="cerrarModal('modalAnularHistorial')">&times;</button>
            </div>
            <form id="formAnularHistorial" onsubmit="confirmarAnulacionHistorial(event)">
                <input type="hidden" id="anularHistFacturaId" value="" />
                <div class="modal-body">
                    <div class="hv-anular-warning">
                        Vas a anular <strong id="anularHistNumero"></strong>. Se devolverán las unidades a sus lotes
                        originales y se reversarán caja, CxC, saldo B04 y cupones.
                    </div>
                    <div class="form-group">
                        <label for="anularHistJustificacion" class="form-label">Motivo de Anulación *</label>
                        <input type="text" id="anularHistJustificacion" class="form-control" required minlength="5"
                            maxlength="255" placeholder="Ej. Error en selección de comprobante B01" />
                    </div>
                    <div class="form-group">
                        <label for="anularHistSupervisor" class="form-label">Supervisor que Autoriza *</label>
                        <select id="anularHistSupervisor" class="form-control" required>
                            <option value="">-- Seleccionar Supervisor --</option>
                            <?php foreach ($supervisoresAutorizados as $sup): ?>
                                <option value="<?= htmlspecialchars($sup['usuario_id']) ?>">
                                    <?= htmlspecialchars($sup['nombre_completo'] . ' (' . $sup['username'] . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group hv-filter-field">
                        <label for="anularHistPin" class="form-label">PIN de Supervisor *</label>
                        <input type="password" id="anularHistPin" class="form-control hv-pin-input" required
                            inputmode="numeric" maxlength="6" placeholder="••••••"
                            oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6);" />
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary"
                        onclick="cerrarModal('modalAnularHistorial')">Cancelar</button>
                    <button type="submit" class="btn btn-danger" id="btnConfirmarAnularHist">Confirmar
                        Anulación</button>
                </div>
            </form>
        </div>
    </div>

    <div id="toast" class="toast"></div>

    <script src="historial_ventas.js?v=<?= time() ?>"></script>
</body>

</html>
