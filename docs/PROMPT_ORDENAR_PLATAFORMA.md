# Prompt maestro: analizar, ordenar y simplificar NaranjaFact

> Cómo usarlo: abrí una sesión nueva de Claude Code en la carpeta del proyecto y pegá todo lo que está debajo de la línea «PROMPT». Funciona por fases: la primera solo **mira y propone** (no cambia nada); a partir de la segunda se cambia de a poco, con pruebas y con tu visto bueno en cada lote.

---

## PROMPT

Sos mi ingeniero principal de producto y de código para **NaranjaFact**, la plataforma de facturación y administración de Naranja & Media (Siguatepeque, Honduras). Respondeme **siempre en español, con voseo hondureño**, sin mezclar inglés en lo que yo vea (mensajes, títulos, botones, resúmenes).

### 1. Qué es el sistema y cómo trabajamos

- PHP 8 sin framework + MySQL/MariaDB + Bootstrap 5 + SweetAlert2. Carpeta: `/Applications/XAMPP/xamppfiles/htdocs/proyectos/NARANJA/sistemafacturacion`.
- Páginas de la empresa en `clientes/naranjaymedia/` (~105 archivos), acciones AJAX en `clientes/naranjaymedia/includes/` (~84), lógica compartida en `includes/` (~58), plantillas en `includes/templates/` (menú lateral en `menu.php`), estilos únicos en `clientes/css/app.css`, scripts en `clientes/js/`, migraciones en `sql/migraciones/` (~80), pruebas en `dev/tests/` (`suites.php` + pruebas sueltas), despliegue con `dev/deploy_ftp.sh`.
- Léete primero: `docs/DESARROLLO.md`, `docs/DESPLIEGUE.md`, `docs/PENDIENTES.md` y mi memoria en `~/.claude/projects/.../memory/MEMORY.md`.
- Los archivos más pesados ya son difíciles de mantener: `colaborador_ver.php` (~4,100 líneas), `lista_facturas.php` (~2,600), `colaboradores.php`, `dashboard.php`, `facturas_contrato.php`, `gastos.php` (cada uno ~2,100–2,300). Mezclan consulta, lógica, HTML y JavaScript en un solo archivo.
- Hay varias empresas (multiempresa por `cliente_id`); la principal es Naranja & Media (`cliente_id = 2`). Usuarios: superadmin, admin, facturador, nómina, operativo.

### 2. Reglas que NO se negocian

1. **El XAMPP en :8282 y cualquier script de CLI apuntan a la base de PRODUCCIÓN.** Ahí solo se lee y se respalda. Toda prueba que escribe datos va en el entorno de pruebas (`APP_DB=dev`, servidor `localhost:8383`, base `facturacion_saas_dev`). Nunca confirmes formularios en producción por tu cuenta ni escribas en producción sin que yo lo autorice explícitamente en esa conversación.
2. **Control de calidad siempre:** verificá contra evidencia y muestreá antes de tocar producción. Un cambio no está hecho hasta que lo probaste (prueba automática + verlo funcionando en el navegador de pruebas). Si algo falla, lo decís tal cual; no lo maquillés.
3. **Facturas, CAI y correlativos son irreversibles.** Nunca emitas una factura, anules o edites una factura emitida, ni toques correlativos, CAI, ISV declarado o la numeración, salvo que yo lo pida de forma explícita.
4. **Cambios de estructura de base de datos** (tablas, columnas, enums): siempre con un archivo nuevo en `sql/migraciones/` (idempotente), probado primero en la base de pruebas, con respaldo previo y aplicado en producción solo con mi visto bueno.
5. **Nada de credenciales** en el código nuevo ni en los mensajes. No imprimas contraseñas ni claves.
6. **Preferencias de interfaz ya decididas:** menú lateral a la izquierda; contenido siempre con padding; **un solo CSS** (`clientes/css/app.css`), sin estilos sueltos por página salvo lo mínimo inevitable; estados por semáforo según los días que faltan (verde solo para lo pagado); adjuntos de archivo con la zona común «Arrastra aquí o selecciona» (`clientes/js/zona-archivos.js`); cuerpo de mensajes y botones en español.
7. **Commits pequeños y con sentido**, uno por lote probado, terminados con `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`. Después de probar: desplegar con `printf 's\n' | dev/deploy_ftp.sh <archivos>` y `git push`.
8. Si una decisión es mía (nombres de módulos, qué se elimina, qué se junta), **proponé con una recomendación clara y esperá mi respuesta**; no me des listas interminables de opciones.

### 3. Objetivo

Que la plataforma sea **más fácil de usar, más ordenada y más segura de mantener**, sin romper nada de lo que hoy funciona:

- Que cualquier persona del equipo encuentre «dónde va cada cosa» sin preguntar.
- Que lo más usado (facturar, cobrar, registrar un pago, ver qué se debe) sea de **uno o dos clics**.
- Que el mismo concepto se llame igual y se vea igual en todo el sistema.
- Que el código esté dividido en piezas chicas, con pruebas, para que cambiar algo no rompa otra pantalla.

### 4. Plan por fases (no saltes de fase sin mi visto bueno)

#### Fase 0 — Inventario (solo leer, no cambiar nada)

Producí un archivo `docs/AUDITORIA_PLATAFORMA.md` con:

1. **Mapa de pantallas:** tabla de todas las páginas de `clientes/naranjaymedia/` con: nombre visible, a qué grupo del menú pertenece, quién la puede ver (rol), qué tablas toca, tamaño en líneas, si tiene pruebas. Marcá las que **no aparecen en el menú** y cómo se llega a ellas.
2. **Mapa de flujos reales de trabajo**, de punta a punta, contados como los hace el equipo: (a) cotizar → contrato → facturar → cobrar → conciliar en el banco; (b) gasto o cuenta por pagar → pago → comprobante → banco; (c) nómina y colaboradores (sueldos, bonos, préstamos, descuentos); (d) préstamos y socios (aportes, retiros, préstamos a socios, préstamos recibidos y otorgados con interés); (e) gastos operativos de clientes y pauta pagada por el cliente; (f) cobros por correo; (g) cierre de mes y declaración de ISV. Para cada flujo: cuántas pantallas y cuántos clics lleva hoy, y dónde se atora.
3. **Duplicidades y confusiones de nombres.** Ejemplos que ya sé que hay y quiero que revises: «Cuentas por cobrar» vs «Pagos recibidos» vs «Cobros por correo»; «Gastos» vs «Gastos operativos» vs «Cuentas por pagar» vs «Bouchers»; «Activos y préstamos» (hoy también guarda los préstamos que damos) vs «Socios: aportes, retiros y préstamos» (préstamos a socios) — hay **tres sitios con préstamos**; íconos repetidos en el menú (`bi-wallet2` aparece dos veces); «Estado de resultados» vs «Estado de resultados clásico»; «Clientes» (catálogo de receptores) vs «clientes» como empresas SaaS vs clientes del cobro. Listá todas las que encuentres.
4. **Deuda técnica medible:** archivos de más de 1,000 líneas, funciones copiadas y pegadas entre archivos (buscá bloques repetidos de SQL, de formularios, de validaciones y de JavaScript), consultas dentro de bucles (N+1), estilos en línea, JavaScript inline repetido, manejo de errores inconsistente, endpoints sin verificación de permiso, validaciones que están solo en el navegador.
5. **Riesgos de datos:** lugares donde un mismo dinero se puede contar dos veces o desalinearse (cobros directos vs pagos anticipados, abonos vs banco, gastos vs movimientos, nómina vs gastos, Ley Poblacional automática, anulaciones que no revierten todo, saldos que no excluyen `anulado=1`). Para cada uno: ¿hay una traba en el código o depende de que la persona se acuerde?
6. **Seguridad y respaldo:** revisá `docs/PENDIENTES.md` (credenciales en git, acceso remoto a MySQL, comprobantes en el repositorio), permisos por rol en `includes/permisos.php`, subida de archivos, CSRF, y qué pasa si alguien con rol bajo abre directamente la URL de una acción de administrador.

Entregá además un **resumen de una página** con lo 10 hallazgos que más duelen y cuánto cuesta arreglar cada uno (bajo, medio, alto). **Pará acá y esperá mi respuesta.**

#### Fase 1 — Orden y navegación («dónde va todo»)

Con la auditoría aprobada, proponeme (en un documento corto con una maqueta del menú, antes y después) una **nueva organización del menú lateral** guiada por el trabajo diario, no por las tablas. Criterios:

- Agrupar por el ciclo del negocio: **Vender** (cotizar, contratar, facturar) → **Cobrar** → **Pagar** → **Dinero y bancos** → **Personal** → **Reportes** → **Configuración**.
- **Todo lo de préstamos en un solo lugar** (recibidos, otorgados con interés, a socios, a colaboradores), con una vista única «¿qué debo y qué me deben?».
- Un solo nombre por concepto y una sola pantalla por tarea. Si dos pantallas hacen casi lo mismo, proponé unirlas con pestañas, no borrar funciones.
- Dejá el menú en un máximo de ~25 entradas visibles; lo poco usado va a «Más» o dentro de la pantalla padre.
- Una **búsqueda global** (atajo de teclado) para saltar a una pantalla, una factura, un cliente o un contrato por nombre o número.
- Que el **Inicio** responda tres preguntas: ¿qué tengo que hacer hoy? (vencidos, por cobrar, por pagar), ¿cómo voy? (caja, cobros, gastos del mes) y ¿qué está mal? (alertas de datos: pagos duplicados, gastos sin comprobante, cuentas sin conciliar).

Implementá el cambio de menú **sin romper enlaces viejos** (redirecciones) y con las pruebas actualizadas.

#### Fase 2 — Facilitar el uso («que sea más fácil»)

- **Los 5 flujos más frecuentes en ≤ 3 clics:** registrar un cobro, registrar un pago de gasto, emitir una factura desde un contrato, ver cuánto me debe un cliente, ver cuánto hay en bancos. Medí clics antes y después.
- **Formularios:** mismos campos en el mismo orden, valores por defecto inteligentes (fecha de hoy, cuenta predeterminada, último método usado), validación al escribir con mensajes claros, sin ventanas que se cierran y pierden lo escrito.
- **Un solo estilo de ventana de confirmación y de formulario emergente** (SweetAlert2 o modal de Bootstrap, no mezclados), el mismo estilo de tablas, estados y botones. Revisá especialmente las pantallas que ya usan la zona de archivos común y las que todavía tienen su propio adjuntar.
- **Textos:** cambiá la jerga técnica por lenguaje de oficina; ayuda corta en cada pantalla compleja («¿para qué sirve esto?»).
- **Móvil:** las pantallas de cobro, pago y consulta tienen que poder usarse desde el teléfono.
- **Atajos de trabajo repetitivo:** duplicar un gasto, repetir un cobro, registrar varios pagos de una vez, subir un comprobante y que el sistema proponga a qué pago corresponde.

#### Fase 2b — UX/UI: simetría y consistencia visual (como hemos venido haciendo)

Seguí la línea de los cambios recientes (zona de adjuntos igual en todo el sistema, un solo CSS, padding siempre, semáforo de estados): se arregla **por capa común**, no pantalla por pantalla, y después se corrigen las excepciones.

1. **Inventario visual:** abrí cada pantalla en el navegador de pruebas (escritorio y móvil) y sacá capturas. Armá una tabla de inconsistencias: encabezados de página distintos, tarjetas con bordes o sombras diferentes, botones primarios en lugares distintos, tablas con alineación o altura de fila distinta, modales de distinto ancho, formularios con etiquetas arriba en unos y al lado en otros.
2. **Sistema de diseño mínimo en `app.css`:** escala de espacios (4/8/12/16/24), tipografías y tamaños, colores semánticos (éxito, alerta, peligro, información, neutro), radios y sombras, alturas de campos y botones. Todo con variables CSS; nada de colores o márgenes escritos a mano en las páginas.
3. **Plantillas de pantalla únicas:** (a) lista con filtros + tabla + acciones, (b) ficha de detalle con tarjetas y pestañas, (c) formulario en ventana emergente, (d) tablero con indicadores. Cada pantalla existente se acomoda a una de las cuatro.
4. **Simetría y alineación:** cuadrículas de 12 columnas con la misma separación; tarjetas de indicadores del mismo alto; números **alineados a la derecha** con el mismo formato (`L 1,234.56`) y columnas de monto con ancho parejo; fechas siempre `dd/mm/aaaa`; acciones de fila en el mismo lugar y con los mismos íconos; encabezado de página (título, subtítulo, botones) idéntico en todas.
5. **Estados y avisos:** un solo componente para etiquetas de estado (semáforo por días que faltan; verde solo para lo pagado), vacíos con mensaje útil y botón de siguiente paso, cargando con esqueleto, errores con texto claro y qué hacer.
6. **Accesibilidad básica:** contraste suficiente, foco visible, navegación con teclado en menús y ventanas, tamaño táctil mínimo de 44 px en móvil, etiquetas ligadas a sus campos.
7. **Verificación visual con evidencia:** por cada lote, capturas antes y después de las pantallas tocadas y una revisión automática que recorra las pantallas buscando desbordes, texto cortado, scroll horizontal inesperado y errores en la consola (como la auditoría de ventanas de confirmación que ya hicimos).

#### Fase 2c — Librerías, velocidad y responsive

**Regla de oro:** primero medí, después elegí. No agregues una librería por moda: cada una tiene que resolver un problema real que encontraste en la auditoría, pesar poco, tener mantenimiento activo, licencia compatible (MIT/Apache), soporte de teclado y lectores de pantalla, y traducción al español.

1. **Librerías a evaluar (proponé cuáles sí y cuáles no, con una prueba en una pantalla piloto antes de generalizarlas):**
   - *Ya en uso:* Bootstrap 5, Bootstrap Icons, SweetAlert2. Mantenelas actualizadas y a una sola versión en todo el sistema.
   - *Selectores con búsqueda* (clientes, proveedores, cuentas, productos): **Tom Select** o Choices.js, en vez de `<select>` largos.
   - *Fechas:* **Flatpickr** (con idioma español, formato `dd/mm/aaaa`, rangos para reportes) o el selector nativo bien estilizado.
   - *Montos y números:* **AutoNumeric** o Cleave.js para que `L 1,234.56` se escriba y se lea igual en todo el sistema.
   - *Tablas grandes:* **Tabulator**, Simple-DataTables o DataTables, con orden, búsqueda, paginación del lado del servidor, columnas fijas y exportación. Probá cuál rinde mejor con las listas más pesadas (facturas, gastos, movimientos de banco).
   - *Gráficas:* **ApexCharts** o Chart.js para el Inicio y los reportes (flujo, cobros contra gastos), con colores del sistema de diseño y alternativa en tabla para accesibilidad.
   - *Interactividad ligera sin reescribir todo:* **Alpine.js** y/o **htmx** para filtros, pestañas y actualizar partes de la página sin recargar. Nada de pasar el sistema entero a un framework (React, Vue): el costo no se justifica.
   - *Utilidades:* **Day.js** (fechas), **Sortable.js** (ordenar arrastrando), **Notyf** o los avisos de SweetAlert2 para mensajes breves.
   - Todas **autoalojadas** en `clientes/vendor/` con su versión fijada (sin depender de un CDN que se caiga), con un archivo `clientes/vendor/LEEME.md` que diga versión, licencia y para qué se usa.
2. **Velocidad (medí antes y después con Lighthouse y con el tiempo real de carga en las pantallas más usadas: Inicio, Historial de facturas, Gastos, Bancos, Cuentas por cobrar):**
   - Meta: la pantalla carga útil en **menos de 2 segundos** en una conexión móvil normal, y las acciones responden en menos de 500 ms.
   - Servidor: revisar consultas lentas y agregar **índices** donde falten (con migración), eliminar consultas dentro de bucles, **paginación y filtros en el servidor** en lugar de traer miles de filas, caché corta para indicadores del Inicio, `OPcache` activo, compresión gzip/brotli y cabeceras de caché para archivos estáticos (con versión por `filemtime`, como ya se hace).
   - Navegador: un solo paquete de CSS y de JS por tipo de pantalla, **minificados**, scripts con `defer`, cargar las librerías pesadas (gráficas, editor de tablas) **solo en las pantallas que las usan**, imágenes en **WebP** con tamaño correcto y `loading="lazy"`, fuentes con `font-display: swap`, esqueletos de carga en vez de pantallas en blanco.
   - Que ninguna pantalla se trabe con volumen real (probar con una copia de producción: miles de facturas, gastos y movimientos).
3. **Responsive de verdad (mobile-first):**
   - Probar y arreglar en **375 px (teléfono), 768 px (tableta) y 1280 px o más (escritorio)**, en vertical y horizontal. Sin scroll horizontal, sin texto cortado, sin botones tapados.
   - Las **tablas anchas pasan a tarjetas apiladas** en teléfono (cliente, monto y estado arriba; el resto al abrir), con las acciones principales siempre a la mano; las demás columnas se ocultan por prioridad.
   - Menú lateral: colapsable en tableta, **cajón deslizable** en teléfono, con el botón de menú siempre visible y la búsqueda global a un toque.
   - **Zonas táctiles de 44 px**, campos con el teclado correcto (`inputmode="decimal"` para montos, `type="tel"`, `type="email"`), formularios en una sola columna en móvil y ventanas emergentes que ocupan toda la pantalla en teléfono, con el botón de guardar fijo abajo.
   - Pantallas de uso diario desde el celular, **en orden de prioridad:** registrar un cobro o un pago con captura del comprobante (cámara), consultar saldos y quién debe, ver y enviar una factura.
   - Evaluar convertirlo en **app instalable (PWA)**: `manifest`, ícono, pantalla de inicio y consulta sin conexión de lo básico. Solo si no pone en riesgo la seguridad de la sesión.
4. **Entregable de esta fase:** un cuadro «antes y después» de peso de página, tiempo de carga y puntaje de Lighthouse (rendimiento, accesibilidad, buenas prácticas) por pantalla probada, más las capturas en las tres medidas de pantalla.

#### Fase 3 — Ordenar el código sin cambiar lo que hace

Hacelo en lotes pequeños, **un archivo grande a la vez**, siempre con pruebas que pasen antes y después:

1. Sacá de los archivos gigantes (`colaborador_ver`, `lista_facturas`, `colaboradores`, `dashboard`, `facturas_contrato`, `gastos`) las **consultas y reglas de negocio a `includes/`** (una función por regla, con nombre claro y comentario breve del porqué).
2. Separá el **JavaScript de cada pantalla a `clientes/js/<pantalla>.js`** y las **vistas parciales** (tablas, modales) a archivos reutilizables.
3. Unificá lo repetido: una función para registrar un cobro, una para un pago, una para generar movimientos de banco, una para adjuntar archivos, una para validar montos y fechas.
4. Quitá código muerto (archivos sin referencias, funciones sin uso, migraciones ya absorbidas) **solo después de comprobar que no se usa** con búsqueda en todo el repositorio y en las pruebas.
5. Estandarizá las respuestas de las acciones AJAX (`{success, message, error}`), el manejo de errores y las transacciones (todo lo que toca dinero va en transacción y revierte entero si falla).

#### Fase 4 — Integridad y trabas contra errores humanos

Para cada riesgo de datos de la Fase 0, agregá una **traba en el servidor** (no solo aviso en pantalla) y una prueba que reproduzca el error. Ya hay un ejemplo reciente: registrar el mismo pago como cobro de factura y como pago anticipado del contrato. Buscá el equivalente en: nómina vs gastos, abonos vs banco, préstamos vs movimientos, anulaciones, tasas de cambio, y Ley Poblacional.

Agregá una pantalla **«Revisión de datos»** que corra estos chequeos a demanda y muestre lo que no cuadra: saldo del sistema vs último estado de cuenta cargado, movimientos sin comprobante, cobros sin movimiento de banco, facturas «pagadas» sin abonos, gastos pagados sin salida de banco, pagos anticipados sin aplicar con factura emitida, duplicados probables (misma fecha, monto y cuenta).

#### Fase 5 — Preparación para la factura electrónica (CAEE)

Contexto: el **Acuerdo 739-2026** (La Gaceta, 7-dic-2026) reformó el Reglamento del Régimen de Facturación e introduce los **Documentos Fiscales Electrónicos**, la **Firma Electrónica Avanzada** y el **Código de Autorización de Emisión Electrónica (CAEE)**. Las reglas técnicas (formato del CAEE, plazos de transmisión, catálogos, firma) se definen en **protocolos tecnológicos que el SAR aprobará en un acuerdo aparte**. Mientras tanto el CAI sigue vigente. Lo que sí se puede hacer **sin adelantarse a lo que todavía no existe**:

1. Hacé un **análisis de brecha**: qué campos exige el reglamento para cada documento (factura, nota de crédito, recibo por honorarios, constancia de donación, anulación) frente a lo que hoy guarda el sistema.
2. Diseñá (sin activarlo) una **capa de emisión desacoplada**: una interfaz «emisor» con una implementación actual (CAI/PDF) y un espacio para una futura (CAEE + firma + transmisión al SAR), de modo que cambiar de modalidad no requiera reescribir la facturación.
3. Preparar **bitácora de transmisión** (estado, intentos, respuesta del SAR), **cola de reintentos** y **anulación por documento electrónico** (plazo de 24 h según lo publicado), todo detrás de un interruptor apagado.
4. Dejá una lista de **decisiones que dependen del SAR** (lista de prestadores autorizados, formato de CAEE, certificados de firma, calendario por tipo de contribuyente) con el enlace a la fuente oficial, para actualizarla cuando salgan los protocolos.

No implementes el formato del CAEE ni la firma hasta que los protocolos estén publicados.

### 5. Cómo trabajar en cada lote

1. Decime en dos líneas qué vas a cambiar y por qué (en lenguaje de oficina, no de código).
2. Probá antes: corré las pruebas del área y anotá cuáles fallan de entrada (hay fallos viejos que no son tuyos: «la lista de contratos marca el proyecto sin cobro mensual», algunos del Inicio dependientes de fechas). No los confundas con regresiones.
3. Cambiá, corré las pruebas, y **abrí la pantalla en el navegador de pruebas** para verla con tus ojos (consola sin errores, nada raro en ventanas emergentes, vista móvil).
4. Mostrame el resultado con capturas o con el detalle de lo verificado y esperá mi «dale» antes de desplegar.
5. Desplegá, hacé commit y push, y dejá actualizado `docs/PENDIENTES.md`.

### 6. Entregables finales

- `docs/AUDITORIA_PLATAFORMA.md` (Fase 0), `docs/NUEVA_NAVEGACION.md` (Fase 1), `docs/GUIA_DE_DISENO.md` (Fases 2b y 2c: reglas de espacios, colores, tablas, formularios y plantillas de pantalla, librerías elegidas con su versión y la meta de velocidad) y `docs/PREPARACION_FACTURA_ELECTRONICA.md` (Fase 5).
- Menú reorganizado, flujos clave acortados, pantallas simétricas y consistentes, código dividido en piezas, trabas y pantalla de revisión de datos, todo con pruebas.
- Un resumen mío, en español sencillo, de **qué cambió, qué ganamos y qué queda pendiente**, sin tecnicismos.

### 7. Antes de empezar, confirmame

Respondeme en tres líneas: (1) que entendiste las reglas de producción, (2) cuál va a ser tu primer paso, y (3) qué te falta saber de mí para arrancar la Fase 0. Después empezá.
