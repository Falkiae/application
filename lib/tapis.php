<?php
/**
 * Suivi des tapis : demandes importées du site keepnew.be, fiche par tapis,
 * numéro de série, départs au nettoyage (lots), contrôle au retour et livraison.
 *
 * Cycle d'un tapis : attendu → collecte → nettoyage → revenu → controle → livre
 *                    (anomalie : bloque la livraison tant que l'admin ne l'a pas levée)
 * Cycle d'une demande : nouvelle → confirmee → en_cours → terminee | annulee
 */

function tapisInitSchema(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tapis_demandes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            site_id INTEGER UNIQUE,
            client_id INTEGER,
            nom TEXT NOT NULL,
            telephone TEXT,
            email TEXT,
            adresse TEXT,
            mode TEXT NOT NULL DEFAULT 'domicile' CHECK(mode IN ('domicile','atelier')),
            date_collecte TEXT,
            creneau TEXT,
            sous_total REAL DEFAULT 0,
            remise REAL DEFAULT 0,
            total REAL DEFAULT 0,
            remarques TEXT,
            notes_internes TEXT,
            payload_json TEXT,
            statut TEXT NOT NULL DEFAULT 'nouvelle' CHECK(statut IN ('nouvelle','confirmee','en_cours','terminee','annulee')),
            created_at TEXT DEFAULT (datetime('now','localtime')),
            updated_at TEXT DEFAULT (datetime('now','localtime'))
        );
        CREATE TABLE IF NOT EXISTS tapis_lots (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            date_depart TEXT NOT NULL,
            date_retour_prevue TEXT,
            date_retour TEXT,
            rapport_paths TEXT DEFAULT '[]',
            notes TEXT,
            statut TEXT NOT NULL DEFAULT 'parti' CHECK(statut IN ('parti','revenu')),
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        );
        CREATE TABLE IF NOT EXISTS tapis (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            demande_id INTEGER NOT NULL,
            numero_serie TEXT UNIQUE,
            longueur INTEGER,
            largeur INTEGER,
            prix REAL DEFAULT 0,
            defauts TEXT,
            notes_controle TEXT,
            statut TEXT NOT NULL DEFAULT 'attendu' CHECK(statut IN ('attendu','collecte','nettoyage','revenu','controle','anomalie','livre','annule')),
            lot_id INTEGER,
            service_id INTEGER,
            collecte_at TEXT, collecte_by INTEGER,
            depart_at TEXT,
            retour_at TEXT,
            controle_at TEXT, controle_by INTEGER,
            livre_at TEXT, livre_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (demande_id) REFERENCES tapis_demandes(id),
            FOREIGN KEY (lot_id) REFERENCES tapis_lots(id)
        );
        CREATE TABLE IF NOT EXISTS tapis_photos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tapis_id INTEGER NOT NULL,
            etape TEXT NOT NULL CHECK(etape IN ('collecte','retour','livraison')),
            path TEXT NOT NULL,
            created_by INTEGER,
            created_at TEXT DEFAULT (datetime('now','localtime')),
            FOREIGN KEY (tapis_id) REFERENCES tapis(id)
        );
        CREATE TABLE IF NOT EXISTS tapis_history (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tapis_id INTEGER,
            demande_id INTEGER,
            technician_id INTEGER,
            action TEXT NOT NULL,
            details TEXT,
            created_at TEXT DEFAULT (datetime('now','localtime'))
        );
        CREATE INDEX IF NOT EXISTS idx_tapis_statut ON tapis(statut);
        CREATE INDEX IF NOT EXISTS idx_tapis_demande ON tapis(demande_id);
        CREATE INDEX IF NOT EXISTS idx_tapis_demandes_statut ON tapis_demandes(statut);
    ");
}

const TAPIS_STATUTS = [
    'attendu'   => ['À collecter', 'gray'],
    'collecte'  => ["À l'atelier", 'blue'],
    'nettoyage' => ['Au nettoyage', 'purple'],
    'revenu'    => ['À contrôler', 'orange'],
    'controle'  => ['Prêt à livrer', 'green'],
    'anomalie'  => ['Anomalie', 'red'],
    'livre'     => ['Livré', 'dark'],
    'annule'    => ['Annulé', 'gray'],
];
const TAPIS_DEMANDE_STATUTS = [
    'nouvelle'  => ['À confirmer', 'orange'],
    'confirmee' => ['Confirmée', 'blue'],
    'en_cours'  => ['En cours', 'purple'],
    'terminee'  => ['Terminée', 'green'],
    'annulee'   => ['Annulée', 'gray'],
];

function tapisBadge(string $statut, bool $demande = false): string {
    $map = $demande ? TAPIS_DEMANDE_STATUTS : TAPIS_STATUTS;
    [$label, $color] = $map[$statut] ?? [$statut, 'gray'];
    return '<span class="tp-badge tp-badge-' . $color . '">' . htmlspecialchars($label) . '</span>';
}

function tapisLog(?int $tapisId, ?int $demandeId, string $action, string $details = ''): void {
    getDB()->prepare("INSERT INTO tapis_history (tapis_id, demande_id, technician_id, action, details) VALUES (?, ?, ?, ?, ?)")
        ->execute([$tapisId, $demandeId, currentUserId() ?: null, $action, $details !== '' ? $details : null]);
}

/** Numéro de série unique : T-AA-NNNN (compteur annuel, jamais réutilisé). À appeler dans une transaction. */
function tapisNextSerial(PDO $db): string {
    $yy = date('y');
    $key = 'tapis_serial_' . $yy;
    $n = (int) getSetting($key, '0');
    do {
        $n++;
        $serial = sprintf('T-%s-%04d', $yy, $n);
        $st = $db->prepare("SELECT 1 FROM tapis WHERE numero_serie = ?");
        $st->execute([$serial]);
    } while ($st->fetchColumn());
    setSetting($key, (string) $n);
    return $serial;
}

function tapisDims(array $t): string {
    if (!$t['longueur'] || !$t['largeur']) return '—';
    return (int) $t['largeur'] . ' × ' . (int) $t['longueur'] . ' cm';
}

function tapisCommune(?string $adresse): string {
    if (!$adresse) return '';
    return preg_match('/\b\d{4}\s+(.+)$/u', trim($adresse), $m) ? trim($m[1]) : '';
}

function tapisMoney($v): string {
    return number_format((float) $v, 2, ',', '.') . ' €';
}

/** Recalcule le statut d'une demande d'après ses tapis. */
function tapisRefreshDemande(int $demandeId): void {
    $db = getDB();
    $st = $db->prepare("SELECT statut FROM tapis_demandes WHERE id = ?");
    $st->execute([$demandeId]);
    $cur = $st->fetchColumn();
    if (!$cur || $cur === 'annulee' || $cur === 'nouvelle') return;
    $rows = $db->prepare("SELECT statut, COUNT(*) n FROM tapis WHERE demande_id = ? AND statut <> 'annule' GROUP BY statut");
    $rows->execute([$demandeId]);
    $c = array_column($rows->fetchAll(), 'n', 'statut');
    $total = array_sum($c);
    if ($total > 0 && ($c['livre'] ?? 0) === $total) $new = 'terminee';
    elseif ($total > 0 && ($c['attendu'] ?? 0) < $total) $new = 'en_cours';
    else $new = 'confirmee';
    if ($new !== $cur) {
        $db->prepare("UPDATE tapis_demandes SET statut = ?, updated_at = datetime('now','localtime') WHERE id = ?")->execute([$new, $demandeId]);
    }
}

/** Compteurs par onglet (menu et page Tapis). */
function tapisCounts(): array {
    $db = getDB();
    $out = ['a_confirmer' => 0, 'a_collecter' => 0, 'atelier' => 0, 'nettoyage' => 0, 'a_controler' => 0, 'a_livrer' => 0];
    try {
        $out['a_confirmer'] = (int) $db->query("SELECT COUNT(*) FROM tapis_demandes WHERE statut = 'nouvelle'")->fetchColumn();
        $out['a_collecter'] = (int) $db->query("SELECT COUNT(DISTINCT d.id) FROM tapis_demandes d JOIN tapis t ON t.demande_id = d.id WHERE d.statut IN ('confirmee','en_cours') AND t.statut = 'attendu'")->fetchColumn();
        foreach ($db->query("SELECT statut, COUNT(*) n FROM tapis GROUP BY statut")->fetchAll() as $r) {
            if ($r['statut'] === 'collecte') $out['atelier'] = (int) $r['n'];
            if ($r['statut'] === 'nettoyage') $out['nettoyage'] = (int) $r['n'];
            if ($r['statut'] === 'revenu') $out['a_controler'] = (int) $r['n'];
            if ($r['statut'] === 'controle' || $r['statut'] === 'anomalie') $out['a_livrer'] += (int) $r['n'];
        }
    } catch (Throwable $e) {}
    return $out;
}

/** Photos d'un tapis, groupées par étape. */
function tapisPhotos(int $tapisId): array {
    $st = getDB()->prepare("SELECT etape, path FROM tapis_photos WHERE tapis_id = ? ORDER BY id");
    $st->execute([$tapisId]);
    $out = ['collecte' => [], 'retour' => [], 'livraison' => []];
    foreach ($st->fetchAll() as $p) $out[$p['etape']][] = $p['path'];
    return $out;
}

/** Chemin de photo renvoyé par api/photo_upload.php (AAAA/MM/hex.jpg). */
function tapisCleanPath(string $p): ?string {
    $p = ltrim(trim($p), '/');
    return preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}\.jpg$#', $p) ? $p : null;
}

/**
 * Récupère les nouvelles demandes sur le site (GET avec jeton), les importe puis accuse réception.
 * Retourne ['ok' => bool, 'imported' => n, 'error' => '...'].
 */
function tapisSyncFromSite(bool $auto = false): array {
    $url   = trim(getSetting('tapis_site_url', ''));
    $token = trim(getSetting('tapis_site_token', ''));
    if ($url === '' || $token === '') return ['ok' => false, 'imported' => 0, 'error' => 'not_configured'];

    // Limite : un passage automatique au plus toutes les 2 minutes, manuel toutes les 10 s.
    // Après un refus du site (jeton), plus d'essai automatique pendant 15 minutes (évite le blocage par le site).
    $last = (int) getSetting('tapis_sync_attempt_at', '0');
    if (time() - $last < ($auto ? 120 : 10)) return ['ok' => true, 'imported' => 0, 'skipped' => true];
    if ($auto && time() < (int) getSetting('tapis_sync_pause_until', '0')) return ['ok' => true, 'imported' => 0, 'skipped' => true];
    setSetting('tapis_sync_attempt_at', (string) time());

    $res = tapisHttp('GET', $url, $token);
    if (!$res['ok']) {
        if (!empty($res['refused'])) setSetting('tapis_sync_pause_until', (string) (time() + 900));
        setSetting('tapis_sync_error', $res['error'] . ' (' . date('d/m H:i') . ')');
        return ['ok' => false, 'imported' => 0, 'error' => $res['error']];
    }
    setSetting('tapis_sync_pause_until', '0');
    $data = json_decode($res['body'], true);
    if (!is_array($data) || empty($data['ok']) || !isset($data['requests']) || !is_array($data['requests'])) {
        setSetting('tapis_sync_error', 'Réponse inattendue du site (' . date('d/m H:i') . ')');
        return ['ok' => false, 'imported' => 0, 'error' => 'bad_response'];
    }

    $db = getDB();
    $ack = [];
    $imported = 0;
    foreach ($data['requests'] as $r) {
        $siteId = (int) ($r['id'] ?? 0);
        if ($siteId <= 0) continue;
        try {
            $db->beginTransaction();
            $ex = $db->prepare("SELECT id FROM tapis_demandes WHERE site_id = ?");
            $ex->execute([$siteId]);
            if (!$ex->fetchColumn()) {
                $nom = mb_substr(trim((string) ($r['nom'] ?? 'Client')), 0, 120) ?: 'Client';
                $cl = $db->prepare("SELECT id FROM clients WHERE lower(nom) = lower(?)");
                $cl->execute([$nom]);
                $clientId = $cl->fetchColumn() ?: null;
                $mode = ($r['mode'] ?? '') === 'atelier' ? 'atelier' : 'domicile';
                $date = isset($r['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['date']) ? $r['date'] : null;
                $db->prepare("INSERT INTO tapis_demandes (site_id, client_id, nom, telephone, email, adresse, mode, date_collecte, creneau, sous_total, remise, total, remarques, payload_json, created_at)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([
                       $siteId, $clientId, $nom,
                       mb_substr((string) ($r['telephone'] ?? ''), 0, 40), mb_substr((string) ($r['email'] ?? ''), 0, 190),
                       mb_substr((string) ($r['adresse'] ?? ''), 0, 250), $mode, $date, mb_substr((string) ($r['creneau'] ?? ''), 0, 60) ?: null,
                       (float) ($r['sous_total'] ?? 0), (float) ($r['remise'] ?? 0), (float) ($r['total'] ?? 0),
                       mb_substr((string) ($r['remarques'] ?? ''), 0, 2000) ?: null,
                       json_encode($r, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s', strtotime((string) ($r['created_at'] ?? 'now')) ?: time()),
                   ]);
                $did = (int) $db->lastInsertId();
                $ins = $db->prepare("INSERT INTO tapis (demande_id, longueur, largeur, prix) VALUES (?, ?, ?, ?)");
                $n = 0;
                foreach ((array) ($r['tapis'] ?? []) as $t) {
                    if (!is_array($t)) continue;
                    $ins->execute([$did, (int) ($t['longueur'] ?? 0) ?: null, (int) ($t['largeur'] ?? 0) ?: null, (float) ($t['prix'] ?? 0)]);
                    $n++;
                }
                tapisLog(null, $did, 'import', 'Demande importée du site (#' . $siteId . ')');
                if (currentUserId()) {
                    addNotification(currentUserId(), 'create', null, 'Nouvelle demande de tapis : ' . $nom . ' (' . $n . ' tapis, ' . tapisMoney($r['total'] ?? 0) . ($mode === 'atelier' ? ', dépôt atelier' : '') . ')');
                }
                $imported++;
            }
            $db->commit();
            $ack[] = $siteId;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Tapis import #' . $siteId . ' : ' . $e->getMessage());
        }
    }
    if ($ack) {
        $a = tapisHttp('POST', rtrim($url, '/') . '/ack', $token, json_encode(['ids' => $ack]));
        if (!$a['ok']) error_log('Tapis ack : ' . $a['error']);
    }
    setSetting('tapis_last_sync', date('Y-m-d H:i:s'));
    setSetting('tapis_sync_error', '');
    return ['ok' => true, 'imported' => $imported];
}

function tapisHttp(string $method, string $url, string $token, ?string $json = null): array {
    if (!preg_match('#^https?://#i', $url)) return ['ok' => false, 'error' => 'Adresse du site invalide'];
    if (!function_exists('curl_init')) return ['ok' => false, 'error' => 'Extension cURL absente'];
    $ch = curl_init($url);
    $headers = ['Authorization: Bearer ' . $token, 'X-Keepnew-Token: ' . $token, 'Accept: application/json'];
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER => $headers, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_USERAGENT => 'KeepnewApp/1.0',
    ]);
    if ($json !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($body === false) return ['ok' => false, 'error' => 'Site injoignable : ' . $err];
    $err = (string) ((json_decode((string) $body, true) ?: [])['error'] ?? '');
    if ($code === 401 && $err === 'token_missing') return ['ok' => false, 'refused' => true, 'error' => "Le site ne reçoit pas le jeton (filtrage du serveur) : vérifiez que la dernière version du site est en ligne"];
    if ($code === 401) return ['ok' => false, 'refused' => true, 'error' => 'Jeton différent de celui du site : régénérez-le sur le site (Réglages › Application interne) et recollez-le ici'];
    if ($code === 429) return ['ok' => false, 'refused' => true, 'error' => "Trop d'essais refusés : le site bloque pendant 15 minutes, réessayez ensuite"];
    if ($code === 403 && $err === 'https_required') return ['ok' => false, 'error' => "Utilisez l'adresse en https://"];
    if ($code !== 200) return ['ok' => false, 'error' => 'Erreur du site (HTTP ' . $code . ')'];
    return ['ok' => true, 'body' => (string) $body];
}

/** Type de nettoyage « Tapis » (créé au besoin) pour les prestations générées à la livraison. */
function tapisCleaningTypeId(PDO $db): int {
    $st = $db->prepare("SELECT id FROM cleaning_types WHERE lower(label) = 'tapis'");
    $st->execute();
    $id = (int) $st->fetchColumn();
    if ($id) return $id;
    $max = (int) $db->query("SELECT COALESCE(MAX(sort_order),0) FROM cleaning_types")->fetchColumn();
    $db->prepare("INSERT INTO cleaning_types (label, sort_order) VALUES ('Tapis', ?)")->execute([$max + 1]);
    return (int) $db->lastInsertId();
}

/* ── SMS pré-remplis (envoi depuis le téléphone ; un envoi automatique pourra s'ajouter plus tard) ── */

const TAPIS_SMS = [
    'confirmation' => ['label' => 'Confirmation', 'button' => 'SMS de confirmation',
        'home'    => "Bonjour {prenom}, c'est Keepnew. Votre enlèvement de tapis est confirmé le {date}, {creneau}, à l'adresse : {adresse}. Total : {total}. Merci d'être présent(e). Vos tapis reviennent sous 10 jours. Keepnew",
        'atelier' => "Bonjour {prenom}, c'est Keepnew. Votre dépôt de tapis est confirmé le {date}, {creneau}, à notre atelier : {atelier}. Total : {total}. Itinéraire : {itineraire}"],
    'rappel' => ['label' => 'Rappel de la veille', 'button' => 'Rappel de la veille',
        'home'    => "Bonjour {prenom}, petit rappel : nous passons demain {date}, {creneau}, pour enlever votre tapis. Merci d'être présent(e). Keepnew",
        'atelier' => "Bonjour {prenom}, petit rappel : dépôt de votre tapis demain {date}, {creneau}, à l'atelier ({atelier}). Keepnew"],
    'pret' => ['label' => 'Tapis prêt', 'button' => 'Tapis prêt',
        'home'    => "Bonjour {prenom}, bonne nouvelle : votre tapis est propre ! Nous vous appelons pour convenir de la livraison. Keepnew",
        'atelier' => "Bonjour {prenom}, votre tapis est prêt à être repris à l'atelier ({atelier}). Keepnew"],
];
const TAPIS_SMS_ATELIER = 'Rue des Cyclistes Frontières 24, 4600 Visé';
const TAPIS_SMS_MAPS = 'https://maps.google.com/?q=Rue+des+Cyclistes+Fronti%C3%A8res+24,+4600+Vis%C3%A9';

function tapisSmsTemplate(string $moment, string $variant): string {
    $variant = $variant === 'atelier' ? 'atelier' : 'home';
    $t = trim(getSetting('tapis_sms_' . $moment . '_' . $variant, ''));
    return $t !== '' ? $t : (TAPIS_SMS[$moment][$variant] ?? '');
}

/** Numéro au format international (+32…) pour le lien sms:. */
function tapisSmsPhone(?string $tel): string {
    $t = preg_replace('/[^\d+]/', '', (string) $tel);
    if ($t === '') return '';
    if (str_starts_with($t, '00')) $t = '+' . substr($t, 2);
    elseif (str_starts_with($t, '0')) $t = '+32' . substr($t, 1);
    elseif (!str_starts_with($t, '+')) $t = '+' . $t;
    return $t;
}

function tapisSmsVars(array $d): array {
    $jours = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $date = !empty($d['date_collecte']) ? $jours[(int) date('w', strtotime($d['date_collecte']))] . ' ' . date('d/m', strtotime($d['date_collecte'])) : '';
    $parts = preg_split('/\s+/u', trim((string) $d['nom']));
    $series = []; $nb = 0;
    if (!empty($d['id'])) {
        $st = getDB()->prepare("SELECT numero_serie FROM tapis WHERE demande_id = ? AND statut != 'annule'");
        $st->execute([$d['id']]);
        foreach ($st->fetchAll() as $r) { $nb++; if ($r['numero_serie']) $series[] = $r['numero_serie']; }
    }
    $total = (float) ($d['total'] ?? 0);
    return [
        '{prenom}' => $parts[0] ?? '', '{nom}' => trim((string) $d['nom']), '{date}' => $date, '{creneau}' => (string) ($d['creneau'] ?? ''),
        '{adresse}' => (string) ($d['adresse'] ?? ''),
        '{total}' => (fmod($total, 1.0) == 0.0 ? number_format($total, 0, ',', '.') : number_format($total, 2, ',', '.')) . ' €',
        '{nb_tapis}' => (string) $nb, '{series}' => implode(', ', $series),
        '{atelier}' => getSetting('tapis_sms_atelier', '') ?: TAPIS_SMS_ATELIER,
        '{itineraire}' => getSetting('tapis_sms_maps', '') ?: TAPIS_SMS_MAPS,
        '{telephone_keepnew}' => getSetting('tapis_sms_tel', ''),
    ];
}

/** Texte final et numéro pour un moment donné. Réutilisable par un futur envoi automatique. */
function tapisSmsRender(string $moment, array $d, ?string $template = null): array {
    $tpl = $template ?? tapisSmsTemplate($moment, (string) ($d['mode'] ?? 'home'));
    $txt = strtr($tpl, tapisSmsVars($d));
    $txt = preg_replace(['/[ \t]{2,}/u', '/ +([,.])/u', '/,\s*,/u'], [' ', '$1', ','], $txt);
    return ['text' => trim($txt), 'phone' => tapisSmsPhone($d['telephone'] ?? '')];
}

/** Derniers envois SMS d'une demande : [moment => date]. */
function tapisSmsSent(int $demandeId): array {
    $st = getDB()->prepare("SELECT details, MAX(created_at) AS at FROM tapis_history WHERE demande_id = ? AND action = 'sms' GROUP BY details");
    $st->execute([$demandeId]);
    $out = [];
    foreach ($st->fetchAll() as $r) foreach (TAPIS_SMS as $k => $m) if ($r['details'] === 'SMS ' . mb_strtolower($m['label']) . ' envoyé') $out[$k] = $r['at'];
    return $out;
}
