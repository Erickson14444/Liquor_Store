<?php
/**
 * ============================================================================
 * Controlador Backend: Módulo Conductores (Choferes & Repartidores)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Tablas: identidad.choferes, identidad.repartidores, ventas.vehiculos,
 *         ventas.repartidor_zonas, ventas.repartidor_horarios
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';

$isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
    || (isset($_POST['format']) && $_POST['format'] === 'json');

if (function_exists('requerirAccesoModulo') && function_exists('usuarioPuedeAccederPersonal')) {
    requerirAccesoModulo(usuarioPuedeAccederPersonal(), $isAjax, 'No tienes permisos para gestionar Conductores.');
}

function responderCond(string $status, string $mensaje, array $data = [], string $tab = 'choferes'): void
{
    global $isAjax;
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['status' => $status, 'message' => $mensaje, 'tab' => $tab], $data), JSON_UNESCAPED_UNICODE);
        exit;
    }
    $tipo = ($status === 'success') ? 'exito' : 'error';
    header('Location: conductores.php?tab=' . urlencode($tab) . '&msg=' . urlencode($mensaje) . '&tipo=' . $tipo);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    responderCond('error', 'Método HTTP no permitido.');
}

$accion = trim((string) ($_POST['accion'] ?? $_POST['action'] ?? ''));
$tab    = trim((string) ($_POST['tab'] ?? 'choferes'));

if (!$pdo) {
    responderCond('error', 'Sin conexión activa con PostgreSQL.', [], $tab);
}

$diasNombres = [
    1 => 'Lunes',
    2 => 'Martes',
    3 => 'Miércoles',
    4 => 'Jueves',
    5 => 'Viernes',
    6 => 'Sábado',
    7 => 'Domingo',
];

try {
    // ========================================================================
    // 1. CREAR O EDITAR CHOFER (identidad.choferes)
    // ========================================================================
    if ($accion === 'crear_chofer' || $accion === 'editar_chofer') {
        $empleadoId = trim((string) ($_POST['empleado_id'] ?? $_POST['empleado_id_edit'] ?? ''));
        $numeroLicencia = strtoupper(trim((string) ($_POST['numero_licencia'] ?? '')));
        $categoriaLicencia = strtoupper(trim((string) ($_POST['categoria_licencia'] ?? 'CAT_02')));
        $fechaVenc = trim((string) ($_POST['fecha_vencimiento_licencia'] ?? ''));
        $fechaVenc = ($fechaVenc !== '') ? $fechaVenc : null;
        $telefonoMovil = trim((string) ($_POST['telefono_movil'] ?? ''));
        $estadoLogistico = strtoupper(trim((string) ($_POST['estado_logistico'] ?? 'DISPONIBLE')));
        $estadosValidos = ['DISPONIBLE', 'EN_RUTA', 'INACTIVO'];
        if (!in_array($estadoLogistico, $estadosValidos, true)) {
            $estadoLogistico = 'DISPONIBLE';
        }

        if ($empleadoId === '') {
            throw new Exception('Debes seleccionar un empleado (Chofer o Repartidor).');
        }

        $licDigits = preg_replace('/[^0-9]/', '', $numeroLicencia);
        if (strlen($licDigits) !== 11) {
            throw new Exception('El número de licencia debe contener exactamente 11 dígitos (Formato: 000-0000000-0).');
        }
        $numeroLicencia = substr($licDigits, 0, 3) . '-' . substr($licDigits, 3, 7) . '-' . substr($licDigits, 10, 1);

        $categoriasValidas = ['CAT_01', 'CAT_02', 'CAT_03', 'CAT_04'];
        if (!in_array($categoriaLicencia, $categoriasValidas, true)) {
            throw new Exception('La categoría de licencia INTRANT seleccionada no es válida (CAT_01 a CAT_04).');
        }

        if ($fechaVenc !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaVenc)) {
            throw new Exception('La fecha de vencimiento de licencia no tiene un formato válido.');
        }

        $telDigits = preg_replace('/[^0-9]/', '', $telefonoMovil);
        if (strlen($telDigits) !== 10) {
            throw new Exception('El teléfono móvil del chofer es obligatorio y debe tener 10 dígitos (Formato: (809) 000-0000).');
        }
        $telefonoMovil = '(' . substr($telDigits, 0, 3) . ') ' . substr($telDigits, 3, 3) . '-' . substr($telDigits, 6, 4);

        $pdo->beginTransaction();

        // Validar empleado y cargo Chofer
        $stEmp = $pdo->prepare("
            SELECT e.empleado_id, e.persona_id, e.cargo, e.estado_laboral, p.nombre_razon_social
            FROM identidad.empleados e
            JOIN identidad.personas p ON p.persona_id = e.persona_id
            WHERE e.empleado_id = ?
            LIMIT 1
        ");
        $stEmp->execute([$empleadoId]);
        $empRow = $stEmp->fetch(PDO::FETCH_ASSOC);
        if (!$empRow) {
            throw new Exception('El empleado seleccionado no existe en el sistema.');
        }

        if ($accion === 'crear_chofer') {
            if (strtoupper((string) $empRow['estado_laboral']) !== 'ACTIVO') {
                throw new Exception('Solo se pueden habilitar como choferes a empleados en estado laboral ACTIVO.');
            }
            if (!preg_match('/chofer|repartidor|delivery/i', (string) $empRow['cargo'])) {
                throw new Exception("El empleado seleccionado tiene el cargo '{$empRow['cargo']}'. Solo empleados con cargo 'Chofer' o 'Repartidor' pueden registrarse aquí.");
            }
            $stYa = $pdo->prepare("SELECT 1 FROM identidad.choferes WHERE empleado_id = ? LIMIT 1");
            $stYa->execute([$empleadoId]);
            if ($stYa->fetchColumn()) {
                throw new Exception('Este empleado ya posee una ficha registrada en Choferes.');
            }
        }

        // Validar unicidad de licencia en identidad.choferes
        $stDupLic = $pdo->prepare("SELECT 1 FROM identidad.choferes WHERE UPPER(numero_licencia) = ? AND empleado_id <> ? LIMIT 1");
        $stDupLic->execute([$numeroLicencia, $empleadoId]);
        if ($stDupLic->fetchColumn()) {
            throw new Exception("El número de licencia '{$numeroLicencia}' ya está asignado a otro chofer.");
        }

        // Sincronizar teléfono principal en identidad.personas
        $pdo->prepare("UPDATE identidad.personas SET telefono_principal = ? WHERE persona_id = ?")
            ->execute([$telefonoMovil, $empRow['persona_id']]);

        if ($accion === 'crear_chofer') {
            if ($estadoLogistico === 'EN_RUTA') {
                $estadoLogistico = 'DISPONIBLE';
            }

            $stIns = $pdo->prepare("
                INSERT INTO identidad.choferes (
                    empleado_id, numero_licencia, categoria_licencia,
                    fecha_vencimiento_licencia, telefono_movil, estado_logistico
                ) VALUES (?, ?, ?, ?, ?, ?)
            ");
            $stIns->execute([
                $empleadoId,
                $numeroLicencia,
                $categoriaLicencia,
                $fechaVenc,
                $telefonoMovil,
                $estadoLogistico
            ]);

            // Guardar matriz de zonas si fue enviada en el mismo formulario
            if (isset($_POST['zonas_json'])) {
                $zonasRawForm = json_decode((string) $_POST['zonas_json'], true);
                $zonasForm = is_array($zonasRawForm) ? $zonasRawForm : [];
                if (empty($zonasForm)) {
                    throw new Exception('Debes asignar al menos una Zona Principal al chofer.');
                }
                $tienePrin = false;
                foreach ($zonasForm as $zf) {
                    if (!empty($zf['es_ruta_principal'])) {
                        $tienePrin = true;
                        break;
                    }
                }
                if (!$tienePrin) {
                    $zonasForm[0]['es_ruta_principal'] = true;
                }

                $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = ?")->execute([$empleadoId]);
                $stChkZ = $pdo->prepare("SELECT 1 FROM ventas.zonas_delivery WHERE id = ? LIMIT 1");
                $stInsZ = $pdo->prepare("
                    INSERT INTO ventas.repartidor_zonas (repartidor_id, zona_id, es_ruta_principal)
                    VALUES (?, ?, ?)
                    ON CONFLICT (repartidor_id, zona_id) DO UPDATE SET es_ruta_principal = EXCLUDED.es_ruta_principal
                ");
                foreach ($zonasForm as $zf) {
                    $zId = (int) ($zf['zona_id'] ?? 0);
                    if ($zId <= 0) continue;
                    $stChkZ->execute([$zId]);
                    if (!$stChkZ->fetchColumn()) continue;
                    $stInsZ->execute([$empleadoId, $zId, !empty($zf['es_ruta_principal']) ? 'true' : 'false']);
                }
            }

            $pdo->commit();
            responderCond('success', "Ficha de chofer y zonas registradas para {$empRow['nombre_razon_social']} ({$categoriaLicencia}).", [], 'choferes');
        } else {
            $stAct = $pdo->prepare("SELECT estado_logistico FROM identidad.choferes WHERE empleado_id = ? LIMIT 1 FOR UPDATE");
            $stAct->execute([$empleadoId]);
            $choActual = $stAct->fetch(PDO::FETCH_ASSOC);
            if (!$choActual) {
                throw new Exception('La ficha del chofer no existe.');
            }

            if ($choActual['estado_logistico'] === 'EN_RUTA') {
                $estadoLogistico = 'EN_RUTA';
            } elseif ($estadoLogistico === 'EN_RUTA') {
                $estadoLogistico = $choActual['estado_logistico'];
            }

            $stUpd = $pdo->prepare("
                UPDATE identidad.choferes
                SET numero_licencia = ?,
                    categoria_licencia = ?,
                    fecha_vencimiento_licencia = ?,
                    telefono_movil = ?,
                    estado_logistico = ?
                WHERE empleado_id = ?
            ");
            $stUpd->execute([
                $numeroLicencia,
                $categoriaLicencia,
                $fechaVenc,
                $telefonoMovil,
                $estadoLogistico,
                $empleadoId
            ]);

            // Actualizar matriz de zonas en la misma ventana de edición
            if (isset($_POST['zonas_json'])) {
                $zonasRawForm = json_decode((string) $_POST['zonas_json'], true);
                $zonasForm = is_array($zonasRawForm) ? $zonasRawForm : [];
                if (empty($zonasForm)) {
                    throw new Exception('El chofer debe mantener al menos una Zona Principal asignada.');
                }
                $tienePrin = false;
                foreach ($zonasForm as $zf) {
                    if (!empty($zf['es_ruta_principal'])) {
                        $tienePrin = true;
                        break;
                    }
                }
                if (!$tienePrin) {
                    $zonasForm[0]['es_ruta_principal'] = true;
                }

                $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = ?")->execute([$empleadoId]);
                $stChkZ = $pdo->prepare("SELECT 1 FROM ventas.zonas_delivery WHERE id = ? LIMIT 1");
                $stInsZ = $pdo->prepare("
                    INSERT INTO ventas.repartidor_zonas (repartidor_id, zona_id, es_ruta_principal)
                    VALUES (?, ?, ?)
                    ON CONFLICT (repartidor_id, zona_id) DO UPDATE SET es_ruta_principal = EXCLUDED.es_ruta_principal
                ");
                foreach ($zonasForm as $zf) {
                    $zId = (int) ($zf['zona_id'] ?? 0);
                    if ($zId <= 0) continue;
                    $stChkZ->execute([$zId]);
                    if (!$stChkZ->fetchColumn()) continue;
                    $stInsZ->execute([$empleadoId, $zId, !empty($zf['es_ruta_principal']) ? 'true' : 'false']);
                }
            }

            $pdo->commit();
            responderCond('success', "Ficha y zonas del chofer {$empRow['nombre_razon_social']} actualizadas correctamente.", [], 'choferes');
        }
    }

    // ========================================================================
    // 2. ACTIVAR / INACTIVAR CHOFER (TOGGLE UNIFICADO)
    // ========================================================================
    if ($accion === 'toggle_activo_chofer') {
        $empleadoId = trim((string) ($_POST['empleado_id'] ?? ''));
        $activar = filter_var($_POST['activo'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($empleadoId === '') {
            throw new Exception('Identificador de chofer inválido.');
        }

        $stRuta = $pdo->prepare("SELECT estado_logistico FROM identidad.choferes WHERE empleado_id = ? LIMIT 1");
        $stRuta->execute([$empleadoId]);
        $estActual = $stRuta->fetchColumn();
        if (!$estActual) {
            throw new Exception('Ficha de chofer no encontrada.');
        }
        if ($estActual === 'EN_RUTA') {
            throw new Exception('No puedes cambiar el estado del chofer mientras se encuentra EN RUTA.');
        }

        $nuevoEst = $activar ? 'DISPONIBLE' : 'INACTIVO';
        $pdo->prepare("UPDATE identidad.choferes SET estado_logistico = ? WHERE empleado_id = ?")
            ->execute([$nuevoEst, $empleadoId]);

        responderCond('success', $activar ? 'Chofer activado y disponible.' : 'Chofer marcado como inactivo.', [], 'choferes');
    }

    // ========================================================================
    // 2B. ELIMINAR FICHA DE CHOFER
    // ========================================================================
    if ($accion === 'eliminar_chofer') {
        $empleadoId = trim((string) ($_POST['empleado_id'] ?? ''));
        if ($empleadoId === '') {
            throw new Exception('Identificador de chofer inválido.');
        }

        $stRuta = $pdo->prepare("SELECT estado_logistico FROM identidad.choferes WHERE empleado_id = ? LIMIT 1");
        $stRuta->execute([$empleadoId]);
        $estActual = $stRuta->fetchColumn();
        if ($estActual === 'EN_RUTA') {
            throw new Exception('No puedes eliminar al chofer mientras se encuentra EN RUTA.');
        }

        $stViajes = $pdo->prepare("SELECT COUNT(*) FROM ventas.consignacion_envios WHERE chofer_id = ?");
        $stViajes->execute([$empleadoId]);
        if ((int) $stViajes->fetchColumn() > 0) {
            throw new Exception('Este chofer posee historial de viajes de consignación. Desactívalo en Editar en lugar de eliminarlo.');
        }

        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = ?")->execute([$empleadoId]);
        $pdo->prepare("DELETE FROM identidad.choferes WHERE empleado_id = ?")->execute([$empleadoId]);
        $pdo->commit();

        responderCond('success', 'Ficha de chofer retirada exitosamente.', [], 'choferes');
    }

    // ========================================================================
    // 3. ASIGNAR ZONAS A CONDUCTOR (ventas.repartidor_zonas)
    // ========================================================================
    if ($accion === 'guardar_zonas_conductor') {
        $empleadoId = trim((string) ($_POST['empleado_id'] ?? ''));
        $zonasRaw   = json_decode((string) ($_POST['zonas_json'] ?? '[]'), true);
        $zonasList  = is_array($zonasRaw) ? $zonasRaw : [];

        if ($empleadoId === '') {
            throw new Exception('Identificador de conductor no válido.');
        }

        // Validación obligatoria: el empleado_id debe existir en identidad.choferes O identidad.repartidores
        $stValConductor = $pdo->prepare("
            SELECT (
                EXISTS (SELECT 1 FROM identidad.choferes ch WHERE ch.empleado_id = :emp)
                OR EXISTS (SELECT 1 FROM identidad.repartidores r WHERE r.empleado_id = :emp)
            ) AS es_conductor_valido
        ");
        $stValConductor->execute([':emp' => $empleadoId]);
        $esValido = $stValConductor->fetchColumn();
        if (!($esValido === true || $esValido === 't' || $esValido == 1)) {
            throw new Exception('El empleado indicado no posee ficha activa en Choferes ni en Repartidores.');
        }

        $pdo->beginTransaction();

        $pdo->prepare("DELETE FROM ventas.repartidor_zonas WHERE repartidor_id = ?")->execute([$empleadoId]);

        if (!empty($zonasList)) {
            $stChkZona = $pdo->prepare("SELECT 1 FROM ventas.zonas_delivery WHERE id = ? LIMIT 1");
            $stInsZona = $pdo->prepare("
                INSERT INTO ventas.repartidor_zonas (repartidor_id, zona_id, es_ruta_principal)
                VALUES (?, ?, ?)
                ON CONFLICT (repartidor_id, zona_id) DO UPDATE SET es_ruta_principal = EXCLUDED.es_ruta_principal
            ");

            foreach ($zonasList as $zn) {
                $zId = (int) ($zn['zona_id'] ?? 0);
                if ($zId <= 0) {
                    continue;
                }
                $stChkZona->execute([$zId]);
                if (!$stChkZona->fetchColumn()) {
                    continue;
                }
                $esPrin = !empty($zn['es_ruta_principal']) ? 'true' : 'false';
                $stInsZona->execute([$empleadoId, $zId, $esPrin]);
            }
        }

        $pdo->commit();
        responderCond('success', 'Zonas de envío actualizadas correctamente para el conductor.', [], $tab);
    }

    // ========================================================================
    // 4. CREAR O EDITAR REPARTIDOR DELIVERY (identidad.repartidores + vehiculo_id)
    // ========================================================================
    if ($accion === 'crear_repartidor' || $accion === 'editar_repartidor') {
        $empleadoId       = trim((string) ($_POST['empleado_id'] ?? $_POST['empleado_id_edit'] ?? ''));
        $numeroLicencia   = strtoupper(trim((string) ($_POST['numero_licencia'] ?? '')));
        $telefonoRep      = trim((string) ($_POST['telefono_principal'] ?? ''));
        $vehiculoId       = !empty($_POST['vehiculo_id']) ? (int) $_POST['vehiculo_id'] : null;
        $capacidadPedidos = max(1, (int) ($_POST['capacidad_pedidos'] ?? 1));
        $estadoLogistico  = strtoupper(trim((string) ($_POST['estado_logistico'] ?? 'BASE')));

        if ($empleadoId === '') {
            throw new Exception('Debes seleccionar un empleado del personal para habilitarlo como repartidor.');
        }

        $licDigits = preg_replace('/[^0-9]/', '', $numeroLicencia);
        if (strlen($licDigits) !== 11) {
            throw new Exception('El número de licencia de conducir debe tener exactamente 11 dígitos (Formato: 000-0000000-0).');
        }
        $numeroLicencia = substr($licDigits, 0, 3) . '-' . substr($licDigits, 3, 7) . '-' . substr($licDigits, 10, 1);

        $telDigits = preg_replace('/[^0-9]/', '', $telefonoRep);
        if (strlen($telDigits) !== 10) {
            throw new Exception('El número de teléfono móvil del repartidor debe tener 10 dígitos (Formato: (809) 000-0000).');
        }
        $telefonoRep = '(' . substr($telDigits, 0, 3) . ') ' . substr($telDigits, 3, 3) . '-' . substr($telDigits, 6, 4);

        if (!$vehiculoId || $vehiculoId <= 0) {
            throw new Exception('Debes seleccionar un vehículo habilitado para Delivery.');
        }

        $estadosLogisticosPermitidos = ['BASE', 'EN_RUTA_CON_ESPACIO', 'EN_RUTA_LLENO', 'INACTIVO'];
        if (!in_array($estadoLogistico, $estadosLogisticosPermitidos, true)) {
            $estadoLogistico = 'BASE';
        }

        $pdo->beginTransaction();

        // Validar que el vehículo exista y permita uso en DELIVERY o AMBOS
        $stVeh = $pdo->prepare("
            SELECT id, placa, tipo_vehiculo, marca, modelo, tipo_uso, activo
            FROM ventas.vehiculos
            WHERE id = ?
            LIMIT 1
        ");
        $stVeh->execute([$vehiculoId]);
        $vehRow = $stVeh->fetch(PDO::FETCH_ASSOC);
        if (!$vehRow) {
            throw new Exception('El vehículo seleccionado no existe en la flota.');
        }
        if (!in_array(strtoupper((string) $vehRow['tipo_uso']), ['DELIVERY', 'AMBOS'], true)) {
            throw new Exception("El vehículo {$vehRow['placa']} está configurado exclusivamente para CONSIGNACION.");
        }

        // VALIDACIÓN DE TURNOS COMPARTIDOS SIN SOLAPAMIENTO EN ventas.repartidor_horarios:
        $stSolape = $pdo->prepare("
            SELECT p2.nombre_razon_social AS otro_repartidor,
                   e2.codigo_empleado AS otro_codigo,
                   h1.dia_semana,
                   TO_CHAR(h1.hora_inicio, 'HH24:MI') AS mi_inicio,
                   TO_CHAR(h1.hora_fin, 'HH24:MI') AS mi_fin,
                   TO_CHAR(h2.hora_inicio, 'HH24:MI') AS otro_inicio,
                   TO_CHAR(h2.hora_fin, 'HH24:MI') AS otro_fin
            FROM ventas.repartidor_horarios h1
            JOIN identidad.repartidores r2
                 ON r2.vehiculo_id = :veh
                AND r2.empleado_id <> :emp
            JOIN ventas.repartidor_horarios h2
                 ON h2.repartidor_id = r2.empleado_id
                AND h2.dia_semana = h1.dia_semana
                AND h1.hora_inicio < h2.hora_fin
                AND h1.hora_fin > h2.hora_inicio
            JOIN identidad.empleados e2 ON e2.empleado_id = r2.empleado_id
            JOIN identidad.personas p2 ON p2.persona_id = e2.persona_id
            ORDER BY h1.dia_semana ASC, h1.hora_inicio ASC
            LIMIT 1
        ");
        $stSolape->execute([
            ':veh' => $vehiculoId,
            ':emp' => $empleadoId,
        ]);
        $conflicto = $stSolape->fetch(PDO::FETCH_ASSOC);
        if ($conflicto) {
            $diaLbl = $diasNombres[(int) $conflicto['dia_semana']] ?? ('Día ' . $conflicto['dia_semana']);
            throw new Exception(
                "Conflicto de vehículo compartido ({$vehRow['placa']}): el horario de este repartidor el {$diaLbl} ({$conflicto['mi_inicio']} - {$conflicto['mi_fin']}) " .
                "se solapa con el turno de {$conflicto['otro_repartidor']} ({$conflicto['otro_inicio']} - {$conflicto['otro_fin']})."
            );
        }

        // Actualizar teléfono en identidad.personas
        $pdo->prepare("
            UPDATE identidad.personas
            SET telefono_principal = ?
            WHERE persona_id = (SELECT persona_id FROM identidad.empleados WHERE empleado_id = ?)
        ")->execute([$telefonoRep, $empleadoId]);

        // Validar unicidad de licencia en identidad.repartidores
        $stChkLic = $pdo->prepare("SELECT 1 FROM identidad.repartidores WHERE UPPER(numero_licencia) = ? AND empleado_id <> ? LIMIT 1");
        $stChkLic->execute([$numeroLicencia, $empleadoId]);
        if ($stChkLic->fetchColumn()) {
            throw new Exception("La licencia '{$numeroLicencia}' ya está asignada a otro repartidor.");
        }

        if ($accion === 'crear_repartidor') {
            $stChkRep = $pdo->prepare("SELECT 1 FROM identidad.repartidores WHERE empleado_id = ? LIMIT 1");
            $stChkRep->execute([$empleadoId]);
            if ($stChkRep->fetchColumn()) {
                throw new Exception('El empleado seleccionado ya se encuentra registrado como repartidor.');
            }

            if (in_array($estadoLogistico, ['EN_RUTA_CON_ESPACIO', 'EN_RUTA_LLENO'], true)) {
                $estadoLogistico = 'BASE';
            }

            $stInsRep = $pdo->prepare("
                INSERT INTO identidad.repartidores (
                    empleado_id, numero_licencia, estado_logistico, capacidad_pedidos, vehiculo_id
                ) VALUES (?, ?, ?, ?, ?)
            ");
            $stInsRep->execute([$empleadoId, $numeroLicencia, $estadoLogistico, $capacidadPedidos, $vehiculoId]);

            $pdo->prepare("UPDATE identidad.empleados SET cargo = 'Repartidor Delivery' WHERE empleado_id = ? AND cargo NOT ILIKE '%Repartidor%'")
                ->execute([$empleadoId]);

            $pdo->commit();
            responderCond('success', "Repartidor registrado exitosamente con vehículo '{$vehRow['placa']}'.", [], 'repartidores');
        } else {

            $stRepAct = $pdo->prepare("SELECT estado_logistico FROM identidad.repartidores WHERE empleado_id = ? LIMIT 1 FOR UPDATE");
            $stRepAct->execute([$empleadoId]);
            $estRepActual = $stRepAct->fetchColumn();

            if (in_array($estRepActual, ['EN_RUTA_CON_ESPACIO', 'EN_RUTA_LLENO'], true)) {
                $estadoLogistico = $estRepActual;
            } elseif (in_array($estadoLogistico, ['EN_RUTA_CON_ESPACIO', 'EN_RUTA_LLENO'], true)) {
                $estadoLogistico = $estRepActual ?: 'BASE';
            }
            $stUpRep = $pdo->prepare("
                UPDATE identidad.repartidores
                SET numero_licencia = ?,
                    vehiculo_id = ?,
                    estado_logistico = ?,
                    capacidad_pedidos = ?
                WHERE empleado_id = ?
            ");
            $stUpRep->execute([$numeroLicencia, $vehiculoId, $estadoLogistico, $capacidadPedidos, $empleadoId]);

            $pdo->commit();
            responderCond('success', "Ficha del repartidor actualizada correctamente (Vehículo {$vehRow['placa']}).", [], 'repartidores');
        }
    }

    // ========================================================================
    // 5. CAMBIAR ESTADO LOGÍSTICO O ELIMINAR REPARTIDOR
    // ========================================================================
    if ($accion === 'cambiar_estado_repartidor') {
        $empleadoId     = trim((string) ($_POST['empleado_id'] ?? ''));
        $nuevoEstadoLog = strtoupper(trim((string) ($_POST['nuevo_estado_logistico'] ?? 'BASE')));

        if ($empleadoId === '') {
            throw new Exception('Identificador de repartidor no válido.');
        }

        $pdo->prepare("UPDATE identidad.repartidores SET estado_logistico = ? WHERE empleado_id = ?")
            ->execute([$nuevoEstadoLog, $empleadoId]);

        responderCond('success', "Estado logístico actualizado a '{$nuevoEstadoLog}'.", [], 'repartidores');
    }

    if ($accion === 'eliminar_repartidor') {
        $empleadoId = trim((string) ($_POST['empleado_id'] ?? ''));
        if ($empleadoId === '') {
            throw new Exception('Identificador no válido.');
        }

        $stPed = $pdo->prepare("SELECT 1 FROM ventas.pedidos_delivery WHERE repartidor_id = ? AND estado_delivery = 'EN_CAMINO' LIMIT 1");
        $stPed->execute([$empleadoId]);
        if ($stPed->fetchColumn()) {
            throw new Exception('No puedes desvincular al repartidor porque tiene entregas en ruta en este momento.');
        }

        $pdo->prepare("DELETE FROM identidad.repartidores WHERE empleado_id = ?")->execute([$empleadoId]);
        responderCond('success', 'Perfil de repartidor delivery retirado exitosamente.', [], 'repartidores');
    }

    throw new Exception("Acción '{$accion}' no reconocida por el controlador.");
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    responderCond('error', $e->getMessage(), [], $tab);
}