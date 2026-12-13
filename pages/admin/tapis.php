<?php
require_once __DIR__ . '/../../lib/tapis.php';
$url = getSetting('tapis_site_url', '');
$token = getSetting('tapis_site_token', '');
$hasToken = $token !== '';
$last = getSetting('tapis_last_sync', '');
$err = getSetting('tapis_sync_error', '');
$db = getDB();
$nbDemandes = (int) $db->query("SELECT COUNT(*) FROM tapis_demandes")->fetchColumn();
?>
<div class="tp-page">
    <a class="tp-back" href="index.php?page=admin/index">← Administration</a>
    <section class="section-card">
        <h3 class="card-section-title">Liaison avec le site keepnew.be</h3>
        <p class="tp-muted">Les demandes de nettoyage de tapis envoyées depuis le site arrivent ici automatiquement (toutes les 2 minutes environ quand l'application est ouverte, ou avec le bouton « Synchroniser »).</p>
        <ol class="tp-check">
            <li>Sur le site, ouvrez <strong>Admin › Réglages › Application interne</strong> et cliquez sur « Générer un jeton ».</li>
            <li>Copiez l'adresse et le jeton affichés, puis collez-les ci-dessous.</li>
        </ol>
        <form id="tpSettings">
            <div class="form-group"><label class="form-label">Adresse des demandes</label><input class="form-input" name="site_url" value="<?= htmlspecialchars($url) ?>" placeholder="https://keepnew.be/api/tapis/demandes"></div>
            <div class="form-group">
                <label class="form-label">Jeton <?= $hasToken ? '<span class="tp-badge tp-badge-green">enregistré, se termine par …' . htmlspecialchars(substr($token, -4)) . '</span>' : '' ?></label>
                <input class="form-input" name="site_token" type="password" autocomplete="off" placeholder="<?= $hasToken ? 'Laisser vide pour garder le jeton actuel' : 'kn_…' ?>">
            </div>
            <div class="tp-actions">
                <button class="btn btn-primary" type="submit">Enregistrer et tester</button>
                <?php if ($hasToken): ?><button class="btn btn-outline tp-danger btn-sm" type="button" id="tpClear">Supprimer le jeton</button><?php endif; ?>
            </div>
        </form>
        <dl class="tp-dl">
            <div><dt>Dernière synchronisation</dt><dd><?= $last ? htmlspecialchars(date('d/m/Y à H:i', strtotime($last))) : 'jamais' ?></dd></div>
            <?php if ($err): ?><div><dt>Dernière erreur</dt><dd class="tp-warn"><?= htmlspecialchars($err) ?></dd></div><?php endif; ?>
            <div><dt>Demandes reçues</dt><dd><?= $nbDemandes ?></dd></div>
        </dl>
    </section>
</div>
<script src="assets/js/tapis.js?v=<?= filemtime(__DIR__ . '/../../assets/js/tapis.js') ?>"></script>
<script>
document.getElementById('tpSettings').addEventListener('submit', e => {
    e.preventDefault();
    const fd = new FormData(e.target);
    tpRun(e.target.querySelector('button[type=submit]'), async () => {
        const r = await tpPost('settings', { site_url: fd.get('site_url'), site_token: fd.get('site_token') });
        if (r.test && !r.test.ok) tpToast('Enregistré, mais le test échoue : ' + (r.test.error === 'not_configured' ? 'jeton manquant' : r.test.error), false);
        else tpToast(r.test ? 'Liaison OK · ' + (r.test.imported || 0) + ' demande(s) importée(s)' : 'Enregistré');
        setTimeout(() => location.reload(), 1800);
    });
});
document.getElementById('tpClear')?.addEventListener('click', e => {
    if (!confirm('Supprimer le jeton ? Les demandes n\'arriveront plus.')) return;
    tpRun(e.currentTarget, async () => { await tpPost('settings', { site_url: document.querySelector('[name=site_url]').value, clear_token: '1' }); location.reload(); });
});
</script>
