<?php
/**
 * ============================================================================
 * Backend Único de Reportes Operativos Dinámicos (RBAC Capa 2 + Switch SQL)
 * House & Ice • Sistema Administrativo (ERP Licorero)
 * Ubicación: Reportes y Auditoria/ReportesOperativos/generar_reporte.php
 * ============================================================================
 */

require_once __DIR__ . '/../../config/conexion.php';
require_once __DIR__ . '/catalogo_reportes.php';

if (!function_exists('roFormatoMoneda')) {
    function roFormatoMoneda(float $monto, string $simbolo = 'RD$'): string
    {
        $signo = $monto < 0 ? '-' : '';
        return $signo . $simbolo . ' ' . number_format(abs($monto), 2);
    }
}

if (!function_exists('roFormatoFecha')) {
    function roFormatoFecha(?string $fecha, bool $conHora = false): string
    {
        if (!$fecha) {
            return '—';
        }
        $ts = strtotime($fecha);
        if ($ts === false) {
            return $fecha;
        }
        return $conHora ? date('d/m/Y H:i', $ts) : date('d/m/Y', $ts);
    }
}

if (!function_exists('roValidarFechaOpcional')) {
    function roValidarFechaOpcional(?string $valor): ?string
    {
        $v = trim((string) $valor);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        return null;
    }
}

if (!function_exists('roAplicarFiltroFecha')) {
    function roAplicarFiltroFecha(string &$sql, array &$bind, string $exprFecha, ?string $fi, ?string $ff, string $pFi = ':fi', string $pFf = ':ff'): void
    {
        if ($fi !== null && $ff !== null) {
            $sql .= " AND {$exprFecha} BETWEEN {$pFi} AND {$pFf}";
            $bind[$pFi] = $fi;
            $bind[$pFf] = $ff;
        } elseif ($fi !== null) {
            $sql .= " AND {$exprFecha} >= {$pFi}";
            $bind[$pFi] = $fi;
        } elseif ($ff !== null) {
            $sql .= " AND {$exprFecha} <= {$pFf}";
            $bind[$pFf] = $ff;
        }
    }
}

if (!function_exists('roColumnaExiste')) {
    function roColumnaExiste(PDO $pdo, string $esquema, string $tabla, string $columna): bool
    {
        static $cache = [];
        $key = "{$esquema}.{$tabla}.{$columna}";
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        $st = $pdo->prepare("
            SELECT 1
            FROM information_schema.columns
            WHERE table_schema = :s AND table_name = :t AND column_name = :c
            LIMIT 1
        ");
        $st->execute([':s' => $esquema, ':t' => $tabla, ':c' => $columna]);
        $cache[$key] = (bool) $st->fetchColumn();
        return $cache[$key];
    }
}

if (!function_exists('roResolverIdPropio')) {
    /**
     * Resuelve el identificador real del usuario en sesión según lo que requiera la tabla:
     * - 'usuario_id': UUID de seguridad.usuarios (ej. ventas.facturas.vendedor_id)
     * - 'empleado_id': UUID de identidad.empleados / repartidores (ej. ventas.pedidos_delivery.repartidor_id)
     */
    function roResolverIdPropio(PDO $pdo, string $usuarioId, string $tipo): ?string
    {
        if ($tipo === 'empleado_id') {
            $st = $pdo->prepare("
                SELECT e.empleado_id
                FROM seguridad.usuarios u
                JOIN identidad.empleados e ON e.persona_id = u.persona_id
                WHERE u.usuario_id = :uid
                LIMIT 1
            ");
            $st->execute([':uid' => $usuarioId]);
            $empId = $st->fetchColumn();
            return $empId ? (string) $empId : null;
        }
        return $usuarioId;
    }
}

if (!function_exists('roAplicarFiltroUsuario')) {
    /**
     * Inyecta automáticamente la cláusula SQL de propietario del registro según
     * la columna configurada en $CATALOGO_REPORTES['columna_usuario'].
     * - Si $soloPropio es true (Cajero / Repartidor): ignora filtros manuales y fuerza = :usuario_actual.
     * - Si $soloPropio es false (Global) y eligió un filtro (cajero_id / repartidor_id): aplica = :filtro_usuario_val.
     */
    function roAplicarFiltroUsuario(PDO $pdo, string &$sql, array &$bind, array $cfg, bool $soloPropio, string $usuarioActualId, string $valorFiltroManual): void
    {
        $col = trim((string) ($cfg['columna_usuario'] ?? ''));
        if ($col === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*$/', $col)) {
            return;
        }
        if ($soloPropio) {
            $tipo = (string) ($cfg['tipo_id_usuario'] ?? 'usuario_id');
            $idPropio = roResolverIdPropio($pdo, $usuarioActualId, $tipo);
            if ($idPropio === null || $idPropio === '') {
                // Si el usuario no tiene registro de empleado/repartidor asociado, nunca devolver filas ajenas
                $sql .= " AND 1 = 0";
                return;
            }
            $sql .= " AND {$col} = :usuario_actual";
            $bind[':usuario_actual'] = $idPropio;
        } elseif ($valorFiltroManual !== '') {
            $sql .= " AND {$col} = :filtro_usuario_val";
            $bind[':filtro_usuario_val'] = $valorFiltroManual;
        }
    }
}

if (!function_exists('ejecutarReporteOperativo')) {
    /**
     * Valida permisos RBAC (Capa 2) y ejecuta la consulta SQL del reporte solicitado.
     *
     * @return array{http_code:int, payload:array<string,mixed>}
     */
    function ejecutarReporteOperativo(?PDO $pdo, string $reporte, array $params): array
    {
        global $CATALOGO_REPORTES;

        $usuarioActualId = (string) ($_SESSION['usuario']['usuario_id'] ?? $_SESSION['usuario_id'] ?? '');
        if ($usuarioActualId === '') {
            return [
                'http_code' => 401,
                'payload' => ['ok' => false, 'mensaje' => 'Sesión no iniciada.'],
            ];
        }

        if (!$pdo) {
            return [
                'http_code' => 500,
                'payload' => ['ok' => false, 'mensaje' => 'Sin conexión con la base de datos PostgreSQL.'],
            ];
        }

        $reporte = trim($reporte);
        if ($reporte === '' || !isset($CATALOGO_REPORTES[$reporte])) {
            return [
                'http_code' => 400,
                'payload' => ['ok' => false, 'mensaje' => 'Reporte no reconocido en el catálogo maestro.'],
            ];
        }

        $cfg = $CATALOGO_REPORTES[$reporte];

        // CAPA 2 RBAC: Validación estricta antes de ejecutar cualquier SQL
        if (!usuarioPuedeVerReporteOperativo($cfg)) {
            return [
                'http_code' => 403,
                'payload' => [
                    'ok' => false,
                    'mensaje' => 'Acceso Denegado: no posee el permiso requerido (' . $cfg['permiso'] . ') para este reporte.',
                ],
            ];
        }

        $soloPropio = reporteOperativoSoloPropio($cfg);

        // Blindaje: si el usuario solo tiene permiso propio pero el reporte no declara columna_usuario, bloquear
        if ($soloPropio && empty($cfg['columna_usuario'])) {
            return [
                'http_code' => 403,
                'payload' => [
                    'ok' => false,
                    'mensaje' => 'Acceso Denegado: este reporte es exclusivamente global y no admite filtrado por usuario.',
                ],
            ];
        }

        $hoy = date('Y-m-d');
        $fi = roValidarFechaOpcional($params['fecha_inicio'] ?? '');
        $ff = roValidarFechaOpcional($params['fecha_fin'] ?? '');
        if ($fi !== null && $ff !== null && $fi > $ff) {
            [$fi, $ff] = [$ff, $fi];
        }

        if ($fi !== null && $ff !== null) {
            $periodoLabel = roFormatoFecha($fi) . ' al ' . roFormatoFecha($ff);
        } elseif ($fi !== null) {
            $periodoLabel = 'Desde ' . roFormatoFecha($fi);
        } elseif ($ff !== null) {
            $periodoLabel = 'Hasta ' . roFormatoFecha($ff);
        } else {
            $periodoLabel = 'Todo el historial';
        }
        $tituloReporte = ($soloPropio && !empty($cfg['titulo_propio'])) ? $cfg['titulo_propio'] : $cfg['titulo'];

        $cajeroId = trim((string) ($params['cajero_id'] ?? ''));
        $repartidorId = trim((string) ($params['repartidor_id'] ?? ''));
        $clienteId = trim((string) ($params['cliente_id'] ?? ''));
        $proveedorId = trim((string) ($params['proveedor_id'] ?? ''));
        $cuentaBancariaId = trim((string) ($params['cuenta_bancaria_id'] ?? ''));
        $estado = strtoupper(trim((string) ($params['estado'] ?? '')));
        $valorFiltroUsuario = (($cfg['filtro_usuario'] ?? '') === 'repartidor_id') ? $repartidorId : $cajeroId;

        if ($estado !== '' && !empty($cfg['estados']) && !in_array($estado, $cfg['estados'], true)) {
            $estado = '';
        }

        $kpis = [];
        $columnas = [];
        $filas = [];

        switch ($reporte) {
            // ================================================================
            // 1. VENTAS POR PERÍODO Y CAJERO
            // ================================================================
            case 'ventas_periodo':
                $sql = "
                    SELECT f.numero_factura,
                           COALESCE(NULLIF(TRIM(f.ncf), ''), f.tipo_ncf) AS ncf_mostrar,
                           f.fecha_emision,
                           COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente,
                           COALESCE(pu.nombre_razon_social, u.username, 'N/A') AS cajero,
                           f.origen_venta,
                           f.condicion_pago,
                           (f.monto_descuento * COALESCE(f.tasa_cambio, 1)) AS descuento_dop,
                           (f.monto_total * COALESCE(f.tasa_cambio, 1)) AS total_dop,
                           f.estado
                    FROM ventas.facturas f
                    LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
                    LEFT JOIN seguridad.usuarios u ON u.usuario_id = f.vendedor_id
                    LEFT JOIN identidad.personas pu ON pu.persona_id = u.persona_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'f.fecha_emision::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($estado !== '') {
                    $sql .= " AND f.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY f.fecha_emision DESC, f.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $totalFacturado = 0.0;
                $totalDescuentos = 0.0;
                $cantValidas = 0;

                foreach ($rows as $r) {
                    $esAnulada = ($r['estado'] === 'ANULADA');
                    if (!$esAnulada || $estado === 'ANULADA') {
                        $totalFacturado += (float) $r['total_dop'];
                        $totalDescuentos += (float) $r['descuento_dop'];
                        $cantValidas++;
                    }
                    $filas[] = [
                        $r['numero_factura'],
                        $r['ncf_mostrar'],
                        roFormatoFecha($r['fecha_emision'], true),
                        $r['cliente'],
                        $r['cajero'],
                        $r['origen_venta'] . ' / ' . $r['condicion_pago'],
                        roFormatoMoneda((float) $r['descuento_dop']),
                        roFormatoMoneda((float) $r['total_dop']),
                        $r['estado'],
                    ];
                }

                $ticketProm = $cantValidas > 0 ? ($totalFacturado / $cantValidas) : 0.0;
                $columnas = ['Factura', 'NCF', 'Fecha', 'Cliente', 'Cajero', 'Origen / Cond.', 'Descuento', 'Total (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Total Facturado', 'valor' => roFormatoMoneda($totalFacturado), 'color' => 'green'],
                    ['label' => 'Cantidad de Facturas', 'valor' => number_format(count($rows)) . ' facturas', 'color' => 'blue'],
                    ['label' => 'Total Descuentos', 'valor' => roFormatoMoneda($totalDescuentos), 'color' => 'gold'],
                    ['label' => 'Ticket Promedio', 'valor' => roFormatoMoneda($ticketProm), 'color' => 'neutral'],
                ];
                break;

            // ================================================================
            // 2. ARQUEOS DE CAJA Y DIFERENCIAS
            // ================================================================
            case 'arqueos_caja':
                $sql = "
                    SELECT sc.id,
                           cp.nombre_equipo AS caja_nombre,
                           COALESCE(pu.nombre_razon_social, u.username, 'N/A') AS cajero,
                           sc.fecha_apertura,
                           sc.fecha_cierre,
                           sc.monto_inicial_efectivo,
                           COALESCE(arq.esperado_ef, sc.monto_efectivo_esperado, 0) AS efec_esperado,
                           COALESCE(arq.declarado_ef, sc.monto_efectivo_declarado, 0) AS efec_declarado,
                           COALESCE(arq.diferencia_ef, sc.diferencia_descuadre, 0) AS diferencia,
                           sc.estado
                    FROM ventas.sesiones_caja sc
                    JOIN ventas.cajas_pos cp ON cp.id = sc.caja_id
                    JOIN seguridad.usuarios u ON u.usuario_id = sc.cajero_id
                    LEFT JOIN identidad.personas pu ON pu.persona_id = u.persona_id
                    LEFT JOIN (
                        SELECT ad.sesion_caja_id,
                               SUM(ad.monto_esperado_sistema) AS esperado_ef,
                               SUM(ad.monto_declarado_cajero) AS declarado_ef,
                               SUM(ad.diferencia) AS diferencia_ef
                        FROM ventas.arqueo_detalles ad
                        JOIN ventas.metodos_pago mp ON mp.id = ad.metodo_pago_id
                        WHERE UPPER(mp.codigo) = 'EFECTIVO'
                        GROUP BY ad.sesion_caja_id
                    ) arq ON arq.sesion_caja_id = sc.id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'sc.fecha_apertura::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($estado !== '') {
                    $sql .= " AND sc.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY sc.fecha_apertura DESC, sc.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $sumEsperado = 0.0;
                $sumDeclarado = 0.0;
                $sumDiferencia = 0.0;

                foreach ($rows as $r) {
                    $esp = (float) $r['efec_esperado'];
                    $dec = (float) $r['efec_declarado'];
                    $dif = (float) $r['diferencia'];
                    $sumEsperado += $esp;
                    $sumDeclarado += $dec;
                    $sumDiferencia += $dif;

                    $filas[] = [
                        'SES-' . $r['id'],
                        $r['caja_nombre'],
                        $r['cajero'],
                        roFormatoFecha($r['fecha_apertura'], true),
                        roFormatoFecha($r['fecha_cierre'], true),
                        roFormatoMoneda((float) $r['monto_inicial_efectivo']),
                        roFormatoMoneda($esp),
                        roFormatoMoneda($dec),
                        roFormatoMoneda($dif),
                        $r['estado'],
                    ];
                }

                $colorDif = $sumDiferencia < -0.005 ? 'red' : ($sumDiferencia > 0.005 ? 'gold' : 'green');
                $columnas = ['Sesión', 'Caja POS', 'Cajero', 'Apertura', 'Cierre', 'Fondo Inicial', 'Efec. Esperado', 'Efec. Declarado', 'Diferencia', 'Estado'];
                $kpis = [
                    ['label' => 'Sesiones Auditadas', 'valor' => number_format(count($rows)) . ' turnos', 'color' => 'blue'],
                    ['label' => 'Efectivo Esperado', 'valor' => roFormatoMoneda($sumEsperado), 'color' => 'neutral'],
                    ['label' => 'Efectivo Declarado', 'valor' => roFormatoMoneda($sumDeclarado), 'color' => 'gold'],
                    ['label' => 'Diferencia Neta', 'valor' => roFormatoMoneda($sumDiferencia), 'color' => $colorDif],
                ];
                break;

            // ================================================================
            // 3. ESTADO DE COTIZACIONES
            // ================================================================
            case 'cotizaciones':
                $sql = "
                    SELECT c.numero_cotizacion,
                           c.fecha_emision,
                           c.fecha_vencimiento,
                           COALESCE(pc.nombre_razon_social, 'Cliente') AS cliente,
                           COALESCE(pu.nombre_razon_social, u.username, 'N/A') AS vendedor,
                           (c.monto_total * COALESCE(c.tasa_cambio, 1)) AS total_dop,
                           COALESCE(fg.numero_factura, '—') AS factura_gen,
                           c.estado
                    FROM ventas.cotizaciones c
                    LEFT JOIN identidad.personas pc ON pc.persona_id = c.cliente_id
                    LEFT JOIN seguridad.usuarios u ON u.usuario_id = c.vendedor_id
                    LEFT JOIN identidad.personas pu ON pu.persona_id = u.persona_id
                    LEFT JOIN ventas.facturas fg ON fg.id = c.factura_generada_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'c.fecha_emision::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($clienteId !== '') {
                    $sql .= " AND c.cliente_id = :cliente_id";
                    $bind[':cliente_id'] = $clienteId;
                }
                if ($estado !== '') {
                    $sql .= " AND c.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY c.fecha_emision DESC, c.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $totalCotizado = 0.0;
                $convertidas = 0;

                foreach ($rows as $r) {
                    $totalCotizado += (float) $r['total_dop'];
                    if ($r['estado'] === 'CONVERTIDA_A_FACTURA') {
                        $convertidas++;
                    }
                    $filas[] = [
                        $r['numero_cotizacion'],
                        roFormatoFecha($r['fecha_emision']),
                        roFormatoFecha($r['fecha_vencimiento']),
                        $r['cliente'],
                        $r['vendedor'],
                        roFormatoMoneda((float) $r['total_dop']),
                        $r['factura_gen'],
                        $r['estado'],
                    ];
                }

                $totalRegs = count($rows);
                $tasaConv = $totalRegs > 0 ? round(($convertidas / $totalRegs) * 100, 1) : 0.0;
                $columnas = ['Cotización', 'Emisión', 'Vencimiento', 'Cliente', 'Vendedor', 'Total (DOP)', 'Factura Gen.', 'Estado'];
                $kpis = [
                    ['label' => 'Total Cotizado', 'valor' => roFormatoMoneda($totalCotizado), 'color' => 'gold'],
                    ['label' => 'Convertidas a Factura', 'valor' => "{$convertidas} de {$totalRegs}", 'color' => 'green'],
                    ['label' => 'Tasa de Conversión', 'valor' => number_format($tasaConv, 1) . '%', 'color' => 'blue'],
                ];
                break;

            // ================================================================
            // 4. CONSIGNACIONES DE EVENTOS
            // ================================================================
            case 'consignaciones':
                $sql = "
                    SELECT cg.numero_consignacion,
                           cg.nombre_evento,
                           COALESCE(pc.nombre_razon_social, cg.responsable_evento) AS cliente,
                           cg.fecha_despacho,
                           cg.fecha_estimada_retorno,
                           COALESCE(det.desp, 0) AS uds_desp,
                           COALESCE(det.dev, 0) AS uds_dev,
                           COALESCE(det.cons, 0) AS uds_cons,
                           (cg.monto_deposito_garantia * COALESCE(cg.tasa_cambio, 1)) AS fianza_dop,
                           COALESCE(liq.total_liq, 0) AS liquidado_dop,
                           cg.estado
                    FROM ventas.consignaciones cg
                    LEFT JOIN identidad.personas pc ON pc.persona_id = cg.cliente_id
                    LEFT JOIN (
                        SELECT consignacion_id,
                               SUM(cantidad_despachada) AS desp,
                               SUM(cantidad_devuelta) AS dev,
                               SUM(cantidad_consumida) AS cons
                        FROM ventas.consignaciones_detalle
                        GROUP BY consignacion_id
                    ) det ON det.consignacion_id = cg.id
                    LEFT JOIN (
                        SELECT cf.consignacion_id,
                               SUM(f.monto_total * COALESCE(f.tasa_cambio, 1)) AS total_liq
                        FROM ventas.consignacion_facturas cf
                        JOIN ventas.facturas f ON f.id = cf.factura_id AND f.estado <> 'ANULADA'
                        GROUP BY cf.consignacion_id
                    ) liq ON liq.consignacion_id = cg.id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'cg.fecha_despacho::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($clienteId !== '') {
                    $sql .= " AND cg.cliente_id = :cliente_id";
                    $bind[':cliente_id'] = $clienteId;
                }
                if ($estado !== '') {
                    $sql .= " AND cg.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY cg.fecha_despacho DESC, cg.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $activas = 0;
                $fianzasCustodia = 0.0;
                $totalLiquidado = 0.0;

                foreach ($rows as $r) {
                    if ($r['estado'] === 'DESPACHADA') {
                        $activas++;
                        $fianzasCustodia += (float) $r['fianza_dop'];
                    }
                    $totalLiquidado += (float) $r['liquidado_dop'];

                    $filas[] = [
                        $r['numero_consignacion'],
                        $r['nombre_evento'],
                        $r['cliente'],
                        roFormatoFecha($r['fecha_despacho']),
                        roFormatoFecha($r['fecha_estimada_retorno']),
                        "{$r['uds_desp']} / {$r['uds_dev']} / {$r['uds_cons']}",
                        roFormatoMoneda((float) $r['fianza_dop']),
                        roFormatoMoneda((float) $r['liquidado_dop']),
                        $r['estado'],
                    ];
                }

                $columnas = ['Consignación', 'Evento', 'Cliente', 'Despacho', 'Retorno Est.', 'Desp./Dev./Cons.', 'Fianza (DOP)', 'Liquidado (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Consignaciones Activas', 'valor' => number_format($activas) . ' activas', 'color' => 'blue'],
                    ['label' => 'Fianzas en Custodia', 'valor' => roFormatoMoneda($fianzasCustodia), 'color' => 'gold'],
                    ['label' => 'Total Liquidado', 'valor' => roFormatoMoneda($totalLiquidado), 'color' => 'green'],
                ];
                break;

            // ================================================================
            // 5. DESPACHO Y ENTREGAS DELIVERY
            // ================================================================
            case 'delivery':
                $sql = "
                    SELECT pd.id,
                           f.numero_factura,
                           f.fecha_emision,
                           COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente,
                           zd.nombre AS zona,
                           zd.tarifa_envio,
                           zd.tiempo_promedio_min,
                           COALESCE(pr.nombre_razon_social, 'Sin asignar') AS repartidor,
                           pd.hora_despacho,
                           pd.hora_entrega,
                           pd.estado_delivery
                    FROM ventas.pedidos_delivery pd
                    JOIN ventas.facturas f ON f.id = pd.factura_id
                    LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
                    JOIN ventas.zonas_delivery zd ON zd.id = pd.zona_id
                    LEFT JOIN identidad.empleados emp ON emp.empleado_id = pd.repartidor_id
                    LEFT JOIN identidad.personas pr ON pr.persona_id = emp.persona_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'f.fecha_emision::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($estado !== '') {
                    $sql .= " AND pd.estado_delivery = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY f.fecha_emision DESC, pd.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $entregados = 0;
                $totalTarifas = 0.0;

                foreach ($rows as $r) {
                    if ($r['estado_delivery'] === 'ENTREGADO') {
                        $entregados++;
                    }
                    if ($r['estado_delivery'] !== 'CANCELADO') {
                        $totalTarifas += (float) $r['tarifa_envio'];
                    }

                    $tiempoStr = '—';
                    if (!empty($r['hora_despacho']) && !empty($r['hora_entrega'])) {
                        $mins = max(0, (int) round((strtotime($r['hora_entrega']) - strtotime($r['hora_despacho'])) / 60));
                        $est = (int) ($r['tiempo_promedio_min'] ?? 30);
                        $tiempoStr = "{$mins} min (est. {$est}m)";
                    }

                    $filas[] = [
                        'DEL-' . $r['id'],
                        $r['numero_factura'],
                        roFormatoFecha($r['fecha_emision'], true),
                        $r['cliente'],
                        $r['zona'],
                        $r['repartidor'],
                        roFormatoMoneda((float) $r['tarifa_envio']),
                        $tiempoStr,
                        $r['estado_delivery'],
                    ];
                }

                $columnas = ['Pedido', 'Factura', 'Fecha', 'Cliente', 'Zona', 'Repartidor', 'Tarifa Envío', 'Tiempo Real', 'Estado'];
                $kpis = [
                    ['label' => 'Pedidos Totales', 'valor' => number_format(count($rows)) . ' pedidos', 'color' => 'blue'],
                    ['label' => 'Entregados', 'valor' => number_format($entregados) . ' entregados', 'color' => 'green'],
                    ['label' => 'Recaudado en Tarifas', 'valor' => roFormatoMoneda($totalTarifas), 'color' => 'gold'],
                ];
                break;

            // ================================================================
            // 6. DEVOLUCIONES Y NOTAS DE CRÉDITO (B04)
            // ================================================================
            case 'devoluciones_b04':
                $tieneSaldo = roColumnaExiste($pdo, 'ventas', 'devoluciones', 'saldo_disponible');
                $tieneEstadoSaldo = roColumnaExiste($pdo, 'ventas', 'devoluciones', 'estado_saldo');

                $selSaldo = $tieneSaldo ? "(COALESCE(d.saldo_disponible, 0) * COALESCE(d.tasa_cambio, 1))" : "0";
                $selEstSaldo = $tieneEstadoSaldo ? "COALESCE(d.estado_saldo, 'NO_APLICA')" : "'NO_APLICA'";

                $sql = "
                    SELECT COALESCE(NULLIF(TRIM(d.ncf_nota_credito), ''), 'DEV-' || d.id) AS ncf_b04,
                           COALESCE(NULLIF(TRIM(d.ncf_factura_modificada), ''), f.numero_factura) AS ncf_orig,
                           d.fecha_emision,
                           COALESCE(NULLIF(TRIM(f.razon_social_cliente), ''), pc.nombre_razon_social, 'Consumidor Final') AS cliente,
                           d.metodo_reembolso,
                           (d.monto_total * COALESCE(d.tasa_cambio, 1)) AS total_dop,
                           {$selSaldo} AS saldo_disp_dop,
                           {$selEstSaldo} AS estado_saldo,
                           COALESCE(ps.nombre_razon_social, us.username, 'N/A') AS supervisor
                    FROM ventas.devoluciones d
                    JOIN ventas.facturas f ON f.id = d.factura_id
                    LEFT JOIN identidad.personas pc ON pc.persona_id = f.cliente_id
                    LEFT JOIN seguridad.usuarios us ON us.usuario_id = d.supervisor_id
                    LEFT JOIN identidad.personas ps ON ps.persona_id = us.persona_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'd.fecha_emision::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($clienteId !== '') {
                    $sql .= " AND f.cliente_id = :cliente_id";
                    $bind[':cliente_id'] = $clienteId;
                }

                $sql .= " ORDER BY d.fecha_emision DESC, d.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $totalReembolsado = 0.0;
                $saldoFavorVigente = 0.0;

                foreach ($rows as $r) {
                    $totalReembolsado += (float) $r['total_dop'];
                    if (in_array($r['estado_saldo'], ['DISPONIBLE', 'USADO_PARCIAL'], true)) {
                        $saldoFavorVigente += (float) $r['saldo_disp_dop'];
                    }
                    $saldoTxt = ($r['metodo_reembolso'] === 'SALDO_FAVOR')
                        ? roFormatoMoneda((float) $r['saldo_disp_dop']) . ' (' . $r['estado_saldo'] . ')'
                        : '—';

                    $filas[] = [
                        $r['ncf_b04'],
                        $r['ncf_orig'],
                        roFormatoFecha($r['fecha_emision'], true),
                        $r['cliente'],
                        $r['metodo_reembolso'],
                        roFormatoMoneda((float) $r['total_dop']),
                        $saldoTxt,
                        $r['supervisor'],
                    ];
                }

                $columnas = ['NCF B04', 'NCF Modificado', 'Fecha', 'Cliente', 'Método Reembolso', 'Total (DOP)', 'Saldo a Favor', 'Supervisor'];
                $kpis = [
                    ['label' => 'Notas de Crédito Emitidas', 'valor' => number_format(count($rows)) . ' notas', 'color' => 'blue'],
                    ['label' => 'Total Reembolsado', 'valor' => roFormatoMoneda($totalReembolsado), 'color' => 'red'],
                    ['label' => 'Saldo a Favor Vigente', 'valor' => roFormatoMoneda($saldoFavorVigente), 'color' => 'gold'],
                ];
                break;

            // ================================================================
            // 7. CUENTAS POR COBRAR, COBROS Y NOTAS DE DÉBITO (B03)
            // ================================================================
            case 'cxc_cartera':
                $sql = "
                    SELECT CASE
                               WHEN cxc.nota_debito_id IS NOT NULL THEN 'ND-' || COALESCE(nd.ncf_nota_debito, nd.id::text)
                               ELSE COALESCE(f.numero_factura, 'CXC-' || cxc.id::text)
                           END AS documento,
                           COALESCE(nd.ncf_nota_debito, f.ncf, '—') AS ncf_doc,
                           COALESCE(pc.nombre_razon_social, 'Cliente') AS cliente,
                           cxc.fecha_emision,
                           cxc.fecha_vencimiento,
                           (cxc.monto_original * COALESCE(cxc.tasa_cambio, 1)) AS original_dop,
                           (cxc.saldo_pendiente * COALESCE(cxc.tasa_cambio, 1)) AS saldo_dop,
                           cxc.estado
                    FROM ventas.cuentas_por_cobrar cxc
                    LEFT JOIN identidad.personas pc ON pc.persona_id = cxc.cliente_id
                    LEFT JOIN ventas.facturas f ON f.id = cxc.factura_id
                    LEFT JOIN ventas.notas_debito nd ON nd.id = cxc.nota_debito_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'cxc.fecha_emision', $fi, $ff);

                if ($clienteId !== '') {
                    $sql .= " AND cxc.cliente_id = :cliente_id";
                    $bind[':cliente_id'] = $clienteId;
                }
                if ($estado !== '') {
                    $sql .= " AND cxc.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY cxc.fecha_vencimiento ASC, cxc.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                // Cobros del período (recibos_ingreso_cxc)
                $sqlCobros = "
                    SELECT COALESCE(SUM(monto_total_recibido * COALESCE(tasa_cambio, 1)), 0)
                    FROM ventas.recibos_ingreso_cxc
                    WHERE 1=1
                ";
                $bindCobros = [];
                roAplicarFiltroFecha($sqlCobros, $bindCobros, 'fecha_recibo::date', $fi, $ff);
                if ($clienteId !== '') {
                    $sqlCobros .= " AND cliente_id = :cliente_id";
                    $bindCobros[':cliente_id'] = $clienteId;
                }
                $stCob = $pdo->prepare($sqlCobros);
                $stCob->execute($bindCobros);
                $cobrosPeriodo = (float) $stCob->fetchColumn();

                $deudaTotal = 0.0;
                $vencidasCnt = 0;
                $porVencerTotal = 0.0;

                foreach ($rows as $r) {
                    $saldo = (float) $r['saldo_dop'];
                    $abierta = in_array($r['estado'], ['PENDIENTE', 'PAGADA_PARCIAL'], true) && $saldo > 0;
                    if ($abierta) {
                        $deudaTotal += $saldo;
                        if ($r['fecha_vencimiento'] < $hoy) {
                            $vencidasCnt++;
                        } else {
                            $porVencerTotal += $saldo;
                        }
                    }

                    $filas[] = [
                        $r['documento'],
                        $r['ncf_doc'],
                        $r['cliente'],
                        roFormatoFecha($r['fecha_emision']),
                        roFormatoFecha($r['fecha_vencimiento']),
                        roFormatoMoneda((float) $r['original_dop']),
                        roFormatoMoneda($saldo),
                        $r['estado'],
                    ];
                }

                $columnas = ['Documento', 'NCF', 'Cliente', 'Emisión', 'Vencimiento', 'Original (DOP)', 'Saldo (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Deuda Total por Cobrar', 'valor' => roFormatoMoneda($deudaTotal), 'color' => 'gold'],
                    ['label' => 'Facturas Vencidas', 'valor' => number_format($vencidasCnt) . ' documentos', 'color' => 'red'],
                    ['label' => 'Por Vencer', 'valor' => roFormatoMoneda($porVencerTotal), 'color' => 'blue'],
                    ['label' => 'Cobros del Período', 'valor' => roFormatoMoneda($cobrosPeriodo), 'color' => 'green'],
                ];
                break;

            // ================================================================
            // 8. ÓRDENES DE COMPRA Y RECEPCIONES
            // ================================================================
            case 'compras_ordenes':
                $sql = "
                    SELECT oc.numero_orden,
                           oc.fecha_emision,
                           oc.fecha_esperada,
                           COALESCE(pp.nombre_razon_social, 'Proveedor') AS proveedor,
                           COALESCE(det.ordenada, 0) AS uds_ord,
                           COALESCE(det.recibida, 0) AS uds_rec,
                           COALESCE(rec.cant_rec, 0) AS cant_recepciones,
                           (oc.monto_total_estimado * COALESCE(oc.tasa_cambio, 1)) AS total_dop,
                           oc.estado
                    FROM compras.ordenes_compra oc
                    LEFT JOIN identidad.personas pp ON pp.persona_id = oc.proveedor_id
                    LEFT JOIN (
                        SELECT orden_compra_id,
                               SUM(cantidad_ordenada) AS ordenada,
                               SUM(cantidad_recibida_total) AS recibida
                        FROM compras.orden_compra_detalles
                        GROUP BY orden_compra_id
                    ) det ON det.orden_compra_id = oc.id
                    LEFT JOIN (
                        SELECT orden_compra_id, COUNT(*) AS cant_rec
                        FROM compras.recepciones_compra
                        WHERE orden_compra_id IS NOT NULL
                        GROUP BY orden_compra_id
                    ) rec ON rec.orden_compra_id = oc.id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'oc.fecha_emision::date', $fi, $ff);
                roAplicarFiltroUsuario($pdo, $sql, $bind, $cfg, $soloPropio, $usuarioActualId, $valorFiltroUsuario);

                if ($proveedorId !== '') {
                    $sql .= " AND oc.proveedor_id = :proveedor_id";
                    $bind[':proveedor_id'] = $proveedorId;
                }
                if ($estado !== '') {
                    $sql .= " AND oc.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY oc.fecha_emision DESC, oc.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $montoComprado = 0.0;
                $totalRecepciones = 0;

                foreach ($rows as $r) {
                    if ($r['estado'] !== 'CANCELADA') {
                        $montoComprado += (float) $r['total_dop'];
                    }
                    $totalRecepciones += (int) $r['cant_recepciones'];

                    $filas[] = [
                        $r['numero_orden'],
                        roFormatoFecha($r['fecha_emision']),
                        roFormatoFecha($r['fecha_esperada']),
                        $r['proveedor'],
                        "{$r['uds_rec']} / {$r['uds_ord']} uds.",
                        (string) $r['cant_recepciones'],
                        roFormatoMoneda((float) $r['total_dop']),
                        $r['estado'],
                    ];
                }

                $columnas = ['Orden', 'Emisión', 'Esperada', 'Proveedor', 'Recibido / Ord.', 'Recepciones', 'Total Est. (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Órdenes Emitidas', 'valor' => number_format(count($rows)) . ' órdenes', 'color' => 'blue'],
                    ['label' => 'Monto Total Comprado', 'valor' => roFormatoMoneda($montoComprado), 'color' => 'gold'],
                    ['label' => 'Recepciones Registradas', 'valor' => number_format($totalRecepciones) . ' recepciones', 'color' => 'green'],
                ];
                break;

            // ================================================================
            // 9. CUENTAS POR PAGAR Y COMPROBANTES DE EGRESO
            // ================================================================
            case 'cxp_egresos':
                $sql = "
                    SELECT COALESCE(rc.numero_factura_proveedor, 'CXP-' || cxp.id::text) AS doc_factura,
                           COALESCE(NULLIF(TRIM(rc.ncf_proveedor), ''), '—') AS ncf_prov,
                           COALESCE(pp.nombre_razon_social, 'Proveedor') AS proveedor,
                           cxp.fecha_emision,
                           cxp.fecha_vencimiento,
                           (cxp.monto_original * COALESCE(cxp.tasa_cambio, 1)) AS original_dop,
                           (cxp.saldo_pendiente * COALESCE(cxp.tasa_cambio, 1)) AS saldo_dop,
                           cxp.estado
                    FROM compras.cuentas_por_pagar cxp
                    LEFT JOIN identidad.personas pp ON pp.persona_id = cxp.proveedor_id
                    LEFT JOIN compras.recepciones_compra rc ON rc.id = cxp.recepcion_compra_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'cxp.fecha_emision', $fi, $ff);

                if ($proveedorId !== '') {
                    $sql .= " AND cxp.proveedor_id = :proveedor_id";
                    $bind[':proveedor_id'] = $proveedorId;
                }
                if ($estado !== '') {
                    $sql .= " AND cxp.estado = :estado";
                    $bind[':estado'] = $estado;
                }

                $sql .= " ORDER BY cxp.fecha_vencimiento ASC, cxp.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                // Desembolsado y retenciones en el período
                $sqlEg = "
                    SELECT COALESCE(SUM(monto_total_pagado * COALESCE(tasa_cambio, 1)), 0)
                    FROM compras.comprobantes_egreso_cxp
                    WHERE 1=1
                ";
                $bindEg = [];
                roAplicarFiltroFecha($sqlEg, $bindEg, 'fecha_pago::date', $fi, $ff);
                if ($proveedorId !== '') {
                    $sqlEg .= " AND proveedor_id = :proveedor_id";
                    $bindEg[':proveedor_id'] = $proveedorId;
                }
                $stEg = $pdo->prepare($sqlEg);
                $stEg->execute($bindEg);
                $desembolsadoPeriodo = (float) $stEg->fetchColumn();

                $sqlRet = "
                    SELECT COALESCE(SUM(cer.monto_retenido * COALESCE(ce.tasa_cambio, 1)), 0)
                    FROM compras.comprobante_egreso_retenciones cer
                    JOIN compras.comprobantes_egreso_cxp ce ON ce.id = cer.comprobante_egreso_id
                    WHERE 1=1
                ";
                $bindRet = [];
                roAplicarFiltroFecha($sqlRet, $bindRet, 'ce.fecha_pago::date', $fi, $ff);
                if ($proveedorId !== '') {
                    $sqlRet .= " AND ce.proveedor_id = :proveedor_id";
                    $bindRet[':proveedor_id'] = $proveedorId;
                }
                $stRet = $pdo->prepare($sqlRet);
                $stRet->execute($bindRet);
                $retencionesPeriodo = (float) $stRet->fetchColumn();

                $deudaPendiente = 0.0;
                $vencidasMora = 0;

                foreach ($rows as $r) {
                    $saldo = (float) $r['saldo_dop'];
                    $abierta = in_array($r['estado'], ['PENDIENTE', 'PAGADA_PARCIAL'], true) && $saldo > 0;
                    if ($abierta) {
                        $deudaPendiente += $saldo;
                        if ($r['fecha_vencimiento'] < $hoy) {
                            $vencidasMora++;
                        }
                    }

                    $filas[] = [
                        $r['doc_factura'],
                        $r['ncf_prov'],
                        $r['proveedor'],
                        roFormatoFecha($r['fecha_emision']),
                        roFormatoFecha($r['fecha_vencimiento']),
                        roFormatoMoneda((float) $r['original_dop']),
                        roFormatoMoneda($saldo),
                        $r['estado'],
                    ];
                }

                $columnas = ['CxP / Factura', 'NCF Suplidor', 'Proveedor', 'Emisión', 'Vencimiento', 'Original (DOP)', 'Saldo (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Deuda Pendiente', 'valor' => roFormatoMoneda($deudaPendiente), 'color' => 'gold'],
                    ['label' => 'Vencidas en Mora', 'valor' => number_format($vencidasMora) . ' facturas', 'color' => 'red'],
                    ['label' => 'Desembolsado en el Período', 'valor' => roFormatoMoneda($desembolsadoPeriodo), 'color' => 'green'],
                    ['label' => 'Retenciones Aplicadas', 'valor' => roFormatoMoneda($retencionesPeriodo), 'color' => 'blue'],
                ];
                break;

            // ================================================================
            // 10. BITÁCORA DE MOVIMIENTOS BANCARIOS
            // ================================================================
            case 'movimientos_bancarios':
                $sql = "
                    SELECT mb.fecha_movimiento,
                           cb.nombre_banco || ' (' || cb.numero_cuenta || ')' AS cuenta,
                           mb.tipo_movimiento,
                           mb.referencia,
                           mb.concepto,
                           mb.monto,
                           COALESCE(m.simbolo, 'RD$') AS simbolo,
                           COALESCE(m.tasa_cambio_referencia, 1) AS tasa_ref,
                           COALESCE(pu.nombre_razon_social, u.username, 'N/A') AS usuario
                    FROM tesoreria.movimientos_bancarios mb
                    JOIN tesoreria.cuentas_bancarias cb ON cb.id = mb.cuenta_bancaria_id
                    LEFT JOIN tesoreria.monedas m ON m.id = cb.moneda_id
                    LEFT JOIN seguridad.usuarios u ON u.usuario_id = mb.usuario_id
                    LEFT JOIN identidad.personas pu ON pu.persona_id = u.persona_id
                    WHERE 1=1
                ";
                $bind = [];
                roAplicarFiltroFecha($sql, $bind, 'mb.fecha_movimiento', $fi, $ff);

                if ($cuentaBancariaId !== '' && ctype_digit($cuentaBancariaId)) {
                    $sql .= " AND mb.cuenta_bancaria_id = :cuenta_id";
                    $bind[':cuenta_id'] = (int) $cuentaBancariaId;
                }

                $sql .= " ORDER BY mb.fecha_movimiento DESC, mb.id DESC";
                $st = $pdo->prepare($sql);
                $st->execute($bind);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $entradas = 0.0;
                $salidas = 0.0;

                foreach ($rows as $r) {
                    $montoDop = (float) $r['monto'] * (float) $r['tasa_ref'];
                    $esEntrada = str_ends_with($r['tipo_movimiento'], '_ENTRADA');
                    if ($esEntrada) {
                        $entradas += $montoDop;
                    } else {
                        $salidas += $montoDop;
                    }

                    $filas[] = [
                        roFormatoFecha($r['fecha_movimiento']),
                        $r['cuenta'],
                        $r['tipo_movimiento'],
                        $r['referencia'],
                        $r['concepto'],
                        roFormatoMoneda((float) $r['monto'], $r['simbolo']),
                        $r['usuario'],
                    ];
                }

                $flujoNeto = $entradas - $salidas;
                $columnas = ['Fecha', 'Cuenta Bancaria', 'Tipo Movimiento', 'Referencia', 'Concepto', 'Monto', 'Usuario'];
                $kpis = [
                    ['label' => 'Total Entradas', 'valor' => roFormatoMoneda($entradas), 'color' => 'green'],
                    ['label' => 'Total Salidas', 'valor' => roFormatoMoneda($salidas), 'color' => 'red'],
                    ['label' => 'Flujo Neto Bancario', 'valor' => roFormatoMoneda($flujoNeto), 'color' => $flujoNeto >= 0 ? 'gold' : 'red'],
                ];
                break;

            // ================================================================
            // 11. RENDIMIENTO DE PROMOCIONES Y CUPONES
            // ================================================================
            case 'promociones_cupones':
                // Campañas aplicadas en líneas de factura dentro del período (o todo el historial)
                $joinFechaFact = '';
                $whereCamp = '';
                $bindCamp = [];
                if ($fi !== null && $ff !== null) {
                    $joinFechaFact = " AND f.fecha_emision::date BETWEEN :fi AND :ff";
                    $whereCamp = " WHERE (pc.fecha_inicio <= :ff2 AND pc.fecha_fin >= :fi2) OR f.id IS NOT NULL";
                    $bindCamp = [':fi' => $fi, ':ff' => $ff, ':fi2' => $fi, ':ff2' => $ff];
                } elseif ($fi !== null) {
                    $joinFechaFact = " AND f.fecha_emision::date >= :fi";
                    $whereCamp = " WHERE pc.fecha_fin >= :fi2 OR f.id IS NOT NULL";
                    $bindCamp = [':fi' => $fi, ':fi2' => $fi];
                } elseif ($ff !== null) {
                    $joinFechaFact = " AND f.fecha_emision::date <= :ff";
                    $whereCamp = " WHERE pc.fecha_inicio <= :ff2 OR f.id IS NOT NULL";
                    $bindCamp = [':ff' => $ff, ':ff2' => $ff];
                }

                $sqlCamp = "
                    SELECT pc.nombre_promocion,
                           pc.tipo_promocion,
                           pc.fecha_inicio,
                           pc.fecha_fin,
                           pc.estado,
                           COUNT(f.id) AS veces_aplicada,
                           COALESCE(SUM(CASE WHEN f.id IS NOT NULL THEN fd.monto_descuento * COALESCE(f.tasa_cambio, 1) ELSE 0 END), 0) AS total_desc_dop
                    FROM promociones.promociones_campanas pc
                    LEFT JOIN ventas.factura_detalle fd ON fd.promocion_aplicada = pc.id
                    LEFT JOIN ventas.facturas f
                           ON f.id = fd.factura_id
                          AND f.estado <> 'ANULADA'
                          {$joinFechaFact}
                    {$whereCamp}
                    GROUP BY pc.id, pc.nombre_promocion, pc.tipo_promocion, pc.fecha_inicio, pc.fecha_fin, pc.estado
                    ORDER BY total_desc_dop DESC, pc.fecha_inicio DESC
                ";
                $stCamp = $pdo->prepare($sqlCamp);
                $stCamp->execute($bindCamp);
                $rowsCamp = $stCamp->fetchAll(PDO::FETCH_ASSOC);

                // Cupones emitidos / canjeados en el período
                $sqlCup = "
                    SELECT COUNT(*) AS emitidos,
                           SUM(CASE WHEN cd.estado = 'USADO' THEN 1 ELSE 0 END) AS canjeados,
                           COALESCE(SUM(CASE WHEN cd.estado = 'USADO' THEN cd.monto_credito ELSE 0 END), 0) AS desc_cupones
                    FROM promociones.cupones_descuento cd
                    JOIN ventas.facturas fo ON fo.id = cd.factura_origen_id
                    WHERE 1=1
                ";
                $bindCup = [];
                roAplicarFiltroFecha($sqlCup, $bindCup, 'fo.fecha_emision::date', $fi, $ff);
                $stCup = $pdo->prepare($sqlCup);
                $stCup->execute($bindCup);
                $cupResumen = $stCup->fetch(PDO::FETCH_ASSOC) ?: ['emitidos' => 0, 'canjeados' => 0, 'desc_cupones' => 0];

                $totalAplicaciones = 0;
                $totalDescontado = (float) ($cupResumen['desc_cupones'] ?? 0);

                foreach ($rowsCamp as $r) {
                    $veces = (int) $r['veces_aplicada'];
                    $desc = (float) $r['total_desc_dop'];
                    $totalAplicaciones += $veces;
                    $totalDescontado += $desc;

                    $filas[] = [
                        $r['nombre_promocion'],
                        $r['tipo_promocion'],
                        roFormatoFecha($r['fecha_inicio']) . ' - ' . roFormatoFecha($r['fecha_fin']),
                        number_format($veces) . ' líneas',
                        roFormatoMoneda($desc),
                        $r['estado'],
                    ];
                }

                $cupEmitidos = (int) ($cupResumen['emitidos'] ?? 0);
                $cupCanjeados = (int) ($cupResumen['canjeados'] ?? 0);
                if ($cupEmitidos > 0 || $cupCanjeados > 0) {
                    $filas[] = [
                        'Cupones de Descuento (Cashback)',
                        'CUPON_TICKET',
                        $periodoLabel,
                        "{$cupCanjeados} canjeados / {$cupEmitidos} emitidos",
                        roFormatoMoneda((float) ($cupResumen['desc_cupones'] ?? 0)),
                        'RESUMEN',
                    ];
                }

                $columnas = ['Campaña / Cupón', 'Tipo', 'Vigencia', 'Aplicaciones / Canjes', 'Total Descontado (DOP)', 'Estado'];
                $kpis = [
                    ['label' => 'Promociones Aplicadas', 'valor' => number_format($totalAplicaciones) . ' usos', 'color' => 'blue'],
                    ['label' => 'Total Descontado', 'valor' => roFormatoMoneda($totalDescontado), 'color' => 'gold'],
                    ['label' => 'Cupones Canjeados vs. Emitidos', 'valor' => "{$cupCanjeados} / {$cupEmitidos}", 'color' => 'green'],
                ];
                break;
        }

        return [
            'http_code' => 200,
            'payload' => [
                'ok'       => true,
                'reporte'  => $reporte,
                'titulo'   => $tituloReporte,
                'periodo'  => $periodoLabel,
                'kpis'     => $kpis,
                'columnas' => $columnas,
                'filas'    => $filas,
            ],
        ];
    }
}

// Ejecución directa como endpoint JSON (salvo cuando es incluido por exportar_pdf.php)
if (!defined('MODO_LIBRERIA_REPORTES_OP')) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $params = array_merge($_GET, $_POST);
        $reporte = (string) ($params['reporte'] ?? '');
        $res = ejecutarReporteOperativo($pdo, $reporte, $params);
        http_response_code($res['http_code']);
        echo json_encode($res['payload'], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'mensaje' => 'Error interno al generar el reporte: ' . $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
