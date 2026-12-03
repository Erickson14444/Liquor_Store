<?php
/**
 * ============================================================================
 * Vista Única — Centro de Reportes Operativos y Gerenciales (Dinámico + RBAC)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/ReportesOperativos/reportes_operativos.php
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';
require_once __DIR__ . '/catalogo_reportes.php';

requerirSesionActiva(false, '../../Login y Menu/login.php');

// CAPA 1 RBAC: Filtrar catálogo por permisos del usuario en sesión
$reportesAutorizados = obtenerCatalogoReportesAutorizado();

if (count($reportesAutorizados) === 0) {
    header("Location: ../../Login y Menu/menu.php?error=" . urlencode("Acceso restringido: no posees permisos para consultar Reportes Operativos."));
    exit;
}

// Agrupar reportes autorizados por módulo (si un módulo queda vacío, no aparece)
$modulosAgrupados = [];
foreach ($reportesAutorizados as $codigo => $rep) {
    $mod = $rep['modulo'];
    if (!isset($modulosAgrupados[$mod])) {
        $modulosAgrupados[$mod] = [
            'icono' => $rep['modulo_icono'] ?? '📊',
            'items' => [],
        ];
    }
    $modulosAgrupados[$mod]['items'][$codigo] = $rep;
}

// Detectar qué listas de soporte se necesitan para los filtros autorizados
$filtrosUsados = [];
foreach ($reportesAutorizados as $rep) {
    foreach ($rep['filtros'] as $f) {
        $filtrosUsados[$f] = true;
    }
}

$listasFiltros = [
    'cajeros'           => [],
    'repartidores'      => [],
    'clientes'          => [],
    'proveedores'       => [],
    'cuentas_bancarias' => [],
    'almacenes'         => [],
];

if ($pdo) {
    try {
        if (!empty($filtrosUsados['cajero_id'])) {
            $listasFiltros['cajeros'] = $pdo->query("
                SELECT u.usuario_id AS id,
                       COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), u.username) AS nombre
                FROM seguridad.usuarios u
                LEFT JOIN identidad.personas p ON p.persona_id = u.persona_id
                WHERE u.estado = 'ACTIVO'
                ORDER BY nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if (!empty($filtrosUsados['repartidor_id'])) {
            $listasFiltros['repartidores'] = $pdo->query("
                SELECT r.empleado_id AS id,
                       COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), e.codigo_empleado) AS nombre
                FROM identidad.repartidores r
                JOIN identidad.empleados e ON e.empleado_id = r.empleado_id
                JOIN identidad.personas p ON p.persona_id = e.persona_id
                ORDER BY nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if (!empty($filtrosUsados['cliente_id'])) {
            $listasFiltros['clientes'] = $pdo->query("
                SELECT c.persona_id AS id,
                       COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), c.codigo_cliente) AS nombre
                FROM identidad.clientes c
                JOIN identidad.personas p ON p.persona_id = c.persona_id
                ORDER BY nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if (!empty($filtrosUsados['proveedor_id'])) {
            $listasFiltros['proveedores'] = $pdo->query("
                SELECT pr.persona_id AS id,
                       COALESCE(NULLIF(TRIM(p.nombre_razon_social), ''), pr.codigo_proveedor) AS nombre
                FROM identidad.proveedores pr
                JOIN identidad.personas p ON p.persona_id = pr.persona_id
                ORDER BY nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if (!empty($filtrosUsados['cuenta_bancaria_id'])) {
            $listasFiltros['cuentas_bancarias'] = $pdo->query("
                SELECT cb.id,
                       cb.nombre_banco || ' - ' || cb.numero_cuenta || ' (' || COALESCE(m.codigo_iso, 'DOP') || ')' AS nombre
                FROM tesoreria.cuentas_bancarias cb
                LEFT JOIN tesoreria.monedas m ON m.id = cb.moneda_id
                WHERE cb.activa = TRUE
                ORDER BY cb.nombre_banco ASC, cb.numero_cuenta ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if (!empty($filtrosUsados['almacen_id'])) {
            $listasFiltros['almacenes'] = $pdo->query("
                SELECT id, nombre
                FROM inventario.almacenes
                WHERE activo = TRUE
                ORDER BY nombre ASC
            ")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Throwable $e) {
    }
}

$fechaInicioDefault = '';
$fechaFinDefault = '';
$totalAutorizados = count($reportesAutorizados);
?>
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1.0" />
    <title>House &amp; Ice • Reportes Operativos y Gerenciales</title>
    <link rel="stylesheet" href="../../Panel de configuracion/styles.css?v=21" />
    <link rel="stylesheet" href="../styles.css?v=3" />
    <link rel="stylesheet" href="styles.css?v=3" />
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
                    <h1 class="page-title">📊 Reportes Operativos y Gerenciales</h1>
                    <p class="page-subtitle">Consulta dinámica, impresión y exportación por proceso</p>
                </div>
            </div>

            <!-- Selector en Cascada: Módulo -> Proceso -->
            <section class="ro-selector-card no-print">
                <div class="ro-selector-grid">
                    <div class="ro-selector-field">
                        <label class="ro-selector-label" for="roSelectModulo">
                            <span class="ro-step-badge">1</span> Módulo
                        </label>
                        <select id="roSelectModulo" class="ro-select-control">
                            <option value="">— Seleccione un módulo —</option>
                            <?php foreach ($modulosAgrupados as $nombreModulo => $grupo): ?>
                                <?php $cntMod = count($grupo['items']); ?>
                                <option value="<?= htmlspecialchars($nombreModulo) ?>">
                                    <?= htmlspecialchars(($grupo['icono'] ? $grupo['icono'] . ' ' : '') . $nombreModulo . " ({$cntMod})") ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="ro-selector-arrow" aria-hidden="true">→</div>

                    <div class="ro-selector-field">
                        <label class="ro-selector-label" for="roSelectProceso">
                            <span class="ro-step-badge">2</span> Proceso / Reporte
                        </label>
                        <select id="roSelectProceso" class="ro-select-control" disabled>
                            <option value="">Primero seleccione un módulo...</option>
                        </select>
                    </div>
                </div>
                <div id="roSelectorHint" class="ro-selector-hint">
                    <span>💡 Elige un <strong>módulo</strong> para habilitar sus procesos disponibles (<?= $totalAutorizados ?> reporte<?= $totalAutorizados === 1 ? '' : 's' ?> autorizado<?= $totalAutorizados === 1 ? '' : 's' ?>).</span>
                </div>
            </section>

            <div id="roPlaceholderVacio" class="ro-empty-placeholder no-print">
                <div class="ro-empty-icon">📊</div>
                <div class="ro-empty-title">Selecciona un Módulo y un Proceso</div>
                <div class="ro-empty-sub">Al elegir el proceso se cargarán automáticamente sus filtros, indicadores KPI y tabla lista para imprimir o exportar.</div>
            </div>

            <!-- Panel Dinámico de Filtros, KPIs y Tabla Única -->
            <section id="roWorkspace" class="ro-workspace" aria-live="polite">
                <!-- Membrete exclusivo para @media print -->
                <div class="ro-print-header">
                    <div>
                        <div class="ro-print-brand">HOUSE &amp; ICE • ERP LICORERO</div>
                        <div class="ro-print-title" id="roPrintTitulo">Reporte Operativo</div>
                    </div>
                    <div class="ro-print-meta">
                        <div id="roPrintPeriodo">Período: —</div>
                        <div id="roPrintEmitido">Emitido por: <?= htmlspecialchars($sesionNombreCompleto ?? 'Usuario') ?> • <?= date('d/m/Y H:i') ?></div>
                    </div>
                </div>

                <!-- Encabezado de pantalla + Barra de Acciones -->
                <div class="ro-workspace-header no-print">
                    <div>
                        <h2 class="ro-workspace-title" id="roTituloActivo">Seleccione un reporte</h2>
                        <p class="ro-workspace-sub" id="roPeriodoActivo">Configure los filtros y consulte los resultados</p>
                    </div>
                    <div class="ro-workspace-actions">
                        <button type="button" class="btn btn-beige" id="btnRoImprimir" onclick="imprimirReporteOperativo()" disabled>🖨️ Imprimir</button>
                        <button type="button" class="btn btn-beige" id="btnRoPdf" onclick="exportarPdfReporteOperativo()" disabled>📄 PDF</button>
                        <button type="button" class="btn btn-gold" id="btnRoCsv" onclick="exportarCsvReporteOperativo()" disabled>📊 Exportar Excel (CSV)</button>
                        <button type="button" class="btn btn-beige" onclick="cerrarPanelReporte()" title="Cerrar panel">✕</button>
                    </div>
                </div>

                <!-- Filtros Dinámicos -->
                <form id="roFiltrosForm" class="ro-filtros-bar no-print" onsubmit="event.preventDefault(); consultarReporteActivo();">
                    <!-- Se inyectan dinámicamente según el reporte elegido -->
                </form>

                <!-- Contenedor Flexible de KPIs (se oculta si kpis = []) -->
                <div id="roKpiGrid" class="ro-kpi-grid" style="display:none;"></div>

                <!-- Tabla Única Dinámica -->
                <div class="ro-table-container">
                    <div class="ro-table-meta no-print">
                        <span id="roEstadoCarga">Listo para consultar</span>
                        <span id="roTotalFilas">0 registros</span>
                    </div>
                    <div class="table-wrapper">
                        <table class="data-table" id="roTablaResultados">
                            <thead id="roTablaHead"></thead>
                            <tbody id="roTablaBody"></tbody>
                        </table>
                    </div>
                </div>
            </section>
        </main>
    </div>

    <script>
        window.RO_CONFIG = {
            catalogo: <?= json_encode($reportesAutorizados, JSON_UNESCAPED_UNICODE) ?>,
            listas: <?= json_encode($listasFiltros, JSON_UNESCAPED_UNICODE) ?>,
            defaults: {
                fecha_inicio: <?= json_encode($fechaInicioDefault) ?>,
                fecha_fin: <?= json_encode($fechaFinDefault) ?>
            }
        };
    </script>
    <script src="reportes_operativos.js?v=5"></script>
</body>

</html>
