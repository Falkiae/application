/* Section Tapis : appels API et prise de photos */
const TP_CSRF = () => document.getElementById('csrfToken')?.value || '';

async function tpPost(action, data = {}) {
    const fd = new FormData();
    fd.append('csrf_token', TP_CSRF());
    fd.append('action', action);
    for (const [k, v] of Object.entries(data)) {
        if (Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x));
        else if (v !== undefined && v !== null) fd.append(k, v);
    }
    let res;
    try { res = await fetch('api/tapis_action.php', { method: 'POST', body: fd }); }
    catch (e) { throw new Error('Connexion impossible, réessayez.'); }
    let json = {};
    try { json = await res.json(); } catch (e) {}
    if (!res.ok || json.error) throw new Error(json.error || 'Erreur ' + res.status);
    return json;
}

async function tpUpload(file) {
    const blob = await compressImage(file, 1600, 0.85);
    const fd = new FormData();
    fd.append('csrf_token', TP_CSRF());
    fd.append('photo', blob, 'photo.jpg');
    const res = await fetch('api/photo_upload.php', { method: 'POST', body: fd });
    const json = await res.json().catch(() => ({}));
    if (!res.ok || !json.path) throw new Error(json.error || 'Envoi de la photo impossible');
    return json.path;
}

/* Widget photos multiples : <div class="tp-photos" data-tp-photos> … */
function tpPhotoWidget(root) {
    const list = root.querySelector('.tp-photos-list');
    const input = root.querySelector('input[type=file]');
    const paths = [];
    const render = () => {
        list.innerHTML = paths.map((p, i) =>
            `<div class="tp-thumb"><img src="uploads/${p}" alt=""><button type="button" data-i="${i}" aria-label="Retirer">×</button></div>`
        ).join('');
        root.classList.toggle('has-photos', paths.length > 0);
    };
    list.addEventListener('click', e => {
        const b = e.target.closest('button[data-i]');
        if (b) { paths.splice(+b.dataset.i, 1); render(); }
    });
    input.addEventListener('change', async () => {
        const files = [...input.files];
        input.value = '';
        for (const f of files) {
            const ph = document.createElement('div');
            ph.className = 'tp-thumb tp-thumb-loading';
            ph.textContent = '…';
            list.appendChild(ph);
            try { paths.push(await tpUpload(f)); }
            catch (e) { alert(e.message); }
            render();
        }
    });
    return { get paths() { return paths.slice(); } };
}

function tpToast(msg, ok = true) {
    let t = document.getElementById('tpToast');
    if (!t) { t = document.createElement('div'); t.id = 'tpToast'; document.body.appendChild(t); }
    t.className = 'tp-toast ' + (ok ? 'ok' : 'err');
    t.textContent = msg;
    t.classList.add('show');
    clearTimeout(t._h);
    t._h = setTimeout(() => t.classList.remove('show'), 3200);
}

/* Bouton : désactive pendant l'action, affiche l'erreur */
async function tpRun(btn, fn) {
    if (btn.disabled) return;
    const label = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '…';
    try { await fn(); }
    catch (e) { tpToast(e.message, false); btn.disabled = false; btn.innerHTML = label; }
}

/* Lightbox simple */
document.addEventListener('click', e => {
    const img = e.target.closest('[data-tp-zoom]');
    if (!img) return;
    const box = document.createElement('div');
    box.className = 'tp-lightbox';
    box.innerHTML = `<img src="${img.dataset.tpZoom}" alt="">`;
    box.onclick = () => box.remove();
    document.body.appendChild(box);
});
