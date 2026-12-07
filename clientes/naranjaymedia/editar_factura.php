<?php
require_once '../../includes/db.php';
require_once '../../includes/session.php';
require_once '../../includes/functions.php';
require_once '../../includes/factura_contrato.php';
require_once '../../includes/moneda_factura.php';

if (!isset($_GET['id']) || !ctype_digit($_GET['id'])) die("ID inválido");
$factura_id = (int)$_GET['id'];
$usuario_id = $_SESSION['usuario_id'];

$establecimiento_activo = $_SESSION['establecimiento_activo'] ?? null;
$nombre_establecimiento = 'No asignado';
if ($establecimiento_activo) {
	$st = $pdo->prepare("SELECT nombre FROM establecimientos WHERE establecimiento_id = ?");
	$st->execute([$establecimiento_activo]);
	$nombre_establecimiento = $st->fetchColumn() ?: 'No asignado';
}

$_SESSION['usuario_rol'] = USUARIO_ROL;

$stmt = $pdo->prepare("SELECT rol, cliente_id FROM usuarios WHERE id=?");
$stmt->execute([$usuario_id]);
$user      = $stmt->fetch();
$es_admin  = in_array($user['rol'], ['admin', 'superadmin']);
$es_superadmin = $user['rol'] === 'superadmin';
$cliente_id = $user['cliente_id'];

$stmt = $pdo->prepare("SELECT * FROM facturas WHERE id=?");
$stmt->execute([$factura_id]);
$factura = $stmt->fetch();
// Solo el superadmin puede abrir facturas de otra empresa (antes cualquier admin podía)
if (!$factura || (!$es_superadmin && (int)$factura['cliente_id'] !== (int)$cliente_id)) die("Acceso no autorizado");
// Listas (receptores, productos) de la empresa de la factura
$cliente_id = (int)$factura['cliente_id'];

$facturaDeclarada = ($factura['estado_declarada'] == 1 || $factura['estado_declarada'] === 'si');
// admin solo si NO está declarada; superadmin siempre puede (con advertencia)
$puedeEditarReceptor = $es_superadmin || ($es_admin && !$facturaDeclarada);

$stmtClientes = $pdo->prepare("SELECT id, nombre, nombre_comercial FROM clientes_factura WHERE cliente_id=?");
$stmtClientes->execute([$cliente_id]);
$clientes = $stmtClientes->fetchAll();

// Solo contratos activos (los vencidos o cancelados no se ofrecen), salvo el que la factura ya tiene asociado
$contratosEdicion = array_values(array_filter(facturaContratosDisponibles($pdo, $cliente_id), fn($c) => $c['estado'] === 'activo' || $c['id'] === (int)($factura['contrato_id'] ?? 0)));
// Mantener visible una asociación histórica aunque ya no sea elegible para nuevas facturas.
if (!empty($factura['contrato_id']) && !array_filter($contratosEdicion, fn($c) => $c['id']==(int)$factura['contrato_id'] && in_array((int)$factura['receptor_id'], $c['receptores'], true))) {
    $contratosEdicion[] = ['id'=>(int)$factura['contrato_id'], 'nombre'=>'Asociación actual (revisar contrato)', 'estado'=>'histórico', 'receptores'=>[(int)$factura['receptor_id']]];
}


// Plan de pagos: lo pagado, lo que falta y qué pago cubre esta factura
$planesFactura = facturaPlanes($pdo, $cliente_id, $contratosEdicion);

$stmtProductos = $pdo->prepare("SELECT p.id, p.nombre, p.precio AS precio_base, p.tipo_isv,
    (SELECT precio_especial FROM precios_especiales WHERE producto_id=p.id AND cliente_id=? LIMIT 1) AS precio_especial
    FROM productos_clientes p WHERE p.cliente_id=?");
$stmtProductos->execute([$cliente_id, $cliente_id]);
$productos = $stmtProductos->fetchAll();

// Precios en dólares: se editan en USD (los de la factura) con su tasa; si no, en lempiras
$mfMoneda = ($factura['moneda'] ?? 'HNL') === 'USD' && (float)($factura['tasa_cambio'] ?? 0) > 0 ? 'USD' : 'HNL';
$mfTasa = $mfMoneda === 'USD' ? (float)$factura['tasa_cambio'] : facturaTasaSugerida($pdo, (int)$factura['cliente_id']);
$mfLabel = 'fe-form-label';
$stmt = $pdo->prepare("SELECT * FROM factura_items_receptor WHERE factura_id=?");
$stmt->execute([$factura_id]);
$items = $stmt->fetchAll();

// Gastos que se le cobran al cliente (hosting, dominio, pauta…): los pendientes y los que ya se cobran en esta factura
require_once '../../includes/gastos_cobrar.php';
// Fecha de emisión: factura anterior y siguiente del talonario para revisar el orden
require_once '../../includes/factura_fechas.php';
$fechaVecinas = facturaVecinas($pdo, $cliente_id, (string)$factura['correlativo']);
$gcCid = (int)$factura['cliente_id'];
$gcGrupo = gastosGrupoDe($pdo, $gcCid, (int)$factura['receptor_id']);
$gcFila = fn($g, $marcado) => ['id' => (int)$g['id'], 'fecha' => $g['fecha'], 'descripcion' => $g['descripcion'] . (count($gcGrupo) > 1 ? ' · a nombre de ' . $g['cliente'] : ''),
    'monto' => (float)$g['monto'], 'pct' => $g['comision_pct'] !== null ? (float)$g['comision_pct'] : null,
    'precio' => $g['comision_pct'] !== null ? round((float)$g['monto'] * (1 + (float)$g['comision_pct'] / 100), 2) : null, 'marcado' => $marcado];
$gcLista = array_merge(array_map(fn($g) => $gcFila($g, true), gastosCobradosEnFactura($pdo, $gcCid, (int)$factura['id'])),
    array_map(fn($g) => $gcFila($g, false), array_filter(gastosPorCobrar($pdo, $gcCid), fn($g) => in_array((int)$g['cobrar_receptor_id'], $gcGrupo, true))));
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

	.fe-page {
		padding: 1.5rem 0 3rem;
	}

	.fe-header {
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

	.fe-header::before {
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

	.fe-header::after {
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

	.fe-card {
		background: var(--surface);
		border: 1px solid var(--border);
		border-radius: var(--radius);
		box-shadow: var(--shadow-sm);
		margin-bottom: 1.25rem;
		overflow: hidden;
	}

	.fe-card-header {
		padding: .9rem 1.4rem;
		border-bottom: 1px solid var(--border);
		background: var(--surface-2);
		display: flex;
		align-items: center;
		gap: .6rem;
		font-weight: 700;
		font-size: .92rem;
	}

	.fe-card-body {
		padding: 1.25rem 1.4rem;
	}

	.producto-item {
		background: var(--surface-2);
		border: 1px solid var(--border);
		border-radius: var(--radius-sm);
		padding: 1rem;
		margin-bottom: .85rem;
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

	.btn-guardar-edit {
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

	.btn-guardar-edit:hover {
		background: var(--navy-dark);
		transform: translateY(-1px);
	}

	.fe-form-label {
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

	.estado-badge {
		display: inline-flex;
		align-items: center;
		gap: .35rem;
		padding: .3rem .8rem;
		border-radius: 20px;
		font-size: .8rem;
		font-weight: 600;
	}

	.est-emitida {
		background: #dbeafe;
		color: #1e40af;
	}

	.est-anulada {
		background: #fee2e2;
		color: #dc2626;
	}

	.est-borrador {
		background: #fef9c3;
		color: #ca8a04;
	}

	.exo-panel {
		background: #fffbeb;
		border: 1.5px solid #fde68a;
		border-radius: var(--radius-sm);
		padding: 1rem;
		margin-top: .5rem;
	}
</style>

<div class="fe-page container-xxl">

	<!-- Header -->
	<div class="fe-header">
		<div>
			<div class="d-flex align-items-center gap-2 mb-1">
				<a href="lista_facturas" class="btn btn-sm"
					style="color:#fff;border-color:rgba(255,255,255,.4);background:rgba(255,255,255,.12)">
					<i class="bi bi-arrow-left me-1"></i>Volver
				</a>
			</div>
			<h4 style="font-size:1.35rem;font-weight:700;margin:0">
				<i class="bi bi-pencil-square me-2"></i>Editar Factura #<?= htmlspecialchars($factura['correlativo']) ?>
			</h4>
			<p style="font-size:.82rem;opacity:.8;margin:.25rem 0 0">Los cambios recalculan totales e inventario.</p>
		</div>
	</div>

	<form id="formEditar" action="guardar_factura_editada" method="POST">
		<input type="hidden" name="factura_id" value="<?= $factura_id ?>">

		<div class="row g-4">
			<div class="col-lg-8">

				<!-- Cliente -->
				<div class="fe-card">
					<div class="fe-card-header"><i class="bi bi-person-fill text-primary"></i>Cliente y Contrato</div>
					<div class="fe-card-body">
                        <div class="row g-3"><div class="col-12">
                        <label for="receptorSelect" class="fe-form-label">Cliente (Receptor)</label>
						<select name="receptor_id" id="receptorSelect" class="form-select" data-buscar
							data-original="<?= $factura['receptor_id'] ?>" <?= $puedeEditarReceptor ? '' : 'disabled' ?>>
							<?php foreach ($clientes as $cl): ?>
								<option value="<?= $cl['id'] ?>" <?= $cl['id'] == $factura['receptor_id'] ? 'selected' : '' ?>>
									<?= htmlspecialchars($cl['nombre']) ?><?= !empty($cl['nombre_comercial']) ? ' · ' . htmlspecialchars($cl['nombre_comercial']) : '' ?></option>
							<?php endforeach; ?>
						</select>
						<?php if ($puedeEditarReceptor): ?>
							<small class="text-muted"><i class="bi bi-exclamation-triangle-fill text-warning me-1"></i>Puedes
								cambiar el receptor. Se te pedirá confirmación porque afecta datos legales de la
								factura.</small>
						<?php elseif ($facturaDeclarada && $es_admin): ?>
							<small class="text-muted"><i class="bi bi-lock-fill text-danger me-1"></i>Esta factura ya fue
								<strong>declarada</strong> ante SAR: el receptor ya no se puede cambiar (solo un superadmin
								puede hacerlo).</small>
						<?php else: ?>
							<small class="text-muted"><i class="bi bi-lock me-1"></i>El receptor no se puede cambiar al
								editar una factura.</small>
						<?php endif; ?>
                        </div><div class="col-12">
                        <label for="contratoSelect" class="fe-form-label">Contrato asociado <span class="text-muted">Opcional</span></label>
                        <select name="contrato_id" id="contratoSelect" class="form-select" data-buscar <?= $es_admin ? '' : 'disabled' ?>>
                            <option value="">— Sin contrato (factura directa) —</option>
                            <?php foreach ($contratosEdicion as $ct): if (!in_array((int)$factura['receptor_id'], $ct['receptores'], true)) continue; ?>
                            <option value="<?= $ct['id'] ?>" <?= (int)$factura['contrato_id'] === $ct['id'] ? 'selected' : '' ?>><?= htmlspecialchars($ct['etiquetas'][(int)$factura['receptor_id']] ?? '#'.$ct['id'].' · '.$ct['nombre'].' · '.$ct['estado']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" id="contratoAyuda">Selecciona el contrato al que corresponde o «Sin contrato». La asociación se guarda al guardar la factura. Si marcás un pago del plan, la primera línea toma su monto.</div>
                        <div id="bloquePlan" class="border rounded p-3 mt-2 small" style="background:#f8fafc" hidden></div>
                        </div>
                        <?php if ($gcLista): $gcE = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8'); ?>
                        <div class="col-12">
                            <input type="hidden" name="gastos_cobrar_form" value="1">
                            <div class="alert alert-warning mb-0 py-2 small">
                                <div class="fw-semibold mb-1"><i class="bi bi-arrow-repeat me-1"></i>Gastos de cobrarle a este cliente</div>
                                <?php foreach ($gcLista as $g): ?>
                                <div class="form-check"><input class="form-check-input" type="checkbox" name="gastos_cobrar[]" value="<?= (int)$g['id'] ?>" id="gc<?= (int)$g['id'] ?>" data-desc="<?= $gcE($g['descripcion']) ?>" data-precio="<?= $g['precio'] ?? $g['monto'] ?>" <?= $g['marcado'] ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="gc<?= (int)$g['id'] ?>"><?= $gcE($g['descripcion']) ?> · <?= date('d/m/Y', strtotime($g['fecha'])) ?> · costo <strong>L <?= number_format($g['monto'], 2) ?></strong><?= $g['precio'] !== null ? ' → cobrar <strong>L ' . number_format($g['precio'], 2) . '</strong> (+' . rtrim(rtrim(number_format($g['pct'], 2), '0'), '.') . ' %)' : '' ?><?= $g['marcado'] ? ' <span class="badge text-bg-success">cobrado en esta factura</span>' : '' ?></label></div>
                                <?php endforeach; ?>
                                <div class="text-muted mt-1">Al marcarlo se agrega su línea al detalle (revisa producto y precio). Si desmarcas uno, vuelve a quedar pendiente de cobrar.</div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php $pgCid = (int)$factura['cliente_id']; $pgActual = $factura['programa_id'] ?? null; $pgLabel = 'fe-form-label'; $pgSelect = 'form-select'; $pgReceptor = 'receptorSelect'; require '../../includes/templates/programa_campo.php'; ?>
                        <script>
                            document.getElementById('contratoSelect').addEventListener('change', function () {
                                const ct = (<?= json_encode(array_column($contratosEdicion, 'programa_id', 'id')) ?>)[this.value];
                                if (this.value && window.ProgramaElegir) ProgramaElegir(ct || null);
                            });
                        </script>
                        </div>
                    </div>
                </div>

				<!-- Fecha y condición -->
				<div class="fe-card">
					<div class="fe-card-header"><i class="bi bi-calendar3 text-primary"></i>Datos de Emisión</div>
					<div class="fe-card-body">
						<div class="row g-3">
							<div class="col-md-6">
								<label class="fe-form-label">Fecha de emisión</label>
								<?php // Si la fecha guardada sigue el orden con la anterior y la siguiente se conserva; si no, se propone la de hoy y debajo se explica y se sugiere otra
								$feGuardada = date('Y-m-d H:i', strtotime($factura['fecha_emision']));
								$feEnOrden = (!$fechaVecinas['anterior'] || $feGuardada >= $fechaVecinas['anterior']['fecha'])
									&& (!$fechaVecinas['siguiente'] || $feGuardada <= $fechaVecinas['siguiente']['fecha']); ?>
								<input type="datetime-local" name="fecha_emision" id="fechaEmision" class="form-control"
									value="<?= $feEnOrden ? date('Y-m-d\TH:i', strtotime($feGuardada)) : date('Y-m-d\TH:i') ?>"
									<?= !$es_admin ? 'readonly' : '' ?>>
								<div class="form-text"><?= $feEnOrden ? 'Fecha guardada de la factura.' : 'Fecha que tenía: ' . date('d/m/Y h:i a', strtotime($factura['fecha_emision'])) . ' (no sigue el orden).' ?></div>
							</div>
							<div class="col-md-6">
								<label class="fe-form-label">Condición de pago</label>
								<select name="condicion_pago" class="form-select">
									<?php $condActual = strtolower((string)$factura['condicion_pago']); ?>
									<option value="contado" <?= $condActual === 'contado' ? 'selected' : '' ?>>
										Contado</option>
									<option value="credito" <?= $condActual === 'credito' ? 'selected' : '' ?>>
										Crédito</option>
								</select>
							</div>
							<?php if (facturaMonedaDisponible($pdo)) require '../../includes/templates/moneda_factura.php'; ?>
						</div>
					</div>
				</div>

				<!-- Exoneración -->
				<div class="fe-card">
					<div class="fe-card-header"><i class="bi bi-shield-check text-warning"></i>Exoneración</div>
					<div class="fe-card-body">
						<div class="form-check mb-2">
							<input type="checkbox" class="form-check-input" name="exonerado" id="exonerado"
								<?= $factura['exonerado'] ? 'checked' : '' ?>>
							<label class="form-check-label fw-semibold" for="exonerado">Factura exonerada (ISV =
								0)</label>
						</div>
						<div id="campos-exoneracion" class="exo-panel"
							style="<?= $factura['exonerado'] ? 'display:block' : 'display:none' ?>">
							<div class="row g-3">
								<div class="col-md-4"><label class="fe-form-label">Orden de compra exenta</label><input
										type="text" name="orden_compra_exenta" class="form-control"
										value="<?= htmlspecialchars((string)$factura['orden_compra_exenta']) ?>"></div>
								<div class="col-md-4"><label class="fe-form-label">Constancia de
										exoneración</label><input type="text" name="constancia_exoneracion"
										class="form-control"
										value="<?= htmlspecialchars((string)$factura['constancia_exoneracion']) ?>"></div>
								<div class="col-md-4"><label class="fe-form-label">Registro SAG</label><input
										type="text" name="registro_sag" class="form-control"
										value="<?= htmlspecialchars((string)$factura['registro_sag']) ?>"></div>
							</div>
						</div>
					</div>
				</div>

				<!-- Productos -->
				<div class="fe-card">
					<div class="fe-card-header d-flex justify-content-between align-items-center">
						<span><i class="bi bi-cart3 text-primary me-2"></i>Productos / Servicios</span>
						<button type="button" class="btn btn-sm btn-outline-primary" id="agregar-producto">
							<i class="bi bi-plus-circle me-1"></i>Agregar línea
						</button>
					</div>
					<div class="fe-card-body">
						<!-- Template oculto -->
						<div id="producto-template" style="display:none">
							<div class="producto-item">
								<div class="row g-2 align-items-end">
									<div class="col-md-5"><label class="fe-form-label">Producto</label>
										<select name="productos[0][id]" class="form-select" data-buscar>
											<option value="">Seleccione producto</option>
											<?php foreach ($productos as $prod):
												$precio = $prod['precio_especial'] !== null ? $prod['precio_especial'] : $prod['precio_base'];
											?><option value="<?= $prod['id'] ?>" data-precio="<?= $precio ?>"
													data-precio-base="<?= $prod['precio_base'] ?>"
													data-isv="<?= $prod['tipo_isv'] ?>">
													<?= htmlspecialchars($prod['nombre']) ?> -
													L<?= number_format($prod['precio_base'], 2) ?></option>
											<?php endforeach; ?>
										</select>
									</div>
									<div class="col-md-2"><label class="fe-form-label">Cantidad</label><input
											type="number" name="productos[0][cantidad]" class="form-control" min="1"
											value="1"></div>
									<div class="col-md-2"><label class="fe-form-label">Precio Unit. (<span class="mf-sim"><?= $mfMoneda === 'USD' ? 'USD' : 'L' ?></span>)</label><input
											type="number" step="0.01" name="productos[0][precio_unitario]"
											class="form-control precio-unitario" value="0.00"></div>
									<div class="col-md-2"><label class="fe-form-label">Subtotal</label><input
											type="number" step="0.01" name="productos[0][precio]"
											class="form-control subtotal-producto" value="0.00"></div>
									<div class="col-md-1 d-flex align-items-end"><button type="button"
											class="btn btn-outline-danger btn-sm w-100 remove-producto"><i
												class="bi bi-trash3"></i></button></div>
									<div class="col-12 mt-1"><textarea name="productos[0][descripcion_html]"
											class="form-control form-control-sm" rows="1"
											placeholder="Detalles / Descripción"></textarea></div>
									<div class="col-12"><small class="precio-sugerido text-muted"></small></div>
								</div>
							</div>
						</div>

						<!-- Ítems existentes -->
						<div id="productos-container">
							<?php foreach ($items as $index => $item): ?>
								<div class="producto-item">
									<div class="row g-2 align-items-end">
										<div class="col-md-5"><label class="fe-form-label">Producto</label>
											<select name="productos[<?= $index ?>][id]" class="form-select" required data-buscar>
												<option value="">Seleccione producto</option>
												<?php foreach ($productos as $prod):
													$precio = $prod['precio_especial'] !== null ? $prod['precio_especial'] : $prod['precio_base'];
												?><option value="<?= $prod['id'] ?>" data-precio="<?= $precio ?>"
														data-precio-base="<?= $prod['precio_base'] ?>"
														data-isv="<?= $prod['tipo_isv'] ?>"
														<?= $prod['id'] == $item['producto_id'] ? 'selected' : '' ?>>
														<?= htmlspecialchars($prod['nombre']) ?> - Estándar:
														L<?= number_format($prod['precio_base'], 2) ?><?php if ($prod['precio_especial'] !== null): ?>
														| Especial:
														L<?= number_format($prod['precio_especial'], 2) ?><?php endif; ?>
													</option><?php endforeach; ?>
											</select>
										</div>
										<div class="col-md-2"><label class="fe-form-label">Cantidad</label><input
												type="number" name="productos[<?= $index ?>][cantidad]" class="form-control"
												min="1" value="<?= $item['cantidad'] ?>" required></div>
										<div class="col-md-2"><label class="fe-form-label">Precio Unit. (<span class="mf-sim"><?= $mfMoneda === 'USD' ? 'USD' : 'L' ?></span>)</label><input
												type="number" step="0.01" name="productos[<?= $index ?>][precio_unitario]"
												class="form-control precio-unitario"
												value="<?= $puVer = ($mfMoneda === 'USD' && $item['precio_usd'] !== null ? (float)$item['precio_usd'] : (float)$item['precio_unitario']) ?>"></div>
										<div class="col-md-2"><label class="fe-form-label">Subtotal</label><input
												type="number" step="0.01" name="productos[<?= $index ?>][precio]"
												class="form-control subtotal-producto"
												value="<?= round($item['cantidad'] * $puVer, 2) ?>"></div>
										<div class="col-md-1 d-flex align-items-end"><button type="button"
												class="btn btn-outline-danger btn-sm w-100 remove-producto"><i
													class="bi bi-trash3"></i></button></div>
										<div class="col-12 mt-1"><textarea name="productos[<?= $index ?>][descripcion_html]"
												class="form-control form-control-sm" rows="1"
												placeholder="Detalles / Descripción"><?= htmlspecialchars($item['descripcion_html'] ?? '') ?></textarea>
										</div>
										<div class="col-12"><small class="precio-sugerido text-muted">Precio sugerido:
												L<?= number_format($item['cantidad'] * $item['precio_unitario'], 2) ?></small>
										</div>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
				</div>

				<!-- Estado -->
				<div class="fe-card">
					<div class="fe-card-header"><i class="bi bi-toggles text-secondary"></i>Estado de la Factura</div>
					<div class="fe-card-body">
						<div class="row g-3 align-items-center">
							<div class="col-md-4">
								<label class="fe-form-label">Estado</label>
								<select name="estado" id="estado" class="form-select">
									<?php foreach (['emitida', 'anulada', 'borrador'] as $e): ?>
										<option value="<?= $e ?>" <?= $factura['estado'] === $e ? 'selected' : '' ?>>
											<?= ucfirst($e) ?></option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="col-md-2 d-flex align-items-end pb-1">
								<div class="form-check">
									<input class="form-check-input" type="checkbox" id="estado_declarada"
										name="estado_declarada" <?= $factura['estado_declarada'] ? 'checked' : '' ?>>
									<label class="form-check-label" for="estado_declarada">Declarada</label>
								</div>
							</div>
							<div class="col-md-2 d-flex align-items-end pb-1">
								<div class="form-check">
									<input class="form-check-input" type="checkbox" id="pagada" name="pagada"
										<?= $factura['pagada'] ? 'checked' : '' ?>>
									<label class="form-check-label" for="pagada">Pagada</label>
								</div>
							</div>
							<div class="col-md-3 d-flex align-items-end pb-1">
								<div class="form-check">
									<input class="form-check-input" type="checkbox" id="enviada_receptor"
										name="enviada_receptor" <?= $factura['enviada_receptor'] ? 'checked' : '' ?>>
									<label class="form-check-label" for="enviada_receptor">Enviada al cliente</label>
								</div>
							</div>
						</div>
					</div>
				</div>

				<?php require_once '../../includes/comisiones.php'; $cmCid = (int)$factura['cliente_id']; $cmActual = comisionDeFactura($pdo, (int)$factura['cliente_id'], (int)$factura['id']); $cmCard = 'fe-card'; $cmLabel = 'fe-form-label'; require '../../includes/templates/comision_campo.php'; ?>
			</div><!-- /col-lg-8 -->

			<!-- Totales sidebar -->
			<div class="col-lg-4">
				<div class="fe-card" style="position:sticky;top:calc(var(--app-topbar-h) + 1rem);">
					<div class="fe-card-header"><i class="bi bi-receipt text-success me-1"></i>Resumen de Totales</div>
					<div class="fe-card-body">
						<div class="totales-row"><span class="totales-label">Subtotal</span><span class="totales-val"
								id="disp_subtotal">L <?= $factura['subtotal'] ?></span></div>
						<div class="totales-row"><span class="totales-label">Importe Gravado 15%</span><span
								class="totales-val" id="disp_ig15">L <?= $factura['importe_gravado_15'] ?></span></div>
						<div class="totales-row"><span class="totales-label">Importe Gravado 18%</span><span
								class="totales-val" id="disp_ig18">L <?= $factura['importe_gravado_18'] ?></span></div>
						<div class="totales-row"><span class="totales-label">ISV 15%</span><span class="totales-val"
								id="disp_isv15">L <?= $factura['isv_15'] ?></span></div>
						<div class="totales-row"><span class="totales-label">ISV 18%</span><span class="totales-val"
								id="disp_isv18">L 0.00</span></div>
						<div class="totales-row total-final"><span class="totales-label"
								style="color:var(--navy)">TOTAL</span><span class="totales-val fs-5" id="disp_total"
								style="color:var(--navy)">L <?= $factura['total'] ?></span></div>
						<div class="mt-3 p-2 rounded-2"
							style="background:#eff6ff;border:1px solid #bfdbfe;font-size:.78rem;color:#1e40af;font-style:italic;"
							id="disp_letras"><?= htmlspecialchars($factura['monto_letras']) ?></div>
						<div class="totales-row mt-2 mf-usd" <?= $mfMoneda !== 'USD' ? 'hidden' : '' ?>><span class="totales-label">Total en dólares</span><span class="totales-val" id="mfTotalUsd">$ <?= number_format((float)($factura['total_usd'] ?? 0), 2) ?></span></div>

						<!-- Hidden para POST -->
						<input type="hidden" name="subtotal" id="h_subtotal" value="<?= $factura['subtotal'] ?>">
						<input type="hidden" name="importe_gravado_15" id="h_ig15"
							value="<?= $factura['importe_gravado_15'] ?>">
						<input type="hidden" name="importe_gravado_18" id="h_ig18"
							value="<?= $factura['importe_gravado_18'] ?>">
						<input type="hidden" name="isv_15" id="h_isv15" value="<?= $factura['isv_15'] ?>">
						<input type="hidden" name="isv_18" id="h_isv18" value="0">
						<input type="hidden" name="total" id="h_total" value="<?= $factura['total'] ?>">
						<input type="hidden" name="monto_letras" id="h_letras"
							value="<?= htmlspecialchars($factura['monto_letras']) ?>">
					</div>
					<div class="p-3 border-top d-flex gap-2">
						<button type="submit" class="btn-guardar-edit flex-grow-1" id="btnGuardar">
							<i class="bi bi-floppy-fill me-1"></i>Guardar Cambios
						</button>
						<a href="lista_facturas" class="btn btn-outline-secondary">Cancelar</a>
					</div>
				</div>
			</div>

		</div><!-- /row -->
	<div class="card border-0 shadow-sm my-3"><div class="card-body">
<input type="hidden" name="subsanacion_presente" value="1">
<label class="form-label" for="requiereSubsanacion">Estado de subsanación</label>
<select class="form-select mb-2" name="requiere_subsanacion" id="requiereSubsanacion">
<?php foreach ([0 => 'Sin subsanación', 1 => 'Requiere subsanación', 2 => 'Subsanada'] as $valorSub => $textoSub): ?>
<option value="<?= $valorSub ?>" <?= (int)($factura['requiere_subsanacion'] ?? 0) === $valorSub ? 'selected' : '' ?>><?= $textoSub ?></option>
<?php endforeach; ?>
</select>
<div class="form-text mb-3">Solo las pendientes de subsanación se excluyen de la alerta de no declaradas. Marcar como subsanada no equivale a declararla. Explica el seguimiento en las notas internas.</div>
<label class="form-label fw-semibold" for="notasInternas">Notas internas</label>
<textarea class="form-control" id="notasInternas" name="notas_internas" rows="3" maxlength="5000" placeholder="Seguimiento, acuerdos o información interna…"><?= htmlspecialchars($factura['notas_internas'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
<div class="form-text">Solo para uso interno. No se incluyen en el PDF ni en los correos al cliente. Máximo 5,000 caracteres.</div>
</div></div>
</form>
</div>

<script src="../../clientes/js/moneda-factura.js?v=<?= @filemtime(__DIR__ . '/../js/moneda-factura.js') ?>"></script>
<script src="../../clientes/js/gastos-cobrar-filas.js?v=<?= @filemtime(__DIR__ . '/../js/gastos-cobrar-filas.js') ?>"></script>
<script src="../../clientes/js/factura-fecha-orden.js?v=<?= @filemtime(__DIR__ . '/../js/factura-fecha-orden.js') ?>"></script>
<script>
	// Fecha de emisión: en orden con la factura anterior y la siguiente del talonario (si no, explica y sugiere una)
	FacturaFechaOrden({ form: document.getElementById('formEditar'), input: document.getElementById('fechaEmision'),
		vecinas: () => (<?= json_encode($fechaVecinas, JSON_HEX_TAG) ?>), original: <?= json_encode(date('Y-m-d H:i', strtotime($factura['fecha_emision']))) ?> });
	// Moneda de los precios (en dólares se convierten el precio unitario y el subtotal de cada línea)
	const MF = MonedaFactura({ precios: () => [...document.querySelectorAll('#productos-container input.precio-unitario, #productos-container input.subtotal-producto')], recalcular: () => calcularTotalYLetra() });
	// Gastos de cobrarle al cliente: al marcarlo se agrega su línea al detalle (y al desmarcarlo se quita)
	GastosCobrarFilas({ agregar: () => document.getElementById('agregar-producto').click(), recalcular: () => calcularTotalYLetra(), aMoneda: l => MF.desdeLempiras(l) });
	/* ── Exoneración ─────────────────────────────────────────────────────────── */
	document.getElementById('exonerado').addEventListener('change', function() {
		document.getElementById('campos-exoneracion').style.display = this.checked ? 'block' : 'none';
		calcularTotalYLetra();
	});

	/* La plantilla oculta de una línea nueva no debe enviarse: si no, al borrar la línea 1 sus campos vacíos (productos[0]) pasaban como «Línea 1: producto inválido» */
	document.querySelectorAll('#producto-template input, #producto-template select, #producto-template textarea').forEach(el => el.disabled = true);
	/* Las líneas se numeran seguidas (0, 1, 2…) para que borrar una no deje huecos ni repita números */
	function renumerarLineas() {
		document.querySelectorAll('#productos-container .producto-item').forEach((it, i) =>
			it.querySelectorAll('[name]').forEach(el => { el.name = el.name.replace(/^productos\[\d+\]/, `productos[${i}]`); }));
	}

	/* ── Agregar producto (desde template) ───────────────────────────────────── */
	document.getElementById('agregar-producto').addEventListener('click', function() {
		const contenedor = document.getElementById('productos-container');
		const template = document.getElementById('producto-template');
		let baseItem = contenedor.querySelector('.producto-item');
		if (!baseItem) baseItem = template.querySelector('.producto-item');
		if (!baseItem) return;
		const nuevo = baseItem.cloneNode(true);
		delete nuevo.dataset.gc;   // la línea de un gasto por cobrar es solo la original
		const index = contenedor.querySelectorAll('.producto-item').length;
		nuevo.querySelectorAll('input,select,textarea').forEach(el => {
			el.disabled = false;
			if (el.name?.includes('[cantidad]')) el.value = 1;
			else if (el.name?.includes('[precio_unitario]') || el.name?.includes('[precio]')) el.value =
				'0.00';
			else if (el.tagName === 'SELECT') el.selectedIndex = 0;
			else if (el.tagName === 'TEXTAREA') el.value = '';
			if (el.name) el.name = el.name.replace(/\[\d+\]/, `[${index}]`);
		});
		const sp = nuevo.querySelector('.precio-sugerido');
		if (sp) sp.textContent = '';
		contenedor.appendChild(nuevo);
		calcularTotalYLetra();
	});

	/* ── Eliminar producto ───────────────────────────────────────────────────── */
	document.getElementById('productos-container').addEventListener('click', function(e) {
		if (e.target.closest('.remove-producto')) {
			if (document.querySelectorAll('#productos-container .producto-item').length > 1) {
				e.target.closest('.producto-item').remove();
				renumerarLineas();
				calcularTotalYLetra();
			}
		}
	});

	/* ── Cambio de producto → prellenar precio ───────────────────────────────── */
	document.getElementById('productos-container').addEventListener('change', function(e) {
		if (e.target.tagName === 'SELECT' && e.target.name.includes('[id]')) {
			const sel = e.target.selectedOptions[0];
			const item = e.target.closest('.producto-item');
			const precio = MF.desdeLempiras(parseFloat(sel.getAttribute('data-precio')) || 0);
			const precioBase = parseFloat(sel.getAttribute('data-precio-base')) || 0;
			const cantidad = parseFloat(item.querySelector('input[name$="[cantidad]"]').value) || 1;
			const puInput = item.querySelector('input[name$="[precio_unitario]"]');
			const stInput = item.querySelector('input[name$="[precio]"]');
			const spEl = item.querySelector('.precio-sugerido');
			if (puInput) puInput.value = precio.toFixed(2);
			if (stInput) stInput.value = (precio * cantidad).toFixed(2);
			if (spEl) spEl.textContent = precio > 0 ? `Precio sugerido: L${(precioBase*cantidad).toFixed(2)}` : '';
			calcularTotalYLetra();
		}
	});

	document.getElementById('productos-container').addEventListener('input', function(e) {
		const item = e.target.closest('.producto-item');
		if (!item) return;

		const cantInp = item.querySelector('input[name$="[cantidad]"]');
		const puInp   = item.querySelector('input.precio-unitario');
		const stInp   = item.querySelector('input.subtotal-producto');
		const cantidad = parseFloat(cantInp?.value) || 0;

		// Cambió cantidad o precio unitario → recalcular subtotal de la línea
		if (e.target === cantInp || e.target === puInp) {
			const pu = parseFloat(puInp?.value) || 0;
			if (stInp) stInp.value = (cantidad * pu).toFixed(2);
		}
		// El usuario editó el subtotal directamente → recalcular precio unitario
		else if (e.target === stInp) {
			const sub = parseFloat(stInp.value) || 0;
			if (puInp && cantidad > 0) puInp.value = (sub / cantidad).toFixed(2);
		}

		calcularTotalYLetra();
	});

	/* ── Calcular totales ────────────────────────────────────────────────────── */
	function calcularTotalYLetra() {
		let sub = 0,
			g15 = 0,
			g18 = 0,
			i15 = 0,
			i18 = 0,
			usd = 0;
		const exo = document.getElementById('exonerado').checked;
		// Redondeo a centavos por línea, igual que el servidor (17,391.30 × 15 % = 2,608.70, no 2,608.69)
		const r2 = n => Math.round(Number(Number(n).toPrecision(15) + "e2")) / 100;   // como round() de PHP
		document.querySelectorAll('#productos-container .producto-item').forEach(item => {
			const cantidad = parseFloat(item.querySelector('input[name$="[cantidad]"]').value) || 0;
			const puInput = item.querySelector('input[name$="[precio_unitario]"]');
			const stInput = item.querySelector('input[name$="[precio]"]');
			// Usar precio_unitario si está disponible, si no usar precio/cantidad
			let pu = puInput ? (parseFloat(puInput.value) || 0) : 0;
			if (!pu && stInput && cantidad) pu = (parseFloat(stInput.value) || 0) / cantidad;
			const tu = r2(cantidad * pu);
			pu = MF.lempiras(pu);   // en dólares: a lempiras con la tasa, como el servidor
			const t = r2(cantidad * pu);
			sub += t;
			const vIsv = parseInt(item.querySelector('select[name$="[id]"]')?.selectedOptions[0]?.getAttribute('data-isv')) || 0;
			usd += tu + (exo ? 0 : vIsv === 15 ? r2(tu * .15) : vIsv === 18 ? r2(tu * .18) : 0);
			if (!exo) {
				const sel = item.querySelector('select[name$="[id]"]');
				const v = parseInt(sel?.selectedOptions[0]?.getAttribute('data-isv')) || 0;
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
		document.getElementById('disp_subtotal').textContent = fmt(sub);
		document.getElementById('disp_ig15').textContent = fmt(g15);
		document.getElementById('disp_ig18').textContent = fmt(g18);
		document.getElementById('disp_isv15').textContent = fmt(i15);
		document.getElementById('disp_isv18').textContent = fmt(i18);
		document.getElementById('disp_total').textContent = fmt(total);
		const letras = numeroALetras(total);
		document.getElementById('disp_letras').textContent = letras;
		// Ocultos
		document.getElementById('h_subtotal').value = sub.toFixed(2);
		document.getElementById('h_ig15').value = g15.toFixed(2);
		document.getElementById('h_ig18').value = g18.toFixed(2);
		document.getElementById('h_isv15').value = i15.toFixed(2);
		document.getElementById('h_isv18').value = i18.toFixed(2);
		document.getElementById('h_total').value = total.toFixed(2);
		document.getElementById('h_letras').value = letras;
	}

	/* ── Submit con confirmación (motivo + credenciales) ─────────────────────── */
    const camposEstadoMotivo = ['estado', 'pagada', 'estado_declarada', 'enviada_receptor', 'requiereSubsanacion'];
    const leerEstadoMotivo = id => {
        const campo = document.getElementById(id);
        return !campo ? null : (campo.type === 'checkbox' ? (campo.checked ? 'Sí' : 'No') : campo.selectedOptions[0].textContent.trim());
    };
    const estadosInicialesMotivo = Object.fromEntries(camposEstadoMotivo.map(id => [id, leerEstadoMotivo(id)]));
    // Otros datos que cambian y van al motivo sugerido: cliente, fecha de emisión, condición y total
    const textoSel = el => el ? (el.selectedOptions[0]?.textContent || '').trim() : '';
    const verFecha = v => v ? v.slice(8, 10) + '/' + v.slice(5, 7) + '/' + v.slice(0, 4) + ' ' + v.slice(11, 16) : '';
    const elRecep = document.getElementById('receptorSelect'), elCond = document.querySelector('[name="condicion_pago"]'), elTotal = document.getElementById('h_total');
    const inicialesMotivo = { receptor: textoSel(elRecep), fecha: <?= json_encode(date('Y-m-d\TH:i', strtotime($factura['fecha_emision']))) ?>, cond: textoSel(elCond), total: parseFloat(elTotal.value) || 0 };
    const cambiosDatos = () => {
        const c = [], fe = document.getElementById('fechaEmision').value, tot = parseFloat(elTotal.value) || 0;
        if (textoSel(elRecep) !== inicialesMotivo.receptor) c.push('Cliente: ' + inicialesMotivo.receptor + ' → ' + textoSel(elRecep));
        if (fe.slice(0, 16) !== inicialesMotivo.fecha) c.push('Fecha de emisión: ' + verFecha(inicialesMotivo.fecha) + ' → ' + verFecha(fe));
        if (textoSel(elCond) !== inicialesMotivo.cond) c.push('Condición: ' + inicialesMotivo.cond + ' → ' + textoSel(elCond));
        if (Math.abs(tot - inicialesMotivo.total) > 0.004) c.push('Total: ' + inicialesMotivo.total.toFixed(2) + ' → ' + tot.toFixed(2));
        return c;
    };
	document.getElementById('formEditar').addEventListener('submit', function(e) {
		e.preventDefault();
		Swal.fire({
			title: '¿Guardar cambios en la factura?',
			html: `<input type="text"     id="motivo"  class="swal2-input" placeholder="Motivo (obligatorio)">
              <input type="text"     id="usuario" class="swal2-input" placeholder="Usuario admin/superadmin">
              <input type="password" id="clave"   class="swal2-input" placeholder="Contraseña">`,
			focusConfirm: false,
			showCancelButton: true,
			confirmButtonText: 'Confirmar',
			confirmButtonColor: '#1e40af',
            didOpen: () => {
                const etiquetas = {estado:'Estado', pagada:'Pagada', estado_declarada:'Declarada', enviada_receptor:'Enviada', requiereSubsanacion:'Subsanación'};
                const cambios = camposEstadoMotivo.filter(id => leerEstadoMotivo(id) !== estadosInicialesMotivo[id]).map(id => etiquetas[id] + ': ' + estadosInicialesMotivo[id] + ' → ' + leerEstadoMotivo(id));
                const datos = cambiosDatos();
                document.getElementById('motivo').value = [cambios.length ? 'Cambio de estado: ' + cambios.join('; ') + '.' : '', datos.length ? 'Cambios: ' + datos.join('; ') + '.' : ''].filter(Boolean).join(' ');
            },
			preConfirm: () => {
				const m = document.getElementById('motivo').value.trim();
				const u = document.getElementById('usuario').value.trim();
				const c = document.getElementById('clave').value.trim();
				if (!m || !u || !c) {
					Swal.showValidationMessage('Todos los campos son obligatorios.');
					return false;
				}
				return {
					motivo: m,
					usuario: u,
					clave: c
				};
			}
		}).then(result => {
			if (!result.isConfirmed) return;
			const form = document.getElementById('formEditar');
			[{
				name: 'motivo',
				val: result.value.motivo
			}, {
				name: 'usuario_autoriza',
				val: result.value.usuario
			}, {
				name: 'clave_autoriza',
				val: result.value.clave
			}]
			.forEach(({
				name,
				val
			}) => {
				const i = document.createElement('input');
				i.type = 'hidden';
				i.name = name;
				i.value = val;
				form.appendChild(i);
			});
			const btn = document.getElementById('btnGuardar');
			btn.disabled = true;
			btn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i>Guardando...';
			fetch('guardar_factura_editada', {
					method: 'POST',
					body: new FormData(form)
				})
                .then(async r => {
                    if (r.redirected && new URL(r.url).pathname.endsWith('/lista_facturas') && new URL(r.url).searchParams.get('success') === '1') return '';
                    const texto = new DOMParser().parseFromString(await r.text(), 'text/html').body.textContent.trim();
                    throw new Error(texto || 'No se pudo guardar la factura.');
                }).then(resp => {
					const errores = ['Usuario o contraseña incorrecta', 'Solo un admin o superadmin',
						'Todos los campos de autorización son obligatorios',
						'Factura no encontrada', 'Acceso no autorizado', 'Error al guardar cambios'
					];
					const hit = errores.find(e => resp.includes(e));
					if (hit) {
						Swal.fire('Error', hit, 'error');
					} else {
						Swal.fire({
							icon: 'success',
							title: '¡Éxito!',
							text: 'Factura editada correctamente.',
							timer: 1800,
							showConfirmButton: false
						}).then(() => window.location.href = 'lista_facturas?success=1');
					}
					btn.disabled = false;
					btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i>Guardar Cambios';
				}).catch(err => {
					Swal.fire('Error', 'Error en la petición: ' + err.message, 'error');
					btn.disabled = false;
					btn.innerHTML = '<i class="bi bi-floppy-fill me-1"></i>Guardar Cambios';
				});
		});
	});

	/* ── Cargar productos del receptor vía AJAX (al abrir) ───────────────────── */
	document.addEventListener('DOMContentLoaded', () => {
		calcularTotalYLetra();
		const receptorId = <?= json_encode($factura['receptor_id']) ?>;
		if (!receptorId) return;
		fetch(`../../includes/api/productos_por_receptor.php?receptor_id=${receptorId}`)
			.then(r => r.json()).then(prods => {
				if (!Array.isArray(prods) || !prods.length) return;
				document.querySelectorAll('select[name$="[id]"]').forEach(sel => {
					const selVal = sel.value;
					const frag = document.createDocumentFragment();
					const opt0 = new Option('Seleccione producto', '');
					frag.appendChild(opt0);
					prods.forEach(prod => {
						const o = new Option(`${prod.nombre} - L${(+prod.precio).toFixed(2)}`,
							prod.id);
						o.dataset.precio = prod.precio;
						o.dataset.precioBase = prod.precio;
						o.dataset.isv = prod.tipo_isv;
						if (+prod.id === +selVal) o.selected = true;
						frag.appendChild(o);
					});
					sel.replaceChildren(frag);
				});
			}).catch(err => console.error('Error cargando productos por receptor:', err));
	});

    const contratosFactura = <?= json_encode($contratosEdicion, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
    function actualizarContratosFactura(receptor) {
        const sel = document.getElementById('contratoSelect'), previo = sel.value;
        sel.replaceChildren(new Option('— Sin contrato (factura directa) —', ''));
        contratosFactura.filter(c => c.receptores.includes(Number(receptor))).forEach(c => {
            sel.add(new Option(c.etiquetas?.[Number(receptor)] || `#${c.id} · ${c.nombre} · ${c.estado}`, c.id));
        });
        if ([...sel.options].some(o => o.value === previo)) sel.value = previo;
        sel.dispatchEvent(new Event('change', {bubbles:true}));
        document.getElementById('contratoAyuda').textContent = previo && sel.value !== previo
            ? 'El contrato anterior no corresponde al nuevo cliente. Selecciona otro contrato o guarda como factura directa.'
            : 'La asociación se guarda con la factura; no cambia productos ni importes.';
    }

    /* ── Contrato con plan de pagos → lo pagado, lo que falta y qué pago cubre esta factura ── */
    (() => {
        const PLANES = <?= json_encode((object)$planesFactura, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
        const ESTA = <?= (int)$factura['id'] ?>, PUEDE_LIGAR = <?= $es_admin && $factura['estado'] === 'emitida' ? 'true' : 'false' ?>;
        const selC = document.getElementById('contratoSelect'), box = document.getElementById('bloquePlan');
        const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const L = v => 'L ' + Number(v).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const estado = l => l.estado === 'pagado' ? `<span class="badge bg-success">Pagado</span> ${esc(l.cobro)}`
            : l.estado === 'facturado' ? `<span class="badge bg-warning text-dark">Facturado, por cobrar</span> ${esc(l.cobro)}`
            : `<span class="badge bg-secondary">Sin facturar</span>${l.fecha ? ' · ' + l.fecha.split('-').reverse().join('/') : ''}`;
        function pintar() {
            const plan = PLANES[selC.value];
            box.hidden = !plan;
            if (!plan) { box.innerHTML = ''; return; }
            // Se puede elegir el pago que cubre (o ninguno). Si la cubre un anticipo, eso se cambia en el contrato
            const porAnticipo = plan.lineas.some(l => l.factura_id === ESTA && l.directa !== ESTA);
            const marcada = plan.lineas.find(l => l.directa === ESTA);
            const ligar = PUEDE_LIGAR && !porAnticipo && plan.lineas.some(l => !l.vinculado || l === marcada);
            const propia = plan.lineas.filter(l => l.factura_id === ESTA), libres = plan.lineas.filter(l => !l.vinculado);
            const ver = plan.lineas.length <= 6 ? plan.lineas : [...new Set([...propia, ...plan.lineas.filter(l => l.vinculado).slice(-2), ...libres.slice(0, 3)])];
            box.innerHTML = `<div class="fw-semibold mb-2">Total del contrato ${L(plan.total)} · <span class="text-success">Pagado ${L(plan.pagado)}</span>`
                + (plan.facturado > 0 ? ` · Facturado por cobrar ${L(plan.facturado)}` : '') + ` · <span class="text-danger">Falta cobrar ${L(plan.total - plan.pagado)}</span></div>`
                + ver.map(l => `<label class="d-flex gap-2 align-items-start py-1 border-top">`
                    + (ligar ? `<input type="radio" class="form-check-input mt-1" name="plan_linea" value="${l.id}" ${l === marcada ? 'checked' : l.vinculado ? 'disabled' : ''}>` : '')
                    + `<span class="flex-grow-1">${esc(l.concepto)}${l.factura_id === ESTA ? ' <span class="badge bg-primary">Esta factura</span>' : ''}<br>${estado(l)}</span><strong class="text-nowrap">${L(l.total)}</strong></label>`).join('')
                + (ligar ? `<label class="d-flex gap-2 align-items-start py-1 border-top"><input type="radio" class="form-check-input mt-1" name="plan_linea" value="" ${marcada ? '' : 'checked'}><span>${contratosFactura.find(c => String(c.id) === selC.value)?.tipo === 'proyecto' ? 'Total del contrato (sin ligar a un pago)' : 'Ninguno: no ligar al plan'}</span></label>
                    <div class="text-muted mt-1">Marcá el pago que cubre esta factura y guardá. Los pagos ya cobrados con otro documento no se pueden elegir.</div>` : '');
        }
        // Al elegir un pago, la primera línea toma su monto sin ISV; «Total del contrato» pone el total (en proyectos)
        box.addEventListener('change', e => {
            if (e.target.name !== 'plan_linea') return;
            const plan = PLANES[selC.value], l = plan.lineas.find(x => String(x.id) === e.target.value);
            const proyecto = contratosFactura.find(c => String(c.id) === selC.value)?.tipo === 'proyecto';
            const monto = l ? l.monto : (proyecto ? plan.lineas.reduce((a, x) => a + x.monto, 0) : 0);
            const precio = document.querySelector('#productos-container .producto-item input[name$="[precio_unitario]"]');
            if (!monto || !precio) return;
            precio.value = MF.desdeLempiras(monto).toFixed(2);
            precio.dispatchEvent(new Event('input', { bubbles: true }));
            calcularTotalYLetra();
            Swal.fire({ toast: true, position: 'top-end', icon: 'info', title: `Primera línea: ${L(monto)} sin ISV. Revisá el total antes de guardar.`, timer: 4000, showConfirmButton: false });
        });
        selC.addEventListener('change', pintar);
        pintar();
    })();

	/* ── Confirmación al cambiar el receptor (solo superadmin) ────────────────── */
	(() => {
		const $receptor = document.getElementById('receptorSelect');
		if (!$receptor || $receptor.disabled) return;


		let valorConfirmado = $receptor.dataset.original;

		$receptor.addEventListener('change', function() {
			const nuevoValor = this.value;
			const nuevoNombre = this.options[this.selectedIndex].text;
			if (nuevoValor === valorConfirmado) return;

			let advertencias = `
				<ul style="text-align:left;margin:.5rem 0 0;padding-left:1.2rem;">
					<li>Se actualizará el nombre, RTN, dirección, teléfono y correo que aparecen en el PDF de la factura (se muestran en vivo desde el receptor).</li>
					<li>Los productos de la factura son exclusivos de algunos receptores; si el nuevo receptor no tiene esos productos asignados, podrían dejar de coincidir con su catálogo.</li>
				</ul>`;
			<?php if ($facturaDeclarada): ?>
				advertencias += `<p style="text-align:left;margin-top:.6rem;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:.6rem .8rem;color:#991b1b;"><strong>Esta factura ya fue declarada ante SAR.</strong> Estás forzando el cambio de receptor como superadmin sobre un documento ya declarado — esto puede generar una inconsistencia legal con lo reportado.</p>`;
			<?php endif; ?>


			Swal.fire({
				title: `¿Cambiar receptor a "${nuevoNombre}"?`,
				html: `<div style="text-align:left;">Esto cambiará:${advertencias}</div>`,
				icon: 'warning',
				showCancelButton: true,
				confirmButtonText: 'Sí, cambiar receptor',
				cancelButtonText: 'Cancelar',
				confirmButtonColor: '#dc2626',
				width: 560
			}).then(result => {
				if (result.isConfirmed) {
					valorConfirmado = nuevoValor;
                    actualizarContratosFactura(nuevoValor);
				} else {
					this.value = valorConfirmado;
				}
			});
		});
	})();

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
</script>

<?php require_once '../../includes/templates/footer.php'; ?>