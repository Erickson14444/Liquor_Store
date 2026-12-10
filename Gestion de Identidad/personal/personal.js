const totalPersonalInicial = document.querySelectorAll('.fila-personal').length;

// ------------------------------------------
// MÁSCARAS Y FORMATOS DE ENTRADA
// ------------------------------------------
function formatearDocumento(input) {
  const tipo = document.getElementById('emp_tipo_documento').value;
  const ev = window.event;
  const isDelete = ev && ev.inputType && ev.inputType.startsWith('delete');
  let val = input.value.replace(/[^0-9]/g, '');

  if ((tipo === 'CEDULA' || tipo === 'RNC') && isDelete && input.dataset.prevDocDigits === val && val.length > 0) {
    val = val.slice(0, -1);
  }

  if (tipo === 'CEDULA') {
    if (val.length > 11) val = val.substring(0, 11);
    let formatted = '';
    if (val.length > 0) formatted += val.substring(0, Math.min(3, val.length));
    if (val.length > 3) formatted += '-' + val.substring(3, Math.min(10, val.length));
    if (val.length > 10) formatted += '-' + val.substring(10, 11);
    input.value = formatted;
    input.dataset.prevDocDigits = val;
  } else if (tipo === 'RNC') {
    if (val.length > 11) val = val.substring(0, 11);
    if (val.length <= 9) {
      let formatted = '';
      if (val.length > 0) formatted += val.substring(0, Math.min(1, val.length));
      if (val.length > 1) formatted += '-' + val.substring(1, Math.min(3, val.length));
      if (val.length > 3) formatted += '-' + val.substring(3, Math.min(8, val.length));
      if (val.length > 8) formatted += '-' + val.substring(8, 9);
      input.value = formatted;
    } else {
      input.value = val;
    }
    input.dataset.prevDocDigits = val;
  }
}

function formatearTelefono(input) {
  const ev = window.event;
  const isDelete = ev && ev.inputType && ev.inputType.startsWith('delete');
  let val = input.value.replace(/[^0-9]/g, '');

  if (isDelete && input.dataset.prevDigits === val && val.length > 0) {
    val = val.slice(0, -1);
  }

  if (val.length > 10) val = val.substring(0, 10);

  if (val.length > 6) {
    input.value = '(' + val.substring(0, 3) + ') ' + val.substring(3, 6) + '-' + val.substring(6, 10);
  } else if (val.length > 3) {
    input.value = '(' + val.substring(0, 3) + ') ' + val.substring(3);
  } else {
    input.value = val;
  }
  input.dataset.prevDigits = val;
}

function aplicarMascaraDocumento() {
  const input = document.getElementById('emp_documento_identidad');
  const tipo = document.getElementById('emp_tipo_documento').value;
  if (tipo === 'CEDULA') {
    input.placeholder = '000-0000000-0';
  } else if (tipo === 'RNC') {
    input.placeholder = '0-00-00000-0';
  } else {
    input.placeholder = 'Número de Pasaporte';
  }
  formatearDocumento(input);
}

// ------------------------------------------
// BÚSQUEDA LIVE DE TERCEROS (AUTOCOMPLETADO)
// ------------------------------------------
let debounceTercero = null;
function rellenarDatosPersonaEncontrada(p) {
  const feedback = document.getElementById('feedbackTercero');
  document.getElementById('emp_persona_id').value = p.persona_id;
  if (p.empleado_id) {
    document.getElementById('emp_empleado_id').value = p.empleado_id;
    document.getElementById('formAccionEmp').value = 'editar_empleado';
  }
  if (p.codigo_empleado) document.getElementById('emp_codigo_empleado').value = p.codigo_empleado;
  if (p.cargo) document.getElementById('emp_cargo').value = p.cargo;
  if (p.tipo_documento) document.getElementById('emp_tipo_documento').value = p.tipo_documento;
  if (p.documento_identidad) document.getElementById('emp_documento_identidad').value = p.documento_identidad;
  if (p.nombre_razon_social) document.getElementById('emp_nombre_razon_social').value = p.nombre_razon_social;
  if (p.telefono_principal) document.getElementById('emp_telefono_principal').value = p.telefono_principal;
  if (p.email) document.getElementById('emp_email').value = p.email;
  if (p.fecha_nacimiento) {
    const fnEmp = document.getElementById('emp_fecha_nacimiento');
    if (fnEmp) fnEmp.value = String(p.fecha_nacimiento).substring(0, 10);
  }
  if (p.fecha_ingreso) document.getElementById('emp_fecha_ingreso').value = p.fecha_ingreso;
  if (p.estado_laboral) document.getElementById('emp_estado_laboral').value = p.estado_laboral;

  feedback.style.display = 'block';
  feedback.textContent = 'Registro existente localizado';
  mostrarToast('Datos cargados automáticamente');
}

let debounceCodigoEmp = null;
function verificarEmpleadoPorCodigo(codVal) {
  clearTimeout(debounceCodigoEmp);
  const cod = (codVal || '').trim();
  if (cod.length < 3) return;
  debounceCodigoEmp = setTimeout(() => {
    fetch('procesar_personal.php?codigo=' + encodeURIComponent(cod))
      .then(r => r.json())
      .then(res => {
        if (res.encontrado && res.persona) {
          rellenarDatosPersonaEncontrada(res.persona);
        }
      })
      .catch(() => {});
  }, 300);
}

function verificarTerceroLive(doc) {
  clearTimeout(debounceTercero);
  const feedback = document.getElementById('feedbackTercero');
  const docLimpio = doc.replace(/[^0-9A-Za-z]/g, '');

  if (docLimpio.length < 9) {
    feedback.style.display = 'none';
    return;
  }

  debounceTercero = setTimeout(() => {
    fetch('procesar_personal.php?documento=' + encodeURIComponent(doc))
      .then(r => r.json())
      .then(res => {
        if (res.encontrado && res.persona) {
          rellenarDatosPersonaEncontrada(res.persona);
        } else {
          feedback.style.display = 'none';
        }
      })
      .catch(() => {});
  }, 300);
}

function verificarTerceroPorNombre(nombre) {
  const nom = (nombre || '').trim();
  const docActual = document.getElementById('emp_documento_identidad').value.trim();
  if (nom.length < 4 || docActual.length >= 9) return;

  fetch('procesar_personal.php?nombre=' + encodeURIComponent(nom))
    .then(r => r.json())
    .then(res => {
      if (res.encontrado && res.persona) {
        rellenarDatosPersonaEncontrada(res.persona);
      }
    })
    .catch(() => {});
}

// ------------------------------------------
// GESTIÓN DE MODAL: EMPLEADO
// ------------------------------------------
function actualizarRequisitoTelefonoCargo() {
  const cargo = (document.getElementById('emp_cargo')?.value || '').toLowerCase();
  const esConductor = cargo.includes('chofer') || cargo.includes('repartidor') || cargo.includes('delivery');
  const inpTel = document.getElementById('emp_telefono_principal');
  const lblTel = document.getElementById('lblEmpTelefono');
  if (inpTel) inpTel.required = esConductor;
  if (lblTel) lblTel.textContent = esConductor ? 'Teléfono Móvil *' : 'Teléfono Móvil';
}

function abrirModalEmpleado() {
  document.getElementById('formAccionEmp').value = 'crear_empleado';
  document.getElementById('modalTituloEmpleado').textContent = 'Nuevo Empleado';
  document.getElementById('emp_empleado_id').value = '';
  document.getElementById('emp_persona_id').value = '';
  document.getElementById('formEmpleado').reset();

  // Calcular correlativo sugerido evitando duplicar códigos existentes
  let maxNum = document.querySelectorAll('.fila-personal').length;
  document.querySelectorAll('.fila-personal .code-badge').forEach(el => {
    const m = (el.textContent || '').match(/(\d+)$/);
    if (m) maxNum = Math.max(maxNum, parseInt(m[1], 10));
  });
  const codSugerido = 'EMP-' + String(maxNum + 1).padStart(3, '0');
  document.getElementById('emp_codigo_empleado').value = codSugerido;
  document.getElementById('emp_fecha_ingreso').value = new Date().toISOString().split('T')[0];
  const fnEmpNew = document.getElementById('emp_fecha_nacimiento');
  if (fnEmpNew) { fnEmpNew.value = ''; fnEmpNew.required = true; }
  document.getElementById('feedbackTercero').style.display = 'none';
  actualizarRequisitoTelefonoCargo();

  document.getElementById('btnGuardarEmpleado').textContent = 'Guardar Empleado';
  document.getElementById('modalEmpleado').classList.add('open');
  setTimeout(() => document.getElementById('emp_documento_identidad').focus(), 100);
}

function editarEmpleado(emp) {
  document.getElementById('formAccionEmp').value = 'editar_empleado';
  document.getElementById('modalTituloEmpleado').textContent = 'Editar Empleado (' + emp.codigo_empleado + ')';
  document.getElementById('emp_empleado_id').value = emp.empleado_id;
  document.getElementById('emp_persona_id').value = emp.persona_id;
  document.getElementById('emp_codigo_empleado').value = emp.codigo_empleado;
  const mapaCargos = {
    'Cajero POS': 'Cajero',
    'Sommelier / Asesor': 'Asesor',
    'Contador / Auditor': 'Contador',
    'Seguridad / Control': 'Seguridad'
  };
  document.getElementById('emp_cargo').value = mapaCargos[emp.cargo] || emp.cargo;
  document.getElementById('emp_tipo_documento').value = (emp.tipo_documento === 'PASAPORTE') ? 'PASAPORTE' : 'CEDULA';
  document.getElementById('emp_documento_identidad').value = emp.documento_identidad;
  document.getElementById('emp_nombre_razon_social').value = emp.nombre_razon_social;
  document.getElementById('emp_telefono_principal').value = emp.telefono_principal || '';
  document.getElementById('emp_email').value = emp.email || '';
  const fnEmpEdit = document.getElementById('emp_fecha_nacimiento');
  if (fnEmpEdit) {
    fnEmpEdit.value = emp.fecha_nacimiento ? String(emp.fecha_nacimiento).substring(0, 10) : '';
    fnEmpEdit.required = false;
  }
  document.getElementById('emp_fecha_ingreso').value = emp.fecha_ingreso || new Date().toISOString().split('T')[0];
  document.getElementById('emp_estado_laboral').value = emp.estado_laboral || 'ACTIVO';
  document.getElementById('feedbackTercero').style.display = 'none';
  actualizarRequisitoTelefonoCargo();

  document.getElementById('btnGuardarEmpleado').textContent = 'Guardar Cambios';
  document.getElementById('modalEmpleado').classList.add('open');
  setTimeout(() => document.getElementById('emp_nombre_razon_social').focus(), 100);
}

async function cerrarModalEmpleado(forzar = false) {
  if (!forzar && typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Cancelar operación?',
      mensaje: '¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.',
      textoConfirmar: 'Sí, Cancelar',
      textoCancelar: 'Volver'
    });
    if (!ok) return;
  }
  document.getElementById('modalEmpleado').classList.remove('open');
}

function cerrarSiFondoEmpleado(e) {
  if (e.target.id === 'modalEmpleado') cerrarModalEmpleado();
}

function guardarEmpleado(e) {
  e.preventDefault();
  const form = document.getElementById('formEmpleado');
  const fd = new FormData(form);
  fd.append('format', 'json');

  const btn = document.getElementById('btnGuardarEmpleado');
  btn.disabled = true;
  btn.textContent = 'Guardando...';

  fetch('procesar_personal.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      btn.disabled = false;
      if (res.status === 'success') {
        cerrarModalEmpleado(true);
        mostrarToast(res.message);
        setTimeout(() => location.href = 'personal.php?msg=' + encodeURIComponent(res.message) + '&tipo=exito', 400);
      } else {
        btn.textContent = (document.getElementById('formAccionEmp').value === 'editar_empleado') ? 'Guardar Cambios' : 'Guardar Empleado';
        mostrarToast('⚠️ ' + (res.message || 'Error al procesar empleado'));
      }
    })
    .catch(err => {
      btn.disabled = false;
      btn.textContent = 'Guardar';
      console.error(err);
      mostrarToast('⚠️ Error de conexión con el servidor.');
    });
}

async function cambiarEstadoEmpleado(id, nuevoEstado) {
  const accionTexto = (nuevoEstado === 'ACTIVO') ? 'activar' : 'desactivar';
  if (typeof confirmarAccionSistema === 'function') {
    const ok = await confirmarAccionSistema({
      titulo: '¿Cambiar estado laboral?',
      mensaje: '¿Deseas ' + accionTexto + ' este empleado en nómina?',
      textoConfirmar: 'Sí, ' + (nuevoEstado === 'ACTIVO' ? 'Activar' : 'Desactivar'),
      textoCancelar: 'Cancelar'
    });
    if (!ok) return;
  }

  const fd = new FormData();
  fd.append('accion', 'cambiar_estado_empleado');
  fd.append('empleado_id', id);
  fd.append('nuevo_estado', nuevoEstado);
  fd.append('format', 'json');

  fetch('procesar_personal.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(res => {
      if (res.status === 'success') {
        mostrarToast(res.message);
        setTimeout(() => location.href = 'personal.php?msg=' + encodeURIComponent(res.message) + '&tipo=exito', 350);
      } else {
        mostrarToast('⚠️ ' + (res.message || 'Error al cambiar estado'));
      }
    })
    .catch(() => mostrarToast('⚠️ Error de conexión.'));
}

// ------------------------------------------
// FILTRO EN VIVO
// ------------------------------------------
function filtrarPersonal() {
  const q = document.getElementById('buscarPersonal').value.toLowerCase().trim();
  const filas = document.querySelectorAll('.fila-personal');
  let visibles = 0;

  filas.forEach(f => {
    const texto = f.getAttribute('data-busqueda') || '';
    if (texto.includes(q)) {
      f.style.display = '';
      visibles++;
    } else {
      f.style.display = 'none';
    }
  });

  document.getElementById('countPersonal').textContent = visibles + ' de ' + totalPersonalInicial + ' empleados';
  document.getElementById('footerPersonal').textContent = 'Mostrando ' + visibles + ' de ' + totalPersonalInicial + ' empleados';
}

document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && document.getElementById('modalEmpleado')?.classList.contains('open')) {
    cerrarModalEmpleado();
  }
});

function mostrarToast(msg) {
  const t = document.getElementById('toast');
  if (!t) return;
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(() => t.classList.remove('show'), 3200);
}

(() => {
  const _urlMsg = new URLSearchParams(window.location.search).get('msg');
  if (_urlMsg && typeof mostrarToast === 'function') mostrarToast(_urlMsg);

  const elNomEmp = document.getElementById('emp_nombre_razon_social');
  if (elNomEmp) {
    elNomEmp.addEventListener('input', function () {
      if (this.value.length > 0) {
        const pos = this.selectionStart;
        this.value = this.value.charAt(0).toUpperCase() + this.value.slice(1);
        if (typeof pos === 'number') this.setSelectionRange(pos, pos);
      }
    });
  }
})();
