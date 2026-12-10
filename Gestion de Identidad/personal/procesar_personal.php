<?php

// Búsqueda GET en vivo de Terceros en identidad.personas (por documento, nombre o código)
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (isset($_GET['documento']) || isset($_GET['nombre']) || isset($_GET['codigo']))) {
    require_once __DIR__ . '/../../config/conexion.php';
    header('Content-Type: application/json; charset=utf-8');
    $documento = trim($_GET['documento'] ?? '');
    $nombre    = trim($_GET['nombre'] ?? '');
    $codigo    = trim($_GET['codigo'] ?? '');

    if ((empty($documento) && empty($nombre) && empty($codigo)) || !$pdo) {
        echo json_encode(['encontrado' => false]);
        exit;
    }

    try {
        $persona = null;
        if (!empty($codigo)) {
            $stmt = $pdo->prepare("
                SELECT p.persona_id, p.tipo_documento, p.documento_identidad,
                       p.documento_identidad AS numero_documento,
                       p.nombre_razon_social, p.nombre_razon_social AS primer_nombre,
                       p.nombre_comercial, p.nombre_comercial AS segundo_nombre,
                       p.fecha_nacimiento, p.email, p.telefono_principal,
                       p.telefono_principal AS telefono, p.tipo_persona, p.estado,
                       e.empleado_id, e.codigo_empleado, e.cargo, e.fecha_ingreso, e.estado_laboral,
                       (SELECT c.codigo_cliente FROM identidad.clientes c WHERE c.persona_id = p.persona_id LIMIT 1) AS codigo_cliente,
                       (SELECT pr.codigo_proveedor FROM identidad.proveedores pr WHERE pr.persona_id = p.persona_id LIMIT 1) AS codigo_proveedor
                FROM identidad.personas p
                LEFT JOIN identidad.empleados e ON e.persona_id = p.persona_id
                LEFT JOIN identidad.clientes c ON c.persona_id = p.persona_id
                LEFT JOIN identidad.proveedores pr ON pr.persona_id = p.persona_id
                WHERE UPPER(TRIM(e.codigo_empleado)) = UPPER(TRIM(?))
                   OR UPPER(TRIM(c.codigo_cliente)) = UPPER(TRIM(?))
                   OR UPPER(TRIM(pr.codigo_proveedor)) = UPPER(TRIM(?))
                   OR REPLACE(UPPER(TRIM(pr.codigo_proveedor)), 'PROV-', 'PRO-') = REPLACE(UPPER(TRIM(?)), 'PROV-', 'PRO-')
                LIMIT 1
            ");
            $stmt->execute([$codigo, $codigo, $codigo, $codigo]);
            $persona = $stmt->fetch(PDO::FETCH_ASSOC);
        } elseif (!empty($documento)) {
            $docLimpio = str_replace(['-', ' ', '.'], '', $documento);
            $stmt = $pdo->prepare("
                SELECT p.persona_id, p.tipo_documento, p.documento_identidad,
                       p.documento_identidad AS numero_documento,
                       p.nombre_razon_social, p.nombre_razon_social AS primer_nombre,
                       p.nombre_comercial, p.nombre_comercial AS segundo_nombre,
                       p.fecha_nacimiento, p.email, p.telefono_principal,
                       p.telefono_principal AS telefono, p.tipo_persona, p.estado,
                       e.empleado_id, e.codigo_empleado, e.cargo, e.fecha_ingreso, e.estado_laboral,
                       (SELECT c.codigo_cliente FROM identidad.clientes c WHERE c.persona_id = p.persona_id LIMIT 1) AS codigo_cliente,
                       (SELECT pr.codigo_proveedor FROM identidad.proveedores pr WHERE pr.persona_id = p.persona_id LIMIT 1) AS codigo_proveedor
                FROM identidad.personas p
                LEFT JOIN identidad.empleados e ON e.persona_id = p.persona_id
                WHERE replace(replace(p.documento_identidad, '-', ''), ' ', '') = ?
                   OR UPPER(p.documento_identidad) = UPPER(?)
                LIMIT 1
            ");
            $stmt->execute([$docLimpio, $documento]);
            $persona = $stmt->fetch(PDO::FETCH_ASSOC);
        } elseif (!empty($nombre) && mb_strlen($nombre) >= 4) {
            $stmt = $pdo->prepare("
                SELECT p.persona_id, p.tipo_documento, p.documento_identidad,
                       p.documento_identidad AS numero_documento,
                       p.nombre_razon_social, p.nombre_razon_social AS primer_nombre,
                       p.nombre_comercial, p.nombre_comercial AS segundo_nombre,
                       p.fecha_nacimiento, p.email, p.telefono_principal,
                       p.telefono_principal AS telefono, p.tipo_persona, p.estado,
                       e.empleado_id, e.codigo_empleado, e.cargo, e.fecha_ingreso, e.estado_laboral,
                       (SELECT c.codigo_cliente FROM identidad.clientes c WHERE c.persona_id = p.persona_id LIMIT 1) AS codigo_cliente,
                       (SELECT pr.codigo_proveedor FROM identidad.proveedores pr WHERE pr.persona_id = p.persona_id LIMIT 1) AS codigo_proveedor
                FROM identidad.personas p
                LEFT JOIN identidad.empleados e ON e.persona_id = p.persona_id
                WHERE UPPER(TRIM(p.nombre_razon_social)) = UPPER(TRIM(?))
                   OR UPPER(p.nombre_razon_social) LIKE UPPER(?)
                ORDER BY CASE WHEN UPPER(TRIM(p.nombre_razon_social)) = UPPER(TRIM(?)) THEN 0 ELSE 1 END
                LIMIT 1
            ");
            $stmt->execute([$nombre, '%' . $nombre . '%', $nombre]);
            $persona = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        if ($persona) {
            $rolesPrevios = [];
            if (!empty($persona['codigo_cliente']))   $rolesPrevios[] = 'Cliente (' . $persona['codigo_cliente'] . ')';
            if (!empty($persona['codigo_empleado']))  $rolesPrevios[] = 'Empleado (' . $persona['codigo_empleado'] . ')';
            if (!empty($persona['codigo_proveedor'])) $rolesPrevios[] = 'Proveedor (' . $persona['codigo_proveedor'] . ')';
            $persona['roles_previos'] = $rolesPrevios;
            $persona['resumen_roles'] = !empty($rolesPrevios) ? implode(', ', $rolesPrevios) : 'Tercero registrado';
            echo json_encode(['encontrado' => true, 'persona' => $persona]);
        } else {
            echo json_encode(['encontrado' => false]);
        }
    } catch (Throwable $e) {
        echo json_encode(['encontrado' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

/**
 * ============================================================================
 * Controlador de Personal (Backend Processor)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: identidad.personas, identidad.empleados
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') || 
          (isset($_POST['format']) && $_POST['format'] === 'json');

if (function_exists('requerirAccesoModulo') && function_exists('usuarioPuedeAccederPersonal')) {
    requerirAccesoModulo(usuarioPuedeAccederPersonal(), $isAjax, 'No tienes permisos para gestionar Personal.');
}

function responder($status, $mensaje, $data = []) {
    global $isAjax;
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['status' => $status, 'message' => $mensaje], $data), JSON_UNESCAPED_UNICODE);
        exit;
    } else {
        $tipo = ($status === 'success') ? 'exito' : 'error';
        header("Location: personal.php?msg=" . urlencode($mensaje) . "&tipo=" . $tipo);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    responder('error', 'Método HTTP no permitido.');
}

$accion = trim($_POST['accion'] ?? $_POST['action'] ?? '');

if (!$pdo) {
    responder('error', 'No hay conexión activa con la base de datos PostgreSQL.');
}

try {
    // ========================================================================
    // ACCIÓN 1: CREAR O EDITAR EMPLEADO (PERSONAL)
    // ========================================================================
    if ($accion === 'crear_empleado' || $accion === 'editar_empleado') {
        $empleadoId = !empty($_POST['empleado_id']) ? trim($_POST['empleado_id']) : null;
        $personaId  = !empty($_POST['persona_id']) ? trim($_POST['persona_id']) : null;

        $codigoEmpleado  = strtoupper(trim($_POST['codigo_empleado'] ?? ''));
        $tipoDocumento   = trim($_POST['tipo_documento'] ?? 'CEDULA');
        $documento       = trim($_POST['documento_identidad'] ?? '');
        $nombreRazon     = trim($_POST['nombre_razon_social'] ?? '');
        $cargo           = trim($_POST['cargo'] ?? 'Cajero');
        $fechaIngreso    = !empty($_POST['fecha_ingreso']) ? trim($_POST['fecha_ingreso']) : date('Y-m-d');
        $fechaNacimiento = trim($_POST['fecha_nacimiento'] ?? '');
        $telefono        = trim($_POST['telefono_principal'] ?? '');
        $email           = trim($_POST['email'] ?? '');
        $estadoLaboral   = trim($_POST['estado_laboral'] ?? 'ACTIVO');

        if ($fechaNacimiento === '') {
            if ($accion === 'crear_empleado') {
                throw new Exception("La fecha de nacimiento es obligatoria para registrar al empleado (mayor de 18 años).");
            }
            $fechaNacimiento = null;
        } else {
            $dtNac = DateTimeImmutable::createFromFormat('Y-m-d', $fechaNacimiento);
            $hoy   = new DateTimeImmutable('today');
            if (!$dtNac || $dtNac->format('Y-m-d') !== $fechaNacimiento || $dtNac > $hoy) {
                throw new Exception("La fecha de nacimiento ingresada no es válida.");
            }
            $edad = $dtNac->diff($hoy)->y;
            if ($edad < 18) {
                throw new Exception("No se puede registrar un empleado menor de edad (edad calculada: {$edad} años). Debe tener al menos 18 años.");
            }
        }

        if (empty($codigoEmpleado) || empty($documento) || empty($nombreRazon) || empty($cargo)) {
            throw new Exception("El código de empleado, documento, nombre completo y cargo son obligatorios.");
        }

        if (preg_match('/chofer|repartidor|delivery/i', $cargo) && trim($telefono) === '') {
            throw new Exception("Para el cargo '{$cargo}' el Teléfono Móvil es obligatorio.");
        }

        if (!preg_match('/^[A-Z0-9_-]{3,20}$/i', $codigoEmpleado)) {
            throw new Exception("El código '{$codigoEmpleado}' no es válido. Usa letras, números y guiones (ej. EMP-001).");
        }

        $docLimpio = preg_replace('/[^0-9A-Za-z]/', '', $documento);
        if ($tipoDocumento === 'CEDULA' && strlen($docLimpio) !== 11) {
            throw new Exception("La cédula debe contener exactamente 11 dígitos numéricos.");
        }
        if ($tipoDocumento === 'RNC' && (strlen($docLimpio) !== 9 && strlen($docLimpio) !== 11)) {
            throw new Exception("El RNC debe contener 9 u 11 dígitos numéricos.");
        }

        if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("El correo electrónico '{$email}' no tiene un formato válido.");
        }

        $estadosPermitidos = ['ACTIVO', 'VACACIONES', 'SUSPENDIDO', 'INACTIVO'];
        if (!in_array($estadoLaboral, $estadosPermitidos, true)) {
            $estadoLaboral = 'ACTIVO';
        }

        $pdo->beginTransaction();

        if ($accion === 'crear_empleado') {
            $stmtChkCod = $pdo->prepare("SELECT 1 FROM identidad.empleados WHERE UPPER(codigo_empleado) = ?");
            $stmtChkCod->execute([$codigoEmpleado]);
            if ($stmtChkCod->fetchColumn()) {
                throw new Exception("El código de empleado '{$codigoEmpleado}' ya está registrado. Elige otro.");
            }
        } else {
            $stmtChkCod = $pdo->prepare("SELECT 1 FROM identidad.empleados WHERE UPPER(codigo_empleado) = ? AND empleado_id != ?");
            $stmtChkCod->execute([$codigoEmpleado, $empleadoId]);
            if ($stmtChkCod->fetchColumn()) {
                throw new Exception("El código '{$codigoEmpleado}' ya está asignado a otro empleado.");
            }
        }

        if ($accion === 'crear_empleado') {
            $existingPersonaId = null;

            if (!empty($personaId)) {
                $stmtById = $pdo->prepare("SELECT persona_id FROM identidad.personas WHERE persona_id = ?");
                $stmtById->execute([$personaId]);
                $existingPersonaId = $stmtById->fetchColumn();
            }

            if (!$existingPersonaId) {
                $stmtChkPer = $pdo->prepare("
                    SELECT persona_id FROM identidad.personas 
                    WHERE replace(replace(documento_identidad, '-', ''), ' ', '') = ?
                       OR UPPER(documento_identidad) = UPPER(?)
                       OR UPPER(TRIM(nombre_razon_social)) = UPPER(TRIM(?))
                    LIMIT 1
                ");
                $stmtChkPer->execute([$docLimpio, $documento, $nombreRazon]);
                $existingPersonaId = $stmtChkPer->fetchColumn();
            }

            $reutilizado = false;
            if ($existingPersonaId) {
                $personaId = $existingPersonaId;
                $reutilizado = true;

                $stmtChkEmpExist = $pdo->prepare("SELECT codigo_empleado FROM identidad.empleados WHERE persona_id = ?");
                $stmtChkEmpExist->execute([$personaId]);
                $codExistente = $stmtChkEmpExist->fetchColumn();
                if ($codExistente) {
                    throw new Exception("Esta persona ya está registrada como empleado con el código '{$codExistente}'.");
                }

                $stmtUpPer = $pdo->prepare("
                    UPDATE identidad.personas 
                    SET telefono_principal = COALESCE(NULLIF(?, ''), telefono_principal),
                        email = COALESCE(NULLIF(?, ''), email),
                        fecha_nacimiento = COALESCE(?, fecha_nacimiento)
                    WHERE persona_id = ?
                ");
                $stmtUpPer->execute([$telefono, $email, $fechaNacimiento, $personaId]);
            } else {
                $stmtInsPer = $pdo->prepare("
                    INSERT INTO identidad.personas 
                    (persona_id, tipo_documento, documento_identidad, nombre_razon_social, telefono_principal, email, fecha_nacimiento, tipo_persona, estado) 
                    VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?, 'FISICA', true) 
                    RETURNING persona_id
                ");
                $stmtInsPer->execute([$tipoDocumento, $documento, $nombreRazon, $telefono, $email, $fechaNacimiento]);
                $personaId = $stmtInsPer->fetchColumn();
            }

            $stmtInsEmp = $pdo->prepare("
                INSERT INTO identidad.empleados 
                (empleado_id, persona_id, codigo_empleado, cargo, fecha_ingreso, estado_laboral) 
                VALUES (gen_random_uuid(), ?, ?, ?, ?, ?)
            ");
            $stmtInsEmp->execute([$personaId, $codigoEmpleado, $cargo, $fechaIngreso, $estadoLaboral]);

            $pdo->commit();
            $msgExito = $reutilizado 
                ? "Empleado '{$nombreRazon}' ({$codigoEmpleado}) registrado reutilizando sus datos maestros existentes en identidad.personas."
                : "Empleado '{$nombreRazon}' ({$codigoEmpleado}) registrado con éxito.";
            responder('success', $msgExito);
        }

        if ($accion === 'editar_empleado') {
            if (empty($empleadoId)) {
                throw new Exception("Identificador de empleado no proporcionado.");
            }

            if ($personaId) {
                $stmtChkDoc = $pdo->prepare("
                    SELECT 1 FROM identidad.personas 
                    WHERE (replace(replace(documento_identidad, '-', ''), ' ', '') = ? OR documento_identidad = ?)
                      AND persona_id != ?
                ");
                $stmtChkDoc->execute([$docLimpio, $documento, $personaId]);
                if ($stmtChkDoc->fetchColumn()) {
                    throw new Exception("El documento '{$documento}' ya pertenece a otra persona en el sistema.");
                }

                $stmtUpPer = $pdo->prepare("
                    UPDATE identidad.personas 
                    SET tipo_documento = ?, documento_identidad = ?, nombre_razon_social = ?, 
                        telefono_principal = ?, email = ?,
                        fecha_nacimiento = COALESCE(?, fecha_nacimiento)
                    WHERE persona_id = ?
                ");
                $stmtUpPer->execute([$tipoDocumento, $documento, $nombreRazon, $telefono, $email, $fechaNacimiento, $personaId]);
            }

            $stmtUpEmp = $pdo->prepare("
                UPDATE identidad.empleados 
                SET codigo_empleado = ?, cargo = ?, fecha_ingreso = ?, estado_laboral = ? 
                WHERE empleado_id = ?
            ");
            $stmtUpEmp->execute([$codigoEmpleado, $cargo, $fechaIngreso, $estadoLaboral, $empleadoId]);

            $pdo->commit();
            responder('success', "Datos del empleado {$codigoEmpleado} actualizados correctamente.");
        }
    }

    // ========================================================================
    // ACCIÓN 2: CAMBIAR ESTADO DE EMPLEADO
    // ========================================================================
    if ($accion === 'cambiar_estado_empleado') {
        $empleadoId  = trim($_POST['empleado_id'] ?? '');
        $nuevoEstado = trim($_POST['nuevo_estado'] ?? 'ACTIVO');

        if (empty($empleadoId)) {
            throw new Exception("Identificador de empleado no válido.");
        }

        $stmt = $pdo->prepare("UPDATE identidad.empleados SET estado_laboral = ? WHERE empleado_id = ?");
        $stmt->execute([$nuevoEstado, $empleadoId]);

        responder('success', "Estado del empleado actualizado a '{$nuevoEstado}'.");
    }

    throw new Exception("Acción '{$accion}' no reconocida por el controlador.");

} catch (Exception $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    responder('error', $e->getMessage());
}
