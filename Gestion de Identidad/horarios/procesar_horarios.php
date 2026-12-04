<?php
/**
 * ============================================================================
 * Backend AJAX — Mantenimiento de Horarios de Empleados
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tabla: identidad.empleado_horario (excluye cargo Repartidor / Delivery)
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/../../config/auditoria_helper.php';

header('Content-Type: application/json; charset=utf-8');

$usuarioSesionId = requerirSesionActiva(true);

if (!$pdo) {
    echo json_encode(['status' => 'error', 'message' => 'Error de conexión con la base de datos.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$esAdmin = function_exists('usuarioEsAdministrador') ? usuarioEsAdministrador() : false;
$esSupervisor = !empty($sesionEsSupervisor);
$puedeGestionar = $esAdmin
    || $esSupervisor
    || (function_exists('usuarioPuedeAccederPersonal') && usuarioPuedeAccederPersonal());

if (!$puedeGestionar) {
    http_response_code(403);
    echo json_encode([
        'status' => 'error',
        'message' => 'No tienes permisos para administrar horarios de empleados.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$metodo = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($metodo !== 'POST') {
    echo json_encode(['status' => 'error', 'message' => 'Método no permitido. Use POST.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = trim($_POST['action'] ?? '');

/**
 * Consulta el listado completo de horarios de empleados (excluyendo repartidores).
 */
function consultarHorariosEmpleados(PDO $pdo): array
{
    $sql = "
        SELECT h.empleado_id,
               h.dia_semana,
               TO_CHAR(h.hora_inicio, 'HH24:MI') AS hora_inicio,
               TO_CHAR(h.hora_fin, 'HH24:MI')    AS hora_fin,
               e.codigo_empleado,
               e.cargo,
               e.estado_laboral,
               p.nombre_razon_social
        FROM identidad.empleado_horario h
        JOIN identidad.empleados e ON e.empleado_id = h.empleado_id
        JOIN identidad.personas p  ON p.persona_id = e.persona_id
        WHERE e.cargo NOT ILIKE '%repartidor%'
          AND e.cargo NOT ILIKE '%delivery%'
          AND NOT EXISTS (
              SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id
          )
        ORDER BY h.dia_semana ASC, h.hora_inicio ASC, p.nombre_razon_social ASC
    ";
    return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

try {
    // =========================================================================
    // 1. GUARDAR / EDITAR HORARIO DE EMPLEADO (UNO O MÚLTIPLES DÍAS)
    // =========================================================================
    if ($action === 'guardar_horario') {
        $empleadoId = trim($_POST['empleado_id'] ?? '');
        $horaInicio = trim($_POST['hora_inicio'] ?? '');
        $horaFin = trim($_POST['hora_fin'] ?? '');

        $diasRaw = $_POST['dias_semana'] ?? ($_POST['dia_semana'] ?? '');
        $diasInput = is_array($diasRaw) ? $diasRaw : explode(',', (string) $diasRaw);

        $diasSeleccionados = [];
        foreach ($diasInput as $d) {
            $dInt = intval(trim((string) $d));
            if ($dInt >= 1 && $dInt <= 7 && !in_array($dInt, $diasSeleccionados, true)) {
                $diasSeleccionados[] = $dInt;
            }
        }
        sort($diasSeleccionados);

        $origEmpleadoId = trim($_POST['orig_empleado_id'] ?? '');
        $origDiaSemana = intval($_POST['orig_dia_semana'] ?? 0);
        $origHoraInicio = trim($_POST['orig_hora_inicio'] ?? '');

        if ($empleadoId === '' || empty($diasSeleccionados) || $horaInicio === '' || $horaFin === '') {
            echo json_encode([
                'status' => 'error',
                'message' => 'Seleccione el Empleado, al menos un Día de la semana, la Hora de Inicio y la Hora de Fin.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (strtotime($horaFin) <= strtotime($horaInicio)) {
            echo json_encode([
                'status' => 'error',
                'message' => "La Hora de Fin ({$horaFin}) debe ser posterior a la Hora de Inicio ({$horaInicio}).",
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Validación estricta del empleado y bloqueo al cargo de Repartidor / Delivery
        $stmtEmp = $pdo->prepare("
            SELECT e.empleado_id,
                   e.codigo_empleado,
                   e.cargo,
                   e.estado_laboral,
                   p.nombre_razon_social,
                   EXISTS (SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id) AS es_repartidor
            FROM identidad.empleados e
            JOIN identidad.personas p ON p.persona_id = e.persona_id
            WHERE e.empleado_id = :emp
            LIMIT 1
        ");
        $stmtEmp->execute([':emp' => $empleadoId]);
        $emp = $stmtEmp->fetch(PDO::FETCH_ASSOC);

        if (!$emp) {
            echo json_encode(['status' => 'error', 'message' => 'El empleado seleccionado no existe.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if (strtoupper((string) $emp['estado_laboral']) !== 'ACTIVO') {
            echo json_encode([
                'status' => 'error',
                'message' => "No se puede asignar horario a {$emp['nombre_razon_social']} porque su estado laboral es {$emp['estado_laboral']}.",
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $esRepartidor = ($emp['es_repartidor'] === true || $emp['es_repartidor'] === 't' || $emp['es_repartidor'] === 1 || $emp['es_repartidor'] === '1');
        $cargoEmp = (string) ($emp['cargo'] ?? '');
        if ($esRepartidor || stripos($cargoEmp, 'repartidor') !== false || stripos($cargoEmp, 'delivery') !== false) {
            echo json_encode([
                'status' => 'error',
                'message' => "No se puede asignar horario aquí a empleados con cargo de repartidor ({$cargoEmp}). Gestione su turno desde el módulo de Despacho Delivery.",
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $esEdicion = ($origEmpleadoId !== '' && $origDiaSemana >= 1 && $origDiaSemana <= 7 && $origHoraInicio !== '');
        $diasNombres = [
            1 => 'Lunes',
            2 => 'Martes',
            3 => 'Miércoles',
            4 => 'Jueves',
            5 => 'Viernes',
            6 => 'Sábado',
            7 => 'Domingo',
        ];
        $conflictos = [];

        foreach ($diasSeleccionados as $dia) {
            $sqlCheck = "
                SELECT dia_semana, TO_CHAR(hora_inicio, 'HH24:MI') AS ini, TO_CHAR(hora_fin, 'HH24:MI') AS fin
                FROM identidad.empleado_horario
                WHERE empleado_id = :emp AND dia_semana = :dia
            ";
            $paramsCheck = [':emp' => $empleadoId, ':dia' => $dia];

            if ($esEdicion) {
                $sqlCheck .= " AND NOT (empleado_id = :orig_emp AND dia_semana = :orig_dia AND TO_CHAR(hora_inicio, 'HH24:MI') = :orig_ini)";
                $paramsCheck[':orig_emp'] = $origEmpleadoId;
                $paramsCheck[':orig_dia'] = $origDiaSemana;
                $paramsCheck[':orig_ini'] = substr($origHoraInicio, 0, 5);
            }

            $stmtCheck = $pdo->prepare($sqlCheck);
            $stmtCheck->execute($paramsCheck);
            foreach ($stmtCheck->fetchAll(PDO::FETCH_ASSOC) as $ex) {
                $nomDia = $diasNombres[$ex['dia_semana']] ?? ('Día ' . $ex['dia_semana']);
                $conflictos[] = "{$nomDia} ({$ex['ini']} - {$ex['fin']})";
            }
        }

        if (!empty($conflictos)) {
            echo json_encode([
                'status' => 'error',
                'message' => 'El empleado ya tiene un horario existente para: ' . implode(', ', array_unique($conflictos)) . '.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();

        $datosAnteriores = null;
        if ($esEdicion) {
            $stmtPrev = $pdo->prepare("
                SELECT empleado_id, dia_semana,
                       TO_CHAR(hora_inicio, 'HH24:MI') AS hora_inicio,
                       TO_CHAR(hora_fin, 'HH24:MI')    AS hora_fin
                FROM identidad.empleado_horario
                WHERE empleado_id = :orig_emp
                  AND dia_semana  = :orig_dia
                  AND TO_CHAR(hora_inicio, 'HH24:MI') = :orig_ini
                LIMIT 1
            ");
            $stmtPrev->execute([
                ':orig_emp' => $origEmpleadoId,
                ':orig_dia' => $origDiaSemana,
                ':orig_ini' => substr($origHoraInicio, 0, 5),
            ]);
            $datosAnteriores = $stmtPrev->fetch(PDO::FETCH_ASSOC) ?: null;

            $pdo->prepare("
                DELETE FROM identidad.empleado_horario
                WHERE empleado_id = :orig_emp
                  AND dia_semana  = :orig_dia
                  AND TO_CHAR(hora_inicio, 'HH24:MI') = :orig_ini
            ")->execute([
                ':orig_emp' => $origEmpleadoId,
                ':orig_dia' => $origDiaSemana,
                ':orig_ini' => substr($origHoraInicio, 0, 5),
            ]);
        }

        // Doble seguro atómico sin trigger: INSERT ... SELECT filtrando cargo repartidor/delivery
        $stmtIns = $pdo->prepare("
            INSERT INTO identidad.empleado_horario (empleado_id, dia_semana, hora_inicio, hora_fin)
            SELECT e.empleado_id, :dia, :ini, :fin
            FROM identidad.empleados e
            WHERE e.empleado_id = :emp
              AND e.estado_laboral = 'ACTIVO'
              AND e.cargo NOT ILIKE '%repartidor%'
              AND e.cargo NOT ILIKE '%delivery%'
              AND NOT EXISTS (
                  SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = e.empleado_id
              )
        ");

        foreach ($diasSeleccionados as $dia) {
            $stmtIns->execute([
                ':emp' => $empleadoId,
                ':dia' => $dia,
                ':ini' => $horaInicio,
                ':fin' => $horaFin,
            ]);
            if ($stmtIns->rowCount() === 0) {
                $pdo->rollBack();
                echo json_encode([
                    'status' => 'error',
                    'message' => 'No se pudo asignar el horario: el empleado está inactivo o tiene cargo de repartidor.',
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        }

        registrarAuditoria(
            $pdo,
            $usuarioSesionId,
            null,
            $esEdicion ? 'EMPLEADO_HORARIO_ACTUALIZAR' : 'EMPLEADO_HORARIO_ASIGNAR',
            'identidad.empleado_horario',
            $datosAnteriores,
            [
                'empleado_id' => $empleadoId,
                'codigo_empleado' => $emp['codigo_empleado'],
                'nombre_razon_social' => $emp['nombre_razon_social'],
                'cargo' => $emp['cargo'],
                'dias_semana' => $diasSeleccionados,
                'hora_inicio' => $horaInicio,
                'hora_fin' => $horaFin,
            ]
        );

        $pdo->commit();

        $horariosActualizados = consultarHorariosEmpleados($pdo);
        $cantDias = count($diasSeleccionados);

        echo json_encode([
            'status' => 'success',
            'message' => $esEdicion
                ? 'Horario de trabajo actualizado correctamente.'
                : ($cantDias > 1 ? "Se asignaron {$cantDias} días de horario correctamente." : 'Horario de trabajo asignado correctamente.'),
            'horarios' => $horariosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 2. ELIMINAR HORARIO DE EMPLEADO
    // =========================================================================
    if ($action === 'eliminar_horario') {
        $empleadoId = trim($_POST['empleado_id'] ?? '');
        $diaSemana = intval($_POST['dia_semana'] ?? 0);
        $horaInicio = trim($_POST['hora_inicio'] ?? '');

        if ($empleadoId === '' || $diaSemana < 1 || $diaSemana > 7 || $horaInicio === '') {
            echo json_encode([
                'status' => 'error',
                'message' => 'Parámetros incompletos para eliminar el horario.',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $pdo->beginTransaction();

        $stmtPrev = $pdo->prepare("
            SELECT h.empleado_id, h.dia_semana,
                   TO_CHAR(h.hora_inicio, 'HH24:MI') AS hora_inicio,
                   TO_CHAR(h.hora_fin, 'HH24:MI')    AS hora_fin,
                   e.codigo_empleado, e.cargo, p.nombre_razon_social
            FROM identidad.empleado_horario h
            JOIN identidad.empleados e ON e.empleado_id = h.empleado_id
            JOIN identidad.personas p  ON p.persona_id = e.persona_id
            WHERE h.empleado_id = :emp
              AND h.dia_semana  = :dia
              AND TO_CHAR(h.hora_inicio, 'HH24:MI') = :ini
            LIMIT 1
        ");
        $stmtPrev->execute([
            ':emp' => $empleadoId,
            ':dia' => $diaSemana,
            ':ini' => substr($horaInicio, 0, 5),
        ]);
        $prev = $stmtPrev->fetch(PDO::FETCH_ASSOC) ?: null;

        $pdo->prepare("
            DELETE FROM identidad.empleado_horario
            WHERE empleado_id = :emp
              AND dia_semana  = :dia
              AND TO_CHAR(hora_inicio, 'HH24:MI') = :ini
        ")->execute([
            ':emp' => $empleadoId,
            ':dia' => $diaSemana,
            ':ini' => substr($horaInicio, 0, 5),
        ]);

        if ($prev) {
            registrarAuditoria(
                $pdo,
                $usuarioSesionId,
                null,
                'EMPLEADO_HORARIO_ELIMINAR',
                'identidad.empleado_horario',
                $prev,
                null
            );
        }

        $pdo->commit();

        $horariosActualizados = consultarHorariosEmpleados($pdo);

        echo json_encode([
            'status' => 'success',
            'message' => 'Horario eliminado correctamente.',
            'horarios' => $horariosActualizados,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['status' => 'error', 'message' => 'Acción no reconocida: ' . htmlspecialchars($action)], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['status' => 'error', 'message' => 'Error en PostgreSQL: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
