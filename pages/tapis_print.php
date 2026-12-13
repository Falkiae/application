<?php
/** Impression papier simple : étiquettes (2 par A4) et bon de remise d'un lot. Page autonome. */
require_once __DIR__ . '/../lib/tapis.php';
$db = getDB();
$ids = [];
$lot = null;
if (!empty($_GET['lot'])) {
    $st = $db->prepare("SELECT * FROM tapis_lots WHERE id = ?");
    $st->execute([(int) $_GET['lot']]);
    $lot = $st->fetch() ?: null;
    if ($lot) { $s = $db->prepare("SELECT id FROM tapis WHERE lot_id = ? ORDER BY numero_serie"); $s->execute([$lot['id']]); $ids = $s->fetchAll(PDO::FETCH_COLUMN); }
} elseif (!empty($_GET['demande'])) {
    $s = $db->prepare("SELECT id FROM tapis WHERE demande_id = ? AND numero_serie IS NOT NULL AND statut <> 'annule' ORDER BY numero_serie");
    $s->execute([(int) $_GET['demande']]);
    $ids = $s->fetchAll(PDO::FETCH_COLUMN);
} elseif (!empty($_GET['tapis'])) {
    $ids = [(int) $_GET['tapis']];
} elseif (!empty($_GET['ids'])) {
    $ids = array_slice(array_filter(array_map('intval', explode(',', $_GET['ids']))), 0, 200);
}
$rows = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $s = $db->prepare("SELECT t.*, d.nom, d.adresse, d.telephone, d.mode FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id WHERE t.id IN ($in) AND t.numero_serie IS NOT NULL ORDER BY t.numero_serie");
    $s->execute($ids);
    $rows = $s->fetchAll();
}
$bon = $lot && !empty($_GET['bon']);
// Page d'origine pour le bouton « Retour » (l'impression s'ouvre dans un nouvel onglet : pas d'historique)
if (!empty($_GET['demande'])) $backUrl = 'index.php?page=tapis_demande&id=' . (int) $_GET['demande'];
elseif (!empty($_GET['tapis'])) $backUrl = 'index.php?page=tapis_fiche&id=' . (int) $_GET['tapis'];
else $backUrl = 'index.php?page=tapis_lundi';
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$base = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'app.keepnew.be') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/') . '/index.php?page=tapis_fiche&serie=';
$fd = fn($x) => $x ? date('d/m/Y', strtotime($x)) : '';
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="robots" content="noindex, nofollow">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $bon ? 'Bon de remise lot #' . (int) $lot['id'] : 'Étiquettes tapis' ?> — Keepnew</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700;800&display=swap" rel="stylesheet">
<style>
@page { size: A4 portrait; margin: 0; }
* { box-sizing: border-box; }
body { margin: 0; font-family: Poppins, Arial, sans-serif; color: #13162f; background: #e9e8e3; }
.bar { position: sticky; top: 0; display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 12px 20px; background: #13162f; color: #fff; z-index: 2; }
.bar button { font: inherit; font-weight: 600; background: #596FF3; color: #fff; border: 0; border-radius: 8px; padding: 10px 18px; cursor: pointer; }
.bar a { color: #cfd3ff; font-size: 14px; }
.sheet { width: 210mm; height: 297mm; margin: 16px auto; background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.12); display: flex; flex-direction: column; page-break-after: always; break-after: page; overflow: hidden; }
.label { height: 148.5mm; padding: 12mm 14mm; display: flex; flex-direction: column; position: relative; }
.label + .label { border-top: 1px dashed #9aa0b5; }
.label + .label::before { content: '✂'; position: absolute; top: -9px; left: 6mm; font-size: 14px; color: #9aa0b5; background: #fff; padding: 0 4px; }
.l-top { display: flex; justify-content: space-between; align-items: flex-start; font-size: 11pt; letter-spacing: .12em; font-weight: 700; }
.l-top span:last-child { letter-spacing: 0; font-weight: 400; color: #555; font-size: 10pt; }
.l-main { flex: 1; display: flex; align-items: center; gap: 10mm; }
.l-serial { font-size: 54pt; font-weight: 800; letter-spacing: .02em; line-height: 1; white-space: nowrap; }
.l-info { margin-top: 6mm; font-size: 14pt; line-height: 1.45; }
.l-info strong { font-size: 18pt; }
.l-qr { width: 42mm; height: 42mm; flex: none; margin-left: auto; }
.l-qr svg, .l-qr img { width: 100%; height: 100%; }
.l-foot { display: flex; justify-content: space-between; font-size: 10pt; color: #444; border-top: 2px solid #13162f; padding-top: 3mm; }
.l-def { font-size: 10pt; color: #444; margin-top: 3mm; max-height: 18mm; overflow: hidden; }
.bon { padding: 16mm 15mm; font-size: 10.5pt; }
.bon h1 { font-size: 20pt; margin: 0 0 2mm; }
.bon .sub { color: #555; margin-bottom: 8mm; }
.bon table { width: 100%; border-collapse: collapse; }
.bon th, .bon td { border: 1px solid #bbb; padding: 2.2mm 2.5mm; text-align: left; vertical-align: top; }
.bon th { background: #f4f3ee; font-size: 9pt; text-transform: uppercase; letter-spacing: .05em; }
.bon td.s { font-weight: 700; white-space: nowrap; font-size: 12pt; }
.bon td.ok { width: 14mm; }
.bon .sign { display: grid; grid-template-columns: 1fr 1fr; gap: 10mm; margin-top: 12mm; }
.bon .sign div { border: 1px solid #bbb; height: 34mm; padding: 3mm; font-size: 9pt; color: #555; }
.empty { max-width: 520px; margin: 60px auto; text-align: center; background: #fff; padding: 30px; border-radius: 12px; }
@media print { body { background: #fff; } .bar { display: none; } .sheet { margin: 0; box-shadow: none; } }
@media screen and (max-width: 840px) { .sheet { transform-origin: top left; } }
</style>
</head>
<body>
<div class="bar">
    <a href="<?= htmlspecialchars($backUrl) ?>" id="tpBack">← Retour</a>
    <span><?= count($rows) ?> tapis<?= $lot ? ' · lot #' . (int) $lot['id'] : '' ?></span>
    <button onclick="window.print()">Imprimer</button>
</div>
<script>
// Ouvert dans un nouvel onglet depuis l'application : on ferme l'onglet pour revenir à la page d'origine.
document.getElementById('tpBack').addEventListener('click', function (e) {
    if (window.opener && !window.opener.closed) { e.preventDefault(); try { window.opener.focus(); } catch (x) {} window.close(); }
});
</script>
<?php if (!$rows): ?>
<div class="empty">Aucun tapis collecté à imprimer.</div>
<?php elseif ($bon): ?>
<div class="sheet bon">
    <h1>Bon de remise · lot #<?= (int) $lot['id'] ?></h1>
    <div class="sub">Keepnew · départ le <?= $fd($lot['date_depart']) ?><?= $lot['date_retour_prevue'] ? ' · retour prévu le ' . $fd($lot['date_retour_prevue']) : '' ?> · <?= count($rows) ?> tapis</div>
    <table>
        <thead><tr><th>N° de série</th><th>Dimensions</th><th>Client · commune</th><th>Défauts notés à la collecte</th><th>Reçu</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $t): ?>
            <tr><td class="s"><?= htmlspecialchars($t['numero_serie']) ?></td><td><?= tapisDims($t) ?></td><td><?= htmlspecialchars($t['nom']) ?><?= ($c = tapisCommune($t['adresse'])) ? '<br><small>' . htmlspecialchars($c) . '</small>' : '' ?></td><td><?= nl2br(htmlspecialchars($t['defauts'] ?? '')) ?: '—' ?></td><td class="ok"></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p>Le prestataire travaille avec ces numéros de série : chaque tapis porte son étiquette, qui doit rester fixée jusqu'au retour. Les tapis sont remis dans l'état décrit ci-dessus (photos disponibles sur demande).</p>
    <div class="sign"><div>Remis par Keepnew (nom, date, signature)</div><div>Reçu par le prestataire (nom, date, signature)</div></div>
</div>
<?php else: foreach (array_chunk($rows, 2) as $pair): ?>
<div class="sheet">
    <?php foreach ($pair as $t): ?>
    <div class="label">
        <div class="l-top"><span>KEEPNEW · TAPIS</span><span>Collecté le <?= $fd($t['collecte_at']) ?></span></div>
        <div class="l-main">
            <div>
                <div class="l-serial"><?= htmlspecialchars($t['numero_serie']) ?></div>
                <div class="l-info"><strong><?= htmlspecialchars($t['nom']) ?></strong><br><?= htmlspecialchars(tapisCommune($t['adresse']) ?: ($t['mode'] === 'atelier' ? 'Dépôt atelier' : '')) ?><br><?= tapisDims($t) ?></div>
                <?php if ($t['defauts']): ?><div class="l-def">Défauts : <?= htmlspecialchars(mb_substr($t['defauts'], 0, 160)) ?></div><?php endif; ?>
            </div>
            <div class="l-qr" data-qr="<?= htmlspecialchars($base . rawurlencode($t['numero_serie'])) ?>"></div>
        </div>
        <div class="l-foot"><span>Ne pas retirer cette étiquette avant le retour</span><strong><?= htmlspecialchars($t['numero_serie']) ?></strong></div>
    </div>
    <?php endforeach; ?>
</div>
<?php endforeach; endif; ?>
<script src="assets/js/qrcode.min.js"></script>
<script>
document.querySelectorAll('[data-qr]').forEach(el => {
    try { const q = qrcode(0, 'M'); q.addData(el.dataset.qr); q.make(); el.innerHTML = q.createSvgTag({ cellSize: 4, margin: 0, scalable: true }); }
    catch (e) { el.textContent = ''; }
});
</script>
</body>
</html>
