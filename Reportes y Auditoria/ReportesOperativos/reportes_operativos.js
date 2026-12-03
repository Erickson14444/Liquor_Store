/**
 * ============================================================================
 * Lógica Dinámica — Reportes Operativos y Gerenciales
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/ReportesOperativos/reportes_operativos.js
 * ============================================================================
 */

(function () {
    'use strict';

    const cfgGlobal = window.RO_CONFIG || { catalogo: {}, listas: {}, defaults: {} };
    const catalogo = cfgGlobal.catalogo || {};
    const listas = cfgGlobal.listas || {};
    const defaults = cfgGlobal.defaults || {};

    let reporteActivo = null;
    let ultimaRespuesta = null;

    function esc(str) {
        return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function normalizarTexto(txt) {
        return String(txt || '')
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '');
    }

    // =========================================================================
    // 1. SELECTORES EN CASCADA: MÓDULO -> PROCESO / REPORTE
    // =========================================================================
    const selModulo = document.getElementById('roSelectModulo');
    const selProceso = document.getElementById('roSelectProceso');
    const hintEl = document.getElementById('roSelectorHint');
    const placeholderEl = document.getElementById('roPlaceholderVacio');

    if (selModulo && selProceso) {
        selModulo.addEventListener('change', function () {
            const moduloElegido = this.value;
            cerrarPanelReporte(false);

            if (!moduloElegido) {
                selProceso.innerHTML = '<option value="">Primero seleccione un módulo...</option>';
                selProceso.disabled = true;
                if (hintEl) {
                    const total = Object.keys(catalogo).length;
                    hintEl.innerHTML = '<span>💡 Elige un <strong>módulo</strong> para habilitar sus procesos disponibles (' + total + (total === 1 ? ' reporte autorizado' : ' reportes autorizados') + ').</span>';
                }
                return;
            }

            const procesosModulo = Object.values(catalogo).filter(function (rep) {
                return rep.modulo === moduloElegido;
            });

            let opts = '<option value="">— Seleccione un proceso —</option>';
            procesosModulo.forEach(function (rep) {
                const icono = rep.icono ? rep.icono + ' ' : '';
                opts += '<option value="' + esc(rep.codigo) + '">' + esc(icono + rep.titulo) + '</option>';
            });

            selProceso.innerHTML = opts;
            selProceso.disabled = false;
            selProceso.focus();

            if (hintEl) {
                hintEl.innerHTML = '<span>📂 Módulo <strong>' + esc(moduloElegido) + '</strong> seleccionado (' + procesosModulo.length + (procesosModulo.length === 1 ? ' proceso disponible' : ' procesos disponibles') + '). Ahora elige el <strong>proceso</strong>.</span>';
            }
        });

        selProceso.addEventListener('change', function () {
            const codigo = this.value;
            if (!codigo) {
                cerrarPanelReporte(false);
                return;
            }
            seleccionarReporteOperativo(codigo);
        });
    }

    // =========================================================================
    // 2. SELECCIÓN DE REPORTE Y CONSTRUCCIÓN DINÁMICA DE FILTROS
    // =========================================================================
    window.seleccionarReporteOperativo = function (codigo) {
        const rep = catalogo[codigo];
        if (!rep) return;

        reporteActivo = codigo;
        ultimaRespuesta = null;

        if (placeholderEl) placeholderEl.style.display = 'none';
        if (hintEl) {
            const tagPropio = rep.solo_propio ? ' • <strong>🔒 Solo mis registros</strong>' : '';
            hintEl.innerHTML = '<span>' + esc(rep.icono || '📊') + ' <strong>' + esc(rep.titulo) + ':</strong> ' + esc(rep.descripcion || '') + tagPropio + '</span>';
        }

        const ws = document.getElementById('roWorkspace');
        ws.classList.add('visible');

        document.getElementById('roTituloActivo').textContent = (rep.icono ? rep.icono + ' ' : '') + rep.titulo;
        document.getElementById('roPeriodoActivo').textContent = rep.descripcion || '';

        construirFiltrosDinamicos(rep);
        habilitarAcciones(false);
        consultarReporteActivo();
    };

    window.cerrarPanelReporte = function (resetSelects) {
        reporteActivo = null;
        ultimaRespuesta = null;
        const ws = document.getElementById('roWorkspace');
        if (ws) ws.classList.remove('visible');
        if (placeholderEl) placeholderEl.style.display = '';
        if (resetSelects !== false && selProceso) {
            selProceso.value = '';
        }
    };

    function construirSelectOpciones(items, placeholder) {
        let html = '<option value="">' + esc(placeholder) + '</option>';
        (items || []).forEach(function (it) {
            html += '<option value="' + esc(it.id) + '">' + esc(it.nombre) + '</option>';
        });
        return html;
    }

    function construirFiltrosDinamicos(rep) {
        const form = document.getElementById('roFiltrosForm');
        const filtros = Array.isArray(rep.filtros) ? rep.filtros : [];
        let html = '';

        filtros.forEach(function (f) {
            // Protección en interfaz: si el usuario solo tiene permiso propio (Cajero / Repartidor), nunca renderizar selector de empleado
            if ((f === 'cajero_id' || f === 'repartidor_id') && rep.solo_propio) {
                return;
            }
            if (f === 'fecha_inicio') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_fecha_inicio">Fecha Inicio</label>
                        <input type="date" id="ro_fecha_inicio" name="fecha_inicio" class="form-control" value="${esc(defaults.fecha_inicio || '')}" />
                    </div>`;
            } else if (f === 'fecha_fin') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_fecha_fin">Fecha Fin</label>
                        <input type="date" id="ro_fecha_fin" name="fecha_fin" class="form-control" value="${esc(defaults.fecha_fin || '')}" />
                    </div>`;
            } else if (f === 'cajero_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_cajero_id">Cajero / Vendedor</label>
                        <select id="ro_cajero_id" name="cajero_id" class="form-control">
                            ${construirSelectOpciones(listas.cajeros, 'Todos los cajeros')}
                        </select>
                    </div>`;
            } else if (f === 'repartidor_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_repartidor_id">Repartidor</label>
                        <select id="ro_repartidor_id" name="repartidor_id" class="form-control">
                            ${construirSelectOpciones(listas.repartidores, 'Todos los repartidores')}
                        </select>
                    </div>`;
            } else if (f === 'cliente_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_cliente_id">Cliente</label>
                        <select id="ro_cliente_id" name="cliente_id" class="form-control">
                            ${construirSelectOpciones(listas.clientes, 'Todos los clientes')}
                        </select>
                    </div>`;
            } else if (f === 'proveedor_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_proveedor_id">Proveedor / Suplidor</label>
                        <select id="ro_proveedor_id" name="proveedor_id" class="form-control">
                            ${construirSelectOpciones(listas.proveedores, 'Todos los proveedores')}
                        </select>
                    </div>`;
            } else if (f === 'cuenta_bancaria_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_cuenta_bancaria_id">Cuenta Bancaria</label>
                        <select id="ro_cuenta_bancaria_id" name="cuenta_bancaria_id" class="form-control">
                            ${construirSelectOpciones(listas.cuentas_bancarias, 'Todas las cuentas')}
                        </select>
                    </div>`;
            } else if (f === 'almacen_id') {
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_almacen_id">Almacén</label>
                        <select id="ro_almacen_id" name="almacen_id" class="form-control">
                            ${construirSelectOpciones(listas.almacenes, 'Todos los almacenes')}
                        </select>
                    </div>`;
            } else if (f === 'estado' && Array.isArray(rep.estados) && rep.estados.length > 0) {
                let opts = '<option value="">Todos los estados</option>';
                rep.estados.forEach(function (st) {
                    opts += '<option value="' + esc(st) + '">' + esc(st.replace(/_/g, ' ')) + '</option>';
                });
                html += `
                    <div class="form-group">
                        <label class="form-label" for="ro_estado">Estado</label>
                        <select id="ro_estado" name="estado" class="form-control">${opts}</select>
                    </div>`;
            }
        });

        html += `
            <div class="form-group ro-filtro-submit">
                <button type="button" class="btn btn-beige" onclick="limpiarFiltrosReporte()">↺ Limpiar</button>
            </div>`;

        form.innerHTML = html;

        // Disparar consulta automáticamente al cambiar cualquier filtro (select o fecha)
        form.querySelectorAll('select, input[type="date"]').forEach(function (ctrl) {
            ctrl.addEventListener('change', function () {
                consultarReporteActivo();
            });
        });
    }

    window.limpiarFiltrosReporte = function () {
        if (!reporteActivo || !catalogo[reporteActivo]) return;
        construirFiltrosDinamicos(catalogo[reporteActivo]);
        consultarReporteActivo();
    };

    function obtenerQueryParamsActivos() {
        const params = new URLSearchParams();
        params.set('reporte', reporteActivo || '');
        const form = document.getElementById('roFiltrosForm');
        if (form) {
            form.querySelectorAll('input[name], select[name]').forEach(function (el) {
                const val = String(el.value ?? '').trim();
                if (val !== '') {
                    params.set(el.name, val);
                }
            });
        }
        return params;
    }

    function habilitarAcciones(activo) {
        ['btnRoImprimir', 'btnRoPdf', 'btnRoCsv'].forEach(function (id) {
            const btn = document.getElementById(id);
            if (btn) btn.disabled = !activo;
        });
    }

    // =========================================================================
    // 3. CONSULTA FETCH A generar_reporte.php Y RENDERIZADO FLEXIBLE
    // =========================================================================
    window.consultarReporteActivo = async function () {
        if (!reporteActivo) return;

        const estadoEl = document.getElementById('roEstadoCarga');
        const totalEl = document.getElementById('roTotalFilas');
        const thead = document.getElementById('roTablaHead');
        const tbody = document.getElementById('roTablaBody');
        const kpiGrid = document.getElementById('roKpiGrid');

        estadoEl.textContent = 'Consultando datos...';
        tbody.innerHTML = '<tr><td colspan="10" style="text-align:center; padding:26px; color:#7a6b5d;">Cargando resultados...</td></tr>';
        habilitarAcciones(false);

        try {
            const params = obtenerQueryParamsActivos();
            params.set('_t', String(Date.now()));
            const resp = await fetch('generar_reporte.php?' + params.toString(), {
                method: 'GET',
                cache: 'no-store',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });

            const data = await resp.json();

            if (!resp.ok || !data.ok) {
                throw new Error(data.mensaje || ('Error HTTP ' + resp.status));
            }

            ultimaRespuesta = data;

            // Encabezado y membrete de impresión
            document.getElementById('roTituloActivo').textContent = data.titulo || 'Reporte Operativo';
            document.getElementById('roPeriodoActivo').textContent = 'Período: ' + (data.periodo || '—');
            document.getElementById('roPrintTitulo').textContent = data.titulo || 'Reporte Operativo';
            document.getElementById('roPrintPeriodo').textContent = 'Período: ' + (data.periodo || '—');

            // KPIs flexibles (si viene vacío [], se oculta)
            const kpis = Array.isArray(data.kpis) ? data.kpis : [];
            if (kpis.length === 0) {
                kpiGrid.style.display = 'none';
                kpiGrid.innerHTML = '';
            } else {
                kpiGrid.style.display = 'grid';
                kpiGrid.innerHTML = kpis.map(function (k) {
                    const color = esc(k.color || 'neutral');
                    return `
                        <div class="ro-kpi-card color-${color}">
                            <div class="ro-kpi-label">${esc(k.label)}</div>
                            <div class="ro-kpi-value">${esc(k.valor)}</div>
                        </div>`;
                }).join('');
            }

            // Tabla dinámica (columnas y filas)
            const columnas = Array.isArray(data.columnas) ? data.columnas : [];
            const filas = Array.isArray(data.filas) ? data.filas : [];

            thead.innerHTML = '<tr>' + columnas.map(function (col) {
                return '<th>' + esc(col) + '</th>';
            }).join('') + '</tr>';

            if (filas.length === 0) {
                tbody.innerHTML = '<tr><td colspan="' + Math.max(1, columnas.length) + '" style="text-align:center; padding:28px; color:#8a7b70;">No se encontraron registros para el período y filtros seleccionados.</td></tr>';
            } else {
                tbody.innerHTML = filas.map(function (fila) {
                    return '<tr>' + columnas.map(function (colNombre, idx) {
                        const val = fila[idx] ?? '';
                        return '<td>' + formatearCeldaVisual(colNombre, val) + '</td>';
                    }).join('') + '</tr>';
                }).join('');
            }

            estadoEl.textContent = 'Consulta completada • ' + (data.periodo || '');
            totalEl.textContent = filas.length + (filas.length === 1 ? ' registro' : ' registros');
            habilitarAcciones(true);
        } catch (err) {
            kpiGrid.style.display = 'none';
            kpiGrid.innerHTML = '';
            thead.innerHTML = '';
            tbody.innerHTML = '<tr><td style="text-align:center; padding:26px; color:#b71c1c; font-weight:600;">⚠️ ' + esc(err.message) + '</td></tr>';
            estadoEl.textContent = 'Error en la consulta';
            totalEl.textContent = '0 registros';
            if (typeof window.mostrarToastSistema === 'function') {
                window.mostrarToastSistema('⚠️ ' + err.message);
            }
        }
    };

    function formatearCeldaVisual(colNombre, val) {
        const colUp = String(colNombre || '').toUpperCase();
        const txt = String(val ?? '');

        if (colUp === 'ESTADO' || colUp === 'TIPO MOVIMIENTO') {
            const vUp = txt.toUpperCase();
            let cls = 'ro-badge-muted';
            if (['EMITIDA', 'PAGADA', 'COMPLETADA', 'ENTREGADO', 'ENTREGADA', 'LIQUIDADA', 'CERRADA', 'CONVERTIDA_A_FACTURA', 'ACTIVA', 'TRANSFERENCIA_ENTRADA', 'CHEQUE_ENTRADA'].includes(vUp)) {
                cls = 'ro-badge-ok';
            } else if (['PENDIENTE', 'PAGADA_PARCIAL', 'RECIBIDA_PARCIAL', 'EN_CAMINO', 'EN_TRANSITO', 'EN_CUADRE', 'DESPACHADA', 'PROGRAMADA'].includes(vUp)) {
                cls = 'ro-badge-warn';
            } else if (['ANULADA', 'CANCELADA', 'CANCELADO', 'VENCIDA', 'INCOBRABLE', 'TRANSFERENCIA_SALIDA', 'CHEQUE_SALIDA'].includes(vUp)) {
                cls = 'ro-badge-err';
            } else if (['ABIERTA', 'RESUMEN'].includes(vUp)) {
                cls = 'ro-badge-info';
            }
            return '<span class="ro-badge ' + cls + '">' + esc(txt.replace(/_/g, ' ')) + '</span>';
        }

        return esc(txt);
    }

    // =========================================================================
    // 4. IMPRIMIR (VÍA PDF OFICIAL), VER PDF Y EXCEL/CSV (UTF-8 BOM)
    // =========================================================================
    window.imprimirReporteOperativo = function () {
        if (!reporteActivo) return;
        const params = obtenerQueryParamsActivos();
        const urlPdf = 'PDF/exportar_pdf.php?' + params.toString();
        if (typeof window.imprimirPdfDirecto === 'function') {
            window.imprimirPdfDirecto(urlPdf);
        } else {
            window.open(urlPdf, '_blank');
        }
    };

    window.exportarPdfReporteOperativo = function () {
        if (!reporteActivo) return;
        const params = obtenerQueryParamsActivos();
        window.open('PDF/exportar_pdf.php?' + params.toString(), '_blank');
    };

    window.exportarCsvReporteOperativo = function () {
        if (!ultimaRespuesta || !Array.isArray(ultimaRespuesta.columnas)) return;

        const columnas = ultimaRespuesta.columnas;
        const filas = Array.isArray(ultimaRespuesta.filas) ? ultimaRespuesta.filas : [];

        const escaparCsv = function (celda) {
            const s = String(celda ?? '').replace(/\r?\n/g, ' ');
            if (/[",;]/.test(s)) {
                return '"' + s.replace(/"/g, '""') + '"';
            }
            return s;
        };

        const lineas = [];
        lineas.push(columnas.map(escaparCsv).join(','));
        filas.forEach(function (fila) {
            lineas.push(columnas.map(function (_, i) {
                return escaparCsv(fila[i] ?? '');
            }).join(','));
        });

        // BOM UTF-8 (\uFEFF) para conservar tildes, ñ y RD$ en Excel
        const csvContent = '\uFEFF' + lineas.join('\r\n');
        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);

        const hoy = new Date();
        const fechaStr = hoy.getFullYear()
            + String(hoy.getMonth() + 1).padStart(2, '0')
            + String(hoy.getDate()).padStart(2, '0');
        const codigo = (ultimaRespuesta.reporte || reporteActivo || 'reporte').replace(/[^a-zA-Z0-9_-]/g, '_');

        const a = document.createElement('a');
        a.href = url;
        a.download = codigo + '_' + fechaStr + '.csv';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        URL.revokeObjectURL(url);
    };
})();
