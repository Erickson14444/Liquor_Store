<?php
/**
 * Procesador de Inicio de Sesión por Empleado
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Valida credenciales contra seguridad.usuarios, identidad.personas, identidad.empleados y seguridad.roles.
 * Incluye validación flexible de horario (identidad.empleado_horario) con autorización por PIN de Supervisor.
 */

require_once __DIR__ . '/../config/conexion.php';
require_once __DIR__ . '/../config/auditoria_helper.php';

$esAjax = (
    (isset($_POST['ajax']) && $_POST['ajax'] === '1')
    || (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest')
);

function responderLoginError(string $mensaje, bool $esAjax, array $extra = []): void
{
    if ($esAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge([
            'status' => 'error',
            'message' => $mensaje,
        ], $extra), JSON_UNESCAPED_UNICODE);
        exit;
    }
    header("Location: login.php?error=" . urlencode($mensaje));
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header("Location: login.php");
    exit;
}

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');
$cajaId   = max(1, intval($_POST['caja_id'] ?? 1));
$supervisorIdInput = trim($_POST['supervisor_id'] ?? '');
$pinSupervisorInput = trim($_POST['pin_supervisor'] ?? '');
$motivoExtraInput = trim($_POST['motivo_extra'] ?? '');

if (empty($username) || empty($password)) {
    responderLoginError("Por favor ingresa tu usuario y contraseña.", $esAjax);
}

try {
    if (!$pdo) {
        responderLoginError("No hay conexión activa con el servidor PostgreSQL.", $esAjax);
    }

    $sql = "
        SELECT u.usuario_id, u.username, u.password_hash, u.estado,
               p.persona_id, p.nombre_razon_social, p.nombre_comercial, p.email, p.documento_identidad,
               e.empleado_id, e.codigo_empleado, e.cargo, e.estado_laboral,
               r.rol_id, r.nombre AS rol_nombre
        FROM seguridad.usuarios u
        LEFT JOIN identidad.personas p ON u.persona_id = p.persona_id
        LEFT JOIN identidad.empleados e ON e.persona_id = p.persona_id
        LEFT JOIN seguridad.usuarios_roles ur ON u.usuario_id = ur.usuario_id
        LEFT JOIN seguridad.roles r ON ur.rol_id = r.rol_id
        WHERE LOWER(u.username) = LOWER(:identificador)
           OR LOWER(COALESCE(p.email, '')) = LOWER(:identificador)
           OR LOWER(COALESCE(e.codigo_empleado, '')) = LOWER(:identificador)
        LIMIT 1
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':identificador' => $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        responderLoginError("El usuario o código de empleado '{$username}' no existe.", $esAjax);
    }

    $estaActivo = (strtoupper($user['estado'] ?? '') === 'ACTIVO' || $user['estado'] === true || $user['estado'] === 't');
    if (!$estaActivo) {
        responderLoginError("Tu cuenta de usuario se encuentra inactiva o suspendida.", $esAjax);
    }

    if (!empty($user['estado_laboral']) && strtoupper($user['estado_laboral']) !== 'ACTIVO') {
        responderLoginError("El expediente laboral de este empleado no se encuentra ACTIVO.", $esAjax);
    }

    if (!password_verify($password, $user['password_hash'])) {
        try {
            $pdo->prepare("UPDATE seguridad.usuarios SET intentos_fallidos = COALESCE(intentos_fallidos, 0) + 1 WHERE usuario_id = ?")
                ->execute([$user['usuario_id']]);
        } catch (Throwable $e) {}

        responderLoginError("Contraseña incorrecta para el usuario '{$user['username']}'.", $esAjax);
    }

    // =========================================================================
    // VALIDACIÓN FLEXIBLE DE HORARIO LABORAL (identidad.empleado_horario)
    // - Administrador y usuarios con permiso AUTORIZAR_CON_PIN (Supervisores):
    //   acceso libre 24/7 (si entran fuera de turno se registra en auditoría).
    // - Repartidores / Delivery: usan ventas.repartidor_horarios (excluidos aquí).
    // - Resto del personal (cualquier rol actual o nuevo):
    //   en horario -> entra directo; fuera de horario -> ventana modal de Supervisor + PIN.
    // =========================================================================
    $auditoriaFueraHorario = null;

    if (!empty($user['empleado_id'])) {
        $stmtPriv = $pdo->prepare("
            SELECT
                EXISTS (
                    SELECT 1
                    FROM seguridad.usuarios_roles ur
                    JOIN seguridad.roles r ON r.rol_id = ur.rol_id
                    WHERE ur.usuario_id = :uid AND r.es_activo = TRUE
                      AND UPPER(TRIM(r.nombre)) = 'ADMINISTRADOR'
                ) AS es_admin,
                EXISTS (
                    SELECT 1
                    FROM seguridad.usuarios_roles ur
                    JOIN seguridad.roles r ON r.rol_id = ur.rol_id
                    LEFT JOIN seguridad.roles_permisos rp ON rp.rol_id = r.rol_id
                    LEFT JOIN seguridad.permisos perm ON perm.permiso_id = rp.permiso_id
                    WHERE ur.usuario_id = :uid AND r.es_activo = TRUE
                      AND (
                          UPPER(TRIM(r.nombre)) LIKE '%SUPERVISOR%'
                          OR UPPER(TRIM(COALESCE(perm.clave_sistema, ''))) = 'AUTORIZAR_CON_PIN'
                      )
                ) AS es_supervisor_pin,
                EXISTS (
                    SELECT 1 FROM identidad.repartidores rep WHERE rep.empleado_id = :eid
                ) AS es_repartidor
        ");
        $stmtPriv->execute([
            ':uid' => $user['usuario_id'],
            ':eid' => $user['empleado_id'],
        ]);
        $priv = $stmtPriv->fetch(PDO::FETCH_ASSOC) ?: [];

        $esAdmin = (strtolower($user['username'] ?? '') === 'admin')
            || ($priv['es_admin'] === true || $priv['es_admin'] === 't' || $priv['es_admin'] === 1);
        $esSupervisorPin = ($priv['es_supervisor_pin'] === true || $priv['es_supervisor_pin'] === 't' || $priv['es_supervisor_pin'] === 1);
        $cargoEmp = (string) ($user['cargo'] ?? '');
        $esRepartidor = ($priv['es_repartidor'] === true || $priv['es_repartidor'] === 't' || $priv['es_repartidor'] === 1)
            || stripos($cargoEmp, 'repartidor') !== false
            || stripos($cargoEmp, 'delivery') !== false;

        if (!$esAdmin && !$esRepartidor) {
            $tablaHorarioDisponible = false;
            $enHorarioActivo = true;
            $horariosHoy = [];

            try {
                $tablaExiste = $pdo->query("SELECT to_regclass('identidad.empleado_horario')")->fetchColumn();
                if ($tablaExiste) {
                    $tablaHorarioDisponible = true;

                    $stmtEnHor = $pdo->prepare("
                        SELECT 1
                        FROM identidad.empleado_horario
                        WHERE empleado_id = :eid
                          AND dia_semana  = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                          AND CURRENT_TIME BETWEEN hora_inicio AND hora_fin
                        LIMIT 1
                    ");
                    $stmtEnHor->execute([':eid' => $user['empleado_id']]);
                    $enHorarioActivo = (bool) $stmtEnHor->fetchColumn();

                    if (!$enHorarioActivo) {
                        $stmtHoy = $pdo->prepare("
                            SELECT TO_CHAR(hora_inicio, 'HH24:MI') || ' - ' || TO_CHAR(hora_fin, 'HH24:MI') AS rango
                            FROM identidad.empleado_horario
                            WHERE empleado_id = :eid
                              AND dia_semana  = EXTRACT(ISODOW FROM CURRENT_TIMESTAMP)::int
                            ORDER BY hora_inicio ASC
                        ");
                        $stmtHoy->execute([':eid' => $user['empleado_id']]);
                        $horariosHoy = $stmtHoy->fetchAll(PDO::FETCH_COLUMN) ?: [];
                    }
                }
            } catch (Throwable $eHor) {
                $tablaHorarioDisponible = false;
                $enHorarioActivo = true;
            }

            if ($tablaHorarioDisponible && !$enHorarioActivo) {
                $descHorarioHoy = !empty($horariosHoy)
                    ? implode(', ', $horariosHoy)
                    : 'Sin turno asignado para hoy';

                if ($esSupervisorPin) {
                    // Supervisor/Gerente entra libre 24/7; solo se deja constancia en auditoría
                    $auditoriaFueraHorario = [
                        'accion' => 'LOGIN_SUPERVISOR_FUERA_HORARIO',
                        'supervisor_id' => $user['usuario_id'],
                        'datos' => [
                            'empleado_id' => $user['empleado_id'],
                            'codigo_empleado' => $user['codigo_empleado'] ?? '',
                            'cargo' => $cargoEmp,
                            'horarios_hoy' => $descHorarioHoy,
                            'motivo' => 'Acceso libre 24/7 por rol con permiso de supervisión',
                        ],
                    ];
                } else {
                    // Personal operativo fuera de horario: requiere autorización con PIN de Supervisor
                    $msgHorario = !empty($horariosHoy)
                        ? "Estás fuera de tu horario laboral de hoy ({$descHorarioHoy}). Para entrar por cobertura u horas extras, solicita autorización de un supervisor."
                        : "No tienes un horario asignado para el día de hoy. Para entrar por cobertura u horas extras, solicita autorización de un supervisor.";

                    if ($supervisorIdInput === '' || $pinSupervisorInput === '') {
                        if ($esAjax) {
                            $supervisores = obtenerSupervisoresAutorizados($pdo);
                            header('Content-Type: application/json; charset=utf-8');
                            echo json_encode([
                                'status' => 'requiere_autorizacion',
                                'message' => $msgHorario,
                                'empleado_nombre' => trim($user['nombre_razon_social'] ?? '') ?: $user['username'],
                                'horarios_hoy' => $descHorarioHoy,
                                'supervisores' => $supervisores,
                            ], JSON_UNESCAPED_UNICODE);
                            exit;
                        }
                        responderLoginError($msgHorario, false);
                    }

                    try {
                        $supAut = validarPinSupervisor($pdo, $supervisorIdInput, $pinSupervisorInput);
                    } catch (Throwable $ePin) {
                        responderLoginError($ePin->getMessage(), $esAjax, ['en_modal_pin' => true]);
                    }

                    $auditoriaFueraHorario = [
                        'accion' => 'LOGIN_FUERA_HORARIO_AUTORIZADO',
                        'supervisor_id' => $supAut['usuario_id'],
                        'datos' => [
                            'empleado_id' => $user['empleado_id'],
                            'codigo_empleado' => $user['codigo_empleado'] ?? '',
                            'cargo' => $cargoEmp,
                            'horarios_hoy' => $descHorarioHoy,
                            'supervisor_autorizador' => $supAut['nombre_completo'],
                            'motivo_extra' => $motivoExtraInput !== '' ? $motivoExtraInput : 'Cobertura de turno / Horas extras',
                        ],
                    ];
                }
            }
        }
    }

    @session_regenerate_id(true);

    $nombreCompleto = trim($user['nombre_razon_social'] ?? '') ?: $user['username'];
    $rolMostrar     = !empty($user['rol_nombre'])
                      ? $user['rol_nombre']
                      : (!empty($user['cargo']) ? $user['cargo'] : 'Empleado');
    $iniciales      = calcularInicialesEmpleado($nombreCompleto);
    $tabToken       = bin2hex(random_bytes(16));

    $_SESSION['usuario'] = [
        'id'              => $user['usuario_id'],
        'usuario_id'      => $user['usuario_id'],
        'persona_id'      => $user['persona_id'],
        'empleado_id'     => $user['empleado_id'] ?? null,
        'codigo_empleado' => $user['codigo_empleado'] ?? '',
        'username'        => $user['username'],
        'nombre_completo' => $nombreCompleto,
        'cargo'           => $user['cargo'] ?? '',
        'email'           => $user['email'] ?? '',
        'rol'             => $rolMostrar,
        'avatar_initials' => $iniciales,
        'caja_id'         => $cajaId,
        'tab_token'       => $tabToken
    ];

    try {
        $pdo->prepare("UPDATE seguridad.usuarios SET ultimo_acceso = CURRENT_TIMESTAMP, intentos_fallidos = 0 WHERE usuario_id = ?")
            ->execute([$user['usuario_id']]);
    } catch (Throwable $e) {}

    if ($auditoriaFueraHorario !== null) {
        try {
            registrarAuditoria(
                $pdo,
                $user['usuario_id'],
                $auditoriaFueraHorario['supervisor_id'],
                $auditoriaFueraHorario['accion'],
                'identidad.empleado_horario',
                null,
                $auditoriaFueraHorario['datos']
            );
        } catch (Throwable $eAud) {}
    }

    if ($esAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'status' => 'success',
            'redirect' => 'menu.php',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    header("Location: menu.php");
    exit;

} catch (Throwable $e) {
    responderLoginError("Error al procesar acceso: " . $e->getMessage(), $esAjax);
}
