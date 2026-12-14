<?php
$titulo = 'Cuentas por pagar';
require_once '../../includes/db.php';
require_once '../../includes/session.php';
require_once '../../includes/cuentas.php';
require_once '../../includes/comisiones.php';

$cid = cliente_actual();
$gastos = $cid ? cxpPendientes($pdo, $cid) : [];
// Comisiones por venta listas para pagar (el cliente ya pagó la factura): aún no son gasto, se pagan en Comisiones
$comisiones = $cid ? array_values(array_filter(comisionesLista($pdo, (int)$cid), fn($c) => $c['vista'] === 'por_pagar')) : [];
$cuentasHnl = bancosDisponible($pdo) ? array_values(array_filter(bancoCuentas($pdo, $cid, true), fn($c) => $c['moneda'] === 'HNL')) : [];

$grupos = ['vencido' => 0.0, 'hoy_7' => 0.0, '8_30' => 0.0, 'mas_30' => 0.0];
$nGrupo = array_fill_keys(array_keys($grupos), 0);
$proveedores = $categorias = $meses = [];
foreach ($gastos as &$g) {
    $d = (int)$g['dias'];                       // > 0 = días de atraso; <= 0 = faltan -d días
    $g['grupo'] = $d > 0 ? 'vencido' : ($d >= -7 ? 'hoy_7' : ($d >= -30 ? '8_30' : 'mas_30'));
    $grupos[$g['grupo']] += (float)$g['monto'];
    $nGrupo[$g['grupo']]++;
    $g['prov'] = trim((string)$g['proveedor']) ?: 'Sin proveedor';
    $proveedores[$g['prov']] = true;
    if ($g['categoria']) $categorias[$g['categoria']] = true;
    $meses[substr($g['fecha'], 0, 7)] = true;
}
unset($g);
ksort($proveedores, SORT_FLAG_CASE | SORT_STRING);
ksort($categorias, SORT_FLAG_CASE | SORT_STRING);
ksort($meses);
$total = array_sum($grupos);
$L = fn($v) => 'L ' . number_format((float)$v, 2);
$etq = ['vencido' => ['Vencido', 'danger'], 'hoy_7' => ['Próximos 7 días', 'warning'], '8_30' => ['8 a 30 días', 'info'], 'mas_30' => ['Más de 30 días', 'muted']];
$MES = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
$DIA = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'];
$mesTxt = fn($ym) => $MES[(int)substr($ym, 5, 2)] . ' ' . substr($ym, 0, 4);
$fechaTxt = fn($f) => $DIA[(int)date('w', strtotime($f))] . ' ' . (int)substr($f, 8, 2) . ' ' . mb_strtolower(mb_substr($MES[(int)substr($f, 5, 2)], 0, 3));
$cuando = fn($d) => $d > 0 ? "venció hace $d día" . ($d > 1 ? 's' : '') : ($d === 0 ? 'vence hoy' : ($d === -1 ? 'vence mañana' : 'en ' . -$d . ' días'));

// Semáforo del estado: rojo vencido, naranja ≤ 3 días, amarillo ≤ 7, azul ≤ 30, gris más adelante
$semaforo = function (int $d): array {
    if ($d > 0) return ['#fee2e2', '#991b1b', 'bi-exclamation-octagon-fill'];
    if ($d >= -3) return ['#ffedd5', '#9a3412', 'bi-alarm-fill'];
    if ($d >= -7) return ['#fef9c3', '#854d0e', 'bi-alarm'];
    if ($d >= -30) return ['#e0f2fe', '#075985', 'bi-calendar-week'];
    return ['#f1f5f9', '#475569', 'bi-calendar3'];
};

require_once '../../includes/templates/header.php';
?>

<div class="app-page-header">
    <div>
        <h1 class="app-page-title">Cuentas por pagar</h1>
        <p class="app-page-sub">Lo que la empresa debe pagar y cuándo. Incluye las cuotas que faltan de préstamos y pagos con fecha de fin.</p>
    </div>
    <a href="gastos" class="btn btn-sm btn-outline-secondary"><i class="bi bi-wallet2 me-1"></i> Todos los gastos</a>
</div>

<?php if ($comisiones): ?>
<div class="app-card mb-3" id="cpComisiones">
    <div class="app-card-header flex-wrap gap-2">
        <span><i class="bi bi-person-badge me-1 text-success"></i> Comisiones por venta por pagar · <?= count($comisiones) ?> · <strong><?= $L(array_sum(array_map(fn($c) => (float)$c['monto'], $comisiones))) ?></strong></span>
        <a href="comisiones?estado=por_pagar&desde=2000-01-01" class="btn btn-sm btn-success"><i class="bi bi-cash me-1"></i> Pagar en Comisiones</a>
    </div>
    <div class="table-responsive">
        <table class="table app-table mb-0">
            <thead><tr><th>Vendedor</th><th>Factura</th><th>Cliente</th><th class="app-num">Comisión</th></tr></thead>
            <tbody>
                <?php foreach ($comisiones as $c): ?>
                    <tr><td><strong><?= htmlspecialchars($c['vendedor']) ?></strong><?php if (!empty($c['cuenta_banco'])): ?><div class="small text-muted">Pagar a <?= htmlspecialchars($c['cuenta_banco']) ?></div><?php endif; ?></td>
                        <td class="text-nowrap"><a href="ver_factura?id=<?= (int)$c['factura_id'] ?>"><?= htmlspecialchars($c['correlativo']) ?></a><div class="small text-muted"><?= date('d/m/Y', strtotime($c['fecha_factura'])) ?></div></td>
                        <td class="small"><?= htmlspecialchars($c['cliente']) ?></td>
                        <td class="app-num fw-semibold"><?= number_format((float)$c['monto'], 2) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php if (!$gastos && !$comisiones): ?>
    <div class="alert alert-success d-flex align-items-center gap-2"><i class="bi bi-check-circle-fill fs-5"></i> <div><strong>Todo al día.</strong> No hay pagos pendientes.</div></div>
<?php endif; ?>

<?php $iconoGrupo = ['vencido' => ['bi-exclamation-octagon', 'red'], 'hoy_7' => ['bi-alarm', 'amber'], '8_30' => ['bi-calendar-week', 'teal'], 'mas_30' => ['bi-calendar3', 'gray']]; ?>
<div class="app-stats" id="cpTramos">
    <button type="button" class="app-stat app-stat-filtro activo" data-tramo=""><div class="app-stat-icon"><i class="bi bi-wallet2"></i></div>
        <div><div class="app-stat-val"><?= $L($total) ?></div><div class="app-stat-lbl">Total · <?= count($gastos) ?> pago(s)</div></div></button>
    <?php foreach ($grupos as $k => $v): ?>
        <button type="button" class="app-stat app-stat-filtro" data-tramo="<?= $k ?>" <?= $nGrupo[$k] ? '' : 'disabled' ?>><div class="app-stat-icon <?= $v > 0 ? $iconoGrupo[$k][1] : 'gray' ?>"><i class="bi <?= $iconoGrupo[$k][0] ?>"></i></div>
            <div><div class="app-stat-val <?= $v > 0 ? 'text-' . $etq[$k][1] : 'text-muted' ?>"><?= $L($v) ?></div><div class="app-stat-lbl"><?= $etq[$k][0] ?> · <?= $nGrupo[$k] ?></div></div></button>
    <?php endforeach; ?>
</div>

<div class="app-card">
    <div class="app-card-header flex-wrap gap-2">
        <span><i class="bi bi-calendar-event me-1"></i> Calendario de pagos</span>
        <div class="app-toolbar flex-grow-1 justify-content-end flex-wrap gap-2" id="cpFiltros">
            <select class="form-select form-select-sm" id="cpMes" style="width:auto"><option value="">Todos los meses</option>
                <?php foreach (array_keys($meses) as $ym): ?><option value="<?= $ym ?>"><?= $mesTxt($ym) ?></option><?php endforeach; ?></select>
            <select class="form-select form-select-sm" id="cpProv" style="width:auto;max-width:220px"><option value="">Todos los proveedores</option>
                <?php foreach (array_keys($proveedores) as $p): ?><option value="<?= htmlspecialchars($p) ?>"><?= htmlspecialchars($p) ?></option><?php endforeach; ?></select>
            <select class="form-select form-select-sm" id="cpCat" style="width:auto;max-width:220px"><option value="">Todas las categorías</option>
                <?php foreach (array_keys($categorias) as $p): ?><option value="<?= htmlspecialchars($p) ?>"><?= htmlspecialchars($p) ?></option><?php endforeach; ?></select>
            <div class="app-search" style="max-width:240px"><i class="bi bi-search"></i><input type="search" class="form-control form-control-sm" id="buscarPago" placeholder="Buscar gasto o proveedor…"></div>
            <select class="form-select form-select-sm" id="porPagina" style="width:auto"><option value="10">10/pág</option><option value="25" selected>25/pág</option><option value="50">50/pág</option></select>
            <button type="button" class="btn btn-sm btn-outline-secondary" id="cpLimpiar" hidden><i class="bi bi-x-lg"></i> Limpiar</button>
        </div>
    </div>
    <div class="px-3 pt-2 small text-muted" id="cpFiltrado" hidden></div>
    <div class="table-responsive">
        <table class="table app-table" id="tablaPagos">
            <thead><tr><th class="app-n">#</th><th>Fecha</th><th>Descripción</th><th>Proveedor</th><th class="app-num">Monto</th><th>Estado</th><th class="text-end"></th></tr></thead>
            <tbody>
                <?php foreach ($gastos as $g): $d = (int)$g['dias']; $fut = !empty($g['futura']); [$sbg, $sfg, $sico] = $semaforo($d); ?>
                    <tr data-fila<?= $fut ? ' class="cp-futura"' : '' ?> data-mes="<?= substr($g['fecha'], 0, 7) ?>" data-tramo="<?= $g['grupo'] ?>" data-prov="<?= htmlspecialchars($g['prov']) ?>" data-cat="<?= htmlspecialchars($g['categoria'] ?? '') ?>" data-monto="<?= (float)$g['monto'] ?>">
                        <td class="app-n"></td>
                        <td class="text-nowrap"><strong><?= $fechaTxt($g['fecha']) ?></strong><div class="small text-muted"><?= date('d/m/Y', strtotime($g['fecha'])) ?></div></td>
                        <td><?php if ($fut): ?><?= htmlspecialchars($g['descripcion']) ?><?php else: ?><a href="gasto_ver?id=<?= (int)$g['id'] ?>"><?= htmlspecialchars($g['descripcion']) ?></a><?php endif; ?>
                            <?php if (!empty($g['cuotas'])): ?> <span class="app-badge app-badge-muted">Cuota <?= (int)$g['cuota'] ?> de <?= (int)$g['cuotas'] ?><?= $g['cuota'] == $g['cuotas'] ? ' · última' : '' ?></span>
                            <?php elseif ($g['frecuencia'] !== 'unico'): ?> <span class="app-badge app-badge-muted"><?= htmlspecialchars(ucfirst($g['frecuencia'])) ?></span><?php endif; ?>
                            <div class="small text-muted"><?= htmlspecialchars($g['categoria'] ?? '') ?><?= $fut ? ' · se registra al pagar la cuota anterior' : '' ?></div></td>
                        <td class="small"><?= htmlspecialchars($g['prov']) ?></td>
                        <td class="app-num fw-semibold"><?= number_format((float)$g['monto'], 2) ?></td>
                        <td class="text-nowrap"><span class="badge rounded-pill" style="background:<?= $sbg ?>;color:<?= $sfg ?>;font-weight:600"><i class="bi <?= $sico ?> me-1"></i><?= ucfirst($cuando($d)) ?></span>
                            <div class="small text-muted mt-1"><?= $fut ? 'Programado' : 'Pendiente de pago' ?></div></td>
                        <td class="text-end"><?php if (!$fut): ?><button class="btn btn-sm btn-outline-primary btn-pagar text-nowrap" data-id="<?= (int)$g['id'] ?>" data-desc="<?= htmlspecialchars($g['descripcion']) ?>" data-monto="<?= number_format((float)$g['monto'], 2, '.', '') ?>" title="Marcar este gasto como pagado"><i class="bi bi-cash-coin"></i> Registrar pago</button><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="app-pager" id="pagosPie"></div>
</div>

<script src="../../clientes/js/app-tabla.js?v=<?= @filemtime(__DIR__ . '/../js/app-tabla.js') ?>"></script>
<script>
(function () {
    // Filtros sin recargar: tramo (tarjetas), mes, proveedor, categoría y búsqueda. Cada mes lleva su subtotal.
    const $ = id => document.getElementById(id);
    let tramo = '';
    const filtro = tr => (!tramo || tr.dataset.tramo === tramo) && (!$('cpMes').value || tr.dataset.mes === $('cpMes').value)
        && (!$('cpProv').value || tr.dataset.prov === $('cpProv').value) && (!$('cpCat').value || tr.dataset.cat === $('cpCat').value);
    const MESES = ['Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    const L = v => 'L ' + v.toLocaleString('es-HN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const tabla = AppTabla('#tablaPagos', { buscar: '#buscarPago', porPagina: '#porPagina', pie: '#pagosPie', filtro, vacio: 'No hay pagos pendientes con estos filtros.' });
    const filas = [...document.querySelectorAll('#tablaPagos tr[data-fila]')];
    const pintar = () => {
        // Encabezado por mes con subtotal (de todo lo filtrado, no solo de la página)
        document.querySelectorAll('#tablaPagos tr.cp-mes').forEach(t => t.remove());
        const q = $('buscarPago').value.trim().toLowerCase();
        const filtradas = filas.filter(tr => filtro(tr) && (!q || tr.textContent.toLowerCase().includes(q)));
        const suma = {};
        filtradas.forEach(tr => { const m = tr.dataset.mes; suma[m] ??= { n: 0, t: 0 }; suma[m].n++; suma[m].t += +tr.dataset.monto; });
        let previo = null;
        filas.filter(tr => tr.style.display !== 'none').forEach(tr => {
            if (tr.dataset.mes === previo) return;
            previo = tr.dataset.mes;
            const s = suma[previo], h = document.createElement('tr');
            h.className = 'cp-mes';
            h.innerHTML = `<td colspan="7"><i class="bi bi-calendar3 me-1"></i><strong>${MESES[+previo.slice(5, 7) - 1]} ${previo.slice(0, 4)}</strong>
                <span class="text-muted ms-2">${s.n} pago${s.n > 1 ? 's' : ''} · <strong class="text-body">${L(s.t)}</strong></span></td>`;
            tr.before(h);
        });
        const activo = tramo || $('cpMes').value || $('cpProv').value || $('cpCat').value || q;
        $('cpLimpiar').hidden = !activo;
        $('cpFiltrado').hidden = !activo;
        $('cpFiltrado').innerHTML = `Filtrado: <strong>${filtradas.length}</strong> pago${filtradas.length !== 1 ? 's' : ''} por <strong>${L(filtradas.reduce((a, tr) => a + +tr.dataset.monto, 0))}</strong>`;
        document.querySelectorAll('.app-stat-filtro').forEach(b => b.classList.toggle('activo', b.dataset.tramo === tramo));
    };
    const aplicar = () => { tabla.refrescar(); pintar(); };
    ['cpMes', 'cpProv', 'cpCat'].forEach(id => $(id).addEventListener('change', aplicar));
    $('buscarPago').addEventListener('input', () => setTimeout(pintar));
    $('porPagina').addEventListener('change', () => setTimeout(pintar));
    $('pagosPie').addEventListener('click', () => setTimeout(pintar));
    document.querySelectorAll('.app-stat-filtro').forEach(b => b.addEventListener('click', () => { tramo = b.dataset.tramo; aplicar(); }));
    $('cpLimpiar').addEventListener('click', () => { tramo = ''; ['cpMes', 'cpProv', 'cpCat', 'buscarPago'].forEach(id => $(id).value = ''); aplicar(); });
    aplicar();
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const cuentas = <?= json_encode(array_map(fn($c) => ['id' => (int)$c['id'], 'txt' => $c['banco'] . ' ' . $c['numero'], 'pred' => !empty($c['predeterminada'])], $cuentasHnl), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    document.querySelectorAll('.btn-pagar').forEach(b => b.addEventListener('click', () => {
        Swal.fire({
            title: 'Pagar gasto',
            html: `<div class="text-start">
                <div class="mb-2"><strong>${esc(b.dataset.desc)}</strong> · L ${Number(b.dataset.monto).toLocaleString('es-HN', { minimumFractionDigits: 2 })}</div>
                <label class="form-label">Fecha de pago</label><input type="date" id="pFecha" class="form-control" value="${new Date().toLocaleDateString('sv-SE')}">
                <label class="form-label mt-2">Método</label><select id="pMetodo" class="form-select"><option value="transferencia">Transferencia</option><option value="efectivo">Efectivo</option><option value="cheque">Cheque</option><option value="tarjeta">Tarjeta</option><option value="otro">Otro</option></select>
                <label class="form-label mt-2">Sale de la cuenta</label><select id="pCuenta" class="form-select"><option value="">— No registrar en banco —</option>${cuentas.map(c => `<option value="${c.id}"${c.pred ? ' selected' : ''}>${esc(c.txt)}</option>`).join('')}</select>
                <label class="form-label mt-2">Comprobante <span class="text-muted fw-normal">(opcional · JPG, PNG, PDF)</span></label>
                <div id="pZona" data-zona-vieja style="border:2px dashed #cbd5e1;border-radius:10px;padding:14px;text-align:center;cursor:pointer;transition:.15s">
                    <i class="bi bi-cloud-upload text-secondary opacity-50 d-block mb-1" style="font-size:1.8rem"></i>
                    <div class="small text-muted">Arrastrá el archivo aquí o <span class="text-success fw-semibold">seleccionalo</span></div>
                    <input type="file" id="pArchivo" data-zona-adoptar class="d-none" accept=".jpg,.jpeg,.png,.webp,.pdf">
                </div>
                <div id="pPrev" data-zona-vieja class="mt-2 d-none">
                    <div class="d-flex align-items-center gap-2 p-2 rounded-2 border" style="background:#f8f9fa">
                        <img id="pPrevImg" alt="" class="rounded border d-none" style="height:44px;width:44px;object-fit:cover">
                        <i id="pPrevPdf" class="bi bi-file-earmark-pdf text-danger d-none" style="font-size:1.6rem"></i>
                        <div class="flex-grow-1 overflow-hidden"><div id="pPrevNombre" class="small fw-semibold text-truncate"></div><div id="pPrevTam" class="text-muted" style="font-size:.72rem"></div></div>
                        <button type="button" class="btn btn-sm btn-outline-danger" id="pQuitar" title="Quitar el archivo"><i class="bi bi-x-lg"></i></button>
                    </div>
                </div></div>`,
            didOpen: () => {
                const zona = document.getElementById('pZona'), inp = document.getElementById('pArchivo'), prev = document.getElementById('pPrev');
                const poner = f => {
                    if (!f) return;
                    if (!/\.(jpe?g|png|webp|pdf)$/i.test(f.name)) { Swal.showValidationMessage('Solo JPG, PNG, WEBP o PDF.'); return; }
                    Swal.resetValidationMessage();
                    const dt = new DataTransfer(); dt.items.add(f); inp.files = dt.files;
                    const img = document.getElementById('pPrevImg'), pdf = document.getElementById('pPrevPdf'), esImg = f.type.startsWith('image/');
                    img.classList.toggle('d-none', !esImg); pdf.classList.toggle('d-none', esImg);
                    if (esImg) img.src = URL.createObjectURL(f);
                    document.getElementById('pPrevNombre').textContent = f.name;
                    document.getElementById('pPrevTam').textContent = (f.size / 1048576 >= 1 ? (f.size / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(f.size / 1024)) + ' KB');
                    prev.classList.remove('d-none'); zona.classList.add('d-none');
                };
                zona.addEventListener('click', () => inp.click());
                inp.addEventListener('change', () => poner(inp.files[0]));
                zona.addEventListener('dragover', e => { e.preventDefault(); zona.style.borderColor = '#059669'; zona.style.background = '#f0fff4'; });
                zona.addEventListener('dragleave', () => { zona.style.borderColor = ''; zona.style.background = ''; });
                zona.addEventListener('drop', e => { e.preventDefault(); zona.style.borderColor = ''; zona.style.background = ''; poner(e.dataTransfer.files[0]); });
                document.getElementById('pQuitar').addEventListener('click', () => { inp.value = ''; prev.classList.add('d-none'); zona.classList.remove('d-none'); });
            },
            showCancelButton: true, confirmButtonText: 'Registrar pago', cancelButtonText: 'Cancelar', confirmButtonColor: '#16a34a', focusConfirm: false,
            preConfirm: () => {
                const fd = new FormData();
                fd.append('gasto_id', b.dataset.id);
                fd.append('fecha', document.getElementById('pFecha').value);
                fd.append('metodo_pago', document.getElementById('pMetodo').value);
                fd.append('cuenta_id', document.getElementById('pCuenta').value);
                const a = document.getElementById('pArchivo').files[0];
                if (a) fd.append('archivo_adjunto', a);
                return fetch('includes/gasto_marcar_pagado.php', { method: 'POST', body: fd }).then(r => r.json())
                    .then(d => { if (!d.success) throw new Error(d.error); return d; })
                    .catch(e => Swal.showValidationMessage(e.message));
            }
        }).then(r => { if (r.isConfirmed) Swal.fire({ icon: 'success', title: r.value.message }).then(() => location.reload()); });
    }));
})();
</script>

<?php require_once '../../includes/templates/footer.php'; ?>
