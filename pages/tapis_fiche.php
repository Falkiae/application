<?php
require_once __DIR__ . '/../lib/tapis.php';
$db = getDB();
$id = (int) ($_GET['id'] ?? 0);
if (!$id && !empty($_GET['serie'])) {
    $st = $db->prepare("SELECT id FROM tapis WHERE numero_serie = ?");
    $st->execute([strtoupper(trim($_GET['serie']))]);
    $id = (int) $st->fetchColumn();
}
$st = $db->prepare("SELECT t.*, d.nom, d.adresse, d.telephone, d.mode, d.id AS did, l.date_depart, l.date_retour_prevue, l.id AS lot,
        tc.name AS collecte_par, tk.name AS controle_par, tl.name AS livre_par
    FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id LEFT JOIN tapis_lots l ON l.id = t.lot_id
    LEFT JOIN technicians tc ON tc.id = t.collecte_by LEFT JOIN technicians tk ON tk.id = t.controle_by LEFT JOIN technicians tl ON tl.id = t.livre_by
    WHERE t.id = ?");
$st->execute([$id]);
$t = $st->fetch();
if (!$t) { echo '<div class="empty-state"><h3>Tapis introuvable</h3><p><a href="index.php?page=tapis">Retour aux tapis</a></p></div>'; return; }
$ph = tapisPhotos($id);
$hist = $db->prepare("SELECT h.*, te.name AS tech FROM tapis_history h LEFT JOIN technicians te ON te.id = h.technician_id WHERE h.tapis_id = ? ORDER BY h.id DESC");
$hist->execute([$id]);
$canControl = in_array($t['statut'], ['revenu', 'anomalie'], true) || ($t['statut'] === 'controle' && isAdmin());
$fd = fn($x) => $x ? date('d/m/Y H:i', strtotime($x)) : '';
?>
<div class="tp-page">
    <a class="tp-back" href="index.php?page=tapis_demande&id=<?= (int) $t['did'] ?>">← Demande de <?= htmlspecialchars($t['nom']) ?></a>

    <section class="section-card tp-head">
        <div class="tp-head-top">
            <div>
                <div class="tp-serial tp-serial-xl"><?= htmlspecialchars($t['numero_serie'] ?: 'Pas encore collecté') ?></div>
                <div class="tp-card-title"><?= tapisBadge($t['statut']) ?> <strong><?= htmlspecialchars($t['nom']) ?></strong> <span class="tp-muted"><?= htmlspecialchars(tapisCommune($t['adresse'])) ?></span></div>
            </div>
            <div class="tp-total"><?= tapisDims($t) ?><small><?= tapisMoney($t['prix']) ?></small></div>
        </div>
        <?php if ($t['numero_serie']): ?>
        <div class="tp-actions"><a class="btn btn-outline btn-sm" target="_blank" href="index.php?page=tapis_print&tapis=<?= $id ?>">🖨 Imprimer l'étiquette</a></div>
        <?php endif; ?>
    </section>

    <div class="tp-compare">
        <section class="section-card">
            <h3 class="card-section-title">À la collecte</h3>
            <div class="tp-gallery">
                <?php foreach ($ph['collecte'] as $p): ?><img src="uploads/<?= htmlspecialchars($p) ?>" data-tp-zoom="uploads/<?= htmlspecialchars($p) ?>" alt="Photo à la collecte" loading="lazy"><?php endforeach; ?>
                <?php if (!$ph['collecte']): ?><p class="tp-muted">Aucune photo.</p><?php endif; ?>
            </div>
            <p class="tp-defauts"><strong>Défauts notés :</strong> <?= $t['defauts'] ? nl2br(htmlspecialchars($t['defauts'])) : 'aucun' ?></p>
            <?php if ($t['collecte_at']): ?><p class="tp-muted">Le <?= $fd($t['collecte_at']) ?><?= $t['collecte_par'] ? ' par ' . htmlspecialchars($t['collecte_par']) : '' ?></p><?php endif; ?>
        </section>
        <section class="section-card">
            <h3 class="card-section-title">Au retour du nettoyage</h3>
            <div class="tp-gallery">
                <?php foreach ($ph['retour'] as $p): ?><img src="uploads/<?= htmlspecialchars($p) ?>" data-tp-zoom="uploads/<?= htmlspecialchars($p) ?>" alt="Photo au retour" loading="lazy"><?php endforeach; ?>
                <?php if (!$ph['retour']): ?><p class="tp-muted"><?= $t['retour_at'] ? 'Aucune photo.' : 'Pas encore revenu.' ?></p><?php endif; ?>
            </div>
            <?php if ($t['notes_controle']): ?><p class="tp-defauts <?= $t['statut'] === 'anomalie' ? 'tp-anom' : '' ?>"><strong><?= $t['statut'] === 'anomalie' ? 'Anomalie' : 'Contrôle' ?> :</strong> <?= nl2br(htmlspecialchars($t['notes_controle'])) ?></p><?php endif; ?>
            <?php if ($t['controle_at']): ?><p class="tp-muted">Contrôlé le <?= $fd($t['controle_at']) ?><?= $t['controle_par'] ? ' par ' . htmlspecialchars($t['controle_par']) : '' ?></p><?php endif; ?>
        </section>
    </div>

    <?php if ($canControl): ?>
    <section class="section-card">
        <h3 class="card-section-title">Contrôle du tapis</h3>
        <ol class="tp-check">
            <li>Vérifiez que l'étiquette porte bien <strong><?= htmlspecialchars($t['numero_serie']) ?></strong> et que le tapis correspond aux photos de collecte.</li>
            <li>Comparez avec le rapport du prestataire et les défauts notés au départ.</li>
            <li>Prenez une photo du tapis propre, avant de l'emballer.</li>
        </ol>
        <form id="tpControl">
            <div class="tp-photos" data-tp-photos>
                <div class="tp-photos-list"></div>
                <label class="btn btn-primary btn-camera">📷 Photo au retour<input type="file" accept="image/*" capture="environment" multiple class="photo-file-input"></label>
            </div>
            <div class="tp-result">
                <label class="tp-res-ok"><input type="radio" name="resultat" value="controle" <?= $t['statut'] !== 'anomalie' ? 'checked' : '' ?>> ✓ Conforme, prêt à livrer</label>
                <label class="tp-res-ko"><input type="radio" name="resultat" value="anomalie" <?= $t['statut'] === 'anomalie' ? 'checked' : '' ?>> ⚠ Anomalie</label>
            </div>
            <div class="form-group"><label class="form-label">Remarque <span class="label-optional">(obligatoire en cas d'anomalie)</span></label><textarea class="form-input" name="notes_controle" rows="2" placeholder="Ex. tache toujours visible, franges abîmées non signalées au départ…"><?= htmlspecialchars($t['notes_controle'] ?? '') ?></textarea></div>
            <?php if ($t['statut'] === 'anomalie' && !isAdmin()): ?><p class="tp-hint">Seul l'administrateur peut lever une anomalie.</p><?php endif; ?>
            <button class="btn btn-primary btn-full" type="submit">Enregistrer le contrôle</button>
        </form>
    </section>
    <?php endif; ?>

    <section class="section-card">
        <h3 class="card-section-title">Parcours</h3>
        <ul class="tp-steps">
            <?php foreach ([
                ['Collecté', $t['collecte_at']],
                ['Parti au nettoyage' . ($t['lot'] ? ' (lot #' . (int) $t['lot'] . ')' : ''), $t['depart_at']],
                ['Revenu', $t['retour_at']],
                ['Contrôlé', $t['controle_at']],
                ['Livré' . ($t['service_id'] ? ' · prestation #' . (int) $t['service_id'] : ''), $t['livre_at']],
            ] as [$l, $at]): ?>
            <li class="<?= $at ? 'done' : '' ?>"><span><?= htmlspecialchars($l) ?></span><time><?= $at ? $fd($at) : '—' ?></time></li>
            <?php endforeach; ?>
        </ul>
        <ol class="tp-timeline">
            <?php foreach ($hist->fetchAll() as $h): ?>
            <li><time><?= htmlspecialchars(date('d/m H:i', strtotime($h['created_at']))) ?></time> <?= htmlspecialchars($h['details'] ?? $h['action']) ?><?= $h['tech'] ? ' <span class="tp-muted">· ' . htmlspecialchars($h['tech']) . '</span>' : '' ?></li>
            <?php endforeach; ?>
        </ol>
    </section>
</div>
<script src="assets/js/tapis.js?v=<?= filemtime(__DIR__ . '/../assets/js/tapis.js') ?>"></script>
<script>
(() => {
    const f = document.getElementById('tpControl');
    if (!f) return;
    const w = tpPhotoWidget(f.querySelector('[data-tp-photos]'));
    f.addEventListener('submit', e => {
        e.preventDefault();
        const fd = new FormData(f);
        tpRun(f.querySelector('button[type=submit]'), async () => {
            await tpPost('control', { tapis_id: <?= $id ?>, resultat: fd.get('resultat'), notes_controle: fd.get('notes_controle'), photos: w.paths });
            tpToast(fd.get('resultat') === 'anomalie' ? 'Anomalie enregistrée, l\'administrateur est prévenu' : 'Contrôle enregistré');
            setTimeout(() => location.href = 'index.php?page=tapis_demande&id=<?= (int) $t['did'] ?>', 900);
        });
    });
})();
</script>
