<?php
/**
 * prestamos_otorgados.php — Préstamos e inversiones que la empresa otorga (sale del banco, vuelve con interés).
 * Interés simple sobre el capital pendiente: la tasa mensual se reparte entre los días de cada mes (un mes completo = la tasa exacta). Al editar la tasa se recalcula todo (no se guarda el interés,
 * se calcula al corte). Cada devolución puede traer capital e interés; entra al banco como un solo depósito.
 * El capital pendiente es una cuenta por cobrar del Balance. Requiere sql/migraciones/2026-12-14_prestamos_otorgados.sql.
 */
require_once __DIR__ . '/bancos.php';

function poDisponible(PDO $pdo): bool
{
    static $ok = null;
    if ($ok === null) {
        try { $ok = (bool)$pdo->query("SHOW TABLES LIKE 'prestamos_otorgados'")->fetchColumn(); } catch (Throwable $e) { $ok = false; }
    }
    return $ok;
}

function poLista(PDO $pdo, int $cid): array
{
    if (!poDisponible($pdo)) return [];
    $st = $pdo->prepare("SELECT * FROM prestamos_otorgados WHERE cliente_id = ? AND estado <> 'anulado' ORDER BY fecha DESC, id DESC");
    $st->execute([$cid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function poCobros(PDO $pdo, int $cid, int $prestamoId): array
{
    $st = $pdo->prepare("SELECT * FROM prestamos_otorgados_cobros WHERE cliente_id = ? AND prestamo_id = ? AND anulado = 0 ORDER BY fecha, id");
    $st->execute([$cid, $prestamoId]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Interés devengado por mes hasta el corte: [['mes' => '2026-12', 'capital' => …, 'dias' => …, 'interes' => …], …].
 * El capital baja en la fecha de cada devolución de capital.
 */
function poInteresPorMes(array $p, array $cobros, string $corte): array
{
    $fin = min($corte, $p['fecha_vence'] ?: $corte);
    if ($fin <= $p['fecha']) return [];
    // Puntos de corte: inicio, primer día de cada mes, fecha de cada devolución de capital y fin
    $pts = [$p['fecha'] => true, $fin => true];
    for ($m = new DateTime(substr($p['fecha'], 0, 7) . '-01'); $m->format('Y-m-d') < $fin; $m->modify('+1 month')) $pts[$m->format('Y-m-d')] = true;
    $caps = [];
    foreach ($cobros as $c) if ($c['tipo'] === 'capital') { $caps[] = [$c['fecha'], (float)$c['monto']]; $pts[$c['fecha']] = true; }
    $pts = array_filter(array_keys($pts), fn($f) => $f >= $p['fecha'] && $f <= $fin);
    sort($pts);
    $tasa = (float)$p['tasa_mensual'] / 100;
    $out = [];
    for ($i = 0; $i < count($pts) - 1; $i++) {
        $d = $pts[$i]; $h = $pts[$i + 1];
        $cap = (float)$p['monto'];
        foreach ($caps as [$f, $m]) if ($f <= $d) $cap -= $m;
        $cap = max(0, round($cap, 2));
        $dias = (int)(new DateTime($d))->diff(new DateTime($h))->days;
        $k = substr($d, 0, 7);
        $out[$k] ??= ['mes' => $k, 'capital' => $cap, 'dias' => 0, 'interes' => 0.0];
        $out[$k]['dias'] += $dias;
        $out[$k]['interes'] += $cap * $tasa * $dias / (int)date('t', strtotime($d));   // la tasa mensual se reparte entre los días del mes: un mes completo = la tasa exacta
        $out[$k]['capital'] = $cap;
    }
    foreach ($out as &$o) $o['interes'] = round($o['interes'], 2);
    return array_values($out);
}

/** Resumen al corte: capital pendiente, interés devengado / cobrado / por cobrar. */
function poResumen(PDO $pdo, int $cid, array $p, ?string $corte = null): array
{
    $corte ??= date('Y-m-d');
    $cobros = poCobros($pdo, $cid, (int)$p['id']);
    $capCob = $intCob = 0.0;
    foreach ($cobros as $c) {
        if ($c['fecha'] > $corte) continue;
        if ($c['tipo'] === 'capital') $capCob += (float)$c['monto']; else $intCob += (float)$c['monto'];
    }
    $meses = poInteresPorMes($p, $cobros, $corte);
    $dev = round(array_sum(array_column($meses, 'interes')), 2);
    $capPend = round(max(0, (float)$p['monto'] - $capCob), 2);
    return ['capital_cobrado' => round($capCob, 2), 'capital_pendiente' => $capPend, 'interes_devengado' => $dev,
            'interes_cobrado' => round($intCob, 2), 'interes_por_cobrar' => round($dev - $intCob, 2), 'meses' => $meses, 'cobros' => $cobros];
}

/** Capital pendiente de todos los préstamos otorgados al corte (cuenta por cobrar del Balance). */
function poCapitalPendiente(PDO $pdo, int $cid, string $corte): array
{
    $out = [];
    foreach (poLista($pdo, $cid) as $p) {
        if ($p['fecha'] > $corte) continue;
        $r = poResumen($pdo, $cid, $p, $corte);
        if ($r['capital_pendiente'] > 0) $out[] = ['nombre' => $p['deudor'] . ($p['descripcion'] ? ' · ' . $p['descripcion'] : ''), 'monto' => $r['capital_pendiente']];
    }
    return $out;
}

/** Registra el préstamo; si trae cuenta, el dinero sale del banco (con su Ley Poblacional). */
function poRegistrar(PDO $pdo, int $cid, int $usuario, array $d, ?array $adjunto = null): int
{
    $deudor = mb_substr(trim((string)($d['deudor'] ?? '')), 0, 150);
    if ($deudor === '') throw new Exception("Indica a quién se le prestó o en quién se invirtió.");
    $monto = bancoMonto(str_replace(',', '', (string)($d['monto'] ?? 0)));
    $fecha = bancoFecha((string)($d['fecha'] ?? ''));
    $tasa = round((float)($d['tasa_mensual'] ?? 0), 4);
    if ($tasa < 0 || $tasa > 100) throw new Exception("La tasa mensual debe estar entre 0 y 100 %.");
    $vence = !empty($d['fecha_vence']) ? bancoFecha((string)$d['fecha_vence']) : null;
    if ($vence && $vence < $fecha) throw new Exception("El vencimiento no puede ser anterior al préstamo.");
    $ref = mb_substr(trim((string)($d['referencia'] ?? '')), 0, 100) ?: null;
    $desc = mb_substr(trim((string)($d['descripcion'] ?? '')), 0, 255) ?: null;
    $cuenta = (int)($d['cuenta_id'] ?? 0) ?: null;
    $mov = null;
    if ($cuenta) $mov = bancoSalidaPago($pdo, $cid, $cuenta, $fecha, $monto, 'Préstamo otorgado a ' . $deudor . ($desc ? ' · ' . $desc : ''), $ref, $usuario, null, 'prestamo_otorgado');
    $pdo->prepare("INSERT INTO prestamos_otorgados (cliente_id, deudor, descripcion, monto, fecha, tasa_mensual, fecha_vence, cuenta_id, movimiento_id, referencia, notas, archivo_adjunto, archivo_nombre, usuario_id)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$cid, $deudor, $desc, $monto, $fecha, $tasa, $vence, $cuenta, $mov, $ref, trim((string)($d['notas'] ?? '')) ?: null, $adjunto[0] ?? null, $adjunto[1] ?? null, $usuario]);
    $id = (int)$pdo->lastInsertId();
    if ($adjunto && $mov) $pdo->prepare("UPDATE movimientos_bancarios SET archivo_adjunto = ?, archivo_nombre = ? WHERE id = ? AND archivo_adjunto IS NULL")->execute([$adjunto[0], $adjunto[1], $mov]);
    return $id;
}

function poPrestamo(PDO $pdo, int $cid, int $id): array
{
    $st = $pdo->prepare("SELECT * FROM prestamos_otorgados WHERE id = ? AND cliente_id = ? AND estado <> 'anulado' FOR UPDATE");
    $st->execute([$id, $cid]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) throw new Exception("Préstamo no encontrado.");
    return $p;
}

/** Edita tasa, vencimiento y textos (no el monto: si está mal se anula y se registra de nuevo). La tasa recalcula todo el interés. */
function poEditar(PDO $pdo, int $cid, int $id, array $d): void
{
    $p = poPrestamo($pdo, $cid, $id);
    $tasa = round((float)($d['tasa_mensual'] ?? $p['tasa_mensual']), 4);
    if ($tasa < 0 || $tasa > 100) throw new Exception("La tasa mensual debe estar entre 0 y 100 %.");
    $vence = !empty($d['fecha_vence']) ? bancoFecha((string)$d['fecha_vence']) : null;
    if ($vence && $vence < $p['fecha']) throw new Exception("El vencimiento no puede ser anterior al préstamo.");
    $deudor = mb_substr(trim((string)($d['deudor'] ?? $p['deudor'])), 0, 150) ?: $p['deudor'];
    $pdo->prepare("UPDATE prestamos_otorgados SET tasa_mensual = ?, fecha_vence = ?, deudor = ?, descripcion = ?, notas = ? WHERE id = ?")
        ->execute([$tasa, $vence, $deudor, mb_substr(trim((string)($d['descripcion'] ?? $p['descripcion'])), 0, 255) ?: null, trim((string)($d['notas'] ?? $p['notas'])) ?: null, $id]);
}

/** Devolución: capital, interés o ambos. Entra al banco como un solo depósito. */
function poCobrar(PDO $pdo, int $cid, int $usuario, int $id, array $d, ?array $adjunto = null): void
{
    $p = poPrestamo($pdo, $cid, $id);
    $capital = round((float)str_replace(',', '', (string)($d['capital'] ?? 0)), 2);
    $interes = round((float)str_replace(',', '', (string)($d['interes'] ?? 0)), 2);
    if ($capital < 0 || $interes < 0 || $capital + $interes <= 0) throw new Exception("Indica cuánto es de capital y cuánto de interés.");
    $fecha = bancoFecha((string)($d['fecha'] ?? ''));
    if ($fecha < $p['fecha']) throw new Exception("La fecha no puede ser anterior al préstamo.");
    $falta = round((float)$p['monto'] - poCapitalCobrado($pdo, $cid, $id), 2);
    if ($capital > $falta + 0.004) throw new Exception("El capital (L " . number_format($capital, 2) . ") supera lo que falta devolver (L " . number_format($falta, 2) . ").");
    $ref = mb_substr(trim((string)($d['referencia'] ?? '')), 0, 100) ?: null;
    $cuenta = (int)($d['cuenta_id'] ?? 0) ?: null;
    $mov = null;
    if ($cuenta) {
        $partes = array_filter([$capital > 0 ? 'capital L ' . number_format($capital, 2) : '', $interes > 0 ? 'intereses L ' . number_format($interes, 2) : '']);
        $mov = bancoDepositoCobro($pdo, $cid, $cuenta, $fecha, round($capital + $interes, 2), 'Pago de ' . $p['deudor'] . ': ' . implode(' + ', $partes), $ref, $usuario);
        if ($mov && $adjunto) $pdo->prepare("UPDATE movimientos_bancarios SET archivo_adjunto = ?, archivo_nombre = ? WHERE id = ?")->execute([$adjunto[0], $adjunto[1], $mov]);
    }
    $ins = $pdo->prepare("INSERT INTO prestamos_otorgados_cobros (cliente_id, prestamo_id, fecha, tipo, monto, cuenta_id, movimiento_id, referencia, notas, archivo_adjunto, archivo_nombre, usuario_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)");
    $nota = mb_substr(trim((string)($d['notas'] ?? '')), 0, 255) ?: null;
    foreach (['capital' => $capital, 'interes' => $interes] as $tipo => $m) {
        if ($m > 0) $ins->execute([$cid, $id, $fecha, $tipo, $m, $cuenta, $mov, $ref, $nota, $adjunto[0] ?? null, $adjunto[1] ?? null, $usuario]);
    }
    poActualizarEstado($pdo, $cid, $id);
}

/** Capital devuelto hasta hoy y también lo de fechas futuras (para no dejar devolver de más). */
function poCapitalCobrado(PDO $pdo, int $cid, int $id): float
{
    $st = $pdo->prepare("SELECT COALESCE(SUM(monto),0) FROM prestamos_otorgados_cobros WHERE cliente_id = ? AND prestamo_id = ? AND tipo = 'capital' AND anulado = 0");
    $st->execute([$cid, $id]);
    return round((float)$st->fetchColumn(), 2);
}

function poActualizarEstado(PDO $pdo, int $cid, int $id): void
{
    $st = $pdo->prepare("SELECT * FROM prestamos_otorgados WHERE id = ? AND cliente_id = ?");
    $st->execute([$id, $cid]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p || $p['estado'] === 'anulado') return;
    $pdo->prepare("UPDATE prestamos_otorgados SET estado = ? WHERE id = ?")->execute([(float)$p['monto'] - poCapitalCobrado($pdo, $cid, $id) <= 0.004 ? 'cobrado' : 'activo', $id]);
}

/** Anula una devolución (y su depósito si ya no queda otra fila con el mismo depósito). */
function poAnularCobro(PDO $pdo, int $cid, int $cobroId): void
{
    $st = $pdo->prepare("SELECT * FROM prestamos_otorgados_cobros WHERE id = ? AND cliente_id = ? AND anulado = 0 FOR UPDATE");
    $st->execute([$cobroId, $cid]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new Exception("Cobro no encontrado.");
    if ($c['movimiento_id']) {
        $m = $pdo->prepare("SELECT conciliado FROM movimientos_bancarios WHERE id = ?");
        $m->execute([$c['movimiento_id']]);
        if ((int)$m->fetchColumn()) throw new Exception("El depósito ya está conciliado en el banco: quita la conciliación primero.");
        // las filas de capital e interés de un mismo depósito se anulan juntas
        $pdo->prepare("UPDATE prestamos_otorgados_cobros SET anulado = 1 WHERE movimiento_id = ? AND cliente_id = ?")->execute([$c['movimiento_id'], $cid]);
        bancoAnularMovimiento($pdo, $cid, (int)$c['movimiento_id']);
    } else {
        $pdo->prepare("UPDATE prestamos_otorgados_cobros SET anulado = 1 WHERE id = ?")->execute([$cobroId]);
    }
    poActualizarEstado($pdo, $cid, (int)$c['prestamo_id']);
}

/** Anula el préstamo (y su salida del banco) si no tiene devoluciones. */
function poAnular(PDO $pdo, int $cid, int $id): void
{
    $p = poPrestamo($pdo, $cid, $id);
    if (poCobros($pdo, $cid, $id)) throw new Exception("Ya tiene devoluciones registradas: anúlalas primero.");
    if ($p['movimiento_id']) bancoAnularMovimiento($pdo, $cid, (int)$p['movimiento_id']);
    $pdo->prepare("UPDATE prestamos_otorgados SET estado = 'anulado' WHERE id = ?")->execute([$id]);
}
