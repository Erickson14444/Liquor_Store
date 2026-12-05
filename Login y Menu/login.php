<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Al entrar al login, limpiar cualquier sesión o cookie previa para exigir usuario y contraseña siempre
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    @setcookie(session_name(), '', time() - 42000,
        $params["path"], $params["domain"],
        $params["secure"], $params["httponly"]
    );
}
if (!empty($_COOKIE)) {
    foreach ($_COOKIE as $k => $v) {
        @setcookie($k, '', time() - 42000, '/');
    }
}
@session_destroy();

require_once __DIR__ . '/../config/conexion.php';

$errorMsg = $_GET['error'] ?? null;
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Acceso al Sistema • House &amp; Ice</title>
  <link rel="stylesheet" href="styles.css">
  <link rel="stylesheet" href="../assets/responsive_mobile.css?v=1">
  <style>
    /* Ventana Modal Aparte: Autorización Supervisor (estilo ERP) */
    .sup-modal-overlay {
      display: none;
      position: fixed;
      inset: 0;
      z-index: 9999;
      background: rgba(15, 10, 6, 0.72);
      backdrop-filter: blur(5px);
      align-items: center;
      justify-content: center;
      padding: 18px;
    }
    .sup-modal-overlay.open {
      display: flex;
    }
    .sup-modal-dialog {
      width: 100%;
      max-width: 470px;
      background: #ffffff;
      border-radius: 14px;
      box-shadow: 0 24px 60px rgba(0, 0, 0, 0.45);
      border: 1px solid #e7d7be;
      overflow: hidden;
      animation: supPopIn 0.2s ease-out;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    @keyframes supPopIn {
      from { opacity: 0; transform: scale(0.94) translateY(8px); }
      to   { opacity: 1; transform: scale(1) translateY(0); }
    }
    .sup-modal-body {
      padding: 20px 22px 16px;
    }
    .sup-info-banner {
      display: flex;
      align-items: flex-start;
      gap: 9px;
      background: #fff8e7;
      border: 1px solid #efd395;
      color: #6b470c;
      border-radius: 9px;
      padding: 10px 12px;
      font-size: 0.84rem;
      line-height: 1.42;
      margin-bottom: 14px;
    }
    .sup-error-banner {
      display: none;
      align-items: center;
      gap: 8px;
      background: #fdeeee;
      border: 1px solid #f2b4b4;
      color: #a61c1c;
      border-radius: 8px;
      padding: 9px 12px;
      font-size: 0.83rem;
      font-weight: 600;
      margin-bottom: 12px;
    }
    .sup-auth-box {
      background: #fdf9f0;
      border: 1.5px solid #edd9a8;
      border-radius: 11px;
      padding: 15px 16px 14px;
    }
    .sup-auth-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding-bottom: 10px;
      margin-bottom: 13px;
      border-bottom: 1px solid #f0e1be;
    }
    .sup-auth-title {
      display: flex;
      align-items: center;
      gap: 7px;
      font-size: 0.86rem;
      font-weight: 800;
      color: #7c4d0f;
      letter-spacing: 0.03em;
      text-transform: uppercase;
    }
    .sup-auth-req {
      font-size: 0.78rem;
      font-weight: 700;
      color: #8c5a18;
    }
    .sup-field {
      margin-bottom: 12px;
    }
    .sup-field:last-child {
      margin-bottom: 0;
    }
    .sup-label {
      display: block;
      font-size: 0.74rem;
      font-weight: 700;
      color: #6e6255;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      margin-bottom: 6px;
    }
    .sup-label .req-star {
      color: #d93025;
      margin-left: 2px;
    }
    .sup-control {
      width: 100%;
      box-sizing: border-box;
      height: 41px;
      padding: 0 13px;
      border-radius: 8px;
      border: 1.5px solid #dfd3c0;
      background: #ffffff;
      color: #261c14;
      font-size: 0.9rem;
      font-family: inherit;
      outline: none;
      transition: border-color 0.16s ease, box-shadow 0.16s ease;
    }
    .sup-control:focus {
      border-color: #b87c2e;
      box-shadow: 0 0 0 3px rgba(184, 124, 46, 0.16);
    }
    .sup-control::placeholder {
      color: #9b8f82;
    }
    .sup-modal-footer {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
      padding: 13px 22px;
      background: #faf6ee;
      border-top: 1px solid #ece0cb;
    }
    .sup-btn-cancel {
      padding: 9px 18px;
      border-radius: 8px;
      border: 1px solid #d5c5ac;
      background: #ffffff;
      color: #3a2b1f;
      font-size: 0.88rem;
      font-weight: 600;
      cursor: pointer;
    }
    .sup-btn-cancel:hover {
      background: #f3ece0;
    }
    .sup-btn-confirm {
      padding: 9px 20px;
      border-radius: 8px;
      border: 1px solid #8c5920;
      background: #a66c27;
      color: #ffffff;
      font-size: 0.88rem;
      font-weight: 700;
      cursor: pointer;
      box-shadow: 0 2px 8px rgba(166, 108, 39, 0.28);
    }
    .sup-btn-confirm:hover {
      background: #915c1e;
    }
    .sup-btn-confirm:disabled {
      opacity: 0.65;
      cursor: not-allowed;
    }
  </style>
  <script>
    try {
      sessionStorage.removeItem('hi_tab_token');
      var sp = new URLSearchParams(window.location.search);
      if (sp.get('logged_out') === '1') {
        localStorage.setItem('hi_logout_ts', String(Date.now()));
      }
      if (window.location.search && window.history && window.history.replaceState) {
        window.history.replaceState({}, document.title, window.location.pathname);
      }
    } catch (e) {}
  </script>
</head>
<body class="login-body">

  <div class="login-card-compact">
    
    <!-- Encabezado Compacto y Elegante -->
    <div class="login-header-compact">
      <h1 class="brand-title-compact">HOUSE &amp; ICE</h1>
      <p class="brand-sub-compact">Sistema Administrativo • Acceso de Personal</p>
    </div>

    <!-- Alerta de Notificación de Error -->
    <div class="alert-compact error" id="loginAlertError" style="display: <?= $errorMsg ? 'flex' : 'none' ?>;">
      <span>⚠️</span>
      <span id="loginAlertErrorText"><?= htmlspecialchars((string) ($errorMsg ?? '')) ?></span>
    </div>

    <!-- Formulario de Login Limpio -->
    <form id="formLoginPrincipal" method="POST" action="procesar_login.php" autocomplete="off">
      <div class="form-group-compact">
        <label class="form-label-compact" for="usernameInput">Usuario / Correo / Código Empleado</label>
        <div class="input-wrap-compact">
          <span class="input-icon-svg">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
              <circle cx="12" cy="7" r="4"></circle>
            </svg>
          </span>
          <input 
            type="text" 
            name="username" 
            id="usernameInput" 
            class="form-control-compact" 
            placeholder="Ej. admin, admin1 o EMP-001" 
            value="" 
            required
            autofocus
            autocomplete="off"
          >
        </div>
      </div>

      <div class="form-group-compact">
        <label class="form-label-compact" for="passwordInput">Contraseña</label>
        <div class="input-wrap-compact">
          <span class="input-icon-svg">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
          </span>
          <input 
            type="password" 
            name="password" 
            id="passwordInput" 
            class="form-control-compact" 
            placeholder="••••••••••••" 
            required
            autocomplete="new-password"
          >
          <button type="button" class="password-toggle-compact" onclick="togglePasswordVisibility()" title="Mostrar u ocultar contraseña">
            <svg id="eyeSvg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
              <circle cx="12" cy="12" r="3"></circle>
            </svg>
          </button>
        </div>
      </div>

      <button type="submit" class="btn-submit-compact" id="submitBtn" style="margin-top: 8px;">
        <span id="submitBtnText">Iniciar Sesión</span>
        <span>→</span>
      </button>
    </form>

    <!-- Pie de Tarjeta -->
    <div class="card-bottom-compact" style="justify-content: center;">
      <span class="footer-meta-compact">House &amp; Ice S.R.L. • Santiago, R.D.</span>
    </div>

  </div>

  <!-- ========================================================================= -->
  <!-- VENTANA MODAL APARTE: AUTORIZACIÓN SUPERVISOR (FUERA DE HORARIO)          -->
  <!-- ========================================================================= -->
  <div class="sup-modal-overlay" id="modalAutorizacionHorario" onclick="if(event.target.id==='modalAutorizacionHorario') cerrarModalSupervisor()">
    <div class="sup-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="supAuthTitle">
      <form id="formAutorizacionSupervisor" autocomplete="off">
        <div class="sup-modal-body">
          <div class="sup-info-banner">
            <span>🕒</span>
            <span id="supHorarioMensaje">Estás fuera de tu horario laboral asignado.</span>
          </div>

          <div class="sup-error-banner" id="supModalError">
            <span>⚠️</span>
            <span id="supModalErrorText"></span>
          </div>

          <div class="sup-auth-box">
            <div class="sup-auth-header">
              <div class="sup-auth-title" id="supAuthTitle">
                <span>🛡️</span>
                <span>AUTORIZACIÓN SUPERVISOR</span>
              </div>
              <span class="sup-auth-req">Obligatorio</span>
            </div>

            <div class="sup-field">
              <label class="sup-label" for="supSelectModal">SUPERVISOR AUTORIZADO <span class="req-star">*</span></label>
              <select id="supSelectModal" class="sup-control" required>
                <option value="">-- Seleccionar Supervisor --</option>
              </select>
            </div>

            <div class="sup-field">
              <label class="sup-label" for="supPinModal">PIN NUMÉRICO <span class="req-star">*</span></label>
              <input
                type="password"
                id="supPinModal"
                class="sup-control"
                placeholder="PIN de 4 a 6 dígitos"
                inputmode="numeric"
                maxlength="12"
                required
                autocomplete="off"
              />
            </div>

            <div class="sup-field">
              <label class="sup-label" for="supMotivoModal">MOTIVO (COBERTURA / HORAS EXTRAS)</label>
              <input
                type="text"
                id="supMotivoModal"
                class="sup-control"
                placeholder="Ej. Cobertura de turno / Retorno de consignaciones"
                maxlength="150"
                autocomplete="off"
              />
            </div>
          </div>
        </div>

        <div class="sup-modal-footer">
          <button type="button" class="sup-btn-cancel" onclick="cerrarModalSupervisor()">Cancelar</button>
          <button type="submit" class="sup-btn-confirm" id="btnConfirmarSupervisor">Autorizar e Ingresar</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    let pwdVisible = false;
    function togglePasswordVisibility() {
      const pwdInput = document.getElementById('passwordInput');
      const eyeSvg = document.getElementById('eyeSvg');
      pwdVisible = !pwdVisible;

      if (pwdVisible) {
        pwdInput.type = 'text';
        eyeSvg.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';
      } else {
        pwdInput.type = 'password';
        eyeSvg.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle>';
      }
    }

    const formLogin = document.getElementById('formLoginPrincipal');
    const usernameInput = document.getElementById('usernameInput');
    const passwordInput = document.getElementById('passwordInput');
    const loginAlert = document.getElementById('loginAlertError');

    // Al presionar Enter en el campo Usuario, pasar el foco a Contraseña en lugar de enviar el formulario
    usernameInput.addEventListener('keydown', (e) => {
      if (e.key === 'Enter') {
        e.preventDefault();
        passwordInput.focus();
      }
    });
    const loginAlertText = document.getElementById('loginAlertErrorText');
    const submitBtn = document.getElementById('submitBtn');
    const submitBtnText = document.getElementById('submitBtnText');

    const modalSup = document.getElementById('modalAutorizacionHorario');
    const formSup = document.getElementById('formAutorizacionSupervisor');
    const supHorarioMsg = document.getElementById('supHorarioMensaje');
    const supModalError = document.getElementById('supModalError');
    const supModalErrorText = document.getElementById('supModalErrorText');
    const supSelect = document.getElementById('supSelectModal');
    const supPin = document.getElementById('supPinModal');
    const supMotivo = document.getElementById('supMotivoModal');
    const btnConfirmarSup = document.getElementById('btnConfirmarSupervisor');

    function mostrarErrorLogin(msg) {
      loginAlertText.textContent = msg || 'Error al iniciar sesión.';
      loginAlert.style.display = 'flex';
    }

    function ocultarErrorLogin() {
      loginAlert.style.display = 'none';
      loginAlertText.textContent = '';
    }

    function abrirModalSupervisor(mensaje, supervisores) {
      supHorarioMsg.textContent = mensaje || 'Estás fuera de tu horario laboral asignado.';
      supModalError.style.display = 'none';
      supModalErrorText.textContent = '';
      supPin.value = '';
      supMotivo.value = '';

      supSelect.innerHTML = '<option value="">-- Seleccionar Supervisor --</option>';
      (supervisores || []).forEach((s) => {
        const opt = document.createElement('option');
        opt.value = s.usuario_id;
        opt.textContent = s.roles_nombres
          ? `${s.nombre_completo} (${s.roles_nombres})`
          : s.nombre_completo;
        supSelect.appendChild(opt);
      });

      modalSup.classList.add('open');
      supSelect.focus();
    }

    function cerrarModalSupervisor() {
      modalSup.classList.remove('open');
      supPin.value = '';
      supMotivo.value = '';
      supModalError.style.display = 'none';
    }

    // Permitir solo números en el campo PIN
    supPin.addEventListener('input', () => {
      supPin.value = supPin.value.replace(/[^0-9]/g, '').slice(0, 12);
    });

    // Cerrar con Escape
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && modalSup.classList.contains('open')) {
        cerrarModalSupervisor();
      }
    });

    // Envío principal del Login por AJAX (mantiene la URL siempre limpia)
    formLogin.addEventListener('submit', async (e) => {
      e.preventDefault();
      ocultarErrorLogin();

      const fd = new FormData(formLogin);
      fd.append('ajax', '1');

      submitBtn.disabled = true;
      submitBtnText.textContent = 'Verificando...';

      try {
        const res = await fetch('procesar_login.php', {
          method: 'POST',
          body: fd,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();

        if (data.status === 'success' && data.redirect) {
          window.location.replace(data.redirect);
          return;
        }

        if (data.status === 'requiere_autorizacion') {
          abrirModalSupervisor(data.message, data.supervisores || []);
          return;
        }

        mostrarErrorLogin(data.message || 'No se pudo iniciar sesión.');
      } catch (err) {
        mostrarErrorLogin('Error de conexión con el servidor.');
      } finally {
        submitBtn.disabled = false;
        submitBtnText.textContent = 'Iniciar Sesión';
      }
    });

    // Envío de la ventana aparte de Autorización Supervisor
    formSup.addEventListener('submit', async (e) => {
      e.preventDefault();
      supModalError.style.display = 'none';

      if (!supSelect.value || !supPin.value.trim()) {
        supModalErrorText.textContent = 'Seleccione un supervisor e ingrese su PIN numérico.';
        supModalError.style.display = 'flex';
        return;
      }

      const fd = new FormData(formLogin);
      fd.append('ajax', '1');
      fd.append('supervisor_id', supSelect.value);
      fd.append('pin_supervisor', supPin.value.trim());
      fd.append('motivo_extra', supMotivo.value.trim());

      btnConfirmarSup.disabled = true;
      btnConfirmarSup.textContent = 'Autorizando...';

      try {
        const res = await fetch('procesar_login.php', {
          method: 'POST',
          body: fd,
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        const data = await res.json();

        if (data.status === 'success' && data.redirect) {
          window.location.replace(data.redirect);
          return;
        }

        supModalErrorText.textContent = data.message || 'PIN de autorización incorrecto.';
        supModalError.style.display = 'flex';
        supPin.value = '';
        supPin.focus();
      } catch (err) {
        supModalErrorText.textContent = 'Error de conexión al validar el PIN.';
        supModalError.style.display = 'flex';
      } finally {
        btnConfirmarSup.disabled = false;
        btnConfirmarSup.textContent = 'Autorizar e Ingresar';
      }
    });
  </script>
</body>
</html>
