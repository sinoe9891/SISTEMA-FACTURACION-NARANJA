<?php
// Préstamos otorgados: salida del banco, interés mensual (editable), pagos de capital e interés, Balance.
if (getenv('APP_DB') !== 'dev') exit(1);
require __DIR__ . '/../../includes/db.php';
require __DIR__ . '/../../includes/prestamos_otorgados.php';
require __DIR__ . '/../../includes/estados_financieros.php';
if (!str_ends_with($pdo->query('SELECT DATABASE()')->fetchColumn(), '_dev')) exit(1);
$cid = 2; $uid = 4;
$ok = function (bool $c, string $m) { if (!$c) throw new Exception($m); };
$pdo->beginTransaction();
try {
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa, ley_poblacional) VALUES (2, 'QA Banco', 'ahorro', '000', 'QA', 'HNL', 500000, '2026-01-01', 1, 1)");
    $cta = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO cuentas_bancarias (cliente_id, banco, tipo, numero, titular, moneda, saldo_inicial, fecha_saldo_inicial, activa, ley_poblacional) VALUES (2, 'QA Banco 2', 'ahorro', '111', 'QA', 'HNL', 0, '2026-01-01', 1, 1)");
    $cta2 = (int)$pdo->lastInsertId();
    bancoTransferir($pdo, $cid, $uid, ['origen_id' => $cta, 'destino_id' => $cta2, 'monto' => 150000, 'fecha' => '2026-12-14']);
    $ok(abs(bancoSaldo($pdo, $cta) - 350000) < 0.01 && abs(bancoSaldo($pdo, $cta2) - 150000) < 0.01, 'el traslado entre cuentas propias no paga Ley Poblacional');
    bancoTransferir($pdo, $cid, $uid, ['origen_id' => $cta2, 'destino_id' => $cta, 'monto' => 150000, 'fecha' => '2026-12-14']);
    $s0 = bancoSaldo($pdo, $cta);
    $id = poRegistrar($pdo, $cid, $uid, ['deudor' => 'QA Financiera', 'descripcion' => 'Inversión', 'monto' => '300,000', 'fecha' => '2026-12-14', 'tasa_mensual' => 3, 'cuenta_id' => $cta, 'referencia' => 'ABC']);
    $s1 = bancoSaldo($pdo, $cta);
    $ok(abs(($s0 - $s1) - 300600) < 0.01, "la salida debe ser 300,000 + 600 de Ley Poblacional (fue " . ($s0 - $s1) . ")");
    $mov = $pdo->query("SELECT tipo, sentido FROM movimientos_bancarios WHERE id=(SELECT movimiento_id FROM prestamos_otorgados WHERE id=$id)")->fetch(PDO::FETCH_ASSOC);
    $ok($mov && $mov['tipo'] === 'prestamo_otorgado' && $mov['sentido'] === 'salida', 'movimiento de salida');
    $p = $pdo->query("SELECT * FROM prestamos_otorgados WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
    $r = poResumen($pdo, $cid, $p, '2027-01-14');
    $ok(abs($r['interes_devengado'] - 9000) < 0.01, "un mes al 3 % = 9,000 (fue {$r['interes_devengado']})");
    poEditar($pdo, $cid, $id, ['tasa_mensual' => 2, 'fecha_vence' => '', 'deudor' => 'QA Financiera']);
    $p = $pdo->query("SELECT * FROM prestamos_otorgados WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
    $ok(abs(poResumen($pdo, $cid, $p, '2027-01-14')['interes_devengado'] - 6000) < 0.01, 'al editar la tasa se recalcula');
    // Balance: capital pendiente
    $bal = efBalance($pdo, $cid, '2026-12-31', 27.0);
    $linea = array_filter($bal['activo']['Cuentas por cobrar'], fn($x) => str_contains($x['nombre'], 'QA Financiera'));
    $ok($linea && abs(array_values($linea)[0]['monto'] - 300000) < 0.01, 'el Balance muestra el capital por cobrar');
    // Pago de interés + capital
    $s2 = bancoSaldo($pdo, $cta);
    poCobrar($pdo, $cid, $uid, $id, ['fecha' => '2027-01-14', 'capital' => 100000, 'interes' => 6000, 'cuenta_id' => $cta]);
    $ok(abs(bancoSaldo($pdo, $cta) - $s2 - 106000) < 0.01, 'el pago entra al banco como un solo depósito');
    $p = $pdo->query("SELECT * FROM prestamos_otorgados WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
    $r = poResumen($pdo, $cid, $p, '2027-01-14');
    $ok($r['capital_pendiente'] == 200000 && abs($r['interes_por_cobrar']) < 0.01, 'capital pendiente 200,000 e interés al día');
    $e = null; try { poCobrar($pdo, $cid, $uid, $id, ['fecha' => '2027-01-15', 'capital' => 250000, 'interes' => 0]); } catch (Exception $x) { $e = $x->getMessage(); }
    $ok($e && str_contains($e, 'supera'), 'no deja devolver más capital del que falta');
    $e = null; try { poAnular($pdo, $cid, $id); } catch (Exception $x) { $e = $x->getMessage(); }
    $ok($e && str_contains($e, 'devoluciones'), 'no anula con pagos');
    $cobro = (int)$pdo->query("SELECT id FROM prestamos_otorgados_cobros WHERE prestamo_id=$id AND tipo='interes'")->fetchColumn();
    poAnularCobro($pdo, $cid, $cobro);
    $ok(abs(bancoSaldo($pdo, $cta) - $s2) < 0.01 && !poCobros($pdo, $cid, $id), 'al anular un pago se anulan capital, interés y depósito juntos');
    poAnular($pdo, $cid, $id);
    $ok(abs(bancoSaldo($pdo, $cta) - $s0) < 0.01, 'al anular el préstamo vuelve el dinero y la Ley Poblacional');
    echo "OK: salida con Ley Poblacional, interés 3 % mensual, recalcula al editar, Balance, pagos y anulaciones.\n";
} finally { $pdo->rollBack(); }
