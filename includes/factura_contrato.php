<?php
/** Contratos facturables de la empresa; incluye históricos y receptores de turnos rotativos. */
function facturaContratosDisponibles(PDO $pdo, int $cid): array
{
    $conProg = function_exists('programasDisponible') ? programasDisponible($pdo) : (bool)$pdo->query("SHOW COLUMNS FROM contratos LIKE 'programa_id'")->fetchColumn();
    $st = $pdo->prepare("SELECT c.id, c.nombre_contrato, " . ($conProg ? "c.programa_id," : "NULL AS programa_id,") . " c.receptor_id, c.tipo_contrato, c.estado, c.monto, c.frecuencia_meses, c.producto_id, c.fecha_inicio, " . ($conProg ? "(SELECT pg.nombre FROM programas pg WHERE pg.id = c.programa_id)" : "NULL") . " AS programa_nombre,
        (SELECT MAX(COALESCE(f.periodo_anio, YEAR(f.fecha_emision)) * 12 + COALESCE(f.periodo_mes, MONTH(f.fecha_emision)) - 1)
           FROM facturas f WHERE f.contrato_id = c.id AND f.cliente_id = c.cliente_id AND f.estado = 'emitida') AS ultimo_cubierto,
        r.receptor_id AS receptor_rotativo, r.monto AS monto_rotativo
        FROM contratos c LEFT JOIN contratos_clientes_rotativos r ON r.contrato_id=c.id AND r.activo=1
        WHERE c.cliente_id=? AND c.tipo_contrato<>'sin_factura' ORDER BY c.nombre_contrato, c.id");
    $st->execute([$cid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['id'];
        if (!isset($out[$id])) $out[$id] = ['id'=>$id,'nombre'=>$r['nombre_contrato'] ?: 'Contrato #'.$id,'estado'=>$r['estado'],'receptores'=>[(int)$r['receptor_id']], 'etiquetas'=>[], 'montos'=>[], 'programa_id'=>(int)$r['programa_id'] ?: null, 'producto_id'=>(int)$r['producto_id'] ?: null,
            // Para sugerir el período de la factura nueva: mensual/periódico llevan período; proyecto y rotativo no
            'tipo'=>$r['tipo_contrato'], 'freq'=>max(1, (int)$r['frecuencia_meses']), 'inicio'=>$r['fecha_inicio'], 'ultimo_cubierto'=>$r['ultimo_cubierto'] !== null ? (int)$r['ultimo_cubierto'] : null];
        $periodo = match ($r['tipo_contrato']) {
            'proyecto' => 'total del proyecto',
            'periodico' => 'cada ' . max(1, (int)$r['frecuencia_meses']) . ' mes(es)',
            'rotativo' => 'por turno',
            default => 'mensual',
        };
        $etiqueta = fn($monto) => '#' . $id . ' · ' . $out[$id]['nombre'] . ' — L ' . number_format((float)$monto, 2) . ' (' . $periodo . ')' . ($r['programa_nombre'] ? ' · ' . $r['programa_nombre'] : '') . ($r['estado'] !== 'activo' ? ' · ' . $r['estado'] : '');
        if (!isset($out[$id]['etiquetas'][(int)$r['receptor_id']])) {
            $out[$id]['etiquetas'][(int)$r['receptor_id']] = $etiqueta($r['monto']);
            $out[$id]['montos'][(int)$r['receptor_id']] = (float)$r['monto'];
        }
        if ($r['tipo_contrato']==='rotativo' && $r['receptor_rotativo']) {
            $out[$id]['receptores'][]=(int)$r['receptor_rotativo'];
            $out[$id]['etiquetas'][(int)$r['receptor_rotativo']]=$etiqueta($r['monto_rotativo']);
            $out[$id]['montos'][(int)$r['receptor_rotativo']]=(float)$r['monto_rotativo'];
        }
    }
    return array_values($out);
}

/** Plan de pagos de cada contrato (los que tienen), para el resumen en Factura nueva y Editar factura. */
function facturaPlanes(PDO $pdo, int $cid, array $contratos): array
{
    require_once __DIR__ . '/contrato_plan.php';
    $planes = [];
    foreach ($contratos as $c) {
        $ls = planLineas($pdo, $cid, (int)$c['id']);
        if (!$ls) continue;
        $res = planResumen($ls);
        // «Con factura»: la línea ya tiene su factura (directa o por el anticipo aplicado). Un anticipo sin factura no cuenta
        $conFactura = array_filter($ls, fn($l) => $l['vinculado'] && ($l['factura_id'] || $l['anticipo_factura_id']));
        $planes[$c['id']] = ['total' => $res['total'], 'pagado' => $res['cobrado'], 'facturado' => $res['facturado'], 'hayFactura' => (bool)$conFactura,
            'lineas' => array_map(fn($l) => ['id' => (int)$l['id'], 'concepto' => $l['concepto'], 'fecha' => $l['fecha'], 'monto' => (float)$l['monto'], 'total' => (float)$l['total'],
                'estado' => $l['estado'], 'cobro' => $l['cobro'], 'vinculado' => $l['vinculado'], 'factura_id' => (int)($l['factura_id'] ?: $l['anticipo_factura_id']), 'directa' => (int)$l['factura_id']], $ls)];
    }
    return $planes;
}

/** Se ejecuta dentro de la transacción de edición, antes de modificar la factura. */
function facturaValidarCambioContrato(PDO $pdo, array $factura, ?int $contratoId, int $receptorId): void
{
    $cid = (int)$factura['cliente_id'];
    $cambio = (int)$factura['contrato_id'] !== (int)$contratoId;
    if ($contratoId) {
        $st=$pdo->prepare("SELECT c.id FROM contratos c WHERE c.id=? AND c.cliente_id=? AND c.tipo_contrato<>'sin_factura'
            AND (c.receptor_id=? OR (c.tipo_contrato='rotativo' AND EXISTS (SELECT 1 FROM contratos_clientes_rotativos r WHERE r.contrato_id=c.id AND r.receptor_id=? AND r.activo=1)))");
        $st->execute([$contratoId,$cid,$receptorId,$receptorId]);
        if (!$st->fetchColumn()) throw new Exception('El contrato no corresponde al cliente de esta factura o no permite facturación. Selecciona un contrato válido o «Sin contrato».');
    }
    if (!$cambio) return;
    foreach (['contratos_plan','contratos_anticipos'] as $tabla) {
        if (!$pdo->query('SHOW TABLES LIKE '.$pdo->quote($tabla))->fetchColumn()) continue;
        $st=$pdo->prepare("SELECT COUNT(*) FROM $tabla WHERE cliente_id=? AND factura_id=?" . ($tabla==='contratos_anticipos' ? ' AND anulado=0' : ''));
        $st->execute([$cid,$factura['id']]);
        if ($st->fetchColumn()) throw new Exception('Esta factura tiene pagos del plan o anticipos vinculados. Desvincúlalos desde el contrato antes de cambiar su asociación.');
    }
}
