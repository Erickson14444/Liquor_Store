/**
 * ============================================================================
 * Motor Global de Diálogos y Confirmaciones (UI Modals)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: assets/ui_dialogos.js
 * ============================================================================
 */
(function (global) {
    'use strict';

    if (global.__HI_UI_DIALOGOS_CARGADO__) return;
    global.__HI_UI_DIALOGOS_CARGADO__ = true;

    const nativeAlert = typeof global.alert === 'function' ? global.alert.bind(global) : null;
    let colaDialogos = Promise.resolve();

    function escaparHtml(texto) {
        return String(texto ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatearContenido(texto, esHtml) {
        const str = String(texto ?? '');
        const base = esHtml ? str : escaparHtml(str);
        return base.replace(/\r?\n/g, '<br>');
    }

    function inyectarEstilos() {
        if (document.getElementById('hi-dialog-styles')) return;

        const style = document.createElement('style');
        style.id = 'hi-dialog-styles';
        style.textContent = `
            .hi-dialog-overlay {
                display: none;
                position: fixed;
                inset: 0;
                z-index: 999999;
                align-items: center;
                justify-content: center;
                padding: 16px;
                background: rgba(20, 14, 9, 0.65);
                backdrop-filter: blur(4px);
                box-sizing: border-box;
            }
            .hi-dialog-overlay.open {
                display: flex;
            }
            .hi-dialog-box {
                width: 100%;
                max-width: 410px;
                background: #ffffff;
                border-radius: 14px;
                border: 1.5px solid #d4c1a7;
                box-shadow: 0 20px 50px rgba(28, 18, 12, 0.38);
                overflow: hidden;
                text-align: center;
                font-family: 'DM Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
                animation: hiDialogPop 0.2s ease-out;
            }
            @keyframes hiDialogPop {
                from { opacity: 0; transform: scale(0.93) translateY(8px); }
                to   { opacity: 1; transform: scale(1) translateY(0); }
            }
            .hi-dialog-icon-wrap {
                padding-top: 22px;
            }
            .hi-dialog-icon {
                width: 52px;
                height: 52px;
                border-radius: 50%;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 24px;
                font-weight: 700;
                margin: 0 auto;
            }
            .hi-dialog-icon.exito       { background: #eaf5ea; border: 2px solid #82c785; color: #2e7d32; }
            .hi-dialog-icon.error,
            .hi-dialog-icon.peligro     { background: #fdeeee; border: 2px solid #f59e9e; color: #c62828; }
            .hi-dialog-icon.advertencia,
            .hi-dialog-icon.pregunta    { background: #fff8e6; border: 2px solid #f5cf7a; color: #b78103; }
            .hi-dialog-icon.info        { background: #f5f0e8; border: 2px solid #d4c0a5; color: #7f5e39; }
            .hi-dialog-body {
                padding: 10px 24px 20px;
            }
            .hi-dialog-title {
                margin: 0 0 8px 0;
                font-family: Georgia, 'Playfair Display', serif;
                font-size: 1.18rem;
                font-weight: 700;
                color: #211813;
            }
            .hi-dialog-text {
                font-size: 0.91rem;
                color: #554436;
                line-height: 1.52;
                word-break: break-word;
            }
            .hi-dialog-detail {
                display: none;
                margin-top: 10px;
                padding: 8px 11px;
                font-size: 0.82rem;
                color: #735d48;
                background: #faf5ee;
                border: 1px solid #ebdcc5;
                border-radius: 6px;
                line-height: 1.45;
            }
            .hi-dialog-footer {
                background: #fbf8f3;
                border-top: 1px solid #ebdcc5;
                padding: 13px 20px;
                display: flex;
                justify-content: center;
                gap: 10px;
            }
            .hi-dialog-btn {
                min-width: 112px;
                padding: 8px 20px;
                border-radius: 7px;
                font-size: 0.88rem;
                font-weight: 700;
                cursor: pointer;
                transition: transform 0.12s ease, filter 0.15s ease;
                border: 1px solid transparent;
            }
            .hi-dialog-btn:hover {
                filter: brightness(0.96);
                transform: translateY(-1px);
            }
            .hi-dialog-btn:focus {
                outline: 2px solid #d4a359;
                outline-offset: 2px;
            }
            .hi-dialog-btn-cancel {
                background: #ffffff;
                color: #554436;
                border-color: #d4c1a7;
                font-weight: 600;
            }
            .hi-dialog-btn-ok {
                background: #a66e2e;
                color: #ffffff;
                border-color: #8f5c23;
                box-shadow: 0 2px 6px rgba(166, 110, 46, 0.25);
            }
            .hi-dialog-btn-ok.peligro {
                background: #c62828;
                border-color: #a31d1d;
                box-shadow: 0 2px 6px rgba(198, 40, 40, 0.25);
            }
        `;
        document.head.appendChild(style);
    }

    function obtenerEstructuraModal() {
        inyectarEstilos();
        let overlay = document.getElementById('hiDialogGlobalOverlay');
        if (!overlay) {
            overlay = document.createElement('div');
            overlay.id = 'hiDialogGlobalOverlay';
            overlay.className = 'hi-dialog-overlay';
            overlay.setAttribute('role', 'dialog');
            overlay.setAttribute('aria-modal', 'true');
            overlay.innerHTML = `
                <div class="hi-dialog-box">
                    <div class="hi-dialog-icon-wrap" id="hiDialogIconWrap"></div>
                    <div class="hi-dialog-body">
                        <h3 class="hi-dialog-title" id="hiDialogTitle"></h3>
                        <div class="hi-dialog-text" id="hiDialogText"></div>
                        <div class="hi-dialog-detail" id="hiDialogDetail"></div>
                    </div>
                    <div class="hi-dialog-footer">
                        <button type="button" class="hi-dialog-btn hi-dialog-btn-cancel" id="hiDialogBtnCancel">Cancelar</button>
                        <button type="button" class="hi-dialog-btn hi-dialog-btn-ok" id="hiDialogBtnOk">Aceptar</button>
                    </div>
                </div>
            `;
            document.body.appendChild(overlay);
        }
        return overlay;
    }

    function abrirDialogoGlobal(opciones = {}) {
        const ejecutar = () => new Promise((resolve) => {
            if (!document.body) {
                if (nativeAlert && opciones.mensaje) nativeAlert(String(opciones.mensaje));
                resolve(true);
                return;
            }

            const {
                tipo = 'info',            // 'exito' | 'error' | 'advertencia' | 'pregunta' | 'peligro' | 'info'
                titulo = '',
                mensaje = '',
                detalle = '',
                esConfirmacion = false,
                esHtml = false,
                textoBoton = '',
                textoCancelar = 'Cancelar',
                alConfirmar = null,
                alCancelar = null,
                alCerrar = null
            } = opciones;

            const overlay = obtenerEstructuraModal();
            const iconWrap = document.getElementById('hiDialogIconWrap');
            const titleEl = document.getElementById('hiDialogTitle');
            const textEl = document.getElementById('hiDialogText');
            const detailEl = document.getElementById('hiDialogDetail');
            const btnOk = document.getElementById('hiDialogBtnOk');
            const btnCancel = document.getElementById('hiDialogBtnCancel');

            const mapasVisuales = {
                exito: { simbolo: '✓', titulo: '¡Operación Exitosa!' },
                error: { simbolo: '✕', titulo: 'Atención' },
                peligro: { simbolo: '⚠️', titulo: 'Confirmar Acción' },
                advertencia: { simbolo: '⚠️', titulo: esConfirmacion ? 'Confirmación' : 'Información Requerida' },
                pregunta: { simbolo: '?', titulo: 'Confirmación' },
                info: { simbolo: 'ℹ', titulo: 'Aviso del Sistema' }
            };
            const cfg = mapasVisuales[tipo] || mapasVisuales.info;

            iconWrap.innerHTML = `<div class="hi-dialog-icon ${escaparHtml(tipo)}">${cfg.simbolo}</div>`;
            titleEl.textContent = titulo || cfg.titulo;
            textEl.innerHTML = formatearContenido(mensaje, esHtml);

            if (detalle && String(detalle).trim() !== '') {
                detailEl.innerHTML = formatearContenido(detalle, esHtml);
                detailEl.style.display = 'block';
            } else {
                detailEl.style.display = 'none';
                detailEl.innerHTML = '';
            }

            btnOk.textContent = textoBoton || (esConfirmacion ? 'Confirmar' : 'Aceptar');
            btnOk.classList.toggle('peligro', tipo === 'peligro' || (tipo === 'error' && esConfirmacion));

            btnCancel.style.display = esConfirmacion ? 'inline-block' : 'none';
            btnCancel.textContent = textoCancelar || 'Cancelar';

            let resuelto = false;
            const cerrar = (aceptado) => {
                if (resuelto) return;
                resuelto = true;
                overlay.classList.remove('open');
                document.removeEventListener('keydown', onKeyDown);

                if (esConfirmacion) {
                    if (aceptado && typeof alConfirmar === 'function') alConfirmar();
                    if (!aceptado && typeof alCancelar === 'function') alCancelar();
                } else if (typeof alCerrar === 'function') {
                    alCerrar();
                }
                resolve(aceptado);
            };

            const onKeyDown = (e) => {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    cerrar(false);
                }
            };

            btnOk.onclick = () => cerrar(true);
            btnCancel.onclick = () => cerrar(false);
            overlay.onclick = (e) => {
                if (e.target === overlay && !esConfirmacion) cerrar(true);
            };

            document.addEventListener('keydown', onKeyDown);
            overlay.classList.add('open');
            setTimeout(() => btnOk.focus(), 20);
        });

        const promesa = colaDialogos.then(ejecutar, ejecutar);
        colaDialogos = promesa.then(() => { }, () => { });
        return promesa;
    }

    /**
     * Confirmación asíncrona global (reemplazo moderno de confirm()).
     * Uso: if (!(await confirmarSistema('¿Estás seguro de que deseas cancelar?'))) return;
     */
    global.confirmarSistema = function (mensaje, opciones = {}) {
        return abrirDialogoGlobal({
            tipo: 'pregunta',
            titulo: 'Confirmación',
            textoBoton: 'Sí, continuar',
            textoCancelar: 'Cancelar',
            ...opciones,
            mensaje,
            esConfirmacion: true
        });
    };

    /**
     * Alerta asíncrona global (reemplazo moderno de alert()).
     * Uso: await alertaSistema('Registro guardado correctamente.', { tipo: 'exito' });
     */
    global.alertaSistema = function (mensaje, opciones = {}) {
        return abrirDialogoGlobal({
            tipo: 'info',
            textoBoton: 'Aceptar',
            ...opciones,
            mensaje,
            esConfirmacion: false
        });
    };

    /**
     * Compatibilidad con mostrarMensajeModal() usado en Compras/Recepciones.
     * Soporta callbacks (alConfirmar / alCerrar) y también devuelve Promise.
     */
    global.mostrarMensajeModal = function (opciones = {}) {
        return abrirDialogoGlobal({
            esHtml: true,
            ...opciones
        });
    };

    /**
     * Reemplazo automático de window.alert() para eliminar el cuadro "localhost dice".
     * Detecta tipo de mensaje por palabras/emojis comunes.
     */
    global._nativeAlert = nativeAlert;
    global.alert = function (mensaje) {
        const txt = String(mensaje ?? '');
        let tipo = 'info';
        let titulo = 'Aviso del Sistema';

        if (/^(✅|¡?éxito|operaci[oó]n exitosa)/i.test(txt) || /🎁|cup[oó]n/i.test(txt)) {
            tipo = 'exito';
            titulo = /cup[oó]n/i.test(txt) ? 'Cupón Generado' : '¡Operación Exitosa!';
        } else if (/^(❌|error\b)/i.test(txt)) {
            tipo = 'error';
            titulo = 'Error';
        } else if (/^(⚠️|atenci[oó]n|advertencia)/i.test(txt)) {
            tipo = 'advertencia';
            titulo = 'Atención';
        }

        abrirDialogoGlobal({
            tipo,
            titulo,
            mensaje: txt,
            esConfirmacion: false,
            esHtml: false
        });
    };
})(window);