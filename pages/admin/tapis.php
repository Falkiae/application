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

    <section class="section-card">
        <h3 class="card-section-title">Messages SMS</h3>
        <p class="tp-muted">Textes pré-remplis des boutons « Prévenir le client » d'une demande. Le SMS part de votre téléphone (app Messages) et reste modifiable avant l'envoi. Champs : cliquez pour insérer.</p>
        <div class="tp-sms-vars">
            <?php foreach (['{prenom}' => 'Prénom', '{nom}' => 'Nom complet', '{date}' => 'Jour (lundi 21/12)', '{creneau}' => 'Créneau', '{adresse}' => 'Adresse du client', '{total}' => 'Total', '{nb_tapis}' => 'Nombre de tapis', '{series}' => 'N° de série', '{atelier}' => "Adresse de l'atelier", '{itineraire}' => 'Lien Google Maps', '{telephone_keepnew}' => 'Votre téléphone'] as $k => $l): ?>
            <button type="button" class="tp-chip" data-var="<?= $k ?>" title="<?= htmlspecialchars($l) ?>"><?= $k ?></button>
            <?php endforeach; ?>
        </div>
        <form id="tpSms">
            <?php foreach (TAPIS_SMS as $k => $m): ?>
            <h4 class="tp-sms-h"><?= htmlspecialchars($m['label']) ?></h4>
            <div class="tp-grid2">
                <?php foreach (['home' => 'Enlèvement à domicile', 'atelier' => "Dépôt à l'atelier"] as $v => $vl): ?>
                <div class="form-group">
                    <label class="form-label"><?= $vl ?> <button type="button" class="tp-link" data-reset="<?= $k . '_' . $v ?>">Rétablir</button></label>
                    <textarea class="form-input" rows="4" name="<?= $k . '_' . $v ?>" data-default="<?= htmlspecialchars($m[$v]) ?>"><?= htmlspecialchars(tapisSmsTemplate($k, $v)) ?></textarea>
                    <p class="tp-hint" data-preview></p>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endforeach; ?>
            <div class="tp-grid2">
                <div class="form-group"><label class="form-label">Adresse de l'atelier ({atelier})</label><input class="form-input" name="atelier" value="<?= htmlspecialchars(getSetting('tapis_sms_atelier', '') ?: TAPIS_SMS_ATELIER) ?>"></div>
                <div class="form-group"><label class="form-label">Votre téléphone ({telephone_keepnew})</label><input class="form-input" name="tel" value="<?= htmlspecialchars(getSetting('tapis_sms_tel', '')) ?>" placeholder="0455 13 84 19"></div>
            </div>
            <div class="form-group"><label class="form-label">Lien Google Maps ({itineraire}) <small class="tp-muted">astuce : dans Google Maps, « Partager » donne un lien court maps.app.goo.gl</small></label><input class="form-input" name="maps" value="<?= htmlspecialchars(getSetting('tapis_sms_maps', '') ?: TAPIS_SMS_MAPS) ?>"></div>
            <div class="tp-actions"><button class="btn btn-primary" type="submit">Enregistrer les messages</button></div>
        </form>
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
(() => {
    const f = document.getElementById('tpSms');
    const demo = { '{prenom}': 'Marie', '{nom}': 'Marie Dupont', '{date}': 'lundi 21/12', '{creneau}': '10 h – 11 h 30', '{adresse}': 'Rue Haute 5, 4600 Visé', '{total}': '144 €', '{nb_tapis}': '1', '{series}': 'T-26-0012' };
    let last = f.querySelector('textarea');
    const prev = () => f.querySelectorAll('textarea').forEach(t => {
        let x = t.value;
        const live = { ...demo, '{atelier}': f.atelier.value, '{itineraire}': f.maps.value, '{telephone_keepnew}': f.tel.value };
        for (const [k, v] of Object.entries(live)) x = x.split(k).join(v);
        t.parentElement.querySelector('[data-preview]').textContent = 'Aperçu : ' + x + ' (' + x.length + ' car.)';
    });
    f.querySelectorAll('textarea').forEach(t => t.addEventListener('focus', () => last = t));
    f.addEventListener('input', prev); prev();
    document.querySelectorAll('[data-var]').forEach(b => b.addEventListener('click', () => {
        const p = last.selectionStart ?? last.value.length;
        last.value = last.value.slice(0, p) + b.dataset.var + last.value.slice(last.selectionEnd ?? p);
        last.focus(); last.selectionStart = last.selectionEnd = p + b.dataset.var.length; prev();
    }));
    f.querySelectorAll('[data-reset]').forEach(b => b.addEventListener('click', () => { const t = f.elements[b.dataset.reset]; t.value = t.dataset.default; prev(); }));
    f.addEventListener('submit', e => {
        e.preventDefault();
        tpRun(f.querySelector('button[type=submit]'), async () => {
            await tpPost('sms_templates', Object.fromEntries(new FormData(f)));
            tpToast('Messages enregistrés'); setTimeout(() => location.reload(), 900);
        });
    });
})();
document.getElementById('tpClear')?.addEventListener('click', e => {
    if (!confirm('Supprimer le jeton ? Les demandes n\'arriveront plus.')) return;
    tpRun(e.currentTarget, async () => { await tpPost('settings', { site_url: document.querySelector('[name=site_url]').value, clear_token: '1' }); location.reload(); });
});
</script>
