<?php
/**
 * Controlador Backend: Mantenimiento de Vehículos (ventas.vehiculos)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 */

require_once __DIR__ . '/../../config/conexion.php';
header('Content-Type: application/json; charset=utf-8');

if (function_exists('requerirAccesoModulo') && function_exists('usuarioPuedeAccederConfigInfraestructura')) {
    requerirAccesoModulo(usuarioPuedeAccederConfigInfraestructura(), true, 'No tienes permisos para gestionar vehículos.');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'message' => 'Método HTTP no permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!$pdo) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Sin conexión activa a PostgreSQL.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = trim((string) ($_POST['action'] ?? 'guardar'));

$tiposVehiculoPermitidos = ['MOTOCICLETA', 'PASOLA', 'FURGONETA', 'CAMIONETA', 'CAMION'];
$tiposUsoPermitidos      = ['DELIVERY', 'CONSIGNACION', 'AMBOS'];
$estadosPermitidos       = ['DISPONIBLE', 'EN_RUTA', 'MANTENIMIENTO', 'INACTIVO'];

try {
    if ($action === 'guardar') {
        $id = !empty($_POST['id']) ? (int) $_POST['id'] : null;
        $placa = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim((string) ($_POST['placa'] ?? ''))));
        $tipoVehiculo = strtoupper(trim((string) ($_POST['tipo_vehiculo'] ?? 'FURGONETA')));
        $marca = trim((string) ($_POST['marca'] ?? ''));
        $modelo = trim((string) ($_POST['modelo'] ?? ''));
        $anioRaw = trim((string) ($_POST['anio'] ?? ''));
        $anio = ($anioRaw !== '') ? (int) $anioRaw : null;
        $color = trim((string) ($_POST['color'] ?? ''));
        $color = ($color !== '') ? $color : null;
        $capacidad = (int) ($_POST['capacidad_max_unidades'] ?? 0);
        $tipoUso = strtoupper(trim((string) ($_POST['tipo_uso'] ?? 'AMBOS')));
        $estado = strtoupper(trim((string) ($_POST['estado'] ?? 'DISPONIBLE')));

        if (!preg_match('/^[A-Z][0-9]{6,7}$/', $placa)) {
            throw new Exception('La placa debe iniciar con 1 letra seguida de 6 o 7 dígitos (ej. K031222 o M1234567).');
        }
        if (!in_array($tipoVehiculo, $tiposVehiculoPermitidos, true)) {
            throw new Exception('Tipo de vehículo no válido.');
        }
        if ($marca === '' || $modelo === '') {
            throw new Exception('La marca y el modelo del vehículo son obligatorios.');
        }
        if ($anio !== null && ($anio < 1980 || $anio > ((int) date('Y') + 1))) {
            throw new Exception('El año del vehículo debe estar entre 1980 y ' . ((int) date('Y') + 1) . '.');
        }
        if ($color !== null && preg_match('/[0-9]/', $color)) {
            throw new Exception('El color del vehículo no puede contener números.');
        }
        if ($capacidad <= 0) {
            throw new Exception('La capacidad máxima en unidades debe ser mayor que cero.');
        }
        if (!in_array($tipoUso, $tiposUsoPermitidos, true)) {
            throw new Exception('El tipo de uso seleccionado no es válido.');
        }
        if (!in_array($estado, $estadosPermitidos, true)) {
            $estado = 'DISPONIBLE';
        }

        // Validar placa única
        if ($id) {
            $stDup = $pdo->prepare("SELECT 1 FROM ventas.vehiculos WHERE UPPER(TRIM(placa)) = ? AND id <> ? LIMIT 1");
            $stDup->execute([$placa, $id]);
        } else {
            $stDup = $pdo->prepare("SELECT 1 FROM ventas.vehiculos WHERE UPPER(TRIM(placa)) = ? LIMIT 1");
            $stDup->execute([$placa]);
        }
        if ($stDup->fetchColumn()) {
            throw new Exception("Ya existe un vehículo registrado con la placa '{$placa}'.");
        }

        if ($id) {
            $stAct = $pdo->prepare("SELECT estado, activo FROM ventas.vehiculos WHERE id = ? LIMIT 1");
            $stAct->execute([$id]);
            $actual = $stAct->fetch(PDO::FETCH_ASSOC);
            if (!$actual) {
                throw new Exception('El vehículo que intentas editar no existe.');
            }
            if ($actual['estado'] === 'EN_RUTA') {
                // Conservar EN_RUTA mientras tenga viaje activo
                $estado = 'EN_RUTA';
            } elseif ($estado === 'EN_RUTA') {
                $estado = $actual['estado'];
            }

            $activoNuevo = ($estado === 'INACTIVO') ? false : (bool) ($actual['activo'] === true || $actual['activo'] === 't' || $actual['activo'] == 1);
            if ($estado === 'DISPONIBLE' || $estado === 'MANTENIMIENTO') {
                $activoNuevo = true;
            }

            $stUpd = $pdo->prepare("
                UPDATE ventas.vehiculos
                SET tipo_vehiculo = ?, marca = ?, modelo = ?, anio = ?, placa = ?,
                    color = ?, capacidad_max_unidades = ?, tipo_uso = ?, estado = ?, activo = ?
                WHERE id = ?
            ");
            $stUpd->execute([
                $tipoVehiculo, $marca, $modelo, $anio, $placa,
                $color, $capacidad, $tipoUso, $estado, $activoNuevo ? 'true' : 'false', $id
            ]);
            $msg = "Vehículo con placa '{$placa}' actualizado correctamente.";
        } else {
            if ($estado === 'EN_RUTA') {
                $estado = 'DISPONIBLE';
            }
            $activoNuevo = ($estado !== 'INACTIVO');
            $stIns = $pdo->prepare("
                INSERT INTO ventas.vehiculos (
                    tipo_vehiculo, marca, modelo, anio, placa, color,
                    capacidad_max_unidades, tipo_uso, estado, activo
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                RETURNING id
            ");
            $stIns->execute([
                $tipoVehiculo, $marca, $modelo, $anio, $placa, $color,
                $capacidad, $tipoUso, $estado, $activoNuevo ? 'true' : 'false'
            ]);
            $id = (int) $stIns->fetchColumn();
            $msg = "Vehículo '{$marca} {$modelo}' ({$placa}) registrado exitosamente.";
        }

        $stRow = $pdo->prepare("
            SELECT v.id, v.tipo_vehiculo, v.marca, v.modelo, v.anio, v.placa, v.color,
                   v.capacidad_max_unidades, v.tipo_uso, v.estado, v.activo,
                   (SELECT COUNT(*) FROM identidad.repartidores r WHERE r.vehiculo_id = v.id) AS repartidores_asignados
            FROM ventas.vehiculos v
            WHERE v.id = ?
        ");
        $stRow->execute([$id]);
        $vehiculo = $stRow->fetch(PDO::FETCH_ASSOC);

        echo json_encode(['status' => 'success', 'message' => $msg, 'vehiculo' => $vehiculo], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'cambiar_estado') {
        $id = (int) ($_POST['id'] ?? 0);
        $nuevoEstado = strtoupper(trim((string) ($_POST['estado'] ?? '')));

        if ($id <= 0 || !in_array($nuevoEstado, ['DISPONIBLE', 'MANTENIMIENTO', 'INACTIVO'], true)) {
            throw new Exception('Parámetros de estado no válidos.');
        }

        $stChk = $pdo->prepare("SELECT placa, estado, activo FROM ventas.vehiculos WHERE id = ? LIMIT 1");
        $stChk->execute([$id]);
        $veh = $stChk->fetch(PDO::FETCH_ASSOC);
        if (!$veh) {
            throw new Exception('Vehículo no encontrado.');
        }
        if ($veh['estado'] === 'EN_RUTA') {
            throw new Exception("El vehículo {$veh['placa']} está actualmente EN RUTA y no puede cambiar de estado manualmente.");
        }

        $stEnv = $pdo->prepare("SELECT 1 FROM ventas.consignacion_envios WHERE vehiculo_id = ? AND estado = 'EN_RUTA' LIMIT 1");
        $stEnv->execute([$id]);
        if ($stEnv->fetchColumn()) {
            throw new Exception("El vehículo {$veh['placa']} tiene un viaje activo EN RUTA.");
        }

        $nuevoActivo = ($nuevoEstado !== 'INACTIVO');
        $pdo->prepare("UPDATE ventas.vehiculos SET estado = ?, activo = ? WHERE id = ?")
            ->execute([$nuevoEstado, $nuevoActivo ? 'true' : 'false', $id]);

        echo json_encode([
            'status' => 'success',
            'message' => "Estado del vehículo {$veh['placa']} cambiado a {$nuevoEstado}.",
            'estado' => $nuevoEstado,
            'activo' => $nuevoActivo
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'toggle_activo') {
        $id = (int) ($_POST['id'] ?? 0);
        $activo = filter_var($_POST['activo'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($id <= 0) {
            throw new Exception('Identificador de vehículo no válido.');
        }

        $stChk = $pdo->prepare("SELECT placa, estado FROM ventas.vehiculos WHERE id = ? LIMIT 1");
        $stChk->execute([$id]);
        $veh = $stChk->fetch(PDO::FETCH_ASSOC);
        if (!$veh) {
            throw new Exception('Vehículo no encontrado.');
        }

        if (!$activo && $veh['estado'] === 'EN_RUTA') {
            throw new Exception("No se puede desactivar el vehículo {$veh['placa']} mientras está EN RUTA.");
        }

        $nuevoEstado = $activo
            ? ($veh['estado'] === 'INACTIVO' ? 'DISPONIBLE' : $veh['estado'])
            : 'INACTIVO';

        $pdo->prepare("UPDATE ventas.vehiculos SET activo = ?, estado = ? WHERE id = ?")
            ->execute([$activo ? 'true' : 'false', $nuevoEstado, $id]);

        echo json_encode([
            'status' => 'success',
            'message' => $activo ? "Vehículo {$veh['placa']} activado." : "Vehículo {$veh['placa']} desactivado.",
            'activo' => $activo,
            'estado' => $nuevoEstado
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    throw new Exception('Acción no reconocida.');
} catch (PDOException $e) {
    http_response_code(400);
    $msg = ((string) $e->getCode() === '23505')
        ? 'Ya existe un vehículo registrado con esa misma placa.'
        : 'Error de base de datos al procesar el vehículo: ' . $e->getMessage();
    echo json_encode(['status' => 'error', 'message' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}
