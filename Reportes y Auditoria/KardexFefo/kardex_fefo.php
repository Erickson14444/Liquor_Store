<?php
require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';

requerirSesionActiva(false, '../../Login y Menu/login.php');

$esAdmin = function_exists('usuarioEsAdministrador') && usuarioEsAdministrador();
$puedeKardex = $esAdmin
    || (function_exists('usuarioPuedeAccederMovimientosInventario') && usuarioPuedeAccederMovimientosInventario())
    || (function_exists('usuarioPuedeAccederLotes') && usuarioPuedeAccederLotes())
    || (function_exists('usuarioTienePermiso') && usuarioTienePermiso('VER_PRODUCTOS'));

if (!$puedeKardex) {
    header("Location: ../../Login y Menu/menu.php?error=" . urlencode("Acceso restringido: no posees permisos para consultar el Kardex Valorado FEFO."));
    exit;
}

$almacenes = $categorias = $marcas = $productos = [];
if ($pdo) {
    try {
        $almacenes = $pdo->query("SELECT id, nombre FROM inventario.almacenes WHERE activo = TRUE ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $categorias = $pdo->query("SELECT id, nombre FROM inventario.categoria_producto WHERE id > 0 AND estado = 'ACTIVO' ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $marcas = $pdo->query("SELECT id, nombre FROM inventario.marca WHERE id > 0 AND estado = 'ACTIVO' ORDER BY nombre ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $productos = $pdo->query("SELECT id, sku, COALESCE(NULLIF(NULLIF(TRIM(nombre), ''), 'Producto sin nombre asignado'), sku) AS nombre FROM inventario.productos_maestro WHERE id > 0 ORDER BY nombre ASC, sku ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
    <title>House &amp; Ice • Kardex Valorado FEFO e Inventario Total</title>
    <link rel="stylesheet" href="../../Panel de configuracion/styles.css?v=21" />
    <link rel="stylesheet" href="../styles.css?v=3" />
</head>

<body>
    <header class="topbar">
        <div style="display:flex; align-items:center; gap:10px;">
            <button type="button" class="mobile-toggle-btn" onclick="toggleMobileSidebar()"
                aria-label="Abrir Menú"><span></span><span></span><span></span></button>
            <a href="../../Login y Menu/menu.php" class="topbar-brand" style="text-decoration:none;">
                <span class="brand-title">HOUSE &amp; ICE</span><span class="brand-dot">•</span><span
                    class="brand-subtitle">Sistema Administrativo</span>
            </a>
        </div>
        <div class="topbar-actions">
            <div class="topbar-user">
                <div class="user-avatar">
                    <?= htmlspecialchars($sesionAvatarInitials ?? 'AD') ?>
                </div>
                <div class="user-info-col">
                    <div class="user-name">
                        <?= htmlspecialchars($sesionNombreCompleto ?? 'Usuario') ?>
                    </div>
                    <div class="user-sub-line">
                        <span class="user-role-text">
                            <?= htmlspecialchars($sesionRol ?? 'Usuario') ?>
                        </span>
                        <span class="user-bullet">•</span>
                        <?php if (function_exists('renderizarPillCajaTopbar'))
                            echo renderizarPillCajaTopbar(); ?>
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
                    <h1 class="page-title">Kardex Valorado FEFO e Inventario Total</h1>
                    <p class="page-subtitle">Existencias consolidadas por producto y almacén, valoración contable al
                        costo promedio, historial de movimientos y caducidad FEFO</p>
                </div>
                <div class="no-print" style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-beige" onclick="imprimirPdfKardex()">🖨️ Imprimir</button>
                    <button type="button" class="btn btn-beige" onclick="abrirPdfKardex()">📄 PDF</button>
                    <button type="button" class="btn btn-gold" onclick="exportarCsvActivo()">📥 Exportar Excel
                        (CSV)</button>
                </div>
            </div>

            <div class="kf-kpi-grid">
                <div class="kf-kpi-card" style="border-color:#e7dcc8;">
                    <div class="kf-kpi-label" style="color:#794a15;">Valor Inventario al Costo (DOP)</div>
                    <div class="kf-kpi-value" id="kpiValorCosto" style="color:#794a15;">RD$ 0.00</div>
                    <div class="kf-kpi-sub" id="kpiSkusSub">0 SKUs con stock • 0 agotados</div>
                </div>
                <div class="kf-kpi-card" style="border-color:#c8e6c9;">
                    <div class="kf-kpi-label" style="color:#2e7d32;">Valor Potencial a Venta (PVP)</div>
                    <div class="kf-kpi-value" id="kpiValorVenta" style="color:#1b5e20;">RD$ 0.00</div>
                    <div class="kf-kpi-sub" id="kpiMargenSub">Margen bruto potencial: RD$ 0.00</div>
                </div>
                <div class="kf-kpi-card" style="border-color:#bbdefb;">
                    <div class="kf-kpi-label" style="color:#1565c0;">Existencias Totales (Unidades)</div>
                    <div class="kf-kpi-value" id="kpiUnidadesFisicas" style="color:#0d47a1;">0 uds.</div>
                    <div class="kf-kpi-sub" id="kpiUnidadesDispSub">0 disponibles para venta</div>
                </div>
                <div class="kf-kpi-card" style="border-color:#ffcdd2;">
                    <div class="kf-kpi-label" style="color:#c62828;">Capital en Riesgo FEFO (&le; 30 días)</div>
                    <div class="kf-kpi-value" id="kpiValorRiesgo" style="color:#c62828;">RD$ 0.00</div>
                    <div class="kf-kpi-sub" id="kpiRiesgoSub">0 lote(s) • 0 unidades</div>
                </div>
            </div>

            <div class="kf-tabs">
                <button type="button" class="kf-tab-btn active" data-tab="inventario"
                    onclick="cambiarTabKardex('inventario')">📦 Inventario Total por Producto</button>
                <button type="button" class="kf-tab-btn" data-tab="kardex" onclick="cambiarTabKardex('kardex')">📜
                    Libro Kardex Valorado</button>
                <button type="button" class="kf-tab-btn" data-tab="fefo" onclick="cambiarTabKardex('fefo')">⏳ Matriz
                    FEFO (Caducidad)</button>
            </div>

            <!-- PANEL 1: INVENTARIO TOTAL -->
            <section id="panelTab_inventario" class="table-card">
                <div class="table-card-top">
                    <div class="table-card-info">
                        <h2 class="table-card-title">Inventario Total Consolidado y Valorizado por Producto</h2>
                        <span class="badge-count" id="badgeInvCount">0 productos</span>
                    </div>
                    <label
                        style="display:inline-flex; align-items:center; gap:6px; font-size:0.82rem; font-weight:600; color:#5a3818; cursor:pointer;">
                        <input type="checkbox" id="invSoloStock" onchange="cargarInventarioConsolidado()" /> Solo con
                        existencias (&gt; 0)
                    </label>
                </div>
                <div class="kf-filter-bar">
                    <div class="form-group kf-filter-search" style="margin:0;">
                        <label class="form-label" for="invBuscar">Buscar SKU, Producto o Código de Barras</label>
                        <input type="text" id="invBuscar" class="form-control"
                            placeholder="Ej. RON-BRU, Presidente, Coca-Cola..." oninput="programarCargaInv()" />
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="invAlmacen">Almacén</label>
                        <select id="invAlmacen" class="form-control" onchange="cargarInventarioConsolidado()">
                            <option value="0">Todos los almacenes (Global)</option>
                            <?php foreach ($almacenes as $a): ?>
                                <option value="<?= (int) $a['id'] ?>">
                                    <?= htmlspecialchars($a['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="invCategoria">Categoría</label>
                        <select id="invCategoria" class="form-control" onchange="cargarInventarioConsolidado()">
                            <option value="0">Todas</option>
                            <?php foreach ($categorias as $c): ?>
                                <option value="<?= (int) $c['id'] ?>">
                                    <?= htmlspecialchars($c['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="invMarca">Marca</label>
                        <select id="invMarca" class="form-control" onchange="cargarInventarioConsolidado()">
                            <option value="0">Todas</option>
                            <?php foreach ($marcas as $m): ?>
                                <option value="<?= (int) $m['id'] ?>">
                                    <?= htmlspecialchars($m['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group kf-filter-actions" style="margin:0;">
                        <button type="button" class="btn btn-beige btn-limpiar-filtro"
                            onclick="limpiarFiltrosInv()">✕ Limpiar</button>
                    </div>
                </div>
                <div class="table-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>SKU / PRODUCTO</th>
                                <th>ALMACÉN</th>
                                <th style="text-align:center;">STOCK (FÍS. / DISP.)</th>
                                <th style="text-align:center;">VENC. FEFO</th>
                                <th style="text-align:right;">COSTO / PVP</th>
                                <th style="text-align:right;">VAL. COSTO</th>
                                <th style="text-align:right;">VAL. VENTA</th>
                                <th class="no-print" style="text-align:right;">ACCIONES</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyInvConsolidado">
                            <tr>
                                <td colspan="8" style="text-align:center; padding:26px; color:#8a7b70;">Cargando
                                    inventario total...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- PANEL 2: LIBRO KARDEX -->
            <section id="panelTab_kardex" class="table-card" style="display:none;">
                <div class="table-card-top">
                    <div class="table-card-info">
                        <h2 class="table-card-title">Libro Kardex Valorado (Entradas, Salidas y Saldo Corrido)</h2>
                        <span class="badge-count" id="badgeKardexCount">0 movimientos</span>
                    </div>
                    <div style="font-size:0.78rem; color:#7a6b5d;">Selecciona 1 producto para activar el <strong>Saldo
                            Corrido</strong></div>
                </div>
                <div class="kf-filter-bar">
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="karBuscar">Lote / Documento</label>
                        <input type="text" id="karBuscar" class="form-control" placeholder="FAC-, LOT-, B04..."
                            oninput="programarCargaKar()" />
                    </div>
                    <div class="form-group kf-filter-search" style="margin:0;">
                        <label class="form-label" for="karProducto">Producto</label>
                        <select id="karProducto" class="form-control" onchange="cargarLibroKardex()">
                            <option value="0">-- Todos los productos (Vista General) --</option>
                            <?php foreach ($productos as $pr): ?>
                                <option value="<?= (int) $pr['id'] ?>">
                                    <?= htmlspecialchars($pr['sku'] . ' — ' . $pr['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="karTipo">Tipo</label>
                        <select id="karTipo" class="form-control" onchange="cargarLibroKardex()">
                            <option value="">Todos</option>
                            <option value="ENTRADA_COMPRA">ENTRADA_COMPRA (+)</option>
                            <option value="DEVOLUCION_CLIENTE">DEVOLUCION_CLIENTE (+)</option>
                            <option value="AJUSTE_ENTRADA">AJUSTE_ENTRADA (+)</option>
                            <option value="SALIDA_VENTA">SALIDA_VENTA (-)</option>
                            <option value="AJUSTE_SALIDA">AJUSTE_SALIDA (-)</option>
                            <option value="MERMA_ROTURA">MERMA_ROTURA (-)</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="karDesde">Desde</label>
                        <input type="date" id="karDesde" class="form-control"
                            value="<?= htmlspecialchars($inicioDeMes) ?>"
                            data-default="<?= htmlspecialchars($inicioDeMes) ?>" onchange="cargarLibroKardex()" />
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="karHasta">Hasta</label>
                        <input type="date" id="karHasta" class="form-control" value="<?= htmlspecialchars($hoy) ?>"
                            data-default="<?= htmlspecialchars($hoy) ?>" onchange="cargarLibroKardex()" />
                    </div>
                    <div class="form-group kf-filter-actions" style="margin:0;">
                        <button type="button" class="btn btn-beige btn-limpiar-filtro"
                            onclick="limpiarFiltrosKardex()">✕ Limpiar</button>
                    </div>
                </div>
                <div class="kf-kardex-strip">
                    <span>Entradas: <strong id="karEntradasLbl" style="color:#1b5e20;">0 uds. (RD$ 0.00)</strong></span>
                    <span>Salidas: <strong id="karSalidasLbl" style="color:#c62828;">0 uds. (RD$ 0.00)</strong></span>
                    <span id="karSaldoInicialWrap" style="display:none;">Saldo Inicial: <strong
                            id="karSaldoInicialLbl">0 uds.</strong></span>
                    <span id="karSaldoFinalWrap" style="display:none;">Saldo Final: <strong id="karSaldoFinalLbl"
                            style="color:#794a15;">0 uds. (RD$ 0.00)</strong></span>
                </div>
                <div class="table-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>FECHA / MOV #</th>
                                <th>TIPO / DOCUMENTO</th>
                                <th>PRODUCTO / LOTE</th>
                                <th style="text-align:center;">ENTRADA</th>
                                <th style="text-align:center;">SALIDA</th>
                                <th style="text-align:right;">COSTO UNIT.</th>
                                <th style="text-align:right;">VALOR MOV.</th>
                                <th style="text-align:right;">SALDO (UDS / DOP)</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyLibroKardex">
                            <tr>
                                <td colspan="8" style="text-align:center; padding:26px; color:#8a7b70;">Cargando
                                    Kardex...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- PANEL 3: MATRIZ FEFO -->
            <section id="panelTab_fefo" class="table-card" style="display:none;">
                <div class="table-card-top">
                    <div class="table-card-info">
                        <h2 class="table-card-title">Matriz FEFO • Existencias Físicas Ordenadas por Vencimiento</h2>
                        <span class="badge-count" id="badgeFefoCount">0 lotes</span>
                    </div>
                    <div id="fefoResumenTotal"
                        style="font-size:0.84rem; font-weight:800; color:#794a15; font-family:monospace;">Total: 0 uds.
                        • RD$ 0.00</div>
                </div>
                <div class="kf-filter-bar">
                    <div class="form-group kf-filter-search" style="margin:0;">
                        <label class="form-label" for="fefoBuscar">Buscar SKU, Producto, Lote o Almacén</label>
                        <input type="text" id="fefoBuscar" class="form-control"
                            placeholder="Ej. LOT-2026, Presidente..." oninput="programarCargaFefo()" />
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="fefoAlmacen">Almacén</label>
                        <select id="fefoAlmacen" class="form-control" onchange="cargarMatrizFefo()">
                            <option value="0">Todos los almacenes</option>
                            <?php foreach ($almacenes as $a): ?>
                                <option value="<?= (int) $a['id'] ?>">
                                    <?= htmlspecialchars($a['nombre']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;">
                        <label class="form-label" for="fefoEstado">Semáforo FEFO</label>
                        <select id="fefoEstado" class="form-control" onchange="cargarMatrizFefo()">
                            <option value="">Todos</option>
                            <option value="VENCIDO">🔴 Vencidos</option>
                            <option value="CRITICO">🟠 Críticos (0–15d)</option>
                            <option value="PROXIMO">🟡 Próximos (16–45d)</option>
                            <option value="VIGENTE">🟢 Vigentes (&gt;45d)</option>
                            <option value="SIN_LOTE">⚪ Sin Caducidad</option>
                        </select>
                    </div>
                    <div class="form-group kf-filter-actions" style="margin:0;">
                        <button type="button" class="btn btn-beige btn-limpiar-filtro"
                            onclick="limpiarFiltrosFefo()">✕ Limpiar</button>
                    </div>
                </div>
                <div class="table-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>ALMACÉN</th>
                                <th>SKU / PRODUCTO</th>
                                <th>LOTE</th>
                                <th>VENCIMIENTO</th>
                                <th style="text-align:center;">SEMÁFORO FEFO</th>
                                <th style="text-align:center;">FÍSICO / DISP.</th>
                                <th style="text-align:right;">COSTO UNIT.</th>
                                <th style="text-align:right; padding-right:18px;">VALOR LOTE</th>
                            </tr>
                        </thead>
                        <tbody id="tbodyMatrizFefo">
                            <tr>
                                <td colspan="8" style="text-align:center; padding:26px; color:#8a7b70;">Cargando matriz
                                    FEFO...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>
    </div>

    <!-- MODAL DETALLE EXISTENCIAS POR ALMACÉN Y LOTE -->
    <div id="modalDetalleProducto" class="modal-backdrop"
        onclick="if(event.target.id==='modalDetalleProducto') cerrarModalProd()">
        <div class="modal-content" style="max-width:760px;">
            <div class="modal-header">
                <div>
                    <h3 class="modal-title" id="detProdTitulo">Detalle de Existencias</h3>
                    <p class="modal-subtitle" id="detProdSubtitulo">Distribución física por almacén y lotes FEFO</p>
                </div>
                <button type="button" class="btn-close" onclick="cerrarModalProd()">&times;</button>
            </div>
            <div class="modal-body" id="detProdBody">
                <p style="color:#8a7b70;">Cargando...</p>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-gold"
                    onclick="cerrarModalProd()">Cerrar</button></div>
        </div>
    </div>

    <script src="kardex_fefo.js?v=<?= time() ?>"></script>
</body>

</html>