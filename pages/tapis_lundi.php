<?php
require_once __DIR__ . '/../lib/tapis.php';
$db = getDB();
$atelier = $db->query("SELECT t.*, d.nom, d.adresse FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id WHERE t.statut = 'collecte' ORDER BY t.numero_serie")->fetchAll();
$lots = $db->query("SELECT l.*, (SELECT COUNT(*) FROM tapis t WHERE t.lot_id = l.id) AS nb FROM tapis_lots l WHERE l.statut = 'parti' ORDER BY l.date_depart, l.id")->fetchAll();
$recents = $db->query("SELECT l.*, (SELECT COUNT(*) FROM tapis t WHERE t.lot_id = l.id) AS nb FROM tapis_lots l WHERE l.statut = 'revenu' ORDER BY l.id DESC LIMIT 8")->fetchAll();
$lotTapis = $db->prepare("SELECT t.*, d.nom, d.adresse FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id WHERE t.lot_id = ? ORDER BY t.numero_serie");
$depart = date('N') == 1 ? date('Y-m-d') : date('Y-m-d', strtotime('next monday'));
$retour = date('Y-m-d', strtotime($depart . ' +7 days'));
$jours = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
$fj = fn($x) => $x ? $jours[(int) date('w', strtotime($x))] . ' ' . date('d/m', strtotime($x)) : '—';
?>
<div class="tp-page">
    <a class="tp-back" href="index.php?page=tapis">← Tous les tapis</a>

    <section class="section-card">
        <h3 class="card-section-title">Préparer un départ au nettoyage</h3>
        <?php if (!$atelier): ?>
        <p class="tp-muted">Aucun tapis collecté en attente à l'atelier.</p>
        <?php else: ?>
        <form id="tpLot">
            <p class="tp-muted">Vérifiez que chaque tapis porte son étiquette, puis cochez ceux qui partent.</p>
            <div class="tp-checklist">
                <label class="tp-check-all"><input type="checkbox" checked data-all> Tout cocher (<?= count($atelier) ?>)</label>
                <?php foreach ($atelier as $t): ?>
                <label class="tp-check-row"><input type="checkbox" name="tapis_ids" value="<?= (int) $t['id'] ?>" checked>
                    <span class="tp-serial"><?= htmlspecialchars($t['numero_serie']) ?></span>
                    <span><?= htmlspecialchars($t['nom']) ?> <span class="tp-muted">· <?= tapisDims($t) ?><?= ($c = tapisCommune($t['adresse'])) ? ' · ' . htmlspecialchars($c) : '' ?></span></span>
                    <?php if ($t['defauts']): ?><span class="tp-warn">défauts</span><?php endif; ?>
                </label>
                <?php endforeach; ?>
            </div>
            <div class="tp-grid2">
                <div class="form-group"><label class="form-label">Date de départ</label><input class="form-input" type="date" name="date_depart" value="<?= $depart ?>"></div>
                <div class="form-group"><label class="form-label">Retour prévu</label><input class="form-input" type="date" name="date_retour_prevue" value="<?= $retour ?>"></div>
            </div>
            <div class="form-group"><label class="form-label">Note <span class="label-optional">(optionnel)</span></label><input class="form-input" name="notes" placeholder="Ex. remis à …"></div>
            <div class="tp-actions">
                <a class="btn btn-outline" target="_blank" id="tpPrintSel" href="#">🖨 Étiquettes des tapis cochés</a>
                <button class="btn btn-primary" type="submit">Créer le lot et marquer « partis »</button>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <?php foreach ($lots as $l): $lotTapis->execute([$l['id']]); $lt = $lotTapis->fetchAll(); $restants = array_filter($lt, fn($t) => $t['statut'] === 'nettoyage'); ?>
    <section class="section-card tp-lot">
        <div class="tp-head-top">
            <h3 class="card-section-title">Lot #<?= (int) $l['id'] ?> · parti <?= $fj($l['date_depart']) ?></h3>
            <span class="tp-muted"><?= (int) $l['nb'] ?> tapis · retour prévu <?= $fj($l['date_retour_prevue']) ?></span>
        </div>
        <div class="tp-actions"><a class="btn btn-outline btn-sm" target="_blank" href="index.php?page=tapis_print&lot=<?= (int) $l['id'] ?>&bon=1">🖨 Bon de remise</a> <a class="btn btn-outline btn-sm" target="_blank" href="index.php?page=tapis_print&lot=<?= (int) $l['id'] ?>">🖨 Étiquettes</a></div>
        <form class="tp-return" data-lot="<?= (int) $l['id'] ?>">
            <div class="tp-checklist">
                <?php foreach ($lt as $t): $isBack = $t['statut'] !== 'nettoyage'; ?>
                <label class="tp-check-row <?= $isBack ? 'is-done' : '' ?>"><input type="checkbox" name="tapis_ids" value="<?= (int) $t['id'] ?>" <?= $isBack ? 'disabled checked' : 'checked' ?>>
                    <span class="tp-serial"><?= htmlspecialchars($t['numero_serie']) ?></span>
                    <span><?= htmlspecialchars($t['nom']) ?> <span class="tp-muted">· <?= tapisDims($t) ?></span></span>
                    <?= $isBack ? tapisBadge($t['statut']) : '' ?>
                </label>
                <?php endforeach; ?>
            </div>
            <?php if ($restants): ?>
            <div class="tp-photos" data-tp-photos>
                <div class="tp-photos-list"></div>
                <label class="btn btn-outline btn-sm btn-camera">📄 Rapport du prestataire (photo)<input type="file" accept="image/*" multiple class="photo-file-input"></label>
            </div>
            <button class="btn btn-primary" type="submit">Tapis cochés revenus → à contrôler</button>
            <?php endif; ?>
        </form>
    </section>
    <?php endforeach; ?>

    <?php if ($recents): ?>
    <h3 class="card-section-title tp-h3">Lots revenus</h3>
    <div class="tp-list">
        <?php foreach ($recents as $l): $rap = json_decode($l['rapport_paths'] ?? '[]', true) ?: []; ?>
        <div class="tp-card">
            <div class="tp-card-main">
                <div class="tp-card-title"><strong>Lot #<?= (int) $l['id'] ?></strong> <span class="tp-muted">parti <?= $fj($l['date_depart']) ?> · revenu <?= $fj($l['date_retour']) ?> · <?= (int) $l['nb'] ?> tapis</span></div>
                <?php if ($rap): ?><div class="tp-thumbs"><?php foreach ($rap as $p): ?><img src="uploads/<?= htmlspecialchars($p) ?>" data-tp-zoom="uploads/<?= htmlspecialchars($p) ?>" alt="Rapport"><?php endforeach; ?></div><?php endif; ?>
            </div>
            <a class="btn btn-outline btn-sm" target="_blank" href="index.php?page=tapis_print&lot=<?= (int) $l['id'] ?>&bon=1">Bon</a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<script src="assets/js/tapis.js?v=<?= filemtime(__DIR__ . '/../assets/js/tapis.js') ?>"></script>
<script>
(() => {
    const f = document.getElementById('tpLot');
    if (f) {
        const boxes = () => [...f.querySelectorAll('input[name=tapis_ids]')];
        const sel = () => boxes().filter(b => b.checked).map(b => b.value);
        const upd = () => { document.getElementById('tpPrintSel').href = 'index.php?page=tapis_print&ids=' + sel().join(','); };
        f.querySelector('[data-all]').addEventListener('change', e => { boxes().forEach(b => b.checked = e.target.checked); upd(); });
        f.addEventListener('change', upd); upd();
        f.addEventListener('submit', e => {
            e.preventDefault();
            const fd = new FormData(f);
            tpRun(f.querySelector('button[type=submit]'), async () => {
                if (!sel().length) throw new Error('Cochez au moins un tapis');
                const r = await tpPost('lot_create', { tapis_ids: sel(), date_depart: fd.get('date_depart'), date_retour_prevue: fd.get('date_retour_prevue'), notes: fd.get('notes') });
                tpToast('Lot #' + r.lot_id + ' créé (' + r.count + ' tapis)');
                window.open('index.php?page=tapis_print&lot=' + r.lot_id + '&bon=1', '_blank');
                setTimeout(() => location.reload(), 900);
            });
        });
    }
    document.querySelectorAll('form.tp-return').forEach(rf => {
        const holder = rf.querySelector('[data-tp-photos]');
        const w = holder ? tpPhotoWidget(holder) : { paths: [] };
        rf.addEventListener('submit', e => {
            e.preventDefault();
            const ids = [...rf.querySelectorAll('input[name=tapis_ids]:checked:not(:disabled)')].map(b => b.value);
            tpRun(rf.querySelector('button[type=submit]'), async () => {
                if (!ids.length) throw new Error('Cochez les tapis revenus');
                const r = await tpPost('lot_return', { lot_id: rf.dataset.lot, tapis_ids: ids, rapport: w.paths });
                tpToast(r.count + ' tapis à contrôler');
                setTimeout(() => location.href = 'index.php?page=tapis&tab=a_controler', 900);
            });
        });
    });
})();
</script>
