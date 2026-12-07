<?php
$titulo = 'Nueva Factura';
require_once '../../includes/db.php';
require_once '../../includes/session.php';
require_once '../../includes/functions.php';
require_once '../../includes/moneda_factura.php';

$usuario_id = $_SESSION['usuario_id'];
// Cliente activo: el del usuario, o el seleccionado si es superadmin
$cliente_id = (int)(USUARIO_ROL === 'superadmin' ? ($_SESSION['cliente_seleccionado'] ?? 0) : CLIENTE_ID);
$_SESSION['cliente_id'] = $cliente_id;

$establecimiento_activo = $_SESSION['establecimiento_activo'] ?? null;
$nombre_establecimiento = 'No asignado';
if ($establecimiento_activo) {
    $st = $pdo->prepare("SELECT nombre FROM establecimientos WHERE establecimiento_id = ?");
    $st->execute([$establecimiento_activo]);
    $nombre_establecimiento = $st->fetchColumn() ?: 'No asignado';
}

$get_receptor_id  = (int)($_GET['receptor_id']  ?? 0);
$get_producto_id  = (int)($_GET['producto_id']  ?? 0);
$get_monto        = (float)($_GET['monto']       ?? 0);
$get_contrato_id  = (int)($_GET['contrato_id']  ?? 0);

// Desde una cotización («Convertir en factura»): mismo cliente y mismas líneas
$cotizacion = null;
$cotizacion_items = [];
if ((int)($_GET['cotizacion_id'] ?? 0)) {
    require_once '../../includes/cotizaciones.php';
    try {
        if (cotizacionesDisponible($pdo)) {
            $cotizacion = cotizacionObtener($pdo, (int)$cliente_id, (int)$_GET['cotizacion_id']);
            if ($cotizacion['estado'] === 'facturada') $cotizacion = null;
            else {
                $get_receptor_id = (int)$cotizacion['receptor_id'];
                // En la factura sale «PRODUCTO - detalle»: la descripción de la cotización solo va si es distinta del nombre del producto
                $stN = $pdo->prepare("SELECT nombre FROM productos_clientes WHERE id = ?");
                $cotizacion_items = array_map(function ($i) use ($stN) {
                    $stN->execute([(int)$i['producto_id']]);
                    $nom = (string)$stN->fetchColumn();
                    $desc = mb_strtolower(trim($i['descripcion'])) === mb_strtolower(trim($nom)) ? '' : $i['descripcion'];
                    return ['producto_id' => (int)$i['producto_id'], 'cantidad' => (float)$i['cantidad'], 'precio' => (float)$i['precio'],
                        'detalles' => trim(implode("\n", array_filter([$desc, (string)$i['detalle']])))];
                }, cotizacionItems($pdo, (int)$cotizacion['id']));
            }
        }
    } catch (Throwable $e) {
        $cotizacion = null;
    }
}

// Moneda de los precios: la de la cotización (en dólares, con la tasa del día)
$mfMoneda = ($cotizacion['moneda'] ?? 'HNL') === 'USD' ? 'USD' : 'HNL';
$mfTasa = facturaTasaSugerida($pdo, (int)$cliente_id);
$mfLabel = 'fv-form-label';

/* ── Clientes factura ───────────────────────────────────────────────────── */
$stmtClientes = $pdo->prepare("SELECT id, nombre, nombre_comercial FROM clientes_factura WHERE cliente_id = ? ORDER BY nombre ASC");
$stmtClientes->execute([$cliente_id]);
$clientes = $stmtClientes->fetchAll();

/* ── CAI activos ────────────────────────────────────────────────────────── */
$stmtCai = $pdo->prepare("SELECT id, cai, rango_inicio, rango_fin, correlativo_actual, fecha_limite
    FROM cai_rangos WHERE cliente_id = ? AND fecha_limite >= CURDATE() ORDER BY fecha_creacion ASC");
$stmtCai->execute([$cliente_id]);
$cais = $stmtCai->fetchAll();
// Fecha de emisión: la última factura de cada CAI, para revisar el orden si se elige otra fecha
require_once '../../includes/factura_fechas.php';
$ultimaPorCai = facturaUltimaPorCai($pdo, (int)$cliente_id);
// Estado del CAI: si no hay números o venció, no se puede emitir
require_once '../../includes/cai_estado.php';
$caiAlerta = caiAlerta($pdo, (int)$cliente_id, (int)($_SESSION['establecimiento_activo'] ?? 0));

/* ── Si viene con receptor: pre-cargar productos y contratos ───────────── */
$productos_iniciales = [];
$contratos_iniciales = [];

if ($get_receptor_id) {
    $stmtProd = $pdo->prepare("SELECT p.id, p.nombre,
        COALESCE((SELECT precio_especial FROM precios_especiales WHERE producto_id=p.id AND cliente_id=p.cliente_id LIMIT 1), p.precio) AS precio,
        p.tipo_isv FROM productos_clientes p WHERE p.cliente_id=? ORDER BY p.nombre ASC");
    $stmtProd->execute([$cliente_id]);
    $productos_iniciales = $stmtProd->fetchAll(PDO::FETCH_ASSOC);

}
// Contratos que se pueden facturar: misma lista y mismo texto que en Editar factura (incluye los rotativos)
require_once '../../includes/factura_contrato.php';
$contratosFactura = array_values(array_filter(facturaContratosDisponibles($pdo, (int)$cliente_id), fn($c) => $c['estado'] === 'activo'));
if ($get_receptor_id)
    $contratos_iniciales = array_values(array_filter($contratosFactura, fn($c) => in_array($get_receptor_id, $c['receptores'], true)));

// Plan de pagos de esos contratos: al elegir uno se ve cuánto va pagado y qué pago cubre esta factura
require_once '../../includes/contrato_plan.php';
$planesFactura = [];
foreach ($contratosFactura as $c) {
    $ls = planLineas($pdo, (int)$cliente_id, (int)$c['id']);
    if (!$ls) continue;
    $res = planResumen($ls);
    // «Con factura»: la línea ya tiene su factura (directa o por el anticipo aplicado). Un anticipo sin factura no cuenta
    $conFactura = array_filter($ls, fn($l) => $l['vinculado'] && ($l['factura_id'] || $l['anticipo_factura_id']));
    $planesFactura[$c['id']] = ['total' => $res['total'], 'pagado' => $res['cobrado'], 'facturado' => $res['facturado'], 'hayFactura' => (bool)$conFactura,
        'lineas' => array_map(fn($l) => ['id' => (int)$l['id'], 'concepto' => $l['concepto'], 'fecha' => $l['fecha'], 'monto' => (float)$l['monto'], 'total' => (float)$l['total'],
            'estado' => $l['estado'], 'cobro' => $l['cobro'], 'vinculado' => $l['vinculado']], $ls)];
}

// Gastos pagados por la empresa que se le cobran al cliente (p. ej. su hosting): aviso al elegir el cliente
require_once '../../includes/gastos_cobrar.php';
$gastosCobrar = [];
// Empresas de un mismo contrato rotativo (p. ej. las 3 de Texaco): el aviso sale al facturar a cualquiera de ellas
$gruposGc = gastosGruposReceptores($pdo, (int)$cliente_id);
foreach (gastosPorCobrar($pdo, (int)$cliente_id) as $gc) {
    $fila = ['id' => (int)$gc['id'], 'fecha' => $gc['fecha'], 'descripcion' => $gc['descripcion'] . (count($gruposGc[(int)$gc['cobrar_receptor_id']] ?? []) > 1 ? ' · a nombre de ' . $gc['cliente'] : ''), 'monto' => (float)$gc['monto'],
        'pct' => $gc['comision_pct'] !== null ? (float)$gc['comision_pct'] : null, 'precio' => $gc['comision_pct'] !== null ? round((float)$gc['monto'] * (1 + (float)$gc['comision_pct'] / 100), 2) : null];
    foreach ($gruposGc[(int)$gc['cobrar_receptor_id']] ?? [(int)$gc['cobrar_receptor_id']] as $rid) $gastosCobrar[$rid][] = $fila;
}
// Gastos operativos que aún no se aprueban (no se pueden cobrar todavía): solo aviso
require_once '../../includes/gastos_operativos.php';
$gastosOpPend = gastosOpPendientesPorCliente($pdo, (int)$cliente_id, $gruposGc);
require_once '../../includes/templates/header.php';
?>


<style>
    :root {
        --navy: #1e40af;
        --navy-dark: #1e3a8a;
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

    .fv-page {
        padding: 1.5rem 0 3rem;
    }

    .fv-header {
        background: linear-gradient(135deg, #1e40af 0%, #1e3a8a 100%);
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

    .fv-header::before {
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

    .fv-header::after {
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

    .fv-card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: var(--radius);
        box-shadow: var(--shadow-sm);
        margin-bottom: 1.25rem;
        overflow: hidden;
    }

    .fv-card-header {
        padding: .9rem 1.4rem;
        border-bottom: 1px solid var(--border);
        background: var(--surface-2);
        display: flex;
        align-items: center;
        gap: .6rem;
        font-weight: 700;
        font-size: .92rem;
    }

    .fv-card-body {
        padding: 1.25rem 1.4rem;
    }

    .producto-item {
        background: var(--surface-2);
        border: 1px solid var(--border);
        border-radius: var(--radius-sm);
        padding: 1rem;
        margin-bottom: .85rem;
        transition: box-shadow var(--tr);
    }

    .producto-item:hover {
        box-shadow: var(--shadow-sm);
    }

    .totales-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        padding: .45rem 0;
        border-bottom: 1px solid var(--border);
        font-size: .88rem;
    }

    .totales-row:last-child {
        border-bottom: none;
    }

    .totales-row.total-final {
        font-size: 1.05rem;
        font-weight: 700;
        color: var(--navy);
        padding-top: .7rem;
        margin-top: .3rem;
        border-top: 2px solid var(--navy);
    }

    .totales-label {
        color: var(--text-muted);
        font-weight: 500;
    }

    .totales-val {
        font-weight: 700;
        color: var(--text-main);
    }

    .btn-guardar {
        display: inline-flex;
        align-items: center;
        gap: .5rem;
        padding: .7rem 2rem;
        background: var(--navy);
        color: #fff;
        border: none;
        border-radius: var(--radius-sm);
        font-size: .95rem;
        font-weight: 700;
        cursor: pointer;
        box-shadow: 0 2px 10px rgba(30, 64, 175, .35);
        transition: background var(--tr), transform var(--tr);
    }

    .btn-guardar:hover {
        background: var(--navy-dark);
        transform: translateY(-1px);
    }

    .btn-guardar:disabled {
        opacity: .65;
        cursor: not-allowed;
        transform: none;
    }

    .fv-form-label {
        font-size: .78rem;
        font-weight: 600;
        color: var(--text-muted);
        text-transform: uppercase;
        letter-spacing: .04em;
        margin-bottom: .35rem;
        display: block;
    }

    .precio-sugerido {
        font-size: .75rem;
        color: #64748b;
        margin-top: 3px;
    }

    .exo-panel {
        background: #fffbeb;
        border: 1.5px solid #fde68a;
        border-radius: var(--radius-sm);
        padding: 1rem;
        margin-top: .5rem;
    }
</style>

<div class="fv-page container-xxl">

    <!-- Header -->
    <div class="fv-header">
        <div>
            <div class="d-flex align-items-center gap-2 mb-1">
                <a href="lista_facturas" class="btn btn-sm btn-outline-light"
                    style="color:#fff;border-color:rgba(255,255,255,.6);background:rgba(255,255,255,.08)">
                    <i class="bi bi-arrow-left me-1"></i>Volver
                </a>
            </div>
            <h4 style="font-size:1.35rem;font-weight:700;margin:0"><i class="bi bi-file-earmark-plus me-2"></i>Nueva
                Factura</h4>
            <p style="font-size:.82rem;opacity:.8;margin:.25rem 0 0">Elige el rango CAI y el cliente, agrega los productos y emite.</p>
        </div>
    </div>

    <?php $caiAlertaClase = ''; require '../../includes/templates/cai_alerta.php'; ?>
    <form id="formFactura" action="guardar_factura" method="POST">
        <?php if ((int)($_GET['plan_linea'] ?? 0)): ?><input type="hidden" name="plan_linea" value="<?= (int)$_GET['plan_linea'] ?>" id="planLineaUrl"><?php endif; ?>
        <input type="hidden" name="establecimiento_id"
            value="<?= htmlspecialchars($_SESSION['establecimiento_activo'] ?? '') ?>">
        <input type="hidden" name="estado" value="emitida">
        <?php if ($cotizacion): ?><input type="hidden" name="cotizacion_id" value="<?= (int)$cotizacion['id'] ?>">
            <div class="alert alert-info"><i class="bi bi-file-earmark-text me-1"></i> Factura de la cotización <strong><?= htmlspecialchars($cotizacion['numero']) ?></strong> (<?= monedaFmt($cotizacion['total'], $mfMoneda) ?>): ya trae el cliente y las líneas. Revisa y elige el CAI. Al guardar, la cotización queda como facturada.</div>
        <?php endif; ?>
        <input type="hidden" name="fecha_manual" id="fechaManual" value="0">

        <div class="row g-4">
            <div class="col-lg-8">

                <!-- CAI -->
                <div class="fv-card">
                    <div class="fv-card-header"><i class="bi bi-key-fill text-primary"></i>Autorización (CAI)</div>
                    <div class="fv-card-body">
                        <select name="cai_rango_id" id="cai_rango_id" class="form-select" required>
                            <option value="">— Seleccione un CAI activo —</option>
                            <?php foreach ($cais as $cai):
                                $total     = $cai['rango_fin'] - $cai['rango_inicio'] + 1;
                                $restantes = $total - (int)$cai['correlativo_actual'];
                            ?>
                                <option value="<?= $cai['id'] ?>" <?= $restantes <= 0 ? 'disabled' : '' ?>>
                                    <?= $restantes <= 0 ? '(AGOTADO) ' : '' ?><?= htmlspecialchars($cai['cai']) ?> &nbsp;|&nbsp;
                                    Rango: <?= $cai['rango_inicio'] ?>–<?= $cai['rango_fin'] ?> &nbsp;|&nbsp;
                                    <?= $restantes ?> restantes &nbsp;|&nbsp;
                                    Válido hasta: <?= $cai['fecha_limite'] ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Cliente y Contrato -->
                <div class="fv-card">
                    <div class="fv-card-header"><i class="bi bi-person-fill text-primary"></i>Cliente y Contrato</div>
                    <div class="fv-card-body">
                        <div class="row g-3">
                            <div class="col-12">
                                <label class="fv-form-label">Cliente (Receptor) <span
                                        class="text-danger">*</span></label>
                                <select name="receptor_id" id="receptor_id" class="form-select" required data-buscar>
                                    <option value="">— Seleccione un cliente —</option>
                                    <?php foreach ($clientes as $cl): ?>
                                        <option value="<?= $cl['id'] ?>"
                                            <?= $cl['id'] == $get_receptor_id ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($cl['nombre']) ?><?= !empty($cl['nombre_comercial']) ? ' · ' . htmlspecialchars($cl['nombre_comercial']) : '' ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12" id="bloqueContrato"
                                style="<?= empty($contratos_iniciales) ? 'display:none' : '' ?>">
                                <label class="fv-form-label">Contrato asociado <span
                                        class="badge bg-light text-secondary border ms-1 fw-normal"
                                        style="text-transform:none;letter-spacing:0">Opcional</span></label>
                                <select name="contrato_id" id="contrato_id" class="form-select" data-buscar>
                                    <option value="">— Sin contrato (factura directa) —</option>
                                    <?php foreach ($contratos_iniciales as $ct): ?>
                                        <option value="<?= $ct['id'] ?>" data-monto="<?= $ct['montos'][$get_receptor_id] ?? 0 ?>"
                                            <?= $ct['id'] == $get_contrato_id ? 'selected' : '' ?>><?= htmlspecialchars($ct['etiquetas'][$get_receptor_id]) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">Selecciona el contrato al que corresponde o «Sin contrato». Asociarla facilita el seguimiento mensual desde Contratos.</div>
                                <div id="bloquePlan" class="border rounded p-3 mt-2 small" style="background:#f8fafc" hidden></div>
                                <div class="row g-2 mt-1" id="bloquePeriodo" hidden>
                                    <div class="col-7 col-md-5"><label class="fv-form-label">Mes que cubre</label>
                                        <select name="periodo_mes" id="periodoMes" class="form-select">
                                            <option value="">— Sin período —</option>
                                            <?php foreach ([1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'] as $__n => $__m): ?><option value="<?= $__n ?>"><?= $__m ?></option><?php endforeach; ?>
                                        </select></div>
                                    <div class="col-5 col-md-3"><label class="fv-form-label">Año</label>
                                        <select name="periodo_anio" id="periodoAnio" class="form-select">
                                            <?php for ($__y = (int)date('Y') - 1; $__y <= (int)date('Y') + 1; $__y++): ?><option value="<?= $__y ?>" <?= $__y === (int)date('Y') ? 'selected' : '' ?>><?= $__y ?></option><?php endfor; ?>
                                        </select></div>
                                    <div class="col-12 form-text mt-0" id="periodoAyuda"></div>
                                </div>
                            </div>
                            <?php $pgCid = (int)$cliente_id; $pgActual = null; $pgDefecto = true; $pgLabel = 'fv-form-label'; $pgSelect = 'form-select'; $pgReceptor = 'receptor_id'; require '../../includes/templates/programa_campo.php'; ?>
                            <script>
                                // El contrato trae su programa (PROGRESE o directo)
                                document.getElementById('contrato_id').addEventListener('change', function () {
                                    const ct = (<?= json_encode(array_column($contratosFactura, 'programa_id', 'id')) ?>)[this.value];
                                    if (this.value && window.ProgramaElegir) ProgramaElegir(ct || null);
                                });
                            </script>
                            <div class="col-12 d-none" id="bloqueGastosCobrar">
                                <div class="alert alert-warning mb-0 py-2 small">
                                    <div class="fw-semibold mb-1"><i class="bi bi-arrow-repeat me-1"></i>Gastos pendientes de cobrarle a este cliente</div>
                                    <div id="listaGastosCobrar"></div>
                                    <div class="text-muted mt-1" id="gcAyuda">Al marcarlo se agrega su línea al detalle (revisa producto y precio); al guardar queda como cobrado en esta factura.</div>
                                    <div class="mt-1" id="gcOperativos"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Productos -->
                <div class="fv-card">
                    <div class="fv-card-header d-flex justify-content-between align-items-center">
                        <span><i class="bi bi-cart3 text-primary me-2"></i>Detalle de Servicios</span>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="agregar-producto">
                            <i class="bi bi-plus-circle me-1"></i>Agregar línea
                        </button>
                    </div>
                    <div class="fv-card-body">
                        <div id="productos-container">
                            <div class="producto-item">
                                <div class="row g-2 align-items-end">
                                    <div class="col-md-5">
                                        <label class="fv-form-label">Producto / Servicio</label>
                                        <select name="productos[0][id]" class="form-select" required data-buscar>
                                            <option value="">— Seleccionar —</option>
                                            <?php foreach ($productos_iniciales as $prod):
                                                $precio = (float)$prod['precio'];
                                            ?>
                                                <option value="<?= $prod['id'] ?>" data-precio="<?= $precio ?>"
                                                    data-isv="<?= $prod['tipo_isv'] ?>"
                                                    <?= $prod['id'] == $get_producto_id ? 'selected' : '' ?>>
                                                    <?= htmlspecialchars($prod['nombre']) ?><?php if ($precio > 0): ?> —
                                                    L<?= number_format($precio, 2) ?><?php endif; ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-2">
                                        <label class="fv-form-label">Cantidad</label>
                                        <input type="number" name="productos[0][cantidad]" class="form-control" min="1"
                                            value="1" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="fv-form-label">Precio unitario (<span class="mf-sim"><?= $mfMoneda === 'USD' ? 'USD' : 'L' ?></span>)</label>
                                        <input type="number" step="0.01" name="productos[0][precio]"
                                            class="form-control precio-unitario"
                                            value="<?= $get_monto > 0 ? number_format($get_monto, 2, '.', '') : '' ?>"
                                            required>
                                    </div>
                                    <div class="col-md-2 d-flex align-items-end">
                                        <button type="button"
                                            class="btn btn-outline-danger btn-sm w-100 remove-producto"><i
                                                class="bi bi-trash3"></i></button>
                                    </div>
                                    <div class="col-12 mt-1">
                                        <textarea name="productos[0][detalles]" class="form-control form-control-sm"
                                            rows="1" placeholder="Descripción / mes de servicio (opcional)"></textarea>
                                    </div>
                                    <div class="col-12"><small class="precio-sugerido"></small></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Condiciones -->
                <div class="fv-card">
                    <div class="fv-card-header"><i class="bi bi-sliders text-secondary me-1"></i>Condiciones de Pago
                    </div>
                    <div class="fv-card-body">
                        <div class="row g-3 align-items-center">
                            <div class="col-md-4">
                                <label class="fv-form-label">Fecha de emisión</label>
                                <input type="datetime-local" name="fecha_emision" id="fechaEmision" class="form-control" value="<?= date('Y-m-d\TH:i') ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="fv-form-label">Condición</label>
                                <select name="condicion_pago" class="form-select" required>
                                    <option value="Credito" selected>Crédito</option>
                                    <option value="Contado">Contado</option>
                                </select>
                            </div>
                            <div class="col-md-4 d-flex align-items-end pb-1">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="exonerado" id="exonerado">
                                    <label class="form-check-label fw-semibold" for="exonerado">Factura
                                        exonerada</label>
                                </div>
                            </div>
                            <?php if (facturaMonedaDisponible($pdo)) require '../../includes/templates/moneda_factura.php'; ?>
                        </div>
                        <div id="campos-exoneracion" class="exo-panel mt-3" style="display:none">
                            <div class="row g-3">
                                <div class="col-md-4"><label class="fv-form-label">Orden de compra exenta</label><input
                                        type="text" name="orden_compra_exenta" class="form-control"></div>
                                <div class="col-md-4"><label class="fv-form-label">Constancia de
                                        exoneración</label><input type="text" name="constancia_exoneracion"
                                        class="form-control"></div>
                                <div class="col-md-4"><label class="fv-form-label">Registro SAG</label><input
                                        type="text" name="registro_sag" class="form-control"></div>
                            </div>
                        </div>
                    </div>
                </div>

                <?php $cmCid = (int)$cliente_id; $cmActual = null; $cmCard = 'fv-card'; $cmLabel = 'fv-form-label'; require '../../includes/templates/comision_campo.php'; ?>
            </div><!-- /col-lg-8 -->

            <!-- Totales sidebar -->
            <div class="col-lg-4">
                <div class="fv-card" style="position:sticky;top:calc(var(--app-topbar-h) + 1rem);">
                    <div class="fv-card-header"><i class="bi bi-receipt text-success me-1"></i>Resumen de Totales</div>
                    <div class="fv-card-body">
                        <div class="totales-row"><span class="totales-label">Subtotal</span><span class="totales-val"
                                id="subtotal">L 0.00</span></div>
                        <div class="totales-row"><span class="totales-label">Importe Gravado 15%</span><span
                                class="totales-val" id="importe_gravado_15">L 0.00</span></div>
                        <div class="totales-row"><span class="totales-label">Importe Gravado 18%</span><span
                                class="totales-val" id="importe_gravado_18">L 0.00</span></div>
                        <div class="totales-row"><span class="totales-label">ISV 15%</span><span class="totales-val"
                                id="isv_15">L 0.00</span></div>
                        <div class="totales-row"><span class="totales-label">ISV 18%</span><span class="totales-val"
                                id="isv_18">L 0.00</span></div>
                        <div class="totales-row total-final"><span class="totales-label"
                                style="color:var(--navy)">TOTAL</span><span class="totales-val fs-5" id="total_final"
                                style="color:var(--navy)">L 0.00</span></div>
                        <div class="mt-3 p-2 rounded-2"
                            style="background:#eff6ff;border:1px solid #bfdbfe;font-size:.78rem;color:#1e40af;font-style:italic;"
                            id="total_letras">—</div>
                        <div class="totales-row mt-2 mf-usd" <?= $mfMoneda !== 'USD' ? 'hidden' : '' ?>><span class="totales-label">Total en dólares</span><span class="totales-val" id="mfTotalUsd">$ 0.00</span></div>

                        <!-- Campos ocultos para el POST -->
                        <input type="hidden" name="subtotal" id="h_subtotal">
                        <input type="hidden" name="importe_gravado_15" id="h_ig15">
                        <input type="hidden" name="importe_gravado_18" id="h_ig18">
                        <input type="hidden" name="isv_15" id="h_isv15">
                        <input type="hidden" name="isv_18" id="h_isv18">
                        <input type="hidden" name="total" id="h_total">
                        <input type="hidden" name="monto_letras" id="h_letras">
                    </div>
                    <div class="p-3 border-top">
                        <button type="submit" class="btn-guardar w-100" id="btnGuardar" <?= !empty($caiAlerta['bloquea']) ? 'disabled title="No hay números disponibles en el CAI: registrá uno nuevo"' : '' ?>>
                            <i class="bi bi-floppy-fill me-1"></i>Guardar y Generar Factura
                        </button>
                    </div>
                </div>
            </div>

        </div><!-- /row -->
    <div class="card border-0 shadow-sm my-3"><div class="card-body">
<label class="form-label fw-semibold" for="notasInternas">Notas internas</label>
<textarea class="form-control" id="notasInternas" name="notas_internas" rows="3" maxlength="5000" placeholder="Seguimiento, acuerdos o información interna…"></textarea>
<div class="form-text">Solo para uso interno. No se incluyen en el PDF ni en los correos al cliente. Máximo 5,000 caracteres.</div>
</div></div>
</form>
</div>

<script src="../../clientes/js/moneda-factura.js?v=<?= @filemtime(__DIR__ . '/../js/moneda-factura.js') ?>"></script>
<script src="../../clientes/js/gastos-cobrar-filas.js?v=<?= @filemtime(__DIR__ . '/../js/gastos-cobrar-filas.js') ?>"></script>
<script src="../../clientes/js/factura-fecha-orden.js?v=<?= @filemtime(__DIR__ . '/../js/factura-fecha-orden.js') ?>"></script>
<script>
    // Fecha de emisión: si no se toca se usa la hora real al guardar; si se cambia, debe ir después de la última del CAI
    (() => {
        const ULT = <?= json_encode($ultimaPorCai, JSON_HEX_TAG) ?>, cai = document.getElementById('cai_rango_id'), fe = document.getElementById('fechaEmision');
        const manual = () => { document.getElementById('fechaManual').value = '1'; };
        fe.addEventListener('input', manual);
        const ffo = FacturaFechaOrden({ form: document.getElementById('formFactura'), input: fe, alElegir: manual,
            vecinas: () => ({ anterior: ULT[cai.value] || null, siguiente: null }) });
        cai.addEventListener('change', ffo.pintar);
    })();
    const CLIENTE_ID = <?= json_encode($cliente_id) ?>;
    const CONTRATOS_FACTURA = <?= json_encode($contratosFactura, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    let productoIndex = 1;
    // Moneda de los precios (calcularTotales es una función declarada: ya existe aquí)
    const MF = MonedaFactura({ precios: () => [...document.querySelectorAll('input[name$="[precio]"]')], recalcular: () => calcularTotales() });

    /* ── Gastos que se le cobran al cliente ─────────────────────────────────── */
    const GASTOS_COBRAR = <?= json_encode($gastosCobrar, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const GASTOS_OP_PEND = <?= json_encode($gastosOpPend) ?>;
    function pintarGastosCobrar(rId) {
        const lista = GASTOS_COBRAR[rId] || [], cont = document.getElementById('bloqueGastosCobrar'), op = GASTOS_OP_PEND[rId];
        cont.classList.toggle('d-none', !lista.length && !op);
        document.getElementById('gcAyuda').hidden = !lista.length;
        document.getElementById('gcOperativos').innerHTML = op ? `<i class="bi bi-hourglass-split me-1"></i>Además hay <strong>${op.n}</strong> gasto${op.n > 1 ? 's' : ''} operativo${op.n > 1 ? 's' : ''} por aprobar (L ${op.l.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}): apruébalos para poder cobrarlos. <a href="gastos_operativos?estado=pendiente&desde=2000-01-01&cuenta=${op.cuenta}" target="_blank">Revisarlos</a>` : '';
        const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        document.getElementById('listaGastosCobrar').innerHTML = lista.map(g => `<div class="form-check">
            <input class="form-check-input" type="checkbox" name="gastos_cobrar[]" value="${g.id}" id="gc${g.id}" data-desc="${esc(g.descripcion)}" data-precio="${g.precio !== null ? g.precio : g.monto}"${document.querySelector(`.producto-item[data-gc="${g.id}"]`) ? ' checked' : ''}>
            <label class="form-check-label" for="gc${g.id}">${esc(g.descripcion)} · ${g.fecha.split('-').reverse().join('/')} · costo <strong>L ${g.monto.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</strong>${g.precio !== null ? ` → cobrar <strong>L ${g.precio.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</strong> (+${g.pct} %)` : ''}</label></div>`).join('');
    }
    if (document.getElementById('receptor_id').value) pintarGastosCobrar(document.getElementById('receptor_id').value);
    // Al marcar un gasto se agrega su línea al detalle (y al desmarcarlo se quita)
    GastosCobrarFilas({ agregar: () => document.getElementById('agregar-producto').click(), recalcular: () => calcularTotales(), aMoneda: l => MF.desdeLempiras(l) });

    /* ── Cambio de receptor ──────────────────────────────────────────────────── */
    document.getElementById('receptor_id').addEventListener('change', function() {
        const rId = this.value;
        pintarGastosCobrar(rId);
        const bloque = document.getElementById('bloqueContrato');
        const selCt = document.getElementById('contrato_id');
        selCt.innerHTML = '<option value="">— Sin contrato (factura directa) —</option>';
        bloque.style.display = 'none';
        document.querySelectorAll('.producto-item select[name$="[id]"]').forEach(s => {
            s.innerHTML = '<option value="">— Seleccionar —</option>';
        });
        if (!rId) return;

        fetch(`../../includes/api/productos_por_receptor.php?cliente_id=${CLIENTE_ID}&receptor_id=${rId}`)
            .then(r => r.json()).then(prods => {
                document.querySelectorAll('.producto-item select[name$="[id]"]').forEach(sel => {
                    sel.innerHTML = '<option value="">— Seleccionar —</option>';
                    prods.forEach(p => {
                        const o = new Option(
                            `${p.nombre}${parseFloat(p.precio)>0?' — L'+parseFloat(p.precio).toFixed(2):''}`,
                            p.id);
                        o.dataset.precio = p.precio;
                        o.dataset.isv = p.tipo_isv;
                        sel.appendChild(o);
                    });
                });
            }).catch(() => Swal.fire('Error', 'No se pudieron cargar los productos.', 'error'));

        // Mismo texto que en Editar factura: «#id · nombre — L monto (mensual)»
        const cts = CONTRATOS_FACTURA.filter(c => c.receptores.includes(Number(rId)));
        if (cts.length > 0) {
            bloque.style.display = 'block';
            cts.forEach(c => {
                const o = new Option(c.etiquetas[Number(rId)] || `#${c.id} · ${c.nombre}`, c.id);
                o.dataset.monto = c.montos?.[Number(rId)] ?? 0;
                selCt.appendChild(o);
            });
        }
    });

    /* ── Seleccionar producto → prellenar precio ─────────────────────────────── */
    document.getElementById('productos-container').addEventListener('change', function(e) {
        if (e.target.tagName === 'SELECT' && e.target.name.includes('[id]')) {
            const precioL = parseFloat(e.target.selectedOptions[0]?.dataset.precio) || 0;
            const precio = MF.desdeLempiras(precioL);
            const item = e.target.closest('.producto-item');
            if (precio > 0) item.querySelector('input[name$="[precio]"]').value = precio.toFixed(2);
            const sp = item.querySelector('.precio-sugerido');
            if (sp) sp.textContent = precioL > 0 ? `Precio sugerido: L${precioL.toFixed(2)}` + (MF.usd() ? ` ($${precio.toFixed(2)})` : '') : '';
            calcularTotales();
        }
    });
    document.getElementById('productos-container').addEventListener('input', calcularTotales);

    /* ── Contrato → período que cubre la factura (se sugiere el siguiente mes sin facturar) ── */
    (() => {
        const selC = document.getElementById('contrato_id'), bq = document.getElementById('bloquePeriodo'), pm = document.getElementById('periodoMes'), pa = document.getElementById('periodoAnio'), ay = document.getElementById('periodoAyuda');
        const MESES = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        const GET = new URLSearchParams(location.search);
        let manual = false;
        [pm, pa].forEach(x => x.addEventListener('change', () => { manual = true; ay.textContent = ''; }));
        const siguiente = ct => {
            if (!ct || !['estandar', 'periodico'].includes(ct.tipo)) return null;
            const ini = ct.inicio ? (+ct.inicio.slice(0, 4)) * 12 + (+ct.inicio.slice(5, 7)) - 1 : null;
            const idx = ct.ultimo_cubierto !== null ? ct.ultimo_cubierto + (ct.tipo === 'periodico' ? ct.freq : 1) : ini;
            return idx === null ? null : { mes: idx % 12 + 1, anio: Math.floor(idx / 12) };
        };
        const asegurarAnio = a => { if (![...pa.options].some(o => +o.value === a)) pa.add(new Option(a, a)); pa.value = String(a); };
        function pintar(forzar) {
            const ct = CONTRATOS_FACTURA.find(c => String(c.id) === selC.value);
            bq.hidden = !ct || !['estandar', 'periodico'].includes(ct.tipo);
            if (bq.hidden) { pm.value = ''; return; }
            if (manual && !forzar) return;
            const m = +GET.get('periodo_mes'), a = +GET.get('periodo_anio');
            const s = (m && a && !forzar) ? { mes: m, anio: a } : siguiente(ct);
            if (!s) return;
            pm.value = String(s.mes); asegurarAnio(s.anio);
            ay.textContent = `Se sugiere ${MESES[s.mes]} ${s.anio}: el siguiente mes sin facturar de este contrato. Cambialo si es otro. De este mes depende cuándo vence la factura.`;
        }
        selC.addEventListener('change', () => { manual = false; GET.delete('periodo_mes'); GET.delete('periodo_anio'); pintar(true); });
        pintar(false);
    })();

    /* ── Contrato con plan de pagos → lo pagado, lo que falta y qué pago cubre esta factura ── */
    const PLANES_FACTURA = <?= json_encode((object)$planesFactura, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    (() => {
        const selC = document.getElementById('contrato_id'), box = document.getElementById('bloquePlan');
        const URL_LINEA = +new URLSearchParams(location.search).get('plan_linea') || 0;
        const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const L = v => 'L ' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const dmy = f => f ? f.split('-').reverse().join('/') : '';
        const estado = l => l.estado === 'pagado' ? `<span class="badge bg-success">Pagado</span> ${esc(l.cobro)}`
            : l.estado === 'facturado' ? `<span class="badge bg-warning text-dark">Facturado, por cobrar</span> ${esc(l.cobro)}`
            : `<span class="badge bg-secondary">Sin facturar</span>${l.fecha ? ' · ' + dmy(l.fecha) : ''}`;
        function pintar() {
            const plan = PLANES_FACTURA[selC.value];
            box.hidden = !plan;
            if (plan) document.getElementById('planLineaUrl')?.remove();   // desde aquí manda lo marcado en el resumen
            if (!plan) { box.innerHTML = ''; return; }
            const ct = CONTRATOS_FACTURA.find(c => String(c.id) === selC.value);
            const libres = plan.lineas.filter(l => !l.vinculado);
            // Sin ninguna factura del contrato se factura el total, aunque ya hayan abonado: no se marca ningún pago solo
            const hayFactura = plan.hayFactura || (ct?.ultimo_cubierto ?? null) !== null;
            const elegida = libres.find(l => l.id === URL_LINEA) || (ct?.tipo === 'proyecto' && hayFactura ? libres[0] : null);
            // En contratos largos solo se listan los pagos ya hechos más recientes y los próximos por facturar
            const ver = plan.lineas.length <= 6 ? plan.lineas
                : [...plan.lineas.filter(l => l.vinculado).slice(-2), ...libres.slice(0, 3), ...(elegida && !libres.slice(0, 3).includes(elegida) ? [elegida] : [])];
            box.innerHTML = `<div class="fw-semibold mb-2">Total del contrato ${L(plan.total)} · <span class="text-success">Pagado ${L(plan.pagado)}</span>`
                + (plan.facturado > 0 ? ` · Facturado por cobrar ${L(plan.facturado)}` : '') + ` · <span class="text-danger">Falta cobrar ${L(plan.total - plan.pagado)}</span></div>`
                + (ct?.tipo === 'proyecto' && !hayFactura && !elegida ? `<div class="alert alert-info py-2 mb-2">Este contrato todavía no tiene factura: corresponde facturar el <strong>total</strong>${plan.pagado > 0 ? `, aunque ya pagaron ${L(plan.pagado)} (ese anticipo se aplica a la factura)` : ''}.</div>` : '')
                + ver.map(l => `<label class="d-flex gap-2 align-items-start py-1 border-top">
                    <input type="radio" class="form-check-input mt-1" name="plan_linea" value="${l.id}" ${l.vinculado ? 'disabled' : ''} ${elegida === l ? 'checked' : ''}>
                    <span class="flex-grow-1">${esc(l.concepto)}<br>${estado(l)}</span><strong class="text-nowrap">${L(l.total)}</strong></label>`).join('')
                + (libres.length ? `<label class="d-flex gap-2 align-items-start py-1 border-top"><input type="radio" class="form-check-input mt-1" name="plan_linea" value="" ${elegida ? '' : 'checked'}><span>Ninguno: no ligar al plan</span></label>
                    <div class="text-muted mt-1">Marcá el pago que cubre esta factura.</div>` : '');
        }
        // Al marcar un pago, la primera línea toma su monto (sin ISV)
        box.addEventListener('change', e => {
            const l = PLANES_FACTURA[selC.value]?.lineas.find(x => String(x.id) === e.target.value);
            const total = parseFloat(selC.selectedOptions[0]?.dataset.monto) || 0;
            const monto = l ? l.monto : (CONTRATOS_FACTURA.find(c => String(c.id) === selC.value)?.tipo === 'proyecto' ? total : 0);
            if (!monto) return;
            document.querySelector('#productos-container .producto-item input[name$="[precio]"]').value = MF.desdeLempiras(monto).toFixed(2);
            calcularTotales();
        });
        selC.addEventListener('change', () => { document.getElementById('planLineaUrl')?.remove(); pintar(); });
        document.getElementById('receptor_id').addEventListener('change', pintar);
        pintar();
    })();

    /* ── Contrato → su servicio y monto en la primera línea ───────────────────── */
    document.getElementById('contrato_id').addEventListener('change', async function() {
        const ct = CONTRATOS_FACTURA.find(c => String(c.id) === this.value);
        if (!ct) return;
        // Con un pago del plan marcado se usa su monto (p. ej. el 50 %), no el total del contrato
        const marcado = document.querySelector('#bloquePlan input[name="plan_linea"]:checked')?.value;
        const lineaPlan = PLANES_FACTURA[this.value]?.lineas.find(l => String(l.id) === marcado);
        const m = MF.desdeLempiras(lineaPlan ? lineaPlan.monto : parseFloat(this.selectedOptions[0]?.dataset.monto) || 0);
        const fila = document.querySelector('#productos-container .producto-item');
        const sel = fila.querySelector('select[name$="[id]"]'), pr = fila.querySelector('input[name$="[precio]"]');
        // Si la primera línea ya tiene otro servicio, se pregunta antes de cambiarla
        if (sel.value && String(sel.value) !== String(ct.producto_id || '')) {
            const r = await Swal.fire({ icon: 'question', title: '¿Poner el servicio del contrato en la primera línea?',
                text: 'La primera línea ya tiene otro producto o servicio.', showCancelButton: true, confirmButtonText: 'Sí, reemplazarla', cancelButtonText: 'No, dejarla' });
            if (!r.isConfirmed) return;
        }
        if (ct.producto_id) {
            if ([...sel.options].some(o => o.value === String(ct.producto_id))) {
                sel.value = String(ct.producto_id);
                sel.dispatchEvent(new Event('change', { bubbles: true }));   // precio de catálogo; abajo se pone el del contrato
            } else Swal.fire({ toast: true, position: 'top-end', icon: 'info', title: 'El servicio del contrato no está en la lista: elegilo en la primera línea.', timer: 3500, showConfirmButton: false });
        }
        const cant = fila.querySelector('input[name$="[cantidad]"]');
        if (cant) cant.value = 1;
        if (m > 0) pr.value = m.toFixed(2);
        calcularTotales();
    });

    /* ── Agregar / quitar líneas ─────────────────────────────────────────────── */
    document.getElementById('agregar-producto').addEventListener('click', () => {
        const cont = document.getElementById('productos-container');
        const nuevo = cont.children[0].cloneNode(true);
        delete nuevo.dataset.gc;   // la línea de un gasto por cobrar es solo la original
        nuevo.querySelectorAll('input,select,textarea').forEach(el => {
            if (el.name?.includes('productos')) el.name = el.name.replace(/\[\d+\]/, `[${productoIndex}]`);
            if (el.tagName === 'INPUT') el.value = el.name?.includes('cantidad') ? 1 : '';
            if (el.tagName === 'SELECT') el.selectedIndex = 0;
            if (el.tagName === 'TEXTAREA') el.value = '';
        });
        const sp = nuevo.querySelector('.precio-sugerido');
        if (sp) sp.textContent = '';
        cont.appendChild(nuevo);
        productoIndex++;
    });
    document.getElementById('productos-container').addEventListener('click', e => {
        if (e.target.closest('.remove-producto')) {
            if (document.querySelectorAll('.producto-item').length > 1) {
                e.target.closest('.producto-item').remove();
                calcularTotales();
            }
        }
    });

    /* ── Exoneración ─────────────────────────────────────────────────────────── */
    document.getElementById('exonerado').addEventListener('change', function() {
        document.getElementById('campos-exoneracion').style.display = this.checked ? 'block' : 'none';
        ['orden_compra_exenta', 'constancia_exoneracion', 'registro_sag'].forEach(n => {
            document.querySelector(`[name="${n}"]`).required = this.checked;
        });
        calcularTotales();
    });

    /* ── Calcular totales ────────────────────────────────────────────────────── */
    function calcularTotales() {
        let sub = 0,
            g15 = 0,
            g18 = 0,
            i15 = 0,
            i18 = 0,
            usd = 0;
        const exo = document.getElementById('exonerado').checked;
        // Redondeo a centavos por línea, igual que el servidor (17,391.30 × 15 % = 2,608.70, no 2,608.69)
        const r2 = n => Math.round(Number(Number(n).toPrecision(15) + "e2")) / 100;   // como round() de PHP
        document.querySelectorAll('.producto-item').forEach(item => {
            const c = parseFloat(item.querySelector('input[name$="[cantidad]"]')?.value) || 0;
            const pm = parseFloat(item.querySelector('input[name$="[precio]"]')?.value) || 0;
            const p = MF.lempiras(pm);   // en dólares: a lempiras con la tasa, como el servidor
            const v = parseInt(item.querySelector('select[name$="[id]"]')?.selectedOptions[0]?.dataset.isv) || 0;
            const t = r2(c * p), tu = r2(c * pm);
            usd += tu + (exo ? 0 : v === 15 ? r2(tu * .15) : v === 18 ? r2(tu * .18) : 0);
            sub += t;
            if (!exo) {
                if (v === 15) {
                    i15 += r2(t * .15);
                    g15 += t;
                } else if (v === 18) {
                    i18 += r2(t * .18);
                    g18 += t;
                }
            }
        });
        sub = r2(sub); i15 = r2(i15); i18 = r2(i18); g15 = r2(g15); g18 = r2(g18);
        const total = r2(sub + i15 + i18);
        MF.pintarUsd(r2(usd));
        const fmt = n => 'L ' + n.toLocaleString('es-HN', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
        });
        document.getElementById('subtotal').textContent = fmt(sub);
        document.getElementById('isv_15').textContent = fmt(i15);
        document.getElementById('isv_18').textContent = fmt(i18);
        document.getElementById('total_final').textContent = fmt(total);
        document.getElementById('importe_gravado_15').textContent = fmt(g15);
        document.getElementById('importe_gravado_18').textContent = fmt(g18);
        const letras = numeroALetras(total);
        document.getElementById('total_letras').textContent = letras;
        // Campos ocultos
        document.getElementById('h_subtotal').value = sub.toFixed(2);
        document.getElementById('h_ig15').value = g15.toFixed(2);
        document.getElementById('h_ig18').value = g18.toFixed(2);
        document.getElementById('h_isv15').value = i15.toFixed(2);
        document.getElementById('h_isv18').value = i18.toFixed(2);
        document.getElementById('h_total').value = total.toFixed(2);
        document.getElementById('h_letras').value = letras;
    }

    /* ── Envío AJAX ──────────────────────────────────────────────────────────── */
    document.getElementById('formFactura').addEventListener('submit', async function(e) {
        e.preventDefault();
        // Sin contrato, pero el cliente tiene uno y el monto alcanza su mensualidad: preguntar (no se liga solo; puede ser una pauta o un extra)
        const selC = document.getElementById('contrato_id'), rIdC = Number(document.getElementById('receptor_id').value);
        const ctsC = CONTRATOS_FACTURA.filter(c => c.receptores.includes(rIdC));
        const subC = parseFloat(document.getElementById('h_subtotal').value) || 0;
        if (!selC.value && ctsC.length === 1 && Number(ctsC[0].montos?.[rIdC] || 0) > 0 && subC + 0.005 >= Number(ctsC[0].montos[rIdC])) {
            const resp = await Swal.fire({ icon: 'question', title: '¿Es la mensualidad del contrato?', html: `Este cliente tiene el contrato <strong>${(ctsC[0].etiquetas?.[rIdC] || '#' + ctsC[0].id).replace(/[<>&]/g, '')}</strong> y el monto alcanza su mensualidad.`,
                showDenyButton: true, showCancelButton: true, confirmButtonText: 'Sí, ligarla al contrato', denyButtonText: 'No, es otra cosa (pauta, extra)', cancelButtonText: 'Volver' });
            if (resp.isDismissed) return;
            if (resp.isConfirmed) selC.value = String(ctsC[0].id);
        }
        const btn = document.getElementById('btnGuardar');
        btn.disabled = true;
        btn.innerHTML = '<i class="bi bi-hourglass-split me-2"></i>Guardando...';
        fetch('guardar_factura', {
                method: 'POST',
                body: new FormData(this)
            })
            .then(r => r.json()).then(data => {
                if (data.success) {
                    Swal.fire({
                            title: '¡Factura creada!',
                            text: data.message,
                            icon: 'success',
                            showCancelButton: true,
                            confirmButtonText: 'Ver Factura',
                            cancelButtonText: 'Ir a lista'
                        })
                        .then(result => {
                            if (result.isConfirmed && data.factura_id) window.open(
                                `ver_factura?id=${data.factura_id}`, '_blank');
                            window.location.href = 'lista_facturas';
                        });
                } else {
                    Swal.fire('Error', data.error, 'error');
                    btn.disabled = false;
                    btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i>Guardar y Generar Factura';
                }
            }).catch(() => {
                Swal.fire('Error', 'Error inesperado.', 'error');
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i>Guardar y Generar Factura';
            });
    });

    /* ── Número a letras ─────────────────────────────────────────────────────── */
    function numeroALetras(num) {
        const U = ["", "uno", "dos", "tres", "cuatro", "cinco", "seis", "siete", "ocho", "nueve"];
        const D = ["", "", "veinte", "treinta", "cuarenta", "cincuenta", "sesenta", "setenta", "ochenta", "noventa"];
        const T = ["diez", "once", "doce", "trece", "catorce", "quince", "dieciséis", "diecisiete", "dieciocho",
            "diecinueve"
        ];
        const C = ["", "ciento", "doscientos", "trescientos", "cuatrocientos", "quinientos", "seiscientos", "setecientos",
            "ochocientos", "novecientos"
        ];

        function g(n) {
            let o = "";
            if (n == 100) return "cien";
            if (n > 99) {
                o += C[Math.floor(n / 100)] + " ";
                n %= 100;
            }
            if (n >= 20) {
                o += D[Math.floor(n / 10)];
                if (n % 10) o += " y " + U[n % 10];
            } else if (n >= 10) o += T[n - 10];
            else if (n > 0) o += U[n];
            return o.trim();
        }

        function sec(n, s, p) {
            return n === 0 ? "" : (n === 1 ? `un ${s}` : `${words(n)} ${p}`);
        }

        function words(n) {
            const M = Math.floor(n / 1e6),
                K = Math.floor((n - M * 1e6) / 1e3),
                R = n % 1e3;
            return ((M ? sec(M, "millón", "millones") + " " : "") + (K ? sec(K, "mil", "mil") + " " : "") + (R ? g(R) : ""))
                .trim();
        }
        const p = num.toFixed(2).split(".");
        const l = parseInt(p[0]),
            c = parseInt(p[1]);
        const t = words(l) + " lempiras" + (c > 0 ? ` con ${c}/100 centavos` : " exactos");
        return t.charAt(0).toUpperCase() + t.slice(1);
    }

    window.addEventListener('DOMContentLoaded', () => {
        // Líneas de la cotización
        const COT = <?= json_encode($cotizacion_items, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
        COT.forEach((it, i) => {
            if (i > 0) document.getElementById('agregar-producto').click();
            const item = document.querySelectorAll('.producto-item')[i];
            const sel = item.querySelector('select[name$="[id]"]');
            sel.value = String(it.producto_id);
            item.querySelector('input[name$="[cantidad]"]').value = it.cantidad;
            item.querySelector('input[name$="[precio]"]').value = (+it.precio).toFixed(2);
            item.querySelector('textarea[name$="[detalles]"]').value = it.detalles;
        });
        calcularTotales();
        const m = <?= json_encode($get_monto) ?>;
        if (m > 0) {
            const i = document.querySelector('input[name="productos[0][precio]"]');
            if (i && !parseFloat(i.value)) {
                i.value = parseFloat(m).toFixed(2);
                calcularTotales();
            }
        }
    });
</script>

<?php require_once '../../includes/templates/footer.php'; ?>