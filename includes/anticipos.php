<?php
/**
 * anticipos.php — Pagos anticipados de un contrato (dinero recibido antes de emitir la factura).
 *
 * Caso típico: proyecto por etapas que se factura al final por el total. Cada pago se registra
 * como anticipo del contrato; al emitir la factura, anticipoAplicar() los convierte en abonos
 * (cobros_factura) de esa factura, con su fecha original, sin duplicar el movimiento bancario.
 * Tabla: sql/migraciones/2026-10-03_contratos_anticipos.sql
 */
require_once __DIR__ . '/cuentas.php';

function anticiposDisponible(PDO $pdo): bool
{
    static $ok = null;
    if ($ok === null) {
        try {
            $ok = (bool)$pdo->query("SHOW TABLES LIKE 'contratos_anticipos'")->fetchColumn() && cxcDisponible($pdo);
        } catch (Throwable $e) {
            $ok = false;
        }
    }
    return $ok;
}

/** Anticipos del contrato (vigentes y anulados), con la factura a la que se aplicaron. */
function anticiposContrato(PDO $pdo, int $cid, int $contratoId): array
{
    $st = $pdo->prepare("
        SELECT a.*, f.correlativo, b.banco, b.numero AS cuenta_numero
        FROM contratos_anticipos a
        LEFT JOIN facturas f ON f.id = a.factura_id
        LEFT JOIN cuentas_bancarias b ON b.id = a.cuenta_id
        WHERE a.cliente_id = ? AND a.contrato_id = ?
        ORDER BY a.fecha, a.id");
    $st->execute([$cid, $contratoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function anticipoContratoValido(PDO $pdo, int $cid, int $contratoId): array
{
    $st = $pdo->prepare("SELECT * FROM contratos WHERE id = ? AND cliente_id = ?");
    $st->execute([$contratoId, $cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new Exception("Contrato no encontrado.");
    if ($c['estado'] === 'borrador') throw new Exception("Este contrato está en borrador: actívalo en Editar contrato para facturar o cobrar.");
    return $c;
}

/** Pagos anticipados del contrato que todavía no se aplicaron a ninguna factura. */
function anticipoPendientesContrato(PDO $pdo, int $cid, int $contratoId): array
{
    $st = $pdo->prepare("SELECT * FROM contratos_anticipos WHERE cliente_id = ? AND contrato_id = ? AND anulado = 0 AND factura_id IS NULL ORDER BY fecha, id");
    $st->execute([$cid, $contratoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** Registra un pago anticipado. Si se indica cuenta, entra como depósito en Bancos. */
function anticipoRegistrar(PDO $pdo, int $cid, int $usuario, array $d): int
{
    $c = anticipoContratoValido($pdo, $cid, (int)($d['contrato_id'] ?? 0));
    $monto = bancoMonto($d['monto'] ?? 0);
    $fecha = bancoFecha((string)($d['fecha'] ?? ''));
    $metodo = $d['metodo'] ?? 'transferencia';
    if (!in_array($metodo, CXC_METODOS, true)) throw new Exception("Método de pago inválido.");
    $ref = mb_substr(trim((string)($d['referencia'] ?? '')), 0, 100) ?: null;
    $concepto = mb_substr(trim((string)($d['concepto'] ?? '')), 0, 255) ?: null;
    // Si la factura del contrato ya tiene un cobro con la misma fecha y monto, es el mismo pago: no se registra dos veces.
    $dup = $pdo->prepare("SELECT cf.id, f.correlativo FROM cobros_factura cf JOIN facturas f ON f.id = cf.factura_id
                          WHERE cf.cliente_id = ? AND f.contrato_id = ? AND cf.anulado = 0 AND cf.fecha = ? AND ABS(cf.monto - ?) < 0.005
                            AND NOT EXISTS (SELECT 1 FROM contratos_anticipos a WHERE a.cobro_id = cf.id) LIMIT 1");
    $dup->execute([$cid, $c['id'], $fecha, $monto]);
    if ($row = $dup->fetch(PDO::FETCH_ASSOC)) {
        throw new Exception("La factura {$row['correlativo']} de este contrato ya tiene un cobro de L " . number_format($monto, 2) . " con esa fecha. Es el mismo pago: no lo registres otra vez como pago anticipado.");
    }

    $movId = null;
    $cuentaId = (int)($d['cuenta_id'] ?? 0) ?: null;
    if ($cuentaId) {
        // Entra a Bancos como depósito (salvo que sea anterior al saldo inicial de la cuenta)
        $movId = bancoDepositoCobro($pdo, $cid, $cuentaId, $fecha, $monto, 'Anticipo contrato #' . $c['id'] . ($concepto ? " · $concepto" : ''), $ref, $usuario);
    }
    $pdo->prepare("INSERT INTO contratos_anticipos (cliente_id, contrato_id, fecha, monto, metodo, referencia, concepto, cuenta_id, movimiento_id, usuario_id)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$cid, $c['id'], $fecha, $monto, $metodo, $ref, $concepto, $cuentaId, $movId, $usuario]);
    $id = (int)$pdo->lastInsertId();
    // Comprobante opcional (captura de la transferencia…): queda en el pago y en su depósito del banco
    if (!empty($d['adjunto'])) {
        [$arch, $nom] = $d['adjunto'];
        $pdo->prepare("UPDATE contratos_anticipos SET archivo_adjunto = ?, archivo_nombre = ? WHERE id = ?")->execute([$arch, $nom, $id]);
        if ($movId) {
            try { $pdo->prepare("UPDATE movimientos_bancarios SET archivo_adjunto = ?, archivo_nombre = ? WHERE id = ? AND archivo_adjunto IS NULL")->execute([$arch, $nom, $movId]); }
            catch (PDOException $e) { /* sin comprobante en movimientos */ }
        }
    }
    return $id;
}

/** Anula un anticipo que aún no se aplicó a una factura (y su depósito bancario, si lo tiene). */
function anticipoAnular(PDO $pdo, int $cid, int $id, string $motivo): void
{
    $motivo = trim($motivo);
    if ($motivo === '') throw new Exception("Indica el motivo de la anulación.");
    $st = $pdo->prepare("SELECT * FROM contratos_anticipos WHERE id = ? AND cliente_id = ? FOR UPDATE");
    $st->execute([$id, $cid]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a) throw new Exception("Anticipo no encontrado.");
    if ((int)$a['anulado']) throw new Exception("El anticipo ya está anulado.");
    if ($a['factura_id']) throw new Exception("El anticipo ya se aplicó a una factura: anula primero ese abono en la factura.");
    if ($a['movimiento_id']) bancoAnularMovimiento($pdo, $cid, (int)$a['movimiento_id']);
    $pdo->prepare("UPDATE contratos_anticipos SET anulado = 1, motivo_anulacion = ? WHERE id = ?")->execute([mb_substr($motivo, 0, 255), $id]);
}

/**
 * Aplica los anticipos pendientes del contrato a una factura emitida del mismo contrato:
 * cada anticipo se vuelve un abono con su fecha y referencia (sin otro movimiento bancario).
 * Devuelve [aplicados, monto aplicado, saldo de la factura].
 */
function anticipoAplicar(PDO $pdo, int $cid, int $usuario, int $contratoId, int $facturaId): array
{
    $f = cxcFactura($pdo, $cid, $facturaId, true);
    if ((int)$f['contrato_id'] !== $contratoId) throw new Exception("La factura no pertenece a este contrato.");
    if ($f['estado'] !== 'emitida') throw new Exception("Solo se aplican anticipos a facturas emitidas.");
    $st = $pdo->prepare("SELECT * FROM contratos_anticipos WHERE cliente_id = ? AND contrato_id = ? AND anulado = 0 AND factura_id IS NULL ORDER BY fecha, id FOR UPDATE");
    $st->execute([$cid, $contratoId]);
    $pend = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$pend) throw new Exception("No hay anticipos pendientes de aplicar.");
    $total = array_sum(array_column($pend, 'monto'));
    $ajuste = 0.0;   // diferencia de hasta un centavo por redondeo (p. ej. 50 % + 50 % de un monto impar): se descuenta del último abono
    if ($total > $f['saldo'] + 0.004 && $total - $f['saldo'] <= 0.0105) { $ajuste = round($total - $f['saldo'], 2); $total = round($total - $ajuste, 2); }
    if ($total > $f['saldo'] + 0.004) {
        throw new Exception("Los anticipos (L " . number_format($total, 2) . ") superan el saldo de la factura (L " . number_format($f['saldo'], 2) . ").");
    }
    $ins = $pdo->prepare("INSERT INTO cobros_factura (cliente_id, factura_id, fecha, monto, metodo, referencia, cuenta_id, movimiento_id, notas, usuario_id)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $upd = $pdo->prepare("UPDATE contratos_anticipos SET factura_id = ?, cobro_id = ? WHERE id = ?");
    foreach ($pend as $i => $a) {
        // El dinero ya entró al banco al registrar el anticipo: el abono solo lo referencia
        $esUltimo = $i === count($pend) - 1;
        $montoAbono = ($esUltimo && $ajuste > 0) ? round((float)$a['monto'] - $ajuste, 2) : $a['monto'];
        $nota = 'Anticipo aplicado' . ($a['concepto'] ? ': ' . $a['concepto'] : '') . (($esUltimo && $ajuste > 0) ? ' (ajuste de L ' . number_format($ajuste, 2) . ' por redondeo)' : '');
        $ins->execute([$cid, $f['id'], $a['fecha'], $montoAbono, $a['metodo'], $a['referencia'], $a['cuenta_id'], $a['movimiento_id'],
            mb_substr($nota, 0, 255), $usuario]);
        $upd->execute([$f['id'], (int)$pdo->lastInsertId(), $a['id']]);
    }
    cxcActualizarPagada($pdo, (int)$f['id']);
    $f = cxcFactura($pdo, $cid, $facturaId);
    return [count($pend), round($total, 2), $f['saldo']];
}
