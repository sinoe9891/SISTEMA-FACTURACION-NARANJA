<?php
$titulo = 'Gastos';
require_once '../../includes/db.php';
require_once '../../includes/session.php';
require_once '../../includes/functions.php';
require_once '../../includes/templates/header.php';

$cliente_id = (int)(USUARIO_ROL === 'superadmin'
    ? ($_SESSION['cliente_seleccionado'] ?? 0)
    : CLIENTE_ID);

$vista       = in_array($_GET['vista'] ?? '', ['anual', 'mensual']) ? $_GET['vista'] : 'mensual';
$mes_filtro  = (int)($_GET['mes']  ?? date('n'));
$anio_filtro = (int)($_GET['anio'] ?? date('Y'));
$cat_filtro  = (int)($_GET['cat']  ?? 0);
$tipo_filtro = trim($_GET['tipo']  ?? '');
$dias_filtro = (int)($_GET['dias'] ?? 0); // 0=todos, -1=vencidos, 5/10/20/30=próximos X

// ?gasto=347 → abre el mes de ese gasto con la búsqueda «#347» ya puesta (para buscar un número fuera del período que se ve)
$gasto_buscar = (int)($_GET['gasto'] ?? 0);
$gasto_no_existe = false;
if ($gasto_buscar > 0) {
    $stG = $pdo->prepare("SELECT fecha FROM gastos WHERE id = ? AND cliente_id = ?");
    $stG->execute([$gasto_buscar, $cliente_id]);
    $fechaG = $stG->fetchColumn();
    if ($fechaG) {
        $vista = 'mensual';
        $mes_filtro = (int)date('n', strtotime($fechaG));
        $anio_filtro = (int)date('Y', strtotime($fechaG));
    } else {
        $gasto_no_existe = true;
    }
}

$meses_nombres = [
    'Enero',
    'Febrero',
    'Marzo',
    'Abril',
    'Mayo',
    'Junio',
    'Julio',
    'Agosto',
    'Septiembre',
    'Octubre',
    'Noviembre',
    'Diciembre'
];

if ($vista === 'mensual') {
    $fecha_ini = sprintf('%04d-%02d-01', $anio_filtro, $mes_filtro);
    $fecha_fin = date('Y-m-t', strtotime($fecha_ini));
    $periodo   = $meses_nombres[$mes_filtro - 1] . ' ' . $anio_filtro;
} else {
    $fecha_ini = "$anio_filtro-01-01";
    $fecha_fin = "$anio_filtro-12-31";
    $periodo   = "Año $anio_filtro";
}

/* ── KPIs ─────────────────────────────────────────────────────────────────── */
$stmtKpi = $pdo->prepare("SELECT
    COALESCE(SUM(CASE WHEN estado!='anulado' THEN monto END),0)                          AS total_mes,
    COALESCE(SUM(CASE WHEN tipo='fijo'           AND estado!='anulado' THEN monto END),0) AS fijos,
    COALESCE(SUM(CASE WHEN tipo='variable'       AND estado!='anulado' THEN monto END),0) AS variables,
    COALESCE(SUM(CASE WHEN tipo='extraordinario' AND estado!='anulado' THEN monto END),0) AS extraordinarios,
    COALESCE(SUM(CASE WHEN tipo='viaticos'       AND estado!='anulado' THEN monto END),0) AS viaticos,
    COUNT(CASE WHEN estado='pendiente' THEN 1 END) AS pendientes,
    COUNT(CASE WHEN estado!='anulado'  THEN 1 END) AS total_registros
FROM gastos WHERE cliente_id=? AND fecha BETWEEN ? AND ?");
$stmtKpi->execute([$cliente_id, $fecha_ini, $fecha_fin]);
$kpi = $stmtKpi->fetch(PDO::FETCH_ASSOC);

/* ── Categorías ──────────────────────────────────────────────────────────── */
$stmtCats = $pdo->prepare("SELECT id,nombre,color,icono FROM categorias_gastos WHERE cliente_id=? AND activa=1 ORDER BY nombre");
$stmtCats->execute([$cliente_id]);
$categorias = $stmtCats->fetchAll(PDO::FETCH_ASSOC);

/* ── Colaboradores activos para selects ──────────────────────────────────── */
$stmtColabs = $pdo->prepare("SELECT id, CONCAT(nombre,' ',apellido) AS nombre_completo, puesto
    FROM colaboradores WHERE cliente_id=? AND activo=1 ORDER BY nombre, apellido");
$stmtColabs->execute([$cliente_id]);
$colaboradores_lista = $stmtColabs->fetchAll(PDO::FETCH_ASSOC);

/* ── Tarjetas activas ────────────────────────────────────────────────────── */
$stmtTarjGasto = $pdo->prepare("SELECT id, banco, tipo, ultimos_digitos FROM tarjetas WHERE cliente_id=? AND activa=1 ORDER BY banco");
$stmtTarjGasto->execute([$cliente_id]);
$tarjetas_gasto = $stmtTarjGasto->fetchAll(PDO::FETCH_ASSOC);

// Cuentas bancarias en lempiras (para registrar de qué cuenta salió el pago)
require_once '../../includes/bancos.php';
$cuentas_pago = bancosDisponible($pdo)
    ? array_values(array_filter(bancoCuentas($pdo, cliente_actual(), true), fn($c) => $c['moneda'] === 'HNL'))
    : [];

// Socios (para «Retiro de socio»: de quién es el retiro)
require_once '../../includes/socios.php';
$sociosRetiro = socioRetiroDisponible($pdo) ? sociosLista($pdo, (int)cliente_actual()) : [];

// Clientes a los que se les puede cobrar un gasto (reembolsables, p. ej. su hosting)
require_once '../../includes/gastos_cobrar.php';
$gcDisponible = gastosCobrarDisponible($pdo);
$gcClientes = [];
if ($gcDisponible) {
    $st = $pdo->prepare("SELECT id, nombre FROM clientes_factura WHERE cliente_id = ? ORDER BY nombre");
    $st->execute([cliente_actual()]);
    $gcClientes = $st->fetchAll(PDO::FETCH_KEY_PAIR);
}

/* ── Gastos con filtros ───────────────────────────────────────────────────── */
$sql    = "SELECT g.*, cg.nombre AS cat_nombre, cg.color AS cat_color, cg.icono AS cat_icono" . ($gcDisponible ? ", fc.correlativo AS cobrado_correlativo" : '')
           . ($cuentas_pago ? ", (SELECT CONCAT(b.banco, ' ', b.numero) FROM movimientos_bancarios m JOIN cuentas_bancarias b ON b.id = m.cuenta_id WHERE m.gasto_id = g.id AND m.anulado = 0 LIMIT 1) AS banco_salida, (SELECT m.cuenta_id FROM movimientos_bancarios m WHERE m.gasto_id = g.id AND m.anulado = 0 AND m.tipo <> 'comision' LIMIT 1) AS banco_salida_id" : ", NULL AS banco_salida, NULL AS banco_salida_id") . "
           FROM gastos g LEFT JOIN categorias_gastos cg ON cg.id=g.categoria_id" . ($gcDisponible ? " LEFT JOIN facturas fc ON fc.id = g.cobrado_factura_id" : '') . "
           WHERE g.cliente_id=? AND g.fecha BETWEEN ? AND ?";
$params = [$cliente_id, $fecha_ini, $fecha_fin];
if ($cat_filtro) {
    $sql .= " AND g.categoria_id=?";
    $params[] = $cat_filtro;
}
if ($tipo_filtro) {
    $sql .= " AND g.tipo=?";
    $params[] = $tipo_filtro;
}
if ($dias_filtro < 0) {
    $sql .= " AND g.estado='pendiente' AND g.fecha < CURDATE()";
} elseif ($dias_filtro > 0) {
    $sql .= " AND g.estado='pendiente' AND g.fecha >= CURDATE() AND g.fecha <= DATE_ADD(CURDATE(), INTERVAL ? DAY)";
    $params[] = $dias_filtro;
}
$sql .= " ORDER BY g.fecha DESC, g.id DESC";
$stmtG = $pdo->prepare($sql);
$stmtG->execute($params);
$gastos = $stmtG->fetchAll(PDO::FETCH_ASSOC);
$total  = count($gastos);
?>


<style>
    :root {
        --amber: #d97706;
        --amber-dark: #b45309;
        --border: #e2e8f0;
        --surface: #fff;
        --surface-2: #f8fafc;
        --text-main: #1e293b;
        --text-muted: #64748b;
        --shadow-sm: 0 1px 3px rgba(0, 0, 0, .06);
        --shadow-md: 0 4px 16px rgba(0, 0, 0, .08);
        --radius: 14px;
        --radius-sm: 8px;
        --tr: .2s cubic-bezier(.4, 0, .2, 1);
    }

    .gs-page {
        padding: 1.5rem 0 3rem;
    }

    .gs-header {
        background: linear-gradient(135deg, #d97706 0%, #92400e 100%);
        border-radius: var(--radius);
        padding: 1.6rem 2rem;
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 1rem;
        margin-bottom: 1.5rem;
        box-shadow: var(--shadow-md);
        position: relative;
        overflow: hidden;
    }

    .gs-header::before {
        content: '';
        position: absolute;
        top: -40px;
        right: -40px;
        width: 180px;
        height: 180px;
        border-radius: 50%;
        background: rgba(255, 255, 255, .08);
        pointer-events: none;
    }

    .gs-header::after {
        content: '';
        position: absolute;
        bottom: -60px;
        left: 30%;
        width: 260px;
        height: 140px;
        border-radius: 50%;
        background: rgba(255, 255, 255, .05);
        pointer-events: none;
    }

    .gs-stats {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(130px, 1fr));
        gap: 1rem;
        margin-bottom: 1.5rem;
    }

    .gs-stat {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        padding: 1rem 1.1rem;
        display: flex;
        align-items: center;
        gap: .8rem;
        box-shadow: var(--shadow-sm);
        transition: box-shadow var(--tr), transform var(--tr);
    }

    .gs-stat:hover {
        box-shadow: var(--shadow-md);
        transform: translateY(-2px);
    }

    .gs-stat-icon {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.1rem;
        flex-shrink: 0;
    }

    .si-amb {
        background: #fef3c7;
        color: #d97706;
    }

    .si-grn {
        background: #d1fae5;
        color: #059669;
    }

    .si-yel {
        background: #fef9c3;
        color: #ca8a04;
    }

    .si-red {
        background: #fee2e2;
        color: #dc2626;
    }

    .si-blu {
        background: #dbeafe;
        color: #1d4ed8;
    }

    .si-sky {
        background: #e0f2fe;
        color: #0369a1;
    }

    .gs-stat-val {
        font-size: 1.3rem;
        font-weight: 700;
        color: var(--text-main);
        line-height: 1;
    }

    .gs-stat-lbl {
        font-size: .72rem;
        color: var(--text-muted);
        margin-top: 2px;
    }

    .gs-dias-badge {
        display: inline-flex;
        align-items: center;
        gap: .35rem;
        padding: .35rem .9rem;
        border-radius: var(--radius-sm);
        font-size: .82rem;
        font-weight: 600;
        margin-bottom: 1rem;
    }

    .gs-dias-badge.vencidos {
        background: #fee2e2;
        color: #dc2626;
        border: 1px solid #fecaca;
    }

    .gs-dias-badge.proximos {
        background: #fef3c7;
        color: #b45309;
        border: 1px solid #fde68a;
    }

    .gs-export { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .5rem; padding: .6rem .9rem; margin-bottom: .75rem; background: var(--surface-2); border: 1px solid var(--border); border-radius: var(--radius-sm); }
    .gs-export.activo { background: #eff6ff; border-color: #bfdbfe; }
    .gs-export-txt { font-size: .85rem; color: var(--text-muted); }
    .gs-export.activo .gs-export-txt { color: #1e40af; font-weight: 600; }
    .gs-export-btns { display: flex; flex-wrap: wrap; gap: .4rem; }
    .gs-table .gs-sel { width: 34px; text-align: center; padding-left: .6rem; padding-right: .2rem; }
    .gs-table tr.gs-marcada td { background: #eff6ff; }
    .gs-toolbar {
        display: flex;
        align-items: center;
        gap: .75rem;
        flex-wrap: wrap;
        margin-bottom: 1.25rem;
    }

    .gs-search-wrap {
        position: relative;
        flex: 1 1 220px;
        min-width: 190px;
    }

    .gs-search-wrap>i {
        position: absolute;
        left: .85rem;
        top: 50%;
        transform: translateY(-50%);
        color: var(--text-muted);
        font-size: .9rem;
        pointer-events: none;
    }

    .gs-search {
        width: 100%;
        padding: .55rem .85rem .55rem 2.4rem;
        border: 1.5px solid var(--border);
        border-radius: var(--radius-sm);
        font-size: .9rem;
        background: var(--surface);
        color: var(--text-main);
        outline: none;
        transition: border-color var(--tr);
    }

    .gs-search:focus {
        border-color: var(--amber);
        box-shadow: 0 0 0 3px rgba(217, 119, 6, .12);
    }

    .gs-clear-btn {
        position: absolute;
        right: .65rem;
        top: 50%;
        transform: translateY(-50%);
        background: none;
        border: none;
        color: var(--text-muted);
        font-size: .95rem;
        cursor: pointer;
        padding: 0;
        display: none;
    }

    .gs-clear-btn.visible {
        display: block;
    }

    .btn-nuevo-gs {
        display: inline-flex;
        align-items: center;
        gap: .45rem;
        padding: .55rem 1.1rem;
        background: var(--amber);
        color: #fff !important;
        border-radius: var(--radius-sm);
        font-size: .88rem;
        font-weight: 600;
        border: none;
        cursor: pointer;
        white-space: nowrap;
        box-shadow: 0 2px 8px rgba(217, 119, 6, .3);
        transition: background var(--tr), transform var(--tr);
    }

    .btn-nuevo-gs:hover {
        background: var(--amber-dark);
        transform: translateY(-1px);
    }

    .gs-select {
        padding: .5rem .7rem;
        border: 1.5px solid var(--border);
        border-radius: var(--radius-sm);
        font-size: .85rem;
        background: var(--surface);
        cursor: pointer;
        outline: none;
    }

    .gs-card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: var(--shadow-sm);
        overflow: hidden;
    }

    .gs-card-header {
        padding: 1rem 1.5rem;
        border-bottom: 1px solid var(--border);
        display: flex;
        align-items: center;
        justify-content: space-between;
        background: var(--surface-2);
        gap: 1rem;
        flex-wrap: wrap;
    }

    .gs-badge {
        display: inline-flex;
        align-items: center;
        background: #fef3c7;
        color: #d97706;
        border-radius: 20px;
        padding: .15rem .65rem;
        font-size: .78rem;
        font-weight: 600;
    }

    .gs-table-wrap {
        overflow-x: auto;
    }

    .gs-table {
        width: 100%;
        border-collapse: collapse;
        font-size: .855rem;
    }

    .gs-table thead th {
        padding: .75rem 1rem;
        background: var(--surface-2);
        color: var(--text-muted);
        font-weight: 600;
        font-size: .72rem;
        text-transform: uppercase;
        letter-spacing: .05em;
        border-bottom: 1px solid var(--border);
        white-space: nowrap;
        cursor: pointer;
        user-select: none;
        transition: background var(--tr), color var(--tr);
    }

    .gs-table thead th:last-child {
        cursor: default;
    }

    .gs-table thead th:hover:not(:last-child) {
        background: #fef3c7;
        color: #d97706;
    }

    .gs-table thead th.sort-asc,
    .gs-table thead th.sort-desc {
        color: #d97706;
        background: #fef3c7;
    }

    .sort-icon {
        margin-left: .35rem;
        font-size: .68rem;
        opacity: .3;
        transition: opacity .15s, transform .15s;
    }

    .gs-table thead th:hover:not(:last-child) .sort-icon,
    .gs-table thead th.sort-asc .sort-icon,
    .gs-table thead th.sort-desc .sort-icon {
        opacity: 1;
    }

    .gs-table thead th.sort-desc .sort-icon {
        transform: rotate(180deg);
    }

    .gs-table tbody tr {
        border-bottom: 1px solid var(--border);
        transition: background var(--tr);
    }

    .gs-table tbody tr:last-child {
        border-bottom: none;
    }

    .gs-table tbody tr:hover {
        background: #fffbeb;
    }

    .gs-table tbody td {
        padding: .82rem 1rem;
        color: var(--text-main);
        vertical-align: middle;
    }

    .gs-highlight {
        background: #fef08a;
        border-radius: 3px;
        padding: 0 2px;
    }

    .tipo-badge {
        display: inline-flex;
        align-items: center;
        gap: .3rem;
        padding: .2rem .55rem;
        border-radius: 20px;
        font-size: .73rem;
        font-weight: 600;
    }

    .tb-var {
        background: #dbeafe;
        color: #1d4ed8;
    }

    .tb-fij {
        background: #ede9fe;
        color: #7c3aed;
    }

    .tb-ext {
        background: #d1fae5;
        color: #059669;
    }

    .tb-via {
        background: #e0f2fe;
        color: #0369a1;
    }

    .tb-anu {
        background: #fef9c3;
        color: #ca8a04;
    }

    .estado-pg {
        background: #d1fae5;
        color: #059669;
        border: 1px solid #a7f3d0;
        display: inline-flex;
        align-items: center;
        gap: .3rem;
        padding: .18rem .55rem;
        border-radius: 20px;
        font-size: .73rem;
        font-weight: 600;
    }

    .estado-pd {
        background: #fef3c7;
        color: #d97706;
        border: 1px solid #fde68a;
        display: inline-flex;
        align-items: center;
        gap: .3rem;
        padding: .18rem .55rem;
        border-radius: 20px;
        font-size: .73rem;
        font-weight: 600;
    }

    .estado-an {
        background: #f1f5f9;
        color: #64748b;
        border: 1px solid #e2e8f0;
        display: inline-flex;
        align-items: center;
        gap: .3rem;
        padding: .18rem .55rem;
        border-radius: 20px;
        font-size: .73rem;
        font-weight: 600;
    }

    .gs-actions {
        display: flex;
        gap: .35rem;
        align-items: center;
    }

    .btn-a {
        display: inline-flex;
        align-items: center;
        gap: .3rem;
        padding: .32rem .65rem;
        border-radius: var(--radius-sm);
        font-size: .77rem;
        font-weight: 600;
        cursor: pointer;
        border: 1.5px solid transparent;
        transition: all var(--tr);
        text-decoration: none;
        white-space: nowrap;
    }

    .btn-edit {
        background: #ede9fe;
        color: #7c3aed;
        border-color: rgba(124, 58, 237, .2);
    }

    .btn-dup {
        background: #e0f2fe;
        color: #0369a1;
        border-color: rgba(3, 105, 161, .2);
    }

    .btn-dup:hover {
        background: #0369a1;
        color: #fff;
        transform: translateY(-1px);
    }

    .btn-edit:hover {
        background: #7c3aed;
        color: #fff;
        transform: translateY(-1px);
    }

    .btn-pay {
        background: #d1fae5;
        color: #059669;
        border-color: rgba(5, 150, 105, .2);
    }

    .btn-pay:hover {
        background: #059669;
        color: #fff;
    }

    .btn-anu {
        background: #fef3c7;
        color: #d97706;
        border-color: rgba(217, 119, 6, .2);
    }

    .btn-anu:hover {
        background: #d97706;
        color: #fff;
    }

    .btn-del {
        background: #fee2e2;
        color: #dc2626;
        border-color: rgba(220, 38, 38, .2);
    }

    .btn-del:hover {
        background: #dc2626;
        color: #fff;
    }

    .btn-ver {
        background: #dbeafe;
        color: #1d4ed8;
        border-color: rgba(29, 78, 216, .2);
    }

    .btn-ver:hover {
        background: #1d4ed8;
        color: #fff;
    }

    .gs-pagination {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: .85rem 1.25rem;
        border-top: 1px solid var(--border);
        background: var(--surface-2);
        gap: .75rem;
        flex-wrap: wrap;
    }

    .gs-page-info {
        font-size: .78rem;
        color: var(--text-muted);
    }

    .gs-page-btns {
        display: flex;
        gap: .3rem;
        flex-wrap: wrap;
    }

    .page-btn {
        min-width: 32px;
        height: 32px;
        display: flex;
        align-items: center;
        justify-content: center;
        border-radius: var(--radius-sm);
        border: 1.5px solid var(--border);
        background: var(--surface);
        color: var(--text-muted);
        font-size: .8rem;
        font-weight: 600;
        cursor: pointer;
        transition: all var(--tr);
        padding: 0 .45rem;
        user-select: none;
    }

    .page-btn:hover:not(.disabled):not(.active) {
        border-color: #d97706;
        color: #d97706;
        background: #fffbeb;
    }

    .page-btn.active {
        background: #d97706;
        border-color: #d97706;
        color: #fff;
        box-shadow: 0 2px 8px rgba(217, 119, 6, .3);
    }

    .page-btn.disabled {
        opacity: .35;
        cursor: not-allowed;
        pointer-events: none;
    }

    .gs-empty {
        text-align: center;
        padding: 3rem 1rem;
        color: var(--text-muted);
    }

    .mf-label {
        font-size: .78rem;
        font-weight: 600;
        color: var(--text-muted);
        text-transform: uppercase;
        letter-spacing: .04em;
        margin-bottom: .35rem;
        display: block;
    }

    .mf-input,
    .mf-select {
        width: 100%;
        padding: .58rem .85rem;
        border: 1.5px solid var(--border);
        border-radius: var(--radius-sm);
        font-size: .88rem;
        color: var(--text-main);
        background: var(--surface);
        outline: none;
        transition: border-color var(--tr);
    }

    .mf-input:focus,
    .mf-select:focus {
        border-color: #d97706;
        box-shadow: 0 0 0 3px rgba(217, 119, 6, .1);
    }
</style>

<div class="gs-page container-xxl">

    <!-- Header -->
    <div id="gsZonaHead">
    <div class="gs-header">
        <div>
            <h4 style="font-size:1.35rem;font-weight:700;margin:0"><i class="bi bi-cash-stack me-2"></i>Gestión de Gastos</h4>
            <p style="font-size:.82rem;opacity:.8;margin:.25rem 0 0"><?= $periodo ?> — egresos, viáticos y gastos
                recurrentes</p>
        </div>
        <?php if (permisoPuede($pdo, 'bouchers')): ?>
            <a href="bouchers?desde=<?= sprintf('%04d-%02d-01', $anio_filtro, $mes_filtro) ?>&hasta=<?= date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $anio_filtro, $mes_filtro))) ?>" class="btn btn-light fw-semibold text-nowrap" style="position:relative;z-index:1"><i class="bi bi-receipt-cutoff me-1"></i> Bouchers del mes</a>
        <?php else: ?>
            <div style="font-size:3rem;opacity:.2;font-weight:900;line-height:1">💸</div>
        <?php endif; ?>
    </div>

    </div><!-- /gsZonaHead -->

    <!-- Stats -->
    <div id="gsZonaKpi">
    <div class="gs-stats">
        <div class="gs-stat">
            <div class="gs-stat-icon si-amb"><i class="bi bi-receipt-cutoff"></i></div>
            <div>
                <div class="gs-stat-val" style="font-size:.9rem;">L <?= number_format((float)$kpi['total_mes'], 2) ?>
                </div>
                <div class="gs-stat-lbl" title="Todo el período, sin filtros de categoría, tipo o búsqueda">Total del período (<?= (int)$kpi['total_registros'] ?> reg.)</div>
            </div>
        </div>
        <div class="gs-stat">
            <div class="gs-stat-icon si-grn"><i class="bi bi-lock-fill"></i></div>
            <div>
                <div class="gs-stat-val" style="font-size:.9rem;">L <?= number_format((float)$kpi['fijos'], 2) ?></div>
                <div class="gs-stat-lbl">Fijos</div>
            </div>
        </div>
        <div class="gs-stat">
            <div class="gs-stat-icon si-blu"><i class="bi bi-graph-up"></i></div>
            <div>
                <div class="gs-stat-val" style="font-size:.9rem;">L <?= number_format((float)$kpi['variables'], 2) ?>
                </div>
                <div class="gs-stat-lbl">Variables</div>
            </div>
        </div>
        <div class="gs-stat">
            <div class="gs-stat-icon si-sky"><i class="bi bi-airplane-fill"></i></div>
            <div>
                <div class="gs-stat-val" style="font-size:.9rem;">L <?= number_format((float)$kpi['viaticos'], 2) ?>
                </div>
                <div class="gs-stat-lbl">Viáticos</div>
            </div>
        </div>
        <div class="gs-stat">
            <div class="gs-stat-icon si-red"><i class="bi bi-hourglass-split"></i></div>
            <div>
                <div class="gs-stat-val"><?= (int)$kpi['pendientes'] ?></div>
                <div class="gs-stat-lbl">Pendientes</div>
            </div>
        </div>
        <div class="gs-stat">
            <div class="gs-stat-icon si-yel"><i class="bi bi-funnel-fill"></i></div>
            <div>
                <div class="gs-stat-val" id="statFiltered"><?= $total ?></div>
                <div class="gs-stat-lbl">Resultados</div>
            </div>
        </div>
    </div>

    <!-- Badge filtro activo días -->
    <?php if ($dias_filtro !== 0): ?>
        <div class="gs-dias-badge <?= $dias_filtro < 0 ? 'vencidos' : 'proximos' ?>">
            <?php if ($dias_filtro < 0): ?><i class="bi bi-alarm-fill"></i> Mostrando gastos <strong>vencidos</strong>
                pendientes
            <?php else: ?><i class="bi bi-clock-history"></i> Gastos con vencimiento próximos <strong><?= $dias_filtro ?>
                    días</strong><?php endif; ?>
            <a href="gastos" class="ms-2 text-muted" style="text-decoration:none;font-size:.8rem">✕ Quitar</a>
        </div>
    <?php endif; ?>

    </div><!-- /gsZonaKpi -->

    <!-- Filtros GET -->
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-3">
            <form method="GET" class="row g-2 align-items-end" id="gsFiltros">
                <div class="col-auto"><label class="form-label small fw-semibold mb-1">Vista</label>
                    <select name="vista" id="sVista" class="form-select form-select-sm">
                        <option value="mensual" <?= $vista === 'mensual' ? 'selected' : '' ?>>🗓️ Mensual</option>
                        <option value="anual" <?= $vista === 'anual'  ? 'selected' : '' ?>>📅 Anual</option>
                    </select>
                </div>
                <div class="col-auto" id="grpMesFiltro" <?= $vista === 'anual' ? 'style="display:none"' : '' ?>>
                    <label class="form-label small fw-semibold mb-1">Mes</label>
                    <select name="mes" class="form-select form-select-sm"><?php for ($m = 1; $m <= 12; $m++): ?><option
                                value="<?= $m ?>" <?= $m == $mes_filtro ? 'selected' : '' ?>><?= $meses_nombres[$m - 1] ?>
                            </option>
                        <?php endfor; ?></select>
                </div>
                <div class="col-auto"><label class="form-label small fw-semibold mb-1">Año</label>
                    <?php // Años que tienen gastos (y el actual y el elegido, aunque no tengan)
                    $stA = $pdo->prepare("SELECT DISTINCT YEAR(fecha) FROM gastos WHERE cliente_id = ? AND fecha IS NOT NULL");
                    $stA->execute([$cliente_id]);
                    $aniosGastos = array_unique(array_merge(array_map('intval', $stA->fetchAll(PDO::FETCH_COLUMN)), [(int)date('Y'), $anio_filtro]));
                    rsort($aniosGastos); ?>
                    <select name="anio" class="form-select form-select-sm">
                        <?php foreach ($aniosGastos as $a): ?>
                            <option value="<?= $a ?>" <?= $a == $anio_filtro ? 'selected' : '' ?>><?= $a ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto"><label class="form-label small fw-semibold mb-1">Categoría</label>
                    <select name="cat" class="form-select form-select-sm">
                        <option value="">Todas</option><?php foreach ($categorias as $cc): ?><option
                                value="<?= $cc['id'] ?>" <?= $cc['id'] == $cat_filtro ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cc['nombre']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto"><label class="form-label small fw-semibold mb-1">Tipo</label>
                    <select name="tipo" class="form-select form-select-sm">
                        <option value="">Todos</option>
                        <option value="fijo" <?= $tipo_filtro === 'fijo'          ? 'selected' : '' ?>>🔒 Fijo</option>
                        <option value="variable" <?= $tipo_filtro === 'variable'      ? 'selected' : '' ?>>📊 Variable
                        </option>
                        <option value="extraordinario" <?= $tipo_filtro === 'extraordinario' ? 'selected' : '' ?>>⭐
                            Extraordinario</option>
                        <option value="viaticos" <?= $tipo_filtro === 'viaticos'      ? 'selected' : '' ?>>✈️ Viáticos
                        </option>
                    </select>
                </div>
                <!-- ── SELECT VENCIMIENTO ──────────────────────────────── -->
                <div class="col-auto"><label class="form-label small fw-semibold mb-1">Vencimiento</label>
                    <select name="dias" class="form-select form-select-sm">
                        <option value="0" <?= $dias_filtro === 0  ? 'selected' : '' ?>>📋 Todos</option>
                        <option value="-1" <?= $dias_filtro === -1 ? 'selected' : '' ?>>🔴 Vencidos</option>
                        <option value="5" <?= $dias_filtro === 5  ? 'selected' : '' ?>>🟡 Próximos 5 días</option>
                        <option value="10" <?= $dias_filtro === 10 ? 'selected' : '' ?>>🟡 Próximos 10 días</option>
                        <option value="20" <?= $dias_filtro === 20 ? 'selected' : '' ?>>🟠 Próximos 20 días</option>
                        <option value="30" <?= $dias_filtro === 30 ? 'selected' : '' ?>>🔵 Próximos 30 días</option>
                    </select>
                </div>
                <div class="col-auto">
                    <button type="submit" class="btn btn-primary btn-sm"><i
                            class="fa-solid fa-filter me-1"></i>Filtrar</button>
                    <a href="gastos" class="btn btn-outline-secondary btn-sm ms-1">Limpiar</a>
                </div>
            </form>
        </div>
    </div>

    <!-- Toolbar JS -->
    <div class="gs-toolbar">
        <button class="btn-nuevo-gs" id="btnNuevoGasto"><i class="bi bi-plus-circle-fill"></i> Nuevo Gasto</button>
        <div class="gs-search-wrap"><i class="bi bi-search"></i><input type="text" id="gsSearch" class="gs-search"
                placeholder="Buscar descripción, proveedor, #número de gasto…" autocomplete="off"><button
                class="gs-clear-btn" id="gsClear"><i class="bi bi-x-lg"></i></button></div>
        <select id="gsFiltroTipo" class="gs-select">
            <option value="">Todos los tipos</option>
            <option value="fijo">🔒 Fijo</option>
            <option value="variable">📊 Variable</option>
            <option value="extraordinario">⭐ Extraordinario</option>
            <option value="viaticos">✈️ Viáticos</option>
        </select>
        <select id="gsFiltroEstado" class="gs-select">
            <option value="">Todos los estados</option>
            <option value="pendiente">⏳ Pendiente</option>
            <option value="pagado">✅ Pagado</option>
            <option value="anulado">❌ Anulado</option>
        </select>
        <select class="gs-select" id="gsPerPage">
            <option value="10" selected>10/pág</option>
            <option value="25">25/pág</option>
            <option value="50">50/pág</option>
            <option value="100">100/pág</option>
            <option value="200">200/pág</option>
            <option value="300">300/pág</option>
            <option value="100000">Todas</option>
        </select>
    </div>

    <!-- Selección y exportación: con casillas marcadas, sobre esas; sin marcar, sobre todos los del filtro -->
    <div class="gs-export" id="gsExport">
        <span class="gs-export-txt" id="gsExportTxt">Exportar los gastos del filtro</span>
        <div class="gs-export-btns">
            <button type="button" class="btn btn-sm btn-primary" id="gsExpZip"><i class="bi bi-file-earmark-zip me-1"></i>Descargar ZIP</button>
            <button type="button" class="btn btn-sm btn-outline-success" id="gsExpXlsx"><i class="bi bi-file-earmark-excel me-1"></i>Excel</button>
            <button type="button" class="btn btn-sm btn-outline-secondary d-none" id="gsExpLimpiar"><i class="bi bi-x-lg me-1"></i>Quitar selección</button>
        </div>
    </div>

    <!-- Tabla -->
    <div id="gsZonaTabla">
    <div class="gs-card">
        <div class="gs-card-header">
            <span style="font-weight:700;font-size:.95rem;display:flex;align-items:center;gap:.5rem;"><i
                    class="bi bi-table"></i> Gastos — <?= $periodo ?></span>
            <span class="gs-badge" id="gsBadge"><?= $total ?> gastos</span>
        </div>
        <div class="gs-table-wrap">
            <table class="gs-table" id="gsTable">
                <thead>
                    <tr>
                        <th class="gs-sel" style="cursor:default;width:34px"><input type="checkbox" class="form-check-input" id="gsSelTodos" title="Seleccionar todos los del filtro (todas las páginas)" aria-label="Seleccionar todos"></th>
                        <th data-col="0" title="Número de gasto">N.º<i class="bi bi-arrow-up sort-icon"></i></th>
                        <th data-col="1"><i class="bi bi-calendar3 me-1"></i>Fecha<i
                                class="bi bi-arrow-up sort-icon"></i></th>
                        <th data-col="2"><i class="bi bi-file-text me-1"></i>Descripción<i
                                class="bi bi-arrow-up sort-icon"></i></th>
                        <th data-col="3"><i class="bi bi-tag me-1"></i>Tipo<i class="bi bi-arrow-up sort-icon"></i></th>
                        <th data-col="4"><i class="bi bi-folder me-1"></i>Categoría<i
                                class="bi bi-arrow-up sort-icon"></i></th>
                        <th data-col="5"><i class="bi bi-cash me-1"></i>Monto<i class="bi bi-arrow-up sort-icon"></i>
                        </th>
                        <th data-col="6"><i class="bi bi-circle me-1"></i>Estado<i class="bi bi-arrow-up sort-icon"></i>
                        </th>
                        <th style="cursor:default;"><i class="bi bi-gear me-1"></i>Acciones</th>
                    </tr>
                </thead>
                <tbody id="gsBody">
                    <?php
                    $tipoClasses = ['variable' => 'tb-var', 'fijo' => 'tb-fij', 'extraordinario' => 'tb-ext', 'viaticos' => 'tb-via'];
                    $tipoLabels = ['variable' => '📊 Variable', 'fijo' => '🔒 Fijo', 'extraordinario' => '⭐ Extraordinario', 'viaticos' => '✈️ Viáticos'];
                    foreach ($gastos as $g):
                        $tCls = $tipoClasses[$g['tipo'] ?? ''] ?? 'tb-var';
                        $tLbl = $tipoLabels[$g['tipo'] ?? ''] ?? ucfirst($g['tipo'] ?? '');
                        $est = $g['estado'] ?? 'pendiente';
                        $dias_diff = ($est === 'pendiente' && $g['fecha'] < date('Y-m-d')) ? (int)((time() - strtotime($g['fecha'])) / 86400) : 0;
                        $src = strtolower(($g['descripcion'] ?? '') . ' ' . ($g['tipo'] ?? '') . ' ' . ($g['estado'] ?? '') . ' ' . ($g['cat_nombre'] ?? '') . ' ' . ($g['proveedor'] ?? '') . ' ' . (($g['tipo'] === 'viaticos') ? ($g['viatico_destino'] ?? '') . ' ' . ($g['viatico_colaborador'] ?? '') : ''));
                        // También por número de gasto (247 o #247), monto (7000 / 7,000.00), fecha, método, referencia y notas
                        $src .= ' #' . (int)$g['id'] . ' ' . (int)$g['id'] . ' ' . number_format((float)$g['monto'], 2) . ' ' . number_format((float)$g['monto'], 2, '.', '') . ' ' . (float)$g['monto']
                            . ' ' . (!empty($g['fecha']) ? date('d/m/Y', strtotime($g['fecha'])) : '') . ' ' . ($g['metodo_pago'] ?? '') . ' ' . strtolower(($g['factura_ref'] ?? '') . ' ' . ($g['notas'] ?? ''));
                    ?>
                        <tr data-search="<?= htmlspecialchars($src) ?>"
                            data-tipo="<?= htmlspecialchars($g['tipo'] ?? '') ?>"
                            data-estado="<?= htmlspecialchars($est) ?>" data-id="<?= (int)$g['id'] ?>" data-monto="<?= (float)($g['monto'] ?? 0) ?>" data-comp="<?= empty($g['archivo_adjunto']) ? 0 : 1 ?>">
                            <td class="gs-sel"><input type="checkbox" class="form-check-input gs-check" value="<?= (int)$g['id'] ?>" aria-label="Seleccionar gasto #<?= (int)$g['id'] ?>"></td>
                            <td data-sort="<?= str_pad((string)(int)$g['id'], 10, '0', STR_PAD_LEFT) ?>" style="white-space:nowrap;font-size:.8rem;color:#94a3b8;font-weight:700;">#<?= (int)$g['id'] ?></td>
                            <td data-col="fecha" data-sort="<?= htmlspecialchars((string)$g['fecha']) ?>" style="white-space:nowrap;font-size:.83rem;color:#64748b;font-weight:600;">
                                <?= date('d/m/Y', strtotime($g['fecha'])) ?>
                                <?php if ($dias_diff > 0): ?><br><span class="badge bg-danger"
                                        style="font-size:9px"><?= $dias_diff ?> días atraso</span><?php endif; ?>
                            </td>
                            <td>
                                <div class="fw-semibold" data-col="desc"
                                    style="<?= $est === 'anulado' ? 'text-decoration:line-through;opacity:.5' : '' ?>">
                                    <?= htmlspecialchars(mb_substr($g['descripcion'] ?? '', 0, 60)) ?><?= mb_strlen($g['descripcion'] ?? '') > 60 ? '…' : '' ?>
                                </div>
                                <?php if (!empty($g['proveedor'])): ?><small class="text-muted"><i
                                            class="bi bi-person me-1"></i><?= htmlspecialchars($g['proveedor']) ?></small><?php endif; ?>
                                <?php if (($g['tipo'] ?? '') === 'viaticos' && (!empty($g['viatico_destino']) || !empty($g['viatico_colaborador']))): ?>
                                    <div style="font-size:.75rem;color:#0369a1;margin-top:2px;">
                                        <?php if (!empty($g['viatico_destino'])): ?><i
                                                class="bi bi-geo-alt me-1"></i><?= htmlspecialchars($g['viatico_destino']) ?><?php endif; ?>
                                            <?php if (!empty($g['viatico_colaborador'])): ?> · <i
                                                    class="bi bi-person me-1"></i><?= htmlspecialchars($g['viatico_colaborador']) ?><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($g['frecuencia']) && $g['frecuencia'] !== 'unico'): ?>
                                    <span class="badge bg-light text-secondary border"
                                        style="font-size:9px"><?= ucfirst($g['frecuencia']) ?></span>
                                <?php endif; ?>
                                <?php $natG = $g['naturaleza'] ?? 'gasto'; if ($natG !== 'gasto'): ?>
                                    <span class="badge border" style="font-size:9px;background:#eef2ff;color:#3730a3" title="<?= $natG === 'anticipo' ? 'Dinero a favor: cuando llegue la factura del proveedor, edítalo y cambia la naturaleza a «Gasto del período».' : ($natG === 'isv' ? 'ISV cobrado a los clientes que se entrega al SAR: no se contó como ingreso, así que tampoco resta como gasto. Multas, intereses y honorarios van aparte como gasto.' : ($natG === 'retiro' ? 'Dinero de la empresa usado en algo personal de un socio: no resta en el Estado de resultados.' : 'No resta en el Estado de resultados.')) ?>">
                                        <?= ['capital' => 'Abono a capital (no es gasto)', 'activo' => 'Compra de activo (se deprecia)', 'anticipo' => 'Anticipo a proveedor', 'isv' => 'Pago de ISV (no es gasto)', 'retiro' => 'Retiro de socio (no es gasto)'][$natG] ?? $natG ?></span>
                                <?php endif; ?>
                                <?php if (!empty($g['cobrar_receptor_id'])): ?>
                                    <?php if (!empty($g['cobrado_factura_id'])): ?>
                                        <a href="ver_factura?id=<?= (int)$g['cobrado_factura_id'] ?>" target="_blank" class="badge border text-decoration-none" style="font-size:9px;background:#ecfdf5;color:#047857" title="Ya se le cobró al cliente en esta factura">✓ Cobrado en factura <?= htmlspecialchars(substr((string)($g['cobrado_correlativo'] ?? ''), -8)) ?></a>
                                    <?php else: ?>
                                        <span class="badge border" style="font-size:9px;background:#fff7ed;color:#c2410c" title="Al hacerle su próxima factura sale el aviso hasta que lo incluyas">↻ Se cobra a <?= htmlspecialchars($gcClientes[$g['cobrar_receptor_id']] ?? 'cliente') ?><?= !empty($g['cobrar_desde']) && $g['cobrar_desde'] > date('Y-m-d') ? ' desde el ' . date('d/m/Y', strtotime($g['cobrar_desde'])) : '' ?></span>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td><span class="tipo-badge <?= $tCls ?>"><?= $tLbl ?></span></td>
                            <td data-col="cat" style="font-size:.83rem;"><?php if (!empty($g['cat_nombre'])): ?><span
                                        class="badge rounded-pill px-2"
                                        style="background:<?= $g['cat_color'] ?>18;color:<?= $g['cat_color'] ?>;border:1px solid <?= $g['cat_color'] ?>40;font-size:.73rem;"><i
                                            class="fa-solid <?= $g['cat_icono'] ?> me-1"></i><?= htmlspecialchars($g['cat_nombre']) ?></span><?php else: ?><span
                                        style="opacity:.4;font-size:.8rem;">—</span><?php endif; ?></td>
                            <td data-sort="<?= str_pad((string)(int)round((float)($g['monto'] ?? 0) * 100), 14, '0', STR_PAD_LEFT) ?>"
                                style="font-weight:700;white-space:nowrap;<?= $est === 'anulado' ? 'text-decoration:line-through;opacity:.5' : '' ?>">
                                L <?= number_format((float)($g['monto'] ?? 0), 2) ?></td>
                            <td>
                                <?php if ($est === 'pagado'): ?><span class="estado-pg"><i
                                            class="bi bi-check-circle-fill"></i>Pagado</span>
                                <?php elseif ($est === 'pendiente'): ?><span class="estado-pd"><i
                                            class="bi bi-hourglass-split"></i>Pendiente</span>
                                <?php else: ?><span class="estado-an"><i
                                            class="bi bi-x-circle-fill"></i>Anulado</span><?php endif; ?>
                                <?php if ($est !== 'anulado'): ?>
                                    <?php if (!empty($g['banco_salida'])): ?><div class="small text-muted mt-1" title="Cuenta bancaria de la que salió este pago"><i class="bi bi-bank me-1"></i><?= htmlspecialchars($g['banco_salida']) ?></div>
                                    <?php elseif ($est === 'pagado' && ($g['metodo_pago'] ?? '') !== 'tarjeta' && ($g['metodo_pago'] ?? '') !== 'efectivo'): ?><div class="small text-warning-emphasis mt-1" title="Editá el gasto y elegí la cuenta en «Sale de la cuenta»"><i class="bi bi-bank me-1"></i>Sin cuenta bancaria</div><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="gs-actions">
                                    <a href="gasto_ver?id=<?= $g['id'] ?>" class="btn-a btn-ver" title="Ver detalle">
                                        <i class="bi bi-eye-fill"></i>
                                    </a>
                                    <?php if ($est === 'pagado' && permisoPuede($pdo, 'bouchers')): ?>
                                        <a href="boucher_pdf.php?gasto_id=<?= (int)$g['id'] ?>&vista=1" target="_blank" class="btn-a btn-ver" title="Boucher"><i class="bi bi-receipt-cutoff"></i></a>
                                    <?php endif; ?>
                                    <?php if (stripos((string)$g['descripcion'], 'Sueldo ') === 0 && in_array(USUARIO_ROL, ['admin', 'superadmin'])): ?>
                                        <!-- Pago de nómina: se edita/anula con su propio flujo para no dejar préstamos y bonos desfasados -->
                                        <?php if ($est !== 'anulado'): ?>
                                            <button class="btn-a btn-edit" data-nomina-accion="editar" data-id="<?= $g['id'] ?>" title="Editar pago de nómina"><i class="bi bi-pencil-fill"></i></button>
                                            <button class="btn-a btn-anu" data-nomina-accion="anular" data-id="<?= $g['id'] ?>" title="Anular pago de nómina (deshace descuentos)"><i class="bi bi-slash-circle"></i></button>
                                        <?php else: ?>
                                            <button class="btn-a btn-del" data-nomina-accion="eliminar" data-id="<?= $g['id'] ?>" title="Eliminar"><i class="bi bi-trash3-fill"></i></button>
                                        <?php endif; ?>
                                    <?php else: ?>
                                    <button class="btn-a btn-edit btn-editar-gasto"
                                        data-gasto='<?= json_encode($g, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'
                                        title="Editar"><i class="bi bi-pencil-fill"></i></button>
                                    <button class="btn-a btn-dup btn-duplicar-gasto"
                                        data-gasto='<?= json_encode($g, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>'
                                        title="Duplicar: abre un gasto nuevo con estos datos para cambiar monto y comprobante"><i class="bi bi-copy"></i></button>
                                    <?php if ($est === 'pendiente'): ?><button class="btn-a btn-pay btn-pagar-gasto"
                                            data-id="<?= $g['id'] ?>" data-comp="<?= htmlspecialchars(empty($g['archivo_adjunto']) ? '' : ($g['archivo_nombre'] ?: 'comprobante')) ?>" title="Marcar pagado"><i
                                                class="bi bi-check-lg"></i></button><?php endif; ?>
                                    <?php if ($est !== 'anulado'): ?><button class="btn-a btn-anu btn-anular-gasto"
                                            data-id="<?= $g['id'] ?>"
                                            data-desc="<?= htmlspecialchars(mb_substr($g['descripcion'] ?? '', 0, 40)) ?>"
                                            title="Anular"><i class="bi bi-slash-circle"></i></button><?php endif; ?>
                                    <?php if (in_array(USUARIO_ROL, ['admin', 'superadmin'])): ?><button
                                            class="btn-a btn-del btn-eliminar-gasto" data-id="<?= $g['id'] ?>"
                                            data-desc="<?= htmlspecialchars(mb_substr($g['descripcion'] ?? '', 0, 40)) ?>"
                                            title="Eliminar"><i class="bi bi-trash3-fill"></i></button><?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php if ($total > 0): ?>
                    <tfoot class="table-light">
                        <tr>
                            <?php $totalLista = array_sum(array_map(fn($g) => ($g['estado'] ?? '') === 'anulado' ? 0 : (float)$g['monto'], $gastos)); ?>
                            <td colspan="6" class="text-end fw-bold small pe-3"><span id="gsTotalPieTxt">TOTAL (<?= $total ?> gasto<?= $total === 1 ? '' : 's' ?>)</span>:</td>
                            <td class="fw-bold text-nowrap" style="color:#d97706;" id="gsTotalPie" title="Suma de los gastos que muestra el filtro (sin los anulados)">L <?= number_format($totalLista, 2) ?>
                            </td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                <?php endif; ?>
            </table>
            <div class="gs-empty" id="gsEmpty" style="display:none;">
                <div style="font-size:2.5rem;margin-bottom:.7rem;opacity:.3;"><i class="bi bi-receipt"></i></div>
                <div style="font-weight:600;">Sin resultados</div>
                <div id="gsEmptySub" style="font-size:.85rem;margin-top:.3rem;"></div>
            </div>
        </div>
        <div class="gs-pagination"><span class="gs-page-info" id="gsPageInfo"></span>
            <div class="gs-page-btns" id="gsPageBtns"></div>
        </div>
    </div>
    </div><!-- /gsZonaTabla -->
</div>

<!-- ══ MODAL: Nuevo / Editar Gasto ════════════════════════════════════════ -->
<div class="modal fade" id="modalGasto" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header py-3" style="background:linear-gradient(135deg,#d97706,#92400e)">
                <h5 class="modal-title fw-bold text-white" id="modalGastoTitulo"><i
                        class="bi bi-plus-circle-fill me-2"></i>Nuevo Gasto</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <form id="formGasto" enctype="multipart/form-data">
                    <input type="hidden" name="gasto_id" id="g_id">
                    <div class="row g-3">
                        <div class="col-12"><label class="mf-label">Descripción *</label><input type="text"
                                name="descripcion" id="g_desc" class="mf-input" placeholder="Descripción del gasto"
                                maxlength="300" required></div>

                        <div class="col-md-6"><label class="mf-label">Tipo *</label>
                            <select name="tipo" id="g_tipo" class="mf-select" required>
                                <option value="variable">📊 Variable</option>
                                <option value="fijo">🔒 Fijo (recurrente)</option>
                                <option value="extraordinario">⭐ Extraordinario</option>
                                <option value="viaticos">✈️ Viáticos</option>
                            </select>
                        </div>
                        <div class="col-md-6"><label class="mf-label">Naturaleza</label>
                            <select name="naturaleza" id="g_nat" class="mf-select">
                                <option value="gasto">Gasto del período</option>
                                <option value="anticipo">Anticipo a proveedor (a favor hasta recibir su factura)</option>
                                <option value="isv">Pago de ISV al SAR (impuesto cobrado a clientes: no es gasto)</option>
                                <option value="retiro">Retiro de socio (gasto personal de un socio: no es gasto de la empresa)</option>
                            </select>
                            <small class="text-muted d-none" id="g_nat_info" style="font-size:.72rem"></small>
                        </div>
                        <?php if ($sociosRetiro): ?>
                        <div class="col-md-6" id="grpSocio" style="display:none"><label class="mf-label">Socio <span style="color:#ef4444">*</span></label>
                            <select name="socio_id" id="g_socio" class="mf-select">
                                <option value="">— ¿De qué socio es el retiro? —</option>
                                <?php foreach ($sociosRetiro as $so): ?><option value="<?= (int)$so['id'] ?>"><?= htmlspecialchars($so['nombre']) ?></option><?php endforeach; ?>
                            </select>
                            <small class="text-muted" style="font-size:.72rem">Sale en Socios → Retiros. Adjunta el comprobante abajo, como en cualquier gasto.</small>
                        </div>
                        <?php endif; ?>
                        <div class="col-md-6" id="grpFrecuencia"><label class="mf-label">Frecuencia</label>
                            <select name="frecuencia" id="g_frec" class="mf-select">
                                <option value="unico">📌 Único</option>
                                <option value="mensual">📅 Mensual</option>
                                <option value="quincenal">🔄 Quincenal</option>
                                <option value="anual">📆 Anual</option>
                            </select>
                            <small class="text-muted mt-1 d-block" id="frec_help"
                                style="font-size:.75rem;display:none!important"></small>
                        </div>

                        <div class="col-md-4"><label class="mf-label">Monto (L) *</label>
                            <div class="input-group"><span class="input-group-text">L</span><input type="number"
                                    name="monto" id="g_monto" class="mf-input" min="0.01" step="0.01" placeholder="0.00"
                                    required style="border-radius:0 var(--radius-sm) var(--radius-sm) 0"></div>
                        </div>
                        <div class="col-md-4"><label class="mf-label">Fecha *</label><input type="date" name="fecha"
                                id="g_fecha" class="mf-input" required></div>
                        <div class="col-md-4"><label class="mf-label">Estado</label>
                            <select name="estado" id="g_estado" class="mf-select">
                                <option value="pendiente">⏳ Pendiente</option>
                                <option value="pagado">✅ Pagado</option>
                            </select>
                        </div>

                        <div class="col-md-6"><label class="mf-label">Categoría</label>
                            <select name="categoria_id" id="g_cat" class="mf-select">
                                <option value="">— Sin categoría —</option><?php foreach ($categorias as $cc): ?><option
                                        value="<?= $cc['id'] ?>"><?= htmlspecialchars($cc['nombre']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <!-- ── COLABORADOR asignado ─────────────────────── -->
                        <div class="col-md-6">
                            <label class="mf-label">
                                Colaborador asignado
                                <span class="text-muted fw-normal"
                                    style="text-transform:none;letter-spacing:0;font-size:.72rem">(opcional)</span>
                            </label>
                            <select name="colaborador_id_asignado" id="g_colab" class="mf-select">
                                <option value="">— Sin colaborador —</option>
                                <?php foreach ($colaboradores_lista as $cl): ?>
                                    <option value="<?= $cl['id'] ?>"
                                        data-nombre="<?= htmlspecialchars($cl['nombre_completo']) ?>">
                                        <?= htmlspecialchars($cl['nombre_completo']) ?><?php if ($cl['puesto']): ?> —
                                        <?= htmlspecialchars($cl['puesto']) ?><?php endif; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6"><label class="mf-label">Proveedor / Beneficiario <a href="proveedores" target="_blank" class="text-muted fw-normal" style="text-transform:none;letter-spacing:0">(catálogo)</a></label>
                            <?php $psId = 'g_prov'; $psValor = ''; $psClase = 'mf-select'; require '../../includes/templates/proveedor_select.php'; ?></div>
                        <?php if ($gcDisponible): ?>
                        <div class="col-md-6"><label class="mf-label">Se le cobra a un cliente <span class="text-muted fw-normal" style="text-transform:none;letter-spacing:0">(opcional)</span></label>
                            <select name="cobrar_receptor_id" id="g_cobrar" class="mf-select" data-buscar>
                                <option value="">— No, es gasto de la empresa —</option>
                                <?php foreach ($gcClientes as $gcId => $gcNom): ?><option value="<?= (int)$gcId ?>"><?= htmlspecialchars($gcNom) ?></option><?php endforeach; ?>
                            </select>
                            <small class="text-muted" style="font-size:.72rem">Ej.: el hosting de un cliente. Al hacerle su próxima factura sale el aviso hasta que lo incluyas.</small>
                        </div>
                        <?php if (gastosAvisosDisponible($pdo)): ?>
                        <div class="col-md-3 g-cobro-aviso d-none"><label class="mf-label">Cobrarlo a partir de</label>
                            <input type="date" name="cobrar_desde" id="g_cobrar_desde" class="mf-input">
                            <small class="text-muted" style="font-size:.72rem">Vacío: se cobra en su próxima factura.</small></div>
                        <div class="col-md-3 g-cobro-aviso d-none"><label class="mf-label">Avisar días antes</label>
                            <input type="number" name="cobrar_aviso_dias" id="g_cobrar_aviso" class="mf-input" min="0" max="365" step="1" placeholder="<?= AVISO_DIAS_DEFECTO ?>">
                            <small class="text-muted" style="font-size:.72rem">En el Dashboard. Vacío: <?= AVISO_DIAS_DEFECTO ?> días.</small></div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <!-- Método de pago + Tarjeta -->
                        <div class="col-md-6"><label class="mf-label">Método de pago</label>
                            <select name="metodo_pago" id="g_metodo" class="mf-select">
                                <option value="efectivo">💵 Efectivo</option>
                                <option value="transferencia">🏦 Transferencia</option>
                                <option value="tarjeta">💳 Tarjeta</option>
                                <option value="cheque">📝 Cheque</option>
                                <option value="otro">🔷 Otro</option>
                            </select>
                        </div>
                        <div class="col-md-6" id="grpTarjetaGasto" style="display:none">
                            <label class="mf-label">Tarjeta usada
                                <a href="tarjetas" target="_blank" class="ms-2 text-primary"
                                    style="font-size:.72rem;font-weight:normal;text-transform:none;letter-spacing:0">
                                    <i class="bi bi-plus-circle me-1"></i>Gestionar
                                </a>
                            </label>
                            <?php if (!empty($tarjetas_gasto)): ?>
                                <select name="tarjeta_id" id="g_tarjeta" class="mf-select">
                                    <option value="">— Seleccionar —</option>
                                    <?php foreach ($tarjetas_gasto as $t): ?>
                                        <option value="<?= $t['id'] ?>">
                                            <?= htmlspecialchars($t['banco']) ?> — <?= ucfirst($t['tipo']) ?> ····
                                            <?= htmlspecialchars($t['ultimos_digitos']) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else: ?>
                                <div
                                    style="font-size:.8rem;color:#64748b;padding:.5rem;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px">
                                    Sin tarjetas. <a href="tarjetas" target="_blank">Registrar →</a>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($cuentas_pago): ?>
                        <!-- De qué cuenta salió el pago (solo pagado y sin tarjeta: lo de tarjeta sale al pagar la tarjeta) -->
                        <div class="col-md-6" id="grpCuentaGasto" style="display:none">
                            <label class="mf-label">Sale de la cuenta <span class="text-muted fw-normal" style="text-transform:none;letter-spacing:0">(opcional)</span></label>
                            <select name="cuenta_id" id="g_cuenta" class="mf-select">
                                <option value="">— No registrar en banco —</option>
                                <?php foreach ($cuentas_pago as $cp): ?><option value="<?= (int)$cp['id'] ?>"><?= htmlspecialchars($cp['banco'] . ' ' . $cp['numero']) ?></option><?php endforeach; ?>
                            </select>
                            <input type="hidden" name="cuenta_editar" id="g_cuenta_editar" value="">
                            <div id="g_cuenta_ya" class="small text-success mt-1" style="display:none"></div>
                            <small class="text-muted" style="font-size:.72rem">Si eliges una cuenta, el pago queda como salida en Bancos.</small>
                        </div>
                        <div class="col-md-6" id="grpCuentaAviso" style="display:none">
                            <div class="small text-muted p-2 rounded" style="background:#f8fafc;border:1px solid #e2e8f0"><i class="bi bi-bank me-1"></i>La cuenta bancaria se elige cuando el estado es <strong>Pagado</strong>. Cambiá el estado para verla.</div>
                        </div>
                        <?php endif; ?>

                        <!-- Días de pago (solo fijo mensual/quincenal) -->
                        <div class="col-md-3" id="grpDia1" style="display:none"><label class="mf-label">Día de
                                pago</label><input type="number" name="dia_pago" id="g_dia1" class="mf-input" min="1"
                                max="31"></div>
                        <div class="col-md-3" id="grpDia2G" style="display:none"><label class="mf-label">2° Día
                                quincenal</label><input type="number" name="dia_pago_2" id="g_dia2" class="mf-input"
                                min="1" max="31"></div>
                        <div class="col-md-6" id="grpFechaVenc" style="display:none"><label class="mf-label">Fecha
                                vencimiento</label><input type="date" name="fecha_vencimiento" id="g_venc"
                                class="mf-input">
                            <div class="form-text">Para recurrentes: hasta cuándo aplica.</div>
                        </div>
                        <!-- Gasto mensual con serie: editar solo este pago o este y los siguientes pendientes (recalcula sus fechas) -->
                        <div class="col-12" id="grpSerie" style="display:none">
                            <div class="rounded-3 p-3" style="background:#fff7ed;border:1.5px solid #fed7aa">
                                <div class="fw-semibold small mb-2"><i class="bi bi-arrow-repeat me-1 text-warning"></i>¿A cuáles pagos aplicar los cambios?</div>
                                <div class="form-check mb-1"><input class="form-check-input" type="radio" name="aplicar_serie" id="g_serie0" value="0" checked><label class="form-check-label" for="g_serie0">Solo este pago</label></div>
                                <div class="form-check"><input class="form-check-input" type="radio" name="aplicar_serie" id="g_serie1" value="1"><label class="form-check-label" for="g_serie1">Este y los siguientes pagos pendientes de la serie</label></div>
                                <div class="form-text">Se aplican el monto, descripción, categoría, proveedor, forma de pago y <strong>día de pago</strong>, y se recalcula la fecha de cada pago pendiente posterior (los ya pagados no cambian).</div>
                            </div>
                        </div>

                        <!-- Panel Viáticos -->
                        <div class="col-12" id="panelViaticos" style="display:none">
                            <div class="rounded-3 p-3" style="background:#e0f2fe;border:1.5px solid #bae6fd">
                                <div class="fw-semibold small mb-3" style="color:#0369a1"><i
                                        class="bi bi-airplane me-1"></i> Datos del Viático</div>
                                <div class="row g-2">
                                    <div class="col-md-6"><label class="mf-label">Destino / Ciudad</label><input
                                            type="text" name="viatico_destino" id="g_vdest" class="mf-input"
                                            placeholder="Ej: San Pedro Sula" maxlength="150"></div>
                                    <div class="col-md-6"><label class="mf-label">Colaborador</label>
                                        <select name="viatico_colaborador" id="g_vcolab" class="mf-select">
                                            <option value="">— Sin colaborador específico —</option>
                                            <?php foreach ($colaboradores_lista as $cl): ?>
                                                <option value="<?= htmlspecialchars($cl['nombre_completo']) ?>">
                                                    <?= htmlspecialchars($cl['nombre_completo']) ?><?php if ($cl['puesto']): ?>
                                                    — <?= htmlspecialchars($cl['puesto']) ?><?php endif; ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4"><label class="mf-label">Motivo</label>
                                        <select name="viatico_motivo" id="g_vmotivo" class="mf-select">
                                            <option value="">— Seleccione —</option>
                                            <option value="reunion">Reunión de negocios</option>
                                            <option value="capacitacion">Capacitación</option>
                                            <option value="visita_cliente">Visita a cliente</option>
                                            <option value="entrega">Entrega / Instalación</option>
                                            <option value="otro">Otro</option>
                                        </select>
                                    </div>
                                    <div class="col-md-4"><label class="mf-label">Fecha salida</label><input type="date"
                                            name="viatico_fecha_salida" id="g_vsalida" class="mf-input"></div>
                                    <div class="col-md-4"><label class="mf-label">Fecha regreso</label><input
                                            type="date" name="viatico_fecha_regreso" id="g_vregreso" class="mf-input">
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Comprobante adjunto -->
                        <div class="col-12" id="grpArchivoGasto">
                            <label class="mf-label">Comprobante
                                <span class="text-muted fw-normal"
                                    style="text-transform:none;letter-spacing:0;font-size:.72rem">(opcional · JPG, PNG,
                                    PDF · máx 5MB)</span>
                            </label>
                            <!-- Comprobante existente (edit mode) -->
                            <div id="gsCompActual"
                                style="display:none;background:#f0fdf4;border:1.5px solid #a7f3d0;border-radius:10px;padding:12px;margin-bottom:8px;align-items:center;gap:12px">
                                <div id="gsCompActualIcon" style="font-size:1.6rem;flex-shrink:0">🖼️</div>
                                <div style="flex:1;overflow:hidden;min-width:0">
                                    <div id="gsCompActualNom" class="fw-semibold small text-truncate"></div>
                                    <a id="gsCompActualLink" href="#" target="_blank" class="text-success small">Ver
                                        comprobante actual →</a>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-warning flex-shrink-0"
                                    onclick="gsOcultarActual()" title="Reemplazar">
                                    <i class="bi bi-arrow-repeat me-1"></i>Reemplazar
                                </button>
                            </div>
                            <!-- Zona upload -->
                            <div id="gsZonaCompWrap">
                                <div id="gsZonaComp" data-zona-vieja class="border rounded-3 text-center p-3"
                                    style="cursor:pointer;border-style:dashed!important;border-color:#e2e8f0!important;transition:all .2s"
                                    ondragover="event.preventDefault();this.style.borderColor='#d97706';this.style.background='#fffbeb'"
                                    ondragleave="this.style.borderColor='';this.style.background=''"
                                    ondrop="gsHandleDrop(event)">
                                    <i class="bi bi-cloud-upload d-block mb-1"
                                        style="font-size:1.8rem;color:#d97706;opacity:.5"></i>
                                    <div class="small text-muted">Arrastra aquí o
                                        <span class="fw-semibold" style="color:#d97706;cursor:pointer"
                                            onclick="document.getElementById('gsArchivo').click()">selecciona
                                            archivo</span>
                                    </div>
                                    <input type="file" id="gsArchivo" data-zona-adoptar name="archivo_adjunto"
                                        accept=".jpg,.jpeg,.png,.webp,.pdf" class="d-none">
                                </div>
                                <div id="gsPrevWrap" data-zona-vieja class="mt-2 d-none">
                                    <div class="d-flex align-items-center gap-2 p-2 rounded-2 border"
                                        style="background:#f8f9fa">
                                        <div id="gsPrevIcon" style="font-size:20px"></div>
                                        <div class="flex-grow-1 overflow-hidden">
                                            <div id="gsPrevNom" class="small fw-semibold text-truncate"></div>
                                            <div id="gsPrevTam" class="text-muted" style="font-size:11px"></div>
                                        </div>
                                        <button type="button" class="btn btn-sm btn-outline-danger"
                                            onclick="gsLimpiarComp()">
                                            <i class="bi bi-x-lg"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6"><label class="mf-label">Referencia <span class="text-muted fw-normal" style="text-transform:none;letter-spacing:0">(del banco o de la factura · opcional)</span></label><input type="text" name="factura_ref" id="g_ref" class="mf-input" maxlength="100" placeholder="Ej.: 03868926"><small class="text-muted" style="font-size:.72rem">Dos pagos con la misma fecha y referencia se cuentan como una sola transferencia para la Ley Poblacional.</small></div>
                        <div class="col-12"><label class="mf-label">Notas</label><textarea name="notas" id="g_notas"
                                class="mf-input" rows="2" style="height:auto;resize:vertical;"
                                maxlength="500"></textarea></div>
                    </div>
                </form>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancelar</button>
                <button type="button" id="btnGuardarGasto"
                    style="display:inline-flex;align-items:center;gap:.4rem;padding:.58rem 1.3rem;background:#d97706;color:#fff;border:none;border-radius:var(--radius-sm);font-size:.88rem;font-weight:600;cursor:pointer;">
                    <i class="bi bi-floppy-fill me-1"></i> Guardar Gasto
                </button>
            </div>
        </div>
    </div>
</div>

<script>
    document.getElementById('sVista').addEventListener('change', function() {
        document.getElementById('grpMesFiltro').style.display = this.value === 'mensual' ? '' : 'none';
    });

    /* ══ COMPROBANTE UPLOAD (modal gastos) ═══════════════════════════════════ */
    document.getElementById('gsArchivo').addEventListener('change', function() {
        if (this.files[0]) gsMostrarComp(this.files[0]);
    });

    function gsMostrarComp(file) {
        const esPdf = file.type === 'application/pdf';
        document.getElementById('gsPrevIcon').innerHTML = esPdf ?
            '<i class="bi bi-file-pdf text-danger" style="font-size:1.4rem"></i>' :
            '<i class="bi bi-image text-primary" style="font-size:1.4rem"></i>';
        document.getElementById('gsPrevNom').textContent = file.name;
        document.getElementById('gsPrevTam').textContent = (file.size < 1048576 ?
            (file.size / 1024).toFixed(1) + ' KB' :
            (file.size / 1048576).toFixed(2) + ' MB') + ' · ' + (esPdf ? 'PDF' : 'Imagen');
        document.getElementById('gsPrevWrap').classList.remove('d-none');
        document.getElementById('gsZonaComp').style.cssText = 'border-color:#d97706!important;background:#fffbeb';
    }

    function gsLimpiarComp() {
        const inp = document.getElementById('gsArchivo');
        if (inp) inp.value = '';
        document.getElementById('gsPrevWrap')?.classList.add('d-none');
        document.getElementById('gsZonaComp').style.cssText =
            'border-style:dashed!important;border-color:#e2e8f0!important';
    }

    function gsOcultarActual() {
        document.getElementById('gsCompActual').style.display = 'none';
        document.getElementById('gsZonaCompWrap').style.display = '';
    }

    function gsMostrarActual(archivo, nombre, url) {
        const esPdf = archivo.toLowerCase().endsWith('.pdf');
        document.getElementById('gsCompActualIcon').textContent = esPdf ? '📄' : '🖼️';
        document.getElementById('gsCompActualNom').textContent = nombre || archivo;
        document.getElementById('gsCompActualLink').href = url;
        const el = document.getElementById('gsCompActual');
        el.style.cssText =
            'display:flex;background:#f0fdf4;border:1.5px solid #a7f3d0;border-radius:10px;padding:12px;margin-bottom:8px;align-items:center;gap:12px';
        document.getElementById('gsZonaCompWrap').style.display = 'none';
    }

    function gsHandleDrop(ev) {
        ev.preventDefault();
        document.getElementById('gsZonaComp').style.cssText =
            'border-style:dashed!important;border-color:#e2e8f0!important';
        const file = ev.dataTransfer.files[0];
        if (!file) return;
        if (!['image/jpeg', 'image/png', 'image/webp', 'application/pdf'].includes(file.type)) {
            Swal.fire({
                icon: 'warning',
                title: 'Tipo no permitido',
                text: 'Solo JPG, PNG, WEBP o PDF.',
                timer: 2000,
                showConfirmButton: false
            });
            return;
        }
        if (file.size > 5 * 1024 * 1024) {
            Swal.fire({
                icon: 'warning',
                title: 'Archivo muy grande',
                text: 'Máximo 5 MB.',
                timer: 2000,
                showConfirmButton: false
            });
            return;
        }
        const dt = new DataTransfer();
        dt.items.add(file);
        document.getElementById('gsArchivo').files = dt.files;
        gsMostrarComp(file);
    }

    /* ══ TABLE ENGINE ══════════════════════════════════════════════════════════ */
    const gsTabla = (() => {
        let query = '',
            filtroTipo = '',
            filtroEstado = '',
            page = 1,
            perPage = 10,
            sortCol = -1,
            sortDir = 'asc';
        let allRows = Array.from(document.querySelectorAll('#gsBody tr'));
        const $s = document.getElementById('gsSearch'),
            $cl = document.getElementById('gsClear'),
            $pp = document.getElementById('gsPerPage');
        const $ft = document.getElementById('gsFiltroTipo'),
            $fe = document.getElementById('gsFiltroEstado');
        let $empty, $sub, $info, $btns, $badge, $sf, headers;
        const tomarElementos = () => {   // están dentro de las zonas que se reemplazan al filtrar
            $empty = document.getElementById('gsEmpty'); $sub = document.getElementById('gsEmptySub');
            $info = document.getElementById('gsPageInfo'); $btns = document.getElementById('gsPageBtns');
            $badge = document.getElementById('gsBadge'); $sf = document.getElementById('statFiltered');
            headers = document.querySelectorAll('#gsTable thead th[data-col]');
            headers.forEach(th => th.addEventListener('click', () => {
                const i = parseInt(th.dataset.col);
                sortDir = (sortCol === i && sortDir === 'asc') ? 'desc' : 'asc';
                sortCol = i;
                page = 1;
                updIcons();
                render();
            }));
        };
        const hl = (t, q) => !q ? t : t.replace(new RegExp(`(${q.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')})`, 'gi'),
            '<mark class="gs-highlight">$1</mark>');
        const colTxt = (r, i) => {
            const td = r.querySelectorAll('td')[i + 1];   // +1: la primera es la casilla
            return td ? (td.dataset.sort || td.dataset.original || td.textContent).trim().toLowerCase() : '';   // data-sort: número y fecha ordenan bien
        };
        const numGasto = q => (q.match(/^#\s*(\d+)$/) || [])[1] || '';   // «#347»: solo ese gasto (sin el #3470)
        const filtered = () => allRows.filter(r => {
            const n = numGasto(query);
            const s = !query || (n ? r.dataset.id === n : r.dataset.search.includes(query.toLowerCase()));
            const t = !filtroTipo || r.dataset.tipo === filtroTipo;
            const e = !filtroEstado || r.dataset.estado === filtroEstado;
            return s && t && e;
        }).sort((a, b) => {
            if (sortCol < 0) return 0;
            const va = colTxt(a, sortCol),
                vb = colTxt(b, sortCol);
            return sortDir === 'asc' ? tablaComparar(va, vb) : tablaComparar(vb, va);
        });
        const updIcons = () => headers.forEach(th => {
            const i = parseInt(th.dataset.col);
            th.classList.remove('sort-asc', 'sort-desc');
            if (i === sortCol) th.classList.add(sortDir === 'asc' ? 'sort-asc' : 'sort-desc');
        });
        const render = () => {
            const rows = filtered(),
                total = rows.length,
                totPg = Math.max(1, Math.ceil(total / perPage));
            if (page > totPg) page = totPg;
            const s = (page - 1) * perPage,
                e = Math.min(s + perPage, total);
            allRows.forEach(r => r.style.display = 'none');
            rows.forEach(r => r.parentNode && r.parentNode.appendChild(r));   // el orden elegido se ve en la tabla (antes solo se calculaba)
            if (!total) {
                $empty.style.display = 'block';
                const mensual = document.getElementById('sVista')?.value === 'mensual';
                $sub.textContent = query ? `Sin resultados para "${query}" en este período.${mensual ? ' Cambia la vista a «Anual» para buscar en todo el año.' : ''}` : 'Sin gastos.';
                const n = (query.match(/^#?\s*(\d+)$/) || [])[1];
                if (n) {   // un número: ofrecer buscarlo como gasto en cualquier período
                    const a = document.createElement('a');
                    a.href = 'gastos.php?gasto=' + n;
                    a.className = 'd-block mt-2 fw-semibold';
                    a.innerHTML = `<i class="bi bi-search"></i> Buscar el gasto #${n} en todos los períodos`;
                    $sub.appendChild(a);
                }
            } else {
                $empty.style.display = 'none';
                rows.slice(s, e).forEach(r => {
                    r.style.display = '';
                    r.querySelectorAll('[data-col]').forEach(c => {
                        const o = c.dataset.original ?? c.textContent;
                        c.dataset.original = o;
                        c.innerHTML = hl(o, query);
                    });
                });
            }
            $badge.textContent = `${total} gasto${total!==1?'s':''}`;
            // Total del pie: lo que deja ver el filtro (todas las páginas), sin anulados
            const $tp = document.getElementById('gsTotalPie'), $tt = document.getElementById('gsTotalPieTxt');
            if ($tp) {
                const sum = rows.reduce((t, r) => t + (r.dataset.estado === 'anulado' ? 0 : +r.dataset.monto || 0), 0);
                $tp.textContent = 'L ' + sum.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                const anul = rows.filter(r => r.dataset.estado === 'anulado').length;
                $tt.textContent = `TOTAL (${total} gasto${total !== 1 ? 's' : ''}${anul ? `, sin ${anul} anulado${anul !== 1 ? 's' : ''}` : ''})`;
            }
            if ($sf) $sf.textContent = total;
            $info.textContent = total === 0 ? 'Sin resultados' : `Mostrando ${s+1}–${e} de ${total}`;
            buildPg(page, totPg);
        };
        const buildPg = (cur, tot) => {
            $btns.innerHTML = '';
            if (tot <= 1) return;
            const mk = (html, p, cls = '') => {
                const b = document.createElement('button');
                b.className = `page-btn ${cls}`;
                b.innerHTML = html;
                if (!cls.includes('disabled') && !cls.includes('active')) b.addEventListener('click', () => {
                    page = p;
                    render();
                });
                $btns.appendChild(b);
            };
            mk('<i class="bi bi-chevron-double-left"></i>', 1, cur === 1 ? 'disabled' : '');
            mk('<i class="bi bi-chevron-left"></i>', cur - 1, cur === 1 ? 'disabled' : '');
            let pages = new Set([1, tot]);
            for (let i = Math.max(2, cur - 2); i <= Math.min(tot - 1, cur + 2); i++) pages.add(i);
            pages = [...pages].sort((a, b) => a - b);
            let prev = 0;
            pages.forEach(pg => {
                if (pg - prev > 1) {
                    const d = document.createElement('button');
                    d.className = 'page-btn disabled';
                    d.textContent = '…';
                    $btns.appendChild(d);
                }
                mk(pg, pg, pg === cur ? 'active' : '');
                prev = pg;
            });
            mk('<i class="bi bi-chevron-right"></i>', cur + 1, cur === tot ? 'disabled' : '');
            mk('<i class="bi bi-chevron-double-right"></i>', tot, cur === tot ? 'disabled' : '');
        };
        tomarElementos();
        <?php if ($gasto_buscar > 0): ?>
        $s.value = '#<?= $gasto_buscar ?>';
        query = $s.value;
        $cl.classList.add('visible');
        <?php if ($gasto_no_existe): ?>
        setTimeout(() => { $sub && ($sub.textContent = 'No existe el gasto #<?= $gasto_buscar ?>.'); }, 0);
        <?php endif; ?>
        <?php endif; ?>
        let deb;
        $s.addEventListener('input', () => {
            clearTimeout(deb);
            deb = setTimeout(() => {
                query = $s.value.trim();
                page = 1;
                $cl.classList.toggle('visible', query.length > 0);
                render();
            }, 180);
        });
        $cl.addEventListener('click', () => {
            $s.value = '';
            query = '';
            page = 1;
            $cl.classList.remove('visible');
            render();
            $s.focus();
        });
        $pp.addEventListener('change', () => {
            perPage = parseInt($pp.value);
            try { localStorage.setItem('porPagina:' + location.pathname, $pp.value); } catch (e) {}
            page = 1;
            render();
        });
        // Recordar cuántas por página (en este navegador)
        try { const g = localStorage.getItem('porPagina:' + location.pathname); if (g && $pp.querySelector(`option[value="${g}"]`)) { $pp.value = g; perPage = parseInt(g); } } catch (e) {}
        $ft.addEventListener('change', () => {
            filtroTipo = $ft.value;
            page = 1;
            render();
        });
        $fe.addEventListener('change', () => {
            filtroEstado = $fe.value;
            page = 1;
            render();
        });
        updIcons();
        render();
        return {
            filtrados: () => filtered(),
            recargar() {   // después de traer los datos de otro mes/filtro sin recargar la página
                allRows = Array.from(document.querySelectorAll('#gsBody tr'));
                sortCol = -1; page = 1;
                tomarElementos(); updIcons(); render();
            }
        };
    })();

    /* ══ MODAL GASTO ══════════════════════════════════════════════════════════ */
    function toggleCamposGasto() {
        // Retiro de socio: pide el socio
        const gSo = document.getElementById('grpSocio');
        if (gSo) {
            const esRetiro = document.getElementById('g_nat').value === 'retiro';
            gSo.style.display = esRetiro ? '' : 'none';
            document.getElementById('g_socio').required = esRetiro;
        }
        const t = document.getElementById('g_tipo').value;
        const f = document.getElementById('g_frec').value;
        const m = document.getElementById('g_metodo').value;
        const esFijo = t === 'fijo';
        document.getElementById('panelViaticos').style.display = (t === 'viaticos') ? '' : 'none';
        document.getElementById('grpFrecuencia').style.display = (t !== 'viaticos') ? '' : 'none';
        document.getElementById('grpDia1').style.display = esFijo ? '' : 'none';
        document.getElementById('grpDia2G').style.display = (esFijo && f === 'quincenal') ? '' : 'none';
        document.getElementById('grpFechaVenc').style.display = esFijo ? '' : 'none';
        document.getElementById('grpTarjetaGasto').style.display = m === 'tarjeta' ? '' : 'none';
        // «Sale de la cuenta»: solo si está pagado y no fue con tarjeta; si ya salió del banco, solo se informa
        const gc = document.getElementById('grpCuentaGasto');
        if (gc) {
            const ya = gc.dataset.ya || '';
            gc.style.display = document.getElementById('g_estado').value === 'pagado' && m !== 'tarjeta' ? '' : 'none';
            // Ya salió del banco: se puede cambiar la cuenta o quitar la salida («No registrar en banco»)
            const selC = document.getElementById('g_cuenta'), cambio = ya && selC.value !== (gc.dataset.yaId || '');
            document.getElementById('g_cuenta_ya').style.display = ya ? '' : 'none';
            document.getElementById('g_cuenta_ya').className = 'small mt-1 ' + (cambio ? 'text-warning' : 'text-success');
            document.getElementById('g_cuenta_ya').innerHTML = !ya ? '' : cambio
                ? '<i class="bi bi-arrow-left-right me-1"></i>' + (selC.value ? 'La salida (y su Ley Poblacional) pasa de ' + ya.replace(/[<>&"]/g, '') + ' a la cuenta elegida.' : 'Se quita la salida de ' + ya.replace(/[<>&"]/g, '') + ' (y su Ley Poblacional).')
                : '<i class="bi bi-bank me-1"></i>Salió de ' + ya.replace(/[<>&"]/g, '') + '. Si la cambiás, se mueve la salida.';
        }
        const av = document.getElementById('grpCuentaAviso');
        if (av) av.style.display = gc && document.getElementById('g_estado').value === 'pendiente' && m !== 'tarjeta' ? '' : 'none';
        // Info de anual
        const help = document.getElementById('frec_help');
        if (f === 'anual') {
            help.textContent = '⚠️ Se registrará un gasto único con frecuencia anual.';
            help.style.display = 'block';
        } else help.style.display = 'none';
    }
    document.getElementById('g_tipo').addEventListener('change', toggleCamposGasto);
    document.getElementById('g_frec').addEventListener('change', toggleCamposGasto);
    document.getElementById('g_metodo').addEventListener('change', toggleCamposGasto);
    document.getElementById('g_estado').addEventListener('change', toggleCamposGasto);
    document.getElementById('g_cuenta')?.addEventListener('change', toggleCamposGasto);

    // Cuando se selecciona un colaborador, auto-fill proveedor si está vacío
    document.getElementById('g_colab').addEventListener('change', function() {
        const prov = document.getElementById('g_prov');
        const nombre = this.selectedOptions[0]?.dataset.nombre || '';
        if (!prov.value && nombre) proveedorSelectValor(prov, nombre);
    });

    // «Cobrarlo a partir de» y «Avisar días antes» solo cuando se le cobra a un cliente
    function gsCobroAviso() {
        const sel = document.getElementById('g_cobrar');
        document.querySelectorAll('.g-cobro-aviso').forEach(x => x.classList.toggle('d-none', !(sel && sel.value)));
    }
    document.getElementById('g_cobrar')?.addEventListener('change', gsCobroAviso);

    // Si se cambia el día de pago aplicando a la serie, la fecha de este pago pasa a ese día del mismo mes
    document.getElementById('g_dia1').addEventListener('change', () => {
        if (!document.getElementById('g_serie1').checked) return;
        const f = document.getElementById('g_fecha').value, d = parseInt(document.getElementById('g_dia1').value, 10);
        if (!/^\d{4}-\d{2}-\d{2}$/.test(f) || !d) return;
        const [a, m] = f.split('-').map(Number), ult = new Date(a, m, 0).getDate();
        document.getElementById('g_fecha').value = f.slice(0, 8) + String(Math.min(d, ult)).padStart(2, '0');
    });
    function limpiarModalGasto() {
        const gcNu = document.getElementById('grpCuentaGasto');
        if (gcNu) { gcNu.dataset.ya = ''; gcNu.dataset.yaId = ''; document.getElementById('g_cuenta_editar').value = ''; }
        document.getElementById('formGasto').reset();
        document.getElementById('grpSerie').style.display = 'none';
        document.getElementById('g_id').value = '';
        document.getElementById('g_fecha').value = new Date().toISOString().slice(0, 10);
        document.getElementById('g_nat').disabled = false;
        document.getElementById('g_nat_info').classList.add('d-none');
        if (document.getElementById('g_cobrar')) document.getElementById('g_cobrar').value = '';   // el buscador se actualiza con el valor
        gsCobroAviso();
        gsLimpiarComp();
        // Reset comprobante actual section
        document.getElementById('gsCompActual').style.display = 'none';
        document.getElementById('gsZonaCompWrap').style.display = '';
        toggleCamposGasto();
    }
    document.getElementById('btnNuevoGasto').addEventListener('click', () => {
        document.getElementById('modalGastoTitulo').innerHTML =
            '<i class="bi bi-plus-circle-fill me-2"></i>Nuevo Gasto';
        limpiarModalGasto();
        new bootstrap.Modal(document.getElementById('modalGasto')).show();
    });
    document.getElementById('g_nat').addEventListener('change', toggleCamposGasto);
    // Desde Socios → «Registrar retiro»: el mismo formulario con «Retiro de socio» ya elegido (y el socio, si viene)
    (() => {
        const q = new URLSearchParams(location.search);
        if (q.get('nuevo') !== 'retiro') return;
        document.getElementById('btnNuevoGasto').click();
        document.getElementById('modalGastoTitulo').innerHTML = '<i class="bi bi-box-arrow-up me-2"></i>Registrar retiro de socio';
        document.getElementById('g_nat').value = 'retiro';
        if (q.get('socio') && document.getElementById('g_socio')) document.getElementById('g_socio').value = q.get('socio');
        toggleCamposGasto();
        history.replaceState(null, '', location.pathname);
    })();

    document.addEventListener('click', ev => {
        const btn = ev.target.closest('.btn-editar-gasto, .btn-duplicar-gasto');
        if (!btn) return;
        const dup = btn.classList.contains('btn-duplicar-gasto');
        (() => {
            const g = JSON.parse(btn.dataset.gasto);
            document.getElementById('modalGastoTitulo').innerHTML = dup
                ? '<i class="bi bi-copy me-2"></i>Duplicar gasto (nuevo)'
                : '<i class="bi bi-pencil-square me-2"></i>Editar Gasto';
            limpiarModalGasto();
            document.getElementById('g_id').value = g.id;
            document.getElementById('g_desc').value = g.descripcion || '';
            document.getElementById('g_tipo').value = g.tipo || 'variable';
            // Naturaleza: abonos a capital y compras de activos vienen de Activos y préstamos (no se cambian aquí)
            const nat = g.naturaleza || 'gasto', natSel = document.getElementById('g_nat'), natInfo = document.getElementById('g_nat_info');
            const fija = nat === 'capital' || nat === 'activo';
            natSel.value = fija ? 'gasto' : nat;
            if (document.getElementById('g_socio')) document.getElementById('g_socio').value = g.socio_id || '';
            natSel.disabled = fija;
            natInfo.classList.toggle('d-none', !fija);
            natInfo.textContent = fija ? (nat === 'capital' ? 'Abono a capital de un préstamo: no resta en resultados.' : 'Compra de un activo fijo: se reconoce con la depreciación.') : '';
            document.getElementById('g_tipo').dispatchEvent(new Event('change'));
            document.getElementById('g_frec').value = g.frecuencia || 'unico';
            document.getElementById('g_frec').dispatchEvent(new Event('change'));
            document.getElementById('g_monto').value = g.monto || '';
            document.getElementById('g_fecha').value = g.fecha || '';
            document.getElementById('g_estado').value = g.estado || 'pendiente';
            document.getElementById('g_cat').value = g.categoria_id || '';
            proveedorSelectValor(document.getElementById('g_prov'), g.proveedor || '');
            const gCobrar = document.getElementById('g_cobrar');
            if (gCobrar) gCobrar.value = g.cobrar_receptor_id || '';
            if (document.getElementById('g_cobrar_desde')) {
                document.getElementById('g_cobrar_desde').value = g.cobrar_desde || '';
                document.getElementById('g_cobrar_aviso').value = g.cobrar_aviso_dias ?? '';
            }
            gsCobroAviso();
            document.getElementById('g_notas').value = g.notas || '';
            document.getElementById('g_colab').value =
                ''; // Colaborador no guardado en gastos directamente (usa proveedor)
            const gcEd = document.getElementById('grpCuentaGasto');
            if (gcEd) { gcEd.dataset.ya = g.banco_salida_id ? (g.banco_salida || '') : ''; gcEd.dataset.yaId = g.banco_salida_id ? String(g.banco_salida_id) : '';
                document.getElementById('g_cuenta').value = gcEd.dataset.yaId; document.getElementById('g_cuenta_editar').value = gcEd.dataset.yaId ? '1' : ''; }
            document.getElementById('g_metodo').value = g.metodo_pago || 'efectivo';
            document.getElementById('g_metodo').dispatchEvent(new Event('change'));
            if (g.tarjeta_id) document.getElementById('g_tarjeta').value = g.tarjeta_id;
            // Comprobante actual
            if (g.archivo_adjunto) {
                const url = 'gasto_archivo?id=' + encodeURIComponent(g.id);
                gsMostrarActual(g.archivo_adjunto, g.archivo_nombre || g.archivo_adjunto, url);
            }
            document.getElementById('grpSerie').style.display = (!dup && g.gasto_grupo_id && g.frecuencia === 'mensual') ? '' : 'none';
            if (g.dia_pago) document.getElementById('g_dia1').value = g.dia_pago;
            if (g.dia_pago_2) document.getElementById('g_dia2').value = g.dia_pago_2;
            if (g.fecha_vencimiento) document.getElementById('g_venc').value = g.fecha_vencimiento;
            document.getElementById('g_ref').value = g.factura_ref || '';
            if (g.tipo === 'viaticos') {
                document.getElementById('g_vdest').value = g.viatico_destino || '';
                const sel = document.getElementById('g_vcolab');
                let found = false;
                for (let opt of sel.options) {
                    if (opt.value === (g.viatico_colaborador || '')) {
                        opt.selected = true;
                        found = true;
                        break;
                    }
                }
                if (!found) sel.value = '';
                document.getElementById('g_vmotivo').value = g.viatico_motivo || '';
                document.getElementById('g_vsalida').value = g.viatico_fecha_salida || '';
                document.getElementById('g_vregreso').value = g.viatico_fecha_regreso || '';
            }
            if (dup) {   // Duplicar: es un gasto nuevo con los mismos datos; fecha de hoy y sin referencia ni comprobante (se cambian monto y comprobante)
                document.getElementById('g_id').value = '';
                document.getElementById('g_fecha').value = new Date().toISOString().slice(0, 10);
                document.getElementById('g_ref').value = '';
                document.getElementById('g_estado').value = g.estado === 'pendiente' ? 'pendiente' : 'pagado';   // un gasto anulado se duplica como pagado
                const gcD = document.getElementById('grpCuentaGasto');
                if (gcD) { gcD.dataset.ya = ''; gcD.dataset.yaId = ''; document.getElementById('g_cuenta_editar').value = ''; document.getElementById('g_cuenta').value = g.banco_salida_id || ''; }
                document.getElementById('gsCompActual').style.display = 'none';
                document.getElementById('gsZonaCompWrap').style.display = '';
                document.getElementById('g_metodo').dispatchEvent(new Event('change'));
                toggleCamposGasto();
            }
            new bootstrap.Modal(document.getElementById('modalGasto')).show();
        })();
    });

    document.getElementById('btnGuardarGasto').addEventListener('click', async () => {
        // Comprobante nuevo en un gasto «Pendiente»: lo normal es que ya esté pagado, se pregunta
        const estSel = document.getElementById('g_estado');
        if (estSel.value === 'pendiente' && document.getElementById('gsArchivo').files.length) {
            const q = await Swal.fire({ icon: 'question', title: 'Adjuntaste un comprobante', html: 'El gasto está como <strong>Pendiente</strong>. ¿Ya está pagado?',
                showDenyButton: true, showCancelButton: true, confirmButtonText: 'Sí, ya está pagado', denyButtonText: 'No, sigue pendiente', cancelButtonText: 'Volver',
                confirmButtonColor: '#059669', denyButtonColor: '#64748b' });
            if (q.isDismissed) return;
            if (q.isConfirmed) {
                estSel.value = 'pagado'; toggleCamposGasto();
                const gc = document.getElementById('grpCuentaGasto');
                if (gc && gc.style.display !== 'none') {   // falta decir de qué cuenta salió: se revisa y se guarda
                    gc.scrollIntoView({ behavior: 'smooth', block: 'center' }); document.getElementById('g_cuenta')?.focus();
                    Swal.fire({ toast: true, position: 'top-end', icon: 'info', title: 'Marcado como pagado: revisá de qué cuenta salió y guardá.', timer: 3500, showConfirmButton: false });
                    return;
                }
            }
        }
        const isEdit = !!document.getElementById('g_id').value;
        const btn = document.getElementById('btnGuardarGasto');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Guardando…';
        const url = isEdit ? 'includes/gasto_actualizar.php' : 'includes/gasto_guardar.php';
        fetch(url, {
                method: 'POST',
                body: new FormData(document.getElementById('formGasto'))
            })
            .then(r => r.json()).then(d => {
                if (d.success) Swal.fire({
                    icon: 'success',
                    title: '¡Guardado!',
                    html: d.message,
                    timer: 1800,
                    showConfirmButton: false
                }).then(() => location.reload());
                else Swal.fire('Error', d.error || 'No se pudo guardar.', 'error');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i> Guardar Gasto';
            }).catch(() => {
                Swal.fire('Error', 'Error inesperado.', 'error');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i> Guardar Gasto';
            });
    });

    document.addEventListener('click', ev => {
        const btn = ev.target.closest('.btn-pagar-gasto');
        if (!btn) return;
        (() => {
            // Registrar el pago: fecha, método (tarjeta opcional) y comprobante opcional
            const hoy = new Date().toLocaleDateString('sv-SE'); // AAAA-MM-DD en hora local
            const tarjetas = <?= json_encode(array_map(fn($t) => ['id' => (int)$t['id'], 'txt' => trim(($t['banco'] ?? '') . ' ' . ($t['tipo'] ?? '') . ' ••' . ($t['ultimos_digitos'] ?? ''))], $tarjetas_gasto), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            const cuentasPago = <?= json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'txt' => $c['banco'] . ' ' . $c['numero'], 'pred' => !empty($c['predeterminada'])], $cuentas_pago), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
            const optsTarjeta = tarjetas.map(t => `<option value="${t.id}">${t.txt.replace(/[<>&"]/g, '')}</option>`).join('');
            Swal.fire({
                title: 'Registrar pago',
                html: `
                    <div class="text-start">
                        <label class="form-label mt-1" for="qp_fecha">Fecha de pago</label>
                        <input type="date" id="qp_fecha" class="form-control" value="${hoy}">
                        <label class="form-label mt-3" for="qp_metodo">Método de pago</label>
                        <select id="qp_metodo" class="form-select">
                            <option value="transferencia">Transferencia</option>
                            <option value="efectivo">Efectivo</option>
                            <option value="tarjeta">Tarjeta</option>
                            <option value="cheque">Cheque</option>
                            <option value="otro">Otro</option>
                        </select>
                        ${cuentasPago.length ? `<label class="form-label mt-3" for="qp_cuenta">Sale de la cuenta</label>
                        <select id="qp_cuenta" class="form-select"><option value="">— No registrar en banco —</option>${cuentasPago.map(c => `<option value="${c.id}"${c.pred ? ' selected' : ''}>${c.txt.replace(/[<>&"]/g, '')}</option>`).join('')}</select>` : ''}
                        <div id="qp_tarjeta_wrap" class="d-none">
                            <label class="form-label mt-3" for="qp_tarjeta">Tarjeta</label>
                            <select id="qp_tarjeta" class="form-select">
                                <option value="">— Sin especificar —</option>${optsTarjeta}
                            </select>
                        </div>
                        <label class="form-label mt-3" for="qp_archivo">Comprobante <span class="text-muted fw-normal">(opcional · JPG, PNG, WEBP o PDF · máx. 5 MB)</span></label>
                        ${btn.dataset.comp ? `<div id="qp_actual" class="d-flex align-items-center gap-2 flex-wrap border rounded p-2 mb-2 small bg-light">
                            <i class="bi bi-paperclip text-success"></i><a href="gasto_archivo?id=${encodeURIComponent(btn.dataset.id)}" target="_blank" class="text-truncate" style="max-width:220px">${btn.dataset.comp.replace(/[<>&"]/g, '')}</a>
                            <span class="ms-auto d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-primary" id="qp_reemplazar"><i class="bi bi-arrow-repeat"></i> Reemplazar</button>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="qp_quitar"><i class="bi bi-trash3"></i> Quitar</button></span></div>
                            <div id="qp_quitado" class="d-none small text-danger mb-2"><i class="bi bi-trash3"></i> Se quitará el comprobante. <a href="#" id="qp_deshacer">Deshacer</a></div>` : ''}
                        <input type="file" id="qp_archivo" class="form-control${btn.dataset.comp ? ' d-none' : ''}" accept=".jpg,.jpeg,.png,.webp,.pdf">
                    </div>`,
                showCancelButton: true,
                confirmButtonColor: '#059669',
                confirmButtonText: 'Marcar pagado',
                cancelButtonText: 'Cancelar',
                focusConfirm: false,
                didOpen: () => {
                    // Ya tiene comprobante: se ve, y se puede reemplazar o quitar
                    const act = document.getElementById('qp_actual'), inpA = document.getElementById('qp_archivo'), quitado = document.getElementById('qp_quitado');
                    if (act) {
                        document.getElementById('qp_reemplazar').addEventListener('click', () => { inpA.classList.remove('d-none'); inpA.click(); });
                        document.getElementById('qp_quitar').addEventListener('click', () => { act.classList.add('d-none'); quitado.classList.remove('d-none'); inpA.classList.remove('d-none'); inpA.value = ''; });
                        document.getElementById('qp_deshacer').addEventListener('click', e => { e.preventDefault(); act.classList.remove('d-none'); quitado.classList.add('d-none'); inpA.classList.add('d-none'); inpA.value = ''; });
                    }
                    const met = document.getElementById('qp_metodo');
                    met.addEventListener('change', () =>
                        document.getElementById('qp_tarjeta_wrap').classList.toggle('d-none', met.value !== 'tarjeta'));
                },
                preConfirm: () => {
                    const fecha = document.getElementById('qp_fecha').value;
                    const arch = document.getElementById('qp_archivo').files[0];
                    if (!fecha) return Swal.showValidationMessage('Indica la fecha de pago.');
                    if (arch && arch.size > 5 * 1024 * 1024) return Swal.showValidationMessage('El comprobante supera 5 MB.');
                    const fd = new FormData();
                    fd.append('gasto_id', btn.dataset.id);
                    fd.append('fecha', fecha);
                    fd.append('metodo_pago', document.getElementById('qp_metodo').value);
                    fd.append('tarjeta_id', document.getElementById('qp_tarjeta').value);
                    if (document.getElementById('qp_cuenta')) fd.append('cuenta_id', document.getElementById('qp_cuenta').value);
                    if (arch) fd.append('archivo_adjunto', arch);
                    else if (document.getElementById('qp_quitado') && !document.getElementById('qp_quitado').classList.contains('d-none')) fd.append('quitar_comprobante', '1');
                    return fetch('includes/gasto_marcar_pagado.php', {
                        method: 'POST',
                        body: fd
                    }).then(r => r.json()).then(d => {
                        if (!d.success) throw new Error(d.error || 'No se pudo registrar el pago.');
                        return d;
                    }).catch(err => Swal.showValidationMessage(err.message));
                }
            }).then(r => {
                if (!r.isConfirmed) return;
                // Si era recurrente, avisar que se programó el siguiente período
                if (r.value && r.value.siguiente) {
                    Swal.fire('Pago registrado', r.value.message, 'success').then(() => location.reload());
                } else {
                    location.reload();
                }
            });
        })();
    });
    document.addEventListener('click', ev => {
        const btn = ev.target.closest('.btn-anular-gasto');
        if (!btn) return;
        (() => {
            Swal.fire({
                title: '¿Anular este gasto?',
                html: `<strong>${btn.dataset.desc}</strong>`,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'Sí, anular',
                cancelButtonText: 'No',
                reverseButtons: true
            }).then(r => {
                if (!r.isConfirmed) return;
                const fd = new FormData();
                fd.append('id', btn.dataset.id);
                fd.append('accion', 'anular');
                fetch('includes/gasto_eliminar.php', {
                    method: 'POST',
                    body: fd
                }).then(r => r.json()).then(d => {
                    if (d.success) location.reload();
                    else Swal.fire('Error', d.error, 'error');
                });
            });
        })();
    });
    document.addEventListener('click', ev => {
        const btn = ev.target.closest('.btn-eliminar-gasto');
        if (!btn) return;
        (() => {
            Swal.fire({
                title: '¿Eliminar definitivamente?',
                html: `<strong>${btn.dataset.desc}</strong>`,
                icon: 'error',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'Sí, eliminar',
                cancelButtonText: 'No',
                reverseButtons: true
            }).then(r => {
                if (!r.isConfirmed) return;
                const fd = new FormData();
                fd.append('id', btn.dataset.id);
                fd.append('accion', 'eliminar');
                fetch('includes/gasto_eliminar.php', {
                    method: 'POST',
                    body: fd
                }).then(r => r.json()).then(d => {
                    if (d.success) location.reload();
                    else Swal.fire('Error', d.error, 'error');
                });
            });
        })();
    });


    /* ══ SELECCIÓN Y EXPORTACIÓN (ZIP con Excel, comprobantes y bouchers; o solo Excel) ══ */
    (() => {
        const puedeBouchers = <?= permisoPuede($pdo, 'bouchers') ? 'true' : 'false' ?>;
        const $bar = document.getElementById('gsExport'), $txt = document.getElementById('gsExportTxt'), $limpiar = document.getElementById('gsExpLimpiar');
        const L = n => 'L ' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const marcadas = () => Array.from(document.querySelectorAll('#gsBody .gs-check:checked')).map(c => c.closest('tr'));
        // Con casillas: esas. Sin casillas: todos los que deja ver el filtro (todas las páginas).
        const objetivo = () => { const m = marcadas(); return m.length ? m : gsTabla.filtrados(); };
        const suma = rows => rows.reduce((t, r) => t + (r.dataset.estado === 'anulado' ? 0 : +r.dataset.monto || 0), 0);
        const pintar = () => {
            const m = marcadas(), f = gsTabla.filtrados();
            document.querySelectorAll('#gsBody tr[data-id]').forEach(r => r.classList.toggle('gs-marcada', !!r.querySelector('.gs-check:checked')));
            $bar.classList.toggle('activo', m.length > 0);
            $limpiar.classList.toggle('d-none', !m.length);
            $txt.textContent = m.length
                ? `${m.length} gasto${m.length !== 1 ? 's' : ''} seleccionado${m.length !== 1 ? 's' : ''} · ${L(suma(m))}`
                : `Sin selección: se exportan los ${f.length} gasto${f.length !== 1 ? 's' : ''} del filtro · ${L(suma(f))}`;
            const t = document.getElementById('gsSelTodos');
            if (t) { const enF = f.filter(r => r.querySelector('.gs-check:checked')).length; t.checked = f.length > 0 && enF === f.length; t.indeterminate = enF > 0 && enF < f.length; }
        };
        document.addEventListener('change', e => {
            if (e.target.matches('#gsBody .gs-check')) pintar();
            if (e.target.id === 'gsSelTodos') { gsTabla.filtrados().forEach(r => { const c = r.querySelector('.gs-check'); if (c) c.checked = e.target.checked; }); pintar(); }
        });
        $limpiar.addEventListener('click', () => { document.querySelectorAll('#gsBody .gs-check:checked').forEach(c => c.checked = false); pintar(); });
        // Repintar cuando cambia la búsqueda, los filtros o se traen datos de otro período
        ['gsSearch', 'gsFiltroTipo', 'gsFiltroEstado'].forEach(id => document.getElementById(id)?.addEventListener(id === 'gsSearch' ? 'input' : 'change', () => setTimeout(pintar, 220)));
        new MutationObserver(() => pintar()).observe(document.getElementById('gsZonaTabla').parentNode, { childList: true });
        document.getElementById('gsExpXlsx').addEventListener('click', () => {
            const ids = objetivo().map(r => r.dataset.id);
            if (!ids.length) return Swal.fire('Sin gastos', 'No hay gastos para exportar con este filtro.', 'info');
            location.href = 'gastos_exportar.php?xlsx=' + ids.join(',');
        });
        document.getElementById('gsExpZip').addEventListener('click', async () => {
            const rows = objetivo(), ids = rows.map(r => r.dataset.id);
            if (!ids.length) return Swal.fire('Sin gastos', 'No hay gastos para exportar con este filtro.', 'info');
            const conComp = rows.filter(r => r.dataset.comp === '1').length, pagados = rows.filter(r => r.dataset.estado === 'pagado').length;
            const r = await Swal.fire({
                title: `Descargar ${ids.length} gasto${ids.length !== 1 ? 's' : ''} en ZIP`,
                html: `<div class="text-start small">
                        <div class="mb-2"><i class="bi bi-check2 text-success me-1"></i>Excel con el detalle y el total (${L(suma(rows))})</div>
                        <div class="mb-2"><i class="bi bi-check2 text-success me-1"></i>Comprobantes adjuntos: <strong>${conComp}</strong> de ${ids.length}</div>
                        ${puedeBouchers ? `<div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="gsExpBouchers" ${pagados ? '' : 'disabled'}>
                            <label class="form-check-label" for="gsExpBouchers">Incluir también los bouchers en PDF (${pagados} pagado${pagados !== 1 ? 's' : ''}; tarda un poco más)</label></div>` : ''}
                       </div>`,
                showCancelButton: true, confirmButtonText: '<i class="bi bi-download me-1"></i>Descargar', cancelButtonText: 'Cancelar',
                preConfirm: () => ({ bouchers: !!document.getElementById('gsExpBouchers')?.checked }),
            });
            if (r.isConfirmed) gastosExportarZip(ids, r.value.bouchers);
        });
        pintar();
    })();

    /* ══ FILTROS SIN RECARGAR: al cambiar un select se traen los datos y se actualiza la tabla ══ */
    (() => {
        const form = document.getElementById('gsFiltros');
        if (!form) return;
        let pedido = 0;
        const zonas = ['gsZonaHead', 'gsZonaKpi', 'gsZonaTabla'];
        const actualizar = async () => {
            const qs = new URLSearchParams(new FormData(form)).toString();
            const url = location.pathname + (qs ? '?' + qs : '');
            const yo = ++pedido;
            zonas.forEach(z => document.getElementById(z)?.style.setProperty('opacity', '.5'));
            try {
                const r = await fetch(url, { credentials: 'same-origin' });
                if (!r.ok) throw new Error('HTTP ' + r.status);
                const doc = new DOMParser().parseFromString(await r.text(), 'text/html');
                if (yo !== pedido) return;   // llegó otra respuesta más nueva
                zonas.forEach(z => { const n = doc.getElementById(z), v = document.getElementById(z); if (n && v) v.replaceWith(n); });
                history.replaceState(null, '', url);
                gsTabla.recargar();
            } catch (e) {
                location.href = url;   // si algo falla, se carga la página normal
            } finally {
                zonas.forEach(z => document.getElementById(z)?.style.removeProperty('opacity'));
            }
        };
        form.querySelectorAll('select, input').forEach(el => el.addEventListener('change', actualizar));
        form.addEventListener('submit', e => { e.preventDefault(); actualizar(); });
    })();
</script>

<script src="../../clientes/js/gastos-exportar.js?v=<?= @filemtime(__DIR__ . '/../js/gastos-exportar.js') ?>"></script>
<script src="../../clientes/js/nomina-pago.js?v=<?= @filemtime(__DIR__ . '/../js/nomina-pago.js') ?>"></script>
<?php require_once '../../includes/templates/footer.php'; ?>