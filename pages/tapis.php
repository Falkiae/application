<?php
require_once __DIR__ . '/../lib/tapis.php';
$db = getDB();

$tabs = [
    'a_confirmer' => 'À confirmer',
    'a_collecter' => 'À collecter',
    'atelier'     => "À l'atelier",
    'nettoyage'   => 'Au nettoyage',
    'a_controler' => 'À contrôler',
    'a_livrer'    => 'À livrer',
    'termines'    => 'Terminés',
];
$counts = tapisCounts();
$tab = $_GET['tab'] ?? '';
if (!isset($tabs[$tab])) {
    $tab = 'a_confirmer';
    foreach (['a_confirmer', 'a_controler', 'a_livrer', 'a_collecter', 'atelier', 'nettoyage'] as $k) { if (!empty($counts[$k])) { $tab = $k; break; } }
}
$q = trim($_GET['q'] ?? '');

// Vue « demandes » (confirmation, collecte, livraison, terminés) ou vue « tapis » (atelier, nettoyage, contrôle)
$demandeTabs = ['a_confirmer', 'a_collecter', 'a_livrer', 'termines'];
$rows = [];
$params = [];
$search = '';
if ($q !== '') {
    $search = " AND (d.nom LIKE :q OR d.adresse LIKE :q OR d.telephone LIKE :q OR EXISTS (SELECT 1 FROM tapis s WHERE s.demande_id = d.id AND s.numero_serie LIKE :q))";
    $params[':q'] = '%' . $q . '%';
}
if (in_array($tab, $demandeTabs, true)) {
    $where = [
        'a_confirmer' => "d.statut = 'nouvelle'",
        'a_collecter' => "d.statut IN ('confirmee','en_cours') AND EXISTS (SELECT 1 FROM tapis x WHERE x.demande_id = d.id AND x.statut = 'attendu')",
        'a_livrer'    => "d.statut IN ('confirmee','en_cours') AND EXISTS (SELECT 1 FROM tapis x WHERE x.demande_id = d.id AND x.statut IN ('controle','anomalie'))",
        'termines'    => "d.statut IN ('terminee','annulee')",
    ][$tab];
    $order = $tab === 'termines' ? 'd.updated_at DESC' : ($tab === 'a_collecter' ? "COALESCE(d.date_collecte,'9999'), d.id" : 'd.id');
    $st = $db->prepare("SELECT d.*,
            (SELECT COUNT(*) FROM tapis x WHERE x.demande_id = d.id AND x.statut <> 'annule') AS nb,
            (SELECT COUNT(*) FROM tapis x WHERE x.demande_id = d.id AND x.statut = 'anomalie') AS nb_anomalie,
            (SELECT COUNT(*) FROM tapis x WHERE x.demande_id = d.id AND x.statut NOT IN ('controle','livre','annule')) AS nb_pas_prets
        FROM tapis_demandes d WHERE $where $search ORDER BY $order LIMIT 200");
    $st->execute($params);
    $rows = $st->fetchAll();
} else {
    $statut = ['atelier' => 'collecte', 'nettoyage' => 'nettoyage', 'a_controler' => 'revenu'][$tab];
    $st = $db->prepare("SELECT t.*, d.nom, d.adresse, d.mode, l.date_depart, l.date_retour_prevue,
            (SELECT path FROM tapis_photos p WHERE p.tapis_id = t.id AND p.etape = 'collecte' ORDER BY p.id LIMIT 1) AS photo
        FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id LEFT JOIN tapis_lots l ON l.id = t.lot_id
        WHERE t.statut = '$statut' $search ORDER BY t.numero_serie LIMIT 300");
    $st->execute($params);
    $rows = $st->fetchAll();
}
$configured = getSetting('tapis_site_url', '') !== '' && getSetting('tapis_site_token', '') !== '';
$lastSync = getSetting('tapis_last_sync', '');
$syncErr = getSetting('tapis_sync_error', '');
$fmtDate = fn($d) => $d ? date('d/m', strtotime($d)) : '';
$jours = ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'];
$fmtJour = fn($d) => $d ? $jours[(int) date('w', strtotime($d))] . ' ' . date('d/m', strtotime($d)) : '';
?>
<div class="tp-page">
    <div class="tp-toolbar">
        <form class="tp-search" method="get">
            <input type="hidden" name="page" value="tapis">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
            <input class="form-input" type="search" name="q" value="<?= htmlspecialchars($q) ?>" placeholder="Nom, commune, n° T-26-…">
        </form>
        <div class="tp-toolbar-actions">
            <a class="btn btn-outline btn-sm" href="index.php?page=tapis_lundi">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="7" width="15" height="10" rx="1"/><path d="M16 10h4l3 3v4h-7"/><circle cx="6" cy="18" r="2"/><circle cx="19" cy="18" r="2"/></svg>
                Départs &amp; retours
            </a>
            <?php if ($configured): ?>
            <button class="btn btn-primary btn-sm" id="tpSyncBtn" type="button">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.5 9a9 9 0 0 1 14.9-3.4L23 10M1 14l4.6 4.4A9 9 0 0 0 20.5 15"/></svg>
                Synchroniser
            </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$configured): ?>
    <div class="alert alert-error">La liaison avec le site n'est pas configurée : les demandes n'arrivent pas encore. <?php if (isAdmin()): ?><a href="index.php?page=admin/tapis">Configurer</a><?php else: ?>Prévenez l'administrateur.<?php endif; ?></div>
    <?php elseif ($syncErr): ?>
    <div class="alert alert-error">Dernière synchronisation en échec : <?= htmlspecialchars($syncErr) ?></div>
    <?php endif; ?>

    <nav class="tp-tabs" aria-label="Étapes">
        <?php foreach ($tabs as $k => $label): $n = $counts[$k] ?? 0; ?>
        <a href="index.php?page=tapis&tab=<?= $k ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="tp-tab <?= $k === $tab ? 'active' : '' ?>">
            <?= htmlspecialchars($label) ?><?php if ($n): ?> <span class="tp-tab-n<?= in_array($k, ['a_confirmer', 'a_controler'], true) ? ' hot' : '' ?>"><?= $n ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php if (!$rows): ?>
    <div class="empty-state">
        <div class="empty-state-icon">🧺</div>
        <h3><?= $q !== '' ? 'Aucun résultat' : 'Rien ici pour le moment' ?></h3>
        <p><?= [
            'a_confirmer' => 'Les nouvelles demandes du site arrivent ici automatiquement.',
            'a_collecter' => 'Les demandes confirmées dont les tapis sont à aller chercher.',
            'atelier'     => 'Tapis collectés, en attente du départ au nettoyage.',
            'nettoyage'   => 'Tapis partis chez le prestataire.',
            'a_controler' => 'Tapis revenus du nettoyage, à comparer avec leur fiche.',
            'a_livrer'    => 'Demandes dont les tapis sont contrôlés et prêts.',
            'termines'    => 'Demandes livrées ou annulées.',
        ][$tab] ?></p>
    </div>
    <?php elseif (in_array($tab, $demandeTabs, true)): ?>
    <div class="tp-list">
        <?php foreach ($rows as $d): $commune = tapisCommune($d['adresse']); ?>
        <a class="tp-card" href="index.php?page=tapis_demande&id=<?= (int) $d['id'] ?>">
            <div class="tp-card-main">
                <div class="tp-card-title">
                    <strong><?= htmlspecialchars($d['nom']) ?></strong>
                    <?= tapisBadge($d['statut'], true) ?>
                    <?php if ($d['mode'] === 'atelier'): ?><span class="tp-badge tp-badge-rose">Dépôt atelier</span><?php endif; ?>
                    <?php if ($d['nb_anomalie']): ?><span class="tp-badge tp-badge-red">⚠ Anomalie</span><?php endif; ?>
                    <?php if ($d['statut'] === 'confirmee' && $d['date_collecte'] === date('Y-m-d', strtotime('+1 day')) && !isset(tapisSmsSent((int) $d['id'])['rappel'])): ?><span class="tp-badge tp-badge-blue">💬 Rappel à envoyer</span><?php endif; ?>
                </div>
                <div class="tp-card-meta">
                    <span><?= (int) $d['nb'] ?> tapis</span>
                    <?php if ($commune): ?><span><?= htmlspecialchars($commune) ?></span><?php endif; ?>
                    <?php if ($d['date_collecte']): ?><span><?= $d['mode'] === 'atelier' ? 'Dépôt' : 'Collecte' ?> <?= htmlspecialchars($fmtJour($d['date_collecte'])) ?><?= $d['creneau'] ? ' · ' . htmlspecialchars($d['creneau']) : '' ?></span><?php endif; ?>
                    <?php if ($tab === 'a_livrer' && $d['nb_pas_prets']): ?><span class="tp-warn"><?= (int) $d['nb_pas_prets'] ?> pas encore prêt<?= $d['nb_pas_prets'] > 1 ? 's' : '' ?></span><?php endif; ?>
                    <?php if ($tab === 'a_confirmer'): ?><span>Reçue le <?= htmlspecialchars(date('d/m à H:i', strtotime($d['created_at']))) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="tp-card-side"><?= tapisMoney($d['total']) ?></div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="tp-list">
        <?php foreach ($rows as $t): ?>
        <a class="tp-card" href="index.php?page=tapis_fiche&id=<?= (int) $t['id'] ?>">
            <?php if ($t['photo']): ?><img class="tp-card-photo" src="uploads/<?= htmlspecialchars($t['photo']) ?>" alt="" loading="lazy"><?php endif; ?>
            <div class="tp-card-main">
                <div class="tp-card-title"><span class="tp-serial"><?= htmlspecialchars($t['numero_serie']) ?></span> <strong><?= htmlspecialchars($t['nom']) ?></strong></div>
                <div class="tp-card-meta">
                    <span><?= tapisDims($t) ?></span>
                    <?php if ($c = tapisCommune($t['adresse'])): ?><span><?= htmlspecialchars($c) ?></span><?php endif; ?>
                    <?php if ($tab === 'atelier'): ?><span>Collecté le <?= $fmtDate($t['collecte_at']) ?></span><?php endif; ?>
                    <?php if ($tab === 'nettoyage'): ?><span>Parti le <?= $fmtDate($t['date_depart']) ?><?= $t['date_retour_prevue'] ? ' · retour prévu ' . $fmtJour($t['date_retour_prevue']) : '' ?></span><?php endif; ?>
                    <?php if ($tab === 'a_controler'): ?><span>Revenu le <?= $fmtDate($t['retour_at']) ?></span><?php endif; ?>
                    <?php if ($t['defauts']): ?><span class="tp-warn">Défauts notés</span><?php endif; ?>
                </div>
            </div>
            <div class="tp-card-side"><?= $tab === 'a_controler' ? '<span class="btn btn-primary btn-sm">Contrôler</span>' : '' ?></div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <p class="tp-foot"><?= $lastSync ? 'Dernière synchronisation avec le site : ' . htmlspecialchars(date('d/m/Y à H:i', strtotime($lastSync))) : ($configured ? 'Pas encore synchronisé.' : '') ?></p>
</div>
<script src="assets/js/tapis.js?v=<?= filemtime(__DIR__ . '/../assets/js/tapis.js') ?>"></script>
<script>
document.getElementById('tpSyncBtn')?.addEventListener('click', e => tpRun(e.currentTarget, async () => {
    const r = await tpPost('sync');
    if (!r.ok) throw new Error(r.error === 'not_configured' ? 'Liaison non configurée' : r.error);
    tpToast(r.skipped ? 'Synchronisation déjà en cours, réessayez dans quelques secondes' : (r.imported ? r.imported + ' nouvelle(s) demande(s) importée(s)' : 'Aucune nouvelle demande'));
    setTimeout(() => location.reload(), 900);
}));
</script>
