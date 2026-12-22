<?php
// Market Sculpt — Customer Portal (rich per-client dashboard)
// One stable link per client (?t=<64 hex>), gated by a 6-digit PIN emailed
// separately from the link. After the first PIN entry the client can stay
// signed in on the device (remember-me cookie). The portal must be turned ON
// for the client (clients.portal_enabled) by the operator.
//
// Shows, at a glance: what's on order and when it arrives, what's waiting on
// the client to approve (with a clear detailed view + inline Approve / Request
// changes), and payments (invoices the operator attached via the Accounting
// button, with amounts owed vs paid). All read live from app_state each visit.
// Matches the operator app's light theme (white cards, indigo accent).
session_start();

require_once __DIR__ . '/dbconfig.php'; // the ONLY place the DB password lives
$DB_HOST = defined('MS_DB_HOST') ? MS_DB_HOST : 'localhost';
$DB_NAME = defined('MS_DB_NAME') ? MS_DB_NAME : '';
$DB_USER = defined('MS_DB_USER') ? MS_DB_USER : '';
$DB_PASS = defined('MS_DB_PASS') ? MS_DB_PASS : '';

try {
    $pdo = new PDO("mysql:host=$DB_HOST;dbname=$DB_NAME;charset=utf8mb4", $DB_USER, $DB_PASS);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die('<p style="font-family:sans-serif;padding:40px;color:#c00;">Service temporarily unavailable. Please try again later.</p>');
}

// Same table api.php's mint_client_portal creates.
$pdo->exec("CREATE TABLE IF NOT EXISTS client_portal_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token CHAR(64) NOT NULL,
    client_id INT DEFAULT NULL,
    client_name VARCHAR(255) DEFAULT '',
    pin CHAR(6) DEFAULT NULL,
    pin_attempts INT NOT NULL DEFAULT 0,
    locked_until TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_cpt_token (token),
    UNIQUE KEY uq_cpt_client (client_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Remember-me: a 90-day trusted-device token so a bookmarked portal opens
// without re-entering the PIN. selector:validator split; only the sha256 of
// the validator is stored (mirrors the operator auth.php pattern).
$pdo->exec("CREATE TABLE IF NOT EXISTS client_portal_remember (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token CHAR(64) NOT NULL,
    selector CHAR(32) NOT NULL,
    validator_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uq_cpr_selector (selector),
    KEY idx_cpr_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

const CP_REMEMBER_COOKIE = 'msportal_remember';
const CP_REMEMBER_DAYS   = 90;
// Order-progress step labels. Defined here (not below the helpers) because the
// dashboard renders and exits before the helper section's top-level statements
// would run — a `const` further down would never be reached in time.
const CP_STEPS = ['Ordered', 'In Production', 'Shipped', 'In Transit', 'Arriving', 'Delivered'];

function cpRememberCookieParams(): array {
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    return ['expires' => time() + CP_REMEMBER_DAYS * 86400, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'];
}
function cpIssueRemember(PDO $pdo, string $token): void {
    try {
        $selector  = bin2hex(random_bytes(16));           // 32 hex
        $validator = bin2hex(random_bytes(32));           // 64 hex
        $hash      = hash('sha256', $validator);
        $expires   = date('Y-m-d H:i:s', time() + CP_REMEMBER_DAYS * 86400);
        $pdo->prepare("INSERT INTO client_portal_remember (token, selector, validator_hash, expires_at) VALUES (?, ?, ?, ?)")
            ->execute([$token, $selector, $hash, $expires]);
        setcookie(CP_REMEMBER_COOKIE, $selector . ':' . $validator, cpRememberCookieParams());
    } catch (Exception $e) { /* remember-me is best-effort */ }
}
function cpTryRemember(PDO $pdo, string $token): bool {
    $raw = (string)($_COOKIE[CP_REMEMBER_COOKIE] ?? '');
    if (strpos($raw, ':') === false) return false;
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{32}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) return false;
    try {
        $st = $pdo->prepare("SELECT * FROM client_portal_remember WHERE selector = ? AND token = ? AND expires_at > NOW() LIMIT 1");
        $st->execute([$selector, $token]);
        $r = $st->fetch();
        if (!$r) return false;
        if (!hash_equals((string)$r['validator_hash'], hash('sha256', $validator))) return false;
        try { $pdo->prepare("UPDATE client_portal_remember SET last_used_at = NOW() WHERE id = ?")->execute([$r['id']]); } catch (PDOException $e) {}
        return true;
    } catch (PDOException $e) { return false; }
}
function cpClearRemember(PDO $pdo): void {
    $raw = (string)($_COOKIE[CP_REMEMBER_COOKIE] ?? '');
    if (strpos($raw, ':') !== false) {
        [$selector] = explode(':', $raw, 2);
        if (preg_match('/^[a-f0-9]{32}$/', $selector)) {
            try { $pdo->prepare("DELETE FROM client_portal_remember WHERE selector = ?")->execute([$selector]); } catch (PDOException $e) {}
        }
    }
    $p = cpRememberCookieParams(); $p['expires'] = time() - 3600;
    setcookie(CP_REMEMBER_COOKIE, '', $p);
}

// ── Validate token ──────────────────────────────────────────────────────────
$token = trim($_GET['t'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
    portalPage('Invalid Link', errorContent('This portal link is not valid. Please contact your Market Sculpt representative.'));
    exit;
}
$stmt = $pdo->prepare("SELECT * FROM client_portal_tokens WHERE token = ?");
$stmt->execute([$token]);
$row = $stmt->fetch();
if (!$row) {
    portalPage('Link Not Found', errorContent('This portal link has expired or no longer exists. Please contact your Market Sculpt representative for assistance.'));
    exit;
}

$clientName = (string)$row['client_name'];
$sessOkKey  = 'cportal_ok_' . $token;

// ── Log out (clears the device remember + session) ───────────────────────────
if (isset($_GET['logout'])) {
    cpClearRemember($pdo);
    unset($_SESSION[$sessOkKey]);
    header('Location: ?t=' . urlencode($token));
    exit;
}

// ── Enablement gate ──────────────────────────────────────────────────────────
// The operator must have turned the customer portal ON for this client.
$clientId = (int)($row['client_id'] ?? 0);
$portalEnabled = false;
try {
    if ($clientId > 0) {
        $es = $pdo->prepare("SELECT id, portal_enabled FROM clients WHERE id = ? AND deleted_at IS NULL");
        $es->execute([$clientId]);
    } else {
        $es = $pdo->prepare("SELECT id, portal_enabled FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
        $es->execute([$clientName]);
    }
    $erow = $es->fetch();
    if ($erow) {
        if ($clientId <= 0) $clientId = (int)($erow['id'] ?? 0);
        $portalEnabled = ((int)($erow['portal_enabled'] ?? 0) === 1);
    }
} catch (PDOException $e) { $portalEnabled = false; }

if (!$portalEnabled) {
    portalPage('Portal Unavailable', errorContent('This portal isn\'t available right now. Please contact your Market Sculpt representative for an update.'));
    exit;
}

// ── PIN gate (with 90-day remember-me) ───────────────────────────────────────
$requiredPin = trim((string)($row['pin'] ?? ''));
if ($requiredPin !== '' && empty($_SESSION[$sessOkKey])) {
    // A valid remember cookie skips the PIN.
    if (cpTryRemember($pdo, $token)) {
        $_SESSION[$sessOkKey] = true;
    } else {
        $pinError = '';
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pin'])) {
            $now           = time();
            $lockedUntilTs = !empty($row['locked_until']) ? strtotime((string)$row['locked_until']) : 0;
            if ($lockedUntilTs > $now) {
                $pinError = 'Too many incorrect attempts. Please wait a few minutes and try again.';
            } else {
                $entered = preg_replace('/\D/', '', (string)$_POST['pin']);
                if ($entered !== '' && hash_equals($requiredPin, $entered)) {
                    $_SESSION[$sessOkKey] = true;
                    try { $pdo->prepare("UPDATE client_portal_tokens SET pin_attempts=0, locked_until=NULL WHERE token=?")->execute([$token]); } catch (PDOException $e) {}
                    if (!empty($_POST['remember'])) cpIssueRemember($pdo, $token);
                    header('Location: ?t=' . urlencode($token));
                    exit;
                }
                $priorAttempts = $lockedUntilTs > 0 ? 0 : (int)($row['pin_attempts'] ?? 0);
                $attempts = $priorAttempts + 1;
                if ($attempts >= 6) {
                    try { $pdo->prepare("UPDATE client_portal_tokens SET pin_attempts=?, locked_until=DATE_ADD(NOW(), INTERVAL 15 MINUTE) WHERE token=?")->execute([$attempts, $token]); } catch (PDOException $e) {}
                    $pinError = 'Too many incorrect attempts. Please wait 15 minutes and try again.';
                } else {
                    try { $pdo->prepare("UPDATE client_portal_tokens SET pin_attempts=? WHERE token=?")->execute([$attempts, $token]); } catch (PDOException $e) {}
                    $pinError = "That PIN doesn't match. Please check the code we emailed you.";
                }
            }
        }
        portalPage('Enter Access PIN', pinContent($token, $clientName, $pinError),
                   $clientName !== '' ? $clientName . ' Portal' : 'Client Portal');
        exit;
    }
}

// ════════════════════════════════════════════════════════════════════════════
// LOAD DATA
// ════════════════════════════════════════════════════════════════════════════
$orders    = cpLoadState($pdo, 'ms_orders');
$shipments = cpLoadState($pdo, 'ms_shipments');

if ($clientId <= 0 && $clientName !== '') {
    try {
        $cidStmt = $pdo->prepare("SELECT id FROM clients WHERE name = ? LIMIT 1");
        $cidStmt->execute([$clientName]);
        $clientId = (int)($cidStmt->fetchColumn() ?: 0);
    } catch (PDOException $e) { /* ignore */ }
}

// Map of this client's workbooks → quote total + detail (for order totals and
// the "waiting on you" approval cards).
$wbById    = [];   // workbookId (string) → ['name'=>, 'detail'=>]
$wbTotals  = [];   // workbookId (string) → client quote total (USD)
$waiting   = [];   // items awaiting this client's approval
$approvedWbs = []; // approved quotes (pre-production, not yet a real order)
if ($clientId > 0) {
    try {
        $wbStmt = $pdo->prepare("SELECT id, product_name, detail_json FROM workbooks WHERE client_id = ? AND deleted_at IS NULL ORDER BY id DESC");
        $wbStmt->execute([$clientId]);
        foreach ($wbStmt->fetchAll() as $wb) {
            $d = json_decode($wb['detail_json'] ?? '{}', true);
            if (!is_array($d)) $d = [];
            $wid  = (string)$wb['id'];
            $name = trim((string)($wb['product_name'] ?? '')) ?: (trim((string)($d['product'] ?? '')) ?: 'Item');
            $wbById[$wid]   = ['name' => $name, 'detail' => $d];
            $tot = (float)($d['pricingClientQuoteTotal'] ?? 0);
            if ($tot > 0) $wbTotals[$wid] = $tot;
            // Waiting for this client's approval?
            $isWaiting = !empty($d['waitingForClient']) && empty($d['approvedByClientAt']);
            if ($isWaiting) {
                $waiting[] = [
                    'wbId'    => $wid,
                    'name'    => $name,
                    'detail'  => $d,
                    'token'   => (string)($d['approvalToken'] ?? ''),
                    'total'   => $tot,
                    'lines'   => is_array($d['pricingClientQuoteLines'] ?? null) ? $d['pricingClientQuoteLines'] : [],
                    'images'  => is_array($d['clientQuoteImages'] ?? null) ? $d['clientQuoteImages'] : (!empty($d['clientQuoteImage']) ? [$d['clientQuoteImage']] : []),
                    'message' => trim((string)($d['portalMessage'] ?? '')),
                    'change'  => is_array($d['clientChangeRequest'] ?? null) ? $d['clientChangeRequest'] : null,
                    'revised' => (string)($d['revisedForClientAt'] ?? ''),
                    'baseline'=> is_array($d['revisionBaseline'] ?? null) ? $d['revisionBaseline'] : null,
                ];
            }
            // Approved (client said yes) but not yet further along — this is the
            // "pre-production" state: the order is being set up. Shown as its own
            // bucket until a real order record exists for it.
            $isApproved = (!empty($d['approvedByClientAt']) || !empty($d['movedToOrders'])) && empty($d['waitingForClient']);
            if ($isApproved) {
                $approvedWbs[] = [
                    'wbId'       => $wid,
                    'name'       => $name,
                    'detail'     => $d,
                    'total'      => $tot,
                    'approvedAt' => (string)($d['approvedByClientAt'] ?? $d['movedToOrdersAt'] ?? ''),
                ];
            }
        }
    } catch (PDOException $e) { /* ignore */ }
}

// Client's orders (match by top-level clientName or any entry clientName).
$myOrders = [];
foreach ($orders as $oid => $o) {
    if (!is_array($o)) continue;
    if (($o['status'] ?? '') === 'archived') continue;
    $belongs = (trim((string)($o['clientName'] ?? '')) === $clientName && $clientName !== '');
    if (!$belongs) {
        foreach (($o['entries'] ?? []) as $e) {
            if (is_array($e) && trim((string)($e['clientName'] ?? '')) === $clientName) { $belongs = true; break; }
        }
    }
    if ($belongs) $myOrders[(string)$oid] = $o;
}

// Workbook ids already represented by a real order — those show under "Your
// orders", so drop them from the pre-production bucket to avoid double-listing.
$orderedWbIds = [];
foreach ($myOrders as $o) {
    foreach (($o['entries'] ?? []) as $e) {
        $w = (string)($e['workbookId'] ?? '');
        if ($w !== '') $orderedWbIds[$w] = true;
    }
}
$preprod = array_values(array_filter($approvedWbs, function ($a) use ($orderedWbIds) {
    return !isset($orderedWbIds[$a['wbId']]);
}));

portalPage($clientName !== '' ? $clientName : 'Your Portal',
           dashboardContent($clientName, $token, $myOrders, $shipments, $wbById, $wbTotals, $waiting, $preprod),
           $clientName !== '' ? $clientName . ' Portal' : 'Client Portal');
exit;

// ════════════════════════════════════════════════════════════════════════════
// DATA HELPERS
// ════════════════════════════════════════════════════════════════════════════

function cpLoadState(PDO $pdo, string $key): array {
    $st = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
    $st->execute([$key]);
    $r = $st->fetch();
    if (!$r || $r['value_json'] === null) return [];
    $d = json_decode($r['value_json'], true);
    if (!is_array($d)) return [];
    if (isset($d['data']) && is_array($d['data'])) return $d['data'];
    return $d;
}

function cpShipmentCarriesOrder(array $s, array $order, string $orderId): bool {
    $orderRefs = [];
    foreach (($order['entries'] ?? []) as $e) {
        if (!is_array($e)) continue;
        $orderRefs[($e['clientName'] ?? '') . '|' . ($e['workbookId'] ?? '')] = true;
    }
    $allEntries = array_merge($s['entries'] ?? [], $s['sampleEntries'] ?? []);
    foreach ($allEntries as $e) {
        if (!is_array($e)) continue;
        if (isset($e['orderId']) && (string)$e['orderId'] === $orderId) return true;
        if (isset($e['clientName'], $e['workbookId']) && isset($orderRefs[$e['clientName'] . '|' . $e['workbookId']])) return true;
        if (isset($e['sampleKey']) && isset($orderRefs[$e['sampleKey']])) return true;
    }
    return false;
}

function cpShipStageIdx(array $s): int {
    switch ($s['status'] ?? 'planning') {
        case 'in_transit':      return 3;
        case 'waiting_arrival': return 4;
        case 'delivered':
        case 'received':        return 5;
        default:                return 2;
    }
}

function cpComputeStage(array $order, array $carrying): array {
    if (empty($carrying)) {
        $idx = !empty($order['notifiedAt']) ? 1 : 0;
        return ['idx' => $idx, 'eta' => '', 'etaTs' => null, 'deliveredOn' => '', 'shippedOn' => ''];
    }
    $minIdx = 6; $etaCandidates = []; $deliveredDates = []; $shippedDates = [];
    foreach ($carrying as $s) {
        $si = cpShipStageIdx($s);
        if ($si < $minIdx) $minIdx = $si;
        // Departure/ship date — shown under the "Shipped" rail milestone.
        $sd = trim((string)($s['shippedOn'] ?? $s['shippedAt'] ?? $s['etd'] ?? ''));
        if ($sd !== '') { $sts = strtotime($sd); if ($sts !== false) $shippedDates[] = $sts; }
        if ($si >= 5) {
            $d = trim((string)($s['deliveredOn'] ?? $s['receivedAt'] ?? ''));
            if ($d !== '') $deliveredDates[] = $d;
        } else {
            $e = trim((string)($s['eta'] ?? ''));
            if ($e === '' && isset($s['tracking']['eta'])) $e = trim((string)$s['tracking']['eta']);
            if ($e !== '') { $ts = strtotime($e); $etaCandidates[] = [$ts !== false ? $ts : null, $e]; }
        }
    }
    if ($minIdx === 6) $minIdx = 2;
    $eta = ''; $etaTs = null;
    if ($etaCandidates) {
        usort($etaCandidates, function ($a, $b) {
            if ($a[0] === null) return 1; if ($b[0] === null) return -1; return $a[0] <=> $b[0];
        });
        $best = $etaCandidates[0];
        $etaTs = $best[0];
        $eta   = $best[0] !== null ? date('M j, Y', $best[0]) : $best[1];
    }
    $deliveredOn = '';
    if ($minIdx >= 5 && $deliveredDates) {
        $d = $deliveredDates[0]; $ts = strtotime($d);
        $deliveredOn = $ts !== false ? date('M j, Y', $ts) : $d;
    }
    $shippedOn = '';
    if ($minIdx >= 2 && $shippedDates) { sort($shippedDates); $shippedOn = date('M j, Y', $shippedDates[0]); }
    return ['idx' => $minIdx, 'eta' => $eta, 'etaTs' => $etaTs, 'deliveredOn' => $deliveredOn, 'shippedOn' => $shippedOn];
}

// Shipments that carry a given order.
function cpCarryingShipments(array $order, string $orderId, array $shipments): array {
    $out = [];
    foreach ($shipments as $s) {
        if (is_array($s) && cpShipmentCarriesOrder($s, $order, $orderId)) $out[] = $s;
    }
    return $out;
}

// Pipeline stage of a single workbook — a PHP port of the operator app's
// _pipelineStageFor(): shipment membership wins, then order membership, then the
// workbook's own detail flags. Returns null for a fully-received workbook that
// has exited the board. Keeps the client Product Board in step with the pipeline.
function cpWbStage(array $d, string $wid, array $myOrders, array $shipments): ?string {
    // Orders that carry this workbook.
    $orders = [];
    foreach ($myOrders as $oid => $o) {
        if (!is_array($o)) continue;
        foreach (($o['entries'] ?? []) as $e) {
            if (is_array($e) && (string)($e['workbookId'] ?? '') === $wid) { $orders[(string)$oid] = $o; break; }
        }
    }
    // Shipments that carry any of those orders.
    $ships = [];
    foreach ($orders as $oid => $o) {
        foreach (cpCarryingShipments($o, (string)$oid, $shipments) as $s) $ships[] = $s;
    }
    if ($ships) {
        // A shipment is "settled" when received — OR when it's a BACKORDER that
        // has been delivered: backorders are received through their parent (the
        // operator receiving dash filters them out, backorderOf != null), so a
        // delivered backorder is effectively done for the client-facing board.
        $isBackorder = function ($s) { return ($s['backorderOf'] ?? null) !== null; };
        $isSettled = function ($s) use ($isBackorder) {
            $st = $s['status'] ?? '';
            return $st === 'received' || ($st === 'delivered' && $isBackorder($s));
        };
        // A delivered PRIMARY (non-backorder) shipment still needs receiving.
        foreach ($ships as $s) { if (($s['status'] ?? '') === 'delivered' && !$isBackorder($s)) return 'receiving'; }
        // Anything still moving (shipped / in transit, not delivered or received).
        foreach ($ships as $s) { $st = $s['status'] ?? ''; if ($st !== '' && $st !== 'received' && $st !== 'delivered') return 'shipments'; }
        $allSettled = true;
        foreach ($ships as $s) { if (!$isSettled($s)) { $allSettled = false; break; } }
        if ($allSettled) {
            // Fully settled = COMPLETED. Keep it on the board under a Completed
            // column for the current year so the client can review what wrapped
            // up; items completed in a prior year drop off to keep it tidy.
            $recTs = 0;
            foreach ($ships as $s) {
                $dd = trim((string)($s['receivedAt'] ?? $s['deliveredOn'] ?? ''));
                if ($dd !== '') { $t = strtotime($dd); if ($t !== false && $t > $recTs) $recTs = $t; }
            }
            if ($recTs > 0 && (int)date('Y', $recTs) !== (int)date('Y')) return null;
            return 'completed';
        }
    }
    if ($orders) {
        foreach ($orders as $oid => $o) {
            $carry = cpCarryingShipments($o, (string)$oid, $shipments);
            $inFulfillment = !empty($o['notifiedAt']) && empty($o['archived'])
                             && ($o['status'] ?? '') !== 'archived' && empty($carry);
            if ($inFulfillment) return 'production';
        }
        return 'orders';
    }
    if (!empty($d['movedToOrders']) || !empty($d['approvedByClientAt'])) return 'orders';
    if (!empty($d['waitingForClient'])) return 'waitingClient';
    if (!empty($d['sentForReview'])) return 'review';
    if (!empty($d['sentToRfq']))      return 'rfq';
    if (!empty($d['rfqItems']) && is_array($d['rfqItems'])) {
        foreach ($d['rfqItems'] as $i) {
            if (is_array($i) && !empty($i['sample']) && (!empty($i['item']) || !empty($i['qty']) || !empty($i['priceRmb']))) return 'samples';
        }
    }
    if (!empty($d['inDesign'])) return 'design';
    return 'unstaged';
}

// Stage order + client-facing labels/colors for the Product Board (mirrors the
// operator PIPELINE_COLUMNS).
function cpPbStages(): array {
    return [
        ['id' => 'unstaged',      'label' => 'Unstaged',         'c' => '#4b5563'],
        ['id' => 'design',        'label' => 'Design',           'c' => '#be123c'],
        ['id' => 'rfq',           'label' => 'RFQ / Sourcing',   'c' => '#1e40af'],
        ['id' => 'review',        'label' => 'Ready for Review', 'c' => '#3730a3'],
        ['id' => 'samples',       'label' => 'Samples',          'c' => '#15803d'],
        ['id' => 'waitingClient', 'label' => 'Waiting for You',  'c' => '#a21caf'],
        ['id' => 'orders',        'label' => 'Pre-Production',   'c' => '#a16207'],
        ['id' => 'production',    'label' => 'In Production',    'c' => '#c2410c'],
        ['id' => 'shipments',     'label' => 'Shipping',         'c' => '#0e7490'],
        ['id' => 'receiving',     'label' => 'Receiving',        'c' => '#7c3aed'],
        ['id' => 'completed',     'label' => 'Completed',        'c' => '#047857'],
    ];
}

// Business-day add (skips Sat/Sun) in unix seconds. Mirrors _addBusinessDays.
function cpAddBusinessDays(int $startTs, int $n): int {
    $d = $startTs; $added = 0; $steps = max(0, $n);
    while ($added < $steps) {
        $d += 86400;
        $dow = (int)date('w', $d);
        if ($dow !== 0 && $dow !== 6) $added++;
    }
    return $d;
}

// Total lead days for a workbook = max RFQ-line production lead + the selected
// freight mode's shipping lead. Mirrors _wbStatsForPicker's prodLead/shipLead.
function cpWbLeadDays(array $d): int {
    $prod = 0;
    foreach (($d['rfqItems'] ?? []) as $it) {
        if (!is_array($it)) continue;
        if (preg_match_all('/\d+/', (string)($it['leadTime'] ?? ''), $m) && !empty($m[0])) {
            $n = (int)end($m[0]); if ($n > $prod) $prod = $n;
        }
    }
    $mode = (string)($d['freightMode'] ?? 'slow');
    $keyMap = ['slow' => 'shipLeadSlow', 'fast' => 'shipLeadFast', 'airupp' => 'shipLeadAirupp', 'directair' => 'shipLeadDirectair'];
    $sk = $keyMap[$mode] ?? 'shipLeadSlow';
    $ss = trim((string)($d[$sk] ?? ''));
    $ship = 0;
    if ($ss !== '') {
        if (preg_match('/^(\d+)\s*[-–—]\s*(\d+)$/u', $ss, $mm)) $ship = max((int)$mm[1], (int)$mm[2]);
        elseif (preg_match('/\d+/', $ss, $m1)) $ship = (int)$m1[0];
    }
    return $prod + $ship;
}

// Earliest concrete carrier ETA across a set of shipments (eta or tracking.eta).
function cpEarliestShipEta(array $ships): string {
    $best = null;
    foreach ($ships as $s) {
        if (!is_array($s)) continue;
        $e = trim((string)($s['eta'] ?? ''));
        if ($e === '' && isset($s['tracking']['eta'])) $e = trim((string)$s['tracking']['eta']);
        if ($e === '') continue;
        $ts = strtotime($e); if ($ts === false) continue;
        if ($best === null || $ts < $best) $best = $ts;
    }
    return $best !== null ? date('M j, Y', $best) : '';
}

// The shipment a workbook is riding on (for grouping Shipping/Receiving tiles
// that travel together). Prefers a delivered leg, then an in-transit one, else
// the first carrying shipment. Returns ['id','name'] or null.
function cpWbPrimaryShipment(string $wid, array $myOrders, array $shipments): ?array {
    $orders = [];
    foreach ($myOrders as $oid => $o) {
        if (!is_array($o)) continue;
        foreach (($o['entries'] ?? []) as $e) {
            if (is_array($e) && (string)($e['workbookId'] ?? '') === $wid) { $orders[(string)$oid] = $o; break; }
        }
    }
    $ships = [];
    foreach ($orders as $oid => $o) {
        foreach (cpCarryingShipments($o, (string)$oid, $shipments) as $s) {
            if (!is_array($s)) continue;
            $k = (string)($s['id'] ?? ($s['name'] ?? count($ships)));
            $ships[$k] = $s;
        }
    }
    if (!$ships) return null;
    $pick = null;
    foreach ($ships as $s) { if (($s['status'] ?? '') === 'delivered') { $pick = $s; break; } }
    if ($pick === null) foreach ($ships as $s) { $st = $s['status'] ?? ''; if ($st !== 'received' && $st !== 'delivered') { $pick = $s; break; } }
    if ($pick === null) $pick = reset($ships);
    $id = (string)($pick['id'] ?? ($pick['name'] ?? ''));
    $name = trim((string)($pick['name'] ?? '')) ?: ($id !== '' ? ('Shipment #' . $id) : 'Shipment');
    return ['id' => $id, 'name' => $name];
}

// ETA label for a single workbook, but only once it's far enough along to have
// one: In Production (start + lead business days), Shipping (carrier ETA), or
// Receiving (delivered date, else carrier ETA). Empty when not known yet.
function cpWbEtaLabel(string $wid, array $d, string $stage, array $myOrders, array $shipments): string {
    if (!in_array($stage, ['production', 'shipments', 'receiving', 'completed'], true)) return '';
    $orders = [];
    foreach ($myOrders as $oid => $o) {
        if (!is_array($o)) continue;
        foreach (($o['entries'] ?? []) as $e) {
            if (is_array($e) && (string)($e['workbookId'] ?? '') === $wid) { $orders[(string)$oid] = $o; break; }
        }
    }
    $ships = [];
    foreach ($orders as $oid => $o) foreach (cpCarryingShipments($o, (string)$oid, $shipments) as $s) $ships[] = $s;

    if ($stage === 'completed') {
        foreach ($ships as $s) {
            $dd = trim((string)($s['receivedAt'] ?? $s['deliveredOn'] ?? ''));
            if ($dd !== '') { $ts = strtotime($dd); if ($ts !== false) return 'Completed ' . date('M j, Y', $ts); }
        }
        return 'Completed';
    }
    if ($stage === 'receiving') {
        foreach ($ships as $s) {
            $dd = trim((string)($s['deliveredOn'] ?? $s['receivedAt'] ?? ''));
            if ($dd !== '') { $ts = strtotime($dd); if ($ts !== false) return 'Delivered ' . date('M j, Y', $ts); }
        }
        $e = cpEarliestShipEta($ships); return $e !== '' ? 'ETA ' . $e : '';
    }
    if ($stage === 'shipments') {
        $e = cpEarliestShipEta($ships); return $e !== '' ? 'ETA ' . $e : '';
    }
    // production
    foreach ($orders as $o) {
        $startRaw = trim((string)($o['movedToProductionAt'] ?? $o['notifiedAt'] ?? ''));
        if ($startRaw === '') continue;
        $sts = strtotime($startRaw); if ($sts === false) continue;
        $lead = cpWbLeadDays($d); if ($lead <= 0) continue;
        return 'ETA ' . date('M j, Y', cpAddBusinessDays($sts, $lead));
    }
    return '';
}

// Expected DELIVERY date for a whole order (a formatted 'M j, Y' or ''). This is
// when the final payment comes due. Prefers the shipment ETA already computed in
// $stage; else the production ETA (order start + the longest workbook lead). A
// delivered order returns '' (nothing upcoming).
function cpOrderDeliveryEta(array $order, array $stage, array $wbById): string {
    if ((int)($stage['idx'] ?? 0) >= 5) return '';      // delivered — nothing upcoming
    if (!empty($stage['eta'])) return (string)$stage['eta'];
    $startRaw = trim((string)($order['movedToProductionAt'] ?? $order['notifiedAt'] ?? ''));
    if ($startRaw === '') return '';
    $sts = strtotime($startRaw); if ($sts === false) return '';
    $lead = 0;
    foreach (($order['entries'] ?? []) as $e) {
        if (!is_array($e)) continue;
        $wid = (string)($e['workbookId'] ?? '');
        if ($wid !== '' && isset($wbById[$wid])) {
            $d = is_array($wbById[$wid]['detail'] ?? null) ? $wbById[$wid]['detail'] : [];
            $l = cpWbLeadDays($d); if ($l > $lead) $lead = $l;
        }
    }
    if ($lead <= 0) return '';
    return date('M j, Y', cpAddBusinessDays($sts, $lead));
}

// Order total (USD) = Σ of this client's workbook quote totals referenced by
// the order's entries. Falls back to the order's own cached total if present.
function cpOrderTotal(array $order, array $wbTotals): float {
    $sum = 0.0; $seen = [];
    foreach (($order['entries'] ?? []) as $e) {
        if (!is_array($e)) continue;
        $wid = (string)($e['workbookId'] ?? '');
        if ($wid === '' || isset($seen[$wid])) continue;
        if (isset($wbTotals[$wid])) { $sum += $wbTotals[$wid]; $seen[$wid] = true; }
    }
    return $sum;
}

// Deposit/balance paid-vs-owed from the order's payment ledger (mirrors the
// operator's renderOrderDepositTracking math).
function cpOrderPayments(array $order, float $base): array {
    $pct = isset($order['depositPct']) && is_numeric($order['depositPct']) ? (float)$order['depositPct'] : 50.0;
    $depositDue = $base * $pct / 100.0;
    $balanceDue = max(0.0, $base - $depositDue);
    $paidDeposit = 0.0; $paidBalance = 0.0; $hasLedger = false;
    if (!empty($order['payments']) && is_array($order['payments'])) {
        $hasLedger = true;
        foreach ($order['payments'] as $p) {
            if (!is_array($p)) continue;
            $amt = (float)($p['amountUsd'] ?? 0);
            if (($p['type'] ?? '') === 'balance') $paidBalance += $amt; else $paidDeposit += $amt;
        }
    } else {
        // Legacy booleans → treat as fully paid for that portion.
        if (!empty($order['depositPaid'])) $paidDeposit = $depositDue;
        if (!empty($order['balancePaid'])) $paidBalance = $balanceDue;
    }
    $paidTotal = $paidDeposit + $paidBalance;
    $owed = max(0.0, $base - $paidTotal);
    // Status mirrors what the operator has recorded — it is NEVER inferred as
    // "paid" from a $0 total. With no invoice amount yet, it's "pending"; with a
    // real amount, paid only when the recorded payments actually cover it.
    if ($base <= 0.009) {
        $status = $paidTotal > 0.009 ? 'partial' : 'pending';
    } else {
        $status = $owed <= 0.009 ? 'paid' : ($paidTotal > 0.009 ? 'partial' : 'due');
    }
    return [
        'pct' => $pct, 'base' => $base, 'depositDue' => $depositDue, 'balanceDue' => $balanceDue,
        'paidDeposit' => $paidDeposit, 'paidBalance' => $paidBalance,
        'paidTotal' => $paidTotal, 'owed' => $owed, 'status' => $status, 'hasLedger' => $hasLedger,
    ];
}

// When the order was placed, formatted. Prefers the machine timestamp; falls
// back to the operator's display date string.
function cpOrderPlacedDate(array $o): string {
    foreach (['notifiedAt', 'movedToProductionAt', 'createdAt'] as $k) {
        $v = trim((string)($o[$k] ?? ''));
        if ($v !== '') { $ts = strtotime($v); if ($ts !== false) return date('M j, Y', $ts); }
    }
    $dc = trim((string)($o['dateCreated'] ?? ''));
    return $dc !== '' ? $dc : '';
}
function cpOrderPlacedTs(array $o): ?int {
    foreach (['notifiedAt', 'movedToProductionAt', 'createdAt', 'dateCreated'] as $k) {
        $v = trim((string)($o[$k] ?? ''));
        if ($v !== '') { $ts = strtotime($v); if ($ts !== false) return $ts; }
    }
    return null;
}

function cpMoney(float $v): string { return '$' . number_format($v, 2); }
function cpQty($v): string { $n = (float)$v; return $n > 0 ? number_format($n) : (string)$v; }

// Diff the current quote lines against the snapshot taken when the client last
// requested changes → a list of ['label','from','to'] for what the operator
// changed. Matches lines by name (case-insensitive), falling back to index.
function cpQuoteDiffs(array $currentLines, array $baseline): array {
    $diffs = [];
    $baseLines = is_array($baseline['lines'] ?? null) ? $baseline['lines'] : [];
    // Index baseline by normalized name for matching.
    $byName = [];
    foreach ($baseLines as $i => $bl) {
        if (!is_array($bl)) continue;
        $key = strtolower(trim((string)($bl['name'] ?? ('#' . $i))));
        if ($key !== '' && !isset($byName[$key])) $byName[$key] = $bl;
    }
    foreach ($currentLines as $i => $cl) {
        if (!is_array($cl)) continue;
        $name = trim((string)($cl['name'] ?? ''));
        $key  = strtolower($name);
        $bl   = ($key !== '' && isset($byName[$key])) ? $byName[$key] : ($baseLines[$i] ?? null);
        if (!is_array($bl)) continue;
        $label = $name !== '' ? $name : ('Item ' . ($i + 1));
        $cq = (float)($cl['qty'] ?? 0);      $bq = (float)($bl['qty'] ?? 0);
        $cu = (float)($cl['saleUnit'] ?? 0); $bu = (float)($bl['saleUnit'] ?? 0);
        $ct = (float)($cl['lineTotal'] ?? 0);$bt = (float)($bl['lineTotal'] ?? 0);
        if (abs($cq - $bq) > 0.0001) $diffs[] = ['label' => $label . ' · Qty',   'from' => cpQty($bq),   'to' => cpQty($cq)];
        if (abs($cu - $bu) > 0.0001) $diffs[] = ['label' => $label . ' · Unit',  'from' => cpMoney($bu), 'to' => cpMoney($cu)];
        if (abs($ct - $bt) > 0.01)   $diffs[] = ['label' => $label . ' · Total', 'from' => cpMoney($bt), 'to' => cpMoney($ct)];
    }
    return $diffs;
}

// Index a baseline's lines by normalized name (+ by position) using the SAME
// matching as cpQuoteDiffs, so the quote table can box exactly which cell moved.
function cpBaselineIndex(array $baseline): array {
    $baseLines = is_array($baseline['lines'] ?? null) ? $baseline['lines'] : [];
    $byName = []; $byIdx = [];
    foreach ($baseLines as $i => $bl) {
        if (!is_array($bl)) continue;
        $byIdx[$i] = $bl;
        $key = strtolower(trim((string)($bl['name'] ?? '')));
        if ($key !== '' && !isset($byName[$key])) $byName[$key] = $bl;
    }
    return ['byName' => $byName, 'byIdx' => $byIdx];
}

// Render a quote-table cell. When the value changed from the baseline, box the
// new value (green) and show the old value struck-through beneath it, so the
// client sees exactly what moved (e.g. a box around "2,000" with "was 1,500").
function cpCell(string $display, bool $changed, string $was = ''): string {
    if (!$changed) return $display;
    return '<span class="cp-chg"><span class="cp-chg-now">' . $display . '</span>'
         . ($was !== '' ? '<span class="cp-chg-was">was ' . $was . '</span>' : '')
         . '</span>';
}
function cpFmtDate(string $d): string { $ts = strtotime($d); return $ts ? date('M j, Y', $ts) : htmlspecialchars($d); }
function cpEsc($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

// Absolute URL for an attached-invoice / image path (stored relative).
function cpAbsUrl(string $u): string {
    $u = trim($u);
    if ($u === '') return '';
    if (preg_match('#^https?://#i', $u)) return $u;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
    return $scheme . '://' . $host . '/' . ltrim($u, '/');
}

// Clean, scannable recent-payment card for the sidebar: product title, the
// payment amount with a deposit/balance tag, a muted order·date line, a
// paid-to-date progress bar, and a View-invoice link.
function cpMiniPayRow(array $pm): string {
    $tag = ($pm['type'] ?? '') === 'balance' ? 'Balance'
         : (($pm['type'] ?? '') === 'deposit' ? 'Deposit' : 'Payment');
    // Order ref + date on one muted line.
    $metaBits = [];
    if (($pm['ref'] ?? '') !== '' && ($pm['ref'] ?? '') !== ($pm['title'] ?? '')) $metaBits[] = cpEsc((string)$pm['ref']);
    if (($pm['date'] ?? '') !== '') $metaBits[] = cpEsc((string)$pm['date']);
    $meta = $metaBits ? '<div class="cp-rpx-meta">' . implode(' · ', $metaBits) . '</div>' : '';

    // Paid-to-date progress for the whole order (cumulative), plus remaining.
    $bar = '';
    $pbase  = (float)($pm['base'] ?? 0);
    $remain = (float)($pm['remaining'] ?? 0);
    if ($pbase > 0.009) {
        $paid    = max(0.0, $pbase - $remain);
        $paidPct = max(0, min(100, (int)round($paid / $pbase * 100)));
        $right   = $remain > 0.009
            ? '<span class="cp-rpx-remain">' . cpMoney($remain) . ' left</span>'
            : '<span class="cp-rpx-paidfull">Paid in full</span>';
        $bar = '<div class="cp-rpx-bar"><span class="cp-rpx-bar-fill" style="width:' . $paidPct . '%;"></span></div>'
             . '<div class="cp-rpx-barlabel"><span>' . $paidPct . '% paid</span>' . $right . '</div>';
    }

    $inv = ($pm['inv'] ?? '') !== ''
        ? '<a class="cp-rpx-invbtn" href="' . cpEsc(cpAbsUrl((string)$pm['inv'])) . '" target="_blank" rel="noopener">View invoice</a>'
        : '';

    // Lower status area (progress + invoice button), separated from the payment
    // header by a divider line.
    $lower = $bar . $inv;
    if ($lower !== '') $lower = '<div class="cp-rpx-div"></div>' . $lower;

    return '<div class="cp-rpx-row">'
         . '<div class="cp-rpx-title">' . cpEsc((string)$pm['title']) . '</div>'
         . '<div class="cp-rpx-amtline"><span class="cp-rpx-amt">' . cpMoney((float)$pm['amount']) . '</span>'
         . '<span class="cp-rpx-tag">' . $tag . '</span></div>'
         . $meta . $lower
         . '</div>';
}

// ════════════════════════════════════════════════════════════════════════════
// DASHBOARD RENDER
// ════════════════════════════════════════════════════════════════════════════

function dashboardContent(string $clientName, string $token, array $myOrders, array $shipments, array $wbById, array $wbTotals, array $waiting, array $preprod = []): string {
    // Pre-compute each order's stage, total, payment state once.
    $rows = [];
    foreach ($myOrders as $oid => $o) {
        $carrying = cpCarryingShipments($o, (string)$oid, $shipments);
        $stage    = cpComputeStage($o, $carrying);
        $total    = cpOrderTotal($o, $wbTotals);
        $pay      = cpOrderPayments($o, $total);
        // Product summary = workbook names on the order.
        $names = [];
        foreach (($o['entries'] ?? []) as $e) {
            $wid = (string)($e['workbookId'] ?? '');
            if ($wid !== '' && isset($wbById[$wid])) $names[$wbById[$wid]['name']] = true;
        }
        $rows[(string)$oid] = [
            'id' => (string)$oid, 'order' => $o, 'stage' => $stage, 'total' => $total,
            'pay' => $pay, 'products' => array_keys($names),
            'invoice' => (is_array($o['accountingInvoice'] ?? null) && !empty($o['accountingInvoice']['url'])) ? $o['accountingInvoice'] : null,
        ];
    }

    // Buckets.
    $ongoing = []; $upcoming = []; $delivered = [];
    foreach ($rows as $r) {
        $idx = (int)$r['stage']['idx'];
        if ($idx >= 5)      $delivered[] = $r;
        elseif ($idx >= 1)  $ongoing[]   = $r;
        else                $upcoming[]  = $r;
    }

    // KPIs + highlights.
    $onOrderCount = count($ongoing) + count($upcoming) + count($preprod);
    $soonTs = null; $soonLabel = '';
    foreach ($ongoing as $r) {
        if ($r['stage']['etaTs'] && ($soonTs === null || $r['stage']['etaTs'] < $soonTs)) { $soonTs = $r['stage']['etaTs']; $soonLabel = $r['stage']['eta']; }
    }
    $outstanding = 0.0;
    foreach ($rows as $r) { if ($r['invoice']) $outstanding += (float)$r['pay']['owed']; }

    // Last order placed (most recent across all this client's orders).
    $lastOrderTs = null; $lastOrderName = ''; $lastOrderDate = '';
    foreach ($rows as $r) {
        $ts = cpOrderPlacedTs($r['order']);
        if ($ts !== null && ($lastOrderTs === null || $ts > $lastOrderTs)) {
            $lastOrderTs = $ts;
            $lastOrderName = trim((string)($r['order']['name'] ?? '')) ?: ('Order #' . $r['id']);
            $lastOrderDate = date('M j, Y', $ts);
        }
    }

    // Recent payments — actual payment events recorded in the deposit ledger.
    $recent = [];
    foreach ($myOrders as $oid => $o) {
        if (empty($o['payments']) || !is_array($o['payments'])) continue;
        $orderRef = trim((string)($o['name'] ?? '')) ?: ('Order #' . $oid);
        // Friendlier title = product name(s) on the order; fall back to the ref.
        $pnames = [];
        foreach (($o['entries'] ?? []) as $e) {
            $wid = (string)($e['workbookId'] ?? '');
            if ($wid !== '' && isset($wbById[$wid])) $pnames[$wbById[$wid]['name']] = true;
        }
        $title  = $pnames ? implode(' · ', array_keys($pnames)) : $orderRef;
        $invUrl = (is_array($o['accountingInvoice'] ?? null) && !empty($o['accountingInvoice']['url'])) ? (string)$o['accountingInvoice']['url'] : '';
        // Order total + current balance, so each payment row can show "what % of
        // the order this was" and "what's still owed."
        $oBase = cpOrderTotal($o, $wbTotals);
        $oPay  = cpOrderPayments($o, $oBase);
        foreach ($o['payments'] as $p) {
            if (!is_array($p)) continue;
            $amt = (float)($p['amountUsd'] ?? 0);
            if ($amt <= 0) continue;
            $dt  = trim((string)($p['dateIso'] ?? $p['date'] ?? ''));
            $ts  = $dt !== '' ? strtotime($dt) : false;
            $recent[] = ['ts' => $ts !== false ? $ts : 0, 'amount' => $amt,
                         'title' => $title, 'ref' => $orderRef, 'inv' => $invUrl,
                         'type' => (string)($p['type'] ?? ''), 'date' => $ts !== false ? date('M j, Y', $ts) : '',
                         'base' => $oBase, 'remaining' => $oPay['owed'], 'paidTotal' => $oPay['paidTotal']];
        }
    }
    usort($recent, function ($a, $b) { return $b['ts'] <=> $a['ts']; });
    // Keep the 3 most recent visible + up to ~17 more behind the expand toggle.
    $recent = array_slice($recent, 0, 20);

    // ── Left nav (built from the sections that actually render) ──
    $nav = [['id' => 'cp-top', 'label' => 'Overview', 'icon' => 'home', 'count' => -1]];

    // ── Splash hero ──
    $waitN = count($waiting);
    $heroTiles = ''
        . cpHeroTile('box',    'On order',      (string)$onOrderCount, $onOrderCount === 1 ? 'active order' : 'active orders')
        . cpHeroTile('truck',  'Arriving soon', $soonLabel !== '' ? cpEsc($soonLabel) : '—', $soonLabel !== '' ? 'next ETA' : 'no ETA yet')
        . cpHeroTile('check',  'Last ordered',  $lastOrderDate !== '' ? cpEsc($lastOrderDate) : '—', $lastOrderName !== '' ? cpEsc($lastOrderName) : 'no orders yet')
        . cpHeroTile('dollar', 'Outstanding',   cpMoney($outstanding), 'across invoices');
    $heroBanner = $waitN > 0
        ? '<a class="cp-hero-alert" href="#sec-waiting">' . cpIcon('clock', 16, '#fff')
            . '<span><strong>' . $waitN . ' ' . ($waitN === 1 ? 'item needs' : 'items need') . ' your approval</strong> — review and approve</span>'
            . '<span class="cp-hero-alert-arrow">Review →</span></a>'
        : '';
    $hero = '<div class="cp-hero" id="cp-top">'
          . '<div class="cp-hero-glow"></div>'
          . '<div class="cp-hero-inner">'
          . '<div class="cp-hero-eyebrow">Your account</div>'
          . '<div class="cp-hero-title">Welcome' . ($clientName !== '' ? ', ' . cpEsc($clientName) : '') . '</div>'
          . '<div class="cp-hero-sub">Everything happening with your Market Sculpt orders — live, and always up to date.</div>'
          . $heroBanner
          . '<div class="cp-hero-tiles">' . $heroTiles . '</div>'
          . '</div></div>';

    $body = $hero;

    // ── Product Board ── compact, scrollable sidebar board of EVERY active
    // workbook for this client, grouped by pipeline stage (Unstaged → Receiving),
    // mirroring the operator pipeline. Fully-received (exited) workbooks drop off.
    $pbAside = '';
    $pbByStage = [];
    foreach ($wbById as $wid => $info) {
        if (!is_array($info)) continue;
        $det = is_array($info['detail'] ?? null) ? $info['detail'] : [];
        $stg = cpWbStage($det, (string)$wid, $myOrders, $shipments);
        if ($stg === null) continue;
        $eta = cpWbEtaLabel((string)$wid, $det, $stg, $myOrders, $shipments);
        $ship = ($stg === 'shipments' || $stg === 'receiving' || $stg === 'completed') ? cpWbPrimaryShipment((string)$wid, $myOrders, $shipments) : null;
        $pbByStage[$stg][] = ['wid' => (string)$wid, 'name' => (string)($info['name'] ?? 'Item'),
                              'eta' => $eta, 'total' => (float)($wbTotals[(string)$wid] ?? 0),
                              'shipId' => $ship['id'] ?? '', 'shipName' => $ship['name'] ?? ''];
    }
    $pbTotal = 0; foreach ($pbByStage as $arr) $pbTotal += count($arr);
    if ($pbTotal > 0) {
        $groups = '';
        foreach (cpPbStages() as $st) {
            $items = $pbByStage[$st['id']] ?? [];
            if (!$items) continue;
            $chips = '';
            foreach ($items as $it) {
                $etaS = !empty($it['eta']) ? '<span class="cp-pb-eta">' . cpEsc($it['eta']) . '</span>' : '';
                $chips .= '<div class="cp-pb-item">'
                        . '<span class="cp-pb-name">' . cpEsc($it['name']) . '</span>' . $etaS . '</div>';
            }
            $groups .= '<div class="cp-pb-group">'
                     . '<div class="cp-pb-ghd" style="color:' . $st['c'] . ';">'
                     . cpEsc($st['label'])
                     . '<span class="cp-pb-gcount">' . count($items) . '</span></div>'
                     . $chips . '</div>';
        }
        // Sidebar card header links to the full board section below.
        $pbAside = '<div class="cp-aside-card cp-pb-card">'
                 . '<a class="cp-aside-head cp-pb-launch" href="#sec-board">Product Board'
                 . '<span class="cp-pb-total">' . $pbTotal . '</span></a>'
                 . '<div class="cp-pb-scroll">' . $groups . '</div></div>';

        // ── Full board section (main column) — pipeline-style columns ──
        $boardCols = '';
        foreach (cpPbStages() as $st) {
            $items = $pbByStage[$st['id']] ?? [];
            if (!$items) continue;
            $cards = '';
            if ($st['id'] === 'shipments' || $st['id'] === 'receiving' || $st['id'] === 'completed') {
                // Group items that ride the SAME shipment under one sub-header
                // (shipment name + a single shared ETA) so it's clear they
                // travel together.
                $byShip = []; $order = [];
                foreach ($items as $it) {
                    $k = ($it['shipId'] ?? '') !== '' ? ('s:' . $it['shipId']) : ('w:' . $it['wid']);
                    if (!isset($byShip[$k])) { $byShip[$k] = []; $order[] = $k; }
                    $byShip[$k][] = $it;
                }
                foreach ($order as $k) {
                    $grp  = $byShip[$k];
                    $head = $grp[0];
                    $nm   = ($head['shipName'] ?? '') !== '' ? cpEsc($head['shipName']) : 'Shipment';
                    $etaS = !empty($head['eta']) ? '<span class="cp-bd-ship-eta">' . cpEsc($head['eta']) . '</span>' : '';
                    $inner = '';
                    foreach ($grp as $it) {
                        $inner .= '<div class="cp-bd-card"><div class="cp-bd-name">' . cpEsc($it['name']) . '</div></div>';
                    }
                    $cards .= '<div class="cp-bd-shipgrp"><div class="cp-bd-ship"><span class="cp-bd-ship-name">' . $nm . '</span>' . $etaS . '</div>' . $inner . '</div>';
                }
            } else {
                foreach ($items as $it) {
                    $etaHtml = !empty($it['eta'])
                        ? '<div class="cp-bd-eta">' . cpEsc($it['eta']) . '</div>'
                        : '';
                    $cards .= '<div class="cp-bd-card"><div class="cp-bd-name">' . cpEsc($it['name']) . '</div>' . $etaHtml . '</div>';
                }
            }
            $boardCols .= '<div class="cp-bd-col">'
                       . '<div class="cp-bd-colhd" style="border-top:3px solid ' . $st['c'] . ';">'
                       . '<span class="cp-bd-collbl" style="color:' . $st['c'] . ';">' . cpEsc($st['label']) . '</span>'
                       . '<span class="cp-bd-coln">' . count($items) . '</span></div>'
                       . '<div class="cp-bd-collist">' . $cards . '</div></div>';
        }
        $boardInner = '<div class="cp-sec-note">Every product you have with us, across every stage — scroll sideways to see the whole pipeline. ETAs appear once an item is in production, shipping, or receiving; finished items move to Completed (this year).</div>'
                    . '<div class="cp-bd-wrap">'
                    . '<button type="button" class="cp-bd-nav cp-bd-nav-l" aria-label="Scroll left" onclick="cpBdScroll(this,-1)">&lsaquo;</button>'
                    . '<div class="cp-bd-scroll">' . $boardCols . '</div>'
                    . '<button type="button" class="cp-bd-nav cp-bd-nav-r" aria-label="Scroll right" onclick="cpBdScroll(this,1)">&rsaquo;</button>'
                    . '</div>';
        $body .= cpSection('Product Board', 'box', $boardInner, $pbTotal, '#3730a3', '#e0e7ff', 'sec-board');
        $nav[] = ['id' => 'sec-board', 'label' => 'Product Board', 'icon' => 'box', 'count' => $pbTotal];
    }

    // ── Recent payments ── built as a compact SIDEBAR card (below the nav),
    // showing the 3 most recent with an expand toggle for the rest.
    $rpAside = '';
    if ($recent) {
        $vis = ''; $hid = '';
        foreach ($recent as $idx => $pm) {
            $row = cpMiniPayRow($pm);
            if ($idx < 3) $vis .= $row; else $hid .= $row;
        }
        $extra = count($recent) - 3;
        $more = $extra > 0
            ? '<div class="cp-rpx-hidden" id="cp-rpx-more" style="display:none;">' . $hid . '</div>'
              . '<button type="button" class="cp-rpx-toggle" id="cp-rpx-toggle" onclick="cpToggleRecent(this)" data-more="' . $extra . '">'
              . 'Show ' . $extra . ' more</button>'
            : '';
        $rpAside = '<div class="cp-aside-card"><div class="cp-aside-head">Recent payments</div>'
                 . '<div class="cp-rpx-list">' . $vis . '</div>' . $more . '</div>';
    }

    // ── Waiting on you ── (always shown; friendly empty state when nothing is pending)
    if ($waiting) {
        $cards = '';
        foreach ($waiting as $w) $cards .= cpWaitingCard($w, $token);
        $inner = '<div class="cp-sec-note">These are ready for your review. Take a look and approve — or tell us what to change.</div>' . $cards;
    } else {
        $inner = '<div class="cp-waiting-empty">'
            . '<div class="cp-waiting-empty-ico">' . cpIcon('check', 22, '#15803d') . '</div>'
            . '<div class="cp-waiting-empty-title">You\'re all caught up</div>'
            . '<div class="cp-waiting-empty-sub">Nothing is waiting on you right now. When something needs your review or approval, it\'ll show up here.</div>'
            . '</div>';
    }
    $body .= cpSection('Waiting on you', 'clock', $inner, ($waitN > 0 ? $waitN : -1), '#b45309', '#fef3c7', 'sec-waiting');
    $nav[] = ['id' => 'sec-waiting', 'label' => 'Waiting on you', 'icon' => 'clock', 'count' => ($waitN > 0 ? $waitN : -1)];

    // ── Pre-production (approved quotes being set up as orders) ──
    if ($preprod) {
        usort($preprod, function ($a, $b) { return strcmp((string)$b['approvedAt'], (string)$a['approvedAt']); });
        $ppCards = '';
        foreach ($preprod as $p) $ppCards .= cpPreprodCard($p);
        $body .= cpSection('Pre-production', 'box',
            '<div class="cp-sec-note">Approved and being set up — we\'re getting these ready for production.</div>' . $ppCards,
            count($preprod), '#3730a3', '#e0e7ff', 'sec-preprod');
        $nav[] = ['id' => 'sec-preprod', 'label' => 'Pre-production', 'icon' => 'box', 'count' => count($preprod)];
    }

    // ── Orders (Ongoing / Upcoming tabs) ──
    $ongoingHtml  = $ongoing  ? implode('', array_map('cpOrderCard', $ongoing))   : cpEmptyRow('No active orders right now.');
    $upcomingHtml = $upcoming ? implode('', array_map('cpOrderCard', $upcoming))  : cpEmptyRow('Nothing queued up at the moment.');
    $delHtml = $delivered ? ('<details class="cp-collapse" style="margin:14px 0 0;"><summary>Delivered <span class="cp-tab-n">' . count($delivered) . '</span></summary><div style="margin-top:14px;">' . implode('', array_map('cpOrderCard', $delivered)) . '</div></details>') : '';
    $tabs = '<div class="cp-tabs">'
          . '<button class="cp-tab is-active" data-tab="ongoing" onclick="cpTab(this,\'ongoing\')">Ongoing <span class="cp-tab-n">' . count($ongoing) . '</span></button>'
          . '<button class="cp-tab" data-tab="upcoming" onclick="cpTab(this,\'upcoming\')">Upcoming <span class="cp-tab-n">' . count($upcoming) . '</span></button>'
          . '</div>'
          . '<div class="cp-tabpane" data-pane="ongoing">' . $ongoingHtml . '</div>'
          . '<div class="cp-tabpane" data-pane="upcoming" style="display:none;">' . $upcomingHtml . '</div>'
          . $delHtml;
    $body .= cpSection('Your orders', 'box', $tabs, count($ongoing) + count($upcoming), '', '', 'sec-orders');
    $nav[] = ['id' => 'sec-orders', 'label' => 'Your orders', 'icon' => 'box', 'count' => count($ongoing) + count($upcoming)];

    // ── Payments (orders with an attached invoice OR recorded payment activity) ──
    // Don't gate purely on an uploaded invoice file — an order the operator has
    // been taking deposit/balance payments against (ledger entries) belongs here
    // too, even if no PDF was attached. The row omits the View-invoice button
    // when there's no file.
    $payRows = array_values(array_filter($rows, function ($r) {
        if ($r['invoice']) return true;
        $p = $r['pay'] ?? [];
        return ((float)($p['paidTotal'] ?? 0) > 0.009) || ((float)($p['owed'] ?? 0) > 0.009);
    }));
    if ($payRows) {
        usort($payRows, function ($a, $b) { return ($b['pay']['owed'] <=> $a['pay']['owed']); });
        $due = ''; $paid = '';
        foreach ($payRows as $r) {
            // The final payment comes due on the expected delivery date — surface it.
            $r['deliveryEta'] = cpOrderDeliveryEta($r['order'], $r['stage'], $wbById);
            if ($r['pay']['status'] === 'paid') $paid .= cpPaymentRow($r);
            else                                 $due  .= cpPaymentRow($r);
        }
        $payInner = '';
        if ($due !== '')  $payInner .= '<div class="cp-pay-group-label">Upcoming</div>' . $due;
        if ($paid !== '') $payInner .= '<div class="cp-pay-group-label" style="margin-top:14px;">Paid</div>' . $paid;
        $body .= cpSection('Payments', 'dollar',
            '<div class="cp-sec-note">Your deposit and partial payments as we record them, plus the final balance — due on the expected delivery date.</div>' . $payInner,
            count($payRows), '', '', 'sec-payments');
        $nav[] = ['id' => 'sec-payments', 'label' => 'Payments', 'icon' => 'dollar', 'count' => -1];
    }

    // Empty state (no orders, nothing waiting, nothing in setup).
    if (!$rows && !$waiting && !$preprod) {
        $body .= '<div class="cp-card"><div class="cp-card-body" style="text-align:center;padding:52px 24px;">'
               . '<div style="font-size:18px;font-weight:800;color:var(--text);margin:4px 0 8px;">Nothing to show just yet</div>'
               . '<div style="font-size:14px;color:var(--text-muted);max-width:420px;margin:0 auto;line-height:1.6;">Your orders, approvals and invoices will appear here as we get going. Your Market Sculpt rep will be in touch.</div>'
               . '</div></div>';
    }

    // ── Assemble the nav + main shell ──
    $navHtml = '';
    foreach ($nav as $n) {
        $cnt = ($n['count'] >= 0) ? '<span class="cp-navcount">' . $n['count'] . '</span>' : '';
        $navHtml .= '<a class="cp-navlink" href="#' . $n['id'] . '" data-target="' . $n['id'] . '">'
                  . '<span class="cp-navlabel">' . cpEsc($n['label']) . '</span>' . $cnt . '</a>';
    }
    $shell = '<div class="cp-shell">'
           . '<aside class="cp-nav"><nav class="cp-nav-sticky">' . $navHtml . '</nav></aside>'
           . '<main class="cp-main">' . $body . '</main>'
           . '</div>';
    $body = $shell;

    $script = '<script>'
            . 'var CP_TOKEN=' . json_encode($token) . ';'
            . 'function cpTab(btn,name){'
            . 'document.querySelectorAll(".cp-tab").forEach(function(b){b.classList.toggle("is-active",b===btn);});'
            . 'document.querySelectorAll(".cp-tabpane").forEach(function(p){p.style.display=(p.getAttribute("data-pane")===name)?"":"none";});}'
            . 'function cpToggleChanges(id){var el=document.getElementById(id);if(el)el.style.display=(el.style.display==="none"||!el.style.display)?"block":"none";}'
            . 'function cpToggleRecent(btn){var m=document.getElementById("cp-rpx-more");if(!m)return;'
            . 'var open=m.style.display!=="none"&&m.style.display!=="";m.style.display=open?"none":"block";'
            . 'btn.textContent=open?("Show "+btn.getAttribute("data-more")+" more"):"Show less";}'
            . 'function cpApprove(wb,btn){if(!confirm("Approve this quote? We\'ll start preparing your order."))return;'
            . 'btn.disabled=true;btn.textContent="Approving…";'
            . 'fetch("api.php?action=portal_approve_quote",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({wb:wb,t:CP_TOKEN})})'
            . '.then(function(r){return r.json();}).then(function(j){'
            . 'if(j&&j.success){location.reload();}'
            . 'else{btn.disabled=false;btn.innerHTML=btn.getAttribute("data-label")||"Approve";alert((j&&j.error)||"Could not approve. Please try again.");}})'
            . '.catch(function(){btn.disabled=false;btn.innerHTML=btn.getAttribute("data-label")||"Approve";alert("Network error — please try again.");});}'
            . 'function cpSubmitChanges(wb,btn){var box=document.getElementById("cp-chg-"+wb);var note=(box?box.value:"").trim();'
            . 'if(!note){alert("Please describe the change you need.");return;}btn.disabled=true;btn.textContent="Sending…";'
            . 'fetch("api.php?action=portal_request_changes",{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({wb:wb,t:CP_TOKEN,note:note})})'
            . '.then(function(r){return r.json();}).then(function(j){var wrap=document.getElementById("cp-chgwrap-"+wb);'
            . 'if(j&&j.success){if(wrap)wrap.innerHTML="<div class=\\"cp-chg-ok\\">Thanks — we\'ve got your change request and will be in touch.</div>";}'
            . 'else{btn.disabled=false;btn.textContent="Send change request";alert((j&&j.error)||"Could not send. Please try again.");}})'
            . '.catch(function(){btn.disabled=false;btn.textContent="Send change request";alert("Network error — please try again.");});}'
            // Scrollspy: highlight the nav link for the section in view.
            . '(function(){var links=[].slice.call(document.querySelectorAll(".cp-navlink"));if(!links.length||!("IntersectionObserver" in window))return;'
            . 'var map={};links.forEach(function(a){map[a.getAttribute("data-target")]=a;});'
            . 'function setActive(id){links.forEach(function(a){a.classList.toggle("is-active",a.getAttribute("data-target")===id);});}'
            . 'var secs=[].slice.call(document.querySelectorAll(".cp-anchor, #cp-top"));'
            . 'var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting&&map[e.target.id])setActive(e.target.id);});},{rootMargin:"-80px 0px -65% 0px",threshold:0});'
            . 'secs.forEach(function(s){if(s.id)io.observe(s);});'
            . 'links.forEach(function(a){a.addEventListener("click",function(){setActive(a.getAttribute("data-target"));});});})();'
            // Product Board horizontal-scroll indicators (fade + chevrons).
            . 'function cpBdScroll(btn,dir){var w=btn.closest(".cp-bd-wrap");if(!w)return;var sc=w.querySelector(".cp-bd-scroll");if(!sc)return;sc.scrollBy({left:dir*Math.max(240,sc.clientWidth*0.8),behavior:"smooth"});}'
            . '(function(){var wraps=[].slice.call(document.querySelectorAll(".cp-bd-wrap"));wraps.forEach(function(w){var sc=w.querySelector(".cp-bd-scroll");if(!sc)return;'
            . 'function upd(){var max=sc.scrollWidth-sc.clientWidth;w.classList.toggle("has-left",sc.scrollLeft>4);w.classList.toggle("has-right",sc.scrollLeft<max-4);}'
            . 'sc.addEventListener("scroll",upd,{passive:true});window.addEventListener("resize",upd);upd();});})();'
            . '</script>';

    return $body . $script;
}

// ── KPI tile ──
function cpKpi(string $label, string $value, string $sub, string $icon, bool $hot = false): string {
    return '<div class="kpi' . ($hot ? ' is-hot' : '') . '">'
         . '<div class="kpi-top"><span class="kpi-label">' . cpEsc($label) . '</span></div>'
         . '<div class="kpi-value">' . $value . '</div>'
         . '<div class="kpi-sub">' . cpEsc($sub) . '</div></div>';
}

// ── Hero highlight tile (glassy, sits on the splash gradient) ──
function cpHeroTile(string $icon, string $label, string $value, string $sub): string {
    return '<div class="cp-htile">'
         . '<div class="cp-htile-label">' . cpEsc($label) . '</div>'
         . '<div class="cp-htile-value">' . $value . '</div>'
         . '<div class="cp-htile-sub">' . $sub . '</div></div>';
}

// ── Section wrapper (icon-chip header + optional count + anchor id) ──
function cpSection(string $title, string $icon, string $inner, int $count = -1, string $cfg = '', string $cbg = '', string $id = ''): string {
    $badge = '';
    if ($count >= 0) {
        $style = ($cfg && $cbg) ? "background:$cbg;color:$cfg;" : 'background:var(--surface2);color:var(--text-muted);';
        $badge = '<span class="cp-sec-count" style="' . $style . '">' . $count . '</span>';
    }
    $idAttr = $id !== '' ? ' id="' . cpEsc($id) . '"' : '';
    return '<div class="cp-card cp-anchor"' . $idAttr . '><div class="cp-sec-head">'
         . '<span class="cp-sec-title">' . cpEsc($title) . '</span>' . $badge
         . '</div><div class="cp-card-body">' . $inner . '</div></div>';
}

function cpEmptyRow(string $msg): string {
    return '<div class="cp-emptyrow">' . cpEsc($msg) . '</div>';
}

// ── Order card: status pill + products + ETA + progress rail + invoice ──
function cpOrderCard(array $r): string {
    $o     = $r['order'];
    $stage = $r['stage'];
    $idx   = (int)$stage['idx'];
    $label = CP_STEPS[$idx];
    $done  = $idx >= 5;
    // Title = product/workbook name(s); the order number is the subtext.
    $orderRef = trim((string)($o['name'] ?? '')) ?: ('Order #' . $r['id']);
    $title    = $r['products'] ? implode(' · ', $r['products']) : $orderRef;
    $subRef   = ($r['products'] && $title !== $orderRef) ? $orderRef : '';

    $badgeCfg = $done ? ['#166534', '#dcfce7'] : ($idx === 0 ? ['#3730a3', '#e0e7ff'] : ['#9a3412', '#ffedd5']);
    $badge = '<span class="cp-pill" style="color:' . $badgeCfg[0] . ';background:' . $badgeCfg[1] . ';">' . cpEsc($label) . '</span>';

    if ($done && $stage['deliveredOn'] !== '')            $sub = 'Delivered ' . cpEsc($stage['deliveredOn']);
    elseif ($idx >= 2 && $idx < 5 && $stage['eta'] !== '') $sub = 'Estimated arrival · ' . cpEsc($stage['eta']);
    elseif ($idx === 1)                                    $sub = 'In production now';
    elseif ($idx === 0)                                    $sub = 'Order placed & confirmed';
    else                                                   $sub = 'On its way';

    // 6-dot progress rail.
    $dots = '';
    for ($i = 0; $i < 6; $i++) {
        $state = $i < $idx ? 'done' : ($i === $idx ? 'current' : 'todo');
        $line  = $i < 5 ? '<span class="cp-dot-line ' . ($i < $idx ? 'is-filled' : '') . '"></span>' : '';
        $dots .= '<span class="cp-dot cp-dot-' . $state . '"></span>' . $line;
    }

    // Milestone dates under the rail (Ordered / Shipped / Delivered).
    $orderedDate = cpOrderPlacedDate($o);
    $shippedDate = (string)($stage['shippedOn'] ?? '');
    if ($done) {
        $deliveredDate = $stage['deliveredOn'] !== '' ? $stage['deliveredOn'] : '';
    } elseif ($stage['eta'] !== '') {
        $deliveredDate = 'Est. ' . $stage['eta'];
    } else {
        $deliveredDate = '';
    }
    $railLabels = '<div class="cp-rail-labels">'
        . '<span>Ordered' . ($orderedDate !== '' ? '<span class="cp-rl-d">' . cpEsc($orderedDate) . '</span>' : '') . '</span>'
        . '<span>Shipped'  . ($shippedDate !== '' ? '<span class="cp-rl-d">' . cpEsc($shippedDate) . '</span>' : '') . '</span>'
        . '<span>Delivered' . ($deliveredDate !== '' ? '<span class="cp-rl-d">' . cpEsc($deliveredDate) . '</span>' : '') . '</span>'
        . '</div>';

    // Facts row.
    $facts = '';
    if ($r['total'] > 0)  $facts .= cpFact('Order total', cpMoney($r['total']));
    if (!empty($o['invoiceNumber'])) $facts .= cpFact('Invoice', cpEsc($o['invoiceNumber']));
    if ($idx >= 2 && $idx < 5 && $stage['eta'] !== '') $facts .= cpFact('Est. arrival', cpEsc($stage['eta']));
    $invBtn = '';
    if ($r['invoice']) {
        $invBtn = '<a class="cp-linkbtn" href="' . cpEsc(cpAbsUrl((string)$r['invoice']['url'])) . '" target="_blank" rel="noopener">' . cpIcon('file', 13, 'currentColor') . ' View invoice</a>';
    }

    return '<div class="cp-order">'
         . '<div class="cp-order-top"><div class="cp-order-name">' . cpEsc($title) . '</div>' . $badge . '</div>'
         . ($subRef !== '' ? '<div class="cp-order-prod">' . cpEsc($subRef) . '</div>' : '')
         . '<div class="cp-order-sub">' . $sub . '</div>'
         . '<div class="cp-bar"><div class="cp-bar-fill" style="width:' . ($done ? 100 : round(($idx / 5) * 100)) . '%;"></div></div>'
         . '<div class="cp-rail">' . $dots . '</div>'
         . $railLabels
         . (($facts || $invBtn) ? '<div class="cp-order-foot">' . ($facts ? '<div class="cp-facts">' . $facts . '</div>' : '<span></span>') . $invBtn . '</div>' : '')
         . '</div>';
}

function cpFact(string $label, string $value): string {
    return '<div class="cp-fact"><span class="cp-fact-l">' . cpEsc($label) . '</span><span class="cp-fact-v">' . $value . '</span></div>';
}

// ── Waiting-on-you approval card (the detailed "what you're approving" view) ──
function cpWaitingCard(array $w, string $token): string {
    $name  = cpEsc($w['name']);
    $hasChange = !empty($w['change']) && !empty($w['change']['note']);
    // Revised = operator re-sent it after our change request (and nothing new is pending).
    $isRevised = !$hasChange && trim((string)($w['revised'] ?? '')) !== '';
    $revisedStr = $isRevised ? cpFmtDate((string)$w['revised']) : '';

    // Image thumbnails.
    $imgs = '';
    foreach (array_slice($w['images'], 0, 4) as $u) {
        $abs = cpAbsUrl((string)$u);
        if ($abs !== '') $imgs .= '<img class="cp-wimg" src="' . cpEsc($abs) . '" alt="" loading="lazy" />';
    }
    if ($imgs !== '') $imgs = '<div class="cp-wimgs">' . $imgs . '</div>';

    // Line-item breakdown (what exactly they're approving). When this quote was
    // revised, box any cell that changed from the baseline so the client can see
    // the new numbers at a glance (not just in the "what changed" summary).
    $baseIdx = ($isRevised && is_array($w['baseline'] ?? null)) ? cpBaselineIndex($w['baseline']) : null;
    $linesHtml = '';
    if ($w['lines']) {
        $rows = '';
        foreach ($w['lines'] as $i => $l) {
            if (!is_array($l)) continue;
            $ln   = cpEsc($l['name'] ?? '');
            $qty  = (float)($l['qty'] ?? 0);
            $unit = (float)($l['saleUnit'] ?? 0);
            $lt   = (float)($l['lineTotal'] ?? 0);
            $qtyStr = $qty > 0 ? number_format($qty) : '—';
            // Match this line against the baseline (name first, then position).
            $bl = null;
            if ($baseIdx) {
                $k = strtolower(trim((string)($l['name'] ?? '')));
                $bl = ($k !== '' && isset($baseIdx['byName'][$k])) ? $baseIdx['byName'][$k] : ($baseIdx['byIdx'][$i] ?? null);
            }
            $qCh = is_array($bl) && abs($qty  - (float)($bl['qty'] ?? 0))       > 0.0001;
            $uCh = is_array($bl) && abs($unit - (float)($bl['saleUnit'] ?? 0))  > 0.0001;
            $tCh = is_array($bl) && abs($lt   - (float)($bl['lineTotal'] ?? 0)) > 0.01;
            $qWas = is_array($bl) ? ((float)($bl['qty'] ?? 0) > 0 ? number_format((float)$bl['qty']) : '—') : '';
            $uWas = is_array($bl) ? ((float)($bl['saleUnit'] ?? 0) > 0 ? cpMoney((float)$bl['saleUnit']) : '—') : '';
            $tWas = is_array($bl) ? ((float)($bl['lineTotal'] ?? 0) > 0 ? cpMoney((float)$bl['lineTotal']) : '—') : '';
            $rows .= '<tr><td>' . ($ln !== '' ? $ln : '—') . '</td>'
                   . '<td class="cp-num">' . cpCell($qtyStr, $qCh, $qWas) . '</td>'
                   . '<td class="cp-num">' . cpCell(($unit > 0 ? cpMoney($unit) : '—'), $uCh, $uWas) . '</td>'
                   . '<td class="cp-num">' . cpCell(($lt > 0 ? cpMoney($lt) : '—'), $tCh, $tWas) . '</td></tr>';
        }
        if ($rows !== '') {
            $linesHtml = '<table class="cp-qtable"><thead><tr><th>Item</th><th class="cp-num">Qty</th><th class="cp-num">Unit</th><th class="cp-num">Total</th></tr></thead><tbody>'
                       . $rows . '</tbody></table>';
        }
    }
    $totalHtml = $w['total'] > 0
        ? '<div class="cp-wtotal"><span>Quote total</span><strong>' . cpMoney((float)$w['total']) . '</strong></div>'
        : '';

    $msg = $w['message'] !== '' ? '<div class="cp-wmsg">' . cpEsc($w['message']) . '</div>' : '';

    // Actions — the client approves (or requests changes) right here. Auth is the
    // portal session (CP_TOKEN), so this works whether or not an email
    // approvalToken was ever minted.
    $wid = cpEsc($w['wbId']);
    // Approve + Request changes are ALWAYS available — even while a change
    // request is already in progress the client may need to send another one.
    $changeLabel = $hasChange ? 'Request another change' : 'Request changes';
    $actions = '';
    if ($hasChange) {
        $actions .= '<div class="cp-chg-ok" style="margin-top:14px;">You asked us for changes — we\'re on it and will follow up. You can still approve below, or send another change if something\'s different.</div>';
    }
    $actions .= '<div class="cp-wactions">'
             . '<button type="button" class="cp-btn-approve" data-label="Approve this quote" onclick="cpApprove(\'' . $wid . '\',this)">' . cpIcon('check', 14, 'currentColor') . ' Approve this quote</button>'
             . '<button type="button" class="cp-btn-ghost" onclick="cpToggleChanges(\'cp-chgwrap-' . $wid . '\')">' . $changeLabel . '</button>'
             . '</div>'
             . '<div class="cp-chgwrap" id="cp-chgwrap-' . $wid . '" style="display:none;">'
             . '<textarea class="cp-chg-box" id="cp-chg-' . $wid . '" rows="3" placeholder="Tell us what to change (sizing, colors, quantities, price…)"></textarea>'
             . '<button type="button" class="cp-btn-send" onclick="cpSubmitChanges(\'' . $wid . '\',this)">Send change request</button>'
             . '</div>';

    $pill = $isRevised
        ? '<span class="cp-pill" style="color:#166534;background:#dcfce7;">Updated</span>'
        : '<span class="cp-pill" style="color:#9a3412;background:#fef3c7;">Awaiting approval</span>';
    $revisedBanner = $isRevised
        ? '<div class="cp-updated">' . cpIcon('check', 15, '#166534')
            . '<span><strong>We\'ve updated this quote based on your request.</strong> Please review the details below and approve when you\'re happy'
            . ($revisedStr !== '' ? ' · updated ' . cpEsc($revisedStr) : '') . '.</span></div>'
        : '';

    // "What changed" box — from→to for anything the operator revised.
    $diffBox = '';
    if ($isRevised && is_array($w['baseline'] ?? null)) {
        $diffs = cpQuoteDiffs($w['lines'], $w['baseline']);
        $bTot  = (float)($w['baseline']['total'] ?? 0);
        $cTot  = (float)($w['total'] ?? 0);
        if (abs($cTot - $bTot) > 0.01) $diffs[] = ['label' => 'Quote total', 'from' => cpMoney($bTot), 'to' => cpMoney($cTot)];
        if ($diffs) {
            $rows = '';
            foreach ($diffs as $df) {
                $rows .= '<div class="cp-diff-row"><span class="cp-diff-label">' . cpEsc($df['label']) . '</span>'
                       . '<span class="cp-diff-val"><span class="cp-diff-from">' . cpEsc($df['from']) . '</span>'
                       . '<span class="cp-diff-arrow">→</span><span class="cp-diff-to">' . cpEsc($df['to']) . '</span></span></div>';
            }
            $diffBox = '<div class="cp-diff"><div class="cp-diff-h">' . cpIcon('check', 13, '#166534') . ' What changed since you asked</div>' . $rows . '</div>';
        }
    }

    return '<div class="cp-waiting' . ($isRevised ? ' is-updated' : '') . '">'
         . '<div class="cp-order-top"><div class="cp-order-name">' . $name . '</div>' . $pill . '</div>'
         . $revisedBanner . $diffBox . $msg . $imgs . $linesHtml . $totalHtml . $actions
         . '</div>';
}

// ── Payment row ── shows exactly what the operator has recorded in Client
// Payment Tracking: total invoiced, paid-to-date (deposit + balance), balance.
function cpPaymentRow(array $r): string {
    $o    = $r['order'];
    $pay  = $r['pay'];
    $orderRef = trim((string)($o['name'] ?? '')) ?: ('Order #' . $r['id']);
    $title    = $r['products'] ? implode(' · ', $r['products']) : $orderRef;
    $subRef   = ($r['products'] && $title !== $orderRef) ? $orderRef : '';
    $hasAmount = (float)$pay['base'] > 0.009;

    switch ($pay['status']) {
        case 'paid':    $statusCfg = ['Paid',    '#166534', '#dcfce7']; break;
        case 'partial': $statusCfg = ['Partial', '#9a3412', '#ffedd5']; break;
        case 'pending': $statusCfg = ['Awaiting amount', '#6b7494', '#eef1f8']; break;
        default:        $statusCfg = ['Due',     '#b91c1c', '#fee2e2'];
    }
    $pill = '<span class="cp-pill" style="color:' . $statusCfg[1] . ';background:' . $statusCfg[2] . ';">' . $statusCfg[0] . '</span>';

    $facts = '';
    if ($hasAmount) {
        $facts .= cpFact('Invoice total', cpMoney((float)$pay['base']));
        $facts .= cpFact('Paid to date', cpMoney((float)$pay['paidTotal']));
        if ((float)$pay['owed'] > 0.009) {
            $eta = trim((string)($r['deliveryEta'] ?? ''));
            $when = $eta !== '' ? ' · due ~' . cpEsc($eta) : ' · due on delivery';
            $facts .= '<div class="cp-fact"><span class="cp-fact-l">Final payment</span>'
                    . '<span class="cp-fact-v">' . cpMoney((float)$pay['owed']) . '<span class="cp-fact-when">' . $when . '</span></span></div>';
        }
    } else {
        // Invoice attached but no dollar figure captured yet — don't imply $0/paid.
        $facts .= '<div class="cp-fact"><span class="cp-fact-l">Amount</span><span class="cp-fact-v" style="font-weight:600;color:var(--text-muted);">To be confirmed</span></div>';
        if ((float)$pay['paidTotal'] > 0.009) $facts .= cpFact('Paid to date', cpMoney((float)$pay['paidTotal']));
    }

    $invBtn = '';
    if ($r['invoice']) {
        $up = !empty($r['invoice']['uploadedAt']) ? ' · issued ' . cpFmtDate((string)$r['invoice']['uploadedAt']) : '';
        $invBtn = '<a class="cp-linkbtn" href="' . cpEsc(cpAbsUrl((string)$r['invoice']['url'])) . '" target="_blank" rel="noopener">' . cpIcon('file', 13, 'currentColor') . ' View invoice</a><span class="cp-pay-issued">' . cpEsc($up) . '</span>';
    }

    return '<div class="cp-payrow">'
         . '<div class="cp-order-top"><div class="cp-order-name" style="font-size:15px;">' . cpEsc($title) . '</div>' . $pill . '</div>'
         . ($subRef !== '' ? '<div class="cp-order-prod" style="margin-top:2px;">' . cpEsc($subRef) . '</div>' : '')
         . '<div class="cp-order-foot"><div class="cp-facts">' . $facts . '</div>' . $invBtn . '</div>'
         . '</div>';
}

// ── Pre-production card: an approved quote being set up as an order ──
function cpPreprodCard(array $p): string {
    $name    = cpEsc($p['name']);
    $total   = (float)($p['total'] ?? 0);
    $appd    = trim((string)($p['approvedAt'] ?? ''));
    $appdStr = $appd !== '' ? cpFmtDate($appd) : '';

    // A 2-dot mini rail: Approved ✓ → Setting up (current).
    $rail = '<div class="cp-rail" style="max-width:260px;">'
          . '<span class="cp-dot cp-dot-done"></span>'
          . '<span class="cp-dot-line is-filled"></span>'
          . '<span class="cp-dot cp-dot-current"></span>'
          . '</div>'
          . '<div class="cp-rail-labels" style="max-width:260px;"><span>Approved</span><span>Setting up</span></div>';

    $facts = '';
    if ($total > 0)       $facts .= cpFact('Order total', cpMoney($total));
    if ($appdStr !== '')  $facts .= cpFact('Approved', $appdStr);

    return '<div class="cp-order">'
         . '<div class="cp-order-top"><div class="cp-order-name">' . $name . '</div>'
         . '<span class="cp-pill" style="color:#3730a3;background:#e0e7ff;">Approved</span></div>'
         . '<div class="cp-order-sub">Approved — we\'re preparing your order</div>'
         . $rail
         . ($facts ? '<div class="cp-order-foot"><div class="cp-facts">' . $facts . '</div></div>' : '')
         . '</div>';
}

// ── Inline icon set (stroke SVG, currentColor-ish via stroke arg) ──
function cpIcon(string $name, int $size = 16, string $color = 'currentColor'): string {
    $paths = [
        'box'    => '<path d="M21 8V7l-9-5-9 5v10l9 5 9-5v-1"/><path d="M3.3 7 12 12l8.7-5"/><path d="M12 22V12"/>',
        'truck'  => '<rect x="1" y="3" width="15" height="13"/><path d="M16 8h4l3 3v5h-7V8z"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/>',
        'clock'  => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'dollar' => '<line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"/>',
        'file'   => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
        'check'  => '<polyline points="20 6 9 17 4 12"/>',
        'lock'   => '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'home'   => '<path d="M3 9.5 12 3l9 6.5"/><path d="M5 10v10h14V10"/><path d="M9 20v-6h6v6"/>',
    ];
    // Icons removed from the customer portal — text-forward, no glyphs.
    return '';
}

// ════════════════════════════════════════════════════════════════════════════
// GATE PAGES
// ════════════════════════════════════════════════════════════════════════════

function pinContent(string $token, string $clientName, string $error): string {
    $err = $error !== ''
        ? "<div style='margin:0 0 16px;padding:11px 14px;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;color:#b91c1c;font-size:13px;line-height:1.5;'>" . cpEsc($error) . "</div>"
        : '';
    $who = $clientName !== '' ? cpEsc($clientName) . ', ' : '';
    return '<div class="cp-card" style="max-width:440px;margin:32px auto;"><div class="cp-card-body">'
         . '<h1 style="font-size:20px;font-weight:800;color:var(--text);margin:0 0 6px;">Enter your access PIN</h1>'
         . "<p style='font-size:14px;color:var(--text-muted);margin:0 0 18px;line-height:1.6;'>{$who}we emailed a 6-digit PIN to open your portal. Enter it below to continue.</p>"
         . $err
         . '<form method="POST" action="?t=' . urlencode($token) . '">'
         . '<input type="text" name="pin" inputmode="numeric" autocomplete="one-time-code" maxlength="6" pattern="[0-9]*" placeholder="••••••" autofocus '
         . 'style="width:100%;text-align:center;font-size:28px;letter-spacing:12px;padding:14px 10px;border:1px solid var(--border);border-radius:10px;font-family:inherit;color:var(--text);outline:none;box-sizing:border-box;" />'
         . '<label style="display:flex;align-items:center;gap:8px;margin:14px 2px 0;font-size:13px;color:var(--text-muted);cursor:pointer;">'
         . '<input type="checkbox" name="remember" value="1" checked style="width:16px;height:16px;accent-color:var(--accent);" /> Keep me signed in on this device</label>'
         . '<button type="submit" style="width:100%;margin-top:16px;background:var(--accent);color:#fff;border:none;border-radius:8px;font-size:15px;font-weight:700;padding:13px;cursor:pointer;font-family:inherit;">Open portal</button>'
         . '</form>'
         . '<p style="margin:16px 0 0;font-size:12px;color:var(--text-muted);text-align:center;line-height:1.6;">Didn\'t get a PIN? Contact your Market Sculpt representative.</p>'
         . '</div></div>';
}

function errorContent(string $msg): string {
    return '<div class="cp-card"><div class="cp-card-body" style="text-align:center;padding:60px 24px;">'
         . '<div class="cp-empty-icon" style="background:#fef2f2;">'
         . '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>'
         . '</div>'
         . '<h1 style="font-size:22px;font-weight:800;color:var(--text);margin:6px 0 10px;">We couldn\'t open this</h1>'
         . '<p style="font-size:15px;color:var(--text-muted);max-width:420px;margin:0 auto;line-height:1.6;">' . cpEsc($msg) . '</p>'
         . '</div></div>';
}

// ════════════════════════════════════════════════════════════════════════════
// PAGE SHELL (operator-app light theme)
// ════════════════════════════════════════════════════════════════════════════

function portalPage(string $title, string $content, string $subLabel = 'Client Portal'): void {
    global $token;
    $logout = (isset($token) && preg_match('/^[a-f0-9]{64}$/', (string)$token))
        ? '<a class="ms-logout" href="?t=' . urlencode((string)$token) . '&logout=1">Sign out</a>' : '';
    $css = <<<CSS
:root{--bg:#f0f2f8;--surface:#ffffff;--surface2:#f5f7ff;--border:#e4e7f0;--text:#1a1d2e;--text-muted:#6b7494;--accent:#4F46E5;--accent-soft:#eef2ff;--success:#15803D;--radius:14px;--radius-sm:10px;--shadow:0 1px 3px rgba(17,24,39,.06),0 1px 2px rgba(17,24,39,.04);}
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0;}
body{font-family:Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:var(--bg);color:var(--text);min-height:100vh;display:flex;flex-direction:column;-webkit-font-smoothing:antialiased;}
.ms-topwrap{position:sticky;top:0;z-index:60;}
.ms-header{background:var(--surface);border-bottom:1px solid var(--border);padding:0 28px;display:flex;align-items:center;height:64px;gap:14px;}
.ms-logo-img{height:34px;width:auto;display:block;}
.ms-logo-sub{font-size:11px;font-weight:600;color:var(--text-muted);letter-spacing:0.04em;text-transform:uppercase;padding-left:14px;border-left:1px solid var(--border);}
.ms-logout{margin-left:auto;font-size:12.5px;font-weight:600;color:var(--text-muted);text-decoration:none;}
.ms-logout:hover{color:var(--accent);}
.ms-bar{height:3px;background:var(--accent);}
.ms-wrap{max-width:1440px;width:100%;margin:0 auto;padding:24px 32px 72px;flex:1 0 auto;}
/* Shell: left nav + main */
.cp-shell{display:grid;grid-template-columns:300px minmax(0,1fr);gap:30px;align-items:start;}
.cp-nav{position:sticky;top:84px;}
.cp-nav-sticky{display:flex;flex-direction:column;gap:3px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);padding:8px;}
/* Recent-payments sidebar card (sits below the nav, same width). */
.cp-aside-card{margin-top:14px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);padding:12px 12px 11px;}
.cp-aside-head{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--text-muted);padding:1px 2px 8px;display:flex;align-items:center;}
/* Product Board — scrollable per-client pipeline in the sidebar */
.cp-pb-card{}
.cp-pb-total{margin-left:auto;font-size:11px;font-weight:800;color:#fff;background:var(--accent);border-radius:999px;padding:1px 8px;letter-spacing:0;}
.cp-pb-scroll{max-height:360px;overflow-y:auto;margin:0 -4px;padding:0 4px;}
.cp-pb-group{margin-bottom:10px;}
.cp-pb-group:last-child{margin-bottom:0;}
.cp-pb-ghd{display:flex;align-items:center;gap:6px;font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.03em;margin-bottom:4px;}
.cp-pb-gcount{margin-left:auto;font-size:10.5px;font-weight:800;color:var(--text-muted);}
.cp-pb-item{display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px;padding:6px 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface2);margin-bottom:4px;}
.cp-pb-item:last-child{margin-bottom:0;}
.cp-pb-name{flex:1;min-width:0;font-size:12.5px;font-weight:600;color:var(--text);line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.cp-pb-eta{flex-basis:100%;margin-top:1px;font-size:11px;font-weight:700;color:var(--accent);text-align:right;}
a.cp-pb-launch{display:flex;align-items:center;gap:8px;text-decoration:none;cursor:pointer;color:var(--text-muted);}
a.cp-pb-launch:hover{color:var(--accent);}
a.cp-pb-launch .cp-pb-total{margin-left:auto;}
/* Full Product Board section — horizontal pipeline columns */
.cp-bd-wrap{position:relative;}
.cp-bd-scroll{display:flex;gap:12px;overflow-x:auto;padding:2px 2px 8px;scroll-behavior:smooth;}
/* Edge fades + chevrons — shown only when there's more board off-screen */
.cp-bd-wrap::before,.cp-bd-wrap::after{content:"";position:absolute;top:0;bottom:8px;width:48px;pointer-events:none;opacity:0;transition:opacity .15s;z-index:2;}
.cp-bd-wrap::before{left:0;background:linear-gradient(to right,var(--surface),transparent);}
.cp-bd-wrap::after{right:0;background:linear-gradient(to left,var(--surface),transparent);}
.cp-bd-wrap.has-left::before{opacity:1;}
.cp-bd-wrap.has-right::after{opacity:1;}
.cp-bd-nav{position:absolute;top:50%;transform:translateY(-50%);z-index:3;width:36px;height:36px;border-radius:50%;border:1px solid var(--border);background:var(--surface);box-shadow:var(--shadow);color:var(--text);font-size:22px;line-height:1;cursor:pointer;display:none;align-items:center;justify-content:center;padding:0 0 2px;}
.cp-bd-nav:hover{color:var(--accent);border-color:var(--accent);}
.cp-bd-nav-l{left:4px;} .cp-bd-nav-r{right:4px;}
.cp-bd-wrap.has-left .cp-bd-nav-l{display:flex;}
.cp-bd-wrap.has-right .cp-bd-nav-r{display:flex;}
.cp-bd-col{flex:0 0 240px;min-width:240px;background:var(--surface2);border:1px solid var(--border);border-radius:12px;padding:8px 8px 10px;}
.cp-bd-colhd{display:flex;align-items:center;gap:8px;padding:8px 4px;margin-bottom:6px;}
.cp-bd-collbl{font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:.03em;}
.cp-bd-coln{margin-left:auto;font-size:11px;font-weight:800;color:var(--text-muted);}
.cp-bd-collist{display:flex;flex-direction:column;gap:8px;}
.cp-bd-card{background:var(--surface);border:1px solid var(--border);border-radius:10px;padding:10px 12px;box-shadow:var(--shadow);}
.cp-bd-name{font-size:13.5px;font-weight:700;color:var(--text);line-height:1.3;}
.cp-bd-eta{margin-top:7px;font-size:12px;font-weight:700;color:var(--accent);text-align:right;}
/* Same-shipment items grouped under one sub-header (name + shared ETA) */
.cp-bd-shipgrp{background:var(--surface);border:1px solid var(--border);border-radius:11px;box-shadow:var(--shadow);padding:8px;margin-bottom:8px;}
.cp-bd-shipgrp:last-child{margin-bottom:0;}
.cp-bd-ship{display:flex;align-items:center;flex-wrap:wrap;gap:4px 8px;padding:2px 4px 8px;}
.cp-bd-ship-name{font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.03em;color:var(--text-muted);}
.cp-bd-ship-eta{margin-left:auto;font-size:11px;font-weight:700;color:var(--accent);}
.cp-bd-shipgrp .cp-bd-card{background:var(--surface2);box-shadow:none;margin-bottom:6px;}
.cp-bd-shipgrp .cp-bd-card:last-child{margin-bottom:0;}
.cp-rpx-row{padding:14px 2px;border-top:1px solid var(--border);}
.cp-rpx-list>.cp-rpx-row:first-child{border-top:none;padding-top:6px;}
.cp-rpx-title{font-size:14px;font-weight:800;color:var(--text);line-height:1.3;}
.cp-rpx-amtline{display:flex;align-items:baseline;gap:8px;margin-top:5px;}
.cp-rpx-amt{font-size:20px;font-weight:800;color:var(--success);font-variant-numeric:tabular-nums;line-height:1;}
.cp-rpx-tag{font-size:10px;font-weight:800;letter-spacing:.05em;text-transform:uppercase;color:var(--text-muted);background:var(--surface2);border:1px solid var(--border);border-radius:5px;padding:2px 6px;}
.cp-rpx-meta{font-size:12px;color:var(--text-muted);margin-top:5px;}
.cp-rpx-bar{height:6px;border-radius:99px;background:var(--surface2);border:1px solid var(--border);overflow:hidden;margin-top:10px;}
.cp-rpx-bar-fill{display:block;height:100%;background:var(--accent);border-radius:99px;}
.cp-rpx-barlabel{display:flex;align-items:baseline;justify-content:space-between;gap:8px;font-size:11.5px;font-weight:600;color:var(--text-muted);margin-top:5px;font-variant-numeric:tabular-nums;}
.cp-rpx-remain{color:#9a3412;font-weight:700;}
.cp-rpx-paidfull{color:var(--success);font-weight:700;}
.cp-rpx-div{height:1px;background:var(--border);margin:12px 0 0;}
.cp-rpx-invbtn{display:block;text-align:center;margin-top:11px;padding:8px 10px;background:var(--surface);border:1px solid var(--border);border-radius:8px;color:var(--accent);font-size:12px;font-weight:700;text-decoration:none;transition:background .12s,border-color .12s;}
.cp-rpx-invbtn:hover{background:var(--accent-soft);border-color:var(--accent);}
.cp-rpx-toggle{width:100%;margin-top:11px;background:var(--surface2);border:1px solid var(--border);border-radius:8px;color:var(--accent);font-size:12px;font-weight:700;padding:8px;cursor:pointer;font-family:inherit;transition:background .12s;}
.cp-rpx-toggle:hover{background:var(--accent-soft);}
.cp-navlink{display:flex;align-items:center;gap:11px;padding:9px 11px;border-radius:9px;color:var(--text-muted);text-decoration:none;font-size:13.5px;font-weight:600;transition:background .12s,color .12s;}
.cp-navlink:hover{background:var(--surface2);color:var(--text);}
.cp-navlink.is-active{background:var(--accent-soft);color:var(--accent);}
.cp-navicon{display:inline-flex;align-items:center;justify-content:center;width:18px;flex:0 0 auto;opacity:.9;}
.cp-navlabel{flex:1 1 auto;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.cp-navcount{font-size:11px;font-weight:800;background:var(--surface2);color:var(--text-muted);border-radius:999px;padding:1px 8px;flex:0 0 auto;}
.cp-navlink.is-active .cp-navcount{background:#fff;color:var(--accent);}
.cp-main{min-width:0;}
.cp-anchor{scroll-margin-top:84px;}
/* Splash hero */
.cp-hero{position:relative;overflow:hidden;border-radius:18px;background:linear-gradient(135deg,#4f46e5 0%,#6366f1 46%,#7c3aed 100%);box-shadow:0 10px 30px rgba(79,70,229,.28);margin-bottom:18px;scroll-margin-top:84px;}
.cp-hero-glow{position:absolute;top:-60px;right:-40px;width:280px;height:280px;background:radial-gradient(circle,rgba(255,255,255,.22),transparent 68%);pointer-events:none;}
.cp-hero-inner{position:relative;padding:26px 28px 24px;}
.cp-hero-eyebrow{font-size:11px;font-weight:800;letter-spacing:.09em;text-transform:uppercase;color:rgba(255,255,255,.72);}
.cp-hero-title{font-size:28px;font-weight:800;color:#fff;letter-spacing:-0.01em;margin-top:5px;line-height:1.1;}
.cp-hero-sub{font-size:14px;color:rgba(255,255,255,.82);margin-top:7px;max-width:560px;line-height:1.55;}
.cp-hero-alert{display:flex;align-items:center;gap:10px;margin-top:16px;padding:11px 15px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.28);border-radius:11px;color:#fff;text-decoration:none;font-size:13.5px;backdrop-filter:blur(4px);}
.cp-hero-alert:hover{background:rgba(255,255,255,.22);}
.cp-hero-alert span{min-width:0;}
.cp-hero-alert-arrow{margin-left:auto;font-weight:800;white-space:nowrap;}
.cp-hero-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;margin-top:18px;}
.cp-htile{background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.22);border-radius:12px;padding:13px 14px;}
.cp-htile-icon{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:8px;background:rgba(255,255,255,.18);}
.cp-htile-label{font-size:10.5px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:rgba(255,255,255,.78);margin-top:10px;}
.cp-htile-value{font-size:19px;font-weight:800;color:#fff;margin-top:3px;line-height:1.15;font-variant-numeric:tabular-nums;}
.cp-htile-sub{font-size:11.5px;color:rgba(255,255,255,.72);margin-top:3px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
/* Recent payments rows */
.cp-rp-row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 2px;border-bottom:1px solid var(--border);}
.cp-rp-row:last-child{border-bottom:none;}
.cp-rp-left{display:flex;flex-direction:column;gap:3px;min-width:0;}
.cp-rp-title{font-size:14.5px;font-weight:800;color:var(--text);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
.cp-rp-meta{font-size:12px;color:var(--text-muted);}
.cp-rp-inv{color:var(--accent);font-weight:700;text-decoration:none;}
.cp-rp-inv:hover{text-decoration:underline;}
.cp-rp-prog{font-size:12px;font-weight:600;color:var(--text-muted);margin-top:1px;}
.cp-rp-pct{color:var(--text);font-weight:700;}
.cp-rp-remain{color:#9a3412;font-weight:700;}
.cp-rp-paidfull{color:var(--success);font-weight:700;}
.cp-rp-right{display:flex;flex-direction:column;align-items:flex-end;gap:3px;flex:0 0 auto;}
.cp-rp-amt{font-size:16px;font-weight:800;color:var(--success);font-variant-numeric:tabular-nums;}
.cp-rp-date{font-size:12px;font-weight:600;color:var(--text-muted);white-space:nowrap;}
/* Rail milestone dates */
.cp-rl-d{display:block;font-size:10.5px;font-weight:700;color:var(--text);margin-top:3px;text-transform:none;letter-spacing:0;}
.cp-head{margin:2px 2px 20px;}
.cp-hello{font-size:26px;font-weight:800;color:var(--text);line-height:1.12;letter-spacing:-0.01em;}
.cp-sub{font-size:14px;color:var(--text-muted);margin-top:6px;line-height:1.6;}
.kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:14px;margin-bottom:22px;}
.kpi{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:16px 18px;box-shadow:var(--shadow);}
.kpi.is-hot{border-color:#fcd9a8;background:linear-gradient(180deg,#fffaf3,var(--surface));}
.kpi-top{display:flex;align-items:center;gap:8px;}
.kpi-icon{width:28px;height:28px;border-radius:8px;background:var(--accent-soft);display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;}
.kpi.is-hot .kpi-icon{background:#fef3c7;}
.kpi-label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);}
.kpi-value{font-size:27px;font-weight:800;color:var(--text);margin-top:12px;line-height:1;letter-spacing:-0.01em;font-variant-numeric:tabular-nums;}
.kpi-sub{font-size:12px;color:var(--text-muted);margin-top:6px;}
.cp-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);margin-bottom:18px;overflow:hidden;}
.cp-sec-head{display:flex;align-items:center;gap:10px;padding:15px 20px;border-bottom:1px solid var(--border);background:var(--surface2);}
.cp-sec-chip{width:30px;height:30px;border-radius:9px;background:var(--accent-soft);display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;}
.cp-sec-title{font-size:14px;font-weight:800;color:var(--text);letter-spacing:-0.01em;}
.cp-sec-count{margin-left:auto;font-size:11.5px;font-weight:800;padding:3px 11px;border-radius:999px;}
.cp-card-body{padding:20px;}
.cp-sec-note{font-size:13px;color:var(--text-muted);line-height:1.6;margin-bottom:14px;}
.cp-emptyrow{font-size:13px;color:var(--text-muted);text-align:center;padding:26px 10px;border:1px dashed var(--border);border-radius:var(--radius-sm);}
.cp-empty-icon{width:58px;height:58px;border-radius:50%;background:var(--accent-soft);display:flex;align-items:center;justify-content:center;margin:0 auto 14px;}
.cp-pill{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;padding:4px 11px;border-radius:999px;white-space:nowrap;flex:0 0 auto;}
/* Tabs */
.cp-tabs{display:inline-flex;gap:4px;background:var(--surface2);border:1px solid var(--border);border-radius:10px;padding:3px;margin-bottom:16px;}
.cp-tab{border:none;background:none;font-family:inherit;font-size:13px;font-weight:700;color:var(--text-muted);padding:7px 14px;border-radius:7px;cursor:pointer;display:inline-flex;align-items:center;gap:7px;}
.cp-tab.is-active{background:var(--accent);color:#fff;}
.cp-tab-n{font-size:11px;font-weight:800;background:rgba(0,0,0,0.08);border-radius:999px;padding:1px 7px;}
.cp-tab.is-active .cp-tab-n{background:rgba(255,255,255,0.25);}
/* Order card */
.cp-order,.cp-waiting,.cp-payrow{border:1px solid var(--border);border-radius:var(--radius-sm);padding:16px 18px;margin-bottom:12px;background:var(--surface);}
.cp-order:last-child,.cp-payrow:last-child{margin-bottom:0;}
.cp-order-top{display:flex;align-items:center;justify-content:space-between;gap:12px;}
.cp-order-name{font-size:16px;font-weight:800;color:var(--text);min-width:0;line-height:1.2;}
.cp-order-prod{font-size:13px;color:var(--text-muted);margin-top:4px;}
.cp-order-sub{font-size:13px;color:var(--text-muted);font-weight:600;margin:10px 0 12px;}
.cp-bar{height:8px;background:var(--surface2);border:1px solid var(--border);border-radius:99px;overflow:hidden;}
.cp-bar-fill{height:100%;border-radius:99px;background:var(--accent);transition:width .5s ease;}
.cp-rail{display:flex;align-items:center;margin-top:12px;}
.cp-dot{width:12px;height:12px;border-radius:50%;flex:0 0 auto;background:#dfe3ef;}
.cp-dot-done{background:var(--success);}
.cp-dot-current{background:var(--accent);box-shadow:0 0 0 4px rgba(79,70,229,0.15);}
.cp-dot-line{flex:1;height:3px;background:#e5e8f2;margin:0 3px;border-radius:2px;}
.cp-dot-line.is-filled{background:#9ec9ad;}
.cp-rail-labels{display:flex;justify-content:space-between;margin-top:7px;font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;color:#a9b0c6;}
.cp-order-foot{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:14px;padding-top:13px;border-top:1px solid var(--border);}
.cp-facts{display:flex;flex-wrap:wrap;gap:18px;}
.cp-fact{display:flex;flex-direction:column;gap:2px;}
.cp-fact-l{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;color:var(--text-muted);}
.cp-fact-v{font-size:14px;font-weight:700;color:var(--text);font-variant-numeric:tabular-nums;}
.cp-fact-when{font-size:12px;font-weight:600;color:var(--accent);}
.cp-linkbtn{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:700;color:var(--accent);text-decoration:none;border:1px solid var(--border);border-radius:8px;padding:7px 12px;background:var(--surface);}
.cp-linkbtn:hover{background:var(--accent-soft);}
/* Waiting / approval */
.cp-waiting-empty{display:flex;flex-direction:column;align-items:center;text-align:center;gap:6px;padding:22px 18px;border:1px dashed var(--border);border-radius:var(--radius-sm);background:var(--surface2);}
.cp-waiting-empty-ico{display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:999px;background:#dcfce7;margin-bottom:2px;}
.cp-waiting-empty-title{font-size:15px;font-weight:800;color:var(--text);}
.cp-waiting-empty-sub{font-size:13px;color:var(--text-muted);line-height:1.5;max-width:420px;}
.cp-waiting{border-color:#fcd9a8;background:linear-gradient(180deg,#fffaf3,var(--surface));}
.cp-waiting.is-updated{border-color:#a7f3cf;background:linear-gradient(180deg,#f0fdf6,var(--surface));}
.cp-updated{display:flex;align-items:flex-start;gap:9px;margin:12px 0 2px;padding:11px 14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:var(--radius-sm);color:#166534;font-size:13.5px;line-height:1.55;}
.cp-updated svg{flex:0 0 auto;margin-top:1px;}
.cp-diff{margin:12px 0 2px;border:1px solid #bbf7d0;border-radius:var(--radius-sm);overflow:hidden;background:var(--surface);}
.cp-diff-h{display:flex;align-items:center;gap:6px;padding:8px 13px;background:#f0fdf4;color:#166534;font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.04em;border-bottom:1px solid #bbf7d0;}
.cp-diff-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:9px 13px;border-bottom:1px solid var(--border);font-size:13px;}
.cp-diff-row:last-child{border-bottom:none;}
.cp-diff-label{color:var(--text);font-weight:600;min-width:0;}
.cp-diff-val{display:inline-flex;align-items:center;gap:8px;flex:0 0 auto;font-variant-numeric:tabular-nums;}
.cp-diff-from{color:var(--text-muted);text-decoration:line-through;}
.cp-diff-arrow{color:#16a34a;font-weight:800;}
.cp-diff-to{color:#166534;font-weight:800;}
/* Boxed changed cell inside the quote table (qty/unit/total that moved). */
.cp-chg{display:inline-flex;flex-direction:column;align-items:flex-end;gap:2px;line-height:1.15;}
.cp-chg-now{display:inline-block;padding:2px 8px;border-radius:7px;background:#dcfce7;border:1px solid #86efac;color:#166534;font-weight:800;font-variant-numeric:tabular-nums;}
.cp-chg-was{font-size:10.5px;color:var(--text-muted);text-decoration:line-through;font-variant-numeric:tabular-nums;}
.cp-wmsg{font-size:13.5px;color:var(--text);line-height:1.6;margin:10px 0 0;padding:11px 14px;background:var(--surface);border:1px solid var(--border);border-radius:var(--radius-sm);}
.cp-wimgs{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;}
.cp-wimg{width:64px;height:64px;object-fit:cover;border-radius:9px;border:1px solid var(--border);}
.cp-qtable{width:100%;border-collapse:collapse;margin-top:14px;font-size:13px;}
.cp-qtable th{font-size:10px;font-weight:800;text-transform:uppercase;letter-spacing:0.04em;color:var(--text-muted);text-align:left;padding:7px 10px;border-bottom:1px solid var(--border);}
.cp-qtable td{padding:9px 10px;border-bottom:1px solid var(--border);color:var(--text);}
.cp-qtable tr:last-child td{border-bottom:none;}
.cp-num{text-align:right;font-variant-numeric:tabular-nums;}
.cp-qtable th.cp-num,.cp-qtable td.cp-num{text-align:right;}
.cp-wtotal{display:flex;align-items:center;justify-content:space-between;margin-top:12px;padding-top:12px;border-top:2px solid var(--border);font-size:14px;color:var(--text-muted);font-weight:700;}
.cp-wtotal strong{font-size:19px;color:var(--text);font-variant-numeric:tabular-nums;}
.cp-wactions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;}
.cp-btn-approve{display:inline-flex;align-items:center;gap:7px;background:var(--success);color:#fff;text-decoration:none;font-size:13.5px;font-weight:700;padding:11px 18px;border-radius:9px;}
.cp-btn-approve:hover{filter:brightness(0.95);}
.cp-btn-ghost{background:var(--surface);border:1px solid var(--border);color:var(--text);font-family:inherit;font-size:13.5px;font-weight:700;padding:11px 18px;border-radius:9px;cursor:pointer;}
.cp-btn-ghost:hover{background:var(--surface2);}
.cp-chgwrap{margin-top:14px;}
.cp-chg-box{width:100%;border:1px solid var(--border);border-radius:var(--radius-sm);padding:11px 13px;font-family:inherit;font-size:13.5px;color:var(--text);outline:none;resize:vertical;background:var(--surface);}
.cp-chg-box:focus{border-color:var(--accent);}
.cp-btn-send{margin-top:10px;background:var(--accent);color:#fff;border:none;font-family:inherit;font-size:13.5px;font-weight:700;padding:11px 18px;border-radius:9px;cursor:pointer;}
.cp-btn-send:disabled{opacity:0.6;cursor:default;}
.cp-chg-ok{margin-top:14px;font-size:13.5px;color:var(--success);background:#f0fdf4;border:1px solid #bbf7d0;border-radius:var(--radius-sm);padding:12px 14px;line-height:1.6;}
/* Payments */
.cp-pay-group-label{font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:0.05em;color:var(--text-muted);margin:0 2px 10px;}
.cp-pay-issued{font-size:11.5px;color:var(--text-muted);}
/* Collapsible delivered */
.cp-collapse{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);margin-bottom:18px;padding:16px 20px;}
.cp-collapse summary{font-size:14px;font-weight:800;color:var(--text);cursor:pointer;list-style:none;display:flex;align-items:center;gap:10px;}
.cp-collapse summary::-webkit-details-marker{display:none;}
.cp-collapse summary::before{content:"▸";color:var(--text-muted);font-size:12px;}
.cp-collapse[open] summary::before{content:"▾";}
.footer-bar{text-align:center;padding:24px 20px 40px;color:var(--text-muted);font-size:12px;line-height:1.8;margin-top:auto;}
.footer-bar a{color:var(--accent);text-decoration:none;}
@media (max-width:900px){
  .cp-shell{grid-template-columns:1fr;gap:14px;}
  .cp-nav{position:static;top:auto;}
  .cp-nav-sticky{flex-direction:row;overflow-x:auto;padding:6px;gap:4px;-webkit-overflow-scrolling:touch;}
  .cp-navlink{flex:0 0 auto;}
  .cp-navlabel{white-space:nowrap;}
}
@media (max-width:620px){
  .ms-header{padding:0 16px;}
  .ms-wrap{padding:16px 13px 56px;}
  .cp-card-body{padding:16px;}
  .cp-hero-inner{padding:22px 18px 20px;}
  .cp-hero-title{font-size:23px;}
  .kpi-value{font-size:23px;}
}
CSS;

    echo '<!DOCTYPE html><html lang="en"><head>'
       . '<meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<link rel="icon" type="image/svg+xml" href="favicon.svg">'
       . '<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>'
       . '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">'
       . '<title>' . cpEsc($title) . ' — Market Sculpt</title>'
       . '<style>' . $css . '</style>'
       . '</head><body>'
       . '<div class="ms-topwrap">'
       . '<header class="ms-header">'
       . '<img class="ms-logo-img" src="assets/logo.png" alt="Market Sculpt" />'
       . '<div class="ms-logo-sub">' . cpEsc($subLabel) . '</div>'
       . $logout
       . '</header>'
       . '<div class="ms-bar"></div>'
       . '</div>'
       . '<div class="ms-wrap">' . $content . '</div>'
       . '<footer class="footer-bar">Market Sculpt LLC &nbsp;·&nbsp; <a href="https://marketsculpt.com">marketsculpt.com</a><br>'
       . 'Questions? <a href="mailto:parker@marketsculpt.com">parker@marketsculpt.com</a></footer>'
       . '</body></html>';
}
