<?php
/** Toutes les actions de la section Tapis (POST + CSRF). */
require_once __DIR__ . '/../auth.php';
require_once __DIR__ . '/../lib/tapis.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
if (!verifyCsrfToken($_POST['csrf_token'] ?? '')) jsonResponse(['error' => 'Session expirée : rechargez la page'], 403);

$db     = getDB();
$uid    = currentUserId();
$action = $_POST['action'] ?? '';
$now    = date('Y-m-d H:i:s');

function tpDemande(PDO $db, int $id): array {
    $st = $db->prepare("SELECT * FROM tapis_demandes WHERE id = ?");
    $st->execute([$id]);
    $d = $st->fetch();
    if (!$d) jsonResponse(['error' => 'Demande introuvable'], 404);
    return $d;
}
function tpTapis(PDO $db, int $id): array {
    $st = $db->prepare("SELECT t.*, d.nom FROM tapis t JOIN tapis_demandes d ON d.id = t.demande_id WHERE t.id = ?");
    $st->execute([$id]);
    $t = $st->fetch();
    if (!$t) jsonResponse(['error' => 'Tapis introuvable'], 404);
    return $t;
}
function tpPaths($v): array {
    $out = [];
    foreach ((array) $v as $p) { if (is_string($p) && ($c = tapisCleanPath($p))) $out[] = $c; }
    return array_values(array_unique($out));
}
function tpIds($v): array {
    return array_values(array_unique(array_filter(array_map('intval', (array) $v))));
}
function tpAddPhotos(PDO $db, int $tapisId, string $etape, array $paths, int $uid): void {
    $ins = $db->prepare("INSERT INTO tapis_photos (tapis_id, etape, path, created_by) VALUES (?, ?, ?, ?)");
    foreach ($paths as $p) $ins->execute([$tapisId, $etape, $p, $uid]);
}

try {
switch ($action) {

case 'sync':
    $r = tapisSyncFromSite(($_POST['auto'] ?? '') === '1');
    if (!$r['ok'] && ($_POST['auto'] ?? '') !== '1') jsonResponse(['error' => $r['error'] === 'not_configured' ? 'Liaison avec le site non configurée (Administration › Tapis)' : $r['error']]);
    jsonResponse($r + ['counts' => tapisCounts()]);

case 'confirm':
case 'cancel':
case 'reopen':
    $d = tpDemande($db, (int) $_POST['demande_id']);
    if ($action === 'confirm' && $d['statut'] !== 'nouvelle') jsonResponse(['error' => 'Demande déjà confirmée']);
    if ($action === 'cancel') {
        $busy = $db->prepare("SELECT COUNT(*) FROM tapis WHERE demande_id = ? AND statut NOT IN ('attendu','annule')");
        $busy->execute([$d['id']]);
        if ($busy->fetchColumn() > 0) jsonResponse(['error' => 'Des tapis ont déjà été collectés : annulez-les un par un ou terminez la demande.']);
        $db->prepare("UPDATE tapis SET statut = 'annule' WHERE demande_id = ? AND statut = 'attendu'")->execute([$d['id']]);
    }
    if ($action === 'reopen' && !isAdmin()) jsonResponse(['error' => 'Réservé à l\'administrateur'], 403);
    $new = ['confirm' => 'confirmee', 'cancel' => 'annulee', 'reopen' => 'confirmee'][$action];
    if ($action === 'reopen') $db->prepare("UPDATE tapis SET statut = 'attendu' WHERE demande_id = ? AND statut = 'annule' AND numero_serie IS NULL")->execute([$d['id']]);
    $db->prepare("UPDATE tapis_demandes SET statut = ?, updated_at = ? WHERE id = ?")->execute([$new, $now, $d['id']]);
    tapisLog(null, (int) $d['id'], $action, ['confirm' => 'Demande confirmée', 'cancel' => 'Demande annulée', 'reopen' => 'Demande rouverte'][$action]);
    jsonResponse(['ok' => true]);

case 'update_demande':
    $d = tpDemande($db, (int) $_POST['demande_id']);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date_collecte'] ?? '') ? $_POST['date_collecte'] : null;
    $db->prepare("UPDATE tapis_demandes SET date_collecte = ?, creneau = ?, telephone = ?, adresse = ?, notes_internes = ?, updated_at = ? WHERE id = ?")
       ->execute([$date, mb_substr(trim($_POST['creneau'] ?? ''), 0, 60) ?: null, mb_substr(trim($_POST['telephone'] ?? ''), 0, 40),
                  mb_substr(trim($_POST['adresse'] ?? ''), 0, 250), mb_substr(trim($_POST['notes_internes'] ?? ''), 0, 2000) ?: null, $now, $d['id']]);
    tapisLog(null, (int) $d['id'], 'update', 'Infos de la demande modifiées');
    jsonResponse(['ok' => true]);

case 'add_tapis':
    $d = tpDemande($db, (int) $_POST['demande_id']);
    if (in_array($d['statut'], ['annulee', 'terminee'], true)) jsonResponse(['error' => 'Demande clôturée']);
    $db->prepare("INSERT INTO tapis (demande_id, prix) VALUES (?, 0)")->execute([$d['id']]);
    $tid = (int) $db->lastInsertId();
    tapisLog($tid, (int) $d['id'], 'add', 'Tapis non prévu ajouté');
    jsonResponse(['ok' => true, 'id' => $tid]);

case 'cancel_tapis':
    $t = tpTapis($db, (int) $_POST['tapis_id']);
    if ($t['statut'] !== 'attendu') jsonResponse(['error' => 'Seul un tapis pas encore collecté peut être retiré']);
    $db->prepare("UPDATE tapis SET statut = 'annule' WHERE id = ?")->execute([$t['id']]);
    tapisLog((int) $t['id'], (int) $t['demande_id'], 'cancel', 'Tapis retiré de la demande');
    tapisRefreshDemande((int) $t['demande_id']);
    jsonResponse(['ok' => true]);

case 'collect':
    $t = tpTapis($db, (int) $_POST['tapis_id']);
    $d = tpDemande($db, (int) $t['demande_id']);
    if ($d['statut'] === 'nouvelle') jsonResponse(['error' => 'Confirmez d\'abord la demande']);
    if ($d['statut'] === 'annulee') jsonResponse(['error' => 'Demande annulée']);
    if ($t['statut'] !== 'attendu') jsonResponse(['error' => 'Ce tapis a déjà été collecté (' . $t['numero_serie'] . ')']);
    $photos = tpPaths($_POST['photos'] ?? []);
    if (!$photos) jsonResponse(['error' => 'Ajoutez au moins une photo du tapis']);
    $L = max(0, min(2000, (int) ($_POST['longueur'] ?? 0)));
    $l = max(0, min(2000, (int) ($_POST['largeur'] ?? 0)));
    if (!$L || !$l) jsonResponse(['error' => 'Indiquez les dimensions du tapis']);
    $prix = isset($_POST['prix']) && $_POST['prix'] !== '' ? round(max(0, (float) str_replace(',', '.', $_POST['prix'])), 2) : (float) $t['prix'];
    $defauts = mb_substr(trim($_POST['defauts'] ?? ''), 0, 2000);
    $db->beginTransaction();
    $serial = tapisNextSerial($db);
    $db->prepare("UPDATE tapis SET numero_serie = ?, longueur = ?, largeur = ?, prix = ?, defauts = ?, statut = 'collecte', collecte_at = ?, collecte_by = ? WHERE id = ? AND statut = 'attendu'")
       ->execute([$serial, $L, $l, $prix, $defauts ?: null, $now, $uid, $t['id']]);
    tpAddPhotos($db, (int) $t['id'], 'collecte', $photos, $uid);
    $chg = [];
    if ((int) $t['longueur'] !== $L || (int) $t['largeur'] !== $l) $chg[] = 'dimensions ' . ((int) $t['largeur']) . '×' . ((int) $t['longueur']) . ' → ' . $l . '×' . $L;
    if ((float) $t['prix'] !== $prix) $chg[] = 'prix ' . tapisMoney($t['prix']) . ' → ' . tapisMoney($prix);
    tapisLog((int) $t['id'], (int) $d['id'], 'collect', 'Collecté, n° ' . $serial . ' (' . count($photos) . ' photo' . (count($photos) > 1 ? 's' : '') . ')' . ($chg ? ' · ' . implode(', ', $chg) : '') . ($defauts ? ' · défauts notés' : ''));
    $db->commit();
    tapisRefreshDemande((int) $d['id']);
    jsonResponse(['ok' => true, 'serial' => $serial]);

case 'lot_create':
    $ids = tpIds($_POST['tapis_ids'] ?? []);
    if (!$ids) jsonResponse(['error' => 'Cochez au moins un tapis']);
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date_depart'] ?? '') ? $_POST['date_depart'] : date('Y-m-d');
    $retour = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date_retour_prevue'] ?? '') ? $_POST['date_retour_prevue'] : null;
    $db->beginTransaction();
    $db->prepare("INSERT INTO tapis_lots (date_depart, date_retour_prevue, notes, created_by) VALUES (?, ?, ?, ?)")
       ->execute([$date, $retour, mb_substr(trim($_POST['notes'] ?? ''), 0, 1000) ?: null, $uid]);
    $lot = (int) $db->lastInsertId();
    $up = $db->prepare("UPDATE tapis SET statut = 'nettoyage', lot_id = ?, depart_at = ? WHERE id = ? AND statut = 'collecte'");
    $n = 0;
    foreach ($ids as $id) {
        $up->execute([$lot, $now, $id]);
        if ($up->rowCount()) { $n++; $t = tpTapis($db, $id); tapisLog($id, (int) $t['demande_id'], 'depart', 'Parti au nettoyage (lot #' . $lot . ')'); }
    }
    if (!$n) { $db->rollBack(); jsonResponse(['error' => 'Aucun de ces tapis n\'est à l\'atelier']); }
    $db->commit();
    jsonResponse(['ok' => true, 'lot_id' => $lot, 'count' => $n]);

case 'lot_return':
    $lotId = (int) $_POST['lot_id'];
    $ids = tpIds($_POST['tapis_ids'] ?? []);
    if (!$ids) jsonResponse(['error' => 'Cochez les tapis revenus']);
    $rapport = tpPaths($_POST['rapport'] ?? []);
    $db->beginTransaction();
    $up = $db->prepare("UPDATE tapis SET statut = 'revenu', retour_at = ? WHERE id = ? AND lot_id = ? AND statut = 'nettoyage'");
    $n = 0;
    foreach ($ids as $id) {
        $up->execute([$now, $id, $lotId]);
        if ($up->rowCount()) { $n++; $t = tpTapis($db, $id); tapisLog($id, (int) $t['demande_id'], 'retour', 'Revenu du nettoyage, à contrôler'); }
    }
    $st = $db->prepare("SELECT rapport_paths FROM tapis_lots WHERE id = ?");
    $st->execute([$lotId]);
    $old = json_decode((string) $st->fetchColumn(), true) ?: [];
    $left = $db->prepare("SELECT COUNT(*) FROM tapis WHERE lot_id = ? AND statut = 'nettoyage'");
    $left->execute([$lotId]);
    $done = (int) $left->fetchColumn() === 0;
    $db->prepare("UPDATE tapis_lots SET rapport_paths = ?, statut = ?, date_retour = COALESCE(date_retour, ?) WHERE id = ?")
       ->execute([json_encode(array_values(array_unique(array_merge($old, $rapport)))), $done ? 'revenu' : 'parti', $done ? date('Y-m-d') : null, $lotId]);
    $db->commit();
    jsonResponse(['ok' => true, 'count' => $n]);

case 'control':
    $t = tpTapis($db, (int) $_POST['tapis_id']);
    if (!in_array($t['statut'], ['revenu', 'anomalie', 'controle'], true)) jsonResponse(['error' => 'Ce tapis n\'est pas revenu du nettoyage']);
    $res = ($_POST['resultat'] ?? '') === 'anomalie' ? 'anomalie' : 'controle';
    $note = mb_substr(trim($_POST['notes_controle'] ?? ''), 0, 2000);
    if ($res === 'anomalie' && $note === '') jsonResponse(['error' => 'Décrivez l\'anomalie']);
    if ($t['statut'] === 'anomalie' && $res === 'controle' && !isAdmin()) jsonResponse(['error' => 'Seul l\'administrateur peut lever une anomalie'], 403);
    $photos = tpPaths($_POST['photos'] ?? []);
    $db->beginTransaction();
    $db->prepare("UPDATE tapis SET statut = ?, notes_controle = ?, controle_at = ?, controle_by = ? WHERE id = ?")
       ->execute([$res, $note ?: null, $now, $uid, $t['id']]);
    tpAddPhotos($db, (int) $t['id'], 'retour', $photos, $uid);
    tapisLog((int) $t['id'], (int) $t['demande_id'], $res === 'anomalie' ? 'anomalie' : 'controle',
        ($res === 'anomalie' ? 'Anomalie : ' . $note : ($t['statut'] === 'anomalie' ? 'Anomalie levée' : 'Contrôle conforme')) . ($photos ? ' (' . count($photos) . ' photo' . (count($photos) > 1 ? 's' : '') . ')' : ''));
    $db->commit();
    if ($res === 'anomalie') addNotification($uid, 'update', null, '⚠ Anomalie sur le tapis ' . $t['numero_serie'] . ' (' . $t['nom'] . ') : ' . mb_substr($note, 0, 120));
    jsonResponse(['ok' => true]);

case 'deliver':
    $d = tpDemande($db, (int) $_POST['demande_id']);
    $paiement = $_POST['paiement'] ?? '';
    if (!in_array($paiement, ['virement', 'cash', 'qrcode', 'facture'], true)) jsonResponse(['error' => 'Choisissez le mode de paiement']);
    $st = $db->prepare("SELECT * FROM tapis WHERE demande_id = ? AND statut NOT IN ('annule','livre') ORDER BY id");
    $st->execute([$d['id']]);
    $todo = $st->fetchAll();
    if (!$todo) jsonResponse(['error' => 'Aucun tapis à livrer']);
    foreach ($todo as $t) {
        if ($t['statut'] === 'anomalie') jsonResponse(['error' => 'Le tapis ' . $t['numero_serie'] . ' a une anomalie : levez-la avant de livrer']);
        if ($t['statut'] !== 'controle') jsonResponse(['error' => 'Tous les tapis doivent être contrôlés avant la livraison (' . ($t['numero_serie'] ?: 'tapis non collecté') . ')']);
    }
    $montant = round(max(0, (float) str_replace(',', '.', $_POST['montant'] ?? '0')), 2);
    $photos = tpPaths($_POST['photos'] ?? []);
    $serials = array_column($todo, 'numero_serie');
    $db->beginTransaction();
    $typeId = tapisCleaningTypeId($db);
    $ph = $db->prepare("SELECT path FROM tapis_photos WHERE tapis_id = ? AND etape = ? ORDER BY id LIMIT 1");
    $ph->execute([$todo[0]['id'], 'collecte']); $avant = $ph->fetchColumn() ?: null;
    $ph->execute([$todo[0]['id'], 'retour']);   $apres = $ph->fetchColumn() ?: ($photos[0] ?? null);
    $lieu = $d['mode'] === 'atelier' ? 'atelier' : 'domicile';
    $notes = 'Tapis ' . $d['nom'] . ' : ' . implode(', ', $serials) . ($d['site_id'] ? ' · demande site #' . $d['site_id'] : '');
    $db->prepare("INSERT INTO services (technician_id, date, type_nettoyage_id, lieu, ticket_tva, paiement, facture_a_faire, montant, photo_avant, photo_apres, notes)
                  VALUES (?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?)")
       ->execute([$uid, date('Y-m-d'), $typeId, $lieu, $paiement, $paiement === 'facture' ? 1 : 0, $montant, $avant, $apres, $notes]);
    $sid = (int) $db->lastInsertId();
    $up = $db->prepare("UPDATE tapis SET statut = 'livre', livre_at = ?, livre_by = ?, service_id = ? WHERE id = ?");
    foreach ($todo as $t) {
        $up->execute([$now, $uid, $sid, $t['id']]);
        tpAddPhotos($db, (int) $t['id'], 'livraison', $photos, $uid);
        tapisLog((int) $t['id'], (int) $d['id'], 'livre', 'Livré · prestation #' . $sid);
    }
    $db->commit();
    tapisRefreshDemande((int) $d['id']);
    addServiceHistory($sid, $uid, 'create', null, ['date' => date('Y-m-d'), 'type_nettoyage_id' => $typeId, 'lieu' => $lieu, 'paiement' => $paiement, 'montant' => $montant, 'notes' => $notes]);
    addNotification($uid, 'create', $sid, currentUserName() . ' a livré ' . count($todo) . ' tapis (' . $d['nom'] . ', ' . tapisMoney($montant) . ')');
    jsonResponse(['ok' => true, 'service_id' => $sid]);

case 'sms_log':
    $d = tpDemande($db, (int) $_POST['demande_id']);
    $m = (string) ($_POST['moment'] ?? '');
    if (!isset(TAPIS_SMS[$m])) jsonResponse(['error' => 'Message inconnu']);
    tapisLog(null, (int) $d['id'], 'sms', 'SMS ' . mb_strtolower(TAPIS_SMS[$m]['label']) . ' envoyé');
    jsonResponse(['ok' => true, 'at' => date('d/m')]);

case 'sms_templates':
    if (!isAdmin()) jsonResponse(['error' => 'Réservé à l\'administrateur'], 403);
    foreach (TAPIS_SMS as $k => $m) foreach (['home', 'atelier'] as $v) {
        $t = trim(str_replace("\r", '', (string) ($_POST[$k . '_' . $v] ?? '')));
        setSetting('tapis_sms_' . $k . '_' . $v, ($t === '' || $t === $m[$v]) ? '' : mb_substr($t, 0, 1000));
    }
    $maps = trim((string) ($_POST['maps'] ?? ''));
    if ($maps !== '' && !preg_match('#^https://\S+$#', $maps)) jsonResponse(['error' => 'Le lien Google Maps doit commencer par https://']);
    setSetting('tapis_sms_maps', $maps === TAPIS_SMS_MAPS ? '' : $maps);
    $at = trim((string) ($_POST['atelier'] ?? ''));
    setSetting('tapis_sms_atelier', $at === TAPIS_SMS_ATELIER ? '' : mb_substr($at, 0, 200));
    setSetting('tapis_sms_tel', mb_substr(trim((string) ($_POST['tel'] ?? '')), 0, 40));
    jsonResponse(['ok' => true]);

case 'settings':
    if (!isAdmin()) jsonResponse(['error' => 'Réservé à l\'administrateur'], 403);
    $url = trim($_POST['site_url'] ?? '');
    if ($url !== '' && !preg_match('#^https?://[^\s]+$#i', $url)) jsonResponse(['error' => 'Adresse invalide']);
    setSetting('tapis_site_url', $url);
    $tok = preg_replace('/[\s"\'`«»]+/u', '', (string) ($_POST['site_token'] ?? ''));
    if ($tok !== '') setSetting('tapis_site_token', $tok);
    if (($_POST['clear_token'] ?? '') === '1') setSetting('tapis_site_token', '');
    setSetting('tapis_sync_attempt_at', '0');
    setSetting('tapis_sync_pause_until', '0');
    $test = ($url !== '' && getSetting('tapis_site_token', '') !== '') ? tapisSyncFromSite(false) : null;
    jsonResponse(['ok' => true, 'test' => $test]);

default:
    jsonResponse(['error' => 'Action inconnue'], 400);
}
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('tapis_action ' . $action . ' : ' . $e->getMessage());
    jsonResponse(['error' => 'Erreur inattendue, réessayez'], 500);
}
