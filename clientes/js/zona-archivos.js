/**
 * zona-archivos.js — Mismo formato de adjuntar archivos en todo el sistema (el de Colaboradores):
 * una zona punteada «Arrastra aquí o selecciona» con vista previa del archivo (nombre, tamaño, miniatura) y botón para quitarlo.
 * Mejora sola cada <input type="file"> visible; el input sigue en su sitio (mismo id y name), así que el resto del código no cambia.
 * No toca los que ya tienen su propia zona (ocultos con d-none / hidden) ni los marcados con data-sin-zona.
 * Opcional: data-max-mb="10" para el tamaño máximo (si no, se toma de la etiqueta «máx. 5 MB»; si tampoco, no se limita aquí).
 */
(function () {
    const MAPA = new WeakMap();
    const aviso = (titulo, texto) => (window.Swal ? Swal.fire({ icon: 'warning', title: titulo, text: texto, timer: 2600, showConfirmButton: false }) : alert(titulo + ': ' + texto));
    const tam = n => n < 1048576 ? (n / 1024).toFixed(1) + ' KB' : (n / 1048576).toFixed(2) + ' MB';
    const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    function elegible(inp) {
        if (!(inp instanceof HTMLInputElement) || inp.type !== 'file') return false;
        if (MAPA.has(inp)) return false;
        // SweetAlert2 trae su propio <input type=file> oculto en cada ventana: no es un campo del formulario
        if (inp.classList.contains('swal2-file') || (inp.closest('.swal2-popup') && getComputedStyle(inp).display === 'none' && inp.dataset.zonaAdoptar === undefined)) return false;
        // Zonas antiguas hechas a mano: el input trae data-zona-adoptar y la zona vieja data-zona-vieja (queda oculta)
        if (inp.dataset.zonaAdoptar !== undefined) return true;
        if (inp.hasAttribute('hidden') && !inp.classList.contains('form-control')) return false;
        if ( inp.dataset.sinZona !== undefined) return false;
        if ((inp.classList.contains('d-none') && !inp.classList.contains('form-control')) || inp.classList.contains('btn-check') || inp.classList.contains('zona-input')) return false;
        if (inp.closest('.upload-zone, .zona-archivos, label, .sp-subir, [data-sin-zona]')) return false;
        return true;
    }

    const maxMb = inp => {
        if (inp.dataset.maxMb) return parseFloat(inp.dataset.maxMb) || 0;
        const cont = inp.closest('.col-12, .col-md-6, .col-md-8, .col-6, .mb-3, .mb-2, div') || inp.parentElement;
        const lab = cont && (cont.querySelector('label') || cont.previousElementSibling);
        const m = lab && /m[aá]x\.?\s*(\d+)\s*MB/i.exec(lab.textContent || '');
        return m ? +m[1] : 0;
    };

    function permitido(file, accept) {
        if (!accept) return true;
        const ext = '.' + (file.name.split('.').pop() || '').toLowerCase();
        return accept.split(',').map(s => s.trim().toLowerCase()).filter(Boolean).some(a =>
            a.startsWith('.') ? a === ext : a.endsWith('/*') ? (file.type || '').startsWith(a.slice(0, -1)) : a === (file.type || '').toLowerCase());
    }

    const icono = f => /pdf/i.test(f.type) || /\.pdf$/i.test(f.name) ? '<i class="bi bi-file-earmark-pdf text-danger"></i>'
        : /sheet|excel|csv/i.test(f.type) || /\.(xlsx?|csv)$/i.test(f.name) ? '<i class="bi bi-file-earmark-excel text-success"></i>'
        : /word/i.test(f.type) || /\.docx?$/i.test(f.name) ? '<i class="bi bi-file-earmark-word text-primary"></i>'
        : '<i class="bi bi-image text-primary"></i>';

    const NOMBRES = { 'image/jpeg': 'JPG', 'image/png': 'PNG', 'image/webp': 'WEBP', 'application/pdf': 'PDF', 'image/*': 'imágenes' };
    const nombresTipos = acc => { const v = [...new Set((acc || '').split(',').map(a => a.trim().toLowerCase()).filter(Boolean).map(a => NOMBRES[a] || a.replace(/^\./, '').toUpperCase().replace('JPEG', 'JPG')))]; return v.length ? v.join(', ') : 'los tipos indicados'; };

    function poner(inp, lista) {
        const dt = new DataTransfer();
        lista.forEach(f => dt.items.add(f));
        inp.files = dt.files;
        inp.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function mejorar(inp) {
        if (!elegible(inp)) return;
        const multiple = inp.multiple, max = maxMb(inp);
        const zona = document.createElement('div');
        zona.className = 'zona-archivos'; zona.tabIndex = 0; zona.setAttribute('role', 'button');
        zona.setAttribute('aria-label', 'Adjuntar archivo: arrastrá aquí o seleccioná');
        zona.innerHTML = '<div class="za-vacio"><i class="bi bi-cloud-upload za-nube"></i><div class="small text-muted">Arrastra aquí o <span class="text-success fw-semibold">selecciona</span>'
            + (multiple ? ' <span class="text-muted">(uno o varios)</span>' : '') + '</div></div><div class="za-lista"></div>';
        const vieja = inp.dataset.zonaAdoptar !== undefined ? inp.closest('[data-zona-vieja]') : null;
        const ref = vieja || inp;
        ref.parentNode.insertBefore(zona, ref);
        inp.classList.remove('d-none');
        zona.appendChild(inp);
        inp.classList.add('zona-input');
        const lista = zona.querySelector('.za-lista'), vacio = zona.querySelector('.za-vacio');
        const estado = { firma: '', urls: [] };
        MAPA.set(inp, { zona, pintar });

        function pintar(forzar) {
            const fs = [...inp.files];
            const firma = fs.map(f => f.name + ':' + f.size).join('|');
            if (!forzar && firma === estado.firma) return;
            estado.firma = firma;
            estado.urls.forEach(u => URL.revokeObjectURL(u)); estado.urls = [];
            zona.classList.toggle('con-archivo', fs.length > 0);
            vacio.hidden = fs.length > 0 && !multiple;
            lista.innerHTML = fs.map((f, i) => {
                let mini = icono(f);
                if (/^image\//.test(f.type)) { const u = URL.createObjectURL(f); estado.urls.push(u); mini = `<img src="${u}" alt="">`; }
                return `<div class="za-item"><span class="za-mini">${mini}</span><div class="za-datos"><div class="za-nombre">${esc(f.name)}</div><div class="za-tam">${tam(f.size)}</div></div>`
                    + `<button type="button" class="btn btn-sm btn-outline-danger za-quitar" data-i="${i}" title="Quitar"><i class="bi bi-x-lg"></i></button></div>`;
            }).join('');
        }

        function recibir(nuevos, agregar) {
            const ok = [];
            for (const f of nuevos) {
                if (!permitido(f, inp.accept)) { aviso('Tipo no permitido', f.name + ': solo ' + nombresTipos(inp.accept) + '.'); continue; }
                if (max && f.size > max * 1048576) { aviso('Archivo muy grande', f.name + ': máximo ' + max + ' MB.'); continue; }
                ok.push(f);
            }
            if (!ok.length) { if (!agregar) poner(inp, []); return; }
            poner(inp, multiple ? (agregar ? [...inp.files, ...ok] : ok) : [ok[0]]);
        }

        inp.addEventListener('change', e => {
            if (e.isTrusted === false) { pintar(); return; }
            const fs = [...inp.files];
            if (fs.some(f => !permitido(f, inp.accept) || (max && f.size > max * 1048576))) recibir(fs, false); else pintar();
        });
        zona.addEventListener('click', e => { if (e.target.closest('.za-quitar, .za-item') || e.target === inp) return; inp.click(); });
        zona.addEventListener('keydown', e => { if ((e.key === 'Enter' || e.key === ' ') && e.target === zona) { e.preventDefault(); inp.click(); } });
        lista.addEventListener('click', e => {
            const b = e.target.closest('.za-quitar'); if (!b) return;
            e.stopPropagation();
            const fs = [...inp.files]; fs.splice(+b.dataset.i, 1); poner(inp, fs);
        });
        ['dragenter', 'dragover'].forEach(ev => zona.addEventListener(ev, e => { e.preventDefault(); zona.classList.add('arrastrando'); }));
        ['dragleave', 'drop'].forEach(ev => zona.addEventListener(ev, e => { e.preventDefault(); zona.classList.remove('arrastrando'); }));
        zona.addEventListener('drop', e => { const fs = [...(e.dataTransfer?.files || [])]; if (fs.length) recibir(fs, true); });
        const form = inp.form; if (form) form.addEventListener('reset', () => setTimeout(() => pintar(), 0));
        // Si el input se oculta por código (d-none / hidden), la zona se oculta con él
        new MutationObserver(() => { zona.hidden = inp.classList.contains('d-none') || inp.hasAttribute('hidden'); }).observe(inp, { attributes: true, attributeFilter: ['class', 'hidden'] });
        zona.hidden = inp.classList.contains('d-none') || inp.hasAttribute('hidden');
        pintar(true);
    }

    function barrer(raiz) { (raiz.querySelectorAll ? raiz.querySelectorAll('input[type=file]') : []).forEach(mejorar); if (raiz.matches && raiz.matches('input[type=file]')) mejorar(raiz); }

    function iniciar() {
        barrer(document);
        new MutationObserver(ms => ms.forEach(m => m.addedNodes.forEach(n => { if (n.nodeType === 1) barrer(n); }))).observe(document.body, { childList: true, subtree: true });
        // Cuando el código limpia el input (value = '') no hay evento: se vuelve a pintar lo que está a la vista
        setInterval(() => document.querySelectorAll('input.zona-input').forEach(i => { const z = MAPA.get(i); if (z && z.zona.offsetParent) z.pintar(); }), 600);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar); else iniciar();
})();
