/**
 * ============================================================================
 * Lógica de Interfaz — Mantenimiento de Horarios de Empleados
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * ============================================================================
 */

const DIAS_SEMANA = {
  1: "Lunes",
  2: "Martes",
  3: "Miércoles",
  4: "Jueves",
  5: "Viernes",
  6: "Sábado",
  7: "Domingo",
};

const datosEl = document.getElementById("datosHorarios");
let horariosData = [];
try {
  horariosData = JSON.parse(datosEl?.dataset?.horarios || "[]");
} catch (e) {
  horariosData = [];
}

const tablaBody = document.getElementById("tablaBody");
const badgeCount = document.getElementById("badgeCount");
const footerCount = document.getElementById("footerCount");
const inputBuscar = document.getElementById("inputBuscar");
const filtroDiaSemana = document.getElementById("filtroDiaSemana");

const modalHorario = document.getElementById("modalHorario");
const formHorario = document.getElementById("formHorario");
const modalHorarioTitle = document.getElementById("modalHorarioTitle");
const btnGuardarHorario = document.getElementById("btnGuardarHorario");
const horOrigEmpleadoId = document.getElementById("horOrigEmpleadoId");
const horOrigDiaSemana = document.getElementById("horOrigDiaSemana");
const horOrigHoraInicio = document.getElementById("horOrigHoraInicio");
const horEmpleadoId = document.getElementById("horEmpleadoId");
const horHoraInicio = document.getElementById("horHoraInicio");
const horHoraFin = document.getElementById("horHoraFin");

function escapeHtml(str) {
  return String(str ?? "")
    .replace(/&/g, "&amp;")
    .replace(/</g, "&lt;")
    .replace(/>/g, "&gt;")
    .replace(/"/g, "&quot;")
    .replace(/'/g, "&#39;");
}

function escapeJs(str) {
  return String(str ?? "").replace(/\\/g, "\\\\").replace(/'/g, "\\'");
}

function showToast(mensaje, esError = false) {
  if (typeof window.mostrarToastSistema === "function") {
    window.mostrarToastSistema(esError ? "⚠️ " + mensaje : "✅ " + mensaje);
  } else {
    alert(mensaje);
  }
}

function filtrarDatos() {
  renderTabla();
}

function renderTabla() {
  const q = (inputBuscar ? inputBuscar.value : "").trim().toLowerCase();
  const diaFiltro = filtroDiaSemana ? filtroDiaSemana.value.trim() : "";

  const filtrados = horariosData.filter((item) => {
    if (diaFiltro !== "" && String(item.dia_semana) !== diaFiltro) {
      return false;
    }
    if (!q) return true;
    const diaNombre = (DIAS_SEMANA[Number(item.dia_semana)] || "").toLowerCase();
    return (
      (item.nombre_razon_social || "").toLowerCase().includes(q) ||
      (item.codigo_empleado || "").toLowerCase().includes(q) ||
      (item.cargo || "").toLowerCase().includes(q) ||
      (item.estado_laboral || "").toLowerCase().includes(q) ||
      diaNombre.includes(q) ||
      (item.hora_inicio || "").includes(q) ||
      (item.hora_fin || "").includes(q)
    );
  });

  tablaBody.innerHTML = "";

  if (filtrados.length === 0) {
    tablaBody.innerHTML = `
      <tr>
        <td colspan="6" style="text-align: center; padding: 32px; color: var(--text-muted);">
          No hay horarios de empleados asignados que coincidan con el filtro actual.
        </td>
      </tr>
    `;
    badgeCount.textContent = "0 horarios";
    footerCount.textContent = "Mostrando 0 horarios de trabajo";
    return;
  }

  filtrados.forEach((item) => {
    const diaNum = Number(item.dia_semana);
    const diaTexto = DIAS_SEMANA[diaNum] || `Día ${diaNum}`;
    const estado = String(item.estado_laboral || "ACTIVO").toUpperCase();
    const colorEstado = estado === "ACTIVO" ? "#2e7d32" : "#b78103";

    const tr = document.createElement("tr");
    tr.innerHTML = `
      <td>
        <div style="font-weight: 700; color: var(--text-dark);">${escapeHtml(item.nombre_razon_social)}</div>
        <div style="font-size: 0.78rem; color: var(--text-muted);">
          <span class="code-inline">${escapeHtml(item.codigo_empleado)}</span>
        </div>
      </td>
      <td>
        <div style="font-weight: 600; font-size: 0.86rem; color: var(--text-dark);">👔 ${escapeHtml(item.cargo || "Empleado")}</div>
        <div style="font-size: 0.75rem; color: var(--text-muted);">
          Estado: <strong style="color: ${colorEstado};">${escapeHtml(estado)}</strong>
        </div>
      </td>
      <td class="text-center">
        <span class="badge-dia-horario">${escapeHtml(diaTexto)}</span>
      </td>
      <td class="text-center">
        <span class="code-inline" style="font-weight: 600;">🕒 ${escapeHtml(item.hora_inicio)}</span>
      </td>
      <td class="text-center">
        <span class="code-inline" style="font-weight: 600;">🏁 ${escapeHtml(item.hora_fin)}</span>
      </td>
      <td style="text-align: right; white-space: nowrap;">
        <div class="action-btns">
          <button type="button" class="link-edit"
            onclick="abrirEditarHorario('${escapeJs(item.empleado_id)}', ${diaNum}, '${escapeJs(item.hora_inicio)}')">
            Editar
          </button>
          <button type="button" class="btn-sm btn-danger"
            onclick="eliminarHorario('${escapeJs(item.empleado_id)}', ${diaNum}, '${escapeJs(item.hora_inicio)}')">
            Eliminar
          </button>
        </div>
      </td>
    `;
    tablaBody.appendChild(tr);
  });

  badgeCount.textContent = `${filtrados.length} ${filtrados.length === 1 ? "horario" : "horarios"}`;
  footerCount.textContent = `Mostrando ${filtrados.length} de ${horariosData.length} horarios asignados`;
}

// ============================================================================
// CONTROLES DEL MODAL DE HORARIOS
// ============================================================================
function actualizarEstiloDias() {
  document.querySelectorAll("#gridDiasSemana .day-check-card").forEach((card) => {
    const chk = card.querySelector("input.chk-dia-horario");
    card.classList.toggle("checked", Boolean(chk && chk.checked));
  });
}

function seleccionarDiasPreset(diasArray) {
  const setDias = new Set((diasArray || []).map(Number));
  document.querySelectorAll("#gridDiasSemana input.chk-dia-horario").forEach((chk) => {
    chk.checked = setDias.has(Number(chk.value));
  });
  actualizarEstiloDias();
}

function obtenerDiasSeleccionados() {
  const seleccionados = [];
  document.querySelectorAll("#gridDiasSemana input.chk-dia-horario:checked").forEach((chk) => {
    const num = parseInt(chk.value, 10);
    if (num >= 1 && num <= 7) seleccionados.push(num);
  });
  return seleccionados;
}

function abrirModalNuevo() {
  formHorario.reset();
  horOrigEmpleadoId.value = "";
  horOrigDiaSemana.value = "";
  horOrigHoraInicio.value = "";
  seleccionarDiasPreset([]);
  horHoraInicio.value = "08:00";
  horHoraFin.value = "17:00";
  modalHorarioTitle.textContent = "Asignar Horario de Trabajo";
  btnGuardarHorario.textContent = "Guardar Horario";
  modalHorario.classList.add("open");
  horEmpleadoId.focus();
}

function abrirEditarHorario(empleadoId, diaSemana, horaInicio) {
  const item = horariosData.find(
    (h) =>
      String(h.empleado_id) === String(empleadoId) &&
      Number(h.dia_semana) === Number(diaSemana) &&
      String(h.hora_inicio) === String(horaInicio)
  );
  if (!item) return;

  horOrigEmpleadoId.value = item.empleado_id;
  horOrigDiaSemana.value = item.dia_semana;
  horOrigHoraInicio.value = item.hora_inicio;
  horEmpleadoId.value = item.empleado_id;
  seleccionarDiasPreset([Number(item.dia_semana)]);
  horHoraInicio.value = item.hora_inicio;
  horHoraFin.value = item.hora_fin;
  modalHorarioTitle.textContent = "Editar Horario de Trabajo";
  btnGuardarHorario.textContent = "Actualizar Horario";
  modalHorario.classList.add("open");
}

async function cerrarModalHorario(forzar = false) {
  if (
    !forzar &&
    typeof window.confirmarAccionSistema === "function" &&
    !(await confirmarAccionSistema({
      titulo: "¿Cancelar operación?",
      mensaje: "¿Estás seguro de que deseas cancelar? Se perderán los cambios no guardados.",
      textoConfirmar: "Sí, Cancelar",
      textoCancelar: "Volver",
    }))
  ) {
    return;
  }
  if (modalHorario) modalHorario.classList.remove("open");
}

async function guardarHorario(e) {
  e.preventDefault();
  const empleadoId = horEmpleadoId.value.trim();
  const diasSeleccionados = obtenerDiasSeleccionados();
  const horaInicio = horHoraInicio.value.trim();
  const horaFin = horHoraFin.value.trim();

  if (!empleadoId || diasSeleccionados.length === 0 || !horaInicio || !horaFin) {
    showToast("Completa el empleado, al menos un día y las horas del turno.", true);
    return;
  }
  if (horaFin <= horaInicio) {
    showToast("La Hora de Fin debe ser posterior a la Hora de Inicio.", true);
    return;
  }

  const fd = new FormData();
  fd.append("action", "guardar_horario");
  fd.append("empleado_id", empleadoId);
  fd.append("dias_semana", diasSeleccionados.join(","));
  fd.append("hora_inicio", horaInicio);
  fd.append("hora_fin", horaFin);
  if (horOrigEmpleadoId.value) {
    fd.append("orig_empleado_id", horOrigEmpleadoId.value);
    fd.append("orig_dia_semana", horOrigDiaSemana.value);
    fd.append("orig_hora_inicio", horOrigHoraInicio.value);
  }

  btnGuardarHorario.disabled = true;
  try {
    const res = await fetch("procesar_horarios.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.horarios)) {
        horariosData = data.horarios;
      }
      cerrarModalHorario(true);
      renderTabla();
      showToast(data.message || "Horario guardado correctamente.");
    } else {
      showToast(data.message || "No se pudo guardar el horario.", true);
    }
  } catch (err) {
    showToast("Error de conexión al guardar el horario.", true);
  } finally {
    btnGuardarHorario.disabled = false;
  }
}

async function eliminarHorario(empleadoId, diaSemana, horaInicio) {
  const diaTexto = DIAS_SEMANA[Number(diaSemana)] || `Día ${diaSemana}`;
  const confirmado =
    typeof window.confirmarAccionSistema === "function"
      ? await confirmarAccionSistema({
          titulo: "¿Eliminar Horario?",
          mensaje: `¿Estás seguro de que deseas eliminar el horario del día ${diaTexto} (${horaInicio})?`,
          textoConfirmar: "Sí, Eliminar",
          textoCancelar: "Cancelar",
          tipo: "peligro",
        })
      : confirm(`¿Eliminar el horario del día ${diaTexto} (${horaInicio})?`);

  if (!confirmado) return;

  const fd = new FormData();
  fd.append("action", "eliminar_horario");
  fd.append("empleado_id", empleadoId);
  fd.append("dia_semana", String(diaSemana));
  fd.append("hora_inicio", horaInicio);

  try {
    const res = await fetch("procesar_horarios.php", { method: "POST", body: fd });
    const data = await res.json();
    if (data.status === "success") {
      if (Array.isArray(data.horarios)) {
        horariosData = data.horarios;
      } else {
        horariosData = horariosData.filter(
          (h) =>
            !(
              String(h.empleado_id) === String(empleadoId) &&
              Number(h.dia_semana) === Number(diaSemana) &&
              String(h.hora_inicio) === String(horaInicio)
            )
        );
      }
      renderTabla();
      showToast(data.message || "Horario eliminado correctamente.");
    } else {
      showToast(data.message || "No se pudo eliminar el horario.", true);
    }
  } catch (err) {
    showToast("Error de conexión al eliminar el horario.", true);
  }
}

document.addEventListener("keydown", (e) => {
  if (e.key === "Escape" && modalHorario && modalHorario.classList.contains("open")) {
    cerrarModalHorario();
  }
});

// Render inicial
renderTabla();
