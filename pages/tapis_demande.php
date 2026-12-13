<?php
require_once __DIR__ . '/../lib/tapis.php';
$db = getDB();
$id = (int) ($_GET['id'] ?? 0);
$st = $db->prepare("SELECT d.*, c.nom AS client_nom FROM tapis_demandes d LEFT JOIN clients c ON c.id = d.client_id WHERE d.id = ?");
$st->execute([$id]);
$d = $st->fetch();
if (!$d) { echo '<div class="empty-state"><h3>Demande introuvable</h3><p><a href="index.php?page=tapis">Retour aux tapis</a></p></div>'; return; }

$st = $db->prepare("SELECT * FROM tapis WHERE demande_id = ? ORDER BY (statut = 'annule'), id");
$st->execute([$id]);
$tapis = $st->fetchAll();
$actifs = array_values(array_filter($tapis, fn($t) => $t['statut'] !== 'annule'));
$payload = json_decode($d['payload_json'] ?? '', true) ?: [];
$hist = $db->prepare("SELECT h.*, t.name AS tech, tp.numero_serie FROM tapis_history h LEFT JOIN technicians t ON t.id = h.technician_id LEFT JOIN tapis tp ON tp.id = h.tapis_id WHERE h.demande_id = ? OR h.tapis_id IN (SELECT id FROM tapis WHERE demande_id = ?) ORDER BY h.id DESC LIMIT 100");
$hist->execute([$id, $id]);
$history = $hist->fetchAll();

$open = in_array($d['statut'], ['confirmee', 'en_cours'], true);
$aLivrer = array_values(array_filter($actifs, fn($t) => $t['statut'] !== 'livre'));
$pretALivrer = $open && $aLivrer && !array_filter($aLivrer, fn($t) => $t['statut'] !== 'controle');
$anomalies = array_filter($actifs, fn($t) => $t['statut'] === 'anomalie');
$collectes = array_filter($actifs, fn($t) => $t['numero_serie']);
$sumPrix = array_sum(array_map(fn($t) => (float) $t['prix'], $aLivrer));
$montantDefaut = abs($sumPrix - (float) $d['sous_total']) < 0.01 && count($aLivrer) === count($actifs) ? (float) $d['total'] : max(0, $sumPrix - (float) $d['remise']);
$jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
$fmtJour = fn($x) => $x ? $jours[(int) date('w', strtotime($x))] . ' ' . date('d/m/Y', strtotime($x)) : '—';
$tel = preg_replace('/[^\d+]/', '', (string) $d['telephone']);
$smsSent = tapisSmsSent($id);
$smsReady = (bool) array_filter($actifs, fn($t) => in_array($t['statut'], ['controle', 'livre'], true));
$sms = [];
if ($open && $tel) foreach (TAPIS_SMS as $k => $m) {
    $r = tapisSmsRender($k, $d);
    $sms[$k] = ['label' => $m['button'], 'title' => $m['label'], 'text' => $r['text'], 'phone' => $r['phone'],
                'sent' => isset($smsSent[$k]) ? date('d/m', strtotime($smsSent[$k])) : '', 'disabled' => $k === 'pret' && !$smsReady];
}
?>
<div class="tp-page">
    <a class="tp-back" href="index.php?page=tapis">← Tous les tapis</a>

    <section class="section-card tp-head">
        <div class="tp-head-top">
            <div>
                <h2 class="tp-h2"><?= htmlspecialchars($d['nom']) ?></h2>
                <div class="tp-card-title">
                    <?= tapisBadge($d['statut'], true) ?>
                    <span class="tp-badge <?= $d['mode'] === 'atelier' ? 'tp-badge-rose' : 'tp-badge-blue' ?>"><?= $d['mode'] === 'atelier' ? 'Dépôt et retrait à l\'atelier' : 'Enlèvement à domicile' ?></span>
                    <?php if ($d['site_id']): ?><span class="tp-muted">Demande site #<?= (int) $d['site_id'] ?> · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($d['created_at']))) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="tp-total"><?= tapisMoney($d['total']) ?><?php if ((float) $d['remise'] > 0): ?><small>dont −<?= tapisMoney($d['remise']) ?> dépôt atelier</small><?php endif; ?></div>
        </div>

        <div class="tp-contact">
            <?php if ($tel): ?><a class="btn btn-outline btn-sm" href="tel:<?= htmlspecialchars($tel) ?>">📞 <?= htmlspecialchars($d['telephone']) ?></a><?php endif; ?>
            <?php if ($d['email']): ?><a class="btn btn-outline btn-sm" href="mailto:<?= htmlspecialchars($d['email']) ?>">✉ <?= htmlspecialchars($d['email']) ?></a><?php endif; ?>
            <?php if ($d['adresse']): ?><a class="btn btn-outline btn-sm" target="_blank" rel="noopener" href="https://www.google.com/maps/dir/?api=1&destination=<?= urlencode($d['adresse']) ?>">📍 <?= htmlspecialchars($d['adresse']) ?></a><?php endif; ?>
        </div>

        <dl class="tp-dl">
            <?php if ($d['date_collecte']): ?>
            <div><dt><?= $d['mode'] === 'atelier' ? "Dépôt prévu à l'atelier" : 'Enlèvement souhaité' ?></dt><dd><?= htmlspecialchars($fmtJour($d['date_collecte'])) ?><?= $d['creneau'] ? ' · ' . htmlspecialchars($d['creneau']) : '' ?></dd></div>
            <?php endif; ?>
            <?php if ($d['remarques']): ?><div><dt>Remarques du client</dt><dd><?= nl2br(htmlspecialchars($d['remarques'])) ?></dd></div><?php endif; ?>
            <?php if (!empty($payload['engagement']['accepte_le'])): ?><div><dt>Engagement de présence</dt><dd>Accepté le <?= htmlspecialchars(date('d/m/Y à H:i', strtotime($payload['engagement']['accepte_le']))) ?></dd></div><?php endif; ?>
            <?php if ($d['client_nom']): ?><div><dt>Client connu</dt><dd><?= htmlspecialchars($d['client_nom']) ?></dd></div><?php endif; ?>
            <?php if ($d['notes_internes']): ?><div><dt>Notes internes</dt><dd><?= nl2br(htmlspecialchars($d['notes_internes'])) ?></dd></div><?php endif; ?>
        </dl>

        <?php if ($sms): ?>
        <div class="tp-sms-box<?= !isset($smsSent['confirmation']) ? ' tp-sms-box--hot' : '' ?>" id="tpSmsBox">
            <div class="tp-sms-head"><strong>💬 Prévenir le client</strong>
                <?php if (!isset($smsSent['confirmation'])): ?><span class="tp-muted">Demande confirmée : envoyez-lui le SMS de confirmation.</span><?php endif; ?></div>
            <div class="tp-sms-btns">
                <?php foreach ($sms as $k => $m): ?>
                <button type="button" class="btn btn-sm <?= $m['sent'] ? 'btn-outline' : ($k === 'confirmation' ? 'btn-primary' : 'btn-outline') ?>" data-sms="<?= $k ?>"<?= $m['disabled'] ? ' disabled title="Disponible quand un tapis est contrôlé"' : '' ?>>
                    <?= htmlspecialchars($m['label']) ?><?php if ($m['sent']): ?> <span class="tp-sms-ok">✓ envoyé le <?= $m['sent'] ?></span><?php endif; ?>
                </button>
                <?php endforeach; ?>
            </div>
        </div>
        <dialog class="tp-sms-dlg" id="tpSmsDlg">
            <form method="dialog">
                <h3 class="card-section-title" data-sms-title></h3>
                <p class="tp-muted">À <?= htmlspecialchars($d['nom']) ?> · <?= htmlspecialchars($d['telephone']) ?></p>
                <textarea class="form-input" rows="7" data-sms-text></textarea>
                <p class="tp-hint" data-sms-count></p>
                <div class="tp-actions">
                    <a class="btn btn-primary" data-sms-open href="#">📱 Ouvrir dans Messages</a>
                    <button type="button" class="btn btn-outline" data-sms-copy>Copier le texte</button>
                    <button type="button" class="btn btn-outline" data-sms-done>Marquer comme envoyé</button>
                    <button class="btn btn-outline" value="cancel">Fermer</button>
                </div>
            </form>
        </dialog>
        <?php endif; ?>

        <div class="tp-actions">
            <?php if ($d['statut'] === 'nouvelle'): ?>
            <button class="btn btn-primary" data-act="confirm">Confirmer la demande</button>
            <?php endif; ?>
            <?php if (in_array($d['statut'], ['nouvelle', 'confirmee', 'en_cours'], true)): ?>
            <button class="btn btn-outline" type="button" onclick="document.getElementById('tpEdit').hidden = !document.getElementById('tpEdit').hidden">Modifier les infos</button>
            <?php endif; ?>
            <?php if (in_array($d['statut'], ['nouvelle', 'confirmee'], true) && !$collectes): ?>
            <button class="btn btn-outline tp-danger" data-act="cancel" data-confirm="Annuler cette demande ?">Annuler la demande</button>
            <?php endif; ?>
            <?php if ($d['statut'] === 'annulee' && isAdmin()): ?>
            <button class="btn btn-outline" data-act="reopen">Rouvrir</button>
            <?php endif; ?>
            <?php if ($collectes): ?>
            <a class="btn btn-outline" target="_blank" href="index.php?page=tapis_print&demande=<?= $id ?>">🖨 Étiquettes</a>
            <?php endif; ?>
        </div>


        <form id="tpEdit" class="tp-edit" hidden>
            <div class="tp-grid2">
                <div class="form-group"><label class="form-label">Date d'enlèvement</label><input class="form-input" type="date" name="date_collecte" value="<?= htmlspecialchars($d['date_collecte'] ?? '') ?>"></div>
                <div class="form-group"><label class="form-label">Créneau</label><input class="form-input" name="creneau" value="<?= htmlspecialchars($d['creneau'] ?? '') ?>"></div>
                <div class="form-group"><label class="form-label">Téléphone</label><input class="form-input" name="telephone" value="<?= htmlspecialchars($d['telephone'] ?? '') ?>"></div>
                <div class="form-group"><label class="form-label">Adresse</label><input class="form-input" name="adresse" value="<?= htmlspecialchars($d['adresse'] ?? '') ?>"></div>
            </div>
            <div class="form-group"><label class="form-label">Notes internes</label><textarea class="form-input" name="notes_internes" rows="2"><?= htmlspecialchars($d['notes_internes'] ?? '') ?></textarea></div>
            <button class="btn btn-primary btn-sm" type="submit">Enregistrer</button>
        </form>
    </section>

    <h3 class="card-section-title tp-h3">Tapis (<?= count($actifs) ?>)</h3>
    <?php if ($d['statut'] === 'nouvelle'): ?><p class="tp-muted">Confirmez la demande (après avoir appelé le client) pour pouvoir collecter les tapis.</p><?php endif; ?>

    <div class="tp-rugs">
    <?php foreach ($tapis as $i => $t): $ph = tapisPhotos((int) $t['id']); ?>
        <article class="section-card tp-rug <?= $t['statut'] === 'annule' ? 'is-cancel' : '' ?>" id="tapis-<?= (int) $t['id'] ?>">
            <header class="tp-rug-head">
                <div>
                    <?php if ($t['numero_serie']): ?>
                    <a class="tp-serial tp-serial-lg" href="index.php?page=tapis_fiche&id=<?= (int) $t['id'] ?>"><?= htmlspecialchars($t['numero_serie']) ?></a>
                    <?php else: ?>
                    <strong>Tapis <?= $i + 1 ?></strong>
                    <?php endif; ?>
                    <span class="tp-muted"><?= tapisDims($t) ?> · <?= tapisMoney($t['prix']) ?></span>
                </div>
                <?= tapisBadge($t['statut']) ?>
            </header>

            <?php if ($t['statut'] === 'attendu' && $open): ?>
            <form class="tp-collect" data-tapis="<?= (int) $t['id'] ?>">
                <div class="tp-photos" data-tp-photos>
                    <div class="tp-photos-list"></div>
                    <label class="btn btn-primary btn-camera">
                        📷 Photo du tapis
                        <input type="file" accept="image/*" capture="environment" multiple class="photo-file-input">
                    </label>
                    <p class="tp-hint">Le tapis entier, puis chaque défaut visible (tache, usure, franges, trou…).</p>
                </div>
                <div class="tp-grid3">
                    <div class="form-group"><label class="form-label">Largeur (cm)</label><input class="form-input" type="number" inputmode="numeric" name="largeur" value="<?= (int) $t['largeur'] ?: '' ?>" required></div>
                    <div class="form-group"><label class="form-label">Longueur (cm)</label><input class="form-input" type="number" inputmode="numeric" name="longueur" value="<?= (int) $t['longueur'] ?: '' ?>" required></div>
                    <div class="form-group"><label class="form-label">Prix (€)</label><input class="form-input" type="number" step="0.01" inputmode="decimal" name="prix" value="<?= htmlspecialchars((string) (float) $t['prix']) ?>"></div>
                </div>
                <div class="form-group"><label class="form-label">Défauts visibles <span class="label-optional">(optionnel)</span></label><textarea class="form-input" name="defauts" rows="2" placeholder="Ex. tache claire coin gauche, franges abîmées côté porte"></textarea></div>
                <div class="tp-actions">
                    <button class="btn btn-primary" type="submit">Valider la collecte → n° de série</button>
                    <button class="btn btn-outline tp-danger btn-sm" type="button" data-cancel-tapis="<?= (int) $t['id'] ?>">Retirer ce tapis</button>
                </div>
            </form>
            <?php elseif ($t['numero_serie']): ?>
            <div class="tp-rug-body">
                <div class="tp-thumbs">
                    <?php foreach (array_slice($ph['collecte'], 0, 4) as $p): ?><img src="uploads/<?= htmlspecialchars($p) ?>" data-tp-zoom="uploads/<?= htmlspecialchars($p) ?>" alt="Photo à la collecte" loading="lazy"><?php endforeach; ?>
                </div>
                <?php if ($t['defauts']): ?><p class="tp-defauts"><strong>Défauts à la collecte :</strong> <?= nl2br(htmlspecialchars($t['defauts'])) ?></p><?php endif; ?>
                <?php if ($t['statut'] === 'anomalie'): ?><p class="tp-defauts tp-anom"><strong>Anomalie :</strong> <?= nl2br(htmlspecialchars($t['notes_controle'] ?? '')) ?></p><?php endif; ?>
                <a class="btn btn-outline btn-sm" href="index.php?page=tapis_fiche&id=<?= (int) $t['id'] ?>"><?= in_array($t['statut'], ['revenu', 'anomalie'], true) ? 'Contrôler' : 'Voir la fiche' ?> →</a>
            </div>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
    </div>
    <?php if ($open): ?>
    <button class="btn btn-outline btn-sm tp-self-start" data-act="add_tapis">+ Ajouter un tapis non prévu</button>
    <?php endif; ?>

    <?php if ($pretALivrer): ?>
    <section class="section-card tp-deliver">
        <h3 class="card-section-title">Livraison<?= $d['mode'] === 'atelier' ? ' (retrait à l\'atelier)' : '' ?></h3>
        <p class="tp-muted"><?= count($aLivrer) ?> tapis contrôlé<?= count($aLivrer) > 1 ? 's' : '' ?> et prêt<?= count($aLivrer) > 1 ? 's' : '' ?>. La prestation « Tapis » sera créée automatiquement.</p>
        <form id="tpDeliver">
            <div class="tp-grid2">
                <div class="form-group">
                    <label class="form-label">Montant encaissé (€)</label>
                    <input class="form-input" type="number" step="0.01" inputmode="decimal" name="montant" value="<?= number_format($montantDefaut, 2, '.', '') ?>" required>
                    <?php if (abs($montantDefaut - (float) $d['total']) > 0.009): ?><p class="tp-hint">Prix modifié à la collecte (demande initiale : <?= tapisMoney($d['total']) ?>). Vérifiez le forfait minimum.</p><?php endif; ?>
                </div>
                <div class="form-group">
                    <label class="form-label">Paiement</label>
                    <div class="tp-pay">
                        <?php foreach (['qrcode' => 'QR code', 'cash' => 'Cash', 'virement' => 'Virement', 'facture' => 'Facture'] as $k => $l): ?>
                        <label><input type="radio" name="paiement" value="<?= $k ?>"> <?= $l ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="tp-photos" data-tp-photos>
                <div class="tp-photos-list"></div>
                <label class="btn btn-outline btn-sm btn-camera">📷 Photo de la remise <span class="label-optional">(optionnel)</span><input type="file" accept="image/*" capture="environment" multiple class="photo-file-input"></label>
            </div>
            <button class="btn btn-primary btn-full" type="submit">Tapis remis au client · créer la prestation</button>
        </form>
    </section>
    <?php elseif ($open && $anomalies): ?>
    <div class="alert alert-error">Livraison bloquée : <?= count($anomalies) ?> tapis en anomalie. L'administrateur doit la lever depuis la fiche du tapis.</div>
    <?php endif; ?>

    <?php $sids = array_unique(array_filter(array_column($actifs, 'service_id'))); if ($sids): ?>
    <p class="tp-muted">Prestation créée : <?php foreach ($sids as $sid): ?><a href="index.php?page=prestation_edit&id=<?= (int) $sid ?>">#<?= (int) $sid ?></a> <?php endforeach; ?></p>
    <?php endif; ?>

    <h3 class="card-section-title tp-h3">Historique</h3>
    <ol class="tp-timeline">
        <?php foreach ($history as $h): ?>
        <li><time><?= htmlspecialchars(date('d/m H:i', strtotime($h['created_at']))) ?></time> <?= $h['numero_serie'] ? '<span class="tp-serial">' . htmlspecialchars($h['numero_serie']) . '</span> ' : '' ?><?= htmlspecialchars($h['details'] ?? $h['action']) ?><?= $h['tech'] ? ' <span class="tp-muted">· ' . htmlspecialchars($h['tech']) . '</span>' : '' ?></li>
        <?php endforeach; ?>
    </ol>
</div>
<script src="assets/js/tapis.js?v=<?= filemtime(__DIR__ . '/../assets/js/tapis.js') ?>"></script>
<script>
(() => {
    const DID = <?= $id ?>;
    const reload = (msg) => { if (msg) tpToast(msg); setTimeout(() => location.reload(), msg ? 800 : 0); };
    document.querySelectorAll('[data-act]').forEach(b => b.addEventListener('click', () => {
        if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
        tpRun(b, async () => { await tpPost(b.dataset.act, { demande_id: DID }); reload(); });
    }));
    const SMS = <?= json_encode($sms, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
    const dlg = document.getElementById('tpSmsDlg');
    if (dlg) {
        const ta = dlg.querySelector('[data-sms-text]'), cnt = dlg.querySelector('[data-sms-count]'), open = dlg.querySelector('[data-sms-open]');
        let cur = null;
        const sync = () => {
            const t = ta.value;
            cnt.textContent = t.length + ' caractères';
            const sep = /iPhone|iPad|iPod|Macintosh/.test(navigator.userAgent) ? '&' : '?';
            open.href = 'sms:' + cur.phone + sep + 'body=' + encodeURIComponent(t);
        };
        const logSent = async () => {
            const r = await tpPost('sms_log', { demande_id: DID, moment: cur.key });
            const b = document.querySelector('[data-sms="' + cur.key + '"]');
            b.querySelector('.tp-sms-ok')?.remove();
            b.insertAdjacentHTML('beforeend', ' <span class="tp-sms-ok">✓ envoyé le ' + r.at + '</span>');
            b.classList.replace('btn-primary', 'btn-outline');
        };
        ta.addEventListener('input', sync);
        document.querySelectorAll('[data-sms]').forEach(b => b.addEventListener('click', () => {
            cur = { key: b.dataset.sms, ...SMS[b.dataset.sms] };
            if (cur.sent && !confirm('Ce SMS a déjà été envoyé le ' + cur.sent + '. Le renvoyer ?')) return;
            dlg.querySelector('[data-sms-title]').textContent = cur.title;
            ta.value = cur.text; sync(); dlg.showModal();
        }));
        open.addEventListener('click', () => { logSent().catch(() => {}); setTimeout(() => dlg.close(), 300); });
        dlg.querySelector('[data-sms-copy]').addEventListener('click', async () => {
            try { await navigator.clipboard.writeText(ta.value); } catch (e) { ta.select(); document.execCommand('copy'); }
            tpToast('Texte copié');
        });
        const done = dlg.querySelector('[data-sms-done]');
        done.addEventListener('click', () => tpRun(done, async () => { await logSent(); dlg.close(); tpToast('Noté comme envoyé'); done.disabled = false; done.textContent = 'Marquer comme envoyé'; }));
    }
    document.querySelectorAll('[data-cancel-tapis]').forEach(b => b.addEventListener('click', () => {
        if (!confirm('Retirer ce tapis de la demande ?')) return;
        tpRun(b, async () => { await tpPost('cancel_tapis', { tapis_id: b.dataset.cancelTapis }); reload(); });
    }));
    document.getElementById('tpEdit')?.addEventListener('submit', e => {
        e.preventDefault();
        const f = e.target;
        tpRun(f.querySelector('button'), async () => { await tpPost('update_demande', { demande_id: DID, ...Object.fromEntries(new FormData(f)) }); reload('Enregistré'); });
    });
    document.querySelectorAll('form.tp-collect').forEach(f => {
        const w = tpPhotoWidget(f.querySelector('[data-tp-photos]'));
        f.addEventListener('submit', e => {
            e.preventDefault();
            const data = Object.fromEntries(new FormData(f));
            delete data[''];
            tpRun(f.querySelector('button[type=submit]'), async () => {
                if (!w.paths.length) throw new Error('Prenez au moins une photo du tapis');
                const r = await tpPost('collect', { tapis_id: f.dataset.tapis, longueur: data.longueur, largeur: data.largeur, prix: data.prix, defauts: data.defauts, photos: w.paths });
                reload('Collecté : ' + r.serial + '. Notez ce numéro sur l\'étiquette.');
            });
        });
    });
    const dv = document.getElementById('tpDeliver');
    if (dv) {
        const w = tpPhotoWidget(dv.querySelector('[data-tp-photos]'));
        dv.addEventListener('submit', e => {
            e.preventDefault();
            const fd = new FormData(dv);
            tpRun(dv.querySelector('button[type=submit]'), async () => {
                if (!fd.get('paiement')) throw new Error('Choisissez le mode de paiement');
                await tpPost('deliver', { demande_id: DID, montant: fd.get('montant'), paiement: fd.get('paiement'), photos: w.paths });
                reload('Livré. Prestation créée.');
            });
        });
    }
})();
</script>
