<?php
// Un mismo pago no se cuenta dos veces (cobro de factura + pago anticipado) y 50 % + 50 % de un monto impar sí se aplica.
if (getenv('APP_DB') !== 'dev') exit(1);
require __DIR__ . '/../../includes/db.php';
require __DIR__ . '/../../includes/anticipos.php';
if (!str_ends_with($pdo->query('SELECT DATABASE()')->fetchColumn(), '_dev')) exit(1);
$f = $pdo->query("SELECT f.id, f.cliente_id, f.contrato_id, f.fecha_emision FROM facturas f JOIN contratos c ON c.id=f.contrato_id AND c.estado<>'borrador'
                  WHERE f.estado='emitida' AND f.pagada=0 AND f.total>100 AND NOT EXISTS (SELECT 1 FROM cobros_factura x WHERE x.factura_id=f.id AND x.anulado=0)
                    AND NOT EXISTS (SELECT 1 FROM contratos_anticipos a WHERE a.contrato_id=f.contrato_id AND a.anulado=0) ORDER BY f.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$f) { echo "SIN DATOS: no hay factura de contrato sin cobros en dev\n"; exit(1); }
$cid = (int)$f['cliente_id']; $fecha = date('Y-m-d'); $falla = function ($fn) { try { $fn(); return null; } catch (Exception $e) { return $e->getMessage(); } };
$pdo->beginTransaction();
try {
    $S = cxcFactura($pdo, $cid, (int)$f['id'])['saldo'];
    $m = round($S / 2, 2);
    $d = ['contrato_id' => $f['contrato_id'], 'monto' => $m, 'fecha' => $fecha, 'metodo' => 'transferencia'];
    // A) anticipo primero, cobro directo del mismo pago después
    anticipoRegistrar($pdo, $cid, 4, $d);
    $e = $falla(fn() => cxcRegistrarCobro($pdo, $cid, 4, ['factura_id' => $f['id'], 'monto' => $m, 'fecha' => $fecha]));
    if (!$e || !str_contains($e, 'anticipados sin aplicar')) throw new Exception("A: debía rechazar el cobro duplicado ($e)");
    // B) cobro primero, anticipo del mismo pago después
    $pdo->exec("DELETE FROM contratos_anticipos WHERE contrato_id=" . (int)$f['contrato_id'] . " AND monto=$m");
    cxcRegistrarCobro($pdo, $cid, 4, ['factura_id' => $f['id'], 'monto' => $m, 'fecha' => $fecha]);
    $e = $falla(fn() => anticipoRegistrar($pdo, $cid, 4, $d));
    if (!$e || !str_contains($e, 'no lo registres otra vez')) throw new Exception("B: debía rechazar el anticipo duplicado ($e)");
    // C) dos anticipos que suman un centavo de más se aplican y la factura queda pagada
    $pdo->exec("UPDATE cobros_factura SET anulado=1 WHERE factura_id=" . (int)$f['id']);
    $a1 = round($S / 2, 2); $a2 = round($S - $a1 + 0.01, 2);
    anticipoRegistrar($pdo, $cid, 4, ['contrato_id' => $f['contrato_id'], 'monto' => $a1, 'fecha' => date('Y-m-d', strtotime('-1 day')), 'metodo' => 'transferencia']);
    anticipoRegistrar($pdo, $cid, 4, ['contrato_id' => $f['contrato_id'], 'monto' => $a2, 'fecha' => $fecha, 'metodo' => 'transferencia']);
    [, , $saldo] = anticipoAplicar($pdo, $cid, 4, (int)$f['contrato_id'], (int)$f['id']);
    if (abs($saldo) > 0.004) throw new Exception("C: saldo $saldo, debía quedar en 0");
    echo "OK: no cuenta dos veces el mismo pago (cobro↔anticipo) y aplica 50 % + 50 % con diferencia de un centavo.\n";
} finally { $pdo->rollBack(); }
