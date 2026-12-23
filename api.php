<?php
// Market Sculpt Workbook API
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/dbconfig.php'; $host = MS_DB_HOST; $db = MS_DB_NAME; $user = MS_DB_USER; $pass = MS_DB_PASS;

try {
    $pdo = new PDO("mysql:host=$host;dbname=$db;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed']);
    exit;
}

// Share this handle with the auth layer so requireAuth() can restore a session
// from a trusted-device remember token (no duplicate credentials in auth.php).
$GLOBALS['ms_auth_pdo'] = $pdo;

// Mobile clients (iOS Expo Go) can't reliably send a session cookie, so they
// pass their session id as ?msid=. Adopt it before auth.php starts the
// session. No-op when absent — the website never sends it, so its behaviour
// is unchanged. Charset-restricted to a valid session-id pattern.
if (!empty($_GET['msid']) && preg_match('/^[A-Za-z0-9,\-]{8,64}$/', $_GET['msid'])) {
    session_id($_GET['msid']);
}

require_once __DIR__ . '/auth.php';

// Public-action allowlist — endpoints that intentionally serve
// unauthenticated requests because they're hit from public-facing
// surfaces (e.g. the client onboarding portal at onboarding.php).
// Everything ELSE still goes through requireAuth as before.
//
// Note: crm_send_onboarding is NOT on this list — only the
// operator-facing app should be able to mint invites. The client
// portal only needs to validate a PIN + submit the form, both of
// which carry the token + PIN as proof-of-invite.
$_publicActions = [
    'crm_validate_pin'      => true,
    'crm_submit_onboarding' => true,
    // Client one-click quote approval link (token-verified in-handler).
    'approve_quote'         => true,
    // Customer portal actions on a waiting quote — verified in-handler by the
    // client's portal token (workbook-ownership check) or the per-workbook
    // approvalToken (email flow), same trust model as approve_quote.
    'portal_request_changes' => true,
    'portal_approve_quote'   => true,
    // Parker cockpit agent endpoints — NOT truly public: each verifies the
    // PARKER_AGENT_TOKEN shared secret inside the handler. Allowlisted only
    // so the scheduled agent (no operator login) can reach them.
    'parker_get_config'     => true,
    'parker_save_brief'     => true,
    'parker_run_brief'      => true,
    // Hourly carrier-tracking sweep — verifies PARKER_AGENT_TOKEN in-handler.
    'cron_refresh_tracking' => true,
    // Parker's JARVIS voice assistant — READ-ONLY lookups, verifies the
    // X-Jarvis-Token header against JARVIS_TOKEN_SHA256 in-handler.
    'jarvis_tool'           => true,
];
// SHA-256 of the JARVIS voice-assistant secret (the secret itself lives only
// on Parker's Mac in ~/jarvis/.env). Rotate by replacing both.
if (!defined('JARVIS_TOKEN_SHA256')) define('JARVIS_TOKEN_SHA256', '7b565ce42132649e607aa9a6b84cb3b7646b36c8b1978f2d226cf8f382e7f2f5');
$_requestedAction = $_GET['action'] ?? ($_POST['action'] ?? '');

// ── TEMP diagnostic: remember-me health (no secrets, booleans only) ──────
// Lets us see exactly where trusted-device login breaks. Remove after fixing.
if ($_requestedAction === 'auth_debug') {
    $cookie = $_COOKIE[MS_REMEMBER_COOKIE] ?? '';
    $hasColon = strpos($cookie, ':') !== false;
    $sel = ''; $validator = '';
    if ($hasColon) { list($sel, $validator) = explode(':', $cookie, 2); }
    $tableExists = false; $tokenFound = false; $tokenNotExpired = false; $tokenValidates = false;
    try {
        $tableExists = (bool)$pdo->query("SHOW TABLES LIKE 'auth_tokens'")->fetch();
        if ($tableExists && $sel !== '') {
            $st = $pdo->prepare("SELECT validator_hash, (expires_at > NOW()) AS fut FROM auth_tokens WHERE selector = ? LIMIT 1");
            $st->execute([$sel]);
            $r = $st->fetch();
            if ($r) { $tokenFound = true; $tokenNotExpired = (bool)$r['fut']; $tokenValidates = hash_equals((string)$r['validator_hash'], hash('sha256', (string)$validator)); }
        }
    } catch (Exception $e) {}
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    echo json_encode([
        'php_version'              => PHP_VERSION,
        'https_detected'           => $secure,
        'has_remember_cookie'      => $cookie !== '',
        'cookie_has_colon'         => $hasColon,
        'cookie_names_present'      => array_keys($_COOKIE),
        'auth_tokens_table_exists' => $tableExists,
        'token_found_by_selector'  => $tokenFound,
        'token_not_expired'        => $tokenNotExpired,
        'token_validates'          => $tokenValidates,
        'session_user_id'          => (int)($_SESSION['user_id'] ?? 0),
    ]);
    exit;
}

// ── Client one-click quote approval (public, token-verified) ─────────────
// The Approve button in the approval email hits this. On a token match it
// moves the workbook to the Orders queue and shows a friendly HTML page.
// The public `approve_quote` page handler is defined LATER, right after the
// Slack/email constants + api.local.php load, so the client-approved Slack
// ping fires. It is token-gated and in $_publicActions, so it needs no auth.

if (!isset($_publicActions[$_requestedAction])) {
    requireAuth();
}
$sessionUser = function_exists('getSessionUser') ? getSessionUser() : ['id' => 0, 'username' => 'public'];

// Auto-create revisions table if not exists
$pdo->exec("CREATE TABLE IF NOT EXISTS workbook_revisions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    workbook_id INT NOT NULL,
    detail_json LONGTEXT,
    changed_by VARCHAR(255) DEFAULT '',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_workbook_date (workbook_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Auto-create users table
$pdo->exec("CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    display_name VARCHAR(100) NOT NULL DEFAULT '',
    email VARCHAR(255) DEFAULT NULL,
    role ENUM('admin','user') NOT NULL DEFAULT 'user',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_login TIMESTAMP NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Email is a later add — existing deployments missed it on initial create,
// so this idempotent ALTER backfills the column without a real migration.
try {
    $pdo->exec("ALTER TABLE users ADD COLUMN email VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Per-user commission rate (%). NULL → use the role default (currently 10%
// for operations / Karen). Stored as percent (10.00 = 10%). DECIMAL(5,2)
// supports 0.00–999.99 for headroom on bonus structures we might layer on
// later. Edited from User Management → user detail pane (admin only).
try {
    $pdo->exec("ALTER TABLE users ADD COLUMN commission_pct DECIMAL(5,2) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Phone (E.164 format like +14155551234) — used by the milestone-watcher
// SMS pipeline. Optional per user; SMS path no-ops when blank.
try {
    $pdo->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(32) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }

// Seed default admin if no users exist
$userCount = $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
if ($userCount == 0) {
    $hash = password_hash('MarketSculpt2025!', PASSWORD_DEFAULT);
    $pdo->prepare("INSERT INTO users (username, password_hash, display_name, role) VALUES (?, ?, ?, ?)")
        ->execute(['admin', $hash, 'Admin', 'admin']);
}

// Auto-add soft-delete columns if not present
try {
    $pdo->exec("ALTER TABLE workbooks ADD COLUMN deleted_at DATETIME DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE workbooks ADD COLUMN deleted_by VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Auto-add live-broadcast column — tracks who made the last save, so
// the dirty-check poll can skip self-echoes ('don't tell Karen about
// the save Karen just made'). Lazy migration like the soft-delete cols.
try {
    $pdo->exec("ALTER TABLE workbooks ADD COLUMN updated_by VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN deleted_at DATETIME DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN deleted_by VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Per-client logo URL — set via the edit-pencil overlay on the client
// detail card avatar. Replaces the prior per-workbook clientLogo
// stored in detail_json (kept as a fallback by getClientLogo so
// existing logos keep showing).
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN logo_url VARCHAR(500) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Four brand-logo variants (primary / primary B/W / secondary / secondary B/W)
// stored as a JSON blob {primary, primaryBw, secondary, secondaryBw}. logo_url
// above continues to mirror the PRIMARY so every avatar surface is untouched.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN logo_variants TEXT DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN email VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN phone VARCHAR(100) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN primary_contact VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN billing_address TEXT DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN shipping_address TEXT DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN notes TEXT DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN account_manager VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN salesperson VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Per-client commission rate overrides (stored as percent — 20.00 means 20%).
// NULL = use the default rate at compute time. Decimal(5,2) gives us up to
// 999.99 which is way more than enough headroom.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN account_manager_pct DECIMAL(5,2) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN salesperson_pct DECIMAL(5,2) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Optional third commission role — currently only Karen sits in this slot
// but the column accepts any name so we can grow the dropdown later
// without another migration. Default rate is 5% (resolved at compute time
// when operations_pct is NULL/blank), separate from AM/SP whose defaults
// dropped to 0% per the operator's request.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN operations_person VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN operations_pct DECIMAL(5,2) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Secondary contact info — clients with two POCs (e.g. ops + finance, or
// owner + assistant) so we don't have to cram everything into Notes.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN email2 VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN phone2 VARCHAR(50) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN primary_contact2 VARCHAR(255) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Per-client default profit margin (%). NULL → JS treats as 50%.
// Stored as DECIMAL(5,2) so we can support 0.00–999.99% without precision loss.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN default_margin_pct DECIMAL(5,2) DEFAULT NULL");
} catch (PDOException $e) { /* column already exists */ }
// Per-client customer-portal switch. 0 = off (myportal.php link denied),
// 1 = on. Off by default so a portal is never live until the operator
// explicitly turns it on from the client detail screen.
try {
    $pdo->exec("ALTER TABLE clients ADD COLUMN portal_enabled TINYINT(1) NOT NULL DEFAULT 0");
} catch (PDOException $e) { /* column already exists */ }

// Auto-create commissions table.
//   role           = 'account_manager' | 'salesperson' | 'operations'  (which hat earned this row)
//   employee       = the human's name (e.g. 'Parker Low') — denormalized so a
//                    later rename on the client doesn't rewrite history
//   client_total_usd = the dollar amount the client paid for this line, in USD
//                    (this is what gets multiplied by commission_rate)
//   commission_rate  = decimal fraction (0.20 = 20%)
//   commission_amount= client_total_usd * commission_rate, stored so reports
//                    don't have to recompute and so historical rates stick
//   status         = 'pending' | 'paid'   (room to mark payouts later)
//   The UNIQUE KEY makes promote/recompute idempotent — re-promoting the
//   same workbook for the same employee+role won't create a dup row.
$pdo->exec("CREATE TABLE IF NOT EXISTS commissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    client_id INT NOT NULL,
    client_name VARCHAR(255) DEFAULT NULL,
    workbook_id INT DEFAULT NULL,
    sku VARCHAR(255) DEFAULT NULL,
    product_name VARCHAR(255) DEFAULT NULL,
    role ENUM('account_manager','salesperson','operations') NOT NULL,
    employee VARCHAR(255) NOT NULL,
    client_total_usd DECIMAL(12,2) NOT NULL DEFAULT 0,
    commission_rate DECIMAL(5,4) NOT NULL DEFAULT 0.2000,
    commission_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
    status ENUM('pending','paid') NOT NULL DEFAULT 'pending',
    is_estimate TINYINT(1) NOT NULL DEFAULT 1 COMMENT 'true until Client Cost is wired and we use real values',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at TIMESTAMP NULL,
    UNIQUE KEY uq_wb_role_emp (workbook_id, role, employee),
    INDEX idx_client (client_id),
    INDEX idx_employee (employee),
    INDEX idx_status (status),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Existing deployments created the commissions table before 'operations'
// existed in the ENUM; CREATE TABLE IF NOT EXISTS won't widen it. This
// MODIFY is a no-op when the ENUM already includes 'operations'.
try {
    $pdo->exec("ALTER TABLE commissions MODIFY COLUMN role ENUM('account_manager','salesperson','operations') NOT NULL");
} catch (PDOException $e) { /* enum already includes operations or table missing */ }

// ── Commission payouts ────────────────────────────────────────────────────
// The receipt-driven payout model (replaces the role-based auto split on the
// dashboard). When an order is RECEIVED and the operator presses "Commit
// commissions", one row lands here holding that order's realized Actual profit.
// The operator then opens it from the Pending Pay Out section and allocates a
// PERCENT of that profit to each employee (Karen defaults to 10%); whatever is
// left is the Company's. allocations is a JSON array of
// [{employee, percent, amount}]. status flips pending → paid on payout.
//   actual_profit = committed realized profit for the order (USD)
//   order_id      = the app_state order id (string; orders are a JSON blob)
$pdo->exec("CREATE TABLE IF NOT EXISTS commission_payouts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    order_id VARCHAR(64) NOT NULL,
    order_name VARCHAR(255) DEFAULT NULL,
    client_id INT DEFAULT NULL,
    client_name VARCHAR(255) DEFAULT NULL,
    shipment_id VARCHAR(64) DEFAULT NULL,
    shipment_name VARCHAR(255) DEFAULT NULL,
    actual_profit DECIMAL(12,2) NOT NULL DEFAULT 0,
    allocations JSON DEFAULT NULL,
    status ENUM('pending','paid') NOT NULL DEFAULT 'pending',
    committed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    paid_at TIMESTAMP NULL,
    UNIQUE KEY uq_order (order_id),
    INDEX idx_status (status),
    INDEX idx_committed (committed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Idempotent add for tables created before shipment_name existed.
try {
    $has = $pdo->query("SHOW COLUMNS FROM commission_payouts LIKE 'shipment_name'")->fetch();
    if (!$has) $pdo->exec("ALTER TABLE commission_payouts ADD COLUMN shipment_name VARCHAR(255) DEFAULT NULL AFTER shipment_id");
} catch (Exception $e) { /* best-effort */ }
// actual_shipping = the freight found at/after receipt that was netted out of
// actual_profit (base profit − actual_shipping = actual_profit). Stored so the
// payout screen can re-edit the shipping later and recompute profit cleanly.
try {
    $has = $pdo->query("SHOW COLUMNS FROM commission_payouts LIKE 'actual_shipping'")->fetch();
    if (!$has) $pdo->exec("ALTER TABLE commission_payouts ADD COLUMN actual_shipping DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER actual_profit");
} catch (Exception $e) { /* best-effort */ }
// known_shipping = the shipping already collected in the quotes (per-order share).
// actual_shipping now holds the FULL actual freight bill; profit is reduced only
// by the overage (actual_shipping − known_shipping), so both are stored.
try {
    $has = $pdo->query("SHOW COLUMNS FROM commission_payouts LIKE 'known_shipping'")->fetch();
    if (!$has) $pdo->exec("ALTER TABLE commission_payouts ADD COLUMN known_shipping DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER actual_shipping");
} catch (Exception $e) { /* best-effort */ }

// Auto-create portal_tokens table
$pdo->exec("CREATE TABLE IF NOT EXISTS portal_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token CHAR(64) NOT NULL,
    order_snapshot LONGTEXT NOT NULL,
    client_name VARCHAR(255) DEFAULT '',
    client_email VARCHAR(255) DEFAULT '',
    status ENUM('active','approved','changes_requested') NOT NULL DEFAULT 'active',
    client_comment TEXT DEFAULT NULL,
    line_changes LONGTEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    resolved_at TIMESTAMP NULL,
    UNIQUE KEY uq_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Auto-create intake_tokens table — token-gated client-portal RFQ intake.
// Operator clicks "Send RFQ Request" on a client → email goes out with a
// link → client fills Product Overview + RFQ Line Items → submission lands
// straight into the client's workbook list with a Pending Review flag.
// One-time use (status flips to 'submitted' on send, or 'expired' after
// expires_at). 30-day expiry enforced at fetch+submit time.
$pdo->exec("CREATE TABLE IF NOT EXISTS intake_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token CHAR(64) NOT NULL,
    client_id INT NOT NULL,
    client_name VARCHAR(255) NOT NULL DEFAULT '',
    client_email VARCHAR(255) NOT NULL DEFAULT '',
    contact_name VARCHAR(255) NOT NULL DEFAULT '',
    status ENUM('active','submitted','expired') NOT NULL DEFAULT 'active',
    submitted_workbook_id INT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at TIMESTAMP NULL,
    submitted_at TIMESTAMP NULL,
    UNIQUE KEY uq_intake_token (token),
    INDEX idx_intake_client (client_id),
    INDEX idx_intake_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Auto-create inventory table if not exists
$pdo->exec("CREATE TABLE IF NOT EXISTS inventory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(255) NOT NULL,
    product_name VARCHAR(255) NOT NULL DEFAULT '',
    variant_name VARCHAR(255) DEFAULT NULL,
    client_name VARCHAR(255) DEFAULT NULL,
    workbook_id INT DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    promoted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sku (sku)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Key-value store for shared app state (orders, shipments, etc.)
$pdo->exec("CREATE TABLE IF NOT EXISTS app_state (
    key_name VARCHAR(100) NOT NULL PRIMARY KEY,
    value_json LONGTEXT,
    rev INT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// Optimistic-concurrency version column (lazy migration for existing DBs).
// A save only lands when it names the rev it was based on — protects the
// shared order/shipment/CRM blobs from silent last-write-wins clobber.
try { $pdo->exec("ALTER TABLE app_state ADD COLUMN rev INT NOT NULL DEFAULT 0"); }
catch (PDOException $e) { /* column already exists */ }
// Snapshot history for app_state — the shared blobs previously had NO
// recovery point (unlike workbooks). Every content-changing save archives
// the PRIOR blob here first, so a clobbered order/shipment is recoverable.
$pdo->exec("CREATE TABLE IF NOT EXISTS app_state_revisions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    key_name VARCHAR(100) NOT NULL,
    value_json LONGTEXT,
    rev INT NOT NULL DEFAULT 0,
    changed_by VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_asr_key (key_name, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── One-shot migration: dedup workbooks + enforce uniqueness at DB level ──
// This is the final, un-bypassable safety net against duplicate workbooks.
// Application-layer guards can have bugs; a MySQL UNIQUE INDEX cannot.
// Runs once per deployment (gated via app_state key). Idempotent on re-run.
try {
    $migDone = $pdo->query("SELECT value_json FROM app_state WHERE key_name = 'migration_dedup_wb_001'")->fetchColumn();
    if ($migDone !== '1') {
        $pdo->beginTransaction();
        // Step 1: For each (client_id, product_name) group with >1 active row,
        // keep the oldest id and soft-delete the rest. This removes the
        // accidentally-duplicated workbooks created by the seed-retry bug.
        $dupRows = $pdo->query("
            SELECT client_id, product_name, MIN(id) AS keep_id, GROUP_CONCAT(id ORDER BY id) AS all_ids
            FROM workbooks
            WHERE deleted_at IS NULL
            GROUP BY client_id, product_name
            HAVING COUNT(*) > 1
        ")->fetchAll();
        $deletedCount = 0;
        foreach ($dupRows as $g) {
            $ids = array_map('intval', explode(',', $g['all_ids']));
            $keep = (int)$g['keep_id'];
            $kill = array_values(array_filter($ids, fn($x) => $x !== $keep));
            if (!empty($kill)) {
                $ph = implode(',', array_fill(0, count($kill), '?'));
                $stm = $pdo->prepare("UPDATE workbooks SET deleted_at = NOW(), deleted_by = 'auto-dedup-migration' WHERE id IN ($ph) AND deleted_at IS NULL");
                $stm->execute($kill);
                $deletedCount += $stm->rowCount();
            }
        }
        // Step 2: Enforce uniqueness at DB level via a generated column.
        // We can't just UNIQUE (client_id, product_name, deleted_at) because
        // MySQL treats multiple NULLs as distinct in unique indexes — soft-deleted
        // rows all share deleted_at=NULL... no wait, soft-deleted rows have a
        // timestamp and ACTIVE rows have NULL. We need the opposite: allow many
        // NULLed-out (soft-deleted) rows, but only one active row per group.
        //
        // Solution: a virtual generated column that is NULL for soft-deleted rows
        // and "<client_id>:<product_name>" for active rows. UNIQUE on that column
        // allows unlimited NULLs (soft-deleted) but only one non-NULL per group.
        try {
            $pdo->exec("ALTER TABLE workbooks ADD COLUMN active_dedup_key VARCHAR(300) GENERATED ALWAYS AS (IF(deleted_at IS NULL, CONCAT(client_id, ':', product_name), NULL)) VIRTUAL");
        } catch (PDOException $e) { /* column already exists */ }
        try {
            $pdo->exec("ALTER TABLE workbooks ADD UNIQUE KEY uk_wb_active_dedup (active_dedup_key)");
        } catch (PDOException $e) {
            // Index already exists OR a residual dup prevented creation.
            // Log but don't block — the dedup step above should have cleared it.
            error_log('[ms-migration] UNIQUE INDEX on active_dedup_key could not be added: ' . $e->getMessage());
        }
        // Step 3: Mark migration complete so we never rerun the dedup step
        $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES ('migration_dedup_wb_001', ?)
                       ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)")->execute(['1']);
        $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES ('migration_dedup_wb_001_log', ?)
                       ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)")->execute([
            json_encode(['ran_at' => date('c'), 'deleted_count' => $deletedCount, 'dup_groups' => count($dupRows)])
        ]);
        $pdo->commit();
    }
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    // Non-fatal: migration can retry on next request. Surface to PHP error log only.
    error_log('[ms-migration] workbook dedup migration failed: ' . $e->getMessage());
}

// Real-time presence: one row per logged-in user, updated every 5 s
$pdo->exec("CREATE TABLE IF NOT EXISTS presence (
    user_id INT NOT NULL PRIMARY KEY,
    display_name VARCHAR(100) NOT NULL DEFAULT '',
    workbook_id INT NOT NULL DEFAULT 0,
    focused_field VARCHAR(255) NOT NULL DEFAULT '',
    color CHAR(7) NOT NULL DEFAULT '#888888',
    last_seen TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Live cell values: every keystroke on a tracked field upserts the latest
// value here so other users polling the workbook can see it before save.
// Rows are keyed by (workbook_id, field_path); only one row per cell.
// updated_at is auto-updated on conflict so polling can use a `since` cursor.
$pdo->exec("CREATE TABLE IF NOT EXISTS cell_values (
    workbook_id INT NOT NULL,
    field_path VARCHAR(255) NOT NULL,
    value TEXT,
    updated_by INT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (workbook_id, field_path),
    INDEX idx_wb_updated (workbook_id, updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// In-app + Chrome browser notifications. Polled by every connected
// client every 12s for fresh entries; entries persist so a user
// who comes back after a break still sees what they missed (within
// the LIMIT). Uses created_at as the cursor.
$pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    kind VARCHAR(64) NOT NULL DEFAULT '',
    title VARCHAR(255) NOT NULL DEFAULT '',
    body TEXT NOT NULL,
    url VARCHAR(500) DEFAULT NULL,
    created_at TIMESTAMP(3) DEFAULT CURRENT_TIMESTAMP(3),
    read_at TIMESTAMP NULL,
    INDEX idx_user_created (user_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = []; // GET / empty body → avoid null array-offset warnings

// ── SMS helper (Twilio) ───────────────────────────────────────────────────
// Set the three constants below to enable SMS for milestone watchers.
// While they're empty, ms_sms_send() short-circuits to a "skipped"
// result so the rest of the notification pipeline (email + browser
// notification + in-app banner) still works. Get these from your
// Twilio console once you've set up an account + bought a number:
//   https://console.twilio.com/
//   • TWILIO_ACCOUNT_SID — starts with "AC..."
//   • TWILIO_AUTH_TOKEN  — long random string (rotate any time)
//   • TWILIO_FROM_NUMBER — E.164 format, e.g. "+18885551234"
const TWILIO_ACCOUNT_SID = '';
const TWILIO_AUTH_TOKEN  = '';
const TWILIO_FROM_NUMBER = '';

// ── AI text-action provider (Anthropic Claude) ────────────────────────
// Powers the ✨ AI button on rich-text fields AND the carrier tracking
// HTML→JSON parser used by fetch_tracking_status. Without a key,
// tracking refreshes silently fail and AI rewrites are disabled —
// the rest of the app works fine.
//
// THREE WAYS TO SET THE KEY, in priority order:
//   1. Environment variable: export ANTHROPIC_API_KEY="sk-ant-..."
//      Best for shared hosting where you can set Apache SetEnv or a
//      .htaccess SetEnv ANTHROPIC_API_KEY "...".
//   2. Local override file: create api.local.php (gitignored) next
//      to api.php with:
//        <?php define('ANTHROPIC_API_KEY', 'sk-ant-...');
//      Keeps the key out of git but in a per-deploy spot.
//   3. Hardcode below (least safe — commits to git): replace the
//      empty string with your key. Only do this if the repo is
//      private and you accept the risk.
//
// Get a key from https://console.anthropic.com/settings/keys.
//
// Model picks a smart default — Claude Sonnet 3.5 is fast + cheap and
// great at the rewrite / shorten / fix-grammar tasks the toolbar
// surfaces. Override via constant if you want to try a different one.

// Load api.local.php first if present so it can pre-define the key.
if (file_exists(__DIR__ . '/api.local.php')) {
    require_once __DIR__ . '/api.local.php';
}

// Resolve the key: ENV → already-defined (from api.local.php) → empty.
if (!defined('ANTHROPIC_API_KEY')) {
    $envKey = getenv('ANTHROPIC_API_KEY');
    if ($envKey === false || $envKey === '') {
        $envKey = $_SERVER['ANTHROPIC_API_KEY'] ?? '';
    }
    define('ANTHROPIC_API_KEY', is_string($envKey) ? $envKey : '');
}
// Slack webhook for CRM onboarding completion notifications. Same
// 3-way resolve as ANTHROPIC_API_KEY (env → api.local.php → empty).
// Set up an Incoming Webhook at https://api.slack.com/apps and paste
// the URL here. Empty string = skip Slack send (logs only); the
// office@ + parker@ emails still fire.
if (!defined('SLACK_WEBHOOK_URL')) {
    $envSlack = getenv('SLACK_WEBHOOK_URL');
    if ($envSlack === false || $envSlack === '') {
        $envSlack = $_SERVER['SLACK_WEBHOOK_URL'] ?? '';
    }
    define('SLACK_WEBHOOK_URL', is_string($envSlack) ? $envSlack : '');
}

// Per-employee Slack DM webhook URLs. When a CRM card is assigned
// to someone, the notification posts DIRECTLY to that person's DM
// (not to a shared channel) using the URL mapped to their name.
//
// How to set up:
//   1. Go to https://api.slack.com/apps → MarketSculpt CRM
//   2. Left sidebar → "Incoming Webhooks"
//   3. Click "Add New Webhook to Workspace"
//   4. In the channel picker, search for the person's NAME (not
//      a channel) → pick their direct message thread
//   5. Slack generates a unique webhook URL for THAT person's DM
//   6. Repeat for each operator
//   7. Paste the URLs into api.local.php
//
// Set in api.local.php as:
//   define('CRM_SLACK_USER_WEBHOOKS', [
//     'Parker'  => 'https://hooks.slack.com/services/T.../B.../parker-dm-url',
//     'Jackson' => 'https://hooks.slack.com/services/T.../B.../jackson-dm-url',
//     'Ron'     => 'https://hooks.slack.com/services/T.../B.../ron-dm-url',
//     'Kylie'   => 'https://hooks.slack.com/services/T.../B.../kylie-dm-url',
//     'Karen'   => 'https://hooks.slack.com/services/T.../B.../karen-dm-url',
//   ]);
//
// Anyone without a webhook in the map: when the shared
// SLACK_WEBHOOK_URL is set, falls back to a channel post with the
// person's name in bold. No webhook + no fallback channel = no
// notification (operator still sees the in-app save success).
if (!defined('CRM_SLACK_USER_WEBHOOKS')) {
    define('CRM_SLACK_USER_WEBHOOKS', []);
}
// Legacy User IDs constant — no longer used after switching to
// per-person DM webhooks, but kept defined so api.local.php files
// that still declare it don't error out.
if (!defined('CRM_SLACK_USER_IDS')) {
    define('CRM_SLACK_USER_IDS', []);
}

// Public base URL for onboarding portal links emailed to clients.
// Falls back to the request scheme+host if not set. Set this in
// api.local.php if your deployment lives behind a proxy that
// scrambles the request host (so emailed links always land on the
// canonical domain).
if (!defined('PUBLIC_BASE_URL')) {
    $envBase = getenv('PUBLIC_BASE_URL');
    if ($envBase === false || $envBase === '') {
        $envBase = $_SERVER['PUBLIC_BASE_URL'] ?? '';
    }
    if ($envBase === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
        $envBase = $scheme . '://' . $host;
    }
    define('PUBLIC_BASE_URL', $envBase);
}

if (!defined('ANTHROPIC_MODEL')) {
    define('ANTHROPIC_MODEL', 'claude-sonnet-5-5');
}

// ── QuickBooks Online (Intuit) config ─────────────────────────────────────
// Set these in api.local.php (gitignored), same as the other secrets:
//   define('QBO_CLIENT_ID',     '...');   // from your Intuit Developer app
//   define('QBO_CLIENT_SECRET', '...');
//   define('QBO_ENVIRONMENT',   'production'); // or 'sandbox' for testing
// Register the redirect URI below in the Intuit app's "Redirect URIs".
// DHL Shipment Tracking – Unified API key (developer.dhl.com). When set,
// DHL lookups hit the official API (authoritative, no scraping) instead of
// the best-effort page scraper. Same load pattern as the other secrets:
//   define('DHL_API_KEY', '...');   in api.local.php (gitignored)
if (!defined('DHL_API_KEY')) { $v = getenv('DHL_API_KEY'); define('DHL_API_KEY', is_string($v) ? $v : ''); }

// FedEx Track API (developer.fedex.com) — OAuth2 client-credentials.
//   define('FEDEX_CLIENT_ID',     '...');   // "API Key" / Client ID
//   define('FEDEX_CLIENT_SECRET', '...');   // "Secret Key" / Client Secret
//   define('FEDEX_ENVIRONMENT',   'production'); // or 'sandbox'
if (!defined('FEDEX_CLIENT_ID'))     { $v = getenv('FEDEX_CLIENT_ID');     define('FEDEX_CLIENT_ID',     is_string($v) ? $v : ''); }
if (!defined('FEDEX_CLIENT_SECRET')) { $v = getenv('FEDEX_CLIENT_SECRET'); define('FEDEX_CLIENT_SECRET', is_string($v) ? $v : ''); }
if (!defined('FEDEX_ENVIRONMENT'))   { $v = getenv('FEDEX_ENVIRONMENT');   define('FEDEX_ENVIRONMENT', ($v === 'sandbox') ? 'sandbox' : 'production'); }
define('FEDEX_API_BASE', FEDEX_ENVIRONMENT === 'sandbox' ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com');

// UPS Track API (developer.ups.com) — OAuth2 client-credentials.
//   define('UPS_CLIENT_ID',     '...');   // Client ID
//   define('UPS_CLIENT_SECRET', '...');   // Client Secret
//   define('UPS_ENVIRONMENT',   'production'); // or 'sandbox'
if (!defined('UPS_CLIENT_ID'))     { $v = getenv('UPS_CLIENT_ID');     define('UPS_CLIENT_ID',     is_string($v) ? $v : ''); }
if (!defined('UPS_CLIENT_SECRET')) { $v = getenv('UPS_CLIENT_SECRET'); define('UPS_CLIENT_SECRET', is_string($v) ? $v : ''); }
if (!defined('UPS_ENVIRONMENT'))   { $v = getenv('UPS_ENVIRONMENT');   define('UPS_ENVIRONMENT', ($v === 'sandbox') ? 'sandbox' : 'production'); }
define('UPS_API_BASE', UPS_ENVIRONMENT === 'sandbox' ? 'https://wwwcie.ups.com' : 'https://onlinetools.ups.com');

// Parker cockpit — shared secret the 8am MST scheduled agent uses to read
// the watchlist + write the daily intel brief without an operator login.
//   define('PARKER_AGENT_TOKEN', '<long-random-string>');  // in api.local.php
if (!defined('PARKER_AGENT_TOKEN')) { $v = getenv('PARKER_AGENT_TOKEN'); define('PARKER_AGENT_TOKEN', is_string($v) ? $v : ''); }
// Where Parker's daily brief email goes.
if (!defined('PARKER_BRIEF_EMAIL')) { $v = getenv('PARKER_BRIEF_EMAIL'); define('PARKER_BRIEF_EMAIL', is_string($v) && $v !== '' ? $v : 'parker@marketsculpt.com'); }

// Parker cockpit — server-side brief sources (all optional; each source is
// skipped if its creds are absent, so the brief degrades gracefully).
// Mailbox (IMAP) for parker@marketsculpt.com — read directly on Bluehost:
if (!defined('PARKER_MAIL_HOST')) { $v = getenv('PARKER_MAIL_HOST'); define('PARKER_MAIL_HOST', is_string($v) && $v !== '' ? $v : 'localhost'); }
if (!defined('PARKER_MAIL_PORT')) { $v = getenv('PARKER_MAIL_PORT'); define('PARKER_MAIL_PORT', is_string($v) && $v !== '' ? (int)$v : 993); }
if (!defined('PARKER_MAIL_USER')) { $v = getenv('PARKER_MAIL_USER'); define('PARKER_MAIL_USER', is_string($v) ? $v : ''); }
if (!defined('PARKER_MAIL_PASS')) { $v = getenv('PARKER_MAIL_PASS'); define('PARKER_MAIL_PASS', is_string($v) ? $v : ''); }
// Slack bot token (xoxb-…) with channels:history / groups:history / users:read:
if (!defined('SLACK_BOT_TOKEN')) { $v = getenv('SLACK_BOT_TOKEN'); define('SLACK_BOT_TOKEN', is_string($v) ? $v : ''); }
// Slack USER token (xoxp-…) with search:read — enables workspace-wide name
// search (bot tokens can't call search.messages). Optional.
if (!defined('SLACK_USER_TOKEN')) { $v = getenv('SLACK_USER_TOKEN'); define('SLACK_USER_TOKEN', is_string($v) ? $v : ''); }
// Channel the "Send invoice" action posts the invoice PDF to. A channel id
// (C…/G…) is used directly; a #name (or bare name) is resolved via
// conversations.list (needs channels:read). The bot (SLACK_BOT_TOKEN, needs
// files:write) must be a MEMBER of this channel. Defaults to MarketSculpt's
// #accounting channel id (C0BDW1GP0FP) so no name lookup / channels:read is
// needed; override in api.local.php to point elsewhere.
if (!defined('SLACK_ACCOUNTING_CHANNEL')) { $v = getenv('SLACK_ACCOUNTING_CHANNEL'); define('SLACK_ACCOUNTING_CHANNEL', is_string($v) && $v !== '' ? $v : 'C0BDW1GP0FP'); }
// Channel the hourly tracking sweep posts shipment-status pings to. Defaults
// to #shipments (C0CG5MT9XFU). The app bot (SLACK_BOT_TOKEN) must be a MEMBER
// of this channel — invite it once with /invite in the channel. Override in
// api.local.php to point elsewhere.
if (!defined('SLACK_SHIPMENTS_CHANNEL')) { $v = getenv('SLACK_SHIPMENTS_CHANNEL'); define('SLACK_SHIPMENTS_CHANNEL', is_string($v) && $v !== '' ? $v : 'C0CG5MT9XFU'); }
// Channel for client quote-approval pings. Defaults to MarketSculpt's
// #client-approved channel (C0CGW657J9G) — the "MarketSculpt Brief" bot must
// be a member (invite it once with /invite). Override via env or api.local.php.
if (!defined('SLACK_APPROVALS_CHANNEL')) { $v = getenv('SLACK_APPROVALS_CHANNEL'); define('SLACK_APPROVALS_CHANNEL', is_string($v) && $v !== '' ? $v : 'C0CGW657J9G'); }
// ShipStation legacy API (ssapi.shipstation.com) — HTTP Basic auth with an API
// key + secret from ShipStation → Settings → Account → API Settings. Add both
// to api.local.php (or env) to enable To-China sample push/sync.
if (!defined('SHIPSTATION_API_KEY'))    { $v = getenv('SHIPSTATION_API_KEY');    define('SHIPSTATION_API_KEY',    is_string($v) ? $v : ''); }
if (!defined('SHIPSTATION_API_SECRET')) { $v = getenv('SHIPSTATION_API_SECRET'); define('SHIPSTATION_API_SECRET', is_string($v) ? $v : ''); }

// ─── approve_quote PUBLIC PAGE (client one-click quote approval) ─────────
// Runs before the main action switch; token-gated, no auth. Placed here so
// SLACK_* constants + api.local.php overrides are loaded → the approval
// Slack ping actually posts.
if ($_requestedAction === 'approve_quote') {
    header_remove('Content-Type');
    header('Content-Type: text/html; charset=UTF-8');
    $wbId  = (int)($_GET['wb'] ?? 0);
    $token = (string)($_GET['t'] ?? '');
    $pageTitle = 'Quote Approval'; $heading = ''; $msg = ''; $ok = false; $already = false;
    if ($wbId > 0 && $token !== '') {
        try {
            $sel = $pdo->prepare("SELECT detail_json, product_name FROM workbooks WHERE id = ? AND deleted_at IS NULL");
            $sel->execute([$wbId]);
            $row = $sel->fetch();
            if ($row) {
                $detail = json_decode($row['detail_json'] ?: '{}', true); if (!is_array($detail)) $detail = [];
                $stored = (string)($detail['approvalToken'] ?? '');
                if (!empty($detail['approvedByClientAt']) && ($stored === '' )) {
                    $already = true; $ok = true;
                } elseif ($stored !== '' && hash_equals($stored, $token)) {
                    // Approve → move to Orders queue.
                    if (empty($detail['approvedByClientAt'])) $detail['approvedByClientAt'] = gmdate('c');
                    $detail['waitingForClient']   = false; $detail['waitingForClientAt'] = null;
                    $detail['movedToOrders']      = true;  if (empty($detail['movedToOrdersAt'])) $detail['movedToOrdersAt'] = gmdate('c');
                    $detail['approvalToken']      = null;  // one-time use
                    $pdo->prepare("UPDATE workbooks SET detail_json = ?, flow_step = GREATEST(COALESCE(flow_step,0), 4), updated_at = NOW(), updated_by = 'client-approval' WHERE id = ?")
                        ->execute([json_encode($detail), $wbId]);
                    $ok = true;
                    // Ping Slack so Parker knows the moment a client approves.
                    try {
                        $prodName = trim((string)($detail['product'] ?? $row['product_name'] ?? 'A workbook'));
                        $cn = trim((string)($detail['client'] ?? ''));
                        $hb = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
                        $wbUrl = $hb . '/#/client/' . rawurlencode($cn) . '/workbook/' . $wbId;
                        $txt = ":white_check_mark: *Client approved a quote* — *{$prodName}*" . ($cn !== '' ? " · {$cn}" : '') . " is approved and now in the Orders queue, ready to turn into an order.";
                        if (function_exists('parker_slack_api') && defined('SLACK_APPROVALS_CHANNEL') && SLACK_APPROVALS_CHANNEL !== '' && defined('SLACK_BOT_TOKEN') && SLACK_BOT_TOKEN !== '') {
                            parker_slack_api('chat.postMessage', [
                                'channel' => SLACK_APPROVALS_CHANNEL,
                                'text'    => $txt,
                                'blocks'  => json_encode([
                                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $txt]],
                                    ['type' => 'actions', 'elements' => [['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open workbook'], 'url' => $wbUrl]]],
                                ]),
                            ]);
                        } elseif (defined('SLACK_WEBHOOK_URL') && SLACK_WEBHOOK_URL !== '') {
                            $ch = curl_init(SLACK_WEBHOOK_URL);
                            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['text' => $txt])]);
                            curl_exec($ch); curl_close($ch);
                        }
                    } catch (Exception $e) { /* never block the approval on a Slack hiccup */ }
                    // Attach the Client Quote PDF to #Accounting so Kylie can
                    // review it and add it to the invoice. The PDF was captured
                    // + stored at send-for-approval time (store_quote_pdf).
                    try {
                        $qPath = __DIR__ . '/uploads/quotes/' . $wbId . '.pdf';
                        if (is_file($qPath)) {
                            $bytes = @file_get_contents($qPath);
                            if ($bytes !== false && strlen($bytes) > 100) {
                                $pn = trim((string)($detail['product'] ?? $row['product_name'] ?? 'Quote'));
                                $cn2 = trim((string)($detail['client'] ?? ''));
                                $fnSlug = preg_replace('/[^A-Za-z0-9]+/', '-', $pn) ?: 'Quote';
                                $comment = ":white_check_mark: *Client Quote approved — ready to invoice* — *{$pn}*"
                                         . ($cn2 !== '' ? " · {$cn2}" : '')
                                         . "\nThe client approved this quote. Attached is the Client Quote PDF for the invoice (for Kylie).";
                                ms_slack_upload_pdf($bytes, 'Quote-' . $fnSlug . '.pdf', $comment, SLACK_ACCOUNTING_CHANNEL);
                            }
                        }
                    } catch (Throwable $e) { /* never block the approval on a Slack hiccup */ }
                }
            }
        } catch (Exception $e) { /* fall through to the generic failure page */ }
    }
    $prod = isset($row['product_name']) ? htmlspecialchars((string)$row['product_name'], ENT_QUOTES, 'UTF-8') : 'your quote';
    if ($ok && $already) { $heading = 'Already approved'; $msg = 'Thanks! This quote was already approved — we\'re on it.'; }
    elseif ($ok)        { $heading = 'Approved — thank you!'; $msg = 'Your approval is in. We\'ll begin preparing your order right away.'; }
    else                { $heading = 'Link expired'; $msg = 'This approval link is no longer valid. Please reply to your quote email and we\'ll send a fresh one.'; }
    $accent = $ok ? '#16a34a' : '#b45309';
    echo '<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>' . $heading . ' — Market Sculpt</title></head>'
       . '<body style="margin:0;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;background:#f4f5fa;color:#1a1d2e;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;">'
       . '<div style="background:#fff;border-radius:16px;box-shadow:0 8px 40px rgba(15,23,42,0.12);padding:40px 36px;max-width:440px;text-align:center;">'
       . '<div style="width:64px;height:64px;border-radius:50%;background:' . $accent . ';color:#fff;display:flex;align-items:center;justify-content:center;font-size:32px;margin:0 auto 20px;">' . ($ok ? '&#10003;' : '!') . '</div>'
       . '<div style="font-size:11px;font-weight:800;letter-spacing:0.08em;text-transform:uppercase;color:#E8751A;margin-bottom:8px;">Market Sculpt</div>'
       . '<h1 style="font-size:22px;font-weight:800;margin:0 0 10px;">' . $heading . '</h1>'
       . '<p style="font-size:14px;color:#4b5563;line-height:1.6;margin:0;">' . $msg . '</p>'
       . '</div></body></html>';
    exit;
}

// ─── Customer-portal auth helpers ───────────────────────────────────────
// The client is authenticated to the portal by their 64-hex portal token
// (client_portal_tokens) — the capability in their bookmarked link. These
// let the portal's own Approve / Request-changes actions verify that the
// caller holds that token AND that the workbook belongs to their client,
// without needing a per-workbook approvalToken.
function ms_portal_token_owner(PDO $pdo, string $token): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return ['ok' => false, 'client_id' => 0, 'client_name' => ''];
    try {
        $st = $pdo->prepare("SELECT client_id, client_name FROM client_portal_tokens WHERE token = ? LIMIT 1");
        $st->execute([$token]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'client_id' => 0, 'client_name' => ''];
        $cid   = (int)($r['client_id'] ?? 0);
        $cname = (string)($r['client_name'] ?? '');
        if ($cid <= 0 && $cname !== '') {
            $c = $pdo->prepare("SELECT id FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
            $c->execute([$cname]); $cid = (int)($c->fetchColumn() ?: 0);
        }
        return ['ok' => true, 'client_id' => $cid, 'client_name' => $cname];
    } catch (PDOException $e) { return ['ok' => false, 'client_id' => 0, 'client_name' => '']; }
}
function ms_portal_owns_workbook(PDO $pdo, string $token, int $wbId): bool {
    $o = ms_portal_token_owner($pdo, $token);
    if (!$o['ok'] || $wbId <= 0 || (int)$o['client_id'] <= 0) return false;
    try {
        $st = $pdo->prepare("SELECT client_id FROM workbooks WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $st->execute([$wbId]);
        $wbCid = $st->fetchColumn();
        if ($wbCid === false) return false;
        return ((int)$wbCid === (int)$o['client_id']);
    } catch (PDOException $e) { return false; }
}

// Trello REST API key + token:
if (!defined('TRELLO_KEY'))   { $v = getenv('TRELLO_KEY');   define('TRELLO_KEY',   is_string($v) ? $v : ''); }
if (!defined('TRELLO_TOKEN')) { $v = getenv('TRELLO_TOKEN'); define('TRELLO_TOKEN', is_string($v) ? $v : ''); }

// ─── Carrier OAuth token cache (FedEx/UPS) ──────────────────────────────
// Both carriers issue short-lived bearer tokens from client credentials.
// We cache the token in app_state so we don't re-auth on every lookup.
function ms_oauth_token_cached(PDO $pdo, string $carrier): string {
    try {
        $s = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ? LIMIT 1");
        $s->execute(['oauth_token_' . $carrier]);
        $j = $s->fetchColumn();
        if ($j) {
            $d = json_decode($j, true);
            if (is_array($d) && !empty($d['token']) && (int)($d['expires_at'] ?? 0) > time() + 30) {
                return (string)$d['token'];
            }
        }
    } catch (PDOException $e) { /* fall through to re-auth */ }
    return '';
}
function ms_oauth_token_store(PDO $pdo, string $carrier, string $token, int $expiresAt): void {
    try {
        $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)")
            ->execute(['oauth_token_' . $carrier, json_encode(['token' => $token, 'expires_at' => $expiresAt])]);
    } catch (PDOException $e) { /* non-fatal: we just won't cache */ }
}
function ms_fedex_token(PDO $pdo): array {
    $cached = ms_oauth_token_cached($pdo, 'fedex');
    if ($cached !== '') return ['ok' => true, 'token' => $cached];
    if (FEDEX_CLIENT_ID === '' || FEDEX_CLIENT_SECRET === '') return ['ok' => false, 'error' => 'FedEx is not configured'];
    $ch = curl_init(FEDEX_API_BASE . '/oauth/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'client_credentials',
            'client_id'     => FEDEX_CLIENT_ID,
            'client_secret' => FEDEX_CLIENT_SECRET,
        ]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = $resp ? json_decode((string)$resp, true) : null;
    if (!is_array($d) || empty($d['access_token'])) return ['ok' => false, 'error' => 'FedEx auth failed (HTTP ' . $code . ')'];
    ms_oauth_token_store($pdo, 'fedex', $d['access_token'], time() + (int)($d['expires_in'] ?? 3600) - 60);
    return ['ok' => true, 'token' => (string)$d['access_token']];
}
function ms_ups_token(PDO $pdo): array {
    $cached = ms_oauth_token_cached($pdo, 'ups');
    if ($cached !== '') return ['ok' => true, 'token' => $cached];
    if (UPS_CLIENT_ID === '' || UPS_CLIENT_SECRET === '') return ['ok' => false, 'error' => 'UPS is not configured'];
    $ch = curl_init(UPS_API_BASE . '/security/v1/oauth/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_POSTFIELDS     => http_build_query(['grant_type' => 'client_credentials']),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode(UPS_CLIENT_ID . ':' . UPS_CLIENT_SECRET),
        ],
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $d = $resp ? json_decode((string)$resp, true) : null;
    if (!is_array($d) || empty($d['access_token'])) return ['ok' => false, 'error' => 'UPS auth failed (HTTP ' . $code . ')'];
    ms_oauth_token_store($pdo, 'ups', $d['access_token'], time() + (int)($d['expires_in'] ?? 14400) - 60);
    return ['ok' => true, 'token' => (string)$d['access_token']];
}
// UPS returns dates as YYYYMMDD and times as HHMMSS — humanize them.
function _ups_fmt_date(string $d): string {
    return preg_match('/^(\d{4})(\d{2})(\d{2})$/', $d, $m) ? "{$m[1]}-{$m[2]}-{$m[3]}" : $d;
}
function _ups_fmt_time(string $t): string {
    return preg_match('/^(\d{2})(\d{2})(\d{2})$/', $t, $m) ? "{$m[1]}:{$m[2]}" : '';
}

// ─────────────────────────────────────────────────────────────────────────
// Carrier tracking via the OFFICIAL APIs (DHL / FedEx / UPS) — authoritative
// JSON, no HTML scrape, no LLM. Shared by the `fetch_tracking_status` action
// (operator click / on-view refresh) AND the hourly `cron_refresh_tracking`
// job, so there is exactly ONE place that talks to each carrier.
// Returns one of:
//   ['status'=>'ok',          'data'=>[...]]   authoritative status pulled
//   ['status'=>'error',       'error'=>'…']    definitive failure (401/404/429) — do NOT scrape
//   ['status'=>'fallthrough', 'diag'=>'…']     no official API for this carrier, or a soft
//                                              failure — the caller may try the HTML scraper
// data shape: {status, location, eta, statusDate, events[], fetchedAt, carrier, trackingNumber, source}
function ms_fetch_tracking_official(string $carrier, string $tn, PDO $pdo): array {
    $carrier = strtolower(trim($carrier));
    $tn      = trim($tn);
    if ($carrier === '' || $tn === '') return ['status' => 'error', 'error' => 'carrier and tracking_number required'];
    if (!function_exists('curl_init'))  return ['status' => 'fallthrough', 'diag' => 'curl missing'];

    // ─── DHL Shipment Tracking – Unified API ───
    if ($carrier === 'dhl' && DHL_API_KEY !== '') {
        $ch = curl_init('https://api-eu.dhl.com/track/shipments?trackingNumber=' . urlencode($tn));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER     => ['Accept: application/json', 'DHL-API-Key: ' . DHL_API_KEY],
        ]);
        $apiResp = curl_exec($ch);
        $apiCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $apiCerr = curl_error($ch);
        curl_close($ch);
        $apiData = ($apiResp !== false) ? json_decode((string)$apiResp, true) : null;
        if ($apiCode === 429) return ['status' => 'error', 'error' => 'DHL API rate limit reached — try again shortly.'];
        if ($apiCode === 401 || $apiCode === 403) return ['status' => 'error', 'error' => 'DHL API key rejected (HTTP ' . $apiCode . '). Check DHL_API_KEY in api.local.php.'];
        if (is_array($apiData) && !empty($apiData['shipments'][0])) {
            $sh = $apiData['shipments'][0];
            $rawStatusCode = strtolower((string)($sh['status']['statusCode'] ?? ''));
            $rawStatusTxt  = (string)($sh['status']['status'] ?? ($sh['status']['description'] ?? ''));
            $statusMap = [
                'pre-transit' => 'Label Created', 'transit' => 'In Transit',
                'delivered' => 'Delivered', 'failure' => 'Exception', 'unknown' => 'Unknown',
            ];
            $statusPhrase = $statusMap[$rawStatusCode] ?? ($rawStatusTxt !== '' ? $rawStatusTxt : 'Unknown');
            $locParts = [];
            $addr = $sh['status']['location']['address'] ?? [];
            foreach (['addressLocality', 'countryCode'] as $k) { if (!empty($addr[$k])) $locParts[] = $addr[$k]; }
            $location = implode(', ', $locParts);
            // ETA lives in different places depending on the DHL service/stage:
            // the single estimatedTimeOfDelivery, a delivery TIME FRAME, a
            // details.* field, or (once delivered) the actual delivery stamp.
            // Read them in priority order so Express shipments that only expose
            // the time-frame still surface an ETA instead of a blank "—".
            $eta = (string)($sh['estimatedTimeOfDelivery'] ?? '');
            if ($eta === '' && !empty($sh['estimatedDeliveryTimeFrame']['estimatedThrough'])) $eta = (string)$sh['estimatedDeliveryTimeFrame']['estimatedThrough'];
            if ($eta === '' && !empty($sh['estimatedDeliveryTimeFrame']['estimatedFrom']))    $eta = (string)$sh['estimatedDeliveryTimeFrame']['estimatedFrom'];
            if ($eta === '' && isset($sh['details']) && is_array($sh['details'])) {
                foreach (['estimatedDeliveryDate', 'estimatedTimeOfDelivery', 'estimatedTimeOfDeliveryRemark'] as $dk) {
                    if (!empty($sh['details'][$dk]) && is_string($sh['details'][$dk])) { $eta = (string)$sh['details'][$dk]; break; }
                }
            }
            if ($eta === '' && $rawStatusCode === 'delivered') $eta = (string)($sh['status']['timestamp'] ?? '');
            $events = [];
            if (!empty($sh['events']) && is_array($sh['events'])) {
                foreach (array_slice($sh['events'], 0, 12) as $ev) {
                    if (!is_array($ev)) continue;
                    $evLoc = [];
                    $evAddr = $ev['location']['address'] ?? [];
                    foreach (['addressLocality', 'countryCode'] as $k) { if (!empty($evAddr[$k])) $evLoc[] = $evAddr[$k]; }
                    $events[] = [
                        'time'        => (string)($ev['timestamp'] ?? ''),
                        'location'    => implode(', ', $evLoc),
                        'description' => (string)($ev['description'] ?? ($ev['status'] ?? '')),
                    ];
                }
            }
            return ['status' => 'ok', 'data' => [
                'status' => $statusPhrase, 'location' => $location, 'eta' => $eta,
                'statusDate' => (string)($sh['status']['timestamp'] ?? ''),
                'events' => $events, 'fetchedAt' => date('c'),
                'carrier' => 'dhl', 'trackingNumber' => $tn, 'source' => 'dhl_api',
            ]];
        }
        if ($apiCode === 404) return ['status' => 'error', 'error' => 'DHL has no record of tracking number ' . $tn . ' yet.'];
        return ['status' => 'fallthrough', 'diag' => 'DHL API: HTTP ' . $apiCode . ($apiCerr ? " ({$apiCerr})" : '')];
    }

    // ─── FedEx Track API (OAuth2 client-credentials) ───
    if ($carrier === 'fedex' && FEDEX_CLIENT_ID !== '') {
        $tok = ms_fedex_token($pdo);
        if (!$tok['ok']) return ['status' => 'error', 'error' => $tok['error'] . ' — check FEDEX_CLIENT_ID / FEDEX_CLIENT_SECRET in api.local.php.'];
        $ch = curl_init(FEDEX_API_BASE . '/track/v1/trackingnumbers');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_POSTFIELDS => json_encode(['includeDetailedScans' => true, 'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => $tn]]]]),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok['token'], 'Content-Type: application/json', 'X-locale: en_US'],
        ]);
        $fResp = curl_exec($ch);
        $fCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $fData = ($fResp !== false) ? json_decode((string)$fResp, true) : null;
        $tr = $fData['output']['completeTrackResults'][0]['trackResults'][0] ?? null;
        if (is_array($tr) && empty($tr['error'])) {
            $statusPhrase = (string)($tr['latestStatusDetail']['statusByLocale'] ?? ($tr['latestStatusDetail']['description'] ?? 'Unknown'));
            $lp = [];
            $sl = $tr['latestStatusDetail']['scanLocation'] ?? [];
            foreach (['city', 'stateOrProvinceCode', 'countryCode'] as $k) { if (!empty($sl[$k])) $lp[] = $sl[$k]; }
            $location = implode(', ', $lp);
            $eta = '';
            foreach (($tr['dateAndTimes'] ?? []) as $dt) {
                $ty = $dt['type'] ?? '';
                if ($ty === 'ACTUAL_DELIVERY') { $eta = (string)($dt['dateTime'] ?? ''); break; }
                if ($ty === 'ESTIMATED_DELIVERY' && $eta === '') $eta = (string)($dt['dateTime'] ?? '');
            }
            $events = [];
            foreach (array_slice($tr['scanEvents'] ?? [], 0, 12) as $ev) {
                if (!is_array($ev)) continue;
                $el = $ev['scanLocation'] ?? []; $evl = [];
                foreach (['city', 'stateOrProvinceCode', 'countryCode'] as $k) { if (!empty($el[$k])) $evl[] = $el[$k]; }
                $events[] = ['time' => (string)($ev['date'] ?? ''), 'location' => implode(', ', $evl), 'description' => (string)($ev['eventDescription'] ?? ($ev['derivedStatus'] ?? ''))];
            }
            return ['status' => 'ok', 'data' => [
                'status' => $statusPhrase, 'location' => $location, 'eta' => $eta,
                'statusDate' => (string)($events[0]['time'] ?? ''), 'events' => $events, 'fetchedAt' => date('c'),
                'carrier' => 'fedex', 'trackingNumber' => $tn, 'source' => 'fedex_api',
            ]];
        }
        if ($fCode === 404 || (is_array($tr) && !empty($tr['error']))) return ['status' => 'error', 'error' => 'FedEx has no record of ' . $tn . ' yet.'];
        if ($fCode === 401 || $fCode === 403) return ['status' => 'error', 'error' => 'FedEx API rejected the request (HTTP ' . $fCode . '). Check credentials / app approval.'];
        return ['status' => 'fallthrough', 'diag' => 'FedEx API: HTTP ' . $fCode];
    }

    // ─── UPS Track API (OAuth2 client-credentials) ───
    if ($carrier === 'ups' && UPS_CLIENT_ID !== '') {
        $tok = ms_ups_token($pdo);
        if (!$tok['ok']) return ['status' => 'error', 'error' => $tok['error'] . ' — check UPS_CLIENT_ID / UPS_CLIENT_SECRET in api.local.php.'];
        $ch = curl_init(UPS_API_BASE . '/api/track/v1/details/' . urlencode($tn) . '?locale=en_US');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok['token'], 'Content-Type: application/json', 'transId: ' . bin2hex(random_bytes(8)), 'transactionSrc: marketsculpt'],
        ]);
        $uResp = curl_exec($ch);
        $uCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $uData = ($uResp !== false) ? json_decode((string)$uResp, true) : null;
        $pkg = $uData['trackResponse']['shipment'][0]['package'][0] ?? null;
        if (is_array($pkg)) {
            $statusPhrase = (string)($pkg['currentStatus']['description'] ?? 'Unknown');
            $acts = $pkg['activity'] ?? [];
            $location = '';
            if (!empty($acts[0]['location']['address'])) {
                $a = $acts[0]['location']['address']; $lp = [];
                foreach (['city', 'stateProvince', 'countryCode'] as $k) { if (!empty($a[$k])) $lp[] = $a[$k]; }
                $location = implode(', ', $lp);
            }
            $eta = '';
            foreach (($pkg['deliveryDate'] ?? []) as $dd) {
                $date = _ups_fmt_date((string)($dd['date'] ?? ''));
                if ($date === '') continue;
                $eta = $date;
                if (($dd['type'] ?? '') === 'DEL') break;
            }
            $events = [];
            foreach (array_slice($acts, 0, 12) as $ev) {
                if (!is_array($ev)) continue;
                $a = $ev['location']['address'] ?? []; $evl = [];
                foreach (['city', 'stateProvince', 'countryCode'] as $k) { if (!empty($a[$k])) $evl[] = $a[$k]; }
                $events[] = ['time' => trim(_ups_fmt_date((string)($ev['date'] ?? '')) . ' ' . _ups_fmt_time((string)($ev['time'] ?? ''))), 'location' => implode(', ', $evl), 'description' => (string)($ev['status']['description'] ?? '')];
            }
            return ['status' => 'ok', 'data' => [
                'status' => $statusPhrase, 'location' => $location, 'eta' => $eta,
                'statusDate' => (string)($events[0]['time'] ?? ''), 'events' => $events, 'fetchedAt' => date('c'),
                'carrier' => 'ups', 'trackingNumber' => $tn, 'source' => 'ups_api',
            ]];
        }
        if ($uCode === 404) return ['status' => 'error', 'error' => 'UPS has no record of ' . $tn . ' yet.'];
        if ($uCode === 401 || $uCode === 403) return ['status' => 'error', 'error' => 'UPS API rejected the request (HTTP ' . $uCode . '). Check credentials / app approval.'];
        return ['status' => 'fallthrough', 'diag' => 'UPS API: HTTP ' . $uCode];
    }

    return ['status' => 'fallthrough', 'diag' => 'no official API for ' . $carrier];
}

/* ══════════════════════════════════════════════════════════════════════
   PARKER cockpit — server-side brief engine.
   Reads Slack / email (IMAP) / Trello for each watched account, has Claude
   classify what needs attention, saves ms_parker_brief, and alerts Parker.
   Every source degrades gracefully when its creds are missing.
   ══════════════════════════════════════════════════════════════════════ */

// Split an account's comma/space-separated "email" field into addresses.
function parker_split_emails(string $raw): array {
    $parts = preg_split('/[,;\s]+/', $raw) ?: [];
    $out = [];
    foreach ($parts as $p) { $p = trim($p); if ($p !== '') $out[] = $p; }
    return $out;
}

// Search the mailbox for ANYTHING mentioning each watched client (by name)
// in the last week. Returns [{account, who, text, source:'email', ageHours}].
function parker_read_email(array $accounts): array {
    if (PARKER_MAIL_USER === '' || PARKER_MAIL_PASS === '') return [];
    if (!function_exists('imap_open')) return [];
    $names = [];
    foreach ($accounts as $a) { $n = trim((string)($a['name'] ?? '')); if ($n !== '') $names[] = $n; }
    if (!$names) return [];
    $host = PARKER_MAIL_HOST; $port = PARKER_MAIL_PORT;
    // SSL on 993, STARTTLS/plain otherwise. /novalidate-cert covers shared-host certs.
    $flags = $port === 993 ? '/imap/ssl/novalidate-cert' : '/imap/notls';
    $mailbox = '{' . $host . ':' . $port . $flags . '}INBOX';
    $imap = @imap_open($mailbox, PARKER_MAIL_USER, PARKER_MAIL_PASS, 0, 1);
    if (!$imap) {
        $GLOBALS['parker_email_diag'] = 'connect-failed: ' . substr((string)imap_last_error(), 0, 160) . ' (host=' . $host . ':' . $port . ')';
        return [];
    }
    $GLOBALS['parker_email_diag'] = 'connected to ' . $host . ':' . $port;
    $out = [];
    $sinceDate = date('d-M-Y', strtotime('-7 days'));
    foreach ($names as $n) {
        // TEXT searches the whole message (headers + body) for the client
        // name — catches mail from them, about them, or cc'ing them.
        $q = 'TEXT "' . str_replace('"', '', $n) . '" SINCE "' . $sinceDate . '"';
        $ids = @imap_search($imap, $q, SE_UID);
        if (!is_array($ids)) continue;
        rsort($ids);
        foreach (array_slice($ids, 0, 10) as $uid) {
            $hdr = @imap_fetch_overview($imap, (string)$uid, FT_UID);
            if (!is_array($hdr) || !isset($hdr[0])) continue;
            $o = $hdr[0];
            $subj = isset($o->subject) ? imap_utf8($o->subject) : '(no subject)';
            $from = isset($o->from) ? imap_utf8($o->from) : '';
            // Skip the cockpit's own "Your Account Brief" emails — they land
            // in this inbox and mention the client names, so they'd otherwise
            // re-ingest themselves into the next brief.
            if (stripos($subj, 'Your Account Brief') !== false) continue;
            $ts   = isset($o->date) ? strtotime($o->date) : time();
            $ageH = max(0, (int)round((time() - $ts) / 3600));
            $seen = !empty($o->seen);
            // Build the reply recipient list (sender + to + cc, minus Parker)
            // so a one-click reply hits everyone on the thread.
            $recips = [];
            $hi = @imap_headerinfo($imap, imap_msgno($imap, $uid));
            if ($hi) {
                foreach (['from', 'to', 'cc'] as $hk) {
                    foreach (($hi->$hk ?? []) as $ao) {
                        if (empty($ao->mailbox) || empty($ao->host) || strpos((string)$ao->host, '.') === false) continue;
                        $addr = strtolower($ao->mailbox . '@' . $ao->host);
                        if ($addr === strtolower(PARKER_MAIL_USER)) continue;
                        $recips[$addr] = true;
                    }
                }
            }
            $out[] = [
                'account'  => $n,
                'who'      => $from,
                'text'     => $subj . ($seen ? '' : ' (unread)'),
                'source'   => 'email',
                'ageHours' => $ageH,
                'replyTo'  => implode(',', array_keys($recips)),
                'subject'  => $subj,
            ];
        }
    }
    @imap_close($imap);
    return $out;
}

// ─── ShipStation legacy API (ssapi.shipstation.com) ──────────────────────
function ms_shipstation_configured(): bool {
    return defined('SHIPSTATION_API_KEY') && SHIPSTATION_API_KEY !== ''
        && defined('SHIPSTATION_API_SECRET') && SHIPSTATION_API_SECRET !== '';
}
// Perform a ShipStation API request. Returns ['ok'=>bool,'status'=>int,'data'=>array,'error'=>string].
function ms_shipstation_request(string $method, string $path, $body = null): array {
    if (!ms_shipstation_configured()) return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'ShipStation not configured'];
    if (!function_exists('curl_init')) return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'curl unavailable'];
    $url = 'https://ssapi.shipstation.com' . $path;
    $auth = base64_encode(SHIPSTATION_API_KEY . ':' . SHIPSTATION_API_SECRET);
    $headers = ['Authorization: Basic ' . $auth, 'Content-Type: application/json', 'Accept: application/json'];
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    if ($raw === false) { $e = curl_error($ch); curl_close($ch); return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $e ?: 'request failed']; }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode($raw, true);
    $ok = $status >= 200 && $status < 300;
    $err = '';
    if (!$ok) {
        $parts = [];
        if (is_array($data)) {
            if (!empty($data['Message']))          $parts[] = $data['Message'];
            if (!empty($data['ExceptionMessage']))  $parts[] = $data['ExceptionMessage'];
            // ModelState holds per-field validation messages.
            if (!empty($data['ModelState']) && is_array($data['ModelState'])) {
                foreach ($data['ModelState'] as $field => $msgs) {
                    $parts[] = (is_array($msgs) ? implode('; ', $msgs) : (string)$msgs);
                }
            }
        }
        if (!$parts) $parts[] = 'HTTP ' . $status . ' — ' . substr(trim((string)$raw), 0, 300);
        $err = 'HTTP ' . $status . ': ' . implode(' | ', $parts);
    }
    return ['ok' => $ok, 'status' => $status, 'data' => $data, 'error' => $err];
}
// Map a To-China sample record to a ShipStation createorder payload.
function ms_shipstation_order_payload(array $s): array {
    $ship = is_array($s['ship'] ?? null) ? $s['ship'] : [];
    $to = is_array($ship['to'] ?? null) ? $ship['to'] : [];
    $wt = is_array($ship['weight'] ?? null) ? $ship['weight'] : [];
    $dm = is_array($ship['dims'] ?? null) ? $ship['dims'] : [];
    $cu = is_array($ship['customs'] ?? null) ? $ship['customs'] : [];
    $from = is_array($ship['from'] ?? null) ? $ship['from'] : [];
    $existing = is_array($s['shipstation'] ?? null) ? $s['shipstation'] : [];
    $orderNumber = trim((string)($s['orderNumber'] ?? '')) ?: ($existing['orderNumber'] ?? ('TC-' . strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', (string)($s['id'] ?? '')), 0, 12))));
    $qty = (int) max(1, (float)($cu['qty'] ?? $s['qty'] ?? 1));
    $num = function ($v) { $f = (float) preg_replace('/[^0-9.\-]/', '', (string)$v); return $f; };
    $addr = function (array $a, string $fallbackName) use (&$addr) {
        return array_filter([
            'name'       => ($a['name'] ?? '') ?: (($a['company'] ?? '') ?: $fallbackName),
            'company'    => $a['company'] ?? '',
            'street1'    => $a['street1'] ?? '',
            'street2'    => $a['street2'] ?? '',
            'city'       => $a['city'] ?? '',
            'state'      => $a['state'] ?? '',
            'postalCode' => $a['postal'] ?? '',
            'country'    => $a['country'] ?? '',
            'phone'      => $a['phone'] ?? '',
        ], function ($v) { return $v !== '' && $v !== null; });
    };
    // ShipStation createorder REQUIRES both billTo and shipTo (each needs a name).
    $payload = [
        'orderNumber'  => $orderNumber,
        'orderDate'    => gmdate('Y-m-d\TH:i:s.0000000'),
        'orderStatus'  => 'awaiting_shipment',
        'billTo'       => $addr($from, 'Market Sculpt') ?: ['name' => 'Market Sculpt'],
        'shipTo'       => ($addr($to, 'Factory') + ['country' => ($to['country'] ?: 'CN')]),
        'items'        => [[
            'name'      => ($cu['desc'] ?: ($s['item'] ?? 'Sample')),
            'quantity'  => $qty,
            'unitPrice' => $num($cu['value'] ?? 0),
        ]],
    ];
    if (trim((string)($to['email'] ?? '')) !== '') $payload['customerEmail'] = $to['email'];
    if (($wt['value'] ?? '') !== '') $payload['weight'] = ['value' => $num($wt['value']), 'units' => ($wt['unit'] ?: 'ounces')];
    if (($dm['l'] ?? '') !== '' || ($dm['w'] ?? '') !== '' || ($dm['h'] ?? '') !== '') {
        $payload['dimensions'] = ['length' => $num($dm['l'] ?? 0), 'width' => $num($dm['w'] ?? 0), 'height' => $num($dm['h'] ?? 0), 'units' => ($dm['unit'] ?: 'inches')];
    }
    $payload['internationalOptions'] = [
        'contents'     => 'sample',
        'customsItems' => [array_filter([
            'description'          => ($cu['desc'] ?: ($s['item'] ?? 'Sample')),
            'quantity'             => $qty,
            'value'                => $num($cu['value'] ?? 0),
            'harmonizedTariffCode' => $cu['hs'] ?? '',
            'countryOfOrigin'      => $cu['origin'] ?: 'US',
        ], function ($v) { return $v !== '' && $v !== null; })],
    ];
    // NOTE: neither carrierCode nor serviceCode is sent to createorder. Once a
    // carrierCode is present ShipStation also demands a valid serviceCode for
    // it ("Invalid serviceCode"), which varies per carrier. The order is created
    // awaiting_shipment and the carrier + rate are chosen in ShipStation at
    // label time. The carrier is still stored on our sample for tracking.
    // Assign to the chosen ShipStation store (e.g. Market Sculpt 3PL).
    $storeId = $s['storeId'] ?? ($existing['storeId'] ?? '');
    if ($storeId !== '' && $storeId !== null) $payload['advancedOptions'] = ['storeId' => (int) $storeId];
    return $payload;
}
// Pull the useful status/tracking fields out of a ShipStation order + its shipments.
function ms_shipstation_status_from(array $order, ?array $shipment = null): array {
    $out = [
        'orderId'     => $order['orderId'] ?? null,
        'orderKey'    => $order['orderKey'] ?? null,
        'orderNumber' => $order['orderNumber'] ?? null,
        'status'      => $order['orderStatus'] ?? null,
        'lastSyncAt'  => gmdate('c'),
    ];
    if ($shipment) {
        $out['carrier']        = $shipment['carrierCode'] ?? null;
        $out['service']        = $shipment['serviceCode'] ?? null;
        $out['trackingNumber'] = $shipment['trackingNumber'] ?? null;
        $out['shipDate']       = $shipment['shipDate'] ?? null;
        $out['estDelivery']    = $shipment['estimatedDeliveryDate'] ?? ($shipment['deliveryDate'] ?? null);
    }
    return array_filter($out, function ($v) { return $v !== null; });
}

// Small Slack Web API GET helper. Defaults to the bot token; pass a token
// (e.g. the user token for search.messages) to override.
function parker_slack_api(string $method, array $params, ?string $token = null): ?array {
    $token = $token ?? SLACK_BOT_TOKEN;
    if ($token === '' || !function_exists('curl_init')) return null;
    $url = 'https://slack.com/api/' . $method . '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $d = $resp ? json_decode($resp, true) : null;
    return is_array($d) ? $d : null;
}

// Pull a Slack channel id out of whatever Parker pasted (a channel id like
// C0C5CLFL8RL, a huddle/archives URL containing one, or a #name we search).
function parker_slack_channel_id(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    if (preg_match('/\b([CG][A-Z0-9]{8,})\b/', $raw, $m)) return $m[1]; // id or URL w/ id
    return ''; // a bare #name would need a lookup; handled by search fallback
}

// Resolve a Slack channel reference to a channel id. Accepts a raw id (C…/G…),
// or a #name / bare name which is looked up via conversations.list (bot token;
// needs channels:read + groups:read). Returns '' if not found.
function slack_resolve_channel_id(string $raw): string {
    $raw = trim($raw);
    if ($raw === '') return '';
    $direct = parker_slack_channel_id($raw);
    if ($direct !== '') return $direct;
    $name = ltrim($raw, '#');
    $name = strtolower(trim($name));
    if ($name === '') return '';
    $cursor = '';
    for ($i = 0; $i < 10; $i++) { // up to ~10k channels
        $params = ['types' => 'public_channel,private_channel', 'limit' => 1000, 'exclude_archived' => 'true'];
        if ($cursor !== '') $params['cursor'] = $cursor;
        $r = parker_slack_api('conversations.list', $params);
        if (!is_array($r) || empty($r['ok'])) break;
        foreach (($r['channels'] ?? []) as $c) {
            if (strtolower((string)($c['name'] ?? '')) === $name) return (string)($c['id'] ?? '');
        }
        $cursor = $r['response_metadata']['next_cursor'] ?? '';
        if ($cursor === '') break;
    }
    return '';
}

// Upload raw PDF bytes to a Slack channel via the modern external-upload flow
// (getUploadURLExternal → PUT the bytes → completeUploadExternal + share).
// Reusable by slack_send_invoice and the server-side approve_quote handler.
// Returns ['ok'=>bool, 'error'=>?string].
function ms_slack_upload_pdf(string $pdfBytes, string $filename, string $comment, string $channelRaw): array {
    if (!defined('SLACK_BOT_TOKEN') || SLACK_BOT_TOKEN === '' || !function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Slack not configured'];
    }
    if (strlen($pdfBytes) < 100) return ['ok' => false, 'error' => 'empty pdf'];
    $fn = preg_replace('/[^A-Za-z0-9._-]+/', '-', ($filename !== '' ? $filename : 'quote.pdf'));
    if (!preg_match('/\.pdf$/i', $fn)) $fn .= '.pdf';
    $chId = slack_resolve_channel_id($channelRaw);
    if ($chId === '') return ['ok' => false, 'error' => 'channel not found'];
    $len = strlen($pdfBytes);
    $u = parker_slack_api('files.getUploadURLExternal', ['filename' => $fn, 'length' => $len]);
    if (!is_array($u) || empty($u['ok']) || empty($u['upload_url']) || empty($u['file_id'])) {
        return ['ok' => false, 'error' => 'upload init failed: ' . ($u['error'] ?? 'unknown')];
    }
    $tmp = tempnam(sys_get_temp_dir(), 'qpf');
    file_put_contents($tmp, $pdfBytes);
    $ch = curl_init($u['upload_url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => ['file' => new CURLFile($tmp, 'application/pdf', $fn)],
        CURLOPT_TIMEOUT        => 40,
    ]);
    curl_exec($ch);
    $upCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    @unlink($tmp);
    if ($upCode < 200 || $upCode >= 300) return ['ok' => false, 'error' => 'file upload HTTP ' . $upCode];
    $payload = json_encode([
        'files'           => [['id' => $u['file_id'], 'title' => $fn]],
        'channel_id'      => $chId,
        'initial_comment' => $comment,
    ]);
    $ch = curl_init('https://slack.com/api/files.completeUploadExternal');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . SLACK_BOT_TOKEN, 'Content-Type: application/json; charset=utf-8'],
        CURLOPT_TIMEOUT        => 20,
    ]);
    $done = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    return ['ok' => is_array($done) && !empty($done['ok']), 'error' => is_array($done) ? ($done['error'] ?? null) : 'no response'];
}

// Find recent Slack messages mentioning each watched client. Prefers a
// workspace-wide name SEARCH (needs SLACK_USER_TOKEN, since search.messages
// is user-token-only); otherwise falls back to reading a specific channel
// id stored on the account (bot token).
function parker_read_slack(array $accounts): array {
    $haveUser = defined('SLACK_USER_TOKEN') && SLACK_USER_TOKEN !== '';
    if (SLACK_BOT_TOKEN === '' && !$haveUser) return [];
    $out = [];
    static $userCache = [];
    $uname = function ($uid) use (&$userCache) {
        if ($uid === '') return '';
        if (isset($userCache[$uid])) return $userCache[$uid];
        $u = parker_slack_api('users.info', ['user' => $uid]);
        $n = $u['user']['real_name'] ?? ($u['user']['name'] ?? $uid);
        return $userCache[$uid] = $n;
    };
    foreach ($accounts as $a) {
        $acctName = trim((string)($a['name'] ?? ''));
        if ($acctName === '') continue;

        if ($haveUser) {
            // Workspace-wide search for anything mentioning the client.
            $after = date('Y-m-d', strtotime('-7 days'));
            $r = parker_slack_api('search.messages', [
                'query' => '"' . $acctName . '" after:' . $after,
                'count' => 10,
                'sort'  => 'timestamp',
            ], SLACK_USER_TOKEN);
            if (is_array($r) && empty($r['ok'])) {
                $GLOBALS['parker_slack_diag'] = 'user-search error: ' . ($r['error'] ?? 'unknown');
            } else {
                $GLOBALS['parker_slack_diag'] = 'user-search ok: ' . count($r['messages']['matches'] ?? []) . ' matches for "' . $acctName . '"';
            }
            $matches = $r['messages']['matches'] ?? [];
            if (is_array($matches)) {
                foreach ($matches as $m) {
                    $txt = trim((string)($m['text'] ?? ''));
                    if ($txt === '') continue;
                    if (stripos($txt, 'your account brief') !== false) continue; // our own brief DM
                    $ts = (float)($m['ts'] ?? 0);
                    $out[] = [
                        'account'  => $acctName,
                        'who'      => (string)($m['username'] ?? ($m['user'] ?? '')),
                        'text'     => mb_substr($txt, 0, 240),
                        'source'   => 'slack',
                        'link'     => (string)($m['permalink'] ?? ''),
                        'ageHours' => $ts > 0 ? max(0, (int)round((time() - $ts) / 3600)) : null,
                    ];
                }
            }
            continue;
        }

        // Fallback: read a specific channel id if one is stored on the account.
        $chId = parker_slack_channel_id((string)($a['slack'] ?? ''));
        if ($chId === '') continue;
        $h = parker_slack_api('conversations.history', ['channel' => $chId, 'oldest' => (string)(time() - 7 * 86400), 'limit' => 30]);
        if (!is_array($h) || empty($h['ok']) || empty($h['messages'])) continue;
        $count = 0;
        foreach ($h['messages'] as $m) {
            if (!empty($m['bot_id']) || ($m['subtype'] ?? '') === 'channel_join') continue;
            $txt = trim((string)($m['text'] ?? ''));
            if ($txt === '') continue;
            if (stripos($txt, 'your account brief') !== false) continue; // our own brief
            $ts = (float)($m['ts'] ?? 0);
            $out[] = [
                'account'  => $acctName,
                'who'      => $uname((string)($m['user'] ?? '')),
                'text'     => mb_substr($txt, 0, 240),
                'source'   => 'slack',
                'ageHours' => $ts > 0 ? max(0, (int)round((time() - $ts) / 3600)) : null,
            ];
            if (++$count >= 6) break;
        }
    }
    return $out;
}

// Pull a Trello board id from a board/invite URL.
function parker_trello_board_id(string $raw): string {
    if (preg_match('#/b/([0-9a-zA-Z]+)#', $raw, $m)) return $m[1];
    if (preg_match('#/invite/b/([0-9a-zA-Z]+)#', $raw, $m)) return $m[1];
    return '';
}

// Tiny Trello REST GET helper (adds key/token).
function parker_trello_get(string $path, array $params = []) {
    if (!function_exists('curl_init')) return null;
    $params['key'] = TRELLO_KEY; $params['token'] = TRELLO_TOKEN;
    $url = 'https://api.trello.com/1/' . $path . '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12]);
    $resp = curl_exec($ch);
    curl_close($ch);
    return $resp ? json_decode($resp, true) : null;
}
// List (column) name for an id, cached.
function parker_trello_list_name(string $idList): string {
    static $cache = [];
    if ($idList === '') return '';
    if (isset($cache[$idList])) return $cache[$idList];
    $l = parker_trello_get('lists/' . $idList, ['fields' => 'name']);
    return $cache[$idList] = (is_array($l) ? (string)($l['name'] ?? '') : '');
}
// When did this card enter its CURRENT list? Looks at move actions, newest
// first; falls back to the card's creation time (encoded in its id).
function parker_trello_entered_ts(string $cardId, string $idList): int {
    if ($cardId !== '' && $idList !== '') {
        $acts = parker_trello_get('cards/' . $cardId . '/actions', ['filter' => 'updateCard', 'limit' => 50]);
        if (is_array($acts)) {
            foreach ($acts as $a) { // newest first
                $after = $a['data']['listAfter']['id'] ?? '';
                if ($after !== '' && $after === $idList) return (int)strtotime((string)($a['date'] ?? '')) ?: 0;
            }
        }
    }
    $hex = substr($cardId, 0, 8); // Trello ids embed the creation unix time
    return ctype_xdigit($hex) ? (int)hexdec($hex) : 0;
}

// Search ALL of Parker's Trello (every board the token can see) for cards
// mentioning each watched client by name — no per-account board needed.
function parker_read_trello(array $accounts): array {
    if (TRELLO_KEY === '' || TRELLO_TOKEN === '' || !function_exists('curl_init')) return [];
    $out = [];
    foreach ($accounts as $a) {
        $name = trim((string)($a['name'] ?? ''));
        if ($name === '') continue;
        $url = 'https://api.trello.com/1/search?' . http_build_query([
            'key' => TRELLO_KEY, 'token' => TRELLO_TOKEN,
            'query' => $name,
            'modelTypes' => 'cards',
            'cards_limit' => 15,
            'card_fields' => 'name,due,url,shortUrl,idList,dateLastActivity',
            'partial' => 'false',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
        $resp = curl_exec($ch);
        curl_close($ch);
        $data = $resp ? json_decode($resp, true) : null;
        $cards = (is_array($data) && isset($data['cards'])) ? $data['cards'] : [];
        if (!is_array($cards)) continue;
        foreach (array_slice($cards, 0, 15) as $c) {
            if (!is_array($c)) continue;
            $cardName = (string)($c['name'] ?? '');
            if ($cardName === '') continue;
            $idList    = (string)($c['idList'] ?? '');
            $listName  = parker_trello_list_name($idList);
            $enteredTs = parker_trello_entered_ts((string)($c['id'] ?? ''), $idList);
            $daysInCol = $enteredTs > 0 ? max(0, (int)floor((time() - $enteredTs) / 86400)) : null;
            $due = $c['due'] ?? '';
            // Keep text = the card/task name; column + time ride as structured
            // fields (list / daysInColumn) so the UI can render a badge.
            $text = $cardName . ($due ? ' (due ' . date('M j', strtotime($due)) . ')' : '');
            // Action nudge based on how long it's been parked in the column.
            $sugg = '';
            $col = $listName !== '' ? '"' . $listName . '"' : 'its column';
            if ($daysInCol !== null) {
                if ($daysInCol > 180)     $sugg = 'Parked in ' . $col . ' ' . $daysInCol . 'd — confirm it\'s still active or archive it.';
                elseif ($daysInCol > 60)  $sugg = 'Stuck in ' . $col . ' ' . $daysInCol . 'd — chase an update or move it forward.';
                elseif ($daysInCol > 30)  $sugg = 'In ' . $col . ' ' . $daysInCol . 'd — nudge it along or set a next step.';
            }
            $out[] = [
                'account'  => $name,
                'who'      => 'Trello',
                'text'     => $text,
                'source'   => 'trello',
                'link'     => (string)($c['url'] ?? ($c['shortUrl'] ?? '')),
                'suggestion' => $sugg,
                'list'     => $listName,
                'daysInColumn' => $daysInCol,
                'ageHours' => $daysInCol !== null ? $daysInCol * 24 : null,
            ];
        }
    }
    return $out;
}

// Classify raw candidate items into the four cockpit buckets.
// Trello cards are bucketed DETERMINISTICALLY in PHP (so their structured
// list/daysInColumn fields always survive for the UI badge); only messages
// (email/slack) go through Claude. Falls back to a heuristic without AI.
function parker_classify(array $items): array {
    $empty = ['urgentToday' => [], 'thisWeek' => [], 'needsReply' => [], 'trending' => []];
    if (!$items) return $empty;

    // Split Trello (tasks) from messages.
    $trello = [];
    $msgs   = [];
    foreach ($items as $it) {
        if (($it['source'] ?? '') === 'trello') $trello[] = $it; else $msgs[] = $it;
    }

    // Messages → AI classification (or heuristic).
    $out = $empty;
    $aiOk = false;
    if ($msgs && ANTHROPIC_API_KEY !== '') {
        $system = "You are an account manager's assistant. You are given raw recent Slack/email MESSAGES across client accounts. "
            . "Return ONLY JSON: {\"urgentToday\":[],\"thisWeek\":[],\"needsReply\":[],\"trending\":[]}. "
            . "Each array item: {\"_id\":number,\"account\":string,\"text\":concise action-oriented one-liner,\"who\":string,\"source\":\"slack\"|\"email\",\"ageHours\":number|null,\"suggestion\":string}. "
            . "Copy each input item's \"_id\" through UNCHANGED (it links your output back to the source message). "
            . "suggestion = a specific, ready-to-use recommendation of what Parker should reply or do next — one short sentence, concrete (e.g. 'Reply confirming the 2,000-unit reorder and ask for their PO number' or 'Send the updated quote and propose a Thursday call'). "
            . "Include a useful suggestion for EVERY item in urgentToday, needsReply, AND thisWeek. For trending it's optional (empty string if none). "
            . "needsReply = a message where the client is waiting on Parker to respond (question/request, or the last message is theirs). "
            . "urgentToday = needs action today (time-sensitive, overdue reply). thisWeek = soft follow-ups / non-urgent. "
            . "trending = short patterns (repeated topics, rising volume, sentiment) — usually 0-3 items. "
            . "Each item in ONE bucket only. Drop newsletters/receipts/automated noise entirely. Max ~10 per bucket.";
        // Tag each message with an id so we can re-attach reply recipients
        // (which the model doesn't echo) after classification.
        $indexed = [];
        foreach (array_slice($msgs, 0, 40) as $i => $m) { $m['_id'] = $i; $indexed[] = $m; }
        $r = ms_anthropic_send($system, json_encode($indexed), 4000);
        $GLOBALS['parker_ai_raw'] = !empty($r['ok']) ? substr((string)$r['text'], 0, 1200) : ('ERR: ' . ($r['error'] ?? '?'));
        if (!empty($r['ok'])) {
            $t = trim((string)$r['text']);
            $t = preg_replace('#^```(?:json)?\s*#i', '', $t);
            $t = preg_replace('#\s*```$#', '', $t);
            $p = json_decode($t, true);
            if (is_array($p)) {
                // Re-attach reply recipients/subject/link from the source
                // message (matched by _id) — the model doesn't echo them.
                $enrich = function ($arr) use ($indexed) {
                    $out = [];
                    foreach ((array)$arr as $it) {
                        if (!is_array($it)) continue;
                        $id = $it['_id'] ?? null;
                        if ($id !== null && isset($indexed[$id])) {
                            $src = $indexed[$id];
                            if (!empty($src['replyTo'])) $it['replyTo'] = $src['replyTo'];
                            if (!empty($src['subject'])) $it['subject'] = $src['subject'];
                            if (empty($it['link']) && !empty($src['link'])) $it['link'] = $src['link'];
                        }
                        unset($it['_id']);
                        $out[] = $it;
                    }
                    return $out;
                };
                $out = [
                    'urgentToday' => $enrich($p['urgentToday'] ?? []),
                    'thisWeek'    => $enrich($p['thisWeek'] ?? []),
                    'needsReply'  => $enrich($p['needsReply'] ?? []),
                    'trending'    => $enrich($p['trending'] ?? []),
                ];
                $aiOk = true;
            }
        }
    }
    if (!$aiOk) {
        // Heuristic: messages → needsReply (recent also urgent).
        foreach ($msgs as $it) {
            $out['needsReply'][] = $it;
            $age = $it['ageHours'] ?? null;
            if ($age !== null && (int)$age <= 24) $out['urgentToday'][] = $it;
        }
    }

    // Trello cards → always This week; the colored column badge (red + ⚠
    // for >30d) conveys staleness visually without flooding Urgent today.
    // Most-stuck first so the worst offenders rise to the top.
    usort($trello, function ($a, $b) {
        return (int)($b['daysInColumn'] ?? 0) <=> (int)($a['daysInColumn'] ?? 0);
    });
    foreach ($trello as $t) $out['thisWeek'][] = $t;
    return $out;
}

// Extract structured highlights from an uploaded meeting transcript/summary
// (e.g. a Plaud export). Returns summary + highlights + followUps + action
// items + order dates. Uses Claude; empty structure on failure.
function parker_extract_meeting(string $text): array {
    $empty = ['title' => '', 'summary' => '', 'highlights' => [], 'followUps' => [], 'actionItems' => [], 'orderDates' => []];
    $text = trim($text);
    if ($text === '' || ANTHROPIC_API_KEY === '') return $empty;
    $system = "You extract structured highlights from a meeting transcript or summary for a product-sourcing account manager (Parker). "
        . "Return ONLY JSON (no markdown): {\"title\":string,\"summary\":string,\"highlights\":[string],\"followUps\":[{\"text\":string,\"suggestion\":string}],\"actionItems\":[{\"text\":string,\"owner\":string,\"due\":string}],\"orderDates\":[{\"item\":string,\"date\":string}]}. "
        . "title = a short meeting title if not obvious leave empty. summary = 2-3 sentence overview. highlights = key decisions/points (short). "
        . "followUps = things Parker must follow up on, each with a concrete suggestion of what to do/say. "
        . "actionItems = concrete tasks (owner = who owns it if stated, due = date or timeframe if stated else empty). "
        . "orderDates = any reorder / production / ship / in-hand dates mentioned (item + the date or timeframe). "
        . "Be concise and faithful — do NOT invent anything not supported by the text. Use empty arrays where nothing applies.";
    $r = ms_anthropic_send($system, mb_substr($text, 0, 60000), 3500);
    if (empty($r['ok'])) return $empty;
    $t = trim((string)$r['text']);
    $t = preg_replace('#^```(?:json)?\s*#i', '', $t);
    $t = preg_replace('#\s*```$#', '', $t);
    $p = json_decode($t, true);
    if (!is_array($p)) return $empty;
    // Normalize.
    $strs = function ($a) { $o = []; if (is_array($a)) foreach ($a as $x) { if (is_string($x) && trim($x) !== '') $o[] = trim($x); } return $o; };
    $objs = function ($a, array $keys) {
        $o = [];
        if (is_array($a)) foreach ($a as $x) {
            if (!is_array($x)) continue;
            $row = [];
            foreach ($keys as $k) $row[$k] = (string)($x[$k] ?? '');
            if (trim(implode('', $row)) !== '') $o[] = $row;
        }
        return $o;
    };
    return [
        'title'       => (string)($p['title'] ?? ''),
        'summary'     => (string)($p['summary'] ?? ''),
        'highlights'  => $strs($p['highlights'] ?? []),
        'followUps'   => $objs($p['followUps'] ?? [], ['text', 'suggestion']),
        'actionItems' => $objs($p['actionItems'] ?? [], ['text', 'owner', 'due']),
        'orderDates'  => $objs($p['orderDates'] ?? [], ['item', 'date']),
    ];
}

// Compute reorder nudges server-side (for the 8am brief): for each watched
// account, work out the next order date (explicit override, else last order
// + cadence) and, once we're within the account's lead window, surface it so
// Parker gets an advance heads-up to start the reorder conversation. Also
// includes manual/meeting reminders. Returns [{bucket, item}].
function parker_reorder_items(PDO $pdo, array $accounts): array {
    $read = function ($k) use ($pdo) {
        $s = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
        $s->execute([$k]); $v = $s->fetchColumn();
        $d = $v ? json_decode($v, true) : []; return is_array($d) ? $d : [];
    };
    $orders = $read('ms_orders');
    $ships  = $read('ms_shipments');
    $manual = $read('ms_parker_reorders');
    $today  = strtotime('today');
    $match  = function ($cn, $acct) { if (!$cn || !$acct) return false; $cn = mb_strtolower((string)$cn); $acct = mb_strtolower((string)$acct); return $cn === $acct || mb_strpos($cn, $acct) !== false; };
    $out = [];

    foreach ($accounts as $a) {
        $name = trim((string)($a['name'] ?? '')); if ($name === '') continue;
        // Last order/received date for this client.
        $lastTs = 0;
        foreach ($orders as $o) {
            if (!is_array($o)) continue;
            $belongs = $match($o['clientName'] ?? '', $name);
            if (!$belongs) foreach (($o['entries'] ?? []) as $e) { if ($match($e['clientName'] ?? '', $name)) { $belongs = true; break; } }
            if (!$belongs) continue;
            $d = strtotime((string)($o['dateCreated'] ?? ($o['createdAt'] ?? ''))); if ($d && $d > $lastTs) $lastTs = $d;
        }
        foreach ($ships as $s) {
            if (!is_array($s) || !in_array($s['status'] ?? '', ['delivered', 'received'], true)) continue;
            $belongs = false;
            foreach (($s['entries'] ?? []) as $e) { if ($match($e['clientName'] ?? '', $name)) { $belongs = true; break; } }
            if (!$belongs) foreach (($s['sampleEntries'] ?? []) as $e) { if ($match($e['clientName'] ?? '', $name)) { $belongs = true; break; } }
            if (!$belongs) continue;
            $d = strtotime((string)($s['receivedAt'] ?? ($s['deliveredOn'] ?? ''))); if ($d && $d > $lastTs) $lastTs = $d;
        }
        // Reorder plans (new multi-plan model); fall back to legacy single
        // fields if an account hasn't been migrated yet.
        $plans = (isset($a['reorderPlans']) && is_array($a['reorderPlans'])) ? $a['reorderPlans'] : [];
        if (!$plans && (!empty($a['reorderEvery']) || !empty($a['nextOrderDate']) || !empty($a['reorderWhat']))) {
            $plans = [[
                'every' => $a['reorderEvery'] ?? '', 'unit' => $a['reorderUnit'] ?? 'weeks',
                'nextDate' => $a['nextOrderDate'] ?? '', 'leadDays' => $a['reorderLeadDays'] ?? 14,
                'what' => $a['reorderWhat'] ?? '',
            ]];
        }
        foreach ($plans as $p) {
            $mode = $p['mode'] ?? (!empty($p['nextDate']) ? 'date' : 'recurring');
            $nextTs = 0;
            if ($mode === 'date') {
                $nextTs = !empty($p['nextDate']) ? strtotime((string)$p['nextDate']) : 0;
            } else {
                $every = (int)($p['every'] ?? 0); $unit = $p['unit'] ?? 'weeks';
                if ($every > 0 && $lastTs > 0) {
                    // Roll forward from the last order so a recurring cadence
                    // always points at the NEXT upcoming occurrence.
                    $nextTs = $lastTs; $guard = 0;
                    do {
                        if ($unit === 'months')   $nextTs = strtotime('+' . $every . ' months', $nextTs);
                        elseif ($unit === 'days') $nextTs += $every * 86400;
                        else                      $nextTs += $every * 7 * 86400;
                    } while ($nextTs < $today && $guard++ < 400);
                }
            }
            if (!$nextTs) continue;
            $lead = (isset($p['leadDays']) && $p['leadDays'] !== '') ? (int)$p['leadDays'] : 14;
            // Lead can be days/weeks/months ("the N-month conversation ordeal") —
            // convert to days so the nudge fires early enough to START in time.
            $lunit = $p['leadUnit'] ?? 'days';
            if ($lunit === 'months') $lead *= 30; elseif ($lunit === 'weeks') $lead *= 7;
            if ($lead < 0) $lead = 0;
            $daysUntil = (int)floor(($nextTs - $today) / 86400);
            if ($daysUntil > $lead) continue; // not in the lead window yet
            $dateStr = date('M j, Y', $nextTs);
            $when = $daysUntil < 0 ? ('overdue ' . (-$daysUntil) . 'd') : ($daysUntil === 0 ? 'today' : ('in ' . $daysUntil . 'd'));
            $what = trim((string)($p['what'] ?? ''));
            $out[] = ['bucket' => ($daysUntil <= 2 ? 'urgentToday' : 'thisWeek'), 'item' => [
                'account'    => $name, 'source' => 'reorder',
                'text'       => "Next order due {$dateStr} ({$when})" . ($what !== '' ? " — {$what}" : '') . " — time to start the reorder conversation.",
                'suggestion' => $what !== '' ? "Reach out to {$name} to kick off: {$what} (target {$dateStr})." : "Reach out to {$name} now to kick off the next order (target {$dateStr}).",
            ]];
        }
    }

    // Manual / meeting reminders within ~2 weeks.
    foreach ($manual as $r) {
        if (!is_array($r) || !empty($r['done'])) continue;
        $ts = strtotime((string)($r['reorderDate'] ?? '')); if (!$ts) continue;
        $daysUntil = (int)floor(($ts - $today) / 86400);
        if ($daysUntil > 14) continue;
        $dateStr = date('M j, Y', $ts);
        $when = $daysUntil < 0 ? ('overdue ' . (-$daysUntil) . 'd') : ($daysUntil === 0 ? 'today' : ('in ' . $daysUntil . 'd'));
        $acct = (string)($r['account'] ?? '');
        $label = (string)($r['label'] ?? 'Reorder');
        $out[] = ['bucket' => ($daysUntil <= 2 ? 'urgentToday' : 'thisWeek'), 'item' => [
            'account'    => $acct, 'source' => 'reorder',
            'text'       => "{$label} ({$when}, {$dateStr}).",
            'suggestion' => "Start the " . ($acct !== '' ? $acct : 'client') . " reorder — {$label}.",
        ]];
    }
    return $out;
}

if (!defined('QBO_CLIENT_ID'))     { $v = getenv('QBO_CLIENT_ID');     define('QBO_CLIENT_ID',     is_string($v) ? $v : ''); }
if (!defined('QBO_CLIENT_SECRET')) { $v = getenv('QBO_CLIENT_SECRET'); define('QBO_CLIENT_SECRET', is_string($v) ? $v : ''); }
if (!defined('QBO_ENVIRONMENT'))   { $v = getenv('QBO_ENVIRONMENT');   define('QBO_ENVIRONMENT', ($v === 'sandbox' || $v === 'production') ? $v : 'production'); }
if (!defined('QBO_REDIRECT_URI'))  { define('QBO_REDIRECT_URI', PUBLIC_BASE_URL . '/qbo-callback.php'); }
define('QBO_API_BASE',  QBO_ENVIRONMENT === 'sandbox' ? 'https://sandbox-quickbooks.api.intuit.com' : 'https://quickbooks.api.intuit.com');
define('QBO_AUTH_URL',  'https://appcenter.intuit.com/connect/oauth2');
define('QBO_TOKEN_URL', 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer');
define('QBO_SCOPE',     'com.intuit.quickbooks.accounting');
define('QBO_MINOR_VERSION', '73');

function qbo_configured(): bool {
    return QBO_CLIENT_ID !== '' && QBO_CLIENT_SECRET !== '';
}
function qbo_ensure_table(PDO $pdo): void {
    // Single-row (id=1) table holding the one company connection + tokens.
    $pdo->exec("CREATE TABLE IF NOT EXISTS qbo_connection (
        id TINYINT NOT NULL PRIMARY KEY DEFAULT 1,
        realm_id VARCHAR(64) NOT NULL,
        access_token TEXT NOT NULL,
        refresh_token TEXT NOT NULL,
        expires_at INT NOT NULL DEFAULT 0,
        company_name VARCHAR(255) NOT NULL DEFAULT '',
        connected_by VARCHAR(255) NOT NULL DEFAULT '',
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function qbo_get_connection(PDO $pdo): ?array {
    qbo_ensure_table($pdo);
    $r = $pdo->query("SELECT * FROM qbo_connection WHERE id = 1")->fetch();
    return $r ?: null;
}
function qbo_store_tokens(PDO $pdo, string $realmId, string $access, string $refresh, int $expiresIn, string $companyName = '', string $connectedBy = ''): void {
    qbo_ensure_table($pdo);
    $expiresAt = time() + $expiresIn - 60; // 60s safety margin
    $pdo->prepare("INSERT INTO qbo_connection (id, realm_id, access_token, refresh_token, expires_at, company_name, connected_by)
        VALUES (1, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE realm_id=VALUES(realm_id), access_token=VALUES(access_token),
          refresh_token=VALUES(refresh_token), expires_at=VALUES(expires_at),
          company_name=IF(VALUES(company_name)<>'', VALUES(company_name), company_name),
          connected_by=IF(VALUES(connected_by)<>'', VALUES(connected_by), connected_by)")
        ->execute([$realmId, $access, $refresh, $expiresAt, $companyName, $connectedBy]);
}
// POST to Intuit's token endpoint (grant_type=authorization_code | refresh_token).
function qbo_token_request(array $params): ?array {
    if (!function_exists('curl_init')) return null;
    $ch = curl_init(QBO_TOKEN_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode(QBO_CLIENT_ID . ':' . QBO_CLIENT_SECRET),
        ],
        CURLOPT_TIMEOUT => 25,
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    return $resp ? json_decode($resp, true) : null;
}
// Return a live connection with a valid access token, refreshing if needed
// (or when $force). Null when not connected / refresh failed.
function qbo_live_connection(PDO $pdo, bool $force = false): ?array {
    $c = qbo_get_connection($pdo);
    if (!$c) return null;
    if (!$force && (int)$c['expires_at'] > time()) return $c;
    $new = qbo_token_request(['grant_type' => 'refresh_token', 'refresh_token' => $c['refresh_token']]);
    if (!$new || empty($new['access_token'])) return null;
    qbo_store_tokens($pdo, $c['realm_id'], $new['access_token'], $new['refresh_token'] ?? $c['refresh_token'], (int)($new['expires_in'] ?? 3600));
    return qbo_get_connection($pdo);
}
// Call the QBO Accounting API. Returns ['code'=>int, 'data'=>array|null] or
// ['error'=>'not_connected']. Retries once on a 401 after a forced refresh.
function qbo_api(PDO $pdo, string $method, string $path, $body = null): array {
    $c = qbo_live_connection($pdo);
    if (!$c) return ['error' => 'not_connected'];
    $call = function (array $conn) use ($method, $path, $body) {
        $url = QBO_API_BASE . '/v3/company/' . $conn['realm_id'] . $path;
        $url .= (strpos($path, '?') !== false ? '&' : '?') . 'minorversion=' . QBO_MINOR_VERSION;
        $ch = curl_init($url);
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $conn['access_token']];
        $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_TIMEOUT => 30];
        if ($body !== null) { $headers[] = 'Content-Type: application/json'; $opts[CURLOPT_POSTFIELDS] = json_encode($body); }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, $resp];
    };
    [$code, $resp] = $call($c);
    if ($code === 401) {
        $c2 = qbo_live_connection($pdo, true);
        if ($c2) [$code, $resp] = $call($c2);
    }
    return ['code' => $code, 'data' => $resp ? json_decode($resp, true) : null];
}

// ── QBO invoice helpers (Phase 3: workbook → QuickBooks Invoice) ──────────
// Escape a value for a QBO query string (single quotes are doubled).
function qbo_q_esc(string $s): string { return str_replace("'", "''", $s); }

// Run a QBO Query and return its QueryResponse array (or []).
function qbo_query(PDO $pdo, string $query): array {
    $r = qbo_api($pdo, 'GET', '/query?query=' . rawurlencode($query));
    return (isset($r['data']['QueryResponse']) && is_array($r['data']['QueryResponse']))
        ? $r['data']['QueryResponse'] : [];
}

// Pull a human-readable error out of a qbo_api result.
function qbo_err(array $res, string $what): string {
    $f = $res['data']['Fault']['Error'][0] ?? null;
    if ($f) {
        $msg = trim((string)($f['Message'] ?? 'QuickBooks error'));
        if (!empty($f['Detail'])) $msg .= ' — ' . trim((string)$f['Detail']);
        return $msg;
    }
    if (!empty($res['error'])) return (string)$res['error'];
    return 'Failed to create ' . $what . ' (HTTP ' . ($res['code'] ?? '?') . ')';
}

// Find a Customer by exact DisplayName, else create one.
// Returns ['id'=>..,'name'=>..] or ['error'=>..].
function qbo_find_or_create_customer(PDO $pdo, string $name, string $email = '', array $billLines = [], array $shipLines = []): array {
    $name = trim($name);
    if ($name === '') return ['error' => 'client name required'];
    $qr = qbo_query($pdo, "SELECT Id, DisplayName FROM Customer WHERE DisplayName = '" . qbo_q_esc($name) . "'");
    if (!empty($qr['Customer'][0]['Id'])) {
        return ['id' => (string)$qr['Customer'][0]['Id'], 'name' => (string)($qr['Customer'][0]['DisplayName'] ?? $name)];
    }
    $body = ['DisplayName' => $name];
    if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $body['PrimaryEmailAddr'] = ['Address' => $email];
    }
    $mkAddr = function (array $lines) {
        $lines = array_values(array_filter(array_map(fn($l) => trim((string)$l), $lines), fn($l) => $l !== ''));
        if (!$lines) return null;
        $a = [];
        foreach (array_slice($lines, 0, 5) as $i => $l) { $a['Line' . ($i + 1)] = $l; }
        return $a;
    };
    if ($b = $mkAddr($billLines)) $body['BillAddr'] = $b;
    if ($s = $mkAddr($shipLines)) $body['ShipAddr'] = $s;
    $res = qbo_api($pdo, 'POST', '/customer', $body);
    if (!empty($res['data']['Customer']['Id'])) {
        return ['id' => (string)$res['data']['Customer']['Id'], 'name' => (string)($res['data']['Customer']['DisplayName'] ?? $name)];
    }
    return ['error' => qbo_err($res, 'customer')];
}

// Resolve (once per request) an Income account to book new items against.
function qbo_income_account_id(PDO $pdo): ?string {
    static $cached = false, $id = null;
    if ($cached) return $id;
    $cached = true;
    $acc = qbo_query($pdo, "SELECT Id FROM Account WHERE AccountType = 'Income' MAXRESULTS 1");
    $id = $acc['Account'][0]['Id'] ?? null;
    if (!$id) {
        $acc2 = qbo_query($pdo, "SELECT Id FROM Account WHERE Classification = 'Revenue' MAXRESULTS 1");
        $id = $acc2['Account'][0]['Id'] ?? null;
    }
    return $id ? (string)$id : null;
}

// Find-or-create a Service item NAMED after the line itself (product or fee),
// so the invoice's Product/Service column reads as the actual product — no
// generic wrapper item above it. Cached per request. QBO item names must be
// <=100 chars and can't contain ':' (reserved for sub-items).
// Returns ['id'=>..] or ['error'=>..].
function qbo_find_or_create_named_item(PDO $pdo, string $name): array {
    static $cache = [];
    $n = trim(str_replace(':', '-', $name));
    if ($n === '') $n = 'Item';
    $n = mb_substr($n, 0, 100);
    if (isset($cache[$n])) return ['id' => $cache[$n]];
    $qr = qbo_query($pdo, "SELECT Id, Name FROM Item WHERE Name = '" . qbo_q_esc($n) . "'");
    if (!empty($qr['Item'][0]['Id'])) { $cache[$n] = (string)$qr['Item'][0]['Id']; return ['id' => $cache[$n]]; }
    $incomeId = qbo_income_account_id($pdo);
    if (!$incomeId) return ['error' => 'No income account found in QuickBooks to attach the item to.'];
    $res = qbo_api($pdo, 'POST', '/item', [
        'Name' => $n, 'Type' => 'Service', 'IncomeAccountRef' => ['value' => $incomeId],
    ]);
    if (!empty($res['data']['Item']['Id'])) { $cache[$n] = (string)$res['data']['Item']['Id']; return ['id' => $cache[$n]]; }
    return ['error' => qbo_err($res, 'item "' . $n . '"')];
}

function ms_sms_configured(): bool {
    return TWILIO_ACCOUNT_SID !== '' && TWILIO_AUTH_TOKEN !== '' && TWILIO_FROM_NUMBER !== '';
}

// Sends one SMS via Twilio's REST API. Returns ['ok' => bool, ...].
// Uses curl when available, falls back to a tiny stream wrapper so the
// shared host doesn't need any extra extensions installed. Body is
// truncated to 1500 chars to keep us well under Twilio's segment limit
// for one message group (160 chars per segment, ~10 segments tops).
function ms_sms_send(string $toE164, string $body): array {
    if (!ms_sms_configured()) {
        return ['ok' => false, 'skipped' => true, 'reason' => 'twilio_not_configured'];
    }
    $to = trim($toE164);
    if ($to === '' || $to[0] !== '+' || !preg_match('/^\+\d{7,16}$/', $to)) {
        return ['ok' => false, 'error' => 'Invalid recipient phone'];
    }
    $body = mb_substr(trim($body), 0, 1500);
    if ($body === '') return ['ok' => false, 'error' => 'Empty body'];

    $url = 'https://api.twilio.com/2010-04-01/Accounts/' . TWILIO_ACCOUNT_SID . '/Messages.json';
    $payload = http_build_query([
        'From' => TWILIO_FROM_NUMBER,
        'To'   => $to,
        'Body' => $body,
    ]);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_TIMEOUT        => 12,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return ['ok' => false, 'error' => 'curl: ' . $err];
        $ok = ($code >= 200 && $code < 300);
        return $ok
            ? ['ok' => true, 'http' => $code]
            : ['ok' => false, 'http' => $code, 'response' => substr((string)$resp, 0, 400)];
    }

    // Streams fallback (no curl). Less detailed errors but works.
    $ctx = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => "Content-Type: application/x-www-form-urlencoded\r\n"
                       . 'Authorization: Basic ' . base64_encode(TWILIO_ACCOUNT_SID . ':' . TWILIO_AUTH_TOKEN) . "\r\n",
            'content' => $payload,
            'timeout' => 12,
            'ignore_errors' => true,
        ],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d+)#', $http_response_header[0], $m)) $code = (int)$m[1];
    if ($resp === false) return ['ok' => false, 'error' => 'streams request failed'];
    return ($code >= 200 && $code < 300)
        ? ['ok' => true, 'http' => $code]
        : ['ok' => false, 'http' => $code, 'response' => substr((string)$resp, 0, 400)];
}

// ── Anthropic Claude helper ───────────────────────────────────────────────
// Sends one chat-style request to the Messages API with the provided
// system prompt + user message. Returns ['ok' => bool, 'text' => string,
// 'error' => string|null]. No-ops with a clear error when ANTHROPIC_API_KEY
// is empty, so the AI button on the frontend can show a useful "set
// up your key in api.php" message instead of a generic failure.
function ms_anthropic_send(string $system, string $userMsg, int $maxTokens = 1024): array {
    if (ANTHROPIC_API_KEY === '') {
        return ['ok' => false, 'error' => 'AI is not configured. Add an Anthropic API key in api.php (look for ANTHROPIC_API_KEY).'];
    }
    $payload = json_encode([
        'model'      => ANTHROPIC_MODEL,
        'max_tokens' => $maxTokens,
        'system'     => $system,
        'messages'   => [['role' => 'user', 'content' => $userMsg]],
    ]);
    $url = 'https://api.anthropic.com/v1/messages';
    $headers = [
        'x-api-key: ' . ANTHROPIC_API_KEY,
        'anthropic-version: 2023-06-01',
        'content-type: application/json',
    ];

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 45,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return ['ok' => false, 'error' => 'curl: ' . $err];
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => "Anthropic HTTP {$code}", 'detail' => substr((string)$resp, 0, 600)];
        }
    } else {
        // Streams fallback for hosts without curl
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'header'  => implode("\r\n", $headers) . "\r\n",
                'content' => $payload,
                'timeout' => 45,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if ($resp === false) return ['ok' => false, 'error' => 'streams request failed'];
    }

    $data = json_decode($resp, true);
    if (!is_array($data)) return ['ok' => false, 'error' => 'Invalid JSON from Anthropic'];
    // Messages API responses come back as { content: [{ type: 'text', text: '...' }, ...] }
    $text = '';
    foreach (($data['content'] ?? []) as $part) {
        if (($part['type'] ?? '') === 'text') $text .= ($part['text'] ?? '');
    }
    if ($text === '') return ['ok' => false, 'error' => $data['error']['message'] ?? 'Empty response'];
    return ['ok' => true, 'text' => trim($text)];
}

// ── Email helpers ─────────────────────────────────────────────────────────────
// ═══════════════════════════════════════════════════════════════════
// AI ASSISTANT — Anthropic API + tool-use loop + local tool impls
// ═══════════════════════════════════════════════════════════════════

// Wraps a single call to Anthropic's Messages API with tool definitions.
// Returns ['ok'=>true, 'response'=>decoded_json] on success, or
// ['ok'=>false, 'error'=>string, 'detail'=>string?] on failure. The
// caller manages the tool-use loop.
function ms_anthropic_call_with_tools(string $system, array $messages, array $tools, int $maxTokens = 2048): array {
    if (ANTHROPIC_API_KEY === '') {
        return ['ok' => false, 'error' => 'AI is not configured. Add ANTHROPIC_API_KEY in api.local.php.'];
    }
    $payload = json_encode([
        'model'      => ANTHROPIC_MODEL,
        'max_tokens' => $maxTokens,
        'system'     => $system,
        'messages'   => $messages,
        'tools'      => $tools,
    ]);
    $url = 'https://api.anthropic.com/v1/messages';
    $headers = [
        'x-api-key: ' . ANTHROPIC_API_KEY,
        'anthropic-version: 2023-06-01',
        'content-type: application/json',
    ];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => 90,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) return ['ok' => false, 'error' => 'curl: ' . $err];
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'error' => "Anthropic HTTP {$code}", 'detail' => substr((string)$resp, 0, 800)];
        }
        $decoded = json_decode((string)$resp, true);
        if (!is_array($decoded)) return ['ok' => false, 'error' => 'Non-JSON response from Anthropic'];
        return ['ok' => true, 'response' => $decoded];
    }
    return ['ok' => false, 'error' => 'curl not available'];
}

// System prompt — sets up context about MS-Workbook + the assistant's
// scope + the operators' names + the tools available.
function ms_assistant_system_prompt(): string {
    return "You are the AI assistant embedded inside MS-Workbook, a B2B sourcing / manufacturing workbook + quoting tool run by MarketSculpt (Parker Low, based in Lindon UT). The team is Parker, Jackson, Ron, Kylie, and Karen.\n\n"
         . "You have tools that read the operator's LIVE data: clients, workbooks (product/quote sheets), orders, shipments, and CRM sales-pipeline cards. You also have tools that SEND Slack messages — either DM one of the team or post to the shared #onboard channel.\n\n"
         . "When the operator asks a data question, use the read tools to look things up before answering — don't guess or fabricate. Prefer specific, actionable summaries. If a result set is large, summarize the top few and offer to drill deeper.\n\n"
         . "When drafting Slack messages, keep them concise and professional. Confirm before actually sending unless the operator explicitly says to send.\n\n"
         . "The current operator (based on their session) is: " . (function_exists('getSessionUser') ? ((getSessionUser()['display_name'] ?: getSessionUser()['username']) ?: 'unknown') : 'unknown') . ". Use their name when it's relevant.\n\n"
         . "Today's date: " . date('Y-m-d') . ".";
}

// Tool schemas exposed to Claude. Each name maps to a case in
// ms_assistant_execute_tool below.
function ms_assistant_tool_defs(): array {
    return [
        [
            'name' => 'search_clients',
            'description' => 'Search MarketSculpt clients by partial name, email, or contact person. Returns matching client records with contact info + a workbook count.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Partial name, email, or contact to search for. Empty string returns all clients (capped at 40).'],
                ],
                'required' => ['query'],
            ],
        ],
        [
            'name' => 'get_client_details',
            'description' => 'Get the full detail record for a specific client by exact name. Returns contact info, addresses, notes, payment terms, and their workbooks.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'client_name' => ['type' => 'string', 'description' => 'Exact client name (as returned by search_clients).'],
                ],
                'required' => ['client_name'],
            ],
        ],
        [
            'name' => 'list_orders',
            'description' => 'List orders in the system. Optionally filter by status (draft, confirmed, complete). Returns id, client, name, status, dateCreated, notifiedAt.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Optional status filter: draft, confirmed, complete, or "queue" (unnotified), "production" (notified, no shipments yet), "shipped" (has workbooks on a shipment). Blank = all.'],
                ],
            ],
        ],
        [
            'name' => 'list_shipments',
            'description' => 'List shipments with their status (planning, booked, in_transit, waiting_arrival, delivered, received). Returns id, name, status, shipping method, carrier, tracking number, port info, order count.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'status' => ['type' => 'string', 'description' => 'Optional status filter. Blank = all non-archived.'],
                ],
            ],
        ],
        [
            'name' => 'list_crm_cards',
            'description' => 'List CRM sales-pipeline cards. Optionally filter by column (referrals, prospect_rfq, warm, hot, onboard, backburner) or by assignee name. Returns company, contact, email, followup date, assignees, comment count.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'column'   => ['type' => 'string', 'description' => 'Optional column filter: referrals, prospect_rfq, warm, hot, onboard, backburner.'],
                    'assignee' => ['type' => 'string', 'description' => 'Optional assignee first-name filter: Parker, Jackson, Ron, Kylie, Karen.'],
                ],
            ],
        ],
        [
            'name' => 'search_workbooks',
            'description' => 'Search workbooks by partial product name. Returns id, client, product, description, dateCreated.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Partial product name to search for. Empty = recent 40.'],
                ],
                'required' => ['query'],
            ],
        ],
        [
            'name' => 'send_slack_dm',
            'description' => 'Send a Slack direct message to one operator (Parker, Jackson, Ron, Kylie, or Karen). Uses their per-person webhook. Confirm with the user before sending.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'person'  => ['type' => 'string', 'description' => 'First name: Parker, Jackson, Ron, Kylie, or Karen.'],
                    'message' => ['type' => 'string', 'description' => 'The message text.'],
                ],
                'required' => ['person', 'message'],
            ],
        ],
        [
            'name' => 'send_slack_channel',
            'description' => 'Post a message to the shared #onboard Slack channel (visible to whole team). Confirm with the user before sending.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'message' => ['type' => 'string', 'description' => 'The message text.'],
                ],
                'required' => ['message'],
            ],
        ],
    ];
}

// Dispatch a tool call to its PHP implementation. Returns a value that
// will be JSON-encoded and sent back to Claude as the tool result.
function ms_assistant_execute_tool(string $name, array $input) {
    switch ($name) {
        case 'search_clients':        return ms_asst_tool_search_clients($input);
        case 'get_client_details':    return ms_asst_tool_get_client_details($input);
        case 'list_orders':           return ms_asst_tool_list_orders($input);
        case 'list_shipments':        return ms_asst_tool_list_shipments($input);
        case 'list_crm_cards':        return ms_asst_tool_list_crm_cards($input);
        case 'search_workbooks':      return ms_asst_tool_search_workbooks($input);
        case 'send_slack_dm':         return ms_asst_tool_send_slack_dm($input);
        case 'send_slack_channel':    return ms_asst_tool_send_slack_channel($input);
        default: return ['error' => 'Unknown tool: ' . $name];
    }
}

// ═══════════════════════════════════════════════════════════════════
// VOICE ORDER — hands-free spoken order → draft workbook (api action
// 'voice_order'). Reuses the Anthropic tool-use loop. The ONE write
// tool (create_order_workbook) is scoped HERE and deliberately NOT
// exposed to the read-only assistant_chat. Spoken orders land as
// DRAFTS under the hidden 'Client Quotes' holding client, for desk
// review + the existing "Commit to Client".
// ═══════════════════════════════════════════════════════════════════

function ms_voice_order_system_prompt(): string {
    $op = (function_exists('getSessionUser') ? ((getSessionUser()['display_name'] ?: getSessionUser()['username']) ?: 'the operator') : 'the operator');
    return "You are MarketSculpt's hands-free Voice Order taker. The operator ({$op}) is talking to you OUT LOUD, usually while driving, and your replies are READ BACK ALOUD by the phone. So:\n"
         . "- Keep every reply to ONE or TWO short sentences. No lists, no markdown, no symbols, no emojis — everything you write gets spoken.\n"
         . "- Ask only ONE question at a time, and only for details you still genuinely need.\n\n"
         . "Your job: turn a spoken product order into a workbook. Capture:\n"
         . "- The CLIENT (customer / company) the order is for.\n"
         . "- A short PRODUCT title for the workbook.\n"
         . "- Each LINE ITEM: what it is, the quantity, and the unit (e.g. bags).\n"
         . "- COLOR / SIZE VARIANTS and the quantity per variant. If the operator gives one lump total across several colors (e.g. '5000 bags in red, green, blue and brown'), ASK whether to split it evenly across the colors or set each color's quantity — never silently divide.\n"
         . "- The physical SIZE of one unit (the bag): length, width, height, and weight if known, so it can be packed.\n"
         . "- The packing BOX / CARTON size, how many units fit per box, and the box weight if known.\n\n"
         . "Flow for a NEW order: gather what you need with brief spoken questions. Once you have the essentials, SAY BACK a one-line summary of the whole order and ASK the operator to confirm. ONLY after they clearly say yes, call the create_order_workbook tool. Never call the tool before an explicit yes. If the operator says to skip a detail, leave it out rather than inventing it.\n\n"
         . "EDITING an existing order: if the operator wants to change, add to, or fix a previous / existing order that hasn't been committed yet (e.g. 'add 1000 red bags to the Nut Garden order', 'change the bulk bags to 3000'), FIRST call list_draft_orders, match the one they mean by product and client (ask which one if it's ambiguous), then say back the change and get a yes, then call update_order_workbook with that workbook_id and the COMPLETE new set of lines (keep the lines that aren't changing). You can only edit drafts that are still in Client Quotes; if it's already committed to a client, tell them to edit it in the client's workbook.\n\n"
         . "After the tool saves, tell them in one sentence what happened (saved / updated) and that it's a draft in Client Quotes to review. Today's date: " . date('Y-m-d') . ".";
}

// Tool schema — ONLY create_order_workbook. Executed by ms_voice_execute_tool.
function ms_voice_tool_defs(): array {
    return [[
        'name' => 'create_order_workbook',
        'description' => 'Create a draft workbook from a CONFIRMED spoken product order. Call this ONLY after you have said back a one-line summary and the operator clearly confirmed. Omit any dimension you were not given rather than guessing.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'client_name'  => ['type' => 'string', 'description' => 'The customer / company this order is for.'],
                'product_name' => ['type' => 'string', 'description' => 'Short product / workbook title, e.g. "Nut Garden Bags".'],
                'lines' => [
                    'type' => 'array',
                    'description' => 'One entry per distinct product line.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'item' => ['type' => 'string', 'description' => 'What the line is, e.g. "Medium bag", "Bulk bag".'],
                            'qty'  => ['type' => 'number', 'description' => 'Total quantity for this line (sum of its variants if split by color).'],
                            'unit' => ['type' => 'string', 'description' => 'Unit, e.g. bags, pcs. Optional.'],
                            'variants' => [
                                'type' => 'array',
                                'description' => 'Color / size breakdown, each with a quantity. Omit if the line has no variants.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'variant' => ['type' => 'string', 'description' => 'e.g. a color like "Red".'],
                                        'qty'     => ['type' => 'number', 'description' => 'Quantity for this variant.'],
                                    ],
                                    'required' => ['variant'],
                                ],
                            ],
                        ],
                        'required' => ['item', 'qty'],
                    ],
                ],
                'is_kit' => ['type' => 'boolean', 'description' => 'True if all lines ship together as ONE combined kit billed once (not separate SKUs).'],
                'bag' => [
                    'type' => 'object',
                    'description' => 'Physical size / weight of one unit (the bag). Recorded as notes.',
                    'properties' => [
                        'lCm' => ['type' => 'number'], 'wCm' => ['type' => 'number'], 'hCm' => ['type' => 'number'],
                        'weightKg' => ['type' => 'number'],
                    ],
                ],
                'box' => [
                    'type' => 'object',
                    'description' => 'Packing carton: size, how many units per box, and box weight.',
                    'properties' => [
                        'lCm' => ['type' => 'number'], 'wCm' => ['type' => 'number'], 'hCm' => ['type' => 'number'],
                        'unitsPerBox' => ['type' => 'number'], 'weightKg' => ['type' => 'number'],
                    ],
                ],
                'notes' => ['type' => 'string', 'description' => 'Anything else worth recording on the workbook.'],
            ],
            'required' => ['client_name', 'product_name', 'lines'],
        ],
    ],
    [
        'name' => 'list_draft_orders',
        'description' => 'List the uncommitted DRAFT orders (not yet committed to a client). Call this when the operator wants to CHANGE or add to an existing / previous order, so you can find which draft they mean by its product name, client, and current lines.',
        'input_schema' => ['type' => 'object', 'properties' => (object)[]],
    ],
    [
        'name' => 'update_order_workbook',
        'description' => 'Update an existing uncommitted DRAFT order in place (only works on drafts, not orders already committed to a client). First use list_draft_orders to get the right workbook_id. Send the COMPLETE desired set of lines — include unchanged lines too, not just the delta — because this replaces the line list. Pricing already entered on a line is preserved by matching item name. Call ONLY after the operator confirms the change.',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'workbook_id'  => ['type' => 'integer', 'description' => 'The draft to update (from list_draft_orders).'],
                'product_name' => ['type' => 'string', 'description' => 'New product title, if it is changing. Optional.'],
                'lines' => [
                    'type' => 'array',
                    'description' => 'The COMPLETE desired set of line items after the change (include unchanged lines).',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'item' => ['type' => 'string'],
                            'qty'  => ['type' => 'number'],
                            'unit' => ['type' => 'string'],
                            'variants' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'variant' => ['type' => 'string'],
                                        'qty'     => ['type' => 'number'],
                                    ],
                                    'required' => ['variant'],
                                ],
                            ],
                        ],
                        'required' => ['item'],
                    ],
                ],
                'is_kit' => ['type' => 'boolean', 'description' => 'True if all lines ship together as one combined kit.'],
                'bag' => ['type' => 'object', 'properties' => ['lCm' => ['type' => 'number'], 'wCm' => ['type' => 'number'], 'hCm' => ['type' => 'number'], 'weightKg' => ['type' => 'number']]],
                'box' => ['type' => 'object', 'properties' => ['lCm' => ['type' => 'number'], 'wCm' => ['type' => 'number'], 'hCm' => ['type' => 'number'], 'unitsPerBox' => ['type' => 'number'], 'weightKg' => ['type' => 'number']]],
                'notes' => ['type' => 'string'],
            ],
            'required' => ['workbook_id'],
        ],
    ]];
}

function ms_voice_execute_tool(string $name, array $input) {
    switch ($name) {
        case 'create_order_workbook': return ms_voice_create_order_workbook($input);
        case 'list_draft_orders':     return ms_voice_list_draft_orders($input);
        case 'update_order_workbook': return ms_voice_update_order_workbook($input);
        default: return ['error' => 'Unknown tool: ' . $name];
    }
}

// Build a DRAFT workbook under the hidden 'Client Quotes' holding client
// from a structured spoken order. Mirrors the frontend rfqItems / combine
// group / flat-carton-key shapes so the workbook opens cleanly in the UI.
// Resolve (creating if needed) the hidden 'Client Quotes' holding client id.
function ms_voice_quotes_client_id() {
    global $pdo;
    $cs = $pdo->prepare("SELECT id FROM clients WHERE name = 'Client Quotes' AND deleted_at IS NULL LIMIT 1");
    $cs->execute();
    $id = $cs->fetchColumn();
    if (!$id) {
        $ins = $pdo->prepare("INSERT INTO clients (name, account_manager, salesperson) VALUES ('Client Quotes', NULL, NULL)");
        $ins->execute();
        $id = $pdo->lastInsertId();
    }
    return $id;
}

// Build / merge the order-structure portion of a workbook detail from the
// spoken order $in, layered on top of an existing $base detail (empty for a
// new order). Shared by create + update so both produce identical shapes.
// When $in['lines'] is given it REPLACES rfqItems (the model always sends the
// complete desired set), but it PRESERVES any priceRmb/leadTime/specs/images
// already on a line with the same item name so a voice edit never wipes
// pricing the operator added at their desk.
function ms_voice_assemble_order_detail(array $in, array $base = []): array {
    $detail = is_array($base) ? $base : [];
    $productName = trim((string)($in['product_name'] ?? ''));
    $clientName  = trim((string)($in['client_name'] ?? ''));
    if ($productName !== '') { $detail['product'] = $productName; if (empty($detail['desc'])) $detail['desc'] = $productName; }
    if ($clientName  !== '') { $detail['client']  = $clientName; }

    // qty stored as comma-stripped STRING (matches collectRfqItems).
    $num = function ($v) {
        if ($v === null || $v === '') return '';
        $s = preg_replace('/[,\s]/', '', (string)$v);
        return is_numeric($s) ? (string)(0 + $s) : '';
    };
    $lines = is_array($in['lines'] ?? null) ? $in['lines'] : [];
    if (!empty($lines)) {
        // Index existing lines/variants by name so we can preserve their pricing.
        $prevByItem = [];
        foreach ((is_array($base['rfqItems'] ?? null) ? $base['rfqItems'] : []) as $pl) {
            if (is_array($pl) && isset($pl['item'])) $prevByItem[mb_strtolower(trim((string)$pl['item']))] = $pl;
        }
        $rfqItems = [];
        foreach ($lines as $ln) {
            if (!is_array($ln)) continue;
            $item = trim((string)($ln['item'] ?? ''));
            if ($item === '') continue;
            $prev = $prevByItem[mb_strtolower($item)] ?? [];
            $prevVar = [];
            foreach ((is_array($prev['variants'] ?? null) ? $prev['variants'] : []) as $pv) {
                if (is_array($pv) && isset($pv['variant'])) $prevVar[mb_strtolower(trim((string)$pv['variant']))] = $pv;
            }
            $variants = [];
            foreach ((is_array($ln['variants'] ?? null) ? $ln['variants'] : []) as $v) {
                if (!is_array($v)) continue;
                $vname = trim((string)($v['variant'] ?? ''));
                if ($vname === '') continue;
                $pvp = $prevVar[mb_strtolower($vname)] ?? [];
                $variants[] = [
                    'sku' => (string)($pvp['sku'] ?? ''), 'variant' => $vname, 'qty' => $num($v['qty'] ?? ''),
                    'priceRmb' => (string)($pvp['priceRmb'] ?? ''), 'leadTime' => (string)($pvp['leadTime'] ?? ''),
                ];
            }
            $rfqItems[] = [
                'sku' => (string)($prev['sku'] ?? ''), 'item' => $item, 'qty' => $num($ln['qty'] ?? ''),
                'priceRmb' => (string)($prev['priceRmb'] ?? ''), 'leadTime' => (string)($prev['leadTime'] ?? ''),
                'sample' => (bool)($prev['sample'] ?? false),
                'variants' => $variants,
                'images' => is_array($prev['images'] ?? null) ? $prev['images'] : [],
                'specs' => is_array($prev['specs'] ?? null) ? $prev['specs'] : [],
                'factory' => (string)($prev['factory'] ?? ''),
                'fileSections' => (isset($prev['fileSections']) && is_array($prev['fileSections'])) ? (object)$prev['fileSections'] : (object)[],
                'comparableOptions' => is_array($prev['comparableOptions'] ?? null) ? $prev['comparableOptions'] : [],
                'selectedOptionIdx' => isset($prev['selectedOptionIdx']) ? $prev['selectedOptionIdx'] : 0,
            ];
        }
        if (!empty($rfqItems)) {
            $detail['rfqItems'] = $rfqItems;
            // Combine group when it's one kit of 2+ lines; an explicit is_kit:false clears it.
            if (!empty($in['is_kit']) && count($rfqItems) > 1) {
                $lbl = $productName !== '' ? $productName : (string)($detail['product'] ?? 'Kit');
                $detail['combineGroups'] = [[
                    'id' => 'cg' . (int) round(microtime(true) * 1000), 'label' => $lbl,
                    'primaryIdx' => 0, 'itemIdxs' => range(0, count($rfqItems) - 1), 'collapsed' => true,
                ]];
            } else if (array_key_exists('is_kit', $in) || !isset($detail['combineGroups'])) {
                $detail['combineGroups'] = [];
            }
        }
    }

    // Dimensions. Box -> flat outer-carton keys; bag -> notes text.
    $box = is_array($in['box'] ?? null) ? $in['box'] : [];
    $bag = is_array($in['bag'] ?? null) ? $in['bag'] : [];
    $sv = function ($v) { return ($v === null || $v === '') ? '' : (string)(0 + (float)$v); };
    if (isset($box['lCm']))         $detail['cartonOuterLCm']   = $sv($box['lCm']);
    if (isset($box['wCm']))         $detail['cartonOuterWCm']   = $sv($box['wCm']);
    if (isset($box['hCm']))         $detail['cartonOuterHCm']   = $sv($box['hCm']);
    if (isset($box['unitsPerBox'])) $detail['cartonInnerCount'] = $sv($box['unitsPerBox']);
    if (isset($box['weightKg']))    $detail['dimWeightKg']      = $sv($box['weightKg']);
    if (isset($bag['weightKg']))    $detail['cartonUnitWeight'] = $sv($bag['weightKg']);

    $noteParts = [];
    $bagDims = array_values(array_filter([
        isset($bag['lCm']) ? $bag['lCm'] . 'L' : null,
        isset($bag['wCm']) ? $bag['wCm'] . 'W' : null,
        isset($bag['hCm']) ? $bag['hCm'] . 'H' : null,
    ]));
    if ($bagDims) { $noteParts[] = 'Bag size (cm): ' . implode(' x ', $bagDims) . '.'; $detail['dimPackaging'] = 'Bag ' . implode(' x ', $bagDims) . ' cm'; }
    if (isset($bag['weightKg'])) $noteParts[] = 'Bag weight: ' . $bag['weightKg'] . ' kg.';
    $extra = trim((string)($in['notes'] ?? ''));
    if ($extra !== '') $noteParts[] = $extra;
    if ($noteParts) {
        $existing = trim((string)($detail['notes'] ?? ''));
        $detail['notes'] = trim($existing . ($existing !== '' ? ' ' : '') . implode(' ', $noteParts));
    }
    return $detail;
}

// Short "3000 Bulk bag" style summary of a detail's lines, for tool results.
function ms_voice_line_summary(array $detail): array {
    $out = [];
    foreach ((is_array($detail['rfqItems'] ?? null) ? $detail['rfqItems'] : []) as $it) {
        if (!is_array($it)) continue;
        $out[] = trim((($it['qty'] ?? '') !== '' ? $it['qty'] . ' ' : '') . (string)($it['item'] ?? ''));
    }
    return $out;
}

function ms_voice_create_order_workbook(array $in) {
    global $pdo;
    $clientName  = trim((string)($in['client_name'] ?? ''));
    $productName = trim((string)($in['product_name'] ?? ''));
    $lines       = is_array($in['lines'] ?? null) ? $in['lines'] : [];
    if ($productName === '' || empty($lines)) {
        return ['success' => false, 'error' => 'Need at least a product name and one line item.'];
    }
    try { $holdingId = ms_voice_quotes_client_id(); }
    catch (\Throwable $e) { return ['success' => false, 'error' => 'Could not prepare the drafts area: ' . $e->getMessage()]; }

    $detail = ms_voice_assemble_order_detail($in, []);
    if (empty($detail['rfqItems'])) return ['success' => false, 'error' => 'No usable line items.'];
    $detail['voiceOrder'] = ['clientName' => $clientName, 'createdAt' => date('c'), 'notes' => trim((string)($in['notes'] ?? ''))];

    // Keep product name unique within the holding client so a re-dictation
    // doesn't dedupe into a previous draft.
    $pn = $productName;
    try {
        $chk = $pdo->prepare("SELECT 1 FROM workbooks WHERE client_id = ? AND product_name = ? AND deleted_at IS NULL LIMIT 1");
        $chk->execute([$holdingId, $pn]);
        if ($chk->fetchColumn()) $pn = $productName . ' (' . date('M j, g:ia') . ')';
    } catch (\Throwable $e) { /* best effort */ }

    try {
        $stmt = $pdo->prepare("INSERT INTO workbooks (client_id, product_name, description, flow_step, detail_json) VALUES (?, ?, ?, 0, ?)");
        $stmt->execute([$holdingId, $pn, $productName, json_encode($detail)]);
        $wbId = (int)$pdo->lastInsertId();
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => 'Could not save the draft: ' . $e->getMessage()];
    }
    return [
        'success' => true, 'action' => 'created', 'workbook_id' => $wbId,
        'product_name' => $pn, 'client_name' => $clientName, 'holding' => 'Client Quotes',
        'lines' => ms_voice_line_summary($detail), 'draft' => true,
    ];
}

// List the uncommitted draft orders (workbooks under 'Client Quotes') so the
// model can find the one the operator means when they ask to change an order.
function ms_voice_list_draft_orders(array $in = []) {
    global $pdo;
    try {
        $holdingId = ms_voice_quotes_client_id();
        $st = $pdo->prepare("SELECT id, product_name, detail_json FROM workbooks WHERE client_id = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 30");
        $st->execute([$holdingId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $d = json_decode((string)$row['detail_json'], true);
            if (!is_array($d)) $d = [];
            $lines = [];
            foreach ((is_array($d['rfqItems'] ?? null) ? $d['rfqItems'] : []) as $it) {
                if (!is_array($it)) continue;
                $vs = [];
                foreach ((is_array($it['variants'] ?? null) ? $it['variants'] : []) as $v) {
                    if (is_array($v) && ($v['variant'] ?? '') !== '') $vs[] = ['variant' => $v['variant'], 'qty' => $v['qty'] ?? ''];
                }
                $lines[] = ['item' => $it['item'] ?? '', 'qty' => $it['qty'] ?? '', 'variants' => $vs];
            }
            $out[] = [
                'workbook_id' => (int)$row['id'],
                'product_name' => (string)$row['product_name'],
                'client_name' => (string)($d['voiceOrder']['clientName'] ?? ($d['client'] ?? '')),
                'lines' => $lines,
            ];
        }
        return ['success' => true, 'drafts' => $out, 'count' => count($out)];
    } catch (\Throwable $e) {
        return ['success' => false, 'error' => 'Could not list drafts: ' . $e->getMessage()];
    }
}

// Update an existing uncommitted draft order (under 'Client Quotes') in place.
// The model sends the COMPLETE desired line set; pricing on matching lines is
// preserved by the assembler. Refuses anything already committed to a client.
function ms_voice_update_order_workbook(array $in) {
    global $pdo;
    $wbId = (int)($in['workbook_id'] ?? 0);
    if (!$wbId) return ['success' => false, 'error' => 'workbook_id is required.'];
    try {
        $st = $pdo->prepare("SELECT w.detail_json, w.product_name, c.name AS client_name FROM workbooks w JOIN clients c ON c.id = w.client_id WHERE w.id = ? AND w.deleted_at IS NULL LIMIT 1");
        $st->execute([$wbId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return ['success' => false, 'error' => 'Could not load the draft: ' . $e->getMessage()]; }
    if (!$row) return ['success' => false, 'error' => 'No draft found with that id.'];
    if (trim((string)$row['client_name']) !== 'Client Quotes') {
        return ['success' => false, 'error' => 'That order has already been committed to a client, so it can\'t be voice-edited. Edit it in the client\'s workbook instead.'];
    }
    $base = json_decode((string)$row['detail_json'], true);
    if (!is_array($base)) $base = [];
    $detail = ms_voice_assemble_order_detail($in, $base);
    $detail['voiceOrder'] = array_merge(
        is_array($base['voiceOrder'] ?? null) ? $base['voiceOrder'] : [],
        ['updatedAt' => date('c')]
    );
    try {
        $up = $pdo->prepare("UPDATE workbooks SET detail_json = ? WHERE id = ?");
        $up->execute([json_encode($detail), $wbId]);
    } catch (\Throwable $e) { return ['success' => false, 'error' => 'Could not save the change: ' . $e->getMessage()]; }
    return [
        'success' => true, 'action' => 'updated', 'workbook_id' => $wbId,
        'product_name' => (string)$row['product_name'], 'client_name' => (string)($detail['client'] ?? ''),
        'holding' => 'Client Quotes', 'lines' => ms_voice_line_summary($detail), 'draft' => true,
    ];
}

// Helper: read a JSON blob from the app_state table.
function ms_asst_read_app_state(string $key) {
    global $pdo;
    try {
        $s = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ? LIMIT 1");
        $s->execute([$key]);
        $raw = $s->fetchColumn();
        if (!$raw) return null;
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    } catch (\Throwable $e) { return null; }
}

function ms_asst_tool_search_clients(array $input) {
    global $pdo;
    $q = trim((string)($input['query'] ?? ''));
    try {
        if ($q === '') {
            $stmt = $pdo->query("SELECT id, name, contact_name, email, phone FROM clients WHERE deleted_at IS NULL ORDER BY name LIMIT 40");
        } else {
            $like = '%' . $q . '%';
            $stmt = $pdo->prepare("SELECT id, name, contact_name, email, phone FROM clients WHERE deleted_at IS NULL AND (name LIKE ? OR email LIKE ? OR contact_name LIKE ?) ORDER BY name LIMIT 40");
            $stmt->execute([$like, $like, $like]);
        }
        $clients = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Attach workbook count per client.
        foreach ($clients as &$c) {
            $wbStmt = $pdo->prepare("SELECT COUNT(*) FROM workbooks WHERE client_id = ? AND (deleted_at IS NULL OR deleted_at = '')");
            $wbStmt->execute([$c['id']]);
            $c['workbook_count'] = (int)$wbStmt->fetchColumn();
        }
        return ['count' => count($clients), 'clients' => $clients];
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
}

function ms_asst_tool_get_client_details(array $input) {
    global $pdo;
    $name = trim((string)($input['client_name'] ?? ''));
    if ($name === '') return ['error' => 'client_name required'];
    try {
        $stmt = $pdo->prepare("SELECT * FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$name]);
        $client = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$client) return ['error' => 'No client found with that exact name. Try search_clients first.'];
        $wbStmt = $pdo->prepare("SELECT id, product_name, description, created_at FROM workbooks WHERE client_id = ? AND (deleted_at IS NULL OR deleted_at = '') ORDER BY created_at DESC LIMIT 30");
        $wbStmt->execute([$client['id']]);
        $client['workbooks'] = $wbStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return $client;
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
}

function ms_asst_tool_list_orders(array $input) {
    $state = ms_asst_read_app_state('ms_orders');
    if (!$state || empty($state['data'])) return ['count' => 0, 'orders' => []];
    $data = is_string($state['data']) ? json_decode($state['data'], true) : $state['data'];
    if (!is_array($data)) return ['count' => 0, 'orders' => []];
    $filter = strtolower(trim((string)($input['status'] ?? '')));
    $out = [];
    foreach ($data as $id => $o) {
        if (!is_array($o)) continue;
        $hasNotified = !empty($o['notifiedAt']);
        $isShipped   = false;
        // Rough shipped detection: any workbook of this order sits in
        // a shipment. We don'\''t fully derive it here — trust the
        // notifiedAt + status field for a first pass.
        if ($filter !== '') {
            if ($filter === 'queue'      && $hasNotified)     continue;
            if ($filter === 'production' && !$hasNotified)    continue;
            if (in_array($filter, ['draft','confirmed','complete'], true) && strtolower((string)($o['status'] ?? '')) !== $filter) continue;
        }
        $out[] = [
            'id'          => $o['id'] ?? $id,
            'client'      => $o['clientName'] ?? '',
            'name'        => $o['name'] ?? '',
            'status'      => $o['status'] ?? '',
            'lane'        => $hasNotified ? 'production_or_shipped' : 'orders_queue',
            'dateCreated' => $o['dateCreated'] ?? '',
            'notifiedAt'  => $o['notifiedAt'] ?? '',
            'entries'     => is_array($o['entries'] ?? null) ? count($o['entries']) : 0,
        ];
    }
    // Cap to 30 for context size.
    return ['count' => count($out), 'orders' => array_slice($out, 0, 30)];
}

function ms_asst_tool_list_shipments(array $input) {
    $state = ms_asst_read_app_state('ms_shipments');
    if (!$state) return ['count' => 0, 'shipments' => []];
    $data = null;
    if (isset($state['data']))          $data = is_string($state['data']) ? json_decode($state['data'], true) : $state['data'];
    else if (isset($state['ms_shipmentData'])) $data = $state['ms_shipmentData'];
    if (!is_array($data)) return ['count' => 0, 'shipments' => []];
    $filter = strtolower(trim((string)($input['status'] ?? '')));
    $out = [];
    foreach ($data as $id => $s) {
        if (!is_array($s)) continue;
        if ($filter !== '' && strtolower((string)($s['status'] ?? '')) !== $filter) continue;
        $out[] = [
            'id'              => $s['id'] ?? $id,
            'name'            => $s['name'] ?? '',
            'status'          => $s['status'] ?? '',
            'shippingMethod'  => $s['shippingMethod'] ?? '',
            'carrier'         => $s['carrier'] ?? '',
            'trackingNumber'  => $s['trackingNumber'] ?? '',
            'portLocation'    => $s['portLocation'] ?? '',
            'portShipDate'    => $s['portShipDate'] ?? '',
            'portArrivalDate' => $s['portArrivalDate'] ?? '',
            'orderCount'      => is_array($s['entries'] ?? null)
                                    ? count(array_filter($s['entries'], fn($e) => is_array($e) && !empty($e['orderId'])))
                                    : 0,
        ];
    }
    return ['count' => count($out), 'shipments' => array_slice($out, 0, 30)];
}

function ms_asst_tool_list_crm_cards(array $input) {
    $state = ms_asst_read_app_state('ms_crm');
    if (!$state || empty($state['cards'])) return ['count' => 0, 'cards' => []];
    $columnFilter   = strtolower(trim((string)($input['column'] ?? '')));
    $assigneeFilter = trim((string)($input['assignee'] ?? ''));
    $out = [];
    foreach ($state['cards'] as $c) {
        if (!is_array($c)) continue;
        if ($columnFilter !== '' && strtolower((string)($c['column'] ?? '')) !== $columnFilter) continue;
        $assignees = is_array($c['assignees'] ?? null) ? $c['assignees'] : [];
        if ($assigneeFilter !== '' && !in_array($assigneeFilter, $assignees, true)) continue;
        $out[] = [
            'id'         => $c['id'] ?? '',
            'company'    => $c['company'] ?? '',
            'contact'    => $c['contact'] ?? '',
            'email'      => $c['email'] ?? '',
            'column'     => $c['column'] ?? '',
            'assignees'  => $assignees,
            'labels'     => array_map(fn($l) => $l['name'] ?? '', is_array($c['labels'] ?? null) ? $c['labels'] : []),
            'followup'   => $c['followup'] ?? '',
            'source'     => $c['source'] ?? '',
            'notes'      => mb_substr((string)($c['notes'] ?? ''), 0, 240),
            'comments'   => is_array($c['comments'] ?? null) ? count($c['comments']) : 0,
            'updatedAt'  => $c['updatedAt'] ?? '',
        ];
    }
    return ['count' => count($out), 'cards' => array_slice($out, 0, 30)];
}

function ms_asst_tool_search_workbooks(array $input) {
    global $pdo;
    $q = trim((string)($input['query'] ?? ''));
    try {
        if ($q === '') {
            $stmt = $pdo->query("SELECT w.id, w.product_name, w.description, w.created_at, c.name AS client_name FROM workbooks w LEFT JOIN clients c ON c.id = w.client_id WHERE (w.deleted_at IS NULL OR w.deleted_at = '') ORDER BY w.created_at DESC LIMIT 40");
        } else {
            $like = '%' . $q . '%';
            $stmt = $pdo->prepare("SELECT w.id, w.product_name, w.description, w.created_at, c.name AS client_name FROM workbooks w LEFT JOIN clients c ON c.id = w.client_id WHERE (w.deleted_at IS NULL OR w.deleted_at = '') AND (w.product_name LIKE ? OR w.description LIKE ? OR c.name LIKE ?) ORDER BY w.created_at DESC LIMIT 40");
            $stmt->execute([$like, $like, $like]);
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['count' => count($rows), 'workbooks' => $rows];
    } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
}

function ms_asst_tool_send_slack_dm(array $input) {
    $person = trim((string)($input['person']  ?? ''));
    $text   = trim((string)($input['message'] ?? ''));
    if ($person === '' || $text === '') return ['error' => 'person and message required'];
    $webhooks = is_array(CRM_SLACK_USER_WEBHOOKS) ? CRM_SLACK_USER_WEBHOOKS : [];
    $url = $webhooks[$person] ?? null;
    if (!$url) return ['error' => "No personal webhook configured for {$person}. Ask Parker to add their URL to api.local.php."];
    if (!function_exists('curl_init')) return ['error' => 'curl not available'];
    $body = json_encode(['text' => $text]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_POSTREDIR => 7,
    ]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'sent_to' => $person];
}

function ms_asst_tool_send_slack_channel(array $input) {
    $text = trim((string)($input['message'] ?? ''));
    if ($text === '') return ['error' => 'message required'];
    if (SLACK_WEBHOOK_URL === '') return ['error' => 'SLACK_WEBHOOK_URL not configured.'];
    if (!function_exists('curl_init')) return ['error' => 'curl not available'];
    $body = json_encode(['text' => $text]);
    $ch = curl_init(SLACK_WEBHOOK_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_POSTREDIR => 7,
    ]);
    curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['ok' => $code >= 200 && $code < 300, 'status' => $code];
}

function ms_smtp_send(array $to, string $subject, string $html, array $cc = []): array {
    $host  = 'smtp.gmail.com';
    $port  = 587;
    $user  = 'parker@marketsculpt.com';
    $pass  = 'gcsgalchcnfnheth';
    $fname = 'Market Sculpt';

    $fp = @fsockopen('tcp://' . $host, $port, $errno, $errstr, 15);
    if (!$fp) return ['ok' => false, 'error' => "Connect failed: $errstr"];
    stream_set_timeout($fp, 15);
    fgets($fp, 512);

    fwrite($fp, "EHLO marketsculpt.com\r\n");
    do { $l = fgets($fp, 512); } while (strlen($l) >= 4 && $l[3] !== ' ');

    fwrite($fp, "STARTTLS\r\n"); fgets($fp, 512);
    stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);

    fwrite($fp, "EHLO marketsculpt.com\r\n");
    do { $l = fgets($fp, 512); } while (strlen($l) >= 4 && $l[3] !== ' ');

    fwrite($fp, "AUTH LOGIN\r\n"); fgets($fp, 512);
    fwrite($fp, base64_encode($user) . "\r\n"); fgets($fp, 512);
    fwrite($fp, base64_encode($pass) . "\r\n");
    $auth = fgets($fp, 512);
    if (strpos($auth, '235') === false) {
        fwrite($fp, "QUIT\r\n"); fclose($fp);
        return ['ok' => false, 'error' => "Auth failed: $auth"];
    }

    fwrite($fp, "MAIL FROM:<{$user}>\r\n"); fgets($fp, 512);
    foreach ($to as $addr) { fwrite($fp, "RCPT TO:<{$addr}>\r\n"); fgets($fp, 512); }
    // Cc recipients also get a RCPT TO so they actually receive the mail;
    // the Cc: header (added below) is what makes them show as cc'd.
    foreach ($cc as $addr) { fwrite($fp, "RCPT TO:<{$addr}>\r\n"); fgets($fp, 512); }
    fwrite($fp, "DATA\r\n"); fgets($fp, 512);

    $bnd  = md5(uniqid('ms', true));
    $plain = wordwrap(strip_tags(preg_replace('/<[^>]+>/', ' ', $html)), 76, "\r\n");
    $msg  = "From: {$fname} <{$user}>\r\nTo: " . implode(', ', $to) . "\r\n"
          . (!empty($cc) ? "Cc: " . implode(', ', $cc) . "\r\n" : '')
          . "Subject: {$subject}\r\nMIME-Version: 1.0\r\n"
          . "Content-Type: multipart/alternative; boundary=\"{$bnd}\"\r\n"
          . "X-Mailer: MarketSculptWorkbook/1.0\r\n\r\n"
          . "--{$bnd}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$plain}\r\n"
          . "--{$bnd}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n"
          . "--{$bnd}--\r\n";

    fwrite($fp, $msg . ".\r\n");
    $sent = fgets($fp, 512);
    fwrite($fp, "QUIT\r\n"); fclose($fp);
    return strpos($sent, '250') !== false ? ['ok' => true] : ['ok' => false, 'error' => "Send failed: $sent"];
}

// Attachment-aware SMTP sender — used by the Pallet Calc email export.
// Builds a multipart/related body so inline images (referenced by cid:)
// render in the email client AND fall back to a downloadable
// attachment for clients that block inline images. Each $attachments
// item: ['name' => ..., 'mime' => 'image/png', 'data' => base64String,
// 'cid' => 'foo@bar', 'inline' => true|false].
function ms_smtp_send_with_attachments(array $to, string $subject, string $html, array $attachments = []): array {
    if (empty($attachments)) return ms_smtp_send($to, $subject, $html);
    $host  = 'smtp.gmail.com';
    $port  = 587;
    $user  = 'parker@marketsculpt.com';
    $pass  = 'gcsgalchcnfnheth';
    $fname = 'Market Sculpt';

    $fp = @fsockopen('tcp://' . $host, $port, $errno, $errstr, 15);
    if (!$fp) return ['ok' => false, 'error' => "Connect failed: $errstr"];
    stream_set_timeout($fp, 15);
    fgets($fp, 512);

    fwrite($fp, "EHLO marketsculpt.com\r\n");
    do { $l = fgets($fp, 512); } while (strlen($l) >= 4 && $l[3] !== ' ');
    fwrite($fp, "STARTTLS\r\n"); fgets($fp, 512);
    stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
    fwrite($fp, "EHLO marketsculpt.com\r\n");
    do { $l = fgets($fp, 512); } while (strlen($l) >= 4 && $l[3] !== ' ');
    fwrite($fp, "AUTH LOGIN\r\n"); fgets($fp, 512);
    fwrite($fp, base64_encode($user) . "\r\n"); fgets($fp, 512);
    fwrite($fp, base64_encode($pass) . "\r\n");
    $auth = fgets($fp, 512);
    if (strpos($auth, '235') === false) {
        fwrite($fp, "QUIT\r\n"); fclose($fp);
        return ['ok' => false, 'error' => "Auth failed: $auth"];
    }
    fwrite($fp, "MAIL FROM:<{$user}>\r\n"); fgets($fp, 512);
    foreach ($to as $addr) { fwrite($fp, "RCPT TO:<{$addr}>\r\n"); fgets($fp, 512); }
    fwrite($fp, "DATA\r\n"); fgets($fp, 512);

    $boundaryMixed   = 'mx_' . md5(uniqid('m', true));
    $boundaryRelated = 'rel_' . md5(uniqid('r', true));
    $boundaryAlt     = 'alt_' . md5(uniqid('a', true));
    $plain = wordwrap(strip_tags(preg_replace('/<[^>]+>/', ' ', $html)), 76, "\r\n");

    $headers = "From: {$fname} <{$user}>\r\nTo: " . implode(', ', $to) . "\r\n"
             . "Subject: {$subject}\r\nMIME-Version: 1.0\r\n"
             . "Content-Type: multipart/mixed; boundary=\"{$boundaryMixed}\"\r\n"
             . "X-Mailer: MarketSculptWorkbook/1.0\r\n\r\n";

    // — Mixed → Related (HTML + inline images) → Alternative (plain + HTML)
    $msg  = "--{$boundaryMixed}\r\n"
          . "Content-Type: multipart/related; boundary=\"{$boundaryRelated}\"\r\n\r\n"
          . "--{$boundaryRelated}\r\n"
          . "Content-Type: multipart/alternative; boundary=\"{$boundaryAlt}\"\r\n\r\n"
          . "--{$boundaryAlt}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$plain}\r\n"
          . "--{$boundaryAlt}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n"
          . "--{$boundaryAlt}--\r\n";
    // Inline (cid:) attachments live inside the Related part
    foreach ($attachments as $att) {
        if (empty($att['inline']) || empty($att['cid'])) continue;
        $msg .= "--{$boundaryRelated}\r\n"
              . "Content-Type: {$att['mime']}; name=\"{$att['name']}\"\r\n"
              . "Content-Transfer-Encoding: base64\r\n"
              . "Content-ID: <{$att['cid']}>\r\n"
              . "Content-Disposition: inline; filename=\"{$att['name']}\"\r\n\r\n"
              . chunk_split($att['data'], 76, "\r\n") . "\r\n";
    }
    $msg .= "--{$boundaryRelated}--\r\n";
    // Regular (non-inline) attachments live at the Mixed level
    foreach ($attachments as $att) {
        if (!empty($att['inline'])) continue;
        $msg .= "--{$boundaryMixed}\r\n"
              . "Content-Type: {$att['mime']}; name=\"{$att['name']}\"\r\n"
              . "Content-Transfer-Encoding: base64\r\n"
              . "Content-Disposition: attachment; filename=\"{$att['name']}\"\r\n\r\n"
              . chunk_split($att['data'], 76, "\r\n") . "\r\n";
    }
    $msg .= "--{$boundaryMixed}--\r\n";

    fwrite($fp, $headers . $msg . ".\r\n");
    $sent = fgets($fp, 512);
    fwrite($fp, "QUIT\r\n"); fclose($fp);
    return strpos($sent, '250') !== false ? ['ok' => true] : ['ok' => false, 'error' => "Send failed: $sent"];
}

function ms_email_wrap(string $title, string $preheader, string $body): string {
    return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . htmlspecialchars($title) . '</title></head>'
    . '<body style="margin:0;padding:0;background:#f0f2f5;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,sans-serif;">'
    . '<span style="display:none;max-height:0;overflow:hidden;">' . htmlspecialchars($preheader) . '</span>'
    . '<table width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f0f2f5;padding:40px 16px;"><tr><td align="center">'
    . '<table width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px;width:100%;">'
    . '<tr><td style="background:#181b26;border-radius:12px 12px 0 0;padding:24px 36px;">'
    . '<span style="font-size:20px;font-weight:800;color:#E8751A;border-left:3px solid #E8751A;padding-left:12px;letter-spacing:-0.3px;">Market Sculpt</span>'
    . '</td></tr>'
    . '<tr><td style="background:#E8751A;height:3px;line-height:3px;font-size:3px;">&nbsp;</td></tr>'
    . '<tr><td style="background:#ffffff;padding:40px 36px;">' . $body . '</td></tr>'
    . '<tr><td style="background:#f8f9fb;border:1px solid #e5e7eb;border-top:none;border-radius:0 0 12px 12px;padding:20px 36px;text-align:center;">'
    . '<p style="margin:0;font-size:12px;color:#9ba3c0;line-height:1.8;">Market Sculpt LLC &nbsp;·&nbsp; <a href="https://marketsculpt.com" style="color:#E8751A;text-decoration:none;">marketsculpt.com</a><br>'
    . 'Questions? Reply to this email or reach us at <a href="mailto:parker@marketsculpt.com" style="color:#E8751A;text-decoration:none;">parker@marketsculpt.com</a></p>'
    . '</td></tr></table></td></tr></table></body></html>';
}

// ── Client portal PIN helpers ────────────────────────────────────────────────
// Ensure the portal PIN columns exist (idempotent). portal.php runs the same
// migration on its side; this covers the operator-side INSERT path so a token
// can be minted with a PIN even before any client has visited the portal.
function ms_ensure_portal_pin_columns(PDO $pdo): void {
    foreach ([
        "ALTER TABLE portal_tokens ADD COLUMN pin CHAR(6) DEFAULT NULL",
        "ALTER TABLE portal_tokens ADD COLUMN pin_attempts INT NOT NULL DEFAULT 0",
        "ALTER TABLE portal_tokens ADD COLUMN locked_until TIMESTAMP NULL DEFAULT NULL",
    ] as $ddl) {
        try { $pdo->exec($ddl); } catch (PDOException $e) { /* column already exists */ }
    }
}

// A 6-digit numeric access PIN for the client portal.
function ms_gen_portal_pin(): string {
    return str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

// Email the client their portal ACCESS PIN in a SEPARATE message from the one
// carrying the portal link, so a leaked link alone can't open the portal.
// Best-effort — returns the ms_smtp_send result, or null when there's no
// recipient on file.
function ms_send_portal_pin_email(?string $to, string $clientName, string $pin, string $noun): ?array {
    $to = trim((string)$to);
    if ($to === '') return null;
    $safeName = htmlspecialchars($clientName !== '' ? $clientName : 'there');
    $body = "<h1 style='margin:0 0 6px;font-size:24px;font-weight:800;color:#1a1d2e;'>Your Access PIN</h1>"
          . "<p style='margin:0 0 20px;font-size:15px;color:#6b7280;line-height:1.6;'>Hi {$safeName}, use this PIN to open your {$noun} in the Market Sculpt portal. We sent the portal link in a separate email.</p>"
          . "<div style='text-align:center;margin:8px 0 24px;'><span style='display:inline-block;font-size:34px;font-weight:800;letter-spacing:10px;color:#1a1d2e;background:#f4f6fa;border:1px solid #e5e7eb;border-radius:10px;padding:16px 22px 16px 32px;'>" . htmlspecialchars($pin) . "</span></div>"
          . "<p style='margin:0;font-size:13px;color:#9ba3c0;line-height:1.7;'>For your security, please don't share this PIN. If you weren't expecting this, you can safely ignore this email.</p>";
    $html = ms_email_wrap('Your Access PIN', 'Your Market Sculpt portal access PIN', $body);
    return ms_smtp_send([$to], 'Your Market Sculpt Portal PIN', $html);
}

function ms_detail_table(array $rows): string {
    $html = '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin:20px 0;">';
    foreach ($rows as $i => [$label, $value]) {
        $bg = $i % 2 === 0 ? '#f8f9fb' : '#ffffff';
        $html .= "<tr style='background:{$bg};'>"
              . "<td style='padding:10px 16px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#9ba3c0;width:38%;'>{$label}</td>"
              . "<td style='padding:10px 16px;font-size:14px;color:#1a1d2e;'>{$value}</td></tr>";
    }
    return $html . '</table>';
}

function ms_rfq_table(array $items, float $rate): string {
    $rows = '';
    foreach ($items as $item) {
        if (!($item['item'] ?? '') && !($item['qty'] ?? '') && !($item['priceRmb'] ?? '')) continue;
        $qty   = isset($item['qty'])      && $item['qty']      > 0 ? number_format((float)$item['qty'])    : '—';
        $rmb   = isset($item['priceRmb']) && $item['priceRmb'] > 0 ? (float)$item['priceRmb']              : 0;
        $usd   = $rmb > 0 ? '$' . number_format($rmb / $rate, 2) : '—';
        $tot   = ($rmb > 0 && isset($item['qty']) && $item['qty'] > 0)
               ? '$' . number_format(($rmb / $rate) * (float)$item['qty'], 2) : '—';
        $rows .= "<tr style='border-top:1px solid #f0f2f5;'>"
              . "<td style='padding:10px 12px;font-size:14px;color:#1a1d2e;'>" . htmlspecialchars($item['item'] ?? '—') . "</td>"
              . "<td style='padding:10px 12px;font-size:14px;color:#6b7280;text-align:center;'>{$qty}</td>"
              . "<td style='padding:10px 12px;font-size:14px;color:#1a1d2e;text-align:right;'>{$usd}</td>"
              . "<td style='padding:10px 12px;font-size:14px;font-weight:700;color:#1a1d2e;text-align:right;'>{$tot}</td></tr>";
    }
    $thead = '<thead><tr style="background:#f8f9fb;">'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:left;">Item</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:center;">Qty</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Unit (USD)</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Total</th>'
           . '</tr></thead>';
    return '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin:20px 0;">'
         . $thead . '<tbody>' . $rows . '</tbody></table>';
}

// Full order table for client email (Product grouping, USD only)
function ms_order_table_client(array $items, float $rate): string {
    $rows = '';
    $prevProduct = null;
    $grandTotal  = 0;
    $compTotal   = 0; // running tally of complimentary value for the "you saved" line below
    foreach ($items as $itm) {
        $product  = $itm['product'] ?? '';
        $itemName = $itm['item']    ?? '';
        $sku      = $itm['sku']     ?? '';
        $qty      = (float)($itm['qty']      ?? 0);
        $priceRmb = (float)($itm['priceRmb'] ?? 0);
        $isFee    = !empty($itm['isFee']);
        if (!$isFee && !$itemName && !$qty && !$priceRmb) continue;
        if ($product !== $prevProduct && $product !== '') {
            $rows .= '<tr style="background:#f8f9fb;"><td colspan="5" style="padding:8px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;">'
                   . htmlspecialchars($product) . '</td></tr>';
            $prevProduct = $product;
        }
        // ── Applied Additional Fee row ───────────────────────────────
        // Rendered with an orange-tinted background to set it apart
        // from product line items. Billed → shows the fee amount;
        // Complimentary → shows $0.00 with a green Complimentary tag
        // so the client knows it is included free as a value-add.
        if ($isFee) {
            $billed   = !empty($itm['feeBilled']);
            $feeUsd   = (float)($itm['feeUsd']     ?? 0);
            $feeFull  = (float)($itm['feeUsdFull'] ?? $feeUsd);
            $feeDesc  = (string)($itm['feeDesc']   ?? '');
            $descPart = $feeDesc !== '' ? '<span style="color:#9a3412;font-weight:400;"> — ' . htmlspecialchars($feeDesc) . '</span>' : '';
            $tag      = $billed
                ? ''
                : '<span style="display:inline-block;margin-left:8px;padding:1px 8px;border-radius:99px;background:#dcfce7;color:#15803d;font-size:10px;font-weight:800;letter-spacing:0.05em;text-transform:uppercase;vertical-align:middle;">Complimentary</span>';
            $shownAmt = $billed ? '$' . number_format($feeUsd, 2) : '$0.00';
            $amtColor = $billed ? '#1a1d2e' : '#15803d';
            $grandTotal += $billed ? $feeUsd : 0;
            $compTotal  += $billed ? 0 : $feeFull;
            $rows .= '<tr style="border-top:1px solid #fed7aa;background:#fff7ed;">'
                   . '<td colspan="3" style="padding:9px 12px;font-size:13px;color:#9a3412;font-weight:600;">'
                   . htmlspecialchars($itemName) . $descPart . $tag
                   . '</td>'
                   . '<td style="padding:9px 12px;font-size:14px;color:#6b7280;text-align:right;">—</td>'
                   . '<td style="padding:9px 12px;font-size:14px;font-weight:700;color:' . $amtColor . ';text-align:right;">' . $shownAmt . '</td>'
                   . '</tr>';
            continue;
        }
        $unitUsd = ($priceRmb > 0 && $rate > 0) ? '$' . number_format($priceRmb / $rate, 2) : '—';
        $totUsd  = ($priceRmb > 0 && $qty > 0 && $rate > 0) ? ($priceRmb / $rate) * $qty : 0;
        $totFmt  = $totUsd > 0 ? '$' . number_format($totUsd, 2) : '—';
        $qtyFmt  = $qty > 0 ? number_format($qty) : '—';
        $grandTotal += $totUsd;
        // Variant rows indent + ↳ marker under the product group.
        $isVar    = !empty($itm['isVariant']);
        $itemPad  = $isVar ? 'padding:9px 12px 9px 34px;' : 'padding:10px 12px;';
        $itemCol  = $isVar ? '#6b7280' : '#1a1d2e';
        $itemMark = $isVar ? '<span style="color:#c0c5d4;">&#8627;</span> ' : '';
        $rows .= '<tr style="border-top:1px solid #f0f2f5;">'
               . '<td style="' . $itemPad . 'font-size:14px;color:' . $itemCol . ';">' . $itemMark . htmlspecialchars($itemName) . '</td>'
               . '<td style="padding:10px 12px;font-size:13px;color:#6b7280;font-family:monospace;">' . htmlspecialchars($sku) . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;color:#6b7280;text-align:center;">' . $qtyFmt . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;color:#1a1d2e;text-align:right;">' . $unitUsd . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;font-weight:700;color:#1a1d2e;text-align:right;">' . $totFmt . '</td>'
               . '</tr>';
    }
    // Complimentary value callout — surfaces $X.XX of value-add when
    // any fees were marked complimentary, so the client sees the
    // total they are getting for free as a single number on the
    // email / portal in addition to the per-row tags above.
    if ($compTotal > 0) {
        $rows .= '<tr style="background:#f0fdf4;border-top:1px solid #bbf7d0;">'
               . '<td colspan="4" style="padding:10px 12px;font-size:13px;color:#15803d;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;">★ Complimentary Value Included</td>'
               . '<td style="padding:10px 12px;font-size:14px;font-weight:800;color:#15803d;text-align:right;">$' . number_format($compTotal, 2) . '</td>'
               . '</tr>';
    }
    if ($grandTotal > 0) {
        $rows .= '<tr style="background:#f8f9fb;border-top:2px solid #e5e7eb;">'
               . '<td colspan="4" style="padding:10px 12px;font-size:13px;color:#6b7280;font-weight:600;text-align:right;">Estimated Total</td>'
               . '<td style="padding:10px 12px;font-size:15px;font-weight:800;color:#1a1d2e;text-align:right;">$' . number_format($grandTotal, 2) . ' <span style="font-size:11px;font-weight:400;color:#9ba3c0;">USD</span></td>'
               . '</tr>';
    }
    $thead = '<thead><tr style="background:#f8f9fb;">'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:left;">Item</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:left;">SKU</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:center;">Qty</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Unit (USD)</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Total</th>'
           . '</tr></thead>';
    return '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin:20px 0;">'
         . $thead . '<tbody>' . $rows . '</tbody></table>';
}

// Clean client order card (2026 redesign): one row per line item — bold
// product title + muted descriptor ('sub'), a "Qty × price" column and a
// bold Amount. No group headers, no internal total (totals live in
// ms_order_totals_card). Used by the order-confirmed email + its preview.
function ms_order_card_client(array $items, float $rate): string {
    $rows = '';
    foreach ($items as $itm) {
        $isFee    = !empty($itm['isFee']);
        // Sub-component row (combine member / variant) — indented, qty only,
        // no price, no amount. Mirrors the Client Quote table.
        if (!empty($itm['isSub'])) {
            $sName = (string)($itm['item'] ?? '');
            $sQty  = (float)($itm['qty'] ?? 0);
            $rows .= '<tr><td style="padding:9px 4px 9px 22px;vertical-align:top;border-top:1px solid #f1f3f7;"><div style="font-size:13px;color:#6b7280;"><span style="color:#b6bdd0;margin-right:6px;">&#8627;</span>' . htmlspecialchars($sName !== '' ? $sName : '(unnamed)') . '</div></td>'
                   . '<td style="padding:9px 16px;font-size:12.5px;color:#9ba3c0;text-align:right;vertical-align:top;white-space:nowrap;border-top:1px solid #f1f3f7;">' . ($sQty > 0 ? number_format($sQty) : '') . '</td>'
                   . '<td style="padding:9px 2px 9px 16px;border-top:1px solid #f1f3f7;"></td></tr>';
            continue;
        }
        $title    = $isFee ? (string)($itm['item'] ?? 'Fee') : (string)($itm['product'] ?? '');
        $sub      = (string)($itm['sub'] ?? ($isFee ? (string)($itm['feeDesc'] ?? '') : ''));
        $qty      = (float)($itm['qty'] ?? 0);
        $priceRmb = (float)($itm['priceRmb'] ?? 0);
        if (!$isFee && $title === '' && $sub === '' && $qty <= 0 && $priceRmb <= 0) continue;
        $badge   = (!$isFee && !empty($itm['combinedN']))
            ? ' <span style="display:inline-block;margin-left:7px;padding:1px 7px;border-radius:9px;background:#eef2ff;color:#4f46e5;font-size:10px;font-weight:800;letter-spacing:0.04em;text-transform:uppercase;vertical-align:middle;">Combined &middot; ' . (int)$itm['combinedN'] . '</span>'
            : '';
        $subHtml = $sub !== '' ? '<div style="margin-top:3px;font-size:12.5px;color:#6b7280;line-height:1.45;">' . htmlspecialchars($sub) . '</div>' : '';
        if ($isFee) {
            $billed = !empty($itm['feeBilled']);
            $feeUsd = (float)($itm['feeUsd'] ?? 0);
            $tag    = $billed ? '' : '<span style="display:inline-block;margin-left:8px;padding:1px 8px;border-radius:99px;background:#dcfce7;color:#15803d;font-size:10px;font-weight:800;letter-spacing:0.05em;text-transform:uppercase;vertical-align:middle;">Complimentary</span>';
            $rows .= '<tr><td style="padding:14px 4px 14px 2px;vertical-align:top;border-top:1px solid #eef0f4;"><div style="font-size:14px;font-weight:700;color:#9a3412;">' . htmlspecialchars($title) . $tag . '</div>' . $subHtml . '</td>'
                   . '<td style="padding:14px 16px;font-size:13px;color:#9ba3c0;text-align:right;vertical-align:top;white-space:nowrap;border-top:1px solid #eef0f4;">&mdash;</td>'
                   . '<td style="padding:14px 2px 14px 16px;font-size:14px;font-weight:700;color:' . ($billed ? '#1a1d2e' : '#15803d') . ';text-align:right;vertical-align:top;white-space:nowrap;border-top:1px solid #eef0f4;">' . ($billed ? '$' . number_format($feeUsd, 2) : '$0.00') . '</td></tr>';
            continue;
        }
        $unit     = ($priceRmb > 0 && $rate > 0) ? $priceRmb / $rate : 0;
        // Prefer the committed line total (exact; kit qty × unit can drift).
        $tot      = (isset($itm['lineTotal']) && (float)$itm['lineTotal'] > 0)
                      ? (float)$itm['lineTotal']
                      : (($unit > 0 && $qty > 0) ? $unit * $qty : 0);
        $qtyPrice = ($qty > 0 && $unit > 0) ? number_format($qty) . ' &times; $' . number_format($unit, 2) : '&mdash;';
        $amtFmt   = $tot > 0 ? '$' . number_format($tot, 2) : '&mdash;';
        $rows .= '<tr><td style="padding:14px 4px 14px 2px;vertical-align:top;border-top:1px solid #eef0f4;"><div style="font-size:15px;font-weight:700;color:#1a1d2e;">' . htmlspecialchars($title) . $badge . '</div>' . $subHtml . '</td>'
               . '<td style="padding:14px 16px;font-size:13.5px;color:#6b7280;text-align:right;vertical-align:top;white-space:nowrap;border-top:1px solid #eef0f4;">' . $qtyPrice . '</td>'
               . '<td style="padding:14px 2px 14px 16px;font-size:15px;font-weight:700;color:#1a1d2e;text-align:right;vertical-align:top;white-space:nowrap;border-top:1px solid #eef0f4;">' . $amtFmt . '</td></tr>';
    }
    $thead = '<thead><tr>'
           . '<th style="padding:9px 4px 9px 12px;font-size:11px;font-weight:600;color:#9ba3c0;text-align:left;background:#f8f9fb;border-radius:8px 0 0 8px;">Item</th>'
           . '<th style="padding:9px 16px;font-size:11px;font-weight:600;color:#9ba3c0;text-align:right;background:#f8f9fb;">Qty &times; price</th>'
           . '<th style="padding:9px 12px 9px 16px;font-size:11px;font-weight:600;color:#9ba3c0;text-align:right;background:#f8f9fb;border-radius:0 8px 8px 0;">Amount</th>'
           . '</tr></thead>';
    return '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:0;margin:8px 0 0;">'
         . $thead . '<tbody>' . $rows . '</tbody></table>';
}

// Totals summary card for the order-confirmed email / preview: Products,
// Line items, Items subtotal (+ fees / complimentary when present), then a
// ruled Grand total. $t keys: products, lineItems, itemsSubtotal,
// feesSubtotal, comp, grand.
function ms_order_totals_card(array $t): string {
    $line = function ($label, $val) {
        return '<tr><td style="padding:5px 0;font-size:14px;color:#6b7280;">' . $label . '</td>'
             . '<td style="padding:5px 0;font-size:14px;color:#374151;text-align:right;white-space:nowrap;">' . $val . '</td></tr>';
    };
    $rows = '';
    if (isset($t['products']))      $rows .= $line('Products', (string)(int)$t['products']);
    if (isset($t['lineItems']))     $rows .= $line('Line items', (string)(int)$t['lineItems']);
    if (isset($t['itemsSubtotal'])) $rows .= $line('Items subtotal', '$' . number_format((float)$t['itemsSubtotal'], 2));
    if (!empty($t['feesSubtotal'])) $rows .= $line('Fees subtotal', '$' . number_format((float)$t['feesSubtotal'], 2));
    if (!empty($t['comp']))         $rows .= $line('&#9733; Complimentary value', '$' . number_format((float)$t['comp'], 2));
    $grand = '$' . number_format((float)($t['grand'] ?? 0), 2) . ' <span style="font-size:12px;font-weight:400;color:#9ba3c0;">USD</span>';
    $grandRow = '<tr><td style="padding:13px 0 0;font-size:15px;font-weight:700;color:#1a1d2e;border-top:1px solid #e5e7eb;">Grand total</td>'
              . '<td style="padding:13px 0 0;font-size:20px;font-weight:800;color:#1a1d2e;text-align:right;white-space:nowrap;border-top:1px solid #e5e7eb;">' . $grand . '</td></tr>';
    return '<div style="background:#f8f9fb;border-radius:10px;padding:16px 18px;margin:18px 0 0;">'
         . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">' . $rows . $grandRow . '</table></div>';
}

// Full order table for internal email (Product grouping, USD + RMB columns)
function ms_order_table_internal(array $items, float $rate): string {
    $rows = '';
    $prevProduct = null;
    $grandUsd    = 0;
    $grandRmb    = 0;
    $compTotal   = 0;
    foreach ($items as $itm) {
        $product  = $itm['product'] ?? '';
        $itemName = $itm['item']    ?? '';
        $sku      = $itm['sku']     ?? '';
        $qty      = (float)($itm['qty']      ?? 0);
        $priceRmb = (float)($itm['priceRmb'] ?? 0);
        $leadTime = (string)($itm['leadTime'] ?? '');
        $isFee    = !empty($itm['isFee']);
        if (!$isFee && !$itemName && !$qty && !$priceRmb) continue;
        if ($product !== $prevProduct && $product !== '') {
            $rows .= '<tr style="background:#f8f9fb;"><td colspan="7" style="padding:8px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#6b7280;">'
                   . htmlspecialchars($product) . '</td></tr>';
            $prevProduct = $product;
        }
        // ── Applied Additional Fee row ───────────────────────────────
        // Matches ms_order_table_client's fee handling: orange-tinted
        // row, billed → shows amount, complimentary → $0.00 with a
        // green tag. The internal table was previously rendering fee
        // rows like regular items (qty=0, priceRmb=0) which printed
        // an entire row of dashes and skipped the amount entirely —
        // and the Total at the bottom silently excluded all fees.
        if ($isFee) {
            $billed   = !empty($itm['feeBilled']);
            $feeUsd   = (float)($itm['feeUsd']     ?? 0);
            $feeFull  = (float)($itm['feeUsdFull'] ?? $feeUsd);
            $feeDesc  = (string)($itm['feeDesc']   ?? '');
            $descPart = $feeDesc !== '' ? '<span style="color:#9a3412;font-weight:400;"> — ' . htmlspecialchars($feeDesc) . '</span>' : '';
            $tag      = $billed
                ? ''
                : '<span style="display:inline-block;margin-left:8px;padding:1px 8px;border-radius:99px;background:#dcfce7;color:#15803d;font-size:10px;font-weight:800;letter-spacing:0.05em;text-transform:uppercase;vertical-align:middle;">Complimentary</span>';
            $shownUsd = $billed ? '$' . number_format($feeUsd, 2) : '$0.00';
            $shownRmb = $billed ? '¥' . number_format($feeUsd * $rate, 2) : '¥0.00';
            $amtColor = $billed ? '#1a1d2e' : '#15803d';
            $grandUsd += $billed ? $feeUsd : 0;
            $grandRmb += $billed ? $feeUsd * $rate : 0;
            $compTotal += $billed ? 0 : $feeFull;
            $rows .= '<tr style="border-top:1px solid #fed7aa;background:#fff7ed;">'
                   . '<td colspan="4" style="padding:9px 12px;font-size:13px;color:#9a3412;font-weight:600;">'
                   . htmlspecialchars($itemName) . $descPart . $tag . '</td>'
                   . '<td style="padding:9px 12px;font-size:14px;color:#6b7280;text-align:right;">' . $shownRmb . '</td>'
                   . '<td style="padding:9px 12px;font-size:14px;font-weight:700;color:' . $amtColor . ';text-align:right;">' . $shownUsd . '</td>'
                   . '<td style="padding:9px 12px;font-size:13px;color:#6b7280;text-align:center;">—</td>'
                   . '</tr>';
            continue;
        }
        $unitUsd  = ($priceRmb > 0 && $rate > 0) ? '$' . number_format($priceRmb / $rate, 2) : '—';
        $unitRmb  = $priceRmb > 0 ? '¥' . number_format($priceRmb, 2) : '—';
        $totUsd   = ($priceRmb > 0 && $qty > 0 && $rate > 0) ? ($priceRmb / $rate) * $qty : 0;
        $totRmb   = ($priceRmb > 0 && $qty > 0) ? $priceRmb * $qty : 0;
        $totUsdFmt = $totUsd > 0 ? '$' . number_format($totUsd, 2) : '—';
        $qtyFmt   = $qty > 0 ? number_format($qty) : '—';
        $leadFmt  = $leadTime ? htmlspecialchars($leadTime) . 'd' : '—';
        $grandUsd += $totUsd;
        $grandRmb += $totRmb;
        // Variant rows sit visually under their product group with a
        // deeper indent + a ↳ marker so the parent → variant
        // hierarchy reads at a glance.
        $isVar    = !empty($itm['isVariant']);
        $itemPad  = $isVar ? 'padding:9px 12px 9px 34px;' : 'padding:10px 12px;';
        $itemCol  = $isVar ? '#6b7280' : '#1a1d2e';
        $itemMark = $isVar ? '<span style="color:#c0c5d4;">&#8627;</span> ' : '';
        $rows .= '<tr style="border-top:1px solid #f0f2f5;">'
               . '<td style="' . $itemPad . 'font-size:14px;color:' . $itemCol . ';">' . $itemMark . htmlspecialchars($itemName) . '</td>'
               . '<td style="padding:10px 12px;font-size:13px;color:#6b7280;font-family:monospace;">' . htmlspecialchars($sku) . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;color:#6b7280;text-align:center;">' . $qtyFmt . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;color:#1a1d2e;text-align:right;">' . $unitUsd . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;color:#6b7280;text-align:right;">' . $unitRmb . '</td>'
               . '<td style="padding:10px 12px;font-size:14px;font-weight:700;color:#1a1d2e;text-align:right;">' . $totUsdFmt . '</td>'
               . '<td style="padding:10px 12px;font-size:13px;color:#6b7280;text-align:center;">' . $leadFmt . '</td>'
               . '</tr>';
    }
    if ($compTotal > 0) {
        $rows .= '<tr style="background:#f0fdf4;border-top:1px solid #bbf7d0;">'
               . '<td colspan="6" style="padding:10px 12px;font-size:13px;color:#15803d;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;">★ Complimentary Value Included</td>'
               . '<td style="padding:10px 12px;font-size:14px;font-weight:800;color:#15803d;text-align:right;">$' . number_format($compTotal, 2) . '</td>'
               . '</tr>';
    }
    if ($grandUsd > 0) {
        $rows .= '<tr style="background:#f8f9fb;border-top:2px solid #e5e7eb;">'
               . '<td colspan="5" style="padding:10px 12px;font-size:13px;color:#6b7280;font-weight:600;text-align:right;">Total</td>'
               . '<td style="padding:10px 12px;font-size:15px;font-weight:800;color:#1a1d2e;text-align:right;">$' . number_format($grandUsd, 2) . ' USD</td>'
               . '<td style="padding:10px 12px;font-size:13px;color:#6b7280;text-align:right;">¥' . number_format($grandRmb, 2) . '</td>'
               . '</tr>';
    }
    $thead = '<thead><tr style="background:#f8f9fb;">'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:left;">Item</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:left;">SKU</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:center;">Qty</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Unit (USD)</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Unit (RMB)</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:right;">Total (USD)</th>'
           . '<th style="padding:10px 12px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.05em;color:#9ba3c0;text-align:center;">Lead</th>'
           . '</tr></thead>';
    return '<table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e5e7eb;border-radius:8px;overflow:hidden;margin:20px 0;">'
         . $thead . '<tbody>' . $rows . '</tbody></table>';
}

// Shared commission writer — used by promote_to_sku AND recompute_commissions
// so both code paths produce identical row shape and totals.
//
// Behavior: UPSERT one row per role (AM and/or SP) the client has set. Paid
// rows are LEFT ALONE (we don't retroactively rewrite history once payout has
// happened). Pending/estimate rows get their totals refreshed each call —
// that's how the backfill corrects rows written before AM/SP was assigned,
// and how the per-workbook sum corrects the old per-item-undercount bug
// (UNIQUE KEY on (workbook_id, role, employee) used to make only the first
// item's amount stick on a multi-item promote).
//
// $client must be a row from `clients` with id, name, account_manager,
// salesperson, operations_person, account_manager_pct, salesperson_pct,
// operations_pct. The _pct columns are per-client overrides for AM/SP
// (stored as percent — 20.00 == 20%). When NULL/blank we fall back to
// the AM/SP default (0%, supplied via $defaultPct).
//
// The OPERATIONS rate is now sourced GLOBALLY from the assigned user's
// users.commission_pct (default 10% when NULL). The per-client
// operations_pct column is ignored — the Client Details UI no longer
// exposes it, and the operator manages the rate from User Management.
// $clientTotalUsd is the workbook-wide total in USD that the client pays us.
function ms_record_commissions_for_workbook(
    PDO $pdo, array $client, int $workbookId, ?string $sku,
    ?string $productName, float $clientTotalUsd,
    int $isEstimate = 1, float $defaultPct = 0.0
): int {
    $am = trim((string)($client['account_manager']   ?? ''));
    $sp = trim((string)($client['salesperson']       ?? ''));
    // Operations is now hardcoded to Karen on every client. The per-client
    // operations_person column is no longer surfaced in the UI — Karen
    // always gets her cut, with the rate sourced from her user record
    // (default 10%). Set operations_person='' on a client only if you
    // explicitly want to opt that client out (no current UI for that).
    $op = 'Karen';
    if ($clientTotalUsd <= 0) return 0;

    // Resolve per-role rate: NULL/'' on the client → role default. Stored
    // as percent → divide by 100 to get the decimal fraction the table
    // holds. AM/SP default to 0% (caller-supplied $defaultPct, which now
    // defaults to 0.0); operations is resolved below from the user record.
    $resolveRate = function ($pct, $roleDefault) {
        $usePct = ($pct === null || $pct === '') ? $roleDefault : (float)$pct;
        return $usePct / 100.0;
    };
    $amRate = $resolveRate($client['account_manager_pct'] ?? null, $defaultPct);
    $spRate = $resolveRate($client['salesperson_pct']     ?? null, $defaultPct);

    // Operations rate: per-user setting from users.commission_pct, falling
    // back to 10% when the user record is missing or commission_pct is
    // NULL. Match by display_name (preferred) or username so the operator
    // can rename Karen later without breaking the join. ms_op_user_rate
    // is a static cache to avoid one query per workbook in
    // recompute_commissions, which walks every promoted/active workbook.
    static $opRateCache = [];
    if (!array_key_exists($op, $opRateCache)) {
        if ($op === '') {
            $opRateCache[$op] = 0.10;
        } else {
            $u = $pdo->prepare("SELECT commission_pct FROM users WHERE display_name = ? OR username = ? LIMIT 1");
            $u->execute([$op, $op]);
            $row = $u->fetch();
            $opRateCache[$op] = ($row && $row['commission_pct'] !== null && $row['commission_pct'] !== '')
                ? ((float)$row['commission_pct'] / 100.0)
                : 0.10;
        }
    }
    $opRate = $opRateCache[$op];

    // ON DUPLICATE KEY UPDATE keeps paid rows frozen via the IF() guard. New
    // rows insert cleanly; pending/estimate rows pick up the latest total
    // AND the latest rate (so editing the % field updates existing rows).
    $sql = "
        INSERT INTO commissions
          (client_id, client_name, workbook_id, sku, product_name,
           role, employee, client_total_usd, commission_rate, commission_amount, is_estimate)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
          client_total_usd  = IF(status = 'paid', client_total_usd,  VALUES(client_total_usd)),
          commission_rate   = IF(status = 'paid', commission_rate,   VALUES(commission_rate)),
          commission_amount = IF(status = 'paid', commission_amount, VALUES(commission_amount)),
          is_estimate       = IF(status = 'paid', is_estimate,       VALUES(is_estimate)),
          sku               = IF(status = 'paid', sku,               COALESCE(VALUES(sku), sku)),
          product_name      = IF(status = 'paid', product_name,      COALESCE(VALUES(product_name), product_name))
    ";
    $stmt = $pdo->prepare($sql);

    $written = 0;
    $totalRounded = round($clientTotalUsd, 2);
    $roles = [];
    if ($am !== '') $roles[] = ['account_manager', $am, $amRate];
    if ($sp !== '') $roles[] = ['salesperson',     $sp, $spRate];
    if ($op !== '') $roles[] = ['operations',      $op, $opRate];
    foreach ($roles as [$role, $emp, $rate]) {
        $stmt->execute([
            (int)$client['id'],
            $client['name'] ?? null,
            $workbookId,
            $sku,
            $productName,
            $role,
            $emp,
            $totalRounded,
            $rate,
            round($clientTotalUsd * $rate, 2),
            $isEstimate,
        ]);
        // rowCount() == 1 on insert, 2 on update via ON DUPLICATE KEY UPDATE,
        // 0 if nothing changed. Either way, count it as a "touch".
        if ($stmt->rowCount() > 0) $written++;
    }
    return $written;
}

// Pull the latest USD↔CNY rate the client cached in app_state. Falls back
// to the legacy 7.24 when nothing's been stashed yet. promote_to_sku writes
// the live rate on every promote so this value is normally fresh.
function ms_current_fx_rate(PDO $pdo): float {
    try {
        $s = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ? LIMIT 1");
        $s->execute(['fx_usd_cny']);
        $row = $s->fetchColumn();
        if ($row) {
            $blob = json_decode($row, true);
            $rate = isset($blob['rate']) ? (float)$blob['rate'] : 0;
            if ($rate > 0) return $rate;
        }
    } catch (Exception $_) {}
    return 7.24;
}

// Sum a workbook's rfqItems into a single USD total. Mirrors the front-end's
// USD = priceRmb / USD_TO_RMB conversion so totals match what users see on
// Pricing. The default rate is the LEGACY 7.24 for callers that don't pass
// the live rate explicitly — every commission path now resolves the rate
// via ms_current_fx_rate() before calling in so the recompute matches the
// live workbook UI.
function ms_workbook_total_usd_from_detail(?string $detailJson, float $usdRmbRate = 7.24): float {
    if (!$detailJson) return 0;
    $details = json_decode($detailJson, true);
    if (!is_array($details)) return 0;
    $items = $details['rfqItems'] ?? [];
    if (!is_array($items)) return 0;
    $total = 0;
    foreach ($items as $it) {
        $qty = (float)($it['qty']      ?? 0);
        $rmb = (float)($it['priceRmb'] ?? 0);
        if ($qty > 0 && $rmb > 0 && $usdRmbRate > 0) {
            $total += $qty * ($rmb / $usdRmbRate);
        }
    }
    return $total;
}

// Customer-facing Client Quote total (Sale Per × qty + applied fees)
// cached on the workbook detail by the JS Pricing-tab renderer. This
// is what the customer is actually charged. Returned as 0 when the
// operator hasn't typed Sale Per yet, so callers can fall back to the
// RFQ-derived (cost-side) total above. Decoupling the two is the whole
// point — old behavior commissioned against our COST, which under-pays
// the AM/SP/Ops on every workbook with margin.
function ms_workbook_client_quote_total_from_detail(?string $detailJson): float {
    if (!$detailJson) return 0;
    $details = json_decode($detailJson, true);
    if (!is_array($details)) return 0;
    $v = (float)($details['pricingClientQuoteTotal'] ?? 0);
    return $v > 0 ? $v : 0;
}

// Global safety net: any uncaught exception/error inside an action used to
// kill the request mid-output, so the client received an EMPTY body and
// JSON.parse threw "Unexpected end of JSON input" (e.g. duplicate_workbook
// hitting a DB limit). Catch everything and always emit a JSON error so the
// client can show the real reason instead of a blank failure.
try {
switch ($action) {

    // ─── CLIENTS ───────────────────────────────────────

    case 'get_clients':
        $stmt = $pdo->query("SELECT * FROM clients WHERE deleted_at IS NULL ORDER BY name ASC");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    case 'add_client':
        if (empty($input['name'])) {
            echo json_encode(['success' => false, 'error' => 'Client name required']);
            break;
        }
        try {
            // Account manager + salesperson are optional on create. If absent
            // they stay NULL and can be set later via save_client_detail.
            $am  = isset($input['account_manager']) ? trim((string)$input['account_manager']) : '';
            $sp  = isset($input['salesperson'])     ? trim((string)$input['salesperson'])     : '';
            $stmt = $pdo->prepare("INSERT INTO clients (name, account_manager, salesperson) VALUES (?, ?, ?)");
            $stmt->execute([
                trim($input['name']),
                $am !== '' ? $am : null,
                $sp !== '' ? $sp : null,
            ]);
            echo json_encode([
                'success' => true,
                'id' => $pdo->lastInsertId(),
                'name' => trim($input['name']),
                'account_manager' => $am !== '' ? $am : null,
                'salesperson' => $sp !== '' ? $sp : null,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                echo json_encode(['success' => false, 'error' => 'Client already exists']);
            } else {
                echo json_encode(['success' => false, 'error' => $e->getMessage()]);
            }
        }
        break;

    case 'rename_client':
        $cid     = (int)($input['id'] ?? 0);
        $newName = trim((string)($input['new_name'] ?? ''));
        if (!$cid || $newName === '') {
            echo json_encode(['success' => false, 'error' => 'Client id and new name required']);
            break;
        }
        // Reject a collision with another live client (case-insensitive).
        $dup = $pdo->prepare("SELECT id FROM clients WHERE deleted_at IS NULL AND id <> ? AND LOWER(name) = LOWER(?) LIMIT 1");
        $dup->execute([$cid, $newName]);
        if ($dup->fetchColumn()) {
            echo json_encode(['success' => false, 'error' => 'Another client already has that name']);
            break;
        }
        try {
            // Workbooks reference the client by client_id, so this single-row
            // update surfaces the new name everywhere the join is used.
            $stmt = $pdo->prepare("UPDATE clients SET name = ?, updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$newName, $cid]);
            echo json_encode(['success' => true, 'id' => $cid, 'name' => $newName]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => ($e->getCode() == 23000) ? 'Another client already has that name' : $e->getMessage()]);
        }
        break;

    case 'delete_client':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Client ID required']);
            break;
        }
        $deletedBy = $input['deleted_by'] ?? '';
        // Soft-delete client
        $stmt = $pdo->prepare("UPDATE clients SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$deletedBy, $input['id']]);
        // Soft-delete all its workbooks
        $stmt = $pdo->prepare("UPDATE workbooks SET deleted_at = NOW(), deleted_by = ? WHERE client_id = ? AND deleted_at IS NULL");
        $stmt->execute([$deletedBy, $input['id']]);
        echo json_encode(['success' => true]);
        break;

    case 'save_client_detail':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Client ID required']);
            break;
        }
        $allowed = ['email', 'phone', 'primary_contact',
                    'email2', 'phone2', 'primary_contact2',
                    'billing_address', 'shipping_address', 'notes',
                    'account_manager', 'salesperson', 'operations_person',
                    'account_manager_pct', 'salesperson_pct', 'operations_pct',
                    'default_margin_pct', 'portal_enabled'];
        // Numeric overrides → NULL when blank so the helper falls back to the
        // default rate. Pre-validate so a stray "abc" can't poison the column.
        $numericCols = ['account_manager_pct' => true, 'salesperson_pct' => true, 'operations_pct' => true, 'default_margin_pct' => true];
        // Boolean (0/1) columns — coerced to a strict int so the switch can't
        // be poisoned by a stray value.
        $boolCols = ['portal_enabled' => true];
        $fields = [];
        $params = [];
        foreach ($allowed as $col) {
            if (array_key_exists($col, $input)) {
                $val = $input[$col];
                if (isset($boolCols[$col])) {
                    $val = (!empty($val) && $val !== '0') ? 1 : 0;
                    $fields[] = "$col = ?";
                    $params[] = $val;
                    continue;
                }
                if (isset($numericCols[$col])) {
                    if ($val === '' || $val === null) {
                        $val = null;
                    } else if (is_numeric($val)) {
                        $val = (float)$val;
                    } else {
                        // Reject non-numeric — skip this field rather than fail the whole save.
                        continue;
                    }
                }
                $fields[] = "$col = ?";
                $params[] = $val;
            }
        }
        if (empty($fields)) {
            echo json_encode(['success' => false, 'error' => 'No fields to update']);
            break;
        }
        $params[] = $input['id'];
        $pdo->prepare("UPDATE clients SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        echo json_encode(['success' => true]);
        break;

    // ─── WORKBOOKS ─────────────────────────────────────

    case 'get_workbooks':
        $clientId = $_GET['client_id'] ?? null;
        if ($clientId) {
            $stmt = $pdo->prepare("
                SELECT w.*, c.name as client_name
                FROM workbooks w
                JOIN clients c ON w.client_id = c.id
                WHERE w.client_id = ? AND w.deleted_at IS NULL
                ORDER BY w.created_at DESC
            ");
            $stmt->execute([$clientId]);
        } else {
            $stmt = $pdo->query("
                SELECT w.*, c.name as client_name
                FROM workbooks w
                JOIN clients c ON w.client_id = c.id
                WHERE w.deleted_at IS NULL
                ORDER BY w.updated_at DESC
            ");
        }
        $workbooks = $stmt->fetchAll();
        foreach ($workbooks as &$wb) {
            $wb['detail'] = $wb['detail_json'] ? json_decode($wb['detail_json'], true) : null;
            unset($wb['detail_json']);
        }
        echo json_encode(['success' => true, 'data' => $workbooks]);
        break;

    case 'get_workbook':
        $id = $_GET['id'] ?? null;
        if (!$id) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $stmt = $pdo->prepare("
            SELECT w.*, c.name as client_name
            FROM workbooks w
            JOIN clients c ON w.client_id = c.id
            WHERE w.id = ?
        ");
        $stmt->execute([$id]);
        $wb = $stmt->fetch();
        if ($wb) {
            $wb['detail'] = $wb['detail_json'] ? json_decode($wb['detail_json'], true) : null;
            unset($wb['detail_json']);
        }
        echo json_encode(['success' => true, 'data' => $wb]);
        break;

    case 'add_workbook':
        if (empty($input['client_id']) || empty($input['product_name'])) {
            echo json_encode(['success' => false, 'error' => 'Client ID and product name required']);
            break;
        }
        $productName = trim($input['product_name']);
        $description = trim($input['description'] ?? '');
        // Dedup guard: if a non-deleted workbook for this client already exists with
        // the same product name, return its id instead of inserting a duplicate.
        // Prevents client-side seed/retry bugs from creating parallel copies.
        // Explicit opt-out via allow_duplicate=true (for intentional copies via duplicate_workbook).
        $allowDup = !empty($input['allow_duplicate']);
        if (!$allowDup) {
            $dupStmt = $pdo->prepare("
                SELECT id FROM workbooks
                WHERE client_id = ? AND product_name = ? AND deleted_at IS NULL
                LIMIT 1
            ");
            $dupStmt->execute([$input['client_id'], $productName]);
            $existing = $dupStmt->fetch();
            if ($existing) {
                echo json_encode(['success' => true, 'id' => $existing['id'], 'deduped' => true]);
                break;
            }
        }
        $detail = $input['detail'] ?? [];
        try {
            $stmt = $pdo->prepare("
                INSERT INTO workbooks (client_id, product_name, description, flow_step, detail_json)
                VALUES (?, ?, ?, 0, ?)
            ");
            $stmt->execute([
                $input['client_id'],
                $productName,
                $description,
                json_encode($detail)
            ]);
            echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
        } catch (PDOException $e) {
            // Race-safe fallback: if the UNIQUE (client_id, product_name, deleted_at)
            // constraint fires (concurrent requests slipped past the app-layer check),
            // look up the winner and return its id so the client treats the call as
            // a no-op rather than an error.
            if ($e->getCode() === '23000' && !$allowDup) {
                $recover = $pdo->prepare("SELECT id FROM workbooks WHERE client_id = ? AND product_name = ? AND deleted_at IS NULL LIMIT 1");
                $recover->execute([$input['client_id'], $productName]);
                $winner = $recover->fetch();
                if ($winner) {
                    echo json_encode(['success' => true, 'id' => $winner['id'], 'deduped' => true, 'race_recovered' => true]);
                    break;
                }
            }
            throw $e;
        }
        break;

    case 'update_workbook':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $fields = [];
        $params = [];

        if (isset($input['product_name'])) {
            $fields[] = 'product_name = ?';
            $params[] = trim($input['product_name']);
        }
        if (isset($input['description'])) {
            $fields[] = 'description = ?';
            $params[] = trim($input['description']);
        }
        if (isset($input['flow_step'])) {
            $fields[] = 'flow_step = ?';
            $params[] = (int)$input['flow_step'];
        }
        if (isset($input['detail'])) {
            $fields[] = 'detail_json = ?';
            $params[] = json_encode($input['detail']);
        }

        if (empty($fields)) {
            echo json_encode(['success' => false, 'error' => 'No fields to update']);
            break;
        }

        $params[] = $input['id'];
        $sql = "UPDATE workbooks SET " . implode(', ', $fields) . " WHERE id = ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        echo json_encode(['success' => true]);
        break;

    case 'update_flow':
        if (!isset($input['id']) || !isset($input['flow_step'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID and flow_step required']);
            break;
        }
        $stmt = $pdo->prepare("UPDATE workbooks SET flow_step = ? WHERE id = ?");
        $stmt->execute([(int)$input['flow_step'], $input['id']]);
        echo json_encode(['success' => true]);
        break;

    /*
     * submit_for_review — Karen has finished her edits and is pinging
     * Jackson + Parker to look. Idempotent.
     *
     * NEW POLICY (per UX direction): this action no longer advances
     * the fulfillment flow_step. It ONLY:
     *   1. Sets detail.sentForReview = true (+ sentForReviewAt).
     *   2. Emails the internal reviewers.
     * The user advances the flow stage manually via the status-bar
     * advance button when they're ready. That keeps the RFQ Queue
     * clear (it filters out sentForReview workbooks) without
     * silently jumping the workbook into 'Quote to Client'.
     *
     * Refuses only when the workbook has been archived. Stage 0 used
     * to be rejected too, but since flow isn't touched there's no
     * harm in pinging reviewers even before the queue submit — kept
     * an explicit guard anyway because there's nothing to review
     * pre-submit.
     */
    case 'submit_for_review': {
        if (empty($input['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        $wbId = (int)$input['workbook_id'];

        $stmt = $pdo->prepare("SELECT id, flow_step, deleted_at FROM workbooks WHERE id = ?");
        $stmt->execute([$wbId]);
        $wb = $stmt->fetch();
        if (!$wb) {
            echo json_encode(['success' => false, 'error' => 'Workbook not found']);
            break;
        }
        if (!empty($wb['deleted_at'])) {
            echo json_encode(['success' => false, 'error' => 'This workbook has been archived.']);
            break;
        }
        $curStep = (int)$wb['flow_step'];
        if ($curStep < 1) {
            echo json_encode([
                'success' => false,
                'error'   => 'This workbook hasn\'t been submitted yet. Send it to the RFQ Queue first.'
            ]);
            break;
        }

        // No flow advance. The 're_sent' flag tells the frontend
        // whether this is the first ping (false) or a follow-up
        // (true — i.e. sentForReview was already set on the detail).
        $reSent  = false;
        $newStep = $curStep;
        try {
            $check = $pdo->prepare("SELECT JSON_EXTRACT(detail_json, '$.sentForReview') AS sf FROM workbooks WHERE id = ?");
            $check->execute([$wbId]);
            $row = $check->fetch();
            $reSent = $row && ($row['sf'] === 'true' || $row['sf'] === true || $row['sf'] === 1 || $row['sf'] === '1');
        } catch (Throwable $_e) { /* JSON_EXTRACT unsupported → treat as first send */ }

        // Persist the 'sent for review' flag into detail_json so the
        // in-workbook 'Send for Review' button stays in its filled
        // 'Sent ✓' state across reloads, AND so the RFQ Queue +
        // Ready-for-Review queue agree on which side this workbook
        // belongs on (sentForReview is the divider).
        try {
            $pdo->prepare(
                "UPDATE workbooks
                 SET detail_json = JSON_SET(
                       COALESCE(detail_json, JSON_OBJECT()),
                       '$.sentForReview',   CAST('true' AS JSON),
                       '$.sentForReviewAt', ?
                     )
                 WHERE id = ?"
            )->execute([gmdate('c'), $wbId]);
        } catch (Throwable $_e) {
            error_log('[submit_for_review] JSON_SET failed: ' . $_e->getMessage());
        }

        // Build the flow object the frontend status-bar renderer expects:
        // cumulative booleans up to + including the current step.
        $flowKeys = ['quoteChina', 'quoteSubmitted', 'quoteClient', 'clientApproved', 'officeInvoice', 'confirmedPayment', 'orderChina'];
        $flow = [];
        foreach ($flowKeys as $idx => $k) { $flow[$k] = ($idx <= $newStep); }

        // Email the internal review list. Best-effort: if SMTP fails,
        // the flow advance still stands (we don't roll back) but the
        // operator gets a flagged response so they know to ping
        // Jackson + Parker manually.
        $clientName  = trim((string)($input['client_name']  ?? ''));
        $productName = trim((string)($input['product_name'] ?? ''));
        $reviewer    = trim((string)($_SESSION['username']  ?? ($_SESSION['email'] ?? 'Someone')));
        // Jackson is the reviewer/approver; Parker is cc'd.
        $internal    = ['jackson@marketsculpt.com'];
        $reviewCc    = ['parker@marketsculpt.com'];

        $hostBase = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
        $clientSafe = rawurlencode($clientName);
        $wbUrl    = $hostBase . '/#/client/' . $clientSafe . '/workbook/' . $wbId;
        $esc = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

        $subject = 'Workbook ready for review: ' . ($productName !== '' ? $productName : ('Workbook #' . $wbId))
                 . ($clientName !== '' ? ' — ' . $clientName : '');
        $html = '<!doctype html><html><body style="font-family:-apple-system,Segoe UI,Roboto,sans-serif; font-size:14px; color:#1a1a1a; max-width:560px;">'
              . '<p>' . $esc($reviewer) . ' has finished editing a workbook in the RFQ Queue and marked it ready for your review.</p>'
              . '<table style="border-collapse:collapse; margin:14px 0; font-size:13px;">'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Client</td><td style="padding:4px 0; font-weight:600;">' . $esc($clientName !== '' ? $clientName : '—') . '</td></tr>'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Workbook</td><td style="padding:4px 0; font-weight:600;">' . $esc($productName !== '' ? $productName : ('#' . $wbId)) . '</td></tr>'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Workbook&nbsp;ID</td><td style="padding:4px 0;">#' . (int)$wbId . '</td></tr>'
              . '</table>'
              . '<p><a href="' . $esc($wbUrl) . '" style="display:inline-block; background:#5b6fcc; color:#fff; padding:9px 18px; border-radius:6px; text-decoration:none; font-weight:600;">Open Workbook</a></p>'
              . ($reSent
                  ? '<p style="color:#666; font-size:12px; margin-top:20px;">(Reminder — Karen already pinged you on this workbook; she\'s asking for another look.)</p>'
                  : '<p style="color:#666; font-size:12px; margin-top:20px;">Open the workbook and advance the status when you\'re ready to push it to the client.</p>')
              . '</body></html>';

        $mail = ms_smtp_send($internal, $subject, $html, $reviewCc);

        echo json_encode([
            'success'    => true,
            'flow_step'  => $newStep,
            'flow'       => $flow,
            're_sent'    => $reSent,
            'email_sent' => !empty($mail['ok']),
            'email_error'=> empty($mail['ok']) ? ($mail['error'] ?? 'unknown') : null,
            'reviewers'  => array_merge($internal, $reviewCc),
        ]);
        break;
    }

    /**
     * send_art_update — the operator uploaded new art and wants Karen to
     * review/approve it. Emails Karen (cc Parker) with the client, product,
     * art file count, art status/notes, and a link straight to the workbook.
     * Pass preview=true to get the rendered subject/html/recipients back
     * WITHOUT sending (drives the in-app email preview window).
     */
    case 'send_art_update': {
        if (empty($input['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        $wbId = (int)$input['workbook_id'];
        $stmt = $pdo->prepare("SELECT product_name, detail_json, deleted_at FROM workbooks WHERE id = ?");
        $stmt->execute([$wbId]);
        $wb = $stmt->fetch();
        if (!$wb) { echo json_encode(['success' => false, 'error' => 'Workbook not found']); break; }
        if (!empty($wb['deleted_at'])) { echo json_encode(['success' => false, 'error' => 'This workbook has been archived.']); break; }

        $detail    = json_decode($wb['detail_json'] ?: '{}', true) ?: [];
        $artImages = (isset($detail['artImages']) && is_array($detail['artImages'])) ? $detail['artImages'] : [];
        $artCount  = count($artImages);
        $artStatus = trim((string)($detail['artStatus'] ?? ''));
        $artNotes  = trim((string)($detail['artNotes']  ?? ''));

        $clientName  = trim((string)($input['client_name']  ?? ''));
        $productName = trim((string)($input['product_name'] ?? ($wb['product_name'] ?? '')));
        $sender      = trim((string)($_SESSION['username'] ?? ($_SESSION['email'] ?? 'Someone')));

        $to = ['karen@marketsculpt.com'];
        $cc = ['parker@marketsculpt.com'];

        $hostBase   = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
        $wbUrl      = $hostBase . '/#/client/' . rawurlencode($clientName) . '/workbook/' . $wbId;
        $esc        = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

        $subject = 'New art needs approval: ' . ($productName !== '' ? $productName : ('Workbook #' . $wbId))
                 . ($clientName !== '' ? ' — ' . $clientName : '');
        $html = '<!doctype html><html><body style="font-family:-apple-system,Segoe UI,Roboto,sans-serif; font-size:14px; color:#1a1a1a; max-width:560px;">'
              . '<p>' . $esc($sender) . ' uploaded new art that needs your review &amp; approval.</p>'
              . '<table style="border-collapse:collapse; margin:14px 0; font-size:13px;">'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Client</td><td style="padding:4px 0; font-weight:600;">' . $esc($clientName !== '' ? $clientName : '—') . '</td></tr>'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Product</td><td style="padding:4px 0; font-weight:600;">' . $esc($productName !== '' ? $productName : ('#' . $wbId)) . '</td></tr>'
              . '<tr><td style="padding:4px 12px 4px 0; color:#666;">Art&nbsp;files</td><td style="padding:4px 0;">' . (int)$artCount . ' file' . ($artCount === 1 ? '' : 's') . '</td></tr>'
              . ($artStatus !== '' ? '<tr><td style="padding:4px 12px 4px 0; color:#666;">Status</td><td style="padding:4px 0;">' . $esc($artStatus) . '</td></tr>' : '')
              . '</table>'
              . ($artNotes !== '' ? '<p style="color:#444; background:#f7f7f5; border-radius:6px; padding:10px 12px;"><strong>Art notes:</strong><br>' . nl2br($esc($artNotes)) . '</p>' : '')
              . '<p><a href="' . $esc($wbUrl) . '" style="display:inline-block; background:#E8751A; color:#fff; padding:9px 18px; border-radius:6px; text-decoration:none; font-weight:600;">Review Art</a></p>'
              . '<p style="color:#666; font-size:12px; margin-top:20px;">Open the workbook\'s Art tab to review and approve the uploaded artwork.</p>'
              . '</body></html>';

        if (!empty($input['preview'])) {
            echo json_encode(['success' => true, 'preview' => true, 'subject' => $subject, 'html' => $html, 'to' => $to, 'cc' => $cc]);
            break;
        }

        $mail = ms_smtp_send($to, $subject, $html, $cc);
        echo json_encode([
            'success'     => true,
            'email_sent'  => !empty($mail['ok']),
            'email_error' => empty($mail['ok']) ? ($mail['error'] ?? 'unknown') : null,
            'to'          => $to,
            'cc'          => $cc,
            'art_count'   => $artCount,
        ]);
        break;
    }

    /**
     * notify_order_ready_for_karen — fired by the "Ready for Karen" button on
     * an order's deposit tracker once the deposit is fully paid. Emails Karen
     * (cc Parker) that the deposit is in and the order is ready to move into
     * production, with a link straight to the order. Operator-only (not in
     * $_publicActions → requireAuth already enforced above). The numbers are
     * passed from the client (which already computed them for the invoice) so
     * the email matches exactly what the operator sees; the order link is
     * rebuilt server-side from the request host (never trusts a client URL).
     */
    case 'notify_order_ready_for_karen': {
        $orderId = trim((string)($input['order_id'] ?? ''));
        if ($orderId === '') { echo json_encode(['success' => false, 'error' => 'order_id required']); break; }
        $clientName = trim((string)($input['client_name'] ?? ''));
        $invoiceNo  = trim((string)($input['invoice_no'] ?? ''));
        $poNumber   = trim((string)($input['po_number'] ?? ''));
        $depositPct = (float)($input['deposit_pct'] ?? 0);
        $depositUsd = (float)($input['deposit_usd'] ?? 0);
        $grandTotal = (float)($input['grand_total'] ?? 0);
        $sender     = trim((string)($_SESSION['username'] ?? ($_SESSION['email'] ?? 'Someone')));

        $to = ['karen@marketsculpt.com'];
        $cc = ['parker@marketsculpt.com'];

        $hostBase = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
        $orderUrl = $hostBase . '/#/order/' . rawurlencode($orderId);
        $esc = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $usd = function ($v) { return '$' . number_format((float)$v, 2); };
        $pctLabel = rtrim(rtrim(number_format($depositPct, 1), '0'), '.');

        $invLabel = $invoiceNo !== '' ? ('INV: ' . $invoiceNo) : ('Order #' . $orderId);
        $subject  = 'Ready for production: ' . $invLabel . ($clientName !== '' ? ' — ' . $clientName : '');

        $body = '<p style="margin:0 0 6px;font-size:16px;font-weight:700;color:#065f46;">Deposit received — ready for production</p>'
              . '<p style="margin:0 0 16px;font-size:14px;color:#4b5563;line-height:1.6;">' . $esc($sender) . ' marked this order ready. The ' . $esc($pctLabel) . '% deposit is in — please move it into production.</p>'
              . '<table style="border-collapse:collapse; margin:0 0 18px; font-size:13px;">'
              . '<tr><td style="padding:4px 14px 4px 0; color:#666;">Client</td><td style="padding:4px 0; font-weight:600;">' . $esc($clientName !== '' ? $clientName : '—') . '</td></tr>'
              . '<tr><td style="padding:4px 14px 4px 0; color:#666;">Invoice</td><td style="padding:4px 0; font-weight:600;">' . $esc($invLabel) . '</td></tr>'
              . ($poNumber !== '' ? '<tr><td style="padding:4px 14px 4px 0; color:#666;">PO&nbsp;#</td><td style="padding:4px 0; font-weight:600;">' . $esc($poNumber) . '</td></tr>' : '')
              . '<tr><td style="padding:4px 14px 4px 0; color:#666;">Deposit&nbsp;paid</td><td style="padding:4px 0; font-weight:700; color:#16a34a;">' . $usd($depositUsd) . '</td></tr>'
              . '<tr><td style="padding:4px 14px 4px 0; color:#666;">Order&nbsp;total</td><td style="padding:4px 0; font-weight:600;">' . $usd($grandTotal) . '</td></tr>'
              . '</table>'
              . '<p style="margin:0 0 6px;"><a href="' . $esc($orderUrl) . '" style="display:inline-block; background:#16a34a; color:#fff; padding:11px 22px; border-radius:8px; text-decoration:none; font-weight:700;">Open order &rarr; Move to Production</a></p>'
              . '<p style="color:#666; font-size:12px; margin-top:18px;">Open the order, confirm the review sign-offs, then hit Move to Production.</p>';

        $html = ms_email_wrap('Ready for Production', 'An order\'s deposit is in and it\'s ready for production', $body);

        if (!empty($input['preview'])) {
            echo json_encode(['success' => true, 'preview' => true, 'subject' => $subject, 'html' => $html, 'to' => $to, 'cc' => $cc]);
            break;
        }

        $mail = ms_smtp_send($to, $subject, $html, $cc);
        echo json_encode([
            'success'    => !empty($mail['ok']),
            'email_sent' => !empty($mail['ok']),
            'error'      => empty($mail['ok']) ? ($mail['error'] ?? 'Email failed') : null,
            'to'         => $to,
            'cc'         => $cc,
        ]);
        break;
    }

    /**
     * send_quote_approval — emails the client a quote preview with a one-click
     * Approve button. Stores a random approvalToken on the workbook; the button
     * links to the public approve_quote action which, on a token match, moves
     * the workbook to the Orders queue (movedToOrders) and stamps approval.
     * Operator-only (not in $_publicActions).
     */
    case 'send_quote_approval': {
        $wbId = (int)($input['workbook_id'] ?? 0);
        $clientName = trim((string)($input['client_name'] ?? ''));
        if ($wbId <= 0) { echo json_encode(['success' => false, 'error' => 'workbook_id required']); break; }
        $sel = $pdo->prepare("SELECT detail_json, product_name FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $sel->execute([$wbId]);
        $row = $sel->fetch();
        if (!$row) { echo json_encode(['success' => false, 'error' => 'Workbook not found']); break; }
        $detail = json_decode($row['detail_json'] ?: '{}', true); if (!is_array($detail)) $detail = [];
        if ($clientName === '') $clientName = trim((string)($detail['client'] ?? ''));
        // Resolve the client's email server-side (fallback to a passed value).
        $to = '';
        try { $cs = $pdo->prepare("SELECT email FROM clients WHERE name = ? LIMIT 1"); $cs->execute([$clientName]); $cr = $cs->fetch(); if ($cr) $to = trim((string)($cr['email'] ?? '')); } catch (Exception $e) {}
        if ($to === '') $to = trim((string)($input['client_email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) { echo json_encode(['success' => false, 'error' => 'No valid client email on file — add one on the client page.']); break; }
        // Mint a token + mark the workbook waiting (read-modify-write, like set_pipeline_stage).
        $token = bin2hex(random_bytes(20));
        $detail['approvalToken']    = $token;
        $detail['waitingForClient'] = true;
        if (empty($detail['waitingForClientAt'])) $detail['waitingForClientAt'] = gmdate('c');
        $detail['approvalSentAt']   = gmdate('c');
        $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW() WHERE id = ?")->execute([json_encode($detail), $wbId]);
        $hostBase = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
        $approveUrl = $hostBase . '/api.php?action=approve_quote&wb=' . $wbId . '&t=' . $token;
        $product = trim((string)($detail['product'] ?? $row['product_name'] ?? 'your product'));
        $total = (float)($detail['pricingClientQuoteTotal'] ?? 0);
        $esc = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $usd = function ($v) { return '$' . number_format((float)$v, 2); };
        // The frontend passes the FULL Client-Quote document (identical layout
        // to the PDF) with an Approve banner and a {{APPROVE_URL}} placeholder.
        // Drop in the real tokenized approve link and send the doc as-is. If
        // there's no doc, fall back to a product + total summary email.
        $quoteHtml = (string)($input['quote_html'] ?? '');
        if ($quoteHtml !== '' && strpos($quoteHtml, '{{APPROVE_URL}}') !== false) {
            $html = str_replace('{{APPROVE_URL}}', $esc($approveUrl), $quoteHtml);
        } else {
            $approveBtn = '<div style="text-align:center;margin:0 0 22px;"><a href="' . $esc($approveUrl) . '" style="display:inline-block;background:#16a34a;color:#fff;padding:14px 34px;border-radius:9px;text-decoration:none;font-weight:800;font-size:16px;">&#10003; Approve this quote</a>'
                        . '<div style="font-size:11px;color:#9ba3c0;margin-top:8px;">One click confirms you\'d like to proceed — we\'ll begin preparing your order.</div></div>';
            $body = '<p style="margin:0 0 14px;font-size:15px;color:#4b5563;line-height:1.6;">Hi' . ($clientName !== '' ? ' ' . $esc($clientName) : '') . ', your quote for <strong>' . $esc($product) . '</strong> is ready for your approval.</p>'
                  . ($total > 0 ? '<p style="margin:0 0 16px;font-size:14px;color:#1a1d2e;">Total: <strong>' . $usd($total) . '</strong></p>' : '')
                  . $approveBtn
                  . '<p style="color:#6b7280;font-size:12px;margin-top:18px;">Questions? Just reply to this email.</p>';
            $html = ms_email_wrap('Quote Approval', 'Your quote is ready — approve to proceed', $body);
        }
        $mail = ms_smtp_send([$to], 'Your quote is ready to approve — ' . $product, $html);
        echo json_encode(['success' => !empty($mail['ok']), 'error' => empty($mail['ok']) ? ($mail['error'] ?? 'Email failed') : null, 'to' => $to]);
        break;
    }

    // ── ShipStation (To-China sample shipments) ──────────────────────────
    case 'shipstation_status': {
        echo json_encode(['success' => true, 'configured' => ms_shipstation_configured()]);
        break;
    }
    // List the account's ShipStation stores (for the Store picker).
    case 'shipstation_stores': {
        if (!ms_shipstation_configured()) { echo json_encode(['success' => false, 'error' => 'ShipStation not configured']); break; }
        $r = ms_shipstation_request('GET', '/stores?showInactive=false');
        if (!$r['ok'] || !is_array($r['data'])) { echo json_encode(['success' => false, 'error' => $r['error'] ?: 'stores list failed']); break; }
        $stores = [];
        foreach ($r['data'] as $st) {
            if (!is_array($st)) continue;
            $stores[] = ['storeId' => $st['storeId'] ?? null, 'storeName' => $st['storeName'] ?? ('Store ' . ($st['storeId'] ?? ''))];
        }
        echo json_encode(['success' => true, 'stores' => $stores]);
        break;
    }
    // List the account's registered ShipStation carriers (valid carrierCodes).
    case 'shipstation_carriers': {
        if (!ms_shipstation_configured()) { echo json_encode(['success' => false, 'error' => 'ShipStation not configured']); break; }
        $r = ms_shipstation_request('GET', '/carriers');
        if (!$r['ok'] || !is_array($r['data'])) { echo json_encode(['success' => false, 'error' => $r['error'] ?: 'carriers list failed']); break; }
        $carriers = [];
        foreach ($r['data'] as $c) {
            if (!is_array($c)) continue;
            $carriers[] = ['code' => $c['code'] ?? null, 'name' => $c['name'] ?? ($c['code'] ?? '')];
        }
        echo json_encode(['success' => true, 'carriers' => $carriers]);
        break;
    }
    // Push a To-China sample to ShipStation as an order. Returns the stored
    // shipstation sync object to save back on the sample.
    case 'shipstation_push_order': {
        if (!ms_shipstation_configured()) { echo json_encode(['success' => false, 'error' => 'ShipStation not configured — add API keys in api.local.php']); break; }
        $sample = $input['sample'] ?? null;
        if (!is_array($sample) || trim((string)($sample['item'] ?? '')) === '') { echo json_encode(['success' => false, 'error' => 'sample with an item is required']); break; }
        $payload = ms_shipstation_order_payload($sample);
        $r = ms_shipstation_request('POST', '/orders/createorder', $payload);
        if (!$r['ok'] || !is_array($r['data'])) { echo json_encode(['success' => false, 'error' => $r['error'] ?: 'ShipStation create failed']); break; }
        echo json_encode(['success' => true, 'shipstation' => ms_shipstation_status_from($r['data'])]);
        break;
    }
    // Refresh one pushed order's status + tracking/ETA from ShipStation.
    case 'shipstation_sync_order': {
        if (!ms_shipstation_configured()) { echo json_encode(['success' => false, 'error' => 'ShipStation not configured']); break; }
        $orderId = (string)($input['order_id'] ?? '');
        if ($orderId === '') { echo json_encode(['success' => false, 'error' => 'order_id required']); break; }
        $o = ms_shipstation_request('GET', '/orders/' . rawurlencode($orderId));
        if (!$o['ok'] || !is_array($o['data'])) { echo json_encode(['success' => false, 'error' => $o['error'] ?: 'order not found']); break; }
        $shipment = null;
        $sh = ms_shipstation_request('GET', '/shipments?orderId=' . rawurlencode($orderId));
        if ($sh['ok'] && is_array($sh['data']) && !empty($sh['data']['shipments'][0])) $shipment = $sh['data']['shipments'][0];
        echo json_encode(['success' => true, 'shipstation' => ms_shipstation_status_from($o['data'], $shipment)]);
        break;
    }
    // Post a shipment status-change notification to #shipments. Called by the
    // frontend refresh the moment a carrier status changes (the hourly cron is
    // the backstop) — so delivery / out-for-delivery / exception are announced
    // in near-real-time, with the shipment's contents (weight / pallets / CBM).
    case 'notify_shipment_change': {
        $bucket   = (string)($input['bucket'] ?? '');
        $name     = trim((string)($input['name'] ?? 'Shipment'));
        $carrier  = strtoupper(trim((string)($input['carrier'] ?? '')));
        $tn       = trim((string)($input['tracking'] ?? ''));
        $status   = trim((string)($input['status'] ?? ''));
        $location = trim((string)($input['location'] ?? ''));
        $eta      = trim((string)($input['eta'] ?? ''));
        $summary  = trim((string)($input['summary'] ?? ''));
        $sid      = (string)($input['sid'] ?? '');
        if ($status === '') { echo json_encode(['success' => false, 'error' => 'status required']); break; }
        if (SLACK_BOT_TOKEN === '' || SLACK_SHIPMENTS_CHANNEL === '' || !function_exists('curl_init')) {
            echo json_encode(['success' => false, 'error' => 'Slack not configured']); break;
        }
        $icon = $bucket === 'delivered' ? '✅' : ($bucket === 'exception' ? '⚠️' : ($bucket === 'out_for_delivery' ? '🚚' : '📦'));
        $head = $bucket === 'delivered'        ? ($icon . ' Delivered — ' . $name)
              : ($bucket === 'out_for_delivery' ? ($icon . ' Out for delivery — ' . $name)
              : ($bucket === 'exception'        ? ($icon . ' Shipment exception — ' . $name)
              : ($icon . ' Shipment on the move — ' . $name)));
        $lines = [];
        $lines[] = '*' . $carrier . '* ' . $tn . ' → *' . $status . '*';
        if ($summary !== '')  $lines[] = '📦 ' . $summary;
        if ($location !== '')  $lines[] = '📍 ' . $location;
        $ts = $eta !== '' ? strtotime($eta) : false;
        if ($ts) $lines[] = ($bucket === 'delivered' ? '🗓 Delivered ' : '🗓 ETA ') . date('D, M j, Y', $ts);
        if ($sid !== '') $lines[] = '<https://wb.marketsculpt.com/#/shipment/' . rawurlencode($sid) . '|Open shipment →>';
        $blocks = [
            ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => mb_substr($head, 0, 150), 'emoji' => true]],
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]],
        ];
        $r = parker_slack_api('chat.postMessage', ['channel' => SLACK_SHIPMENTS_CHANNEL, 'text' => $head, 'blocks' => json_encode($blocks)]);
        echo json_encode(['success' => is_array($r) && !empty($r['ok']), 'error' => (is_array($r) ? ($r['error'] ?? null) : 'no response')]);
        break;
    }

    // Post a receiving summary to #Accounting: exactly what was received per
    // item (received vs expected) with discrepancies called out so they can
    // email the supplier.
    case 'notify_received': {
        $name       = trim((string)($input['name'] ?? 'Shipment'));
        $sid        = (string)($input['sid'] ?? '');
        $notes      = trim((string)($input['notes'] ?? ''));
        $receivedBy = trim((string)($input['receivedBy'] ?? ''));
        $audit      = is_array($input['audit'] ?? null) ? $input['audit'] : [];
        if (SLACK_BOT_TOKEN === '' || SLACK_ACCOUNTING_CHANNEL === '' || !function_exists('curl_init')) {
            echo json_encode(['success' => false, 'error' => 'Slack not configured']); break;
        }
        $int = function ($v) { return number_format((float)$v); };
        $hasDisc = false;
        foreach ($audit as $a) { if (!empty($a['discrepancy'])) { $hasDisc = true; break; } }
        $head = ($hasDisc ? '⚠️ Received with discrepancies — ' : '📥 Received — ') . $name;
        $lines = [];
        foreach ($audit as $a) {
            $exp = (float)($a['expected'] ?? 0); $rec = (float)($a['received'] ?? 0);
            $mark = !empty($a['discrepancy']) ? '⚠️' : '✅';
            $prod = trim((string)($a['product'] ?? 'Item'));
            $client = trim((string)($a['client'] ?? ''));
            $line = $mark . ' *' . $prod . '*' . ($client !== '' ? ' (' . $client . ')' : '')
                  . ' — received *' . $int($rec) . '* / expected ' . $int($exp);
            if ($rec != $exp) { $d = $rec - $exp; $line .= '  (' . ($d > 0 ? '+' : '') . $int($d) . ')'; }
            if (!empty($a['note'])) $line .= ' — _' . trim((string)$a['note']) . '_';
            $lines[] = $line;
        }
        if ($notes !== '')      $lines[] = '📝 ' . $notes;
        if ($receivedBy !== '') $lines[] = 'Received by ' . $receivedBy;
        if ($hasDisc)           $lines[] = '➡️ *Discrepancies above — follow up with the supplier (send them an email).*';
        if ($sid !== '')        $lines[] = '<https://wb.marketsculpt.com/#/shipment/' . rawurlencode($sid) . '|Open shipment →>';
        $blocks = [
            ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => mb_substr($head, 0, 150), 'emoji' => true]],
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines) ?: $head]],
        ];
        $r = parker_slack_api('chat.postMessage', ['channel' => SLACK_ACCOUNTING_CHANNEL, 'text' => $head, 'blocks' => json_encode($blocks)]);
        echo json_encode(['success' => is_array($r) && !empty($r['ok']), 'error' => (is_array($r) ? ($r['error'] ?? null) : 'no response')]);
        break;
    }

    // Upload ONE client's receiving-reconciliation PDF to #Accounting, with a
    // one-line text header. The frontend builds the invoice-styled PDF (jsPDF)
    // and calls this once per client on a completed/acknowledged receipt, so a
    // shipment spanning two clients produces two separate uploads. Mirrors the
    // approved-quote-PDF precedent (ms_slack_upload_pdf). Operator-only.
    case 'receiving_recon_to_accounting': {
        $b64      = (string)($input['pdf_base64'] ?? '');
        $filename = trim((string)($input['filename'] ?? 'Receiving.pdf'));
        $comment  = trim((string)($input['comment'] ?? ''));
        if ($b64 === '') { echo json_encode(['success' => false, 'error' => 'missing pdf']); break; }
        if (SLACK_BOT_TOKEN === '' || SLACK_ACCOUNTING_CHANNEL === '' || !function_exists('curl_init')) {
            echo json_encode(['success' => false, 'error' => 'Slack not configured']); break;
        }
        $bytes = base64_decode($b64, true);
        if ($bytes === false || strlen($bytes) < 100) { echo json_encode(['success' => false, 'error' => 'bad pdf']); break; }
        $res = ms_slack_upload_pdf($bytes, $filename, $comment, SLACK_ACCOUNTING_CHANNEL);
        echo json_encode(['success' => !empty($res['ok']), 'error' => $res['error'] ?? null]);
        break;
    }

    // Pull recent ShipStation orders (optionally by tag) so ones built in
    // ShipStation can be imported into the To-China Samples list.
    case 'shipstation_import_orders': {
        if (!ms_shipstation_configured()) { echo json_encode(['success' => false, 'error' => 'ShipStation not configured']); break; }
        $q = '/orders?pageSize=100&sortBy=OrderDate&sortDir=DESC';
        // Scope to a single store (e.g. Market Sculpt 3PL) so the importer shows
        // only that store's orders, not every order in the account.
        if (!empty($input['store_id'])) $q .= '&storeId=' . (int) $input['store_id'];
        if (!empty($input['tag'])) $q .= '&orderStatus=awaiting_shipment';
        $r = ms_shipstation_request('GET', $q);
        if (!$r['ok'] || !is_array($r['data'])) { echo json_encode(['success' => false, 'error' => $r['error'] ?: 'list failed']); break; }
        $orders = [];
        foreach (($r['data']['orders'] ?? []) as $o) {
            $to = $o['shipTo'] ?? [];
            $orders[] = [
                'shipstation' => ms_shipstation_status_from($o),
                'item'        => $o['items'][0]['name'] ?? ($o['orderNumber'] ?? 'ShipStation order'),
                'qty'         => $o['items'][0]['quantity'] ?? 1,
                'shipTo'      => $to,
                'orderDate'   => $o['orderDate'] ?? ($o['createDate'] ?? null),
            ];
        }
        echo json_encode(['success' => true, 'orders' => $orders]);
        break;
    }

    /**
     * bulk_workbook_action — move N workbooks at once from the client
     * Workbooks view. action='rfq' flags each sentToRfq + nudges flow_step
     * to at least Quote Submitted so it lands in the RFQ Queue. action=
     * 'samples' marks every RFQ line item as a sample so the workbook's
     * items show in the Samples view.
     */
    case 'bulk_workbook_action': {
        $ids    = $input['ids'] ?? [];
        $action = $input['action'] ?? '';
        if (!is_array($ids) || !count($ids) || !in_array($action, ['rfq', 'samples', 'orders'], true)) {
            echo json_encode(['success' => false, 'error' => 'ids and a valid action (rfq|samples|orders) required']);
            break;
        }
        $now = gmdate('c');
        $updated = 0;
        foreach ($ids as $rawId) {
            $id = (int)$rawId;
            if ($id <= 0) continue;
            $sel = $pdo->prepare("SELECT detail_json FROM workbooks WHERE id = ? AND deleted_at IS NULL");
            $sel->execute([$id]);
            $row = $sel->fetch();
            if (!$row) continue;
            $detail = json_decode($row['detail_json'] ?: '{}', true);
            if (!is_array($detail)) $detail = [];

            if ($action === 'orders') {
                // Stage the workbook into the Orders area — it leaves the
                // Samples stage and appears in the Orders "Ready to Order"
                // list, where the operator adds it to a new or existing order.
                $detail['movedToOrders']   = true;
                // Keep the ORIGINAL moved-in time if it already has one, so the
                // "moved … ago" clock keeps progressing instead of resetting to
                // "just now" every time this runs (re-promotion / re-save).
                if (empty($detail['movedToOrdersAt'])) $detail['movedToOrdersAt'] = $now;
                $upd = $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW() WHERE id = ?");
                $upd->execute([json_encode($detail), $id]);
            } elseif ($action === 'rfq') {
                $detail['sentToRfq']   = true;
                $detail['sentToRfqAt'] = $now;
                // Ensure at least "Quote Submitted" so it enters the RFQ
                // Queue, without pulling an already-advanced workbook
                // backwards. flow_step is 1-indexed against flowSteps
                // (quoteChina=1, quoteSubmitted=2, ...) and the client
                // derives flow.quoteSubmitted as (index 1 < flow_step),
                // i.e. it's only true when flow_step >= 2 — so we must bump
                // to 2, not 1, or the queue filter never matches it.
                $upd = $pdo->prepare("UPDATE workbooks SET detail_json = ?, flow_step = GREATEST(COALESCE(flow_step,0), 2), updated_at = NOW() WHERE id = ?");
                $upd->execute([json_encode($detail), $id]);
            } else { // samples
                if (isset($detail['rfqItems']) && is_array($detail['rfqItems'])) {
                    foreach ($detail['rfqItems'] as &$it) { if (is_array($it)) $it['sample'] = true; }
                    unset($it);
                }
                // Moving to Samples means leaving the RFQ / Review stages —
                // clear those dividers so the workbook actually shows in the
                // Samples list (sentToRfq / sentForReview otherwise keep it in
                // those queues AND gate it out of Samples). flow_step is left
                // as-is so we never pull a workbook destructively backwards.
                $detail['sentToRfq']     = false;
                $detail['sentToRfqAt']   = null;
                $detail['sentForReview'] = false;
                $detail['sentForReviewAt'] = null;
                // Also un-stage from Orders — Samples is the earliest stage.
                $detail['movedToOrders']   = false;
                $detail['movedToOrdersAt'] = null;
                $upd = $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW() WHERE id = ?");
                $upd->execute([json_encode($detail), $id]);
            }
            $updated++;
        }
        echo json_encode(['success' => true, 'updated' => $updated, 'action' => $action]);
        break;
    }

    /*
     * set_pipeline_stage — move ONE workbook to a flag-based pipeline stage
     * (samples | rfq | review | orders) from the Pipeline board. Resets all
     * four stage dividers, then sets the target's flags so stage membership
     * is exclusive. Only the flag-based stages are handled here; the
     * entity-backed stages (production/shipments/receiving) are driven by
     * orders/shipments, not this flag.
     */
    case 'set_pipeline_stage': {
        $wbId  = (int)($input['workbook_id'] ?? 0);
        $stage = $input['stage'] ?? '';
        if ($wbId <= 0 || !in_array($stage, ['unstaged', 'design', 'samples', 'rfq', 'review', 'waitingClient', 'orders'], true)) {
            echo json_encode(['success' => false, 'error' => 'workbook_id and a valid stage (unstaged|design|samples|rfq|review|waitingClient|orders) required']);
            break;
        }
        $sel = $pdo->prepare("SELECT detail_json, flow_step FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $sel->execute([$wbId]);
        $row = $sel->fetch();
        if (!$row) { echo json_encode(['success' => false, 'error' => 'Workbook not found']); break; }
        $detail = json_decode($row['detail_json'] ?: '{}', true);
        if (!is_array($detail)) $detail = [];
        $now = gmdate('c');
        // Preserve the original stage-entry timestamps so the "… ago" clocks
        // keep progressing when a workbook is re-set to the same stage (e.g.
        // repeated auto-promotion) instead of resetting to "just now".
        $prevMovedAt   = $detail['movedToOrdersAt']   ?? null;
        $prevWaitingAt = $detail['waitingForClientAt'] ?? null;
        $prevRfqAt     = $detail['sentToRfqAt']        ?? null;
        $prevReviewAt  = $detail['sentForReviewAt']    ?? null;
        // Reset every flag-based divider so the workbook lands in exactly one.
        $detail['sentToRfq']       = false; $detail['sentToRfqAt']     = null;
        $detail['sentForReview']   = false; $detail['sentForReviewAt'] = null;
        $detail['waitingForClient'] = false; $detail['waitingForClientAt'] = null;
        $detail['movedToOrders']   = false; $detail['movedToOrdersAt'] = null;
        $detail['inDesign']        = false; $detail['inDesignAt']      = null;
        // Moving to any earlier stage releases a prior client approval so the
        // stage derivation doesn't pin the card to Pre-Production.
        if ($stage !== 'orders') { $detail['approvedByClientAt'] = null; }
        // Flow-step must match the target stage or the flow-gated collectors
        // (RFQ/Review require quoteSubmitted AND NOT quoteClient; Samples
        // requires NOT past quoteClient) will reject the card and it falls
        // back to Unstaged. rfq/review → exactly 2 (quoteSubmitted, not
        // quoteClient); samples/unstaged → cap at 2 so quoteClient clears;
        // orders → untouched (claimed by movedToOrders regardless of flow).
        $flowSql = null;
        if ($stage === 'unstaged') {
            // No stage at all — clear the dividers (already done) and un-flag
            // every sample line so it doesn't fall back into Samples.
            if (isset($detail['rfqItems']) && is_array($detail['rfqItems'])) {
                foreach ($detail['rfqItems'] as &$it) { if (is_array($it)) $it['sample'] = false; }
                unset($it);
            }
            // Cap flow so quoteClient (and later) clears → not "advanced past".
            $flowSql = 'flow_step = LEAST(COALESCE(flow_step,0), 2)';
        } elseif ($stage === 'design') {
            // Earliest working stage — flag inDesign, drop any sample flags,
            // cap flow so it isn't treated as advanced past the quote.
            $detail['inDesign'] = true; $detail['inDesignAt'] = $now;
            if (isset($detail['rfqItems']) && is_array($detail['rfqItems'])) {
                foreach ($detail['rfqItems'] as &$it) { if (is_array($it)) $it['sample'] = false; }
                unset($it);
            }
            $flowSql = 'flow_step = LEAST(COALESCE(flow_step,0), 2)';
        } elseif ($stage === 'samples') {
            // If the operator already ticked specific Sample lines, respect
            // those. If NONE are flagged, make the whole workbook a sample —
            // flag every content-bearing line — so moving it to Samples always
            // "takes" instead of silently falling back to Unstaged.
            if (isset($detail['rfqItems']) && is_array($detail['rfqItems'])) {
                $anySample = false;
                foreach ($detail['rfqItems'] as $it) {
                    if (is_array($it) && !empty($it['sample'])
                        && (trim((string)($it['item'] ?? '')) !== '' || !empty($it['qty']) || !empty($it['priceRmb']))) { $anySample = true; break; }
                }
                if (!$anySample) {
                    foreach ($detail['rfqItems'] as &$it) {
                        if (is_array($it) && (trim((string)($it['item'] ?? '')) !== '' || !empty($it['qty']) || !empty($it['priceRmb']))) $it['sample'] = true;
                    }
                    unset($it);
                }
            }
            $flowSql = 'flow_step = LEAST(COALESCE(flow_step,0), 2)';
        } elseif ($stage === 'rfq') {
            $detail['sentToRfq'] = true; $detail['sentToRfqAt'] = $prevRfqAt ?: $now;
            $flowSql = 'flow_step = 2'; // quoteSubmitted, NOT quoteClient
        } elseif ($stage === 'review') {
            $detail['sentToRfq'] = true; $detail['sentToRfqAt'] = $prevRfqAt ?: $now;
            $detail['sentForReview'] = true; $detail['sentForReviewAt'] = $prevReviewAt ?: $now;
            $flowSql = 'flow_step = 2'; // quoteSubmitted, NOT quoteClient
        } elseif ($stage === 'waitingClient') {
            $detail['waitingForClient'] = true; $detail['waitingForClientAt'] = $prevWaitingAt ?: $now;
            $flowSql = 'flow_step = 3'; // quoteClient (sent to client), not yet approved
        } elseif ($stage === 'orders') {
            $detail['movedToOrders'] = true; $detail['movedToOrdersAt'] = $prevMovedAt ?: $now;
            // orders is claimed by movedToOrders regardless of flow — leave flow_step.
        }
        $stageBy = $input['changed_by'] ?? ($_SESSION['username'] ?? '');
        $setFlow = $flowSql ? (', ' . $flowSql) : '';
        $upd = $pdo->prepare("UPDATE workbooks SET detail_json = ?{$setFlow}, updated_at = NOW(), updated_by = ? WHERE id = ?");
        $upd->execute([json_encode($detail), $stageBy, $wbId]);
        // The "workbook not found" case already returned above, so reaching
        // here means the row exists and was written.
        echo json_encode(['success' => true, 'stage' => $stage]);
        break;
    }

    case 'delete_workbook':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $deletedBy = $input['deleted_by'] ?? '';
        $stmt = $pdo->prepare("UPDATE workbooks SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$deletedBy, $input['id']]);
        // Report how many rows were actually soft-deleted so the caller can
        // tell a no-op (wrong id / already deleted) from a real delete instead
        // of the workbook silently reappearing on the next sync.
        echo json_encode(['success' => true, 'deleted' => $stmt->rowCount()]);
        break;

    // ─── RECENT WORKBOOKS (for landing page) ──────────

    case 'get_recent':
        $limit = $_GET['limit'] ?? 5;
        $stmt = $pdo->prepare("
            SELECT w.*, c.name as client_name
            FROM workbooks w
            JOIN clients c ON w.client_id = c.id
            WHERE w.deleted_at IS NULL
            ORDER BY w.updated_at DESC
            LIMIT ?
        ");
        $stmt->execute([(int)$limit]);
        $workbooks = $stmt->fetchAll();
        foreach ($workbooks as &$wb) {
            $wb['detail'] = $wb['detail_json'] ? json_decode($wb['detail_json'], true) : null;
            unset($wb['detail_json']);
        }
        echo json_encode(['success' => true, 'data' => $workbooks]);
        break;

    // ─── SAVE WITH REVISION TRACKING ────────────────────

    case 'save_workbook_detail':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $changedBy      = $input['changed_by'] ?? '';
        $createRevision = !empty($input['create_revision']); // true on nav saves
        $confirmShrink  = !empty($input['confirm_shrink']);  // explicit override after a rejection

        // Pull current state up front — every guard below needs it.
        $stmt = $pdo->prepare("SELECT detail_json FROM workbooks WHERE id = ?");
        $stmt->execute([$input['id']]);
        $current     = $stmt->fetch();
        $currentJson = $current['detail_json'] ?? '';
        $currentArr  = json_decode($currentJson ?: '{}', true);
        if (!is_array($currentArr)) $currentArr = [];

        $incomingArr  = is_array($input['detail'] ?? null) ? $input['detail'] : [];

        // ── NON-DESTRUCTIVE MERGE ─────────────────────────────────────────
        // A save must never wipe a field this editor didn't touch — otherwise
        // two people with the same workbook open clobber each other (person B
        // saving their whole copy blanks the Outer Carton dims person A just
        // entered). So we 3-way merge: start from the AUTHORITATIVE current DB
        // state and only overwrite a field when THIS editor actually changed
        // it (incoming differs from the base they loaded). Intentional clears
        // still work (cleared ≠ base → written as empty). When no base is
        // supplied (e.g. an unload beacon), fall back to "an empty incoming
        // value never overwrites a non-empty current value."
        $hasBase = is_array($input['base'] ?? null);
        $baseArr = $hasBase ? $input['base'] : [];
        $isEmptyVal = function ($v) {
            if ($v === null || $v === false) return true;
            if (is_string($v)) return trim($v) === '';
            if (is_array($v))  return count($v) === 0;
            return false;
        };
        $mergedArr = $currentArr; // authoritative base = whatever's in the DB now
        foreach ($incomingArr as $k => $iv) {
            if ($hasBase) {
                $changed = !array_key_exists($k, $baseArr)
                    || json_encode($iv) !== json_encode($baseArr[$k]);
                if ($changed) $mergedArr[$k] = $iv;
                // unchanged by this editor → keep the current DB value
            } else {
                $cv = $currentArr[$k] ?? null;
                // No base: only let a non-empty incoming overwrite; an empty
                // incoming can't blank an existing non-empty value.
                if (!$isEmptyVal($iv) || $isEmptyVal($cv)) $mergedArr[$k] = $iv;
            }
        }
        // combineGroups (kit membership): ALWAYS honor the latest incoming value
        // — never merge-skip it. The base-vs-incoming skip above froze kit changes
        // whenever the client's base drifted ahead of the DB (incoming == base but
        // DB stale) — the "add to kit never sticks" bug: the line's rfqItems saved
        // but its kit membership didn't. It's small, operator-controlled state, and
        // the client-side union reconcile already protects concurrent additions.
        if (is_array($input['detail'] ?? null) && array_key_exists('combineGroups', $input['detail'])) {
            $mergedArr['combineGroups'] = $input['detail']['combineGroups'];
        }
        $incomingArr  = $mergedArr;
        $incomingJson = json_encode($incomingArr);

        // ── GUARD HELPERS ──────────────────────────────────────────────────
        // Counts top-level keys whose value is non-empty (non-empty string,
        // non-zero number, non-empty array/object). Booleans don't count.
        $countMeaningful = function ($arr) {
            if (!is_array($arr)) return 0;
            $n = 0;
            foreach ($arr as $v) {
                if ($v === null || $v === '' || $v === false) continue;
                if (is_array($v) && count($v) === 0) continue;
                if (is_string($v) && trim($v) === '') continue;
                $n++;
            }
            return $n;
        };
        $curFields = $countMeaningful($currentArr);
        $newFields = $countMeaningful($incomingArr);

        // Always-on auto-snapshot: every time a save would change content, we
        // store the prior state as a revision — regardless of create_revision.
        // The previous behavior (only on nav saves) is what allowed an
        // autosave race to overwrite data without leaving a recovery point.
        $autoSnapshot = function () use ($pdo, $input, $currentJson, $changedBy) {
            if (!$currentJson || $currentJson === '[]' || $currentJson === 'null') return null;
            $lastStmt = $pdo->prepare("SELECT id, detail_json FROM workbook_revisions WHERE workbook_id = ? ORDER BY created_at DESC LIMIT 1");
            $lastStmt->execute([$input['id']]);
            $lastRev = $lastStmt->fetch();
            if ($lastRev && $lastRev['detail_json'] === $currentJson) return $lastRev['id'];
            $ins = $pdo->prepare("INSERT INTO workbook_revisions (workbook_id, detail_json, changed_by) VALUES (?, ?, ?)");
            $ins->execute([$input['id'], $currentJson, $changedBy ?: 'auto-snapshot']);
            return (int)$pdo->lastInsertId();
        };

        // ── GUARD 1: HARD-FLOOR REFUSAL ───────────────────────────────────
        // Refuse outright to save an empty/near-empty payload over a workbook
        // that has substantial data. No override path — this is always wrong.
        if ($curFields >= 5 && $newFields === 0) {
            $snapId = $autoSnapshot();
            echo json_encode([
                'success' => false,
                'error'   => 'refused_empty_overwrite',
                'message' => "Refused to overwrite a populated workbook ($curFields fields) with an empty payload. This usually means the form hasn't finished loading. No changes written.",
                'pre_save_snapshot_revision_id' => $snapId,
            ]);
            break;
        }

        // ── GUARD 2: SHRINK PROTECTION ────────────────────────────────────
        // If the new payload would drop more than half the meaningful fields
        // OR shrink detail_json by >60 % on a workbook that had real content,
        // require explicit confirm_shrink. Always snapshot first either way.
        $bigDropFields = ($curFields >= 6 && $newFields < $curFields / 2);
        $bigDropBytes  = (strlen($currentJson) > 800
                          && strlen($incomingJson) < strlen($currentJson) * 0.4);
        if (($bigDropFields || $bigDropBytes) && !$confirmShrink) {
            $snapId = $autoSnapshot();
            echo json_encode([
                'success' => false,
                'error'   => 'refused_shrink',
                'message' => "Refused: this save would reduce the workbook from $curFields populated fields ("
                           . strlen($currentJson) . " bytes) to $newFields fields ("
                           . strlen($incomingJson) . " bytes). Resend with confirm_shrink=true to force.",
                'pre_save_snapshot_revision_id' => $snapId,
                'cur_fields' => $curFields,
                'new_fields' => $newFields,
                'cur_bytes'  => strlen($currentJson),
                'new_bytes'  => strlen($incomingJson),
            ]);
            break;
        }

        // ── ALWAYS-SNAPSHOT (replaces the old create_revision-only path) ──
        // Snapshot whenever content actually changed. createRevision still
        // marks "user-initiated" snapshots, but we no longer rely on it for
        // protection. Skip if value is identical to current.
        if ($currentJson && $currentJson !== $incomingJson) {
            $autoSnapshot();
        }

        // ── WRITE ─────────────────────────────────────────────────────────
        // updated_by captures who made the last change so the live-broadcast
        // poll on other browsers can skip self-echoes (you don't get a
        // 'someone updated this' flash for your own keystroke landing).
        $newProductName = !empty($incomingArr['product']) ? trim($incomingArr['product']) : null;
        $updaterName    = $changedBy ?: ($_SESSION['username'] ?? '');
        if ($newProductName) {
            $stmt = $pdo->prepare("UPDATE workbooks SET detail_json = ?, product_name = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
            $stmt->execute([$incomingJson, $newProductName, $updaterName, $input['id']]);
        } else {
            $stmt = $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
            $stmt->execute([$incomingJson, $updaterName, $input['id']]);
        }

        // ── REVISION RETENTION ────────────────────────────────────────────
        // Old code purged on every save with a 30-day cutoff. That meant a
        // burst of autosaves could age the only good revision past the
        // cutoff. Now: 180-day retention, and the purge only runs ~1 % of
        // the time so it doesn't compete with the save itself.
        if (mt_rand(1, 100) === 1) {
            $pdo->exec("DELETE FROM workbook_revisions WHERE created_at < DATE_SUB(NOW(), INTERVAL 180 DAY)");
        }

        echo json_encode(['success' => true, 'saved_combine' => array_map(function ($g) { return is_array($g) ? ($g['itemIdxs'] ?? null) : null; }, is_array($mergedArr['combineGroups'] ?? null) ? $mergedArr['combineGroups'] : [])]);
        break;

    // ─── REVISION HISTORY ────────────────────────────────

    case 'get_revisions':
        $wbId = $_GET['workbook_id'] ?? null;
        if (!$wbId) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $stmt = $pdo->prepare("
            SELECT id, workbook_id, detail_json, changed_by, created_at
            FROM workbook_revisions
            WHERE workbook_id = ?
            ORDER BY created_at DESC
            LIMIT 50
        ");
        $stmt->execute([$wbId]);
        $revisions = $stmt->fetchAll();
        // Decode detail_json and build summary of fields
        foreach ($revisions as &$rev) {
            $detail = json_decode($rev['detail_json'], true);
            // Create a summary of key fields (exclude large data like images)
            $rev['summary'] = [];
            if ($detail && is_array($detail)) {
                $fieldLabels = [
                    'product' => 'Product', 'desc' => 'Description', 'materials' => 'Materials',
                    'pantone' => 'Pantone', 'cmyk' => 'CMYK', 'colorNotes' => 'Color Notes',
                    'qty' => 'Quantity', 'unitPriceRmb' => 'Unit Price (RMB)', 'leadTime' => 'Lead Time',
                    'qcNotes' => 'QC Notes', 'freightMode' => 'Shipping Method',
                    'quoteDate' => 'Quote Date', 'quoteClQty' => 'Quote Qty',
                    'quoteClUnitPrice' => 'Quote Unit Price', 'quoteClShipping' => 'Quote Shipping',
                    'invNumber' => 'Invoice #', 'invStatus' => 'Invoice Status'
                ];
                foreach ($fieldLabels as $key => $label) {
                    if (!empty($detail[$key])) {
                        $rev['summary'][] = ['field' => $label, 'value' => (string)$detail[$key]];
                    }
                }
                // Count tiers
                if (!empty($detail['tiers']) && is_array($detail['tiers'])) {
                    $rev['summary'][] = ['field' => 'Pricing Tiers', 'value' => count($detail['tiers']) . ' tiers'];
                }
                // Has image?
                if (!empty($detail['productImage'])) {
                    $rev['summary'][] = ['field' => 'Product Image', 'value' => 'Yes'];
                }
            }
            unset($rev['detail_json']); // Don't send the full JSON to client
        }
        echo json_encode(['success' => true, 'data' => $revisions]);
        break;

    case 'get_revision_detail':
        $revId = $_GET['revision_id'] ?? null;
        if (!$revId) {
            echo json_encode(['success' => false, 'error' => 'Revision ID required']);
            break;
        }
        $stmt = $pdo->prepare("SELECT * FROM workbook_revisions WHERE id = ?");
        $stmt->execute([$revId]);
        $rev = $stmt->fetch();
        if ($rev) {
            $rev['detail'] = json_decode($rev['detail_json'], true);
            unset($rev['detail_json']);
        }
        echo json_encode(['success' => true, 'data' => $rev]);
        break;

    case 'restore_revision':
        if (empty($input['revision_id']) || empty($input['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'Revision ID and Workbook ID required']);
            break;
        }
        $changedBy = $input['changed_by'] ?? '';

        // Get the revision to restore
        $stmt = $pdo->prepare("SELECT detail_json FROM workbook_revisions WHERE id = ?");
        $stmt->execute([$input['revision_id']]);
        $rev = $stmt->fetch();
        if (!$rev) {
            echo json_encode(['success' => false, 'error' => 'Revision not found']);
            break;
        }

        // Save current version as a revision first
        $stmt = $pdo->prepare("SELECT detail_json FROM workbooks WHERE id = ?");
        $stmt->execute([$input['workbook_id']]);
        $current = $stmt->fetch();
        if ($current && $current['detail_json']) {
            $stmt = $pdo->prepare("INSERT INTO workbook_revisions (workbook_id, detail_json, changed_by) VALUES (?, ?, ?)");
            $stmt->execute([$input['workbook_id'], $current['detail_json'], $changedBy . ' (before restore)']);
        }

        // Restore the revision
        $stmt = $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$rev['detail_json'], $input['workbook_id']]);
        echo json_encode(['success' => true]);
        break;

    // ─── ARCHIVE (Soft-deleted items) ────────────────────

    case 'get_archived':
        $archivedWorkbooks = $pdo->query("
            SELECT w.id, w.product_name, w.deleted_at, w.deleted_by, c.name as client_name
            FROM workbooks w
            JOIN clients c ON w.client_id = c.id
            WHERE w.deleted_at IS NOT NULL
            ORDER BY w.deleted_at DESC
        ")->fetchAll();

        $archivedClients = $pdo->query("
            SELECT id, name, deleted_at, deleted_by
            FROM clients
            WHERE deleted_at IS NOT NULL
            ORDER BY deleted_at DESC
        ")->fetchAll();

        echo json_encode([
            'success' => true,
            'workbooks' => $archivedWorkbooks,
            'clients' => $archivedClients
        ]);
        break;

    // ─── DIAGNOSTIC: find missing workbooks ───────────────
    // Searches workbooks across ALL states (active, soft-deleted, orphaned)
    // and cross-references against revision history. Read-only.
    case 'diagnose_workbook':
        $needle      = trim($_GET['name']   ?? $input['name']   ?? '');
        $clientNeedle= trim($_GET['client'] ?? $input['client'] ?? '');
        if ($needle === '' && $clientNeedle === '') {
            echo json_encode(['success' => false, 'error' => 'Provide ?name= and/or ?client= search term']);
            break;
        }

        $result = [
            'name_query'   => $needle,
            'client_query' => $clientNeedle,
            'matched_clients' => [],
            'workbooks_by_name' => [],
            'workbooks_for_matched_clients' => [],
            'orphan_revisions' => [],
            'recent_workbooks_all_clients' => [],
        ];

        // 1) Find all clients matching the client search (active + soft-deleted)
        if ($clientNeedle !== '') {
            $cq = $pdo->prepare("SELECT id, name, deleted_at, deleted_by, created_at FROM clients WHERE name LIKE ? ORDER BY name ASC");
            $cq->execute(['%' . $clientNeedle . '%']);
            $result['matched_clients'] = $cq->fetchAll();
        }

        // 2) Find workbooks where product_name matches needle, across ALL states.
        //    Use LEFT JOIN so soft-deleted client rows still surface.
        if ($needle !== '') {
            $wq = $pdo->prepare("
                SELECT w.id, w.client_id, w.product_name, w.flow_step,
                       w.deleted_at, w.deleted_by, w.created_at, w.updated_at,
                       CHAR_LENGTH(w.detail_json) AS detail_size,
                       c.name AS client_name, c.deleted_at AS client_deleted_at
                FROM workbooks w
                LEFT JOIN clients c ON w.client_id = c.id
                WHERE w.product_name LIKE ?
                   OR REPLACE(LOWER(w.product_name), ' ', '') LIKE ?
                ORDER BY w.updated_at DESC, w.created_at DESC
            ");
            $needleClean = strtolower(str_replace(' ', '', $needle));
            $wq->execute(['%' . $needle . '%', '%' . $needleClean . '%']);
            $result['workbooks_by_name'] = $wq->fetchAll();
        }

        // 3) For each matched client, list ALL their workbooks (active + soft-deleted)
        if (!empty($result['matched_clients'])) {
            $clientIds = array_column($result['matched_clients'], 'id');
            $ph = implode(',', array_fill(0, count($clientIds), '?'));
            $wq2 = $pdo->prepare("
                SELECT id, client_id, product_name, flow_step,
                       deleted_at, deleted_by, created_at, updated_at,
                       CHAR_LENGTH(detail_json) AS detail_size
                FROM workbooks
                WHERE client_id IN ($ph)
                ORDER BY client_id ASC, updated_at DESC
            ");
            $wq2->execute($clientIds);
            $result['workbooks_for_matched_clients'] = $wq2->fetchAll();
        }

        // 4) Orphan-revision check: revisions whose workbook_id no longer exists
        //    in the workbooks table at all (i.e. a permanent_delete_workbook ran
        //    but didn't cascade — shouldn't happen with current code, but worth checking).
        if ($needle !== '') {
            $rq = $pdo->prepare("
                SELECT r.id, r.workbook_id, r.changed_by, r.created_at,
                       CHAR_LENGTH(r.detail_json) AS detail_size
                FROM workbook_revisions r
                LEFT JOIN workbooks w ON r.workbook_id = w.id
                WHERE w.id IS NULL
                ORDER BY r.created_at DESC
                LIMIT 50
            ");
            $rq->execute();
            $result['orphan_revisions'] = $rq->fetchAll();
        }

        // 5) Sanity-check: list 20 most-recently-touched workbooks regardless of
        //    name match, so we can eyeball whether anything else looks off.
        $recent = $pdo->query("
            SELECT w.id, w.product_name, w.deleted_at, w.updated_at,
                   c.name AS client_name
            FROM workbooks w
            LEFT JOIN clients c ON w.client_id = c.id
            ORDER BY w.updated_at DESC
            LIMIT 20
        ")->fetchAll();
        $result['recent_workbooks_all_clients'] = $recent;

        echo json_encode(['success' => true, 'diagnostic' => $result], JSON_PRETTY_PRINT);
        break;

    // Non-destructive merge: pull the largest-with-data revision and merge it
    // INTO the current workbook so missing fields get backfilled but any field
    // the user has touched recently survives. Snapshots current state first so
    // it can always be rolled back via restore_revision.
    case 'merge_recover_workbook':
        $wbId = intval($_GET['workbook_id'] ?? $input['workbook_id'] ?? 0);
        if ($wbId <= 0) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        $dryRun = !empty($_GET['dry_run']) || !empty($input['dry_run']);
        $forceRevId = intval($_GET['revision_id'] ?? $input['revision_id'] ?? 0);

        // 1) Load current
        $cs = $pdo->prepare("SELECT id, product_name, detail_json FROM workbooks WHERE id = ?");
        $cs->execute([$wbId]);
        $cur = $cs->fetch();
        if (!$cur) {
            echo json_encode(['success' => false, 'error' => 'Workbook not found']);
            break;
        }
        $curDetail = json_decode($cur['detail_json'], true);
        if (!is_array($curDetail)) $curDetail = [];

        // 2) Pick best revision (or use the forced one)
        if ($forceRevId > 0) {
            $rs = $pdo->prepare("SELECT id, detail_json, created_at, changed_by FROM workbook_revisions WHERE id = ? AND workbook_id = ?");
            $rs->execute([$forceRevId, $wbId]);
        } else {
            $rs = $pdo->prepare("
                SELECT id, detail_json, created_at, changed_by,
                       CHAR_LENGTH(detail_json) AS sz
                FROM workbook_revisions
                WHERE workbook_id = ?
                ORDER BY sz DESC, created_at DESC
                LIMIT 1
            ");
            $rs->execute([$wbId]);
        }
        $rev = $rs->fetch();
        if (!$rev) {
            echo json_encode(['success' => false, 'error' => 'No revisions found for this workbook']);
            break;
        }
        $revDetail = json_decode($rev['detail_json'], true);
        if (!is_array($revDetail)) {
            echo json_encode(['success' => false, 'error' => 'Chosen revision has no decodable detail_json']);
            break;
        }

        // 3) Deep merge: current wins when it has a non-empty value, otherwise
        //    revision fills the gap. Arrays of objects merge by id when ids
        //    exist, otherwise the longer array wins outright.
        $isEmptyVal = function ($v) {
            if ($v === null) return true;
            if (is_string($v) && trim($v) === '') return true;
            if (is_array($v) && count($v) === 0) return true;
            return false;
        };

        $merge = null;
        $merge = function ($current, $revision) use (&$merge, $isEmptyVal) {
            // Both arrays:
            if (is_array($current) && is_array($revision)) {
                // Distinguish associative vs list. PHP doesn't have a perfect check, but
                // if the revision has string keys treat as object-like.
                $curIsList = $current === [] || array_keys($current) === range(0, count($current) - 1);
                $revIsList = $revision === [] || array_keys($revision) === range(0, count($revision) - 1);

                if ($curIsList && $revIsList) {
                    // Lists. Try id-keyed merge first.
                    $hasIds = true;
                    foreach ($current as $r) { if (!is_array($r) || !isset($r['id'])) { $hasIds = false; break; } }
                    if ($hasIds) {
                        foreach ($revision as $r) { if (!is_array($r) || !isset($r['id'])) { $hasIds = false; break; } }
                    }
                    if ($hasIds) {
                        $byId = [];
                        foreach ($revision as $r) $byId[$r['id']] = $r;
                        foreach ($current  as $r) $byId[$r['id']] = is_array($byId[$r['id']] ?? null)
                            ? $merge($r, $byId[$r['id']])
                            : $r;
                        return array_values($byId);
                    }
                    // Otherwise: longer list wins. If equal length, current wins.
                    return (count($current) >= count($revision)) ? $current : $revision;
                }

                // Associative-ish merge: take union of keys, current wins where non-empty.
                $out = $revision; // start from revision so we keep ALL revision keys
                foreach ($current as $k => $v) {
                    if (!array_key_exists($k, $out)) {
                        $out[$k] = $v;
                    } elseif (is_array($v) && is_array($out[$k])) {
                        $out[$k] = $merge($v, $out[$k]);
                    } elseif (!$isEmptyVal($v)) {
                        $out[$k] = $v;
                    } // else: current is empty → keep revision value
                }
                return $out;
            }
            // Scalars / mixed: current wins if non-empty.
            return $isEmptyVal($current) ? $revision : $current;
        };

        $merged = $merge($curDetail, $revDetail);

        // 4) Diff summary so the response shows what changed
        $diff = [
            'current_size' => strlen($cur['detail_json']),
            'revision_size'=> strlen($rev['detail_json']),
            'merged_size'  => strlen(json_encode($merged)),
            'revision_id'  => $rev['id'],
            'revision_at'  => $rev['created_at'],
            'fields_filled' => [],
        ];
        foreach (($revDetail ?? []) as $k => $v) {
            $curEmpty = !array_key_exists($k, $curDetail) || $isEmptyVal($curDetail[$k]);
            $revHas   = !$isEmptyVal($v);
            if ($curEmpty && $revHas) {
                $preview = is_scalar($v) ? (string)$v
                         : (is_array($v) ? '[' . count($v) . ' items]' : '(complex)');
                $diff['fields_filled'][] = ['field' => $k, 'value_preview' => substr($preview, 0, 120)];
            }
        }

        if ($dryRun) {
            echo json_encode(['success' => true, 'dry_run' => true, 'diff' => $diff], JSON_PRETTY_PRINT);
            break;
        }

        // 5) Snapshot current as a new revision BEFORE writing the merge,
        //    so a single restore_revision call can undo this.
        $snap = $pdo->prepare(
            "INSERT INTO workbook_revisions (workbook_id, detail_json, changed_by) VALUES (?, ?, ?)"
        );
        $snap->execute([$wbId, $cur['detail_json'], 'pre-recover-snapshot']);
        $snapId = (int)$pdo->lastInsertId();

        // 6) Write the merged result
        $up = $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW() WHERE id = ?");
        $up->execute([json_encode($merged), $wbId]);

        echo json_encode([
            'success' => true,
            'diff' => $diff,
            'pre_recover_snapshot_revision_id' => $snapId,
            'rollback_hint' => "POST /api.php?action=restore_revision  body: {workbook_id:$wbId, revision_id:$snapId}"
        ], JSON_PRETTY_PRINT);
        break;

    // List every revision of one workbook with its byte-size and short summary
    // so we can spot when data got truncated and pick a good restore point.
    case 'diagnose_revisions':
        $wbId = intval($_GET['workbook_id'] ?? $input['workbook_id'] ?? 0);
        if ($wbId <= 0) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        $live = $pdo->prepare("SELECT id, product_name, deleted_at, updated_at, CHAR_LENGTH(detail_json) AS detail_size FROM workbooks WHERE id = ?");
        $live->execute([$wbId]);
        $liveRow = $live->fetch();

        $rq = $pdo->prepare("
            SELECT id, workbook_id, changed_by, created_at,
                   CHAR_LENGTH(detail_json) AS detail_size,
                   detail_json
            FROM workbook_revisions
            WHERE workbook_id = ?
            ORDER BY created_at DESC
            LIMIT 100
        ");
        $rq->execute([$wbId]);
        $revs = $rq->fetchAll();

        // Trim detail_json to a short summary so the response stays small.
        foreach ($revs as &$r) {
            $d = json_decode($r['detail_json'], true);
            $r['has_tiers']   = (is_array($d) && !empty($d['tiers']))   ? count($d['tiers'])   : 0;
            $r['has_rfq']     = (is_array($d) && !empty($d['rfq']))     ? count($d['rfq'])     : 0;
            $r['has_orders']  = (is_array($d) && !empty($d['orders']))  ? count($d['orders'])  : 0;
            $r['has_product'] = (is_array($d) && !empty($d['product'])) ? (string)$d['product'] : '';
            unset($r['detail_json']);
        }

        echo json_encode([
            'success'   => true,
            'workbook'  => $liveRow,
            'revisions' => $revs
        ], JSON_PRETTY_PRINT);
        break;

    case 'restore_workbook':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $stmt = $pdo->prepare("UPDATE workbooks SET deleted_at = NULL, deleted_by = NULL WHERE id = ?");
        $stmt->execute([$input['id']]);
        echo json_encode(['success' => true]);
        break;

    case 'restore_client':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Client ID required']);
            break;
        }
        // Restore client
        $stmt = $pdo->prepare("UPDATE clients SET deleted_at = NULL, deleted_by = NULL WHERE id = ?");
        $stmt->execute([$input['id']]);
        // Restore all its workbooks
        $stmt = $pdo->prepare("UPDATE workbooks SET deleted_at = NULL, deleted_by = NULL WHERE client_id = ?");
        $stmt->execute([$input['id']]);
        echo json_encode(['success' => true]);
        break;

    // Read-only diagnostic: find workbooks by product-name substring, with
    // their client (NULL name / orphan=1 when the client no longer exists) and
    // deleted_at. Used to locate an orphaned/stuck workbook the UI can't reach.
    case 'admin_find_workbooks': {
        $q = trim((string)($input['q'] ?? ($_GET['q'] ?? '')));
        if ($q === '') { echo json_encode(['success' => false, 'error' => 'q (product name substring) required']); break; }
        $stmt = $pdo->prepare(
            "SELECT w.id, w.client_id, w.product_name, w.deleted_at, c.name AS client_name, (c.id IS NULL) AS orphan
             FROM workbooks w LEFT JOIN clients c ON w.client_id = c.id
             WHERE w.product_name LIKE ? ORDER BY w.id");
        $stmt->execute(['%' . $q . '%']);
        echo json_encode(['success' => true, 'rows' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        break;
    }

    case 'permanent_delete_workbook':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        // Delete revisions first
        $stmt = $pdo->prepare("DELETE FROM workbook_revisions WHERE workbook_id = ?");
        $stmt->execute([$input['id']]);
        // Then delete the workbook
        $stmt = $pdo->prepare("DELETE FROM workbooks WHERE id = ?");
        $stmt->execute([$input['id']]);
        echo json_encode(['success' => true, 'deleted' => $stmt->rowCount()]);
        break;

    case 'permanent_delete_client':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Client ID required']);
            break;
        }
        // Delete all workbook revisions for this client's workbooks
        $stmt = $pdo->prepare("DELETE r FROM workbook_revisions r JOIN workbooks w ON r.workbook_id = w.id WHERE w.client_id = ?");
        $stmt->execute([$input['id']]);
        // Delete all workbooks
        $stmt = $pdo->prepare("DELETE FROM workbooks WHERE client_id = ?");
        $stmt->execute([$input['id']]);
        // Delete the client
        $stmt = $pdo->prepare("DELETE FROM clients WHERE id = ?");
        $stmt->execute([$input['id']]);
        echo json_encode(['success' => true]);
        break;

    // ─── FULL DATA EXPORT (for LocalStorage sync) ─────

    case 'get_all_data':
        $clients = $pdo->query("SELECT * FROM clients WHERE deleted_at IS NULL ORDER BY name ASC")->fetchAll();
        $workbooks = $pdo->query("
            SELECT w.*, c.name as client_name
            FROM workbooks w
            JOIN clients c ON w.client_id = c.id
            WHERE w.deleted_at IS NULL
            ORDER BY c.name, w.product_name
        ")->fetchAll();
        foreach ($workbooks as &$wb) {
            $wb['detail'] = $wb['detail_json'] ? json_decode($wb['detail_json'], true) : null;
            unset($wb['detail_json']);
        }
        echo json_encode([
            'success' => true,
            'clients' => $clients,
            'workbooks' => $workbooks,
            'timestamp' => date('c')
        ]);
        break;

    case 'export_backup':
        // Full-data backup: every client + workbook (with detail, INCLUDING
        // archived/deleted so nothing is lost) + all shared app_state blobs
        // (orders, shipments, CRM, factories, saved reports, etc.). Returned
        // as one JSON the operator downloads.
        $bkClients = $pdo->query("SELECT * FROM clients ORDER BY name ASC")->fetchAll();
        $bkWorkbooks = $pdo->query("
            SELECT w.*, c.name AS client_name
            FROM workbooks w JOIN clients c ON w.client_id = c.id
            ORDER BY c.name, w.product_name
        ")->fetchAll();
        foreach ($bkWorkbooks as &$bw) {
            $bw['detail'] = $bw['detail_json'] ? json_decode($bw['detail_json'], true) : null;
            unset($bw['detail_json']);
        }
        unset($bw);
        $bkAppState = [];
        try {
            foreach ($pdo->query("SELECT key_name, value_json, rev FROM app_state")->fetchAll() as $r) {
                $bkAppState[$r['key_name']] = ['value' => json_decode($r['value_json'], true), 'rev' => (int)$r['rev']];
            }
        } catch (Exception $e) { /* app_state table may not exist on very old installs */ }
        echo json_encode([
            'success'     => true,
            'backup'      => true,
            'generatedAt' => date('c'),
            'counts'      => ['clients' => count($bkClients), 'workbooks' => count($bkWorkbooks), 'appStateKeys' => count($bkAppState)],
            'clients'     => $bkClients,
            'workbooks'   => $bkWorkbooks,
            'appState'    => $bkAppState,
        ]);
        break;

    case 'upload_image':
        if (empty($_FILES['image']) || empty($_POST['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'Image file and workbook_id required']);
            break;
        }
        $wbId = intval($_POST['workbook_id']);
        $file = $_FILES['image'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => 'Invalid file type']);
            break;
        }
        if ($file['size'] > 10 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'File too large (max 10MB)']);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/' . $wbId . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            $url = 'uploads/' . $wbId . '/' . $filename;
            echo json_encode(['success' => true, 'url' => $url, 'filename' => $filename]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Upload failed']);
        }
        break;

    case 'delete_image':
        if (empty($input['url'])) {
            echo json_encode(['success' => false, 'error' => 'Image URL required']);
            break;
        }
        $path = __DIR__ . '/' . $input['url'];
        if (file_exists($path) && strpos(realpath($path), realpath(__DIR__ . '/uploads/')) === 0) {
            unlink($path);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'File not found']);
        }
        break;

    case 'parker_run_brief':
        // Server-side brief engine. Auth = valid agent token (cron) OR a
        // logged-in operator (the "Run Data" button). Gathers Slack / email
        // / Trello for every watched account, classifies with Claude, saves
        // ms_parker_brief, and (alert=true) DMs + emails Parker.
        $tok = $input['token'] ?? ($_SERVER['HTTP_X_PARKER_TOKEN'] ?? '');
        $tokenOk = (PARKER_AGENT_TOKEN !== '' && hash_equals(PARKER_AGENT_TOKEN, (string)$tok));
        $sessOk  = isset($sessionUser['id']) && (int)$sessionUser['id'] > 0;
        if (!$tokenOk && !$sessOk) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'forbidden']);
            break;
        }
        // Load the watchlist.
        $accStmt = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = 'ms_parker_accounts'");
        $accStmt->execute();
        $accJson = $accStmt->fetchColumn();
        $accounts = $accJson ? json_decode($accJson, true) : [];
        if (!is_array($accounts)) $accounts = [];
        if (!$accounts) { echo json_encode(['ok' => true, 'skipped' => 'no accounts']); break; }

        // Gather from each source (each no-ops without its creds).
        $GLOBALS['parker_email_diag'] = (PARKER_MAIL_USER !== '' && PARKER_MAIL_PASS !== '') ? 'creds set, not attempted' : 'no creds';
        $rawEmail  = parker_read_email($accounts);
        $rawSlack  = parker_read_slack($accounts);
        $rawTrello = parker_read_trello($accounts);
        $raw = array_merge($rawEmail, $rawSlack, $rawTrello);
        // Per-source × per-account breakdown for debugging "where did these
        // come from".
        $GLOBALS['parker_breakdown'] = [];
        foreach (['email' => $rawEmail, 'slack' => $rawSlack, 'trello' => $rawTrello] as $src => $arr) {
            $byAcct = [];
            foreach ($arr as $it) { $acc = $it['account'] ?? '?'; $byAcct[$acc] = ($byAcct[$acc] ?? 0) + 1; }
            $GLOBALS['parker_breakdown'][$src] = $byAcct;
        }
        $GLOBALS['parker_trello_sample'] = array_map(function ($it) { return $it['text'] ?? ''; }, array_slice($rawTrello, 0, 4));
        $buckets = parker_classify($raw);
        // Advance reorder nudges (cadence + lead time + manual reminders).
        foreach (parker_reorder_items($pdo, $accounts) as $ri) {
            $buckets[$ri['bucket']][] = $ri['item'];
        }
        $GLOBALS['parker_sugg_sample'] = array_map(function ($it) {
            return ['source' => $it['source'] ?? '', 'text' => mb_substr($it['text'] ?? '', 0, 40), 'replyTo' => $it['replyTo'] ?? '', 'subject' => $it['subject'] ?? ''];
        }, array_slice(array_merge($buckets['urgentToday'] ?? [], $buckets['needsReply'] ?? [], $buckets['thisWeek'] ?? []), 0, 6));

        // Normalize + persist (same shape parker_save_brief writes).
        $bucket = function ($arr) {
            $out = [];
            if (is_array($arr)) foreach (array_slice($arr, 0, 25) as $it) {
                if (!is_array($it)) continue;
                $out[] = [
                    'account'  => (string)($it['account'] ?? ''),
                    'text'     => (string)($it['text'] ?? ($it['preview'] ?? '')),
                    'who'      => (string)($it['who'] ?? ''),
                    'source'   => (string)($it['source'] ?? ''),
                    'link'     => (string)($it['link'] ?? ''),
                    'suggestion' => isset($it['suggestion']) ? (string)$it['suggestion'] : '',
                    'replyTo'  => isset($it['replyTo']) ? (string)$it['replyTo'] : '',
                    'subject'  => isset($it['subject']) ? (string)$it['subject'] : '',
                    'list'     => isset($it['list']) ? (string)$it['list'] : '',
                    'daysInColumn' => isset($it['daysInColumn']) && $it['daysInColumn'] !== null ? (int)$it['daysInColumn'] : null,
                    'ageHours' => isset($it['ageHours']) && $it['ageHours'] !== null ? (int)$it['ageHours'] : null,
                ];
            }
            return $out;
        };
        $brief = [
            'generatedAt' => date('c'),
            'generatedBy' => $sessOk && !$tokenOk ? 'on-demand' : 'agent',
            'intel' => [
                'urgentToday' => $bucket($buckets['urgentToday'] ?? []),
                'thisWeek'    => $bucket($buckets['thisWeek'] ?? []),
                'needsReply'  => $bucket($buckets['needsReply'] ?? []),
                'trending'    => $bucket($buckets['trending'] ?? []),
            ],
        ];
        $briefJson = json_encode($brief);
        $cur = $pdo->prepare("SELECT rev FROM app_state WHERE key_name = 'ms_parker_brief'");
        $cur->execute();
        $curRev = (int)($cur->fetchColumn() ?: 0);
        $pdo->prepare("INSERT INTO app_state (key_name, value_json, rev) VALUES ('ms_parker_brief', ?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), rev = VALUES(rev)")
            ->execute([$briefJson, $curRev + 1]);

        $alerts = ['slack' => null, 'email' => null];
        $counts = array_map('count', $brief['intel']);
        $wantAlert = !empty($input['alert']) || (($_GET['alert'] ?? '') === '1');
        if ($wantAlert) {
            $flat = function (string $label, array $items) {
                if (!$items) return '';
                $lines = array_map(function ($it) {
                    $a = $it['account'] !== '' ? $it['account'] . ' — ' : '';
                    $w = $it['who'] !== '' ? $it['who'] . ': ' : '';
                    $s = !empty($it['suggestion']) ? "\n    ↳ Suggested: " . $it['suggestion'] : '';
                    return '• ' . $a . $w . $it['text'] . $s;
                }, $items);
                return "*{$label}*\n" . implode("\n", $lines) . "\n\n";
            };
            $slackText = "Good morning Parker — your account brief:\n\n"
                . $flat('Urgent today', $brief['intel']['urgentToday'])
                . $flat('This week', $brief['intel']['thisWeek'])
                . $flat('Needs a reply', $brief['intel']['needsReply'])
                . $flat('Trending', $brief['intel']['trending'])
                . "Open the cockpit: " . rtrim(PUBLIC_BASE_URL, '/') . "/index.php#/parker";
            if (function_exists('ms_asst_tool_send_slack_dm')) {
                $alerts['slack'] = ms_asst_tool_send_slack_dm(['person' => 'Parker', 'message' => $slackText]);
            }
            $htmlSection = function (string $label, array $items) {
                if (!$items) return '';
                $lis = '';
                foreach ($items as $it) {
                    $a = $it['account'] !== '' ? '<strong>' . htmlspecialchars($it['account']) . '</strong> — ' : '';
                    $w = $it['who'] !== '' ? htmlspecialchars($it['who']) . ': ' : '';
                    $lnk = $it['link'] !== '' ? ' <a href="' . htmlspecialchars($it['link']) . '" style="color:#E8751A;">open</a>' : '';
                    $sug = !empty($it['suggestion']) ? '<div style="margin:2px 0 0 2px;font-size:13px;color:#6b7280;border-left:2px solid #E8751A;padding-left:8px;"><strong style="color:#E8751A;">Suggested:</strong> ' . htmlspecialchars($it['suggestion']) . '</div>' : '';
                    $lis .= '<li style="margin:7px 0;font-size:14px;color:#1a1d2e;">' . $a . $w . htmlspecialchars($it['text']) . $lnk . $sug . '</li>';
                }
                return "<h2 style='font-size:15px;color:#1a1d2e;margin:18px 0 6px;'>{$label}</h2><ul style='margin:0;padding-left:18px;'>{$lis}</ul>";
            };
            $hasAny = array_sum($counts) > 0;
            $body = "<h1 style='margin:0 0 6px;font-size:22px;font-weight:800;color:#1a1d2e;'>Your Account Brief</h1>"
                . "<p style='margin:0 0 10px;font-size:13px;color:#6b7280;'>" . date('l, F j') . "</p>"
                . ($hasAny ? (
                    $htmlSection('Urgent today', $brief['intel']['urgentToday'])
                    . $htmlSection('This week', $brief['intel']['thisWeek'])
                    . $htmlSection('Needs a reply', $brief['intel']['needsReply'])
                    . $htmlSection('Trending', $brief['intel']['trending'])
                  ) : "<p style='font-size:14px;color:#6b7280;'>Nothing needs your attention right now. 👍</p>")
                . "<p style='margin:20px 0 0;font-size:13px;'><a href='" . htmlspecialchars(rtrim(PUBLIC_BASE_URL, '/') . "/index.php#/parker") . "' style='color:#E8751A;font-weight:700;'>Open your command center →</a></p>";
            if (function_exists('ms_smtp_send')) {
                $alerts['email'] = ms_smtp_send([PARKER_BRIEF_EMAIL], 'Your Account Brief — ' . date('M j'), ms_email_wrap('Your Account Brief', 'Daily account follow-ups', $body));
            }
        }
        echo json_encode([
            'ok' => true,
            'counts' => $counts,
            'rawCandidates' => count($raw),
            'sources' => [
                'email'  => (PARKER_MAIL_USER !== '' && PARKER_MAIL_PASS !== '') ? (function_exists('imap_open') ? 'on' : 'no-imap-ext') : 'off',
                'slack'  => SLACK_BOT_TOKEN !== '' ? 'on' : 'off',
                'trello' => (TRELLO_KEY !== '' && TRELLO_TOKEN !== '') ? 'on' : 'off',
                'ai'     => ANTHROPIC_API_KEY !== '' ? 'on' : 'heuristic',
            ],
            'alerts' => $alerts,
            'diag' => (!empty($input['debug']) || ($_GET['debug'] ?? '') === '1') ? ['email' => $GLOBALS['parker_email_diag'] ?? '', 'slack' => $GLOBALS['parker_slack_diag'] ?? 'not-run', 'breakdown' => $GLOBALS['parker_breakdown'] ?? [], 'trelloSample' => $GLOBALS['parker_trello_sample'] ?? [], 'suggSample' => $GLOBALS['parker_sugg_sample'] ?? [], 'aiRaw' => $GLOBALS['parker_ai_raw'] ?? ''] : null,
        ]);
        break;

    case 'parker_add_meeting':
        // Operator-only (requireAuth already enforced): ingest an uploaded
        // meeting transcript/summary, extract highlights via AI, file it
        // under a client in app_state `ms_parker_meetings`.
        $mClient = trim($input['client'] ?? '');
        $mTitle  = trim($input['title'] ?? '');
        $mDate   = trim($input['date'] ?? '');
        $mText   = (string)($input['text'] ?? '');
        if ($mClient === '' || trim($mText) === '') {
            echo json_encode(['ok' => false, 'error' => 'client and meeting text are required']);
            break;
        }
        $parsed = parker_extract_meeting($mText);
        $meeting = [
            'id'          => 'mtg' . time() . substr((string)mt_rand(1000, 9999), 0, 4),
            'client'      => $mClient,
            'title'       => $mTitle !== '' ? $mTitle : ($parsed['title'] !== '' ? $parsed['title'] : 'Meeting'),
            'date'        => $mDate,
            'uploadedAt'  => date('c'),
            'summary'     => $parsed['summary'],
            'highlights'  => $parsed['highlights'],
            'followUps'   => $parsed['followUps'],
            'actionItems' => $parsed['actionItems'],
            'orderDates'  => $parsed['orderDates'],
        ];
        // Prepend to the stored list (cap 200).
        $mStmt = $pdo->prepare("SELECT value_json, rev FROM app_state WHERE key_name = 'ms_parker_meetings'");
        $mStmt->execute();
        $mRow = $mStmt->fetch();
        $list = ($mRow && $mRow['value_json']) ? json_decode($mRow['value_json'], true) : [];
        if (!is_array($list)) $list = [];
        array_unshift($list, $meeting);
        $list = array_slice($list, 0, 200);
        $mRev = $mRow ? (int)$mRow['rev'] : 0;
        $pdo->prepare("INSERT INTO app_state (key_name, value_json, rev) VALUES ('ms_parker_meetings', ?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), rev = VALUES(rev)")
            ->execute([json_encode($list), $mRev + 1]);
        echo json_encode(['ok' => true, 'meeting' => $meeting]);
        break;

    case 'parker_delete_meeting':
        $delId = trim($input['id'] ?? '');
        if ($delId === '') { echo json_encode(['ok' => false, 'error' => 'id required']); break; }
        $mStmt = $pdo->prepare("SELECT value_json, rev FROM app_state WHERE key_name = 'ms_parker_meetings'");
        $mStmt->execute();
        $mRow = $mStmt->fetch();
        $list = ($mRow && $mRow['value_json']) ? json_decode($mRow['value_json'], true) : [];
        if (!is_array($list)) $list = [];
        $list = array_values(array_filter($list, function ($m) use ($delId) { return ($m['id'] ?? '') !== $delId; }));
        $pdo->prepare("INSERT INTO app_state (key_name, value_json, rev) VALUES ('ms_parker_meetings', ?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), rev = rev + 1")
            ->execute([json_encode($list), 1]);
        echo json_encode(['ok' => true]);
        break;

    case 'jarvis_tool':
        // Token-gated, READ-ONLY. Lets Parker's JARVIS voice assistant run the
        // same lookups as the in-app assistant (clients, orders, shipments,
        // CRM, workbooks). The Slack-sending tools are deliberately excluded.
        $tok = (string)($_SERVER['HTTP_X_JARVIS_TOKEN'] ?? '');
        if ($tok === '' || !hash_equals(JARVIS_TOKEN_SHA256, hash('sha256', $tok))) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'forbidden']);
            break;
        }
        $jarvisTools = ['search_clients', 'get_client_details', 'list_orders',
                        'list_shipments', 'list_crm_cards', 'search_workbooks'];
        $tool = (string)($input['tool'] ?? '');
        if ($tool === '' || $tool === 'list_tools') {
            $defs = array_values(array_filter(ms_assistant_tool_defs(), function ($d) use ($jarvisTools) {
                return in_array($d['name'] ?? '', $jarvisTools, true);
            }));
            echo json_encode(['ok' => true, 'tools' => $defs]);
            break;
        }
        if (!in_array($tool, $jarvisTools, true)) {
            echo json_encode(['ok' => false, 'error' => 'unknown or not allowed tool: ' . $tool]);
            break;
        }
        $args = (isset($input['input']) && is_array($input['input'])) ? $input['input'] : [];
        echo json_encode(['ok' => true, 'result' => ms_assistant_execute_tool($tool, $args)]);
        break;

    case 'parker_get_config':
        // Token-gated. Hands the scheduled agent the watchlist + current
        // reorder reminders so it knows which accounts (and Slack/email/
        // Trello sources) to scan. No operator session required.
        $tok = $input['token'] ?? ($_SERVER['HTTP_X_PARKER_TOKEN'] ?? '');
        if (PARKER_AGENT_TOKEN === '' || !hash_equals(PARKER_AGENT_TOKEN, (string)$tok)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'forbidden']);
            break;
        }
        $readKey = function (string $k) use ($pdo) {
            $s = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
            $s->execute([$k]);
            $v = $s->fetchColumn();
            $d = $v ? json_decode($v, true) : [];
            return is_array($d) ? $d : [];
        };
        echo json_encode([
            'ok'        => true,
            'accounts'  => $readKey('ms_parker_accounts'),
            'reorders'  => $readKey('ms_parker_reorders'),
            'brief_email' => PARKER_BRIEF_EMAIL,
            'serverTime'  => date('c'),
        ]);
        break;

    case 'parker_save_brief':
        // Token-gated. The scheduled agent POSTs the composed intel brief
        // here; we persist it to app_state `ms_parker_brief` (stamped as
        // agent-generated) and, when alert=true, DM Parker via his Slack
        // webhook + email him the brief. The cockpit's operational panels
        // stay computed client-side; this only carries the intel layer.
        $tok = $input['token'] ?? ($_SERVER['HTTP_X_PARKER_TOKEN'] ?? '');
        if (PARKER_AGENT_TOKEN === '' || !hash_equals(PARKER_AGENT_TOKEN, (string)$tok)) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'forbidden']);
            break;
        }
        $intel = $input['intel'] ?? null;
        if (!is_array($intel)) {
            echo json_encode(['ok' => false, 'error' => 'intel object required']);
            break;
        }
        // Normalize the four intel buckets so the cockpit can rely on shape.
        $bucket = function ($arr) {
            $out = [];
            if (is_array($arr)) {
                foreach (array_slice($arr, 0, 25) as $it) {
                    if (!is_array($it)) continue;
                    $out[] = [
                        'account'  => (string)($it['account'] ?? ''),
                        'text'     => (string)($it['text'] ?? ($it['preview'] ?? '')),
                        'who'      => (string)($it['who'] ?? ''),
                        'source'   => (string)($it['source'] ?? ''),
                        'link'     => (string)($it['link'] ?? ''),
                        'ageHours' => isset($it['ageHours']) ? (int)$it['ageHours'] : null,
                    ];
                }
            }
            return $out;
        };
        $brief = [
            'generatedAt' => date('c'),
            'generatedBy' => 'agent',
            'intel' => [
                'urgentToday' => $bucket($intel['urgentToday'] ?? []),
                'thisWeek'    => $bucket($intel['thisWeek'] ?? []),
                'needsReply'  => $bucket($intel['needsReply'] ?? []),
                'trending'    => $bucket($intel['trending'] ?? []),
            ],
        ];
        $briefJson = json_encode($brief);
        // Upsert into app_state (bump rev; snapshot not needed for this key).
        $cur = $pdo->prepare("SELECT rev FROM app_state WHERE key_name = 'ms_parker_brief'");
        $cur->execute();
        $curRev = (int)($cur->fetchColumn() ?: 0);
        $pdo->prepare("INSERT INTO app_state (key_name, value_json, rev) VALUES ('ms_parker_brief', ?, ?)
            ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), rev = VALUES(rev)")
            ->execute([$briefJson, $curRev + 1]);

        $alerts = ['slack' => null, 'email' => null];
        if (!empty($input['alert'])) {
            // Build a compact text/HTML digest from the intel buckets.
            $flat = function (string $label, array $items) {
                if (!$items) return '';
                $lines = array_map(function ($it) {
                    $a = $it['account'] !== '' ? $it['account'] . ' — ' : '';
                    $w = $it['who'] !== '' ? $it['who'] . ': ' : '';
                    $s = !empty($it['suggestion']) ? "\n    ↳ Suggested: " . $it['suggestion'] : '';
                    return '• ' . $a . $w . $it['text'] . $s;
                }, $items);
                return "*{$label}*\n" . implode("\n", $lines) . "\n\n";
            };
            $slackText = "Good morning Parker — your account brief:\n\n"
                . $flat('Urgent today', $brief['intel']['urgentToday'])
                . $flat('This week', $brief['intel']['thisWeek'])
                . $flat('Needs a reply', $brief['intel']['needsReply'])
                . $flat('Trending', $brief['intel']['trending'])
                . "Open the cockpit: " . rtrim(PUBLIC_BASE_URL, '/') . "/index.php#/parker";
            if (function_exists('ms_asst_tool_send_slack_dm')) {
                $alerts['slack'] = ms_asst_tool_send_slack_dm(['person' => 'Parker', 'message' => $slackText]);
            }
            // Email via the app's SMTP sender.
            $htmlSection = function (string $label, array $items) {
                if (!$items) return '';
                $lis = '';
                foreach ($items as $it) {
                    $a = $it['account'] !== '' ? '<strong>' . htmlspecialchars($it['account']) . '</strong> — ' : '';
                    $w = $it['who'] !== '' ? htmlspecialchars($it['who']) . ': ' : '';
                    $lnk = $it['link'] !== '' ? ' <a href="' . htmlspecialchars($it['link']) . '" style="color:#E8751A;">open</a>' : '';
                    $sug = !empty($it['suggestion']) ? '<div style="margin:2px 0 0 2px;font-size:13px;color:#6b7280;border-left:2px solid #E8751A;padding-left:8px;"><strong style="color:#E8751A;">Suggested:</strong> ' . htmlspecialchars($it['suggestion']) . '</div>' : '';
                    $lis .= '<li style="margin:7px 0;font-size:14px;color:#1a1d2e;">' . $a . $w . htmlspecialchars($it['text']) . $lnk . $sug . '</li>';
                }
                return "<h2 style='font-size:15px;color:#1a1d2e;margin:18px 0 6px;'>{$label}</h2><ul style='margin:0;padding-left:18px;'>{$lis}</ul>";
            };
            $body = "<h1 style='margin:0 0 6px;font-size:22px;font-weight:800;color:#1a1d2e;'>Your Account Brief</h1>"
                . "<p style='margin:0 0 10px;font-size:13px;color:#6b7280;'>" . date('l, F j') . "</p>"
                . $htmlSection('Urgent today', $brief['intel']['urgentToday'])
                . $htmlSection('This week', $brief['intel']['thisWeek'])
                . $htmlSection('Needs a reply', $brief['intel']['needsReply'])
                . $htmlSection('Trending', $brief['intel']['trending'])
                . "<p style='margin:20px 0 0;font-size:13px;'><a href='" . htmlspecialchars(rtrim(PUBLIC_BASE_URL, '/') . "/index.php#/parker") . "' style='color:#E8751A;font-weight:700;'>Open your command center →</a></p>";
            if (function_exists('ms_smtp_send')) {
                $alerts['email'] = ms_smtp_send([PARKER_BRIEF_EMAIL], 'Your Account Brief — ' . date('M j'), ms_email_wrap('Your Account Brief', 'Daily account follow-ups', $body));
            }
        }
        echo json_encode(['ok' => true, 'saved' => true, 'alerts' => $alerts]);
        break;

    case 'cron_refresh_tracking':
        // Hourly (or on-demand) server-side tracking sweep. Auth = the
        // PARKER_AGENT_TOKEN shared secret (so a cron/cloud job with no
        // operator login can run it) OR a logged-in operator. For every
        // shipment that has a carrier + tracking number and isn't yet
        // received, it pulls fresh status from the official carrier API
        // (ms_fetch_tracking_official — same path the UI uses), writes it
        // back to ms_shipments, and — when a shipment's status BUCKET moves,
        // its status PHRASE changes, or an ETA first appears — posts a Slack
        // heads-up so Parker knows it's on the way.
        //
        // Input (POST json or GET):  { token?: string }   (token also accepted
        //   via the X-Parker-Token header or ?token= query param)
        // Output: { ok, checked, updated, changed, slackPosted, changes[] }
        $tok = $input['token'] ?? ($_SERVER['HTTP_X_PARKER_TOKEN'] ?? ($_GET['token'] ?? ''));
        $tokenOk = (PARKER_AGENT_TOKEN !== '' && hash_equals(PARKER_AGENT_TOKEN, (string)$tok));
        $sessOk  = isset($sessionUser['id']) && (int)$sessionUser['id'] > 0;
        if (!$tokenOk && !$sessOk) {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'forbidden']);
            break;
        }
        // ?peek=1 → read-only: return WHEN the sweep last ran (the marker it
        // writes each run) WITHOUT performing a sweep. Lets us confirm the
        // hourly cron is actually firing on schedule without disturbing it.
        if (!empty($_GET['peek']) || !empty($input['peek'])) {
            $mk = $pdo->query("SELECT value_json FROM app_state WHERE key_name = 'ms_tracking_cron_last'")->fetchColumn();
            echo json_encode(['ok' => true, 'peek' => true, 'last' => $mk ? json_decode($mk, true) : null, 'now' => date('c')]);
            break;
        }

        // Map a carrier status phrase → coarse bucket, mirroring the frontend
        // _trackBucket() so "did it move?" means the same thing server-side.
        $bucketOf = function ($statusTxt, $shipStatus) {
            $raw = strtolower((string)$statusTxt);
            $shipDone = in_array(strtolower((string)$shipStatus), ['delivered', 'received'], true);
            // Out-for-delivery MUST be checked before 'delivered' — "out for
            // delivery" contains "deliver" and would otherwise read as delivered.
            if (preg_match('/out for delivery|with delivery courier|on vehicle for delivery|delivery attempt/', $raw)) return 'out_for_delivery';
            if ($shipDone || preg_match('/\bdelivered\b|received/', $raw)) return 'delivered';
            if (preg_match('/except|fail|return to sender|undeliverable|held|on hold|customs hold/', $raw)) return 'exception';
            if (preg_match('/transit|on its way|departed|arriv|processed|picked up|collect|scan|in progress|forwarded|clearance/', $raw)) return 'in_transit';
            return 'pending';
        };

        // ── Pass 1: snapshot which shipments need a check, then hit the
        //    carriers ONCE (network is slow; keep it out of the CAS loop).
        $snapRow = $pdo->query("SELECT value_json FROM app_state WHERE key_name = 'ms_shipments'")->fetch(PDO::FETCH_ASSOC);
        $snapWrap = ($snapRow && $snapRow['value_json']) ? json_decode($snapRow['value_json'], true) : [];
        if (!is_array($snapWrap)) $snapWrap = [];
        $snapShips = (isset($snapWrap['data']) && is_array($snapWrap['data'])) ? $snapWrap['data'] : [];

        $checked = 0; $fetched = []; $changes = [];
        $nowMs = (int) round(microtime(true) * 1000);
        foreach ($snapShips as $sid => $s) {
            if (!is_array($s)) continue;
            $carrier = strtolower(trim((string)($s['carrier'] ?? '')));
            $tn      = trim((string)($s['trackingNumber'] ?? ''));
            if ($carrier === '' || $tn === '') continue;
            if (strtolower((string)($s['status'] ?? '')) === 'received') continue; // audited/closed
            // Already delivered? Stop tracking it. We announce a delivery once,
            // on the run that first sees it land; after that a delivered box is
            // DONE — don't re-hit the carrier or risk re-pinging #shipments.
            // (Terminal: delivered stays delivered. Exceptions are NOT skipped.)
            $priorTrk = (isset($s['tracking']) && is_array($s['tracking'])) ? $s['tracking'] : [];
            if ($bucketOf((string)($priorTrk['status'] ?? ''), $s['status'] ?? '') === 'delivered') continue;
            $checked++;
            $res = ms_fetch_tracking_official($carrier, $tn, $pdo);
            if ($res['status'] !== 'ok') { $fetched[$sid] = null; continue; } // soft-fail → just stamp checkedAt later
            $new  = $res['data'];
            $prev = (isset($s['tracking']) && is_array($s['tracking'])) ? $s['tracking'] : [];
            $fetched[$sid] = $new;

            $prevStatus = (string)($prev['status'] ?? '');
            $prevEta    = (string)($prev['eta'] ?? '');
            $newStatus  = (string)($new['status'] ?? '');
            $newEta     = (string)($new['eta'] ?? '');
            $prevBucket = $bucketOf($prevStatus, $s['status'] ?? '');
            $newBucket  = $bucketOf($newStatus, $s['status'] ?? '');
            $firstEver     = ($prevStatus === '');
            $statusChanged = ($prevStatus !== '' && strcasecmp($prevStatus, $newStatus) !== 0);
            $bucketChanged = ($prevBucket !== $newBucket);
            $etaAppeared   = ($prevEta === '' && $newEta !== '');
            // Announce when something a human cares about moved. On the very
            // first sighting, only announce if it's already past "pending"
            // (so the initial sweep doesn't spam a Slack line for every old
            // label-created shipment).
            $meaningful = in_array($newBucket, ['in_transit', 'out_for_delivery', 'delivered', 'exception'], true);
            if ($bucketChanged || $statusChanged || $etaAppeared || ($firstEver && $meaningful)) {
                $changes[] = [
                    'sid'      => (string)$sid,
                    'name'     => (string)($s['name'] ?? ('Shipment #' . ($s['id'] ?? $sid))),
                    'carrier'  => strtoupper($carrier),
                    'tracking' => $tn,
                    'bucket'   => $newBucket,
                    'status'   => $newStatus,
                    'location' => (string)($new['location'] ?? ''),
                    'eta'      => $newEta,
                    'etaAppeared' => $etaAppeared,
                    'firstEver'   => $firstEver,
                    'summary'  => (string)($s['contentsSummary'] ?? ''),
                ];
            }
        }

        // ── Pass 2: write the fresh tracking back, protected by the app_state
        //    `rev` so a concurrent operator save is never clobbered. Re-reads
        //    on a rev miss and re-applies (tracking-only, so re-apply is safe).
        $updated = 0;
        if (!empty($fetched)) {
            for ($attempt = 0; $attempt < 4; $attempt++) {
                $row = $pdo->query("SELECT value_json, rev FROM app_state WHERE key_name = 'ms_shipments'")->fetch(PDO::FETCH_ASSOC);
                if (!$row) break; // nothing to update
                $baseRev = (int)$row['rev'];
                $wrap = $row['value_json'] ? json_decode($row['value_json'], true) : [];
                if (!is_array($wrap)) $wrap = [];
                $ships = (isset($wrap['data']) && is_array($wrap['data'])) ? $wrap['data'] : [];
                $updated = 0;
                foreach ($fetched as $sid => $new) {
                    if (!isset($ships[$sid]) || !is_array($ships[$sid])) continue;
                    if ($new === null) {
                        // Soft failure: stamp checkedAt so we don't hammer, keep old data.
                        if (!isset($ships[$sid]['tracking']) || !is_array($ships[$sid]['tracking'])) $ships[$sid]['tracking'] = [];
                        $ships[$sid]['tracking']['checkedAt'] = $nowMs;
                    } else {
                        $ships[$sid]['tracking'] = array_merge($new, ['checkedAt' => $nowMs]);
                        // Advance the shipment's OWN status to match the carrier
                        // bucket (so the status pill / dropdown reflect reality,
                        // not just the tracking sub-object). delivered → delivered
                        // (+ deliveredOn); any movement from an early stage →
                        // in_transit. Never downgrades delivered/received.
                        $cur = strtolower((string)($ships[$sid]['status'] ?? ''));
                        $nb  = $bucketOf((string)($new['status'] ?? ''), $ships[$sid]['status'] ?? '');
                        if ($nb === 'delivered' && !in_array($cur, ['delivered', 'received'], true)) {
                            $ships[$sid]['status'] = 'delivered';
                            if (empty($ships[$sid]['deliveredOn'])) {
                                $ds = (string)($new['deliveredOn'] ?? ($new['statusDate'] ?? ($new['eta'] ?? '')));
                                $ships[$sid]['deliveredOn'] = $ds !== '' ? substr($ds, 0, 10) : date('Y-m-d');
                            }
                        } elseif (($nb === 'in_transit' || $nb === 'out_for_delivery')
                                  && in_array($cur, ['planning', 'booked', 'waiting_arrival', ''], true)) {
                            $ships[$sid]['status'] = 'in_transit';
                        }
                        // Fill ETA / ETD if still empty (ETD = earliest event scan).
                        if (empty($ships[$sid]['eta']) && !empty($new['eta']) && $nb !== 'delivered') {
                            $ships[$sid]['eta'] = substr((string)$new['eta'], 0, 10);
                        }
                        if (empty($ships[$sid]['etd']) && !empty($new['events']) && is_array($new['events']) && $nb !== 'pending') {
                            $tmin = 0;
                            foreach ($new['events'] as $ev) {
                                $t = isset($ev['time']) ? strtotime((string)$ev['time']) : 0;
                                if ($t && ($tmin === 0 || $t < $tmin)) $tmin = $t;
                            }
                            if ($tmin) $ships[$sid]['etd'] = date('Y-m-d', $tmin);
                        }
                        $updated++;
                    }
                }
                $wrap['data'] = $ships;
                $upd = $pdo->prepare("UPDATE app_state SET value_json = ?, rev = rev + 1 WHERE key_name = 'ms_shipments' AND rev = ?");
                $upd->execute([json_encode($wrap), $baseRev]);
                if ($upd->rowCount() > 0) break; // landed cleanly
                usleep(120000); // someone else bumped rev — brief backoff, re-read, re-apply
            }
        }

        // ── Slack heads-up, one message per changed shipment. Preferred path
        //    is the app bot (chat.postMessage) → #shipments; if no bot token is
        //    configured we fall back to the shared incoming webhook.
        $slackPosted = 0; $slackErr = null;
        $useBot = (SLACK_BOT_TOKEN !== '' && SLACK_SHIPMENTS_CHANNEL !== '' && function_exists('curl_init'));
        $useHook = (!$useBot && SLACK_WEBHOOK_URL !== '' && function_exists('curl_init'));
        if (!empty($changes) && ($useBot || $useHook)) {
            $fmtEta = function ($v) {
                if ($v === '') return '';
                $ts = strtotime($v);
                return $ts ? date('D, M j, Y', $ts) : $v;
            };
            foreach (array_slice($changes, 0, 20) as $c) {
                $icon = $c['bucket'] === 'delivered' ? '✅'
                      : ($c['bucket'] === 'exception' ? '⚠️'
                      : ($c['bucket'] === 'out_for_delivery' ? '🚚'
                      : ($c['bucket'] === 'in_transit' ? '📦' : '📦')));
                $head = $c['bucket'] === 'delivered' ? ($icon . ' Delivered — ' . $c['name'])
                      : ($c['bucket'] === 'out_for_delivery' ? ($icon . ' Out for delivery — ' . $c['name'])
                      : ($c['bucket'] === 'exception' ? ($icon . ' Shipment exception — ' . $c['name'])
                      : ($icon . ' Shipment on the move — ' . $c['name'])));
                $lines = [];
                $lines[] = '*' . $c['carrier'] . '* ' . $c['tracking'] . ' → *' . ($c['status'] !== '' ? $c['status'] : ucfirst(str_replace('_', ' ', $c['bucket']))) . '*';
                if (!empty($c['summary'])) $lines[] = '📦 ' . $c['summary'];
                if ($c['location'] !== '') $lines[] = '📍 ' . $c['location'];
                $etaFmt = $fmtEta($c['eta']);
                if ($etaFmt !== '') $lines[] = ($c['bucket'] === 'delivered' ? '🗓 Delivered ' : '🗓 ETA ') . $etaFmt;
                $lines[] = '<https://wb.marketsculpt.com/#/shipment/' . rawurlencode((string)$c['sid']) . '|Open shipment →>';
                $blocks = [
                    ['type' => 'header', 'text' => ['type' => 'plain_text', 'text' => mb_substr($head, 0, 150), 'emoji' => true]],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $lines)]],
                ];
                if ($useBot) {
                    $r = parker_slack_api('chat.postMessage', [
                        'channel' => SLACK_SHIPMENTS_CHANNEL,
                        'text'    => $head,
                        'blocks'  => json_encode($blocks),
                    ]);
                    if (is_array($r) && !empty($r['ok'])) $slackPosted++;
                    else $slackErr = is_array($r) ? ($r['error'] ?? 'post failed') : 'no response';
                } else {
                    $ch = curl_init(SLACK_WEBHOOK_URL);
                    curl_setopt_array($ch, [
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => json_encode(['text' => $head, 'blocks' => $blocks]),
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
                    ]);
                    $sResp = curl_exec($ch);
                    $sCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    curl_close($ch);
                    if ($sResp !== false && $sCode >= 200 && $sCode < 300) $slackPosted++;
                }
            }
        }

        // Record WHEN this sweep ran (+ what it found) so a ?peek=1 call can
        // confirm the hourly cron is alive without triggering a run.
        try {
            $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES ('ms_tracking_cron_last', ?) ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)")
                ->execute([json_encode(['at' => date('c'), 'checked' => $checked, 'updated' => $updated, 'changed' => count($changes), 'slackPosted' => $slackPosted])]);
        } catch (\Throwable $e) { /* marker is best-effort */ }

        echo json_encode([
            'ok' => true, 'checked' => $checked, 'updated' => $updated,
            'changed' => count($changes), 'slackPosted' => $slackPosted,
            'slackVia' => $useBot ? 'bot' : ($useHook ? 'webhook' : 'none'),
            'slackChannel' => $useBot ? SLACK_SHIPMENTS_CHANNEL : null,
            'slackErr' => $slackErr,
            'changes' => $changes,
            'ranAt' => date('c'),
        ]);
        break;

    case 'fetch_tracking_status':
        // Pulls the carrier's public tracking page and asks Claude to
        // parse it into a structured status. Best-effort — carriers
        // occasionally block scrapers / return interstitials, in
        // which case we return an honest "couldn't read" error so
        // the operator knows the data is stale rather than wrong.
        //
        // Input:  { carrier: 'ups'|'fedex'|'dhl', tracking_number: string }
        // Output: { ok, data: { status, location, eta, events[] } }
        //         OR { ok:false, error: string }
        $carrier = strtolower(trim($input['carrier'] ?? ''));
        $tn      = trim($input['tracking_number'] ?? '');
        if ($carrier === '' || $tn === '') {
            echo json_encode(['ok' => false, 'error' => 'carrier and tracking_number required']);
            break;
        }
        $attemptDiag = []; // accumulates per-source diagnostics (API + scraper)
        // ─── OFFICIAL CARRIER APIs (DHL / FedEx / UPS) ──────────────────
        // These carriers block scraping, so when a key / credentials are
        // configured we pull authoritative JSON straight from their API
        // (no LLM). That logic lives in ms_fetch_tracking_official() so the
        // hourly cron_refresh_tracking job shares the EXACT same path —
        // one source of truth per carrier. 'ok' → return it; 'error' → a
        // definitive carrier failure; 'fallthrough' → no official API (or a
        // soft failure), so fall through to the HTML scraper below.
        $offl = ms_fetch_tracking_official($carrier, $tn, $pdo);
        if ($offl['status'] === 'ok')    { echo json_encode(['ok' => true,  'data'  => $offl['data']]);  break; }
        if ($offl['status'] === 'error') { echo json_encode(['ok' => false, 'error' => $offl['error']]); break; }
        if (!empty($offl['diag']))       { $attemptDiag[] = $offl['diag']; }

        // Each carrier gets a primary + (optional) fallback URL. The
        // primary is the human tracking page; the fallback is usually
        // a mobile / older surface that's less aggressive about bot
        // detection. We try primary, then fallback on failure.
        $urlSets = [
            'ups'    => [
                'https://www.ups.com/track?tracknum=' . urlencode($tn),
                'https://wwwapps.ups.com/WebTracking/track?trackNums=' . urlencode($tn) . '&track.x=Track',
            ],
            'fedex'  => [
                'https://www.fedex.com/fedextrack/?trknbr=' . urlencode($tn),
                'https://www.fedex.com/apps/fedextrack/?action=track&tracknumbers=' . urlencode($tn),
            ],
            'dhl'    => [
                'https://www.dhl.com/global-en/home/tracking/tracking-express.html?submit=1&tracking-id=' . urlencode($tn),
                'https://www.dhl.com/utapi?trackingNumber=' . urlencode($tn) . '&language=en&source=tt',
            ],
            'cosco'  => [
                'https://elines.coscoshipping.com/ebusiness/cargoTracking?trackingType=BILLOFLADING&number=' . urlencode($tn),
            ],
            'matson' => [
                'https://www.matson.com/track-your-shipment.html?searchType=bookingNo&searchValue=' . urlencode($tn),
            ],
        ];
        if (!isset($urlSets[$carrier])) {
            echo json_encode(['ok' => false, 'error' => "Unsupported carrier: {$carrier}. Supported: UPS, FedEx, DHL, Cosco, Matson."]);
            break;
        }
        // Fetch the carrier page server-side with a realistic UA so
        // we don't immediately trip basic bot blocks. Truncate the
        // response to keep the LLM prompt small (carrier pages tend
        // to be 300-800 KB; 80 KB is plenty to find the status text).
        // Walks the URL list in order — first one that returns useful
        // HTML wins. Bubbles the most informative error up if every
        // attempt fails.
        $html = '';
        $fetchErr = '';
        if (function_exists('curl_init')) {
            foreach ($urlSets[$carrier] as $attemptIdx => $url) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_MAXREDIRS      => 5,
                    CURLOPT_TIMEOUT        => 15,
                    CURLOPT_CONNECTTIMEOUT => 8,
                    // Some carrier CDNs reject the connection without a full
                    // browser-y UA + Sec-* hints. The set below mimics a
                    // recent Chrome on macOS, which is the least-blocked
                    // signature we've seen.
                    CURLOPT_USERAGENT      => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
                    CURLOPT_HTTPHEADER     => [
                        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
                        'Accept-Language: en-US,en;q=0.9',
                        'Accept-Encoding: gzip, deflate, br',
                        'Sec-Ch-Ua: "Not/A)Brand";v="8", "Chromium";v="126", "Google Chrome";v="126"',
                        'Sec-Ch-Ua-Mobile: ?0',
                        'Sec-Ch-Ua-Platform: "macOS"',
                        'Sec-Fetch-Dest: document',
                        'Sec-Fetch-Mode: navigate',
                        'Sec-Fetch-Site: none',
                        'Sec-Fetch-User: ?1',
                        'Upgrade-Insecure-Requests: 1',
                    ],
                    CURLOPT_ENCODING       => '', // auto-handle gzip/deflate
                ]);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $cerr = curl_error($ch);
                curl_close($ch);
                if ($resp !== false && $code >= 200 && $code < 400 && strlen((string)$resp) > 200) {
                    $html = (string)$resp;
                    $fetchErr = '';
                    break;
                }
                $attemptDiag[] = "attempt #" . ($attemptIdx + 1) . ": HTTP {$code}" . ($cerr ? " ({$cerr})" : '');
            }
            if ($html === '') {
                // Build a more actionable error. HTTP 0 + carrier blocks
                // are common enough that the operator should know it
                // means "carrier blocked us, not your fault."
                $diag = implode(' · ', $attemptDiag);
                $carrierName = ['ups' => 'UPS', 'fedex' => 'FedEx', 'dhl' => 'DHL', 'cosco' => 'Cosco', 'matson' => 'Matson'][$carrier] ?? $carrier;
                $fetchErr = "{$carrierName} blocked the lookup ({$diag}). Try opening the carrier'\''s site directly with the ↗ button.";
            }
        } else {
            $fetchErr = 'Server is missing curl; cannot fetch tracking page.';
        }
        if ($fetchErr !== '') {
            echo json_encode(['ok' => false, 'error' => $fetchErr]);
            break;
        }
        // Strip <script>/<style> + collapse whitespace before sending
        // to the LLM — those tags account for most of the page weight
        // and never contain status text.
        $clean = preg_replace('#<script[^>]*>.*?</script>#is', ' ', $html);
        $clean = preg_replace('#<style[^>]*>.*?</style>#is',   ' ', $clean);
        $clean = preg_replace('#\s+#', ' ', $clean);
        $clean = mb_substr($clean, 0, 80000);

        $carrierLabel = ['ups' => 'UPS', 'fedex' => 'FedEx', 'dhl' => 'DHL', 'cosco' => 'Cosco', 'matson' => 'Matson'][$carrier] ?? $carrier;
        $system = "You parse shipment-tracking page HTML and return ONLY valid JSON. No prose, no markdown, no code fences. " .
                  "Schema: {\"status\": string, \"location\": string, \"eta\": string, \"events\": [{\"time\": string, \"location\": string, \"description\": string}]}. " .
                  "status: one short phrase like 'In Transit', 'Out for Delivery', 'Delivered', 'Label Created', or 'Unknown' if the page doesn't reveal it. " .
                  "location: most recent known location ('Salt Lake City, UT' / 'Shanghai, CN'), or empty string. " .
                  "eta: ISO date or human phrase ('Jun 18' / '2026-06-18' / 'By end of day'), or empty string. " .
                  "events: up to 12 most-recent scan events, newest first. Each time can be human-readable ('Jun 17, 6:42 PM'). " .
                  "If the page is an interstitial / captcha / 'tracking number not found', return status: 'Unknown' with empty fields and a single event describing what you saw.";
        $userMsg = "Carrier: {$carrierLabel}\nTracking number: {$tn}\n\nHTML (cleaned, truncated):\n" . $clean;
        $r = ms_anthropic_send($system, $userMsg, 1600);
        if (!$r['ok']) {
            echo json_encode(['ok' => false, 'error' => $r['error'] ?? 'AI request failed']);
            break;
        }
        $text = trim((string)($r['text'] ?? ''));
        // Strip code-fence wrappers if Claude added them despite the
        // instruction.
        $text = preg_replace('#^```(?:json)?\s*#i', '', $text);
        $text = preg_replace('#\s*```$#', '', $text);
        $parsed = json_decode($text, true);
        if (!is_array($parsed)) {
            echo json_encode(['ok' => false, 'error' => 'AI returned non-JSON: ' . mb_substr($text, 0, 200)]);
            break;
        }
        // Normalize shape so the frontend can rely on every key being
        // present and the right type.
        $out = [
            'status'   => (string)($parsed['status']   ?? 'Unknown'),
            'location' => (string)($parsed['location'] ?? ''),
            'eta'      => (string)($parsed['eta']      ?? ''),
            'events'   => [],
            'fetchedAt' => date('c'),
            'carrier'   => $carrier,
            'trackingNumber' => $tn,
        ];
        if (isset($parsed['events']) && is_array($parsed['events'])) {
            foreach (array_slice($parsed['events'], 0, 12) as $ev) {
                if (!is_array($ev)) continue;
                $out['events'][] = [
                    'time'        => (string)($ev['time']        ?? ''),
                    'location'    => (string)($ev['location']    ?? ''),
                    'description' => (string)($ev['description'] ?? ''),
                ];
            }
        }
        echo json_encode(['ok' => true, 'data' => $out]);
        break;

    // ─── CRM ONBOARDING ────────────────────────────────────────────────
    //
    // Three-step flow:
    //   1. Operator clicks "Send Onboarding" on a CRM card →
    //      crm_send_onboarding mints a token + 6-digit PIN, stores
    //      the invite in app_state, emails the client a portal link
    //      ("MarketSculpt Client Onboarding") with the PIN, returns
    //      ok to the UI.
    //   2. Client visits the portal link → onboarding.php loads,
    //      asks for the PIN → submits to crm_validate_pin → on
    //      match, the form unlocks with the invite metadata.
    //   3. Client fills the form + (optionally) uploads TC721 →
    //      submits to crm_submit_onboarding → server auto-creates
    //      the client record + sends notification emails to
    //      office@ + parker@ + posts a Slack message → returns
    //      ok to the portal.

    case 'assistant_chat':
        // Claude-powered chat with tools. Runs the tool-use loop
        // server-side: sends the conversation to Claude, if the model
        // asks for a tool we execute it locally and loop, until the
        // model returns a plain-text answer. Returns
        // {ok, text, tools_used[]}.
        $msgs = $input['messages'] ?? [];
        if (!is_array($msgs) || empty($msgs)) {
            echo json_encode(['ok' => false, 'error' => 'messages array required']);
            break;
        }
        if (ANTHROPIC_API_KEY === '') {
            echo json_encode(['ok' => false, 'error' => 'AI is not configured. Add ANTHROPIC_API_KEY in api.local.php.']);
            break;
        }
        // Normalize to the Anthropic messages shape. Each item is
        // {role: 'user'|'assistant', content: string}.
        $anthMessages = [];
        foreach ($msgs as $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $text = trim((string)($m['content'] ?? ''));
            if ($text === '') continue;
            $anthMessages[] = ['role' => $role, 'content' => $text];
        }
        if (empty($anthMessages)) {
            echo json_encode(['ok' => false, 'error' => 'no non-empty messages']);
            break;
        }
        // System prompt — orients the model to MS-Workbook + the tools.
        $system = ms_assistant_system_prompt();
        $tools  = ms_assistant_tool_defs();
        // Tool-use loop: up to 6 rounds so a single request can'\''t spin
        // forever (each tool call = one round trip to the API).
        $toolsUsed = [];
        $finalText = '';
        for ($round = 0; $round < 6; $round++) {
            $r = ms_anthropic_call_with_tools($system, $anthMessages, $tools, 2048);
            if (!$r['ok']) {
                echo json_encode(['ok' => false, 'error' => $r['error'] ?? 'AI call failed', 'detail' => $r['detail'] ?? null]);
                break 2;
            }
            $resp = $r['response'];
            $stopReason = $resp['stop_reason'] ?? '';
            // Append the assistant'\''s response into the running message
            // history so a subsequent tool result can reference it.
            $assistantContent = $resp['content'] ?? [];
            $anthMessages[] = ['role' => 'assistant', 'content' => $assistantContent];
            if ($stopReason !== 'tool_use') {
                // Model returned a final text answer.
                foreach ($assistantContent as $block) {
                    if (($block['type'] ?? '') === 'text') $finalText .= $block['text'];
                }
                break;
            }
            // Execute each tool call the model asked for + queue results.
            $toolResults = [];
            foreach ($assistantContent as $block) {
                if (($block['type'] ?? '') !== 'tool_use') continue;
                $tName  = $block['name'] ?? '';
                $tInput = $block['input'] ?? [];
                $tId    = $block['id'] ?? '';
                $toolsUsed[] = $tName;
                $tResult = ms_assistant_execute_tool($tName, $tInput);
                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $tId,
                    'content' => is_string($tResult) ? $tResult : json_encode($tResult, JSON_UNESCAPED_SLASHES),
                ];
            }
            if (!empty($toolResults)) {
                $anthMessages[] = ['role' => 'user', 'content' => $toolResults];
            }
        }
        if ($finalText === '') {
            $finalText = 'I hit my tool-call limit before finishing. Try asking the question in smaller steps.';
        }
        echo json_encode([
            'ok'         => true,
            'text'       => $finalText,
            'tools_used' => array_values(array_unique($toolsUsed)),
        ]);
        break;

    case 'voice_order':
        // Hands-free spoken-order assistant. Same tool-use loop as
        // assistant_chat, but with the voice system prompt + the single
        // WRITE tool create_order_workbook (scoped here, never exposed to
        // the read-only assistant_chat). Returns {ok, text, tools_used, created}.
        $msgs = $input['messages'] ?? [];
        if (!is_array($msgs) || empty($msgs)) { echo json_encode(['ok' => false, 'error' => 'messages array required']); break; }
        if (ANTHROPIC_API_KEY === '') { echo json_encode(['ok' => false, 'error' => 'AI is not configured. Add ANTHROPIC_API_KEY in api.local.php.']); break; }
        $anthMessages = [];
        foreach ($msgs as $m) {
            $role = ($m['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $text = trim((string)($m['content'] ?? ''));
            if ($text === '') continue;
            $anthMessages[] = ['role' => $role, 'content' => $text];
        }
        // Anthropic requires the first message to be 'user' — drop any leading
        // assistant turns (our spoken greeting / earlier prompt).
        while (!empty($anthMessages) && $anthMessages[0]['role'] === 'assistant') { array_shift($anthMessages); }
        if (empty($anthMessages)) { echo json_encode(['ok' => false, 'error' => 'no user message yet']); break; }
        $system = ms_voice_order_system_prompt();
        $tools  = ms_voice_tool_defs();
        $toolsUsed = [];
        $finalText = '';
        $created   = null;
        for ($round = 0; $round < 6; $round++) {
            $r = ms_anthropic_call_with_tools($system, $anthMessages, $tools, 1024);
            if (!$r['ok']) { echo json_encode(['ok' => false, 'error' => $r['error'] ?? 'AI call failed', 'detail' => $r['detail'] ?? null]); break 2; }
            $resp = $r['response'];
            $stopReason = $resp['stop_reason'] ?? '';
            $assistantContent = $resp['content'] ?? [];
            $anthMessages[] = ['role' => 'assistant', 'content' => $assistantContent];
            if ($stopReason !== 'tool_use') {
                foreach ($assistantContent as $block) { if (($block['type'] ?? '') === 'text') $finalText .= $block['text']; }
                break;
            }
            $toolResults = [];
            foreach ($assistantContent as $block) {
                if (($block['type'] ?? '') !== 'tool_use') continue;
                $tName  = $block['name'] ?? '';
                $tInput = is_array($block['input'] ?? null) ? $block['input'] : [];
                $tId    = $block['id'] ?? '';
                $toolsUsed[] = $tName;
                $tResult = ms_voice_execute_tool($tName, $tInput);
                if (($tName === 'create_order_workbook' || $tName === 'update_order_workbook') && is_array($tResult) && !empty($tResult['success'])) {
                    $created = $tResult;
                }
                $toolResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => $tId,
                    'content' => is_string($tResult) ? $tResult : json_encode($tResult, JSON_UNESCAPED_SLASHES),
                ];
            }
            if (!empty($toolResults)) { $anthMessages[] = ['role' => 'user', 'content' => $toolResults]; }
        }
        if ($finalText === '') { $finalText = $created ? 'Saved as a draft in Client Quotes.' : 'Sorry, I lost the thread — can you say that again?'; }
        echo json_encode([
            'ok'         => true,
            'text'       => $finalText,
            'tools_used' => array_values(array_unique($toolsUsed)),
            'created'    => $created,
        ]);
        break;

    case 'crm_slack_test':
        // Diagnostic — reports everything we need to debug why
        // SLACK_WEBHOOK_URL might not be loaded, then fires a real
        // test message through server-side cURL so we know the
        // webhook works from this host.
        $url = defined('SLACK_WEBHOOK_URL') ? SLACK_WEBHOOK_URL : '';
        $configured = ($url !== '');
        $hostChars  = '';
        $tailChars  = '';
        if ($configured) {
            // First 35 + last 8 chars of the URL so the operator can
            // eyeball-verify which webhook is loaded without me ever
            // seeing the full secret in chat / logs.
            $hostChars = substr($url, 0, 35);  // "https://hooks.slack.com/services/T0..."
            $tailChars = '…' . substr($url, -8);
        }
        // Filesystem diagnostic: where does api.php live, and is
        // api.local.php sitting next to it? Lists every file in the
        // same directory so we can spot wrong-filename issues like
        // "api.local.php.txt" or "API.LOCAL.PHP" at a glance.
        $apiDir      = __DIR__;
        $localPath   = $apiDir . '/api.local.php';
        $localExists = file_exists($localPath);
        $localReadable = $localExists ? is_readable($localPath) : false;
        $localSize   = $localExists ? filesize($localPath) : 0;
        // Scan directory for any file matching api.local.* (case-
        // insensitive) so we can catch .txt extensions, casing issues,
        // typos like "api_local.php", etc.
        $similarFiles = [];
        if (is_dir($apiDir)) {
            foreach (scandir($apiDir) as $f) {
                if ($f === '.' || $f === '..') continue;
                if (stripos($f, 'api.local') !== false || stripos($f, 'api_local') !== false || stripos($f, 'apilocal') !== false) {
                    $similarFiles[] = $f;
                }
            }
        }
        // Env-var fallback path (in case the operator set it via
        // .htaccess SetEnv instead of api.local.php).
        $envSlackFromGet = getenv('SLACK_WEBHOOK_URL') ?: '';
        $envSlackFromSrv = $_SERVER['SLACK_WEBHOOK_URL'] ?? '';
        $slackStatus  = null;
        $slackErr     = null;
        $slackResp    = null;
        if ($configured && function_exists('curl_init')) {
            $body = json_encode([
                'text' => '🧪 *Slack webhook diagnostic from MS-Workbook* — if you see this, server-side Slack is working.',
            ]);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
            ]);
            $slackResp   = curl_exec($ch);
            $slackStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $slackErr    = curl_error($ch) ?: null;
            curl_close($ch);
        }
        echo json_encode([
            'success'       => true,
            'configured'    => $configured,
            'webhook_head'  => $hostChars,
            'webhook_tail'  => $tailChars,
            'slack_status'  => $slackStatus,
            'slack_response'=> is_string($slackResp) ? mb_substr($slackResp, 0, 200) : null,
            'curl_error'    => $slackErr,
            'curl_available'=> function_exists('curl_init'),
            // Filesystem diagnostic
            'api_dir'            => $apiDir,
            'expected_local'     => $localPath,
            'local_exists'       => $localExists,
            'local_readable'     => $localReadable,
            'local_size_bytes'   => $localSize,
            'similar_files_in_dir' => $similarFiles,
            // Env var fallback (in case operator used SetEnv)
            'env_slack_from_getenv' => $envSlackFromGet !== '',
            'env_slack_from_server' => $envSlackFromSrv !== '',
        ]);
        break;

    case 'crm_notify_assignment':
        // Posts a Slack DM directly to each newly-assigned operator
        // (one message per person, each in their own DM thread) so
        // notifications are personal, not channel noise. Called from
        // the frontend on every modal save that ADDS at least one
        // assignee.
        //
        // Per-person DM webhooks live in CRM_SLACK_USER_WEBHOOKS.
        // Anyone without a webhook in the map falls back to a shared
        // SLACK_WEBHOOK_URL channel post (with their name in bold)
        // so the notification still lands somewhere visible.
        $assignees = is_array($input['assignees'] ?? null) ? $input['assignees'] : [];
        $company   = trim((string)($input['company'] ?? ''));
        $contact   = trim((string)($input['contact'] ?? ''));
        $email     = trim((string)($input['email']   ?? ''));
        $column    = trim((string)($input['column']  ?? ''));
        $source    = trim((string)($input['source']  ?? ''));
        $notes     = trim((string)($input['notes']   ?? ''));
        if (empty($assignees) || $company === '') {
            echo json_encode(['ok' => false, 'error' => 'assignees + company required']);
            break;
        }
        $userWebhooks = is_array(CRM_SLACK_USER_WEBHOOKS) ? CRM_SLACK_USER_WEBHOOKS : [];
        if (empty($userWebhooks) && SLACK_WEBHOOK_URL === '') {
            echo json_encode(['ok' => true, 'skipped' => true, 'reason' => 'no_slack_configured']);
            break;
        }
        // Map column id → readable label so the message reads
        // naturally regardless of how the operator labeled the lane.
        $columnLabels = [
            'referrals'    => 'Referrals',
            'prospect_rfq' => 'Prospect RFQ',
            'warm'         => 'Warm',
            'hot'          => 'Hot',
            'onboard'      => 'Onboard',
            'backburner'   => 'Backburner',
        ];
        $columnLbl = $columnLabels[$column] ?? $column;
        // Body lines — only include fields that have content.
        $bodyLines = ["*" . $company . "*"];
        if ($contact !== '') $bodyLines[] = "Contact: " . $contact;
        if ($email   !== '') $bodyLines[] = "Email: "   . $email;
        if ($columnLbl !== '') $bodyLines[] = "Column: " . $columnLbl;
        if ($source  !== '') $bodyLines[] = "Source: "  . $source;
        if ($notes   !== '') {
            // Truncate notes to first 240 chars so the Slack message
            // stays scannable. Operator can open the card for the full
            // history.
            $shortNotes = mb_substr($notes, 0, 240);
            if (mb_strlen($notes) > 240) $shortNotes .= '…';
            $bodyLines[] = "_Notes:_\n" . $shortNotes;
        }
        $portalUrl = rtrim(PUBLIC_BASE_URL, '/') . '/index.php#/crm';
        $bodyLines[] = "<" . $portalUrl . "|Open in CRM →>";

        // Helper: POST a Slack body to a webhook URL. Returns
        // [ok, status, error, final_url]. Best-effort.
        // CURLOPT_FOLLOWLOCATION + CURLOPT_POSTREDIR=7 makes cURL
        // follow 30x redirects (Slack occasionally redirects when
        // URLs are off by a character; without follow we'd just see
        // the 302 and never reach the real endpoint). 7 = follow
        // 301/302/303 with the same POST method.
        $postToSlack = function ($url, $body) {
            if (!function_exists('curl_init') || !$url) return ['ok' => false, 'status' => 0, 'error' => 'curl_or_url_missing'];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_POSTREDIR      => 7, // 1+2+4 → keep POST on 301/302/303
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $err  = curl_error($ch) ?: null;
            curl_close($ch);
            return [
                'ok'        => $code >= 200 && $code < 300,
                'status'    => $code,
                'error'     => $err,
                'final_url' => $finalUrl !== $url ? $finalUrl : null,
                'response'  => is_string($resp) ? mb_substr($resp, 0, 200) : null,
            ];
        };

        // Send one DM per assignee with a personal greeting. People
        // without a personal webhook URL get queued for a shared-
        // channel fallback post below.
        $results       = [];
        $fallbackNames = [];
        foreach ($assignees as $name) {
            $personalUrl = $userWebhooks[$name] ?? null;
            if (!$personalUrl) {
                $fallbackNames[] = $name;
                $results[$name] = ['ok' => false, 'reason' => 'no_personal_webhook'];
                continue;
            }
            $personalBody = json_encode([
                'text' => 'New CRM assignment: ' . $company . ' (' . $columnLbl . ')',
                'blocks' => [
                    [ 'type' => 'header',  'text' => ['type' => 'plain_text', 'text' => '👋 New CRM Lead Assigned'] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => "Hey {$name} — you've been assigned a CRM lead:"] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => implode("\n", $bodyLines)] ],
                ],
            ]);
            $results[$name] = $postToSlack($personalUrl, $personalBody);
        }

        // Anyone without a personal DM webhook gets covered by a
        // single shared-channel post (if SLACK_WEBHOOK_URL is set)
        // so they're not silently dropped.
        $fallbackResult = null;
        if (!empty($fallbackNames) && SLACK_WEBHOOK_URL !== '') {
            $whoLine = implode(', ', array_map(fn($n) => '*' . $n . '*', $fallbackNames));
            $fallbackBody = json_encode([
                'text' => 'New CRM assignment: ' . $company . ' (' . $columnLbl . ')',
                'blocks' => [
                    [ 'type' => 'header',  'text' => ['type' => 'plain_text', 'text' => '👋 New CRM Lead Assigned'] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => "Hey {$whoLine} — you've been assigned a CRM lead (no personal DM webhook on file):"] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => implode("\n", $bodyLines)] ],
                ],
            ]);
            $fallbackResult = $postToSlack(SLACK_WEBHOOK_URL, $fallbackBody);
        }
        echo json_encode([
            'ok'             => true,
            'personal_sends' => $results,
            'fallback_sent'  => $fallbackResult,
            'fallback_names' => $fallbackNames,
        ]);
        break;

    case 'notify_card_assignment':
        // Slack-DM an operator who was just assigned to a pipeline / order /
        // shipment card. Per-person DM via CRM_SLACK_USER_WEBHOOKS (same map
        // the CRM board uses), shared-channel fallback via SLACK_WEBHOOK_URL.
        // Called from the frontend when an assignee is ADDED to a card.
        $assignees = is_array($input['assignees'] ?? null)
            ? $input['assignees']
            : (isset($input['assignee']) ? [$input['assignee']] : []);
        $assignees = array_values(array_filter(array_map(fn($n) => trim((string)$n), $assignees), fn($n) => $n !== ''));
        $title = trim((string)($input['title'] ?? ''));
        $kind  = trim((string)($input['kind']  ?? ''));   // order | shipment | workbook
        $stage = trim((string)($input['stage'] ?? ''));
        if (empty($assignees)) { echo json_encode(['ok' => false, 'error' => 'assignee required']); break; }
        $userWebhooks = is_array(CRM_SLACK_USER_WEBHOOKS) ? CRM_SLACK_USER_WEBHOOKS : [];
        if (empty($userWebhooks) && SLACK_WEBHOOK_URL === '') {
            echo json_encode(['ok' => true, 'skipped' => true, 'reason' => 'no_slack_configured']);
            break;
        }
        $kindLbl   = $kind !== '' ? $kind : 'card';
        $portalUrl = rtrim(PUBLIC_BASE_URL, '/') . '/index.php#/pipeline';
        $bodyLines = [];
        if ($title !== '') $bodyLines[] = '*' . $title . '*';
        if ($stage !== '') $bodyLines[] = 'Stage: ' . $stage;
        $bodyLines[] = '<' . $portalUrl . '|Open the pipeline →>';
        $postToSlack = function ($url, $body) {
            if (!function_exists('curl_init') || !$url) return ['ok' => false, 'status' => 0, 'error' => 'curl_or_url_missing'];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_POSTREDIR => 7,
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch) ?: null;
            curl_close($ch);
            return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'error' => $err];
        };
        $results = [];
        $fallbackNames = [];
        foreach ($assignees as $name) {
            $personalUrl = $userWebhooks[$name] ?? null;
            if (!$personalUrl) { $fallbackNames[] = $name; $results[$name] = ['ok' => false, 'reason' => 'no_personal_webhook']; continue; }
            $personalBody = json_encode([
                'text'   => "You've been assigned to " . ($title !== '' ? $title : ('a ' . $kindLbl)),
                'blocks' => [
                    ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => '📌 New Assignment']],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => "Hey {$name} — you've been assigned to this {$kindLbl}:"]],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $bodyLines)]],
                ],
            ]);
            $results[$name] = $postToSlack($personalUrl, $personalBody);
        }
        $fallbackResult = null;
        if (!empty($fallbackNames) && SLACK_WEBHOOK_URL !== '') {
            $whoLine = implode(', ', array_map(fn($n) => '*' . $n . '*', $fallbackNames));
            $fallbackBody = json_encode([
                'text'   => 'New assignment: ' . ($title !== '' ? $title : $kindLbl),
                'blocks' => [
                    ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => '📌 New Assignment']],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => "Hey {$whoLine} — you've been assigned to this {$kindLbl} (no personal DM webhook on file):"]],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => implode("\n", $bodyLines)]],
                ],
            ]);
            $fallbackResult = $postToSlack(SLACK_WEBHOOK_URL, $fallbackBody);
        }
        echo json_encode(['ok' => true, 'personal_sends' => $results, 'fallback_sent' => $fallbackResult, 'fallback_names' => $fallbackNames]);
        break;

    case 'crm_notify_column_move':
        // Posts a Slack DM to each currently-assigned operator on a
        // card whose column just changed. Same per-person DM webhook
        // routing as crm_notify_assignment, just a different message
        // shape ("Hey Parker — a card you're assigned to moved from
        // Warm to Hot").
        $assignees  = is_array($input['assignees'] ?? null) ? $input['assignees'] : [];
        $company    = trim((string)($input['company']     ?? ''));
        $contact    = trim((string)($input['contact']     ?? ''));
        $email      = trim((string)($input['email']       ?? ''));
        $source     = trim((string)($input['source']      ?? ''));
        $notes      = trim((string)($input['notes']       ?? ''));
        $fromCol    = trim((string)($input['from_column'] ?? ''));
        $toCol      = trim((string)($input['to_column']   ?? ''));
        if (empty($assignees) || $company === '' || $fromCol === '' || $toCol === '' || $fromCol === $toCol) {
            echo json_encode(['ok' => false, 'error' => 'assignees + company + from_column + to_column (different) required']);
            break;
        }
        $userWebhooks = is_array(CRM_SLACK_USER_WEBHOOKS) ? CRM_SLACK_USER_WEBHOOKS : [];
        if (empty($userWebhooks) && SLACK_WEBHOOK_URL === '') {
            echo json_encode(['ok' => true, 'skipped' => true, 'reason' => 'no_slack_configured']);
            break;
        }
        // Reusable column-id → label lookup (matches the frontend
        // CRM_COLUMNS list).
        $columnLabels = [
            'referrals'    => 'Referrals',
            'prospect_rfq' => 'Prospect RFQ',
            'warm'         => 'Warm',
            'hot'          => 'Hot',
            'onboard'      => 'Onboard',
            'backburner'   => 'Backburner',
        ];
        $fromLbl = $columnLabels[$fromCol] ?? $fromCol;
        $toLbl   = $columnLabels[$toCol]   ?? $toCol;
        // Pick an emoji that reflects the move direction. Pipeline
        // order matches CRM_COLUMNS: referrals → prospect_rfq →
        // warm → hot → onboard. Backburner sits outside that
        // sequence (parking lot). Forward = 📈, backward = 📉,
        // sideways / to-or-from backburner = 📋.
        $order = ['referrals', 'prospect_rfq', 'warm', 'hot', 'onboard'];
        $fromIdx = array_search($fromCol, $order, true);
        $toIdx   = array_search($toCol,   $order, true);
        $emoji = '📋';
        if ($fromIdx !== false && $toIdx !== false) {
            if ($toIdx > $fromIdx) $emoji = '📈';
            else                   $emoji = '📉';
        }
        $bodyLines = ["*" . $company . "*"];
        $bodyLines[] = "Moved: *" . $fromLbl . "* → *" . $toLbl . "*";
        if ($contact !== '') $bodyLines[] = "Contact: " . $contact;
        if ($email   !== '') $bodyLines[] = "Email: "   . $email;
        if ($source  !== '') $bodyLines[] = "Source: "  . $source;
        if ($notes   !== '') {
            $shortNotes = mb_substr($notes, 0, 200);
            if (mb_strlen($notes) > 200) $shortNotes .= '…';
            $bodyLines[] = "_Notes:_ " . $shortNotes;
        }
        $portalUrl = rtrim(PUBLIC_BASE_URL, '/') . '/index.php#/crm';
        $bodyLines[] = "<" . $portalUrl . "|Open in CRM →>";

        // Reuse the same postToSlack helper shape from
        // crm_notify_assignment.
        $postToSlack = function ($url, $body) {
            if (!function_exists('curl_init') || !$url) return ['ok' => false, 'status' => 0, 'error' => 'curl_or_url_missing'];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 3,
                CURLOPT_POSTREDIR      => 7,
            ]);
            $resp = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch) ?: null;
            curl_close($ch);
            return ['ok' => $code >= 200 && $code < 300, 'status' => $code, 'error' => $err, 'response' => is_string($resp) ? mb_substr($resp, 0, 200) : null];
        };
        $results       = [];
        $fallbackNames = [];
        foreach ($assignees as $name) {
            $personalUrl = $userWebhooks[$name] ?? null;
            if (!$personalUrl) { $fallbackNames[] = $name; $results[$name] = ['ok' => false, 'reason' => 'no_personal_webhook']; continue; }
            $body = json_encode([
                'text' => 'CRM card moved: ' . $company . ' (' . $fromLbl . ' → ' . $toLbl . ')',
                'blocks' => [
                    [ 'type' => 'header',  'text' => ['type' => 'plain_text', 'text' => $emoji . ' CRM Card Moved'] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => "Hey {$name} — a card you're assigned to moved:"] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => implode("\n", $bodyLines)] ],
                ],
            ]);
            $results[$name] = $postToSlack($personalUrl, $body);
        }
        $fallbackResult = null;
        if (!empty($fallbackNames) && SLACK_WEBHOOK_URL !== '') {
            $whoLine = implode(', ', array_map(fn($n) => '*' . $n . '*', $fallbackNames));
            $body = json_encode([
                'text' => 'CRM card moved: ' . $company . ' (' . $fromLbl . ' → ' . $toLbl . ')',
                'blocks' => [
                    [ 'type' => 'header',  'text' => ['type' => 'plain_text', 'text' => $emoji . ' CRM Card Moved'] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => "Hey {$whoLine} — a card you're assigned to moved (no personal DM webhook on file):"] ],
                    [ 'type' => 'section', 'text' => ['type' => 'mrkdwn',     'text' => implode("\n", $bodyLines)] ],
                ],
            ]);
            $fallbackResult = $postToSlack(SLACK_WEBHOOK_URL, $body);
        }
        echo json_encode([
            'ok'             => true,
            'personal_sends' => $results,
            'fallback_sent'  => $fallbackResult,
            'fallback_names' => $fallbackNames,
        ]);
        break;

    case 'crm_send_onboarding':
        $cardId  = trim((string)($input['card_id']  ?? ''));
        $company = trim((string)($input['company']  ?? ''));
        $email   = trim((string)($input['email']    ?? ''));
        $contact = trim((string)($input['contact']  ?? ''));
        if ($cardId === '' || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['ok' => false, 'error' => 'card_id + a valid email are required']);
            break;
        }
        // Token = 32 hex chars (16 random bytes), PIN = 6 digits
        try { $token = bin2hex(random_bytes(16)); } catch (Exception $e) { $token = md5(uniqid('', true) . $email); }
        try { $pin = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT); } catch (Exception $e) { $pin = str_pad((string)mt_rand(0, 999999), 6, '0', STR_PAD_LEFT); }
        $now = date('c');
        $expiresAt = date('c', strtotime('+30 days'));
        $invite = [
            'token'     => $token,
            'pin'       => $pin,
            'cardId'    => $cardId,
            'company'   => $company,
            'email'     => $email,
            'contact'   => $contact,
            'createdAt' => $now,
            'expiresAt' => $expiresAt,
            'status'    => 'pending',
            'submittedData' => null,
            'submittedAt'   => null,
        ];
        $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES (?, ?)
                       ON DUPLICATE KEY UPDATE value_json = VALUES(value_json)")
            ->execute(['crm_onboarding_invite_' . $token, json_encode($invite)]);
        // Email the client. Best-effort: even if SMTP fails we still
        // return the token + pin so the operator can copy them to the
        // client out-of-band.
        $portalUrl = rtrim(PUBLIC_BASE_URL, '/') . '/onboarding.php?token=' . urlencode($token);
        $greeting  = $contact !== '' ? 'Hi ' . htmlspecialchars($contact, ENT_QUOTES, 'UTF-8') . ',' : 'Hello,';
        $companyHtml = $company !== '' ? '<strong>' . htmlspecialchars($company, ENT_QUOTES, 'UTF-8') . '</strong>' : 'your company';
        $html = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif; max-width:560px; margin:0 auto; padding:24px;">'
              . '<div style="border-left:4px solid #E8751A; padding:0 0 0 14px; margin-bottom:24px;">'
              . '<div style="font-size:22px; font-weight:800; color:#1a1d2e;">Market Sculpt</div>'
              . '<div style="font-size:13px; color:#6b7280; margin-top:2px;">Client Onboarding</div>'
              . '</div>'
              . '<p style="font-size:15px; color:#1a1d2e; line-height:1.5;">' . $greeting . '</p>'
              . '<p style="font-size:14px; color:#1a1d2e; line-height:1.6;">'
              . 'We\'re excited to get ' . $companyHtml . ' set up as a MarketSculpt client. '
              . 'To finish onboarding, please complete the short form at the secure link below. '
              . 'It takes about 5 minutes and you can upload your TC721 (or fill it out inline) if applicable.'
              . '</p>'
              . '<div style="text-align:center; margin:28px 0;">'
              . '<a href="' . htmlspecialchars($portalUrl, ENT_QUOTES, 'UTF-8') . '" style="display:inline-block; padding:14px 28px; border-radius:8px; background:#4f46e5; color:#fff; text-decoration:none; font-weight:700; font-size:15px;">Start Onboarding →</a>'
              . '</div>'
              . '<div style="background:#f3f4f6; border:1px solid #e5e7eb; border-radius:8px; padding:16px; margin:20px 0;">'
              . '<div style="font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:#6b7280;">Your Security PIN</div>'
              . '<div style="font-size:32px; font-weight:800; color:#1a1d2e; font-family:SF Mono,Consolas,monospace; letter-spacing:0.15em; margin-top:6px;">' . $pin . '</div>'
              . '<div style="font-size:11px; color:#6b7280; margin-top:6px;">You\'ll be asked for this PIN when the portal loads. Treat it like a password — don\'t share it.</div>'
              . '</div>'
              . '<p style="font-size:12px; color:#6b7280; line-height:1.5;">'
              . 'This link is unique to ' . $companyHtml . ' and expires on '
              . htmlspecialchars(date('M j, Y', strtotime($expiresAt)), ENT_QUOTES, 'UTF-8')
              . '. If you didn\'t expect this email, please ignore it or reply to let us know.'
              . '</p>'
              . '<p style="font-size:13px; color:#1a1d2e; margin-top:24px;">Thanks,<br/>The MarketSculpt Team</p>'
              . '</div>';
        $mailResult = ms_smtp_send([$email], 'MarketSculpt Onboarding — Security PIN inside', $html);
        echo json_encode([
            'ok'        => true,
            'token'     => $token,
            'pin'       => $pin,
            'portalUrl' => $portalUrl,
            'expiresAt' => $expiresAt,
            'emailSent' => !empty($mailResult['ok']),
            'emailError'=> $mailResult['ok'] ? null : ($mailResult['error'] ?? 'unknown'),
        ]);
        break;

    case 'crm_validate_pin':
        $token = trim((string)($input['token'] ?? ''));
        $pin   = trim((string)($input['pin']   ?? ''));
        if ($token === '' || $pin === '') {
            echo json_encode(['ok' => false, 'error' => 'token + pin required']);
            break;
        }
        $row = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
        $row->execute(['crm_onboarding_invite_' . $token]);
        $raw = $row->fetchColumn();
        if (!$raw) {
            echo json_encode(['ok' => false, 'error' => 'Invite not found or expired.']);
            break;
        }
        $invite = json_decode($raw, true);
        if (!is_array($invite)) {
            echo json_encode(['ok' => false, 'error' => 'Invite data corrupted.']);
            break;
        }
        if (!empty($invite['expiresAt']) && strtotime($invite['expiresAt']) < time()) {
            echo json_encode(['ok' => false, 'error' => 'This invite has expired. Please ask MarketSculpt for a fresh link.']);
            break;
        }
        if (($invite['status'] ?? '') === 'submitted') {
            echo json_encode(['ok' => false, 'error' => 'This onboarding form has already been submitted. Contact MarketSculpt if you need to update info.']);
            break;
        }
        if (!hash_equals((string)($invite['pin'] ?? ''), $pin)) {
            echo json_encode(['ok' => false, 'error' => 'PIN does not match. Check the email we sent for the correct 6-digit code.']);
            break;
        }
        // Return safe-to-display invite fields (omit pin from response).
        echo json_encode([
            'ok'      => true,
            'company' => (string)($invite['company'] ?? ''),
            'contact' => (string)($invite['contact'] ?? ''),
            'email'   => (string)($invite['email']   ?? ''),
            'expiresAt' => (string)($invite['expiresAt'] ?? ''),
        ]);
        break;

    case 'crm_submit_onboarding':
        $token = trim((string)($input['token'] ?? ''));
        $pin   = trim((string)($input['pin']   ?? ''));
        $form  = is_array($input['form'] ?? null) ? $input['form'] : null;
        if ($token === '' || $pin === '' || !$form) {
            echo json_encode(['ok' => false, 'error' => 'token, pin, and form required']);
            break;
        }
        $row = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
        $row->execute(['crm_onboarding_invite_' . $token]);
        $raw = $row->fetchColumn();
        if (!$raw) {
            echo json_encode(['ok' => false, 'error' => 'Invite not found.']);
            break;
        }
        $invite = json_decode($raw, true);
        if (!is_array($invite) || !hash_equals((string)($invite['pin'] ?? ''), $pin)) {
            echo json_encode(['ok' => false, 'error' => 'PIN mismatch or invalid invite.']);
            break;
        }
        if (($invite['status'] ?? '') === 'submitted') {
            echo json_encode(['ok' => false, 'error' => 'This form has already been submitted.']);
            break;
        }
        $legalName = trim((string)($form['legal_name'] ?? $invite['company'] ?? ''));
        if ($legalName === '') {
            echo json_encode(['ok' => false, 'error' => 'Legal business name is required.']);
            break;
        }
        // Auto-create the client record. If a client with this name
        // already exists, we update its detail instead of inserting a
        // duplicate.
        $clientId = null;
        $existing = $pdo->prepare("SELECT id FROM clients WHERE name = ? AND deleted_at IS NULL");
        $existing->execute([$legalName]);
        $existingId = $existing->fetchColumn();
        if ($existingId) {
            $clientId = (int)$existingId;
        } else {
            try {
                $pdo->prepare("INSERT INTO clients (name) VALUES (?)")->execute([$legalName]);
                $clientId = (int)$pdo->lastInsertId();
            } catch (PDOException $e) {
                echo json_encode(['ok' => false, 'error' => 'Could not create client: ' . $e->getMessage()]);
                break;
            }
        }
        // Map onboarding form fields → save_client_detail columns.
        $update = [];
        $params = [];
        $cmap = [
            'email'             => $form['email']             ?? '',
            'phone'             => $form['phone']             ?? '',
            'primary_contact'   => $form['contact_name']      ?? '',
            'billing_address'   => $form['billing_address']   ?? '',
            'shipping_address'  => $form['shipping_address']  ?? '',
            // Notes field becomes the catch-all for every captured
            // attribute that doesn't have its own clients column.
            // Includes DBA, year established, contact title, the
            // detailed TC721 fields (when inline), business + payment
            // metadata. Built piece-by-piece via a closure so empty
            // fields drop cleanly.
            'notes'             => (function () use ($form) {
                $bits = [];
                if (!empty($form['notes']))                $bits[] = trim((string)$form['notes']);
                if (!empty($form['dba']))                  $bits[] = 'DBA: ' . $form['dba'];
                if (!empty($form['business_type']))        $bits[] = 'Business type: ' . $form['business_type'];
                if (!empty($form['ein']))                  $bits[] = 'EIN: ' . $form['ein'];
                if (!empty($form['year_established']))     $bits[] = 'Year established: ' . $form['year_established'];
                if (!empty($form['contact_title']))        $bits[] = 'Title: ' . $form['contact_title'];
                if (!empty($form['payment_method']))       $bits[] = 'Preferred payment: ' . $form['payment_method'];
                if (!empty($form['net_terms']))            $bits[] = 'Net terms requested: ' . $form['net_terms'];
                $tc = $form['tc721_status'] ?? '';
                if ($tc === 'upload')          $bits[] = 'TC721: uploaded (file pending Phase 3 storage)';
                else if ($tc === 'not_applicable') $bits[] = 'TC721: not applicable';
                else if ($tc === 'inline') {
                    $tcBits = ['TC721 (inline)'];
                    if (!empty($form['tc721_license']))     $tcBits[] = '  License: '     . $form['tc721_license'];
                    if (!empty($form['tc721_state']))       $tcBits[] = '  State: '       . $form['tc721_state'];
                    if (!empty($form['tc721_type']))        $tcBits[] = '  Reseller: '    . $form['tc721_type'];
                    if (!empty($form['tc721_description'])) $tcBits[] = '  Description: ' . $form['tc721_description'];
                    $bits[] = implode("\n", $tcBits);
                }
                return implode("\n", $bits);
            })(),
        ];
        foreach ($cmap as $col => $val) {
            $val = trim((string)$val);
            if ($val === '') continue;
            $update[] = "$col = ?";
            $params[] = $val;
        }
        if (!empty($update)) {
            $params[] = $clientId;
            $pdo->prepare("UPDATE clients SET " . implode(', ', $update) . " WHERE id = ?")->execute($params);
        }
        // Mark invite as submitted + stash the full form for audit.
        $invite['status']        = 'submitted';
        $invite['submittedData'] = $form;
        $invite['submittedAt']   = date('c');
        $invite['clientId']      = $clientId;
        $pdo->prepare("UPDATE app_state SET value_json = ? WHERE key_name = ?")
            ->execute([json_encode($invite), 'crm_onboarding_invite_' . $token]);
        // Notification emails to office@ + parker@ — surface every
        // field the client filled out so the team has the full
        // picture without having to dig into the client record.
        // TC721 row dynamically expands to show the actual exemption
        // fields (license / state / type / description) when the
        // client picked the inline path.
        $rows = [];
        $rows[] = ['Legal Name',          $legalName];
        if (!empty($form['dba']))               $rows[] = ['DBA',             $form['dba']];
        if (!empty($form['business_type']))     $rows[] = ['Business type',   $form['business_type']];
        if (!empty($form['ein']))               $rows[] = ['EIN',             $form['ein']];
        if (!empty($form['year_established']))  $rows[] = ['Established',     $form['year_established']];
        if (!empty($form['contact_name']))      $rows[] = ['Primary Contact', $form['contact_name']];
        if (!empty($form['contact_title']))     $rows[] = ['Title',           $form['contact_title']];
        if (!empty($form['email']))             $rows[] = ['Email',           $form['email']];
        if (!empty($form['phone']))             $rows[] = ['Phone',           $form['phone']];
        if (!empty($form['billing_address']))   $rows[] = ['Billing address', $form['billing_address']];
        if (!empty($form['shipping_address']))  $rows[] = ['Shipping addr.',  $form['shipping_address']];
        if (!empty($form['payment_method']))    $rows[] = ['Payment method',  $form['payment_method']];
        if (!empty($form['net_terms']))         $rows[] = ['Net terms',       $form['net_terms']];
        // TC721: expand the inline path to show the actual exemption
        // fields the client filled in. Keep the simple summary when
        // they picked Upload or Not Applicable.
        $tcStatus = $form['tc721_status'] ?? '';
        if ($tcStatus === 'inline') {
            $tcLines = ['Inline (filled out below)'];
            if (!empty($form['tc721_license']))     $tcLines[] = 'License #: '   . $form['tc721_license'];
            if (!empty($form['tc721_state']))       $tcLines[] = 'State: '       . $form['tc721_state'];
            if (!empty($form['tc721_type']))        $tcLines[] = 'Reseller: '    . $form['tc721_type'];
            if (!empty($form['tc721_description'])) $tcLines[] = 'Description: ' . $form['tc721_description'];
            $rows[] = ['TC721', implode("\n", $tcLines)];
        } else if ($tcStatus === 'upload') {
            $rows[] = ['TC721', 'Uploaded (file storage in Phase 3)'];
        } else if ($tcStatus === 'not_applicable') {
            $rows[] = ['TC721', 'Not applicable / not a Utah reseller'];
        } else if ($tcStatus !== '') {
            $rows[] = ['TC721', $tcStatus];
        }
        if (!empty($form['notes']))             $rows[] = ['Notes',           $form['notes']];
        $rowsHtml = implode('', array_map(function ($r) {
            return '<tr><td style="padding:6px 12px 6px 0; vertical-align:top; color:#6b7280; font-size:12px; white-space:nowrap;"><strong>' . htmlspecialchars($r[0]) . '</strong></td>'
                 . '<td style="padding:6px 0; vertical-align:top; color:#1a1d2e; font-size:13px;">' . nl2br(htmlspecialchars($r[1])) . '</td></tr>';
        }, $rows));
        $notifyHtml = '<div style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Helvetica,Arial,sans-serif; max-width:560px; margin:0 auto; padding:20px;">'
                    . '<div style="border-left:4px solid #16a34a; padding:0 0 0 14px; margin-bottom:18px;">'
                    . '<div style="font-size:18px; font-weight:800; color:#1a1d2e;">New Client Onboarded</div>'
                    . '<div style="font-size:12px; color:#6b7280; margin-top:2px;">' . htmlspecialchars($legalName) . ' just finished the onboarding form.</div>'
                    . '</div>'
                    . '<table style="width:100%; border-collapse:collapse;">' . $rowsHtml . '</table>'
                    . '<div style="margin-top:20px; padding-top:14px; border-top:1px solid #e5e7eb; font-size:12px; color:#6b7280;">'
                    . 'Client record auto-created (id ' . $clientId . '). They\'ll show up under <strong>Clients</strong> in the left nav with these details pre-filled.'
                    . '</div>'
                    . '</div>';
        $internalRecipients = ['office@marketsculpt.com', 'parker@marketsculpt.com'];
        $mailResult = ms_smtp_send($internalRecipients, 'New Client Onboarded — ' . $legalName, $notifyHtml);
        // Slack notification (best-effort, only if webhook is configured)
        $slackSent = false;
        $slackErr  = null;
        if (SLACK_WEBHOOK_URL !== '') {
            $slackText = "*New client onboarded*: *" . $legalName . "*"
                       . (!empty($form['contact_name']) ? " · " . $form['contact_name'] : '')
                       . (!empty($form['email']) ? " · " . $form['email'] : '');
            // Build the Slack body line-by-line so empty fields drop
            // cleanly + the TC721 block expands when the client picked
            // the inline option.
            $slackLines = ["*" . $legalName . "*"];
            if (!empty($form['dba']))               $slackLines[] = "DBA: "      . $form['dba'];
            if (!empty($form['business_type']))     $slackLines[] = "Type: "     . $form['business_type'];
            if (!empty($form['ein']))               $slackLines[] = "EIN: "      . $form['ein'];
            if (!empty($form['contact_name']))      $slackLines[] = "Contact: "  . $form['contact_name']
                                                                  . (!empty($form['contact_title']) ? ' (' . $form['contact_title'] . ')' : '');
            if (!empty($form['email']))             $slackLines[] = "Email: "    . $form['email'];
            if (!empty($form['phone']))             $slackLines[] = "Phone: "    . $form['phone'];
            if (!empty($form['payment_method']))    $slackLines[] = "Payment: "  . $form['payment_method']
                                                                  . (!empty($form['net_terms']) ? ' / ' . $form['net_terms'] : '');
            $tcStatus = $form['tc721_status'] ?? '';
            if ($tcStatus === 'inline') {
                $tcSummary = 'TC721 inline';
                if (!empty($form['tc721_license'])) $tcSummary .= ' · license ' . $form['tc721_license'];
                if (!empty($form['tc721_state']))   $tcSummary .= ' (' . $form['tc721_state'] . ')';
                if (!empty($form['tc721_type']))    $tcSummary .= ' · ' . $form['tc721_type'];
                $slackLines[] = $tcSummary;
            } else if ($tcStatus === 'upload') {
                $slackLines[] = "TC721: uploaded";
            } else if ($tcStatus === 'not_applicable') {
                $slackLines[] = "TC721: n/a";
            }
            $slackLines[] = "_Client record auto-created (id " . $clientId . ")._";
            $slackBody = json_encode([
                'text' => $slackText,
                'blocks' => [
                    [
                        'type' => 'header',
                        'text' => ['type' => 'plain_text', 'text' => '🎉 New Client Onboarded']
                    ],
                    [
                        'type' => 'section',
                        'text' => [
                            'type' => 'mrkdwn',
                            'text' => implode("\n", $slackLines),
                        ]
                    ]
                ]
            ]);
            if (function_exists('curl_init')) {
                $ch = curl_init(SLACK_WEBHOOK_URL);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $slackBody,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT => 8,
                ]);
                $resp = curl_exec($ch);
                $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $slackErr = curl_error($ch) ?: null;
                curl_close($ch);
                $slackSent = ($code >= 200 && $code < 300);
            }
        }
        echo json_encode([
            'ok'         => true,
            'clientId'   => $clientId,
            'emailSent'  => !empty($mailResult['ok']),
            'slackSent'  => $slackSent,
            'slackError' => $slackErr,
        ]);
        break;

    case 'upload_client_logo':
        // Per-client brand logo upload. Four variants are supported via the
        // `slot` field: primary | primaryBw | secondary | secondaryBw. Each
        // slot's URL is kept in the clients.logo_variants JSON blob; the
        // PRIMARY slot is also mirrored onto clients.logo_url so every avatar
        // surface (sidebar, search, card) keeps picking it up via the same
        // getClientLogo() helper — nothing about the avatar changes.
        if (empty($_FILES['file']) || empty($_POST['client_id'])) {
            echo json_encode(['success' => false, 'error' => 'file and client_id required']);
            break;
        }
        $cid  = intval($_POST['client_id']);
        $slot = $_POST['slot'] ?? 'primary';
        $validSlots = ['primary','primaryBw','secondary','secondaryBw'];
        if (!in_array($slot, $validSlots, true)) $slot = 'primary';
        $file = $_FILES['file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg','jpeg','png','gif','webp','svg','pdf'];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => 'Logo must be SVG, PNG, JPG, GIF, WEBP or PDF']);
            break;
        }
        if ($file['size'] > 10 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'Logo too large (max 10MB)']);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/clients/' . $cid . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = 'logo_' . $slot . '_' . uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        if (!move_uploaded_file($file['tmp_name'], $filepath)) {
            echo json_encode(['success' => false, 'error' => 'Upload failed']);
            break;
        }
        $url = 'uploads/clients/' . $cid . '/' . $filename;
        // Load the current state so we merge into (not clobber) the other
        // slots, and can delete the file that previously held THIS slot.
        $curLogoUrl = null; $variants = [];
        try {
            $cur = $pdo->prepare("SELECT logo_url, logo_variants FROM clients WHERE id = ?");
            $cur->execute([$cid]);
            $crow = $cur->fetch();
            if ($crow) {
                $curLogoUrl = $crow['logo_url'] ?? null;
                if (!empty($crow['logo_variants'])) {
                    $dec = json_decode($crow['logo_variants'], true);
                    if (is_array($dec)) $variants = $dec;
                }
            }
        } catch (PDOException $e) {
            // logo_variants column missing (pre-migration) — fall back below.
            try { $o = $pdo->prepare("SELECT logo_url FROM clients WHERE id = ?"); $o->execute([$cid]); $curLogoUrl = $o->fetchColumn() ?: null; } catch (PDOException $e2) {}
        }
        // Seed the primary slot from the legacy single logo so uploading a
        // secondary/B&W never drops an existing primary.
        if (empty($variants['primary']) && $curLogoUrl) $variants['primary'] = $curLogoUrl;
        // Remove the file that previously occupied this slot (avoid orphans).
        $base = realpath(__DIR__ . '/uploads/clients/');
        if (!empty($variants[$slot])) {
            $oldPath = __DIR__ . '/' . $variants[$slot];
            $rp = file_exists($oldPath) ? realpath($oldPath) : false;
            if ($rp && $base && strpos($rp, $base) === 0) @unlink($oldPath);
        }
        $variants[$slot] = $url;
        $logoUrl = !empty($variants['primary']) ? $variants['primary'] : $curLogoUrl;
        try {
            $pdo->prepare("UPDATE clients SET logo_url = ?, logo_variants = ? WHERE id = ?")
                ->execute([$logoUrl, json_encode($variants), $cid]);
        } catch (PDOException $e) {
            $pdo->prepare("UPDATE clients SET logo_url = ? WHERE id = ?")->execute([$logoUrl, $cid]);
        }
        echo json_encode(['success' => true, 'url' => $url, 'slot' => $slot, 'variants' => $variants]);
        break;

    case 'delete_client_logo':
        if (empty($input['client_id'])) {
            echo json_encode(['success' => false, 'error' => 'client_id required']);
            break;
        }
        $cid  = intval($input['client_id']);
        $slot = $input['slot'] ?? 'primary';
        $validSlots = ['primary','primaryBw','secondary','secondaryBw'];
        if (!in_array($slot, $validSlots, true)) $slot = 'primary';
        $curLogoUrl = null; $variants = [];
        try {
            $cur = $pdo->prepare("SELECT logo_url, logo_variants FROM clients WHERE id = ?");
            $cur->execute([$cid]);
            $crow = $cur->fetch();
            if ($crow) {
                $curLogoUrl = $crow['logo_url'] ?? null;
                if (!empty($crow['logo_variants'])) {
                    $dec = json_decode($crow['logo_variants'], true);
                    if (is_array($dec)) $variants = $dec;
                }
            }
        } catch (PDOException $e) {
            try { $o = $pdo->prepare("SELECT logo_url FROM clients WHERE id = ?"); $o->execute([$cid]); $curLogoUrl = $o->fetchColumn() ?: null; } catch (PDOException $e2) {}
        }
        if (empty($variants['primary']) && $curLogoUrl) $variants['primary'] = $curLogoUrl;
        $base = realpath(__DIR__ . '/uploads/clients/');
        if (!empty($variants[$slot])) {
            $oldPath = __DIR__ . '/' . $variants[$slot];
            $rp = file_exists($oldPath) ? realpath($oldPath) : false;
            if ($rp && $base && strpos($rp, $base) === 0) @unlink($oldPath);
        }
        unset($variants[$slot]);
        $logoUrl = !empty($variants['primary']) ? $variants['primary'] : null;
        try {
            $pdo->prepare("UPDATE clients SET logo_url = ?, logo_variants = ? WHERE id = ?")
                ->execute([$logoUrl, json_encode($variants), $cid]);
        } catch (PDOException $e) {
            $pdo->prepare("UPDATE clients SET logo_url = ? WHERE id = ?")->execute([$logoUrl, $cid]);
        }
        echo json_encode(['success' => true, 'slot' => $slot, 'variants' => $variants]);
        break;

    case 'upload_art_file':
        // Art-tab uploads — broad allowlist covering the formats a
        // designer hands over: Adobe (ai/psd/eps/indd), images,
        // PDF, CAD (dwg/dxf/step/stp/iges/igs/stl/obj/3mf/etc.),
        // video, common docs, archives. Same upload directory as
        // upload_image so existing artImages URLs keep resolving.
        // Returns originalName so the frontend can show a friendlier
        // label than the random uniqid filename.
        if (empty($_FILES['file']) || empty($_POST['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'file and workbook_id required']);
            break;
        }
        $wbId = intval($_POST['workbook_id']);
        $file = $_FILES['file'];
        $origName = isset($file['name']) ? $file['name'] : '';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowed = [
            // Images
            'jpg','jpeg','png','gif','webp','svg','bmp','tiff','tif','heic','heif','avif',
            // Adobe + design
            'ai','psd','eps','indd','sketch','xd','fig',
            // PDF / docs
            'pdf','doc','docx','txt','rtf','csv','xlsx','xls','ppt','pptx',
            // CAD
            'dwg','dxf','step','stp','iges','igs','stl','obj','3mf','sat','ipt','iam','prt','sldprt','sldasm','dgn','x_t','x_b','f3d',
            // Video
            'mp4','mov','webm','avi','mkv','m4v','qt','mpg','mpeg','wmv','flv','3gp',
            // Archives
            'zip','rar','7z','tar','gz',
        ];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => "Unsupported file type: .{$ext}"]);
            break;
        }
        // 500MB ceiling — high-res production art, layered Adobe files and
        // large CAD source run big; matches the 500MB video cap.
        if ($file['size'] > 500 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'File too large (max 500MB)']);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/' . $wbId . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            $url = 'uploads/' . $wbId . '/' . $filename;
            echo json_encode(['success' => true, 'url' => $url, 'filename' => $filename, 'originalName' => $origName]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Upload failed']);
        }
        break;

    case 'upload_order_invoice':
        // Finalized client invoice uploaded by accounting (Kylie) from the
        // order Accounting modal. Stored per-order under uploads/invoices/.
        // The frontend records the returned url on the order so the
        // Accounting button can show a green check once one exists.
        if (empty($_FILES['file']) || !isset($_POST['order_id']) || $_POST['order_id'] === '') {
            echo json_encode(['success' => false, 'error' => 'file and order_id required']);
            break;
        }
        $orderId = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$_POST['order_id']);
        if ($orderId === '') { echo json_encode(['success' => false, 'error' => 'bad order_id']); break; }
        $file = $_FILES['file'];
        $origName = isset($file['name']) ? $file['name'] : '';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowed = ['pdf','png','jpg','jpeg','webp','gif','heic','heif','doc','docx','xls','xlsx','csv','txt','rtf'];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => "Unsupported file type: .{$ext}"]);
            break;
        }
        if ($file['size'] > 100 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'File too large (max 100MB)']);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/invoices/' . $orderId . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            $url = 'uploads/invoices/' . $orderId . '/' . $filename;
            echo json_encode(['success' => true, 'url' => $url, 'filename' => $filename, 'originalName' => $origName]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Upload failed']);
        }
        break;

    case 'upload_art_chunk': {
        // One piece of a chunked art upload. The host caps a single request
        // body at ~256MB (LiteSpeed), so the frontend slices big files into
        // ~32MB chunks and sends them here; finalize_art_upload reassembles.
        // Each part is staged under uploads/.chunks/{uploadId}/{index}.part.
        $uploadId = (string)($_POST['upload_id'] ?? '');
        $wbId     = intval($_POST['workbook_id'] ?? 0);
        $index    = intval($_POST['chunk_index'] ?? -1);
        $total    = intval($_POST['total_chunks'] ?? 0);
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uploadId) || $wbId <= 0 || $total <= 0 || $index < 0 || $index >= $total) {
            echo json_encode(['success' => false, 'error' => 'Bad chunk parameters']);
            break;
        }
        if (empty($_FILES['chunk']) || !is_uploaded_file($_FILES['chunk']['tmp_name'])) {
            echo json_encode(['success' => false, 'error' => 'No chunk received']);
            break;
        }
        // Each chunk is tiny by design; reject anything near the host wall.
        if (($_FILES['chunk']['size'] ?? 0) > 64 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'Chunk too large']);
            break;
        }
        $chunkDir = __DIR__ . '/uploads/.chunks/' . $uploadId . '/';
        if (!is_dir($chunkDir) && !@mkdir($chunkDir, 0755, true) && !is_dir($chunkDir)) {
            echo json_encode(['success' => false, 'error' => 'Cannot stage chunk']);
            break;
        }
        if (!move_uploaded_file($_FILES['chunk']['tmp_name'], $chunkDir . $index . '.part')) {
            echo json_encode(['success' => false, 'error' => 'Chunk write failed']);
            break;
        }
        echo json_encode(['success' => true, 'received' => $index]);
        break;
    }

    case 'finalize_art_upload': {
        // Reassemble the staged chunks into one file, validate type/size,
        // and move it into uploads/{wbId}/ — returning the same shape as
        // upload_art_file so the frontend path is identical.
        $uploadId = (string)($_POST['upload_id'] ?? '');
        $wbId     = intval($_POST['workbook_id'] ?? 0);
        $total    = intval($_POST['total_chunks'] ?? 0);
        $origName = (string)($_POST['filename'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $uploadId) || $wbId <= 0 || $total <= 0) {
            echo json_encode(['success' => false, 'error' => 'Bad finalize parameters']);
            break;
        }
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowed = [
            'jpg','jpeg','png','gif','webp','svg','bmp','tiff','tif','heic','heif','avif',
            'ai','psd','eps','indd','sketch','xd','fig',
            'pdf','doc','docx','txt','rtf','csv','xlsx','xls','ppt','pptx',
            'dwg','dxf','step','stp','iges','igs','stl','obj','3mf','sat','ipt','iam','prt','sldprt','sldasm','dgn','x_t','x_b','f3d',
            'mp4','mov','webm','avi','mkv','m4v','qt','mpg','mpeg','wmv','flv','3gp',
            'zip','rar','7z','tar','gz',
        ];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => "Unsupported file type: .{$ext}"]);
            break;
        }
        $chunkBase = __DIR__ . '/uploads/.chunks/';
        $chunkDir  = $chunkBase . $uploadId . '/';
        // Best-effort sweep of abandoned upload dirs (>24h old) so half-done
        // uploads don't accumulate on disk.
        if (is_dir($chunkBase)) {
            foreach (glob($chunkBase . '*', GLOB_ONLYDIR) ?: [] as $d) {
                if (@filemtime($d) < time() - 86400) {
                    foreach (glob($d . '/*') ?: [] as $pf) @unlink($pf);
                    @rmdir($d);
                }
            }
        }
        // All parts must be present.
        $missing = -1;
        for ($i = 0; $i < $total; $i++) { if (!is_file($chunkDir . $i . '.part')) { $missing = $i; break; } }
        if ($missing >= 0) {
            echo json_encode(['success' => false, 'error' => "Missing chunk {$missing} — please retry the upload"]);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/' . $wbId . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        $out = fopen($filepath, 'wb');
        if ($out === false) {
            echo json_encode(['success' => false, 'error' => 'Cannot open target file']);
            break;
        }
        $assembled = 0; $ok = true; $tooBig = false;
        $cap = 600 * 1024 * 1024; // matches .user.ini headroom
        for ($i = 0; $i < $total && $ok; $i++) {
            $in = fopen($chunkDir . $i . '.part', 'rb');
            if ($in === false) { $ok = false; break; }
            while (!feof($in)) {
                $buf = fread($in, 1048576);
                if ($buf === false) { $ok = false; break; }
                $assembled += strlen($buf);
                if ($assembled > $cap) { $tooBig = true; $ok = false; break; }
                fwrite($out, $buf);
            }
            fclose($in);
        }
        fclose($out);
        // Clean up the staged chunks regardless of outcome.
        foreach (glob($chunkDir . '*') ?: [] as $pf) @unlink($pf);
        @rmdir($chunkDir);
        if ($tooBig) { @unlink($filepath); echo json_encode(['success' => false, 'error' => 'File too large (max 600MB)']); break; }
        if (!$ok)    { @unlink($filepath); echo json_encode(['success' => false, 'error' => 'Reassembly failed — please retry']); break; }
        $url = 'uploads/' . $wbId . '/' . $filename;
        echo json_encode(['success' => true, 'url' => $url, 'filename' => $filename, 'originalName' => $origName]);
        break;
    }

    case 'send_client_quote':
        // Email a Client Quote (quick PO) to the prospect. Builds a branded
        // HTML quote from the posted fields and sends via the shared SMTP
        // helper. Recipient = the quote's email; sender context is the logged-
        // in operator (cc'd when it's a valid email).
        $to = trim((string)($input['email'] ?? ''));
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'error' => 'A valid client email is required.']);
            break;
        }
        $qNumber   = trim((string)($input['number'] ?? 'Quote'));
        $qCustomer = trim((string)($input['customer'] ?? ''));
        $qContact  = trim((string)($input['contact'] ?? ''));
        $qDate     = trim((string)($input['date'] ?? ''));
        $qValid    = trim((string)($input['validUntil'] ?? ''));
        $qNotes    = trim((string)($input['notes'] ?? ''));
        $qLines    = is_array($input['lines'] ?? null) ? $input['lines'] : [];
        $qEsc   = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
        $qMoney = function ($n) { return '$' . number_format((float)$n, 2); };
        $qNum   = function ($n) { $f = (float)$n; return rtrim(rtrim(number_format($f, 2, '.', ','), '0'), '.'); };
        $rowsHtml = ''; $qTotal = 0;
        foreach ($qLines as $l) {
            if (!is_array($l)) continue;
            $p = trim((string)($l['product'] ?? ''));
            $qty = (float)($l['qty'] ?? 0);
            $up  = (float)($l['unitPrice'] ?? 0);
            if ($p === '' && $qty == 0 && $up == 0) continue;
            $lt = $qty * $up; $qTotal += $lt;
            $cell = 'padding:8px 10px;border-bottom:1px solid #eee;font-size:14px;color:#1a1d2e;';
            $rowsHtml .= '<tr>'
                . '<td style="' . $cell . '">' . $qEsc($p) . '</td>'
                . '<td style="' . $cell . 'text-align:right;">' . $qEsc($qNum($qty)) . '</td>'
                . '<td style="' . $cell . 'text-align:right;">' . $qMoney($up) . '</td>'
                . '<td style="' . $cell . 'text-align:right;font-weight:700;">' . $qMoney($lt) . '</td>'
                . '</tr>';
        }
        if ($rowsHtml === '') { echo json_encode(['success' => false, 'error' => 'The quote has no line items.']); break; }
        // Shipping + additional fees → extra summary rows + grand total.
        $qSubtotal = $qTotal;
        $qShipping = (float)($input['shipping'] ?? 0);
        $qFees     = is_array($input['fees'] ?? null) ? $input['fees'] : [];
        $sumCell = 'padding:6px 10px;border:none;font-size:14px;color:#1a1d2e;text-align:right;';
        $summaryHtml = '<tr><td colspan="3" style="' . $sumCell . 'color:#6b7280;">Subtotal</td><td style="' . $sumCell . '">' . $qMoney($qSubtotal) . '</td></tr>';
        if ($qShipping != 0) { $qTotal += $qShipping; $summaryHtml .= '<tr><td colspan="3" style="' . $sumCell . 'color:#6b7280;">Shipping</td><td style="' . $sumCell . '">' . $qMoney($qShipping) . '</td></tr>'; }
        foreach ($qFees as $f) {
            if (!is_array($f)) continue;
            $fd = trim((string)($f['desc'] ?? ''));
            $fa = (float)($f['amount'] ?? 0);
            if ($fd === '' && $fa == 0) continue;
            $qTotal += $fa;
            $summaryHtml .= '<tr><td colspan="3" style="' . $sumCell . 'color:#6b7280;">' . $qEsc($fd !== '' ? $fd : 'Fee') . '</td><td style="' . $sumCell . '">' . $qMoney($fa) . '</td></tr>';
        }
        $greeting = $qContact !== '' ? $qEsc($qContact) : ($qCustomer !== '' ? $qEsc($qCustomer) : 'there');
        $th = 'padding:8px 10px;border-bottom:2px solid #1a1d2e;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#6b7280;';
        $body = '<h1 style="margin:0 0 6px;font-size:24px;font-weight:800;color:#1a1d2e;">Your Quote</h1>'
              . '<p style="margin:0 0 18px;font-size:15px;color:#4b5563;line-height:1.6;">Hi ' . $greeting . ', thank you for your interest. Please find your quote below.</p>'
              . '<p style="margin:0 0 4px;font-size:13px;color:#6b7280;">Quote <strong style="color:#1a1d2e;">' . $qEsc($qNumber) . '</strong>'
              . ($qDate !== '' ? ' &nbsp;&middot;&nbsp; ' . $qEsc($qDate) : '')
              . ($qValid !== '' ? ' &nbsp;&middot;&nbsp; valid until ' . $qEsc($qValid) : '') . '</p>'
              . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:14px 0;">'
              . '<thead><tr>'
              . '<th style="' . $th . 'text-align:left;">Product</th>'
              . '<th style="' . $th . 'text-align:right;">Qty</th>'
              . '<th style="' . $th . 'text-align:right;">Unit Price</th>'
              . '<th style="' . $th . 'text-align:right;">Total</th>'
              . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>'
              . '<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin:0 0 6px;"><tbody>' . $summaryHtml . '</tbody></table>'
              . '<p style="margin:0;text-align:right;font-size:20px;font-weight:800;color:#1a1d2e;">Total: ' . $qMoney($qTotal) . '</p>'
              . ($qNotes !== '' ? '<div style="margin-top:22px;padding-top:16px;border-top:1px solid #eee;"><p style="margin:0 0 4px;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:#6b7280;">Notes / Terms</p><p style="margin:0;font-size:14px;color:#4b5563;line-height:1.6;">' . nl2br($qEsc($qNotes)) . '</p></div>' : '');
        $html = ms_email_wrap('Quote ' . $qNumber, 'Your quote from Market Sculpt', $body);
        $subject = 'Your Quote ' . $qNumber . ' — Market Sculpt';
        $cc = [];
        $ccIn = trim((string)($input['cc'] ?? ''));
        if ($ccIn !== '' && filter_var($ccIn, FILTER_VALIDATE_EMAIL)) $cc[] = $ccIn;
        $res = ms_smtp_send([$to], $subject, $html, $cc);
        if ($res && !empty($res['ok'])) echo json_encode(['success' => true]);
        else echo json_encode(['success' => false, 'error' => ($res['error'] ?? 'Email failed')]);
        break;

    case 'upload_video':
        if (empty($_FILES['video']) || empty($_POST['workbook_id'])) {
            echo json_encode(['success' => false, 'error' => 'Video file and workbook_id required']);
            break;
        }
        $wbId = intval($_POST['workbook_id']);
        $file = $_FILES['video'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowed = ['mp4', 'mov', 'webm', 'avi', 'mkv', 'm4v', 'qt'];
        if (!in_array($ext, $allowed)) {
            echo json_encode(['success' => false, 'error' => 'Invalid file type. Allowed: mp4, mov, webm, avi, mkv, m4v']);
            break;
        }
        if ($file['size'] > 500 * 1024 * 1024) {
            echo json_encode(['success' => false, 'error' => 'File too large (max 500MB)']);
            break;
        }
        $uploadDir = __DIR__ . '/uploads/' . $wbId . '/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $filename = uniqid() . '_' . time() . '.' . $ext;
        $filepath = $uploadDir . $filename;
        if (move_uploaded_file($file['tmp_name'], $filepath)) {
            $url = 'uploads/' . $wbId . '/' . $filename;
            echo json_encode(['success' => true, 'url' => $url, 'filename' => $filename]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Upload failed']);
        }
        break;

    case 'get_users':
        if ($sessionUser['role'] !== 'admin') {
            echo json_encode(['success' => false, 'error' => 'Admin only']);
            break;
        }
        $stmt = $pdo->query("SELECT id, username, display_name, email, phone, role, commission_pct, created_at, last_login FROM users ORDER BY created_at ASC");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    case 'add_user':
        if ($sessionUser['role'] !== 'admin') {
            echo json_encode(['success' => false, 'error' => 'Admin only']);
            break;
        }
        if (empty($input['username']) || empty($input['password'])) {
            echo json_encode(['success' => false, 'error' => 'Username and password required']);
            break;
        }
        try {
            $hash  = password_hash($input['password'], PASSWORD_DEFAULT);
            // Empty email → store NULL so we don't trip the UNIQUE-style
            // queries later if we ever index on email. Trim defensively.
            $email = trim((string)($input['email'] ?? ''));
            if ($email === '') $email = null;
            $stmt = $pdo->prepare("INSERT INTO users (username, password_hash, display_name, email, role) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([
                trim($input['username']),
                $hash,
                trim($input['display_name'] ?? $input['username']),
                $email,
                $input['role'] === 'admin' ? 'admin' : 'user'
            ]);
            echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => $e->getCode() == 23000 ? 'Username already exists' : $e->getMessage()]);
        }
        break;

    // Update profile fields on a user — display_name, email, and role.
    // Admins can target any user; non-admins can only target themselves and
    // can't change their own role (no privilege escalation here). Password
    // changes go through the existing change_password action so we keep the
    // password update path narrow and explicit.
    case 'update_user':
        $targetId = (int)($input['id'] ?? 0);
        if (!$targetId) {
            echo json_encode(['success' => false, 'error' => 'User id required']);
            break;
        }
        $isAdmin = ($sessionUser['role'] === 'admin');
        $isSelf  = ($targetId === (int)$sessionUser['id']);
        if (!$isAdmin && !$isSelf) {
            echo json_encode(['success' => false, 'error' => 'Not allowed']);
            break;
        }
        $fields = [];
        $params = [];
        if (array_key_exists('display_name', $input)) {
            $fields[] = 'display_name = ?';
            $params[] = trim((string)$input['display_name']);
        }
        if (array_key_exists('email', $input)) {
            $em = trim((string)$input['email']);
            $fields[] = 'email = ?';
            $params[] = ($em === '' ? null : $em);
        }
        // Phone (E.164 expected, e.g. +14155551234) — used by the
        // milestone-watcher SMS path. Empty clears it. Light validation:
        // strip whitespace, ensure it starts with + and has 7-16 digits.
        if (array_key_exists('phone', $input)) {
            $ph = trim((string)$input['phone']);
            if ($ph === '') {
                $fields[] = 'phone = NULL';
            } else {
                // Auto-prepend + if the user typed digits-only
                if ($ph[0] !== '+') $ph = '+' . preg_replace('/\D/', '', $ph);
                if (preg_match('/^\+\d{7,16}$/', $ph)) {
                    $fields[] = 'phone = ?';
                    $params[] = $ph;
                }
                // silently drop malformed phone — frontend will show
                // current DB value on next render so user knows
            }
        }
        // Role changes: admin only, and we don't let an admin demote
        // themselves — that's how a system ends up with zero admins.
        if (array_key_exists('role', $input) && $isAdmin && !$isSelf) {
            $fields[] = 'role = ?';
            $params[] = ($input['role'] === 'admin' ? 'admin' : 'user');
        }
        // Commission %: admin-only. Empty string clears the override (user
        // falls back to the role default at compute time). Negative or
        // non-numeric input is rejected (treated as no-op).
        if (array_key_exists('commission_pct', $input) && $isAdmin) {
            $raw = trim((string)$input['commission_pct']);
            if ($raw === '') {
                $fields[] = 'commission_pct = NULL';
            } elseif (is_numeric($raw) && (float)$raw >= 0) {
                $fields[] = 'commission_pct = ?';
                $params[] = (float)$raw;
            }
        }
        if (!$fields) {
            echo json_encode(['success' => false, 'error' => 'No changes']);
            break;
        }
        $params[] = $targetId;
        $sql = "UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?";
        $pdo->prepare($sql)->execute($params);
        echo json_encode(['success' => true]);
        break;

    case 'delete_user':
        if ($sessionUser['role'] !== 'admin') {
            echo json_encode(['success' => false, 'error' => 'Admin only']);
            break;
        }
        if (empty($input['id']) || $input['id'] == $sessionUser['id']) {
            echo json_encode(['success' => false, 'error' => 'Cannot delete your own account']);
            break;
        }
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$input['id']]);
        echo json_encode(['success' => true]);
        break;

    case 'change_password':
        $targetId = $input['user_id'] ?? $sessionUser['id'];
        // Admin can change anyone's password; user can only change own
        if ($targetId != $sessionUser['id'] && $sessionUser['role'] !== 'admin') {
            echo json_encode(['success' => false, 'error' => 'Not allowed']);
            break;
        }
        if (empty($input['new_password'])) {
            echo json_encode(['success' => false, 'error' => 'New password required']);
            break;
        }
        $hash = password_hash($input['new_password'], PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?")->execute([$hash, $targetId]);
        echo json_encode(['success' => true]);
        break;

    case 'duplicate_workbook':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $stmt = $pdo->prepare("SELECT client_id, product_name, description, detail_json FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$input['id']]);
        $src = $stmt->fetch();
        if (!$src) {
            echo json_encode(['success' => false, 'error' => 'Workbook not found']);
            break;
        }

        // Resolve target client (may differ from source)
        $targetClientId = $src['client_id'];
        if (!empty($input['target_client'])) {
            $cs = $pdo->prepare("SELECT id FROM clients WHERE name = ? AND deleted_at IS NULL");
            $cs->execute([trim($input['target_client'])]);
            $cl = $cs->fetch();
            if ($cl) $targetClientId = $cl['id'];
        }

        // Merge qty/cost into detail JSON, reset flow to 0
        $detail = json_decode($src['detail_json'] ?? '{}', true) ?: [];
        if (!empty($input['qty']))        $detail['quoteClQty']       = $input['qty'];
        if (!empty($input['unit_price'])) $detail['quoteClUnitPrice']  = $input['unit_price'];
        if (!empty($input['cost']))       $detail['quoteClShipping']   = $input['cost'];

        // A duplicate must NEVER carry the source's pipeline stage/status — it
        // starts as a clean, unstaged draft (Parker: "never dup the status or
        // stage the wb is in"). flow_step=0 alone isn't enough because the
        // stage is derived from these detail flags, not flow_step. Strip every
        // forward-stage / approval / sample-status marker (mirrors the fields
        // collectWorkbookDetail preserves), and clear per-line sample flags so
        // the copy doesn't inherit the Samples stage either.
        foreach ([
            'sentToRfq', 'sentToRfqAt',
            'sentForReview', 'sentForReviewAt',
            'waitingForClient', 'waitingForClientAt',
            'approvalToken', 'approvedByClientAt', 'approvalSentAt',
            'movedToOrders', 'movedToOrdersAt',
            'sampleStatuses', 'sampleDirections',
            'clientQuoteExport',
        ] as $k) { unset($detail[$k]); }
        if (!empty($detail['rfqItems']) && is_array($detail['rfqItems'])) {
            foreach ($detail['rfqItems'] as &$_ri) { if (is_array($_ri)) unset($_ri['sample']); }
            unset($_ri);
        }

        $newName = !empty($input['product_name']) ? trim($input['product_name']) : $src['product_name'] . ' (Copy)';
        $detail['product'] = $newName;
        $stmt = $pdo->prepare("INSERT INTO workbooks (client_id, product_name, description, flow_step, detail_json) VALUES (?, ?, ?, 0, ?)");
        $stmt->execute([$targetClientId, $newName, $src['description'], json_encode($detail)]);
        echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
        break;

    case 'move_workbook':
        // Reassign an existing workbook to a different client.
        // Used by the Client dropdown in Product Overview — when the
        // operator picks a different client we re-parent the workbook
        // (no copy, no flow reset). target_client may be a client name
        // (preferred — matches the dropdown's value) or a client_id.
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'Workbook ID required']);
            break;
        }
        $stmt = $pdo->prepare("SELECT id, client_id FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$input['id']]);
        $wb = $stmt->fetch();
        if (!$wb) {
            echo json_encode(['success' => false, 'error' => 'Workbook not found']);
            break;
        }
        $targetClientId = null;
        if (!empty($input['target_client_id'])) {
            $targetClientId = (int) $input['target_client_id'];
        } elseif (!empty($input['target_client'])) {
            $cs = $pdo->prepare("SELECT id FROM clients WHERE name = ? AND deleted_at IS NULL");
            $cs->execute([trim($input['target_client'])]);
            $cl = $cs->fetch();
            if ($cl) $targetClientId = (int) $cl['id'];
        }
        if (!$targetClientId) {
            echo json_encode(['success' => false, 'error' => 'Target client not found']);
            break;
        }
        if ((int) $wb['client_id'] === $targetClientId) {
            // Already there — no-op success
            echo json_encode(['success' => true, 'id' => $wb['id'], 'new_workbook_id' => $wb['id'], 'unchanged' => true]);
            break;
        }
        $upd = $pdo->prepare("UPDATE workbooks SET client_id = ? WHERE id = ?");
        $upd->execute([$targetClientId, $wb['id']]);
        echo json_encode(['success' => true, 'id' => $wb['id'], 'new_workbook_id' => $wb['id']]);
        break;

    case 'dedup_workbooks':
        // Admin-only one-shot cleanup for accidental duplicates created by the
        // seed-retry bug. Groups non-deleted workbooks by (client_id, product_name),
        // keeps the OLDEST (smallest id) row in each group, soft-deletes the rest.
        // Pass confirm=true to actually delete; otherwise returns a dry-run preview.
        if ($sessionUser['role'] !== 'admin') {
            echo json_encode(['success' => false, 'error' => 'Admin only']);
            break;
        }
        $confirm = !empty($input['confirm']);
        $dupStmt = $pdo->query("
            SELECT client_id, product_name, COUNT(*) AS n, MIN(id) AS keep_id,
                   GROUP_CONCAT(id ORDER BY id) AS ids
            FROM workbooks
            WHERE deleted_at IS NULL
            GROUP BY client_id, product_name
            HAVING n > 1
        ");
        $groups = $dupStmt->fetchAll();
        $toDelete = [];
        foreach ($groups as $g) {
            $ids = explode(',', $g['ids']);
            foreach ($ids as $id) {
                if ((int)$id !== (int)$g['keep_id']) $toDelete[] = (int)$id;
            }
        }
        if (!$confirm) {
            echo json_encode([
                'success' => true,
                'dry_run' => true,
                'groups'  => $groups,
                'would_delete_count' => count($toDelete),
                'would_delete_ids'   => $toDelete,
                'hint' => 'Re-run with {"confirm": true} to apply.',
            ]);
            break;
        }
        $deleted = 0;
        if (!empty($toDelete)) {
            $who = $sessionUser['username'] ?? 'admin-dedup';
            $placeholders = implode(',', array_fill(0, count($toDelete), '?'));
            $del = $pdo->prepare("UPDATE workbooks SET deleted_at = NOW(), deleted_by = ? WHERE id IN ($placeholders) AND deleted_at IS NULL");
            $del->execute(array_merge([$who], $toDelete));
            $deleted = $del->rowCount();
        }
        echo json_encode([
            'success' => true,
            'dry_run' => false,
            'deleted_count' => $deleted,
            'deleted_ids'   => $toDelete,
        ]);
        break;

    case 'get_inventory':
        $stmt = $pdo->query("SELECT * FROM inventory ORDER BY promoted_at DESC");
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    case 'promote_to_sku':
        // input: array of items [{sku, product_name, variant_name, client_name,
        //   workbook_id, qty?, unit_price_usd?}]
        // Optional top-level: workbook_total_usd (the RFQ Grand Total — Total
        //   USD — as displayed on the Workbook tab) and usd_to_rmb (the live
        //   FX rate the client used). When workbook_total_usd is present,
        //   the server uses it VERBATIM as the commission basis so AM /
        //   Salesperson / Operations rows mirror what the operator sees on
        //   the Workbook tab. usd_to_rmb is persisted to app_state so
        //   recompute_commissions has a fresher rate than the legacy 7.24.
        if (empty($input['items']) || !is_array($input['items'])) {
            echo json_encode(['success' => false, 'error' => 'Items array required']);
            break;
        }
        // Persist the live FX rate (best-effort) so recompute paths can
        // pick it up later when the client isn't open.
        if (isset($input['usd_to_rmb']) && (float)$input['usd_to_rmb'] > 0) {
            try {
                $rateBlob = json_encode(['rate' => (float)$input['usd_to_rmb'], 'ts' => time()]);
                $up = $pdo->prepare("INSERT INTO app_state (key_name, value_json) VALUES (?, ?)
                                      ON DUPLICATE KEY UPDATE value_json = VALUES(value_json), updated_at = NOW()");
                $up->execute(['fx_usd_cny', $rateBlob]);
            } catch (Exception $_) { /* app_state may not exist on some installs */ }
        }
        $clientWorkbookTotalUsd = isset($input['workbook_total_usd']) ? (float)$input['workbook_total_usd'] : 0;
        // Customer-facing total from the Pricing tab's "Total Order"
        // line (Sale Per × qty + fees). When > 0 this wins over
        // workbook_total_usd / per-item aggregates because it's what
        // the customer actually pays — and that's what the AM / SP /
        // Ops should be commissioned against.
        $clientQuoteTotalUsd = isset($input['client_quote_total_usd']) ? (float)$input['client_quote_total_usd'] : 0;
        $inserted = 0;
        $skipped = 0;
        $invStmt = $pdo->prepare("INSERT IGNORE INTO inventory (sku, product_name, variant_name, client_name, workbook_id) VALUES (?, ?, ?, ?, ?)");

        // Aggregate items per (client_name, workbook_id) so the commission
        // row reflects the WHOLE workbook, not just the first item we hit.
        $wbAgg = []; // "$cName|$wbId" => ['client_name', 'workbook_id', 'total_usd', 'first_sku', 'first_product']

        foreach ($input['items'] as $item) {
            if (empty($item['sku'])) continue;
            $invStmt->execute([
                trim($item['sku']),
                trim($item['product_name'] ?? ''),
                isset($item['variant_name']) && $item['variant_name'] !== '' ? trim($item['variant_name']) : null,
                $item['client_name'] ?? null,
                $item['workbook_id'] ?? null
            ]);
            if ($invStmt->rowCount() > 0) $inserted++;
            else $skipped++;

            $cName = $item['client_name'] ?? null;
            $wbId  = $item['workbook_id'] ?? null;
            if (!$cName || !$wbId) continue;

            $key = $cName . '|' . $wbId;
            if (!isset($wbAgg[$key])) {
                $wbAgg[$key] = [
                    'client_name'   => $cName,
                    'workbook_id'   => (int)$wbId,
                    'total_usd'     => 0,
                    'first_sku'     => trim($item['sku']),
                    'first_product' => trim($item['product_name'] ?? ''),
                ];
            }
            $qty   = isset($item['qty']) ? (float)$item['qty'] : 0;
            $price = isset($item['unit_price_usd']) ? (float)$item['unit_price_usd'] : 0;
            if ($qty > 0 && $price > 0) {
                $wbAgg[$key]['total_usd'] += $qty * $price;
            }
        }

        // Now record commissions one workbook at a time using the helper.
        // Falls back to rfqItems sum from detail_json if the payload didn't
        // carry qty/price (e.g. older client builds).
        $commissionsRecorded = 0;
        $clientCache = [];
        foreach ($wbAgg as $agg) {
            $cName = $agg['client_name'];
            if (!isset($clientCache[$cName])) {
                $cs = $pdo->prepare("SELECT id, name, account_manager, salesperson, operations_person, account_manager_pct, salesperson_pct, operations_pct FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
                $cs->execute([$cName]);
                $clientCache[$cName] = $cs->fetch() ?: null;
            }
            $client = $clientCache[$cName];
            if (!$client) continue;

            // Priority order for the commission basis:
            //   1. client_quote_total_usd — the Pricing tab's "Total
            //      Order" line (Sale Per × qty + fees). Wins because
            //      it's the CUSTOMER-facing total and that's what we
            //      should be paying commission against.
            //   2. workbook_total_usd from the client (RFQ Grand Total)
            //      — the cost-side fallback when Sale Per hasn't been
            //      typed yet.
            //   3. per-item aggregate (qty × unit_price_usd, summed)
            //      the client also sends today.
            //   4. server-side detail_json computation: prefer the
            //      cached pricingClientQuoteTotal field; else recompute
            //      from rfqItems using the cached FX rate.
            $totalUsd = 0;
            if ($clientQuoteTotalUsd > 0 && count($wbAgg) === 1) {
                $totalUsd = $clientQuoteTotalUsd;
            } else if ($clientWorkbookTotalUsd > 0 && count($wbAgg) === 1) {
                // Single-workbook promote — trust the client's grand total
                // verbatim. (Multi-workbook batch promotes still aggregate
                // per workbook since we can't split one number across two.)
                $totalUsd = $clientWorkbookTotalUsd;
            } else if ((float)$agg['total_usd'] > 0) {
                $totalUsd = (float)$agg['total_usd'];
            } else {
                // Fall back to the workbook's stored detail_json.
                // Prefer the cached client-quote total; otherwise
                // recompute from rfqItems (cost-side estimate).
                $ws = $pdo->prepare("SELECT detail_json FROM workbooks WHERE id = ? LIMIT 1");
                $ws->execute([$agg['workbook_id']]);
                $detail = $ws->fetchColumn();
                $cqt = ms_workbook_client_quote_total_from_detail($detail);
                $totalUsd = $cqt > 0
                    ? $cqt
                    : ms_workbook_total_usd_from_detail($detail, ms_current_fx_rate($pdo));
            }
            if ($totalUsd <= 0) continue;

            // is_estimate flips off when Sale Per is real (we sourced
            // the basis from the Client Quote total). Cost-side
            // fallbacks keep the estimate flag so the dashboard's
            // "est" badge remains accurate.
            $sourcedFromClientQuote = ($clientQuoteTotalUsd > 0 && count($wbAgg) === 1);
            $commissionsRecorded += ms_record_commissions_for_workbook(
                $pdo, $client, $agg['workbook_id'],
                $agg['first_sku'] ?: null,
                $agg['first_product'] ?: null,
                $totalUsd,
                $sourcedFromClientQuote ? 0 : 1
            );
        }
        echo json_encode([
            'success' => true,
            'inserted' => $inserted,
            'skipped' => $skipped,
            'commissions_recorded' => $commissionsRecorded,
        ]);
        break;

    // ─── COMMISSIONS ───────────────────────────────────
    // Read all commission rows. Joined back to clients for live AM/SP info
    // (handy if the role assignment changed since the row was written —
    // dashboard can show the current owner alongside the historical one).
    case 'get_commissions':
        $sql = "SELECT cm.*,
                       c.account_manager   AS current_account_manager,
                       c.salesperson       AS current_salesperson,
                       c.operations_person AS current_operations_person
                FROM commissions cm
                LEFT JOIN clients c ON c.id = cm.client_id
                ORDER BY cm.created_at DESC";
        $stmt = $pdo->query($sql);
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    // ── Commission payouts (receipt-driven profit split) ──────────────────
    // Commit one or more orders' realized Actual profit into the Pending Pay
    // Out queue. Fired by the "Commit commissions" button on the Receive
    // modal. Idempotent per order_id: re-committing refreshes actual_profit +
    // committed_at but preserves any allocation the operator already set.
    // New rows seed a default allocation of Karen @ 10% (the rest is Company).
    case 'commit_order_commissions':
        $payouts = $input['payouts'] ?? null;
        if (!is_array($payouts) || !count($payouts)) {
            echo json_encode(['success' => false, 'error' => 'payouts required']);
            break;
        }
        $up = $pdo->prepare("
            INSERT INTO commission_payouts
              (order_id, order_name, client_id, client_name, shipment_id, shipment_name, actual_profit, actual_shipping, known_shipping, allocations, committed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
              order_name     = VALUES(order_name),
              client_id      = VALUES(client_id),
              client_name    = VALUES(client_name),
              shipment_id    = VALUES(shipment_id),
              shipment_name  = VALUES(shipment_name),
              actual_profit  = IF(status = 'paid', actual_profit, VALUES(actual_profit)),
              actual_shipping= IF(status = 'paid', actual_shipping, VALUES(actual_shipping)),
              known_shipping = IF(status = 'paid', known_shipping, VALUES(known_shipping)),
              committed_at   = IF(status = 'paid', committed_at, NOW())
        ");
        $committed = 0;
        foreach ($payouts as $p) {
            $oid = trim((string)($p['order_id'] ?? ''));
            if ($oid === '') continue;
            $profit = round((float)($p['actual_profit'] ?? 0), 2);
            $shipping = round((float)($p['actual_shipping'] ?? 0), 2);
            $knownShip = round((float)($p['known_shipping'] ?? 0), 2);
            // Seed allocation only for brand-new rows — Karen 10% + Parker 10%,
            // rest Company. Operator can add/adjust from the payout screen.
            $ten = round($profit * 0.10, 2);
            $defaultAlloc = json_encode([
                ['employee' => 'Karen',  'percent' => 10, 'amount' => $ten],
                ['employee' => 'Parker', 'percent' => 10, 'amount' => $ten],
            ]);
            $up->execute([
                $oid,
                (string)($p['order_name'] ?? ''),
                isset($p['client_id']) && $p['client_id'] !== '' ? (int)$p['client_id'] : null,
                (string)($p['client_name'] ?? ''),
                isset($p['shipment_id']) ? (string)$p['shipment_id'] : null,
                isset($p['shipment_name']) && $p['shipment_name'] !== '' ? (string)$p['shipment_name'] : null,
                $profit,
                $shipping,
                $knownShip,
                $defaultAlloc,
            ]);
            $committed++;
        }
        echo json_encode(['success' => true, 'committed' => $committed]);
        break;

    // List every payout for the Commissions dashboard (Pending Pay Out +
    // reporting). allocations is decoded to an array for the client.
    case 'get_commission_payouts':
        $rows = $pdo->query("SELECT * FROM commission_payouts ORDER BY committed_at DESC")->fetchAll();
        foreach ($rows as &$r) {
            $r['allocations'] = $r['allocations'] ? json_decode($r['allocations'], true) : [];
            if (!is_array($r['allocations'])) $r['allocations'] = [];
        }
        unset($r);
        echo json_encode(['success' => true, 'data' => $rows]);
        break;

    // Save the operator's per-employee split for one payout. allocations is a
    // JSON array of {employee, percent, amount}. Rejected once the payout is
    // paid (frozen). Company remainder is derived client-side, not stored.
    case 'update_commission_payout':
        $id = (int)($input['id'] ?? 0);
        $alloc = $input['allocations'] ?? null;
        if (!$id || !is_array($alloc)) {
            echo json_encode(['success' => false, 'error' => 'id + allocations required']);
            break;
        }
        $chk = $pdo->prepare("SELECT status FROM commission_payouts WHERE id = ?");
        $chk->execute([$id]);
        $cur = $chk->fetch();
        if (!$cur) { echo json_encode(['success' => false, 'error' => 'payout not found']); break; }
        if ($cur['status'] === 'paid') { echo json_encode(['success' => false, 'error' => 'payout already paid — cannot edit']); break; }
        // Normalize: keep only rows with a real employee + a numeric percent.
        $clean = [];
        foreach ($alloc as $a) {
            $emp = trim((string)($a['employee'] ?? ''));
            if ($emp === '') continue;
            $clean[] = [
                'employee' => $emp,
                'percent'  => round((float)($a['percent'] ?? 0), 2),
                'amount'   => round((float)($a['amount'] ?? 0), 2),
            ];
        }
        // Optional: the operator corrected the actual shipping from the payout
        // screen, so actual_profit is recomputed (base − shipping). Persist both.
        $hasProfit = array_key_exists('actual_profit', $input);
        if ($hasProfit) {
            $newProfit   = round((float)($input['actual_profit'] ?? 0), 2);
            $newShipping = round((float)($input['actual_shipping'] ?? 0), 2);
            if (array_key_exists('known_shipping', $input)) {
                $newKnown = round((float)($input['known_shipping'] ?? 0), 2);
                $st = $pdo->prepare("UPDATE commission_payouts SET allocations = ?, actual_profit = ?, actual_shipping = ?, known_shipping = ? WHERE id = ?");
                $st->execute([json_encode($clean), $newProfit, $newShipping, $newKnown, $id]);
            } else {
                $st = $pdo->prepare("UPDATE commission_payouts SET allocations = ?, actual_profit = ?, actual_shipping = ? WHERE id = ?");
                $st->execute([json_encode($clean), $newProfit, $newShipping, $id]);
            }
        } else {
            $st = $pdo->prepare("UPDATE commission_payouts SET allocations = ? WHERE id = ?");
            $st->execute([json_encode($clean), $id]);
        }
        echo json_encode(['success' => true]);
        break;

    // Flip a payout pending ⇄ paid. Paying stamps paid_at; un-paying clears it.
    case 'set_commission_payout_status':
        $id = (int)($input['id'] ?? 0);
        $status = $input['status'] ?? '';
        if (!$id || !in_array($status, ['pending','paid'], true)) {
            echo json_encode(['success' => false, 'error' => 'id + valid status required']);
            break;
        }
        $st = $pdo->prepare("UPDATE commission_payouts SET status = ?, paid_at = " . ($status === 'paid' ? 'NOW()' : 'NULL') . " WHERE id = ?");
        $st->execute([$status, $id]);
        echo json_encode(['success' => true]);
        break;

    // Mark a commission paid / unpaid. Used by the dashboard's payout UI.
    case 'set_commission_status':
        $id     = (int)($input['id'] ?? 0);
        $status = $input['status'] ?? '';
        if (!$id || !in_array($status, ['pending','paid'], true)) {
            echo json_encode(['success' => false, 'error' => 'id + valid status required']);
            break;
        }
        $stmt = $pdo->prepare("UPDATE commissions SET status = ?, paid_at = " . ($status === 'paid' ? 'NOW()' : 'NULL') . " WHERE id = ?");
        $stmt->execute([$status, $id]);
        echo json_encode(['success' => true]);
        break;

    // One-shot admin reset — wipes status back to 'pending' on every
    // commission row and clears paid_at. Used by the "↻ Reset all to
    // Pending" button on the Commissions dashboard when starting a
    // fresh payout cycle. Destructive — front-end gates it behind a
    // confirm() before calling.
    case 'reset_commissions_pending':
        $stmt = $pdo->query("UPDATE commissions SET status = 'pending', paid_at = NULL");
        echo json_encode(['success' => true, 'affected' => $stmt->rowCount()]);
        break;

    // Backfill / reconcile commissions for every (client, workbook) pair that
    // is currently in inventory OR on a current order. Idempotent — safe to
    // call on every dashboard load. Picks up:
    //   • workbooks that were promoted/ordered before AM/SP was assigned
    //     (the original commission write skipped them)
    //   • workbooks whose rfqItems totals changed since the original write
    //     (UPSERT refreshes pending rows; paid rows stay frozen)
    case 'recompute_commissions':
        // Optional live overrides from the JS workbookDetail cache —
        // a map of "$clientName|$wbId" => pricingClientQuoteTotal (USD).
        // Lets the Commissions dashboard reflect Sale Per typed by the
        // operator since the last autosave round-trip, instead of
        // waiting on the saved detail_json to catch up. Numbers are
        // applied below in the per-workbook write loop.
        $liveQuoteTotals = [];
        if (isset($input['client_quote_totals']) && is_array($input['client_quote_totals'])) {
            foreach ($input['client_quote_totals'] as $k => $v) {
                $f = (float)$v;
                if ($f > 0) $liveQuoteTotals[(string)$k] = $f;
            }
        }

        $pairs = []; // map "$clientName|$wbId" => ['client_name', 'workbook_id']

        // 1. Pairs from inventory (anything ever promoted)
        $invRows = $pdo->query("
            SELECT DISTINCT client_name, workbook_id
            FROM inventory
            WHERE client_name IS NOT NULL AND workbook_id IS NOT NULL
        ")->fetchAll();
        foreach ($invRows as $r) {
            $key = $r['client_name'] . '|' . $r['workbook_id'];
            $pairs[$key] = [
                'client_name' => $r['client_name'],
                'workbook_id' => (int)$r['workbook_id'],
            ];
        }

        // 1b. Pairs from EVERY non-deleted workbook. This is the path
        //     that picks up workbooks the operator hasn't bothered to
        //     promote to a permanent SKU yet (e.g. quotes without an
        //     SKU set on the RFQ row). Their commission rows are still
        //     written with is_estimate=1 so the dashboard shows the
        //     projection — exactly what the operator expects when they
        //     see a non-zero Grand Total on the Workbook tab.
        try {
            $allRows = $pdo->query("
                SELECT w.id AS workbook_id, c.name AS client_name
                FROM workbooks w
                JOIN clients c ON c.id = w.client_id
                WHERE (w.deleted_at IS NULL OR w.deleted_at = '')
                  AND (c.deleted_at IS NULL OR c.deleted_at = '')
            ")->fetchAll();
            foreach ($allRows as $r) {
                if (!$r['client_name'] || !$r['workbook_id']) continue;
                $key = $r['client_name'] . '|' . $r['workbook_id'];
                if (!isset($pairs[$key])) {
                    $pairs[$key] = [
                        'client_name' => $r['client_name'],
                        'workbook_id' => (int)$r['workbook_id'],
                    ];
                }
            }
        } catch (Exception $_) {
            // Older installs may not have w.deleted_at or c.deleted_at.
            // Fall through to whatever we already have in $pairs.
        }

        // 1c. Pairs from the live Client Quote total payload — every
        //     workbook the dashboard knows has a Client Quote $ value
        //     gets a pair, so a freshly-typed Sale Per produces a
        //     commission row even if paths 1/1b haven't picked the
        //     workbook up yet (e.g. brand-new workbook never promoted
        //     and never added to an order).
        foreach ($liveQuoteTotals as $k => $_v) {
            if (isset($pairs[$k])) continue;
            $pipe = strrpos($k, '|');
            if ($pipe === false) continue;
            $cn = substr($k, 0, $pipe);
            $wbId = (int)substr($k, $pipe + 1);
            if (!$cn || $wbId <= 0) continue;
            $pairs[$k] = ['client_name' => $cn, 'workbook_id' => $wbId];
        }

        // 2. Pairs from active orders. Orders live as JSON under
        //    app_state['ms_orders'].data[orderId].entries[*].{clientName,workbookId}.
        $os = $pdo->prepare("SELECT value_json FROM app_state WHERE key_name = ?");
        $os->execute(['ms_orders']);
        $ordersJson = $os->fetchColumn();
        if ($ordersJson) {
            $stored    = json_decode($ordersJson, true);
            $orderData = (is_array($stored) && isset($stored['data']) && is_array($stored['data']))
                       ? $stored['data'] : [];
            foreach ($orderData as $order) {
                if (!is_array($order)) continue;
                $orderClient = $order['clientName'] ?? '';
                $entries     = $order['entries']    ?? [];
                if (!is_array($entries)) continue;
                foreach ($entries as $e) {
                    if (!is_array($e)) continue;
                    $cn = $e['clientName']  ?? $orderClient;
                    $wb = $e['workbookId']  ?? null;
                    if (!$cn || !$wb) continue;
                    $key = $cn . '|' . $wb;
                    $pairs[$key] = [
                        'client_name' => $cn,
                        'workbook_id' => (int)$wb,
                    ];
                }
            }
        }

        // 3. Walk pairs, write commission rows. Resolve the FX rate once
        //    up-front so every workbook's RFQ Grand Total is converted at
        //    the same live rate the client most recently published via
        //    promote_to_sku — keeping recompute consistent with what the
        //    operator actually saw on the Workbook tab.
        $fxRate        = ms_current_fx_rate($pdo);
        $written       = 0;
        $clientCache   = [];
        $workbookCache = [];

        foreach ($pairs as $pair) {
            $cn = $pair['client_name'];
            $wb = $pair['workbook_id'];

            if (!array_key_exists($cn, $clientCache)) {
                $cs = $pdo->prepare("SELECT id, name, account_manager, salesperson, operations_person, account_manager_pct, salesperson_pct, operations_pct FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
                $cs->execute([$cn]);
                $clientCache[$cn] = $cs->fetch() ?: null;
            }
            $client = $clientCache[$cn];
            if (!$client) continue;

            // Karen (operations) is hardcoded onto every client now, so a
            // commission row is always written. We don't short-circuit on
            // unassigned AM/SP — those just produce no AM/SP rows for this
            // client while Karen still gets hers.

            if (!array_key_exists($wb, $workbookCache)) {
                $ws = $pdo->prepare("SELECT product_name, detail_json FROM workbooks WHERE id = ? LIMIT 1");
                $ws->execute([$wb]);
                $workbookCache[$wb] = $ws->fetch() ?: null;
            }
            $wbRow = $workbookCache[$wb];
            if (!$wbRow) continue;

            // Priority for the commission basis:
            //   1. Live Client Quote total sent by the dashboard (the
            //      JS workbookDetail cache may be ahead of the saved
            //      detail_json by an autosave debounce window).
            //   2. Saved pricingClientQuoteTotal in detail_json.
            //   3. Cost-side RFQ-derived total (fallback so workbooks
            //      without Sale Per yet still produce a non-zero row).
            $liveKey  = $cn . '|' . $wb;
            $liveCqt  = $liveQuoteTotals[$liveKey] ?? 0;
            $savedCqt = ms_workbook_client_quote_total_from_detail($wbRow['detail_json'] ?? null);
            $cqt      = $liveCqt > 0 ? $liveCqt : $savedCqt;
            $totalUsd = $cqt > 0
                ? $cqt
                : ms_workbook_total_usd_from_detail($wbRow['detail_json'] ?? null, $fxRate);
            if ($totalUsd <= 0) continue;

            $written += ms_record_commissions_for_workbook(
                $pdo, $client, $wb,
                null, // no single SKU at workbook level
                $wbRow['product_name'] ?? null,
                $totalUsd,
                $cqt > 0 ? 0 : 1 // estimate flag flips off once Sale Per is real
            );
        }

        echo json_encode([
            'success'        => true,
            'pairs_examined' => count($pairs),
            'rows_written'   => $written,
        ]);
        break;

    case 'remove_sku':
        if (empty($input['id'])) {
            echo json_encode(['success' => false, 'error' => 'ID required']);
            break;
        }
        $pdo->prepare("DELETE FROM inventory WHERE id = ?")->execute([$input['id']]);
        echo json_encode(['success' => true]);
        break;

    case 'send_notification':
        $type        = $input['type']         ?? '';
        $clientEmail = $input['client_email'] ?? '';
        $contactName = $input['contact_name'] ?? '';
        $clientName  = $input['client_name']  ?? '';
        $details     = $input['details']      ?? [];
        $rate        = (float)($input['rate'] ?? 7.24);
        $internal    = ['jackson@marketsculpt.com', 'parker@marketsculpt.com'];

        $client_html = $internal_html = $subject = '';
        $portalUrl   = null;

        if ($type === 'quote_ready') {
            $product  = $details['product'] ?? 'your product';
            $subject  = "Your Quote is Ready — {$product}";
            $greeting = $contactName ? "Hi {$contactName}," : "Hi there,";

            // Build flat items list from rfqItems
            $quoteItems = [];
            foreach (($details['rfqItems'] ?? []) as $rfqItem) {
                if (!($rfqItem['item'] ?? '') && !($rfqItem['qty'] ?? 0) && !($rfqItem['priceRmb'] ?? 0)) continue;
                $quoteItems[] = [
                    'product'  => $product,
                    'item'     => $rfqItem['item']     ?? '',
                    'sku'      => $rfqItem['sku']       ?? '',
                    'qty'      => (float)($rfqItem['qty']      ?? 0),
                    'priceRmb' => (float)($rfqItem['priceRmb'] ?? 0),
                    'leadTime' => (string)($rfqItem['leadTime'] ?? ''),
                ];
            }

            $appUrl = $details['app_url'] ?? '';

            // Generate portal token for quote review
            if (!empty($quoteItems)) {
                $portalToken   = bin2hex(random_bytes(32));
                $portalPin     = ms_gen_portal_pin();
                $quoteSnapshot = json_encode([
                    'order' => [
                        'name'        => "Quote — {$product}",
                        'poNumber'    => '',
                        'dateCreated' => date('Y-m-d'),
                        'clientName'  => $clientName,
                        'type'        => 'quote',
                        'appUrl'      => $appUrl,
                    ],
                    'items' => $quoteItems,
                    'rate'  => $rate,
                ]);
                try {
                    ms_ensure_portal_pin_columns($pdo);
                    $pdo->prepare("INSERT INTO portal_tokens (token, order_snapshot, client_name, client_email, pin) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$portalToken, $quoteSnapshot, $clientName, $clientEmail, $portalPin]);
                    $scheme    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host      = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
                    $portalUrl = "{$scheme}://{$host}/portal.php?t={$portalToken}";
                    // Separate email carrying only the PIN (link travels in the
                    // quote email below) so a leaked link alone can't open it.
                    ms_send_portal_pin_email($clientEmail, $clientName, $portalPin, 'Quote');
                } catch (PDOException $e) {
                    $portalUrl = null;
                }
            }

            // Email tables
            $rfq_tbl_client   = !empty($quoteItems) ? ms_order_table_client($quoteItems, $rate)   : '';
            $rfq_tbl_internal = !empty($quoteItems) ? ms_order_table_internal($quoteItems, $rate)  : '';

            // Portal CTA button
            $portal_btn = '';
            if ($portalUrl) {
                $portal_btn = "<div style='text-align:center;margin:32px 0;'>"
                            . "<a href='" . htmlspecialchars($portalUrl) . "' style='display:inline-block;background:#E8751A;color:#fff;font-size:15px;font-weight:700;text-decoration:none;padding:14px 36px;border-radius:8px;letter-spacing:0.01em;'>"
                            . "Review &amp; Approve Your Quote &rarr;"
                            . "</a>"
                            . "<p style='margin:12px 0 0;font-size:12px;color:#9ba3c0;'>This link expires once you approve or request changes.</p>"
                            . "</div>";
            }

            $c_body = "<h1 style='margin:0 0 6px;font-size:26px;font-weight:800;color:#1a1d2e;'>Your Quote is Ready</h1>"
                    . "<p style='margin:0 0 28px;font-size:15px;color:#6b7280;'>We've prepared pricing for your review.</p>"
                    . "<p style='margin:0 0 16px;font-size:15px;color:#374151;line-height:1.7;'>{$greeting}</p>"
                    . "<p style='margin:0 0 4px;font-size:15px;color:#374151;line-height:1.7;'>Your quote for <strong>" . htmlspecialchars($product) . "</strong> is ready. Please find the details below:</p>"
                    . $rfq_tbl_client
                    . $portal_btn
                    . "<p style='margin:16px 0;font-size:15px;color:#374151;line-height:1.7;'>Please review and don't hesitate to reach out with any questions or adjustments.</p>"
                    . "<p style='margin:0;font-size:15px;color:#374151;'>Thanks,<br><strong>Market Sculpt Team</strong></p>";

            $i_detail = [
                ['Client',    htmlspecialchars($clientName)],
                ['Contact',   htmlspecialchars($contactName)],
                ['Product',   htmlspecialchars($product)],
                ['Sent To',   htmlspecialchars($clientEmail)],
            ];
            if ($portalUrl) $i_detail[] = ['Portal Link', '<a href="' . htmlspecialchars($portalUrl) . '" style="color:#E8751A;">' . htmlspecialchars($portalUrl) . '</a>'];
            if ($portalUrl && !empty($portalPin)) $i_detail[] = ['Portal PIN', '<strong style="font-family:monospace;letter-spacing:2px;font-size:15px;">' . htmlspecialchars($portalPin) . '</strong> <span style="color:#9ba3c0;">(emailed to client separately — relay if needed)</span>'];

            $appBtn_quote = $appUrl
                ? "<div style='margin:24px 0 0;'><a href='" . htmlspecialchars($appUrl) . "' style='display:inline-flex;align-items:center;gap:8px;background:#181b26;color:#f0f1f5;font-size:13px;font-weight:700;text-decoration:none;padding:10px 20px;border-radius:8px;border:1px solid #3a3f5c;'>"
                . "<svg width='13' height='13' viewBox='0 0 24 24' fill='none' stroke='#E8751A' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><path d='M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z'/><polyline points='7 10 12 15 17 10'/><line x1='12' y1='15' x2='12' y2='3'/></svg>"
                . "Open Workbook in App &rarr;</a></div>"
                : '';

            $i_body = "<h1 style='margin:0 0 6px;font-size:26px;font-weight:800;color:#1a1d2e;'>Quote Sent — " . htmlspecialchars($product) . "</h1>"
                    . "<p style='margin:0 0 24px;font-size:15px;color:#6b7280;'>Internal notification</p>"
                    . ms_detail_table($i_detail)
                    . $rfq_tbl_internal
                    . $appBtn_quote;

            $client_html   = ms_email_wrap($subject, "Your quote for {$product} is ready to review.", $c_body);
            $internal_html = ms_email_wrap("[Internal] " . $subject, "Quote sent to {$clientName}", $i_body);

        } elseif (in_array($type, ['order_confirmed', 'order_in_production', 'order_complete'])) {
            $order_name = $details['order_name'] ?? 'Your Order';
            $po         = $details['po_number']  ?? '';
            $greeting   = $contactName ? "Hi {$contactName}," : "Hi there,";

            $meta = [
                'order_confirmed'     => ['Order Confirmed',     'Your order has been confirmed and is ready for your review.',  '#27ae60'],
                'order_in_production' => ['Order In Production', 'Your order is now in production.',                             '#E8751A'],
                'order_complete'      => ['Order Complete',      'Your order is complete and ready.',                            '#6b93ff'],
            ][$type];
            [$title, $subtitle, $color] = $meta;
            $subject = "{$title} — {$order_name}";

            // Build flat items list from entries. Each variant
            // becomes its OWN line ("Item — Variant") so the client
            // email + portal show the full breakdown the operator
            // sees in the collapsed Order Sheet. When the workbook
            // carries a Client Quote sale-per-unit, we stuff
            // priceRmb = saleUsdPerUnit × rate so every existing
            // `priceRmb / rate` consumer (email tables, portal)
            // renders the SALE price with zero further changes.
            // Falls back to the raw RFQ priceRmb (cost) when Sale
            // Per hasn't been typed yet.
            $orderItems = [];
            // Parallel client-facing line list for the order-confirmed
            // EMAIL card + its totals. Prefers each entry's per-item
            // Client Price Breakdown ('clientLines') so every line shows
            // its OWN price (margin + allocated shipping baked in) rather
            // than a flat (quote−fees)/qty average. $orderItems itself
            // stays flat for the portal snapshot + internal table.
            $clientCardItems = [];
            $stripNum = function ($v) { return (float)str_replace(',', '', (string)$v); };
            foreach (($details['entries'] ?? []) as $entry) {
                $prod  = $entry['product'] ?? '';
                $saleU = (float)($entry['saleUsdPerUnit'] ?? 0);
                $clientLines = array_filter(
                    is_array($entry['clientLines'] ?? null) ? $entry['clientLines'] : [],
                    function ($l) { return is_array($l); }
                );
                // Client QUOTE lines (combined/kit parent + sub-components,
                // qty-only, NO per-item price). Preferred for the email so we
                // don't expose a per-line-item cost.
                $quoteLines = array_filter(
                    is_array($entry['clientQuoteLines'] ?? null) ? $entry['clientQuoteLines'] : [],
                    function ($l) { return is_array($l); }
                );
                // Count distinct named RFQ items in this workbook. When
                // there's >1, variant labels need to be prefixed with
                // their parent item name ("Large Bag · Blue") so the
                // client can tell which line they're approving. Single-
                // item workbooks just show "Blue" since the product
                // group header already names the parent.
                $namedItems = array_filter(($entry['rfqItems'] ?? []), function ($it) {
                    return is_array($it) && trim((string)($it['item'] ?? '')) !== '';
                });
                $multiItem = count($namedItems) > 1;
                foreach (($entry['rfqItems'] ?? []) as $rfqItem) {
                    if (!($rfqItem['item'] ?? '') && !($rfqItem['qty'] ?? 0) && !($rfqItem['priceRmb'] ?? 0)) continue;
                    $itemName = $rfqItem['item'] ?? '';
                    $sku      = $rfqItem['sku']  ?? '';
                    $lead     = (string)($rfqItem['leadTime'] ?? '');
                    $variants = is_array($rfqItem['variants'] ?? null)
                        ? array_filter($rfqItem['variants'], function ($v) {
                            return is_array($v) && (($v['variant'] ?? '') !== '' || ($v['qty'] ?? '') !== '');
                          })
                        : [];
                    if (!empty($variants)) {
                        foreach ($variants as $v) {
                            $vq = $stripNum($v['qty'] ?? 0);
                            if ($vq <= 0 && ($v['variant'] ?? '') === '') continue;
                            $vCostRmb = $stripNum($v['priceRmb'] ?? 0) ?: $stripNum($rfqItem['priceRmb'] ?? 0);
                            // Label: single-item workbook → variant
                            // name only; multi-item → "Item · Variant"
                            // so the client never has to guess which
                            // parent row this variant belongs to.
                            $vName = ($v['variant'] ?? '') !== '' ? $v['variant'] : 'Variant';
                            $label = ($multiItem && trim((string)$itemName) !== '')
                                ? (trim((string)$itemName) . ' · ' . $vName)
                                : $vName;
                            $row = [
                                'product'   => $prod,
                                'item'      => $label,
                                // 'sub' = descriptor shown under the product
                                // title in the new card: always item name +
                                // variant when both exist ("Parchment Package
                                // · 50 Base/50 Wall").
                                'sub'       => (trim((string)$itemName) !== '' ? trim((string)$itemName) . ' · ' . $vName : $vName),
                                'sku'       => $sku,
                                'qty'       => $vq,
                                'priceRmb'  => $saleU > 0 ? ($saleU * $rate) : $vCostRmb,
                                'leadTime'  => (string)($v['leadTime'] ?? $lead),
                                'isVariant' => true,
                            ];
                            $orderItems[] = $row;
                            if (empty($clientLines) && empty($quoteLines)) $clientCardItems[] = $row;
                        }
                    } else {
                        $iq = $stripNum($rfqItem['qty'] ?? 0);
                        $row = [
                            'product'   => $prod,
                            'item'      => $itemName,
                            'sub'       => trim((string)$itemName),
                            'sku'       => $sku,
                            'qty'       => $iq,
                            'priceRmb'  => $saleU > 0 ? ($saleU * $rate) : $stripNum($rfqItem['priceRmb'] ?? 0),
                            'leadTime'  => $lead,
                            'isVariant' => false,
                        ];
                        $orderItems[] = $row;
                        if (empty($clientLines) && empty($quoteLines)) $clientCardItems[] = $row;
                    }
                }
                // Client-card rows. PREFERRED: Client QUOTE lines — a
                // combined/kit parent at its Sale Per + total, then its
                // sub-components as qty-only rows (isSub, no price). This
                // avoids exposing a per-line-item cost. Fallback: the
                // per-item Client Price Breakdown. Else: the flat rows
                // pushed above already populated $clientCardItems.
                if (!empty($quoteLines)) {
                    foreach ($quoteLines as $ln) {
                        $lq   = $stripNum($ln['qty'] ?? 0);
                        $lu   = (float)($ln['saleUnit'] ?? 0);
                        $lt   = (float)($ln['lineTotal'] ?? 0);
                        $name = trim((string)($ln['name'] ?? ''));
                        $kind = (string)($ln['kind'] ?? 'line');
                        $subs = array_filter(is_array($ln['subs'] ?? null) ? $ln['subs'] : [], function ($s) { return is_array($s); });
                        $clientCardItems[] = [
                            'product'    => $prod,
                            'item'       => $name !== '' ? $name : $prod,
                            'sub'        => ($name !== '' && $name !== $prod) ? $name : '',
                            'sku'        => (string)($ln['sku'] ?? ''),
                            'qty'        => $lq,
                            // Carry the committed line total so the amount is
                            // exact (qty × unit can drift a cent on kits).
                            'lineTotal'  => $lt,
                            'priceRmb'   => $lu > 0 ? ($lu * $rate) : 0,
                            'leadTime'   => '',
                            'isVariant'  => false,
                            'combinedN'  => ($kind === 'kit' && count($subs)) ? count($subs) : 0,
                        ];
                        foreach ($subs as $s) {
                            $clientCardItems[] = [
                                'product'   => '',
                                'item'      => trim((string)($s['name'] ?? '')) !== '' ? trim((string)$s['name']) : '(unnamed)',
                                'sub'       => '',
                                'sku'       => (string)($s['sku'] ?? ''),
                                'qty'       => $stripNum($s['qty'] ?? 0),
                                'priceRmb'  => 0,
                                'leadTime'  => '',
                                'isVariant' => false,
                                'isSub'     => true,
                            ];
                        }
                    }
                } elseif (!empty($clientLines)) {
                    foreach ($clientLines as $ln) {
                        $lq   = $stripNum($ln['qty'] ?? 0);
                        $lu   = (float)($ln['clientUnit'] ?? 0);
                        $name = trim((string)($ln['name'] ?? ''));
                        $clientCardItems[] = [
                            'product'   => $prod,
                            'item'      => $name !== '' ? $name : $prod,
                            'sub'       => ($name !== '' && $name !== $prod) ? $name : '',
                            'sku'       => (string)($ln['sku'] ?? ''),
                            'qty'       => $lq,
                            'priceRmb'  => $lu > 0 ? ($lu * $rate) : 0,
                            'leadTime'  => '',
                            'isVariant' => false,
                        ];
                    }
                }
                // After this workbook's RFQ items, append any applied
                // fees as their own line items. Each fee row has
                // 'isFee' => true so the email/portal table renderer
                // can style them differently. 'feeBilled' flips to
                // false when the operator marked the fee Complimentary
                // in the Order Sheet — the renderer shows $0.00 + a
                // Complimentary tag so the client sees the value-add.
                foreach (($entry['fees'] ?? []) as $f) {
                    $billed = !empty($f['billed']);
                    $feeRow = [
                        'product'    => $prod,
                        'item'       => (string)($f['label'] ?? 'Fee'),
                        'feeDesc'    => (string)($f['desc']  ?? ''),
                        'sku'        => '',
                        'qty'        => 0,
                        'priceRmb'   => 0,
                        'leadTime'   => '',
                        'isVariant'  => false,
                        'isFee'      => true,
                        'feeBilled'  => $billed,
                        'feeUsd'     => $billed ? (float)($f['usd'] ?? 0) : 0,
                        'feeUsdFull' => (float)($f['usd'] ?? 0),
                    ];
                    $orderItems[]     = $feeRow;
                    $clientCardItems[] = $feeRow;
                }
            }
            // Email client card + its totals render from the per-item
            // list; if no breakdown ever populated it, fall back to the
            // flat $orderItems so the email is never empty.
            if (empty($clientCardItems)) $clientCardItems = $orderItems;

            // Generate portal token for order_confirmed
            $appUrl = $details['app_url'] ?? '';
            if ($type === 'order_confirmed' && !empty($orderItems)) {
                $portalToken  = bin2hex(random_bytes(32));
                $portalPin    = ms_gen_portal_pin();
                $orderSnapshot = json_encode([
                    'order' => [
                        'name'        => $order_name,
                        'poNumber'    => $po,
                        'dateCreated' => date('Y-m-d'),
                        'clientName'  => $clientName,
                        'appUrl'      => $appUrl,
                    ],
                    'items' => $orderItems,
                    'rate'  => $rate,
                ]);
                try {
                    ms_ensure_portal_pin_columns($pdo);
                    $pdo->prepare("INSERT INTO portal_tokens (token, order_snapshot, client_name, client_email, pin) VALUES (?, ?, ?, ?, ?)")
                        ->execute([$portalToken, $orderSnapshot, $clientName, $clientEmail, $portalPin]);
                    $scheme    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host      = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
                    $portalUrl = "{$scheme}://{$host}/portal.php?t={$portalToken}";
                    // Separate email carrying only the PIN (the link travels in
                    // the order-confirmed email below).
                    ms_send_portal_pin_email($clientEmail, $clientName, $portalPin, 'Order');
                } catch (PDOException $e) {
                    $portalUrl = null;
                }
            }

            // Client order table
            $order_tbl_client = !empty($orderItems) ? ms_order_table_client($orderItems, $rate) : '';

            // Internal order table (with RMB + lead time)
            $order_tbl_internal = !empty($orderItems) ? ms_order_table_internal($orderItems, $rate) : '';

            // Soft status pill — tinted background, matching dot, sentence
            // case (e.g. "● Order confirmed").
            $badgeMap = [
                'order_confirmed'     => ['#ecfdf3', '#15803d', '#22c55e', 'Order confirmed'],
                'order_in_production' => ['#fff7ed', '#9a3412', '#E8751A', 'Order in production'],
                'order_complete'      => ['#eff6ff', '#1d4ed8', '#3b82f6', 'Order complete'],
            ];
            [$bBg, $bFg, $bDot, $bLabel] = $badgeMap[$type] ?? ['#f1f5f9', '#475569', '#94a3b8', $title];
            $badge = "<div style='margin:0 0 16px;'><span style='display:inline-flex;align-items:center;gap:7px;background:{$bBg};color:{$bFg};font-size:12px;font-weight:700;padding:5px 13px;border-radius:20px;'><span style='width:7px;height:7px;border-radius:50%;background:{$bDot};'></span>{$bLabel}</span></div>";

            // Inline status sentence shown under the greeting headline.
            $statusSentence = [
                'order_confirmed'     => 'Your order is confirmed.',
                'order_in_production' => 'Your order is now in production.',
                'order_complete'      => 'Your order is complete.',
            ][$type] ?? '';
            $poBit = $po ? " (PO: " . htmlspecialchars($po) . ")" : '';
            $intro_sentence = "Here's an update on <strong style='color:#1a1d2e;'>" . htmlspecialchars($order_name) . "</strong>{$poBit}. {$statusSentence} The details are below.";

            // Totals for the summary card.
            $t_products = count($details['entries'] ?? []);
            $t_line = 0; $t_itemsSub = 0.0; $t_feesBilled = 0.0; $t_comp = 0.0;
            foreach ($clientCardItems as $oi) {
                if (!empty($oi['isSub'])) continue; // sub-components: no price, not a billable line
                if (!empty($oi['isFee'])) {
                    if (!empty($oi['feeBilled'])) $t_feesBilled += (float)($oi['feeUsd'] ?? 0);
                    else                          $t_comp       += (float)($oi['feeUsdFull'] ?? 0);
                } else {
                    // Prefer the committed line total (exact) over qty × unit.
                    if (isset($oi['lineTotal']) && (float)$oi['lineTotal'] > 0) {
                        $t_itemsSub += (float)$oi['lineTotal'];
                    } else {
                        $q = (float)($oi['qty'] ?? 0); $pr = (float)($oi['priceRmb'] ?? 0);
                        if ($q > 0 && $pr > 0 && $rate > 0) $t_itemsSub += ($pr / $rate) * $q;
                    }
                    $t_line++;
                }
            }
            $totals_card = ms_order_totals_card([
                'products'      => $t_products,
                'lineItems'     => $t_line,
                'itemsSubtotal' => $t_itemsSub,
                'feesSubtotal'  => $t_feesBilled,
                'comp'          => $t_comp,
                'grand'         => $t_itemsSub + $t_feesBilled,
            ]);

            $detail_rows = [['Order', htmlspecialchars($order_name)]];
            if ($po) $detail_rows[] = ['PO Number', htmlspecialchars($po)];

            // Portal CTA button for client email
            $portal_btn = '';
            if ($portalUrl && $type === 'order_confirmed') {
                $portal_btn = "<div style='text-align:center;margin:32px 0 12px;'>"
                            . "<a href='" . htmlspecialchars($portalUrl) . "' style='display:inline-block;background:#E8751A;color:#fff;font-size:15px;font-weight:700;text-decoration:none;padding:14px 36px;border-radius:8px;letter-spacing:0.01em;'>"
                            . "View &amp; Approve Your Order &rarr;"
                            . "</a>"
                            . "<p style='margin:12px 0 0;font-size:12px;color:#9ba3c0;'>This link expires once you approve or request changes.</p>"
                            . "</div>";
            }

            // Live tracking CTA — auto-attached when the order is confirmed
            // so the client can follow it from Ordered → Delivered. The
            // frontend mints a persistent per-order tracking token and
            // passes its URL as `tracking_url`.
            $tracking_btn = '';
            $trackingUrl  = $input['tracking_url'] ?? '';
            if ($trackingUrl && $type === 'order_confirmed') {
                $tracking_btn = "<div style='text-align:center;margin:0 0 28px;'>"
                              . "<a href='" . htmlspecialchars($trackingUrl) . "' style='display:inline-block;background:#181b26;color:#f0f1f5;font-size:14px;font-weight:700;text-decoration:none;padding:12px 30px;border-radius:8px;border:1px solid #3a3f5c;'>"
                              . "&#128230; Track Your Order &rarr;"
                              . "</a>"
                              . "<p style='margin:10px 0 0;font-size:12px;color:#9ba3c0;'>A live page — watch your order move from Ordered to Delivered.</p>"
                              . "</div>";
            }

            $msg_map = [
                'order_confirmed'     => "We're pleased to let you know your order is confirmed. Please review the details below and approve or request any changes.",
                'order_in_production' => "Great news — your order is now in production. We'll keep you updated as it progresses.",
                'order_complete'      => "Your order is complete! Please reach out if you have any questions about delivery or next steps.",
            ];
            $msg = $msg_map[$type] ?? '';

            $c_body = $badge
                    . "<h1 style='margin:0 0 10px;font-size:26px;font-weight:800;color:#1a1d2e;'>" . htmlspecialchars($greeting) . "</h1>"
                    . "<p style='margin:0 0 4px;font-size:15px;color:#374151;line-height:1.7;'>{$intro_sentence}</p>"
                    . "<div style='border-top:1px solid #eef0f4;margin:22px 0 16px;'></div>"
                    . "<div style='font-size:14px;font-weight:700;color:#1a1d2e;margin:0 0 2px;'>Order details</div>"
                    . ms_order_card_client($clientCardItems, $rate)
                    . $totals_card
                    . $portal_btn
                    . $tracking_btn
                    . "<div style='border-top:1px solid #eef0f4;margin:24px 0 0;padding:16px 0 0;'><p style='margin:0;font-size:13.5px;color:#6b7280;'>Questions about this order? Just reply to this email.</p></div>";

            $i_detail = [
                ['Client',     htmlspecialchars($clientName)],
                ['Contact',    htmlspecialchars($contactName)],
                ['Sent To',    htmlspecialchars($clientEmail)],
                ['Order',      htmlspecialchars($order_name)],
            ];
            if ($po) $i_detail[] = ['PO Number', htmlspecialchars($po)];
            if ($portalUrl) $i_detail[] = ['Portal Link', '<a href="' . htmlspecialchars($portalUrl) . '" style="color:#E8751A;">' . htmlspecialchars($portalUrl) . '</a>'];
            if ($portalUrl && !empty($portalPin)) $i_detail[] = ['Portal PIN', '<strong style="font-family:monospace;letter-spacing:2px;font-size:15px;">' . htmlspecialchars($portalPin) . '</strong> <span style="color:#9ba3c0;">(emailed to client separately — relay if needed)</span>'];

            $appBtn_order = $appUrl
                ? "<div style='margin:24px 0 0;'><a href='" . htmlspecialchars($appUrl) . "' style='display:inline-flex;align-items:center;gap:8px;background:#181b26;color:#f0f1f5;font-size:13px;font-weight:700;text-decoration:none;padding:10px 20px;border-radius:8px;border:1px solid #3a3f5c;'>"
                . "<svg width='13' height='13' viewBox='0 0 24 24' fill='none' stroke='#E8751A' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><path d='M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z'/><polyline points='7 10 12 15 17 10'/><line x1='12' y1='15' x2='12' y2='3'/></svg>"
                . "Open Order in App &rarr;</a></div>"
                : '';

            $i_body = $badge
                    . "<h1 style='margin:0 0 6px;font-size:26px;font-weight:800;color:#1a1d2e;'>" . htmlspecialchars($order_name) . "</h1>"
                    . "<p style='margin:0 0 24px;font-size:15px;color:#6b7280;'>Internal — client has been notified.</p>"
                    . ms_detail_table($i_detail)
                    . $order_tbl_internal
                    . $appBtn_order;

            $client_html   = ms_email_wrap($subject, $subtitle, $c_body);
            $internal_html = ms_email_wrap("[Internal] " . $subject, "Sent to {$clientName}", $i_body);
        } else {
            echo json_encode(['success' => false, 'error' => 'Unknown notification type']);
            break;
        }

        $results = [];
        if ($clientEmail) $results['client'] = ms_smtp_send([$clientEmail], $subject, $client_html);
        $results['internal'] = ms_smtp_send($internal, '[Internal] ' . $subject, $internal_html);
        $ok = (!$clientEmail || ($results['client']['ok'] ?? false)) && ($results['internal']['ok'] ?? false);
        $resp = ['success' => $ok, 'results' => $results];
        if ($portalUrl)    $resp['portal_url']   = $portalUrl;
        if (isset($portalToken)) $resp['portal_token'] = $portalToken;
        echo json_encode($resp);
        break;

    case 'ai_text_action':
        // Powers the ✨ AI button on every rich-text field. Receives the
        // current textarea text plus an `action` key, picks an
        // appropriate system prompt, and proxies to Anthropic Claude.
        // The response replaces the field's text on the frontend.
        $text   = (string)($input['text']   ?? '');
        $action = (string)($input['action'] ?? '');
        $custom = trim((string)($input['prompt'] ?? ''));
        $promptMap = [
            'improve'        => 'Improve this text — clearer, better-flowing, more polished — but keep the meaning, detail, and tone intact. Return ONLY the improved text, nothing else.',
            'shorter'        => 'Make this text more concise. Keep all key information; cut filler. Return ONLY the rewritten text, nothing else.',
            'expand'         => 'Expand this text with more useful detail and helpful context. Stay accurate; do not invent specifics. Return ONLY the expanded text, nothing else.',
            'fix_grammar'    => 'Fix grammar, spelling, and punctuation. Keep the meaning, voice, and tone unchanged. Return ONLY the corrected text, nothing else.',
            'professional'   => 'Rewrite this text in a clear, professional, business-appropriate tone. Preserve the substance. Return ONLY the rewritten text, nothing else.',
            'bullet_summary' => 'Summarize this text as a tight bulleted list. Use \"- \" markers. Return ONLY the bullet list, nothing else.',
        ];
        $instruction = $promptMap[$action] ?? '';
        if ($action === 'custom') {
            if ($custom === '') {
                echo json_encode(['success' => false, 'error' => 'Custom prompt is empty.']);
                break;
            }
            $instruction = $custom . "\n\nReturn ONLY the result, nothing else.";
        } elseif ($instruction === '') {
            echo json_encode(['success' => false, 'error' => "Unknown action: {$action}"]);
            break;
        }
        if (trim($text) === '' && $action !== 'custom') {
            echo json_encode(['success' => false, 'error' => 'No text to act on.']);
            break;
        }
        // System prompt sets the agent persona once; user message is
        // the instruction + the source text. Keeping them separate
        // lets the model treat the instruction as authoritative.
        $system = "You are a helpful editor for a product-quoting workbook. You rewrite, shorten, expand, or fix text exactly as requested. Always return only the rewritten text — no preamble, no commentary, no quotes around the result.";
        $userMsg = $instruction . "\n\n---\n\n" . $text;
        $r = ms_anthropic_send($system, $userMsg, 2048);
        if (!($r['ok'] ?? false)) {
            echo json_encode([
                'success' => false,
                'error'   => $r['error'] ?? 'AI request failed',
                'detail'  => $r['detail'] ?? null,
            ]);
            break;
        }
        echo json_encode(['success' => true, 'text' => $r['text']]);
        break;

    case 'notify_watchers':
        // Per-step milestone notification: the workbook has just advanced
        // past `step_key`, so email everyone the operator tagged as a
        // watcher for that step. Emails resolved from the users table
        // by display_name. Watchers without an email on file are
        // skipped silently — frontend already filters them out, this
        // is just a server-side safety net.
        $wbId         = (int)($input['workbook_id'] ?? 0);
        $stepKey      = (string)($input['step_key']     ?? '');
        $stepLabel    = (string)($input['step_label']   ?? $stepKey);
        $productName  = (string)($input['product_name'] ?? 'Workbook');
        $clientName   = (string)($input['client_name']  ?? '');
        $appUrl       = (string)($input['app_url']      ?? '');
        $watcherNames = array_values(array_filter(array_map('strval', (array)($input['watchers'] ?? []))));

        if (!$wbId || $stepKey === '' || empty($watcherNames)) {
            echo json_encode(['success' => false, 'error' => 'workbook_id, step_key, watchers required']);
            break;
        }

        // Resolve emails, phones AND user IDs from the users table:
        //   • email   → SMTP delivery
        //   • phone   → Twilio SMS delivery
        //   • user id → in-app notifications queue (browser pop-ups)
        $placeholders = implode(',', array_fill(0, count($watcherNames), '?'));
        $stmt = $pdo->prepare("SELECT id, display_name, email, phone FROM users
                               WHERE display_name IN ($placeholders)");
        $stmt->execute($watcherNames);
        $emailByName = [];
        $phoneByName = [];
        $idByName    = [];
        while ($row = $stmt->fetch()) {
            $idByName[$row['display_name']] = (int)$row['id'];
            if (!empty($row['email'])) $emailByName[$row['display_name']] = $row['email'];
            if (!empty($row['phone'])) $phoneByName[$row['display_name']] = $row['phone'];
        }
        $recipients = [];
        foreach ($watcherNames as $n) { if (!empty($emailByName[$n])) $recipients[] = $emailByName[$n]; }
        $recipients = array_values(array_unique($recipients));

        // Insert in-app notifications for every watcher we know about
        // (even ones with no email/phone). Browser notifications are
        // bonus — they don't require any contact info on file.
        $notifTitle = "Now at: {$stepLabel} — {$productName}";
        $notifBody  = "{$clientName} / {$productName} just moved into {$stepLabel}.";
        try {
            $insertNotif = $pdo->prepare(
                "INSERT INTO notifications (user_id, kind, title, body, url) VALUES (?, 'watcher_milestone', ?, ?, ?)"
            );
            foreach ($watcherNames as $n) {
                $uid = $idByName[$n] ?? 0;
                if ($uid) $insertNotif->execute([$uid, $notifTitle, $notifBody, $appUrl ?: null]);
            }
        } catch (PDOException $e) { /* swallow — emails/sms still sent */ }

        // ── SMS delivery (Twilio) ──────────────────────────────────────
        // Sends one SMS per watcher with a phone on file. Body is short
        // and informational — links would burn segments without much
        // upside since the recipient probably opens email/app anyway.
        $smsResults = [];
        $smsSent    = 0;
        if (ms_sms_configured()) {
            $smsBody = "Market Sculpt: {$clientName} / {$productName} just moved into \"{$stepLabel}\".";
            foreach ($watcherNames as $n) {
                $ph = $phoneByName[$n] ?? '';
                if ($ph === '') continue;
                $r = ms_sms_send($ph, $smsBody);
                $smsResults[$n] = ['ok' => !empty($r['ok']), 'http' => $r['http'] ?? null];
                if (!empty($r['ok'])) $smsSent++;
            }
        }

        if (empty($recipients)) {
            echo json_encode([
                'success'           => true,
                'recipients'        => [],
                'count'             => 0,
                'sms_sent'          => $smsSent,
                'sms_results'       => $smsResults,
                'browser_notified'  => count(array_filter(array_map(fn($n) => $idByName[$n] ?? 0, $watcherNames))),
                'attempted_names'   => $watcherNames,
                'note'              => 'No emails on file — browser/SMS notifications enqueued only.',
            ]);
            break;
        }

        $subject = "Now at: {$stepLabel} — {$productName} ({$clientName})";
        $clientNameSafe  = htmlspecialchars($clientName);
        $productSafe     = htmlspecialchars($productName);
        $stepLabelSafe   = htmlspecialchars($stepLabel);
        $appUrlSafe      = htmlspecialchars($appUrl);

        $appBtn = $appUrl !== ''
            ? "<div style='text-align:center;margin:32px 0;'>"
            . "<a href='{$appUrlSafe}' style='display:inline-block;background:#E8751A;color:#fff;font-size:15px;font-weight:700;text-decoration:none;padding:14px 32px;border-radius:8px;letter-spacing:0.01em;'>"
            . "Open Workbook &rarr;"
            . "</a></div>"
            : '';

        $watcherListSafe = implode(', ', array_map('htmlspecialchars', $watcherNames));

        $body = "<div style='margin-bottom:18px;'><span style='background:#dcfce7;color:#16a34a;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;padding:5px 14px;border-radius:20px;'>Now at this stage</span></div>"
              . "<h1 style='margin:0 0 6px;font-size:24px;font-weight:800;color:#1a1d2e;'>{$stepLabelSafe}</h1>"
              . "<p style='margin:0 0 20px;font-size:15px;color:#6b7280;'>The workbook for <strong>{$productSafe}</strong> ({$clientNameSafe}) just moved into <strong>{$stepLabelSafe}</strong>. This is your heads-up that work on this stage is starting now.</p>"
              . ms_detail_table([
                  ['Client',         $clientNameSafe],
                  ['Product',        $productSafe],
                  ['Current stage',  $stepLabelSafe],
                  ['Tagged',         $watcherListSafe],
              ])
              . $appBtn
              . "<p style='margin:18px 0 0;font-size:13px;color:#9ba3c0;line-height:1.6;'>You were tagged as a watcher for this stage. This is a one-time alert — re-tag yourself on a future stage if you want to be notified again.</p>"
              . "<p style='margin:14px 0 0;font-size:14px;color:#374151;'>— Market Sculpt Workbook</p>";

        $html   = ms_email_wrap($subject, "Now at: {$stepLabel}", $body);
        $result = ms_smtp_send($recipients, $subject, $html);

        echo json_encode([
            'success'        => $result['ok'] ?? false,
            'recipients'     => $recipients,
            'count'          => count($recipients),
            'sms_sent'       => $smsSent,
            'sms_results'    => $smsResults,
            'sms_configured' => ms_sms_configured(),
            'error'          => $result['error'] ?? null,
        ]);
        break;

    case 'create_intake_token':
        // Operator-initiated: create a one-time intake link for a client and
        // email it to the address on file. The recipient lands on intake.php,
        // fills the Product Overview + RFQ Line Items, and submits — which
        // creates a draft workbook with a Pending Review flag (handled in
        // intake.php). Token expires after 30 days OR on first successful
        // submission, whichever comes first.
        $clientId = (int)($input['client_id'] ?? 0);
        if (!$clientId) {
            echo json_encode(['success' => false, 'error' => 'Client ID required']);
            break;
        }
        // Pull canonical client info from DB (don't trust whatever the client
        // sent — emails go to the address on file, not whatever the operator
        // passes in).
        $cstmt = $pdo->prepare("SELECT name, email, primary_contact FROM clients WHERE id = ? AND deleted_at IS NULL");
        $cstmt->execute([$clientId]);
        $client = $cstmt->fetch();
        if (!$client) {
            echo json_encode(['success' => false, 'error' => 'Client not found']);
            break;
        }
        $clientName  = (string)$client['name'];
        $clientEmail = trim((string)($client['email'] ?? ''));
        $contactName = trim((string)($client['primary_contact'] ?? ''));

        if ($clientEmail === '') {
            echo json_encode(['success' => false, 'error' => 'No email on file for this client. Add one in Client Details first.']);
            break;
        }
        if (!filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'error' => 'Invalid email on file: ' . $clientEmail]);
            break;
        }

        $intakeToken = bin2hex(random_bytes(32));
        $createdBy   = (int)($sessionUser['id'] ?? 0);

        try {
            $pdo->prepare("INSERT INTO intake_tokens
                (token, client_id, client_name, client_email, contact_name, created_by, expires_at)
                VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))")
                ->execute([$intakeToken, $clientId, $clientName, $clientEmail, $contactName, $createdBy ?: null]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Could not create intake link: ' . $e->getMessage()]);
            break;
        }

        $scheme    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host      = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
        $intakeUrl = "{$scheme}://{$host}/intake.php?t={$intakeToken}";

        $greeting = $contactName ? "Hi {$contactName}," : "Hi there,";
        $subject  = "Quote Request — {$clientName}";

        $cta_btn = "<div style='text-align:center;margin:32px 0;'>"
                 . "<a href='" . htmlspecialchars($intakeUrl) . "' style='display:inline-block;background:#E8751A;color:#fff;font-size:15px;font-weight:700;text-decoration:none;padding:14px 36px;border-radius:8px;letter-spacing:0.01em;'>"
                 . "Start Your Quote Request &rarr;"
                 . "</a>"
                 . "<p style='margin:12px 0 0;font-size:12px;color:#9ba3c0;'>This link is one-time use and expires in 30 days.</p>"
                 . "</div>";

        $c_body = "<h1 style='margin:0 0 6px;font-size:26px;font-weight:800;color:#1a1d2e;'>Tell us about your product</h1>"
                . "<p style='margin:0 0 28px;font-size:15px;color:#6b7280;'>We&rsquo;ll prepare a quote for you.</p>"
                . "<p style='margin:0 0 16px;font-size:15px;color:#374151;line-height:1.7;'>" . htmlspecialchars($greeting) . "</p>"
                . "<p style='margin:0 0 16px;font-size:15px;color:#374151;line-height:1.7;'>"
                . "Click the button below to share details on what you&rsquo;d like quoted. You&rsquo;ll be asked to fill in a quick product overview and the items you&rsquo;d like priced. Once you submit, our team will review and follow up with pricing."
                . "</p>"
                . $cta_btn
                . "<p style='margin:24px 0 0;font-size:14px;color:#6b7280;line-height:1.7;'>If the button above doesn&rsquo;t work, copy and paste this link into your browser:<br>"
                . "<span style='word-break:break-all;color:#374151;'>" . htmlspecialchars($intakeUrl) . "</span></p>"
                . "<p style='margin:24px 0 0;font-size:15px;color:#374151;'>Thanks,<br><strong>Market Sculpt Team</strong></p>";

        $i_detail = [
            ['Client',  htmlspecialchars($clientName)],
            ['Contact', htmlspecialchars($contactName ?: '—')],
            ['Sent To', htmlspecialchars($clientEmail)],
            ['Expires', '30 days from now'],
            ['Intake Link', '<a href="' . htmlspecialchars($intakeUrl) . '" style="color:#E8751A;">' . htmlspecialchars($intakeUrl) . '</a>'],
        ];
        $i_body = "<h1 style='margin:0 0 6px;font-size:26px;font-weight:800;color:#1a1d2e;'>Quote Request Sent</h1>"
                . "<p style='margin:0 0 24px;font-size:15px;color:#6b7280;'>An intake link has been emailed to the client.</p>"
                . ms_detail_table($i_detail);

        $client_html   = ms_email_wrap($subject, "Tell us about your product so we can prepare a quote.", $c_body);
        $internal_html = ms_email_wrap("[Internal] " . $subject, "Intake link sent to {$clientName}", $i_body);

        $internal = ['jackson@marketsculpt.com', 'parker@marketsculpt.com'];
        $clientResult   = ms_smtp_send([$clientEmail], $subject, $client_html);
        $internalResult = ms_smtp_send($internal, '[Internal] ' . $subject, $internal_html);
        $ok = ($clientResult['ok'] ?? false) && ($internalResult['ok'] ?? false);

        echo json_encode([
            'success'    => $ok,
            'intake_url' => $intakeUrl,
            'token'      => $intakeToken,
            'results'    => ['client' => $clientResult, 'internal' => $internalResult],
        ]);
        break;

    case 'list_intake_tokens':
        // Returns active intake tokens for a single client (used by the
        // Client Details card to show "Pending — sent X days ago" state on
        // the button after the operator clicks it). Optional client_id filter.
        $cid = (int)($input['client_id'] ?? 0);
        if ($cid) {
            $stmt = $pdo->prepare("SELECT token, client_id, client_email, contact_name, status, created_at, expires_at, submitted_at, submitted_workbook_id
                                   FROM intake_tokens WHERE client_id = ? ORDER BY created_at DESC LIMIT 50");
            $stmt->execute([$cid]);
        } else {
            $stmt = $pdo->query("SELECT token, client_id, client_name, client_email, contact_name, status, created_at, expires_at, submitted_at, submitted_workbook_id
                                 FROM intake_tokens ORDER BY created_at DESC LIMIT 200");
        }
        echo json_encode(['success' => true, 'data' => $stmt->fetchAll()]);
        break;

    case 'check_portal_status':
        // Returns { token => status } for all known tokens passed in
        $rawTokens = (array)($input['tokens'] ?? []);
        $tokens    = array_values(array_filter(array_map('strval', $rawTokens)));
        if (empty($tokens)) { echo json_encode([]); break; }
        $placeholders = implode(',', array_fill(0, count($tokens), '?'));
        $stmt = $pdo->prepare("SELECT token, status FROM portal_tokens WHERE token IN ($placeholders)");
        $stmt->execute($tokens);
        $statusMap = [];
        while ($row = $stmt->fetch()) { $statusMap[$row['token']] = $row['status']; }
        echo json_encode($statusMap);
        break;

    case 'get_pending_changes':
        // Returns all portal_tokens with status=changes_requested,
        // with enough info to match against local orders (no token required up front)
        $stmt = $pdo->query("SELECT token, client_name, order_snapshot FROM portal_tokens WHERE status = 'changes_requested'");
        $pending = [];
        while ($row = $stmt->fetch()) {
            $snap = json_decode($row['order_snapshot'], true) ?: [];
            $pending[] = [
                'token'       => $row['token'],
                'client_name' => $row['client_name'],
                'order_name'  => $snap['order']['name'] ?? '',
            ];
        }
        echo json_encode($pending);
        break;

    case 'get_change_request':
        // Returns the full change request detail for an order.
        // Accepts: { token } OR { client_name, order_name }
        $tokenIn     = $input['token']       ?? null;
        $clNameIn    = $input['client_name']  ?? null;
        $orderNameIn = $input['order_name']   ?? null;
        $crRow       = null;

        if ($tokenIn) {
            $s = $pdo->prepare("SELECT * FROM portal_tokens WHERE token = ? AND status = 'changes_requested'");
            $s->execute([$tokenIn]);
            $crRow = $s->fetch();
        } elseif ($clNameIn) {
            // Fetch all changes_requested for this client, match by order name in snapshot
            $s = $pdo->prepare("SELECT * FROM portal_tokens WHERE client_name = ? AND status = 'changes_requested' ORDER BY created_at DESC");
            $s->execute([$clNameIn]);
            while ($candidate = $s->fetch()) {
                $snap      = json_decode($candidate['order_snapshot'], true) ?: [];
                $snapName  = $snap['order']['name'] ?? '';
                if (!$orderNameIn || $snapName === $orderNameIn) { $crRow = $candidate; break; }
            }
        }

        if (!$crRow) { echo json_encode(['success' => false, 'error' => 'No active change request found']); break; }
        $crSnap = json_decode($crRow['order_snapshot'], true) ?: [];
        echo json_encode([
            'success'        => true,
            'line_changes'   => json_decode($crRow['line_changes'] ?? '[]', true) ?: [],
            'client_comment' => $crRow['client_comment'] ?? '',
            'client_name'    => $crRow['client_name'],
            'client_email'   => $crRow['client_email'],
            'items'          => $crSnap['items'] ?? [],
            'submitted_at'   => $crRow['created_at'],
        ]);
        break;

    case 'get_app_state':
        // Retrieve a shared key-value entry (e.g. orders, shipments). Now
        // also returns `rev` so the client can base an optimistic-
        // concurrency save on the version it actually read.
        $stateKey = $input['key'] ?? '';
        if (!$stateKey) { echo json_encode(['success' => false, 'error' => 'key required']); break; }
        $stmtGAS = $pdo->prepare("SELECT value_json, rev FROM app_state WHERE key_name = ?");
        $stmtGAS->execute([$stateKey]);
        $rowGAS = $stmtGAS->fetch();
        echo json_encode([
            'success' => true,
            'value'   => $rowGAS ? $rowGAS['value_json'] : null,
            'rev'     => $rowGAS ? (int)$rowGAS['rev'] : 0,
        ]);
        break;

    case 'save_app_state':
        // Upsert a shared key-value entry. Two modes:
        //   • base_rev supplied → optimistic concurrency. The write only
        //     lands if the row's rev still equals base_rev (nobody saved
        //     in between). On mismatch we return the CURRENT value + rev so
        //     the client can merge its change on top and retry — this is
        //     what stops one session's full-blob save from silently wiping
        //     an order/shipment another session just added.
        //   • base_rev absent → legacy unconditional upsert (unchanged
        //     behavior), so any caller that hasn't adopted rev tracking
        //     still works. Never makes saving worse than before.
        // Either way, the PRIOR blob is snapshotted to app_state_revisions
        // first, so a clobber is always recoverable.
        $stateKey = $input['key']   ?? '';
        $stateVal = $input['value'] ?? null;
        if (!$stateKey) { echo json_encode(['success' => false, 'error' => 'key required']); break; }
        $hasBaseRev = array_key_exists('base_rev', $input) && $input['base_rev'] !== null && $input['base_rev'] !== '';
        $baseRev    = $hasBaseRev ? (int)$input['base_rev'] : null;
        $asChangedBy = $input['changed_by'] ?? ($_SESSION['username'] ?? '');

        // Snapshot helper — archives the prior blob (deduped against the
        // most recent snapshot), keeping the last 40 per key.
        $asSnapshot = function ($prevJson, $prevRev) use ($pdo, $stateKey, $asChangedBy) {
            if ($prevJson === null || $prevJson === '' || $prevJson === 'null') return;
            $last = $pdo->prepare("SELECT value_json FROM app_state_revisions WHERE key_name = ? ORDER BY id DESC LIMIT 1");
            $last->execute([$stateKey]);
            $lastRow = $last->fetch();
            if ($lastRow && $lastRow['value_json'] === $prevJson) return; // no change since last snapshot
            $pdo->prepare("INSERT INTO app_state_revisions (key_name, value_json, rev, changed_by) VALUES (?, ?, ?, ?)")
                ->execute([$stateKey, $prevJson, (int)$prevRev, $asChangedBy ?: 'auto']);
            // Trim history to the newest 40 for this key.
            $pdo->prepare("DELETE FROM app_state_revisions WHERE key_name = ? AND id NOT IN (
                SELECT id FROM (SELECT id FROM app_state_revisions WHERE key_name = ? ORDER BY id DESC LIMIT 40) t
            )")->execute([$stateKey, $stateKey]);
        };

        // Read current row (value + rev) once.
        $curStmt = $pdo->prepare("SELECT value_json, rev FROM app_state WHERE key_name = ?");
        $curStmt->execute([$stateKey]);
        $curRow = $curStmt->fetch();

        if (!$curRow) {
            // First write for this key — nothing to conflict with.
            $pdo->prepare("INSERT INTO app_state (key_name, value_json, rev) VALUES (?, ?, 1)")
                ->execute([$stateKey, $stateVal]);
            echo json_encode(['success' => true, 'rev' => 1]);
            break;
        }

        if ($hasBaseRev) {
            if ((int)$curRow['rev'] !== $baseRev) {
                // Someone saved in between — hand back the current state so
                // the client can merge + retry. No write happens.
                echo json_encode([
                    'success'       => false,
                    'conflict'      => true,
                    'current_value' => $curRow['value_json'],
                    'current_rev'   => (int)$curRow['rev'],
                ]);
                break;
            }
            $asSnapshot($curRow['value_json'], (int)$curRow['rev']);
            $newRev = $baseRev + 1;
            $upd = $pdo->prepare("UPDATE app_state SET value_json = ?, rev = ?, updated_at = NOW() WHERE key_name = ? AND rev = ?");
            $upd->execute([$stateVal, $newRev, $stateKey, $baseRev]);
            if ($upd->rowCount() === 0) {
                // Lost a race between SELECT and UPDATE — report conflict.
                $c2 = $pdo->prepare("SELECT value_json, rev FROM app_state WHERE key_name = ?");
                $c2->execute([$stateKey]);
                $c2r = $c2->fetch();
                echo json_encode([
                    'success'       => false,
                    'conflict'      => true,
                    'current_value' => $c2r['value_json'] ?? null,
                    'current_rev'   => (int)($c2r['rev'] ?? 0),
                ]);
                break;
            }
            echo json_encode(['success' => true, 'rev' => $newRev]);
            break;
        }

        // Legacy path — unconditional overwrite (still snapshots first).
        $asSnapshot($curRow['value_json'], (int)$curRow['rev']);
        $pdo->prepare("UPDATE app_state SET value_json = ?, rev = rev + 1, updated_at = NOW() WHERE key_name = ?")
            ->execute([$stateVal, $stateKey]);
        echo json_encode(['success' => true, 'rev' => (int)$curRow['rev'] + 1]);
        break;

    case 'mint_order_tracking':
        // Create (or reuse) a persistent public tracking link for one order.
        // The client-facing page is track.php, which reads LIVE order +
        // shipment state each visit (unlike portal.php's frozen snapshot).
        // One stable token per order, so the same link keeps working from
        // "Ordered" all the way through "Delivered".
        $trkOrderId = (string)($input['order_id'] ?? '');
        $trkClient  = (string)($input['client_name'] ?? '');
        if ($trkOrderId === '') { echo json_encode(['success' => false, 'error' => 'order_id required']); break; }

        $pdo->exec("CREATE TABLE IF NOT EXISTS tracking_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            token CHAR(64) NOT NULL,
            order_id VARCHAR(32) NOT NULL,
            client_name VARCHAR(255) DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_trk_token (token),
            UNIQUE KEY uq_trk_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Reuse the existing token for this order if one was already minted
        $stmtTrk = $pdo->prepare("SELECT token FROM tracking_tokens WHERE order_id = ?");
        $stmtTrk->execute([$trkOrderId]);
        $trkRow = $stmtTrk->fetch();
        if ($trkRow) {
            $trkToken = $trkRow['token'];
            if ($trkClient !== '') {
                $pdo->prepare("UPDATE tracking_tokens SET client_name = ? WHERE order_id = ?")
                    ->execute([$trkClient, $trkOrderId]);
            }
        } else {
            $trkToken = bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO tracking_tokens (token, order_id, client_name) VALUES (?, ?, ?)")
                ->execute([$trkToken, $trkOrderId, $trkClient]);
        }
        $trkScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $trkHost   = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
        echo json_encode(['success' => true, 'token' => $trkToken, 'url' => "{$trkScheme}://{$trkHost}/track.php?t={$trkToken}"]);
        break;

    case 'mint_client_portal':
        // Persistent PER-CLIENT portal link — one stable token per client,
        // gated by a 6-digit PIN. myportal.php reads LIVE order + shipment
        // state each visit, so the client always sees current status across
        // ALL of their orders (unlike track.php which is per-order).
        $cpClientId = (int)($input['client_id'] ?? 0);
        $cpClient   = trim((string)($input['client_name'] ?? ''));
        if (!$cpClientId && $cpClient === '') { echo json_encode(['success' => false, 'error' => 'client_id or client_name required']); break; }

        // Gate: the customer portal must be turned ON for this client (the
        // toggle on the client detail screen). Off by default, so a link is
        // never minted until the operator opts the client in.
        try {
            if ($cpClientId) {
                $pe = $pdo->prepare("SELECT portal_enabled FROM clients WHERE id = ? AND deleted_at IS NULL");
                $pe->execute([$cpClientId]);
            } else {
                $pe = $pdo->prepare("SELECT portal_enabled FROM clients WHERE name = ? AND deleted_at IS NULL LIMIT 1");
                $pe->execute([$cpClient]);
            }
            $peRow = $pe->fetch();
            if ($peRow === false || (int)($peRow['portal_enabled'] ?? 0) !== 1) {
                echo json_encode(['success' => false, 'error' => 'The customer portal is turned off for this client. Turn it on from the client detail screen first.']);
                break;
            }
        } catch (PDOException $e) { /* portal_enabled column missing → treat as a fresh DB; fall through (toggle not yet migrated) */ }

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

        // Reuse the existing token for this client (stable link). Match by id
        // first, then by name for legacy rows minted before an id was passed.
        $cpRow = null;
        if ($cpClientId) {
            $q = $pdo->prepare("SELECT * FROM client_portal_tokens WHERE client_id = ?");
            $q->execute([$cpClientId]);
            $cpRow = $q->fetch();
        }
        if (!$cpRow && $cpClient !== '') {
            $q = $pdo->prepare("SELECT * FROM client_portal_tokens WHERE (client_id IS NULL OR client_id = 0) AND client_name = ?");
            $q->execute([$cpClient]);
            $cpRow = $q->fetch();
        }
        if ($cpRow) {
            $cpToken = $cpRow['token'];
            $cpPin   = ($cpRow['pin'] === null || $cpRow['pin'] === '') ? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT) : $cpRow['pin'];
            $pdo->prepare("UPDATE client_portal_tokens SET client_name = ?, client_id = COALESCE(NULLIF(?,0), client_id), pin = ? WHERE token = ?")
                ->execute([$cpClient, $cpClientId, $cpPin, $cpToken]);
        } else {
            $cpToken = bin2hex(random_bytes(32));
            $cpPin   = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO client_portal_tokens (token, client_id, client_name, pin) VALUES (?, ?, ?, ?)")
                ->execute([$cpToken, $cpClientId ?: null, $cpClient, $cpPin]);
        }
        $cpScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $cpHost   = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
        echo json_encode(['success' => true, 'token' => $cpToken, 'pin' => $cpPin, 'url' => "{$cpScheme}://{$cpHost}/myportal.php?t={$cpToken}"]);
        break;

    case 'portal_request_changes':
        // Customer-portal "Request changes" on a quote that's Waiting for Client.
        // PUBLIC but verified: the caller holds the client's portal token (and the
        // workbook belongs to that client) OR the workbook's one-time approvalToken
        // (email flow). Records the note on detail_json and pings the team.
        $pcWbId  = (int)($input['wb'] ?? $_POST['wb'] ?? $_GET['wb'] ?? 0);
        $pcToken = (string)($input['t'] ?? $_POST['t'] ?? $_GET['t'] ?? '');
        $pcNote  = trim((string)($input['note'] ?? $_POST['note'] ?? ''));
        if ($pcWbId <= 0 || $pcToken === '') { echo json_encode(['success' => false, 'error' => 'Missing workbook or token.']); break; }
        if ($pcNote === '') { echo json_encode(['success' => false, 'error' => 'Please describe the change you need.']); break; }
        if (strlen($pcNote) > 4000) $pcNote = substr($pcNote, 0, 4000);
        try {
            $sel = $pdo->prepare("SELECT detail_json, product_name FROM workbooks WHERE id = ? AND deleted_at IS NULL");
            $sel->execute([$pcWbId]);
            $wrow = $sel->fetch();
            if (!$wrow) { echo json_encode(['success' => false, 'error' => 'That item no longer exists.']); break; }
            $d = json_decode($wrow['detail_json'] ?: '{}', true); if (!is_array($d)) $d = [];
            $stored = (string)($d['approvalToken'] ?? '');
            $okAuth = ms_portal_owns_workbook($pdo, $pcToken, $pcWbId)
                   || ($stored !== '' && hash_equals($stored, $pcToken));
            if (!$okAuth) {
                echo json_encode(['success' => false, 'error' => 'This link is no longer valid. Please contact your Market Sculpt representative.']);
                break;
            }
            // Record the request; keep it Waiting for Client so it stays in the
            // operator's Waiting queue (now flagged as changes-requested).
            $d['clientChangeRequest'] = ['note' => $pcNote, 'at' => gmdate('c')];
            $d['waitingForClient'] = true;
            // Snapshot the quote the client is objecting to, so once the operator
            // revises + resends, the portal can show a "was X → now Y" diff.
            $d['revisionBaseline'] = [
                'lines' => is_array($d['pricingClientQuoteLines'] ?? null) ? $d['pricingClientQuoteLines'] : [],
                'total' => (float)($d['pricingClientQuoteTotal'] ?? 0),
                'at'    => gmdate('c'),
            ];
            $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW(), updated_by = 'client-portal' WHERE id = ?")
                ->execute([json_encode($d), $pcWbId]);
            // Notify the team (email + Slack). Never block the response on these.
            $prodName = trim((string)($d['product'] ?? $wrow['product_name'] ?? 'A quote'));
            $cn = trim((string)($d['client'] ?? ''));
            try {
                $hb = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
                $wbUrl = $hb . '/#/client/' . rawurlencode($cn) . '/workbook/' . $pcWbId;
                $txt = ":pencil: *Client requested changes* — *{$prodName}*" . ($cn !== '' ? " · {$cn}" : '') . "\n>" . str_replace("\n", "\n>", $pcNote);
                if (function_exists('parker_slack_api') && defined('SLACK_APPROVALS_CHANNEL') && SLACK_APPROVALS_CHANNEL !== '' && defined('SLACK_BOT_TOKEN') && SLACK_BOT_TOKEN !== '') {
                    parker_slack_api('chat.postMessage', [
                        'channel' => SLACK_APPROVALS_CHANNEL,
                        'text'    => $txt,
                        'blocks'  => json_encode([
                            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $txt]],
                            ['type' => 'actions', 'elements' => [['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open workbook'], 'url' => $wbUrl]]],
                        ]),
                    ]);
                } elseif (defined('SLACK_WEBHOOK_URL') && SLACK_WEBHOOK_URL !== '') {
                    $ch = curl_init(SLACK_WEBHOOK_URL);
                    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['text' => $txt])]);
                    curl_exec($ch); curl_close($ch);
                }
            } catch (Throwable $e) { /* Slack hiccup never blocks the client */ }
            try {
                if (function_exists('ms_smtp_send') && function_exists('ms_email_wrap')) {
                    $safeNote = nl2br(htmlspecialchars($pcNote));
                    $body = "<h1 style='margin:0 0 6px;font-size:22px;font-weight:800;color:#1a1d2e;'>Client requested changes</h1>"
                          . "<p style='margin:0 0 16px;font-size:15px;color:#6b7280;line-height:1.6;'>" . htmlspecialchars($cn !== '' ? $cn : 'A client') . " asked for changes on <strong>" . htmlspecialchars($prodName) . "</strong> before approving.</p>"
                          . "<div style='padding:14px 16px;background:#fff7ed;border:1px solid #fed7aa;border-radius:10px;color:#9a3412;font-size:14px;line-height:1.6;'>{$safeNote}</div>";
                    $html = ms_email_wrap('Client requested changes', 'A client requested changes on a quote', $body);
                    ms_smtp_send(['parker@marketsculpt.com', 'jackson@marketsculpt.com', 'karen@marketsculpt.com'], 'Client requested changes — ' . $prodName, $html);
                }
            } catch (Throwable $e) { /* email hiccup never blocks the client */ }
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Could not save your request. Please try again.']);
        }
        break;

    case 'portal_approve_quote':
        // Customer-portal "Approve" on a quote that's Waiting for Client.
        // Verified by the client's portal token (workbook-ownership check) OR
        // the workbook's one-time approvalToken. Same state transition as the
        // email approve_quote: clears Waiting, moves it into the Orders queue.
        $pcWbId  = (int)($input['wb'] ?? $_POST['wb'] ?? $_GET['wb'] ?? 0);
        $pcToken = (string)($input['t'] ?? $_POST['t'] ?? $_GET['t'] ?? '');
        if ($pcWbId <= 0 || $pcToken === '') { echo json_encode(['success' => false, 'error' => 'Missing workbook or token.']); break; }
        try {
            $sel = $pdo->prepare("SELECT detail_json, product_name FROM workbooks WHERE id = ? AND deleted_at IS NULL");
            $sel->execute([$pcWbId]);
            $wrow = $sel->fetch();
            if (!$wrow) { echo json_encode(['success' => false, 'error' => 'That item no longer exists.']); break; }
            $d = json_decode($wrow['detail_json'] ?: '{}', true); if (!is_array($d)) $d = [];
            $stored = (string)($d['approvalToken'] ?? '');
            $okAuth = ms_portal_owns_workbook($pdo, $pcToken, $pcWbId)
                   || ($stored !== '' && hash_equals($stored, $pcToken));
            if (!$okAuth) {
                echo json_encode(['success' => false, 'error' => 'This link is no longer valid. Please contact your Market Sculpt representative.']);
                break;
            }
            $wasAlready = !empty($d['approvedByClientAt']);
            if (empty($d['approvedByClientAt'])) $d['approvedByClientAt'] = gmdate('c');
            $d['waitingForClient']  = false; $d['waitingForClientAt'] = null;
            $d['movedToOrders']     = true;  if (empty($d['movedToOrdersAt'])) $d['movedToOrdersAt'] = gmdate('c');
            $d['approvalToken']     = null;  // one-time use
            unset($d['clientChangeRequest']);
            unset($d['revisionBaseline']);
            $pdo->prepare("UPDATE workbooks SET detail_json = ?, flow_step = GREATEST(COALESCE(flow_step,0), 4), updated_at = NOW(), updated_by = 'client-portal' WHERE id = ?")
                ->execute([json_encode($d), $pcWbId]);
            if (!$wasAlready) {
                $prodName = trim((string)($d['product'] ?? $wrow['product_name'] ?? 'A quote'));
                $cn = trim((string)($d['client'] ?? ''));
                try {
                    $hb = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com');
                    $wbUrl = $hb . '/#/client/' . rawurlencode($cn) . '/workbook/' . $pcWbId;
                    $txt = ":white_check_mark: *Client approved a quote* — *{$prodName}*" . ($cn !== '' ? " · {$cn}" : '') . " is approved (via the portal) and now in the Orders queue, ready to turn into an order.";
                    if (function_exists('parker_slack_api') && defined('SLACK_APPROVALS_CHANNEL') && SLACK_APPROVALS_CHANNEL !== '' && defined('SLACK_BOT_TOKEN') && SLACK_BOT_TOKEN !== '') {
                        parker_slack_api('chat.postMessage', [
                            'channel' => SLACK_APPROVALS_CHANNEL,
                            'text'    => $txt,
                            'blocks'  => json_encode([
                                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $txt]],
                                ['type' => 'actions', 'elements' => [['type' => 'button', 'text' => ['type' => 'plain_text', 'text' => 'Open workbook'], 'url' => $wbUrl]]],
                            ]),
                        ]);
                    } elseif (defined('SLACK_WEBHOOK_URL') && SLACK_WEBHOOK_URL !== '') {
                        $ch = curl_init(SLACK_WEBHOOK_URL);
                        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['text' => $txt])]);
                        curl_exec($ch); curl_close($ch);
                    }
                } catch (Throwable $e) { /* never block the approval on a Slack hiccup */ }
                // Attach the stored Client Quote PDF to #Accounting (for Kylie).
                try {
                    $qPath = __DIR__ . '/uploads/quotes/' . $pcWbId . '.pdf';
                    if (is_file($qPath) && function_exists('ms_slack_upload_pdf') && defined('SLACK_ACCOUNTING_CHANNEL')) {
                        $bytes = @file_get_contents($qPath);
                        if ($bytes !== false && strlen($bytes) > 100) {
                            $fnSlug = preg_replace('/[^A-Za-z0-9]+/', '-', $prodName) ?: 'Quote';
                            $comment = ":white_check_mark: *Client Quote approved — ready to invoice* — *{$prodName}*" . ($cn !== '' ? " · {$cn}" : '') . "\nApproved by the client in the customer portal.";
                            ms_slack_upload_pdf($bytes, 'Quote-' . $fnSlug . '.pdf', $comment, SLACK_ACCOUNTING_CHANNEL);
                        }
                    }
                } catch (Throwable $e) { /* never block the approval on a Slack hiccup */ }
            }
            echo json_encode(['success' => true]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Could not approve right now. Please try again.']);
        }
        break;

    case 'mark_quote_revised':
        // Operator: after making the client's requested changes, send the quote
        // back for approval. Clears the pending change request and flags it as
        // revised so the portal shows an "updated — please review" state.
        $mrWbId = (int)($input['wb'] ?? $_POST['wb'] ?? 0);
        if ($mrWbId <= 0) { echo json_encode(['success' => false, 'error' => 'Missing workbook.']); break; }
        try {
            $sel = $pdo->prepare("SELECT detail_json FROM workbooks WHERE id = ? AND deleted_at IS NULL");
            $sel->execute([$mrWbId]);
            $wrow = $sel->fetch();
            if (!$wrow) { echo json_encode(['success' => false, 'error' => 'Workbook not found.']); break; }
            $d = json_decode($wrow['detail_json'] ?: '{}', true); if (!is_array($d)) $d = [];
            $now = gmdate('c');
            // Seed a diff baseline from the operator's pre-edit snapshot ONLY if
            // one doesn't already exist. A client change request already captured
            // the quote the client objected to — that's the authoritative "from"
            // — so never overwrite it. This covers the case where the operator
            // revises a Waiting quote without a prior change request.
            if (!is_array($d['revisionBaseline'] ?? null) || !($d['revisionBaseline']['lines'] ?? null)) {
                $inBase = $input['baseline'] ?? null;
                if (is_array($inBase) && is_array($inBase['lines'] ?? null) && count($inBase['lines'])) {
                    $d['revisionBaseline'] = [
                        'lines' => $inBase['lines'],
                        'total' => (float)($inBase['total'] ?? 0),
                        'at'    => $now,
                    ];
                }
            }
            $d['revisedForClientAt'] = $now;
            $d['revisionCount']      = (int)($d['revisionCount'] ?? 0) + 1;
            unset($d['clientChangeRequest']);
            unset($d['approvedByClientAt']);
            $d['waitingForClient']   = true;
            if (empty($d['waitingForClientAt'])) $d['waitingForClientAt'] = $now;
            $pdo->prepare("UPDATE workbooks SET detail_json = ?, updated_at = NOW(), updated_by = 'operator' WHERE id = ?")
                ->execute([json_encode($d), $mrWbId]);
            echo json_encode(['success' => true, 'revisedForClientAt' => $now, 'revisionCount' => $d['revisionCount']]);
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Could not update the workbook. Please try again.']);
        }
        break;

    // ── QuickBooks Online ──────────────────────────────────────────────
    case 'qbo_status': {
        $conn = qbo_get_connection($pdo);
        echo json_encode([
            'success'     => true,
            'configured'  => qbo_configured(),
            'connected'   => (bool)$conn,
            'environment' => QBO_ENVIRONMENT,
            'company'     => $conn['company_name'] ?? '',
            'realmId'     => $conn['realm_id'] ?? '',
            'connectedBy' => $conn['connected_by'] ?? '',
        ]);
        break;
    }
    case 'qbo_connect': {
        // Kick off OAuth: stash a CSRF state in the session, then 302 to
        // Intuit's consent screen. (Browser GET from the logged-in operator.)
        if (!qbo_configured()) {
            header('Content-Type: text/html');
            echo 'QuickBooks is not configured. Add QBO_CLIENT_ID / QBO_CLIENT_SECRET to api.local.php.';
            break;
        }
        $state = bin2hex(random_bytes(16));
        $_SESSION['qbo_oauth_state'] = $state;
        $params = http_build_query([
            'client_id'     => QBO_CLIENT_ID,
            'response_type' => 'code',
            'scope'         => QBO_SCOPE,
            'redirect_uri'  => QBO_REDIRECT_URI,
            'state'         => $state,
        ]);
        header('Location: ' . QBO_AUTH_URL . '?' . $params);
        break;
    }
    case 'qbo_disconnect': {
        // Best-effort token revoke, then drop the stored connection.
        $conn = qbo_get_connection($pdo);
        if ($conn && function_exists('curl_init')) {
            $ch = curl_init('https://developer.api.intuit.com/v2/oauth2/tokens/revoke');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode(['token' => $conn['refresh_token']]),
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json', 'Content-Type: application/json',
                    'Authorization: Basic ' . base64_encode(QBO_CLIENT_ID . ':' . QBO_CLIENT_SECRET),
                ],
                CURLOPT_TIMEOUT => 15,
            ]);
            curl_exec($ch); curl_close($ch);
        }
        $pdo->exec("DELETE FROM qbo_connection WHERE id = 1");
        echo json_encode(['success' => true]);
        break;
    }
    case 'qbo_create_invoice': {
        // Workbook → QuickBooks Invoice. The client computes the quote lines
        // (reusing the Client-Quote / Sale-Per math) and POSTs them here; we
        // find-or-create the Customer + a generic Service item, then create
        // the Invoice. One-way MS→QBO.
        if (!qbo_configured()) { echo json_encode(['success' => false, 'error' => 'QuickBooks isn\'t configured yet.']); break; }
        if (!qbo_get_connection($pdo)) { echo json_encode(['success' => false, 'error' => 'QuickBooks isn\'t connected. Connect it in Billings first.']); break; }

        $clientName = trim((string)($input['client_name'] ?? ''));
        if ($clientName === '') { echo json_encode(['success' => false, 'error' => 'client_name required']); break; }

        $lines = is_array($input['lines'] ?? null) ? $input['lines'] : [];
        $fees  = is_array($input['fees']  ?? null) ? $input['fees']  : [];

        $splitAddr = function ($v) {
            if (is_array($v)) return $v;
            return preg_split('/\r?\n/', (string)$v);
        };
        $cust = qbo_find_or_create_customer(
            $pdo, $clientName, (string)($input['client_email'] ?? ''),
            $splitAddr($input['bill_addr'] ?? ''), $splitAddr($input['ship_addr'] ?? '')
        );
        if (!empty($cust['error'])) { echo json_encode(['success' => false, 'error' => $cust['error']]); break; }

        $invLines = [];
        $itemErr  = '';
        // Each line's Product/Service IS the product (or fee) itself — no
        // generic "MarketSculpt Product" wrapper above the name.
        foreach ($lines as $ln) {
            if (!is_array($ln)) continue;
            $nm   = trim((string)($ln['name'] ?? 'Item'));
            $qty  = (float)($ln['qty'] ?? 0);
            $unit = (float)($ln['unitPrice'] ?? 0);
            $amt  = isset($ln['lineTotal']) ? (float)$ln['lineTotal'] : round($qty * $unit, 2);
            if ($qty <= 0 && $unit <= 0 && $amt == 0) continue;
            $it = qbo_find_or_create_named_item($pdo, $nm !== '' ? $nm : 'Item');
            if (!empty($it['error'])) { $itemErr = $it['error']; break; }
            $sd = ['ItemRef' => ['value' => $it['id']]];
            if ($qty  > 0) $sd['Qty'] = $qty;
            if ($unit > 0) $sd['UnitPrice'] = round($unit, 4);
            $invLines[] = [
                'DetailType'          => 'SalesItemLineDetail',
                'Amount'              => round($amt, 2),
                'SalesItemLineDetail' => $sd,
            ];
        }
        if ($itemErr === '') foreach ($fees as $fe) {
            if (!is_array($fe)) continue;
            $nm  = trim((string)($fe['name'] ?? 'Fee'));
            $amt = (float)($fe['amount'] ?? 0);
            if ($amt == 0) continue;
            $it = qbo_find_or_create_named_item($pdo, $nm !== '' ? $nm : 'Fee');
            if (!empty($it['error'])) { $itemErr = $it['error']; break; }
            $invLines[] = [
                'DetailType'          => 'SalesItemLineDetail',
                'Amount'              => round($amt, 2),
                'SalesItemLineDetail' => ['ItemRef' => ['value' => $it['id']], 'Qty' => 1, 'UnitPrice' => round($amt, 2)],
            ];
        }
        if ($itemErr !== '') { echo json_encode(['success' => false, 'error' => $itemErr]); break; }
        if (!$invLines) { echo json_encode(['success' => false, 'error' => 'No billable lines on this workbook.']); break; }

        // Informational Shipping + Packaging — non-charge DescriptionOnly lines
        // so they show on the invoice without affecting the balance.
        $sh = is_array($input['shipping'] ?? null) ? $input['shipping'] : [];
        $pk = is_array($input['packaging'] ?? null) ? $input['packaging'] : [];
        $fmtUsd = fn($n) => '$' . number_format((float)$n, 2);
        $shParts = [];
        if (trim((string)($sh['method'] ?? '')) !== '') $shParts[] = 'Method: ' . trim((string)$sh['method']);
        if ((float)($sh['costUsd'] ?? 0) > 0)            $shParts[] = 'Est. cost: ' . $fmtUsd($sh['costUsd']);
        if ($shParts) $invLines[] = ['DetailType' => 'DescriptionOnly', 'Description' => 'Shipping — ' . implode(' · ', $shParts)];
        $pkParts = [];
        if (trim((string)($pk['type'] ?? '')) !== '')  $pkParts[] = 'Type: ' . trim((string)$pk['type']);
        if ((int)($pk['innerTotal'] ?? 0) > 0)          $pkParts[] = 'Inner cartons: ' . (int)$pk['innerTotal'];
        if ((int)($pk['outerTotal'] ?? 0) > 0)          $pkParts[] = 'Outer cartons: ' . (int)$pk['outerTotal'];
        if ($pkParts) $invLines[] = ['DetailType' => 'DescriptionOnly', 'Description' => 'Packaging — ' . implode(' · ', $pkParts)];

        $inv = ['CustomerRef' => ['value' => $cust['id']], 'Line' => $invLines];
        $email = trim((string)($input['client_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $inv['BillEmail'] = ['Address' => $email];
        $memo = trim((string)($input['memo'] ?? ''));
        if ($memo !== '') $inv['CustomerMemo'] = ['value' => mb_substr($memo, 0, 1000)];

        $res = qbo_api($pdo, 'POST', '/invoice', $inv);
        if (empty($res['data']['Invoice']['Id'])) {
            echo json_encode(['success' => false, 'error' => qbo_err($res, 'invoice')]);
            break;
        }
        $invObj = $res['data']['Invoice'];
        $invId  = (string)$invObj['Id'];
        $uiBase = QBO_ENVIRONMENT === 'sandbox' ? 'https://app.sandbox.qbo.intuit.com' : 'https://app.qbo.intuit.com';
        echo json_encode([
            'success'      => true,
            'invoiceId'    => $invId,
            'docNumber'    => (string)($invObj['DocNumber'] ?? ''),
            'total'        => $invObj['TotalAmt'] ?? null,
            'customerId'   => $cust['id'],
            'customerName' => $cust['name'],
            'environment'  => QBO_ENVIRONMENT,
            'url'          => $uiBase . '/app/invoice?txnId=' . $invId,
        ]);
        break;
    }
    case 'store_quote_pdf': {
        // Persist a client-generated Client Quote PDF keyed by workbook id so
        // the public approve_quote handler can attach it to #Accounting when
        // the client approves. Operator-only (not in $_publicActions).
        $wbId = (int)($input['workbook_id'] ?? 0);
        $b64  = (string)($input['pdf_base64'] ?? '');
        $b64  = preg_replace('/^data:[^,]*,/', '', $b64);
        $pdf  = base64_decode($b64, true);
        if ($wbId <= 0 || $pdf === false || strlen($pdf) < 100) {
            echo json_encode(['success' => false, 'error' => 'workbook_id + valid pdf required']); break;
        }
        $dir = __DIR__ . '/uploads/quotes';
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $ok = @file_put_contents($dir . '/' . $wbId . '.pdf', $pdf);
        echo json_encode(['success' => $ok !== false]);
        break;
    }

    case 'slack_send_invoice': {
        // Upload an invoice PDF (generated client-side) to the accounting
        // Slack channel. Uses the modern external-upload flow: get a one-time
        // URL, PUT the bytes, then complete+share to the channel.
        if (SLACK_BOT_TOKEN === '' || !function_exists('curl_init')) {
            echo json_encode(['success' => false, 'error' => 'Slack isn\'t configured (SLACK_BOT_TOKEN).']); break;
        }
        $b64 = (string)($input['pdf_base64'] ?? '');
        $b64 = preg_replace('/^data:[^,]*,/', '', $b64); // tolerate a data-uri prefix
        $pdf = base64_decode($b64, true);
        if ($pdf === false || strlen($pdf) < 100) { echo json_encode(['success' => false, 'error' => 'Invalid PDF data.']); break; }
        $fn = trim((string)($input['filename'] ?? 'invoice.pdf'));
        if ($fn === '') $fn = 'invoice.pdf';
        $fn = preg_replace('/[^A-Za-z0-9._-]+/', '-', $fn);
        if (!preg_match('/\.pdf$/i', $fn)) $fn .= '.pdf';
        $comment = trim((string)($input['comment'] ?? 'New invoice'));
        $chRaw = trim((string)($input['channel'] ?? ''));
        if ($chRaw === '') $chRaw = SLACK_ACCOUNTING_CHANNEL;
        $chId = slack_resolve_channel_id($chRaw);
        if ($chId === '') {
            echo json_encode(['success' => false, 'error' => 'Couldn\'t find the "' . $chRaw . '" channel. Invite the bot to it (needs channels:read + files:write).']); break;
        }
        $len = strlen($pdf);
        $u = parker_slack_api('files.getUploadURLExternal', ['filename' => $fn, 'length' => $len]);
        if (!is_array($u) || empty($u['ok']) || empty($u['upload_url']) || empty($u['file_id'])) {
            echo json_encode(['success' => false, 'error' => 'Slack upload init failed: ' . ($u['error'] ?? 'unknown')]); break;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'inv');
        file_put_contents($tmp, $pdf);
        $ch = curl_init($u['upload_url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => ['file' => new CURLFile($tmp, 'application/pdf', $fn)],
            CURLOPT_TIMEOUT        => 40,
        ]);
        curl_exec($ch);
        $upCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        @unlink($tmp);
        if ($upCode < 200 || $upCode >= 300) { echo json_encode(['success' => false, 'error' => 'Slack file upload failed (HTTP ' . $upCode . ')']); break; }
        $payload = json_encode([
            'files'           => [['id' => $u['file_id'], 'title' => $fn]],
            'channel_id'      => $chId,
            'initial_comment' => $comment,
        ]);
        $ch = curl_init('https://slack.com/api/files.completeUploadExternal');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . SLACK_BOT_TOKEN, 'Content-Type: application/json; charset=utf-8'],
            CURLOPT_TIMEOUT        => 20,
        ]);
        $done = json_decode((string)curl_exec($ch), true);
        curl_close($ch);
        if (!is_array($done) || empty($done['ok'])) {
            echo json_encode(['success' => false, 'error' => 'Slack share failed: ' . ($done['error'] ?? 'unknown')]); break;
        }
        echo json_encode(['success' => true, 'channel' => $chRaw]);
        break;
    }

    case 'mint_art_approval':
        // Create a client art-approval link (art.php). Unlike tracking, each
        // send is a NEW token snapshotting the CURRENT art files, so the
        // client approves a specific version.
        $maWbId   = (int)($input['workbook_id'] ?? 0);
        $maClient = (string)($input['client_name']  ?? '');
        $maEmail  = (string)($input['client_email'] ?? '');
        if ($maWbId <= 0) { echo json_encode(['success' => false, 'error' => 'workbook_id required']); break; }
        $pdo->exec("CREATE TABLE IF NOT EXISTS art_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            token CHAR(64) NOT NULL,
            workbook_id INT NOT NULL,
            art_snapshot LONGTEXT NOT NULL,
            client_name VARCHAR(255) DEFAULT '',
            client_email VARCHAR(255) DEFAULT '',
            status ENUM('active','approved','changes_requested') NOT NULL DEFAULT 'active',
            client_comment TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            resolved_at TIMESTAMP NULL,
            UNIQUE KEY uq_art_token (token)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $maSel = $pdo->prepare("SELECT product_name, detail_json FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $maSel->execute([$maWbId]);
        $maWb = $maSel->fetch();
        if (!$maWb) { echo json_encode(['success' => false, 'error' => 'Workbook not found']); break; }
        $maD = json_decode($maWb['detail_json'] ?: '{}', true) ?: [];
        $maFiles = (isset($maD['artImages']) && is_array($maD['artImages']))
            ? array_values(array_filter($maD['artImages'], 'is_string')) : [];
        if (empty($maFiles)) { echo json_encode(['success' => false, 'error' => 'No art files to approve — upload art first.']); break; }
        $maScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $maHost   = $_SERVER['HTTP_HOST'] ?? 'wb.marketsculpt.com';
        $maSnap = json_encode([
            'product' => $maD['product'] ?? ($maWb['product_name'] ?? ('Workbook #' . $maWbId)),
            'files'   => $maFiles,
            'notes'   => trim(strip_tags((string)($maD['artNotes'] ?? ''))),
            'appUrl'  => "{$maScheme}://{$maHost}/#/client/" . rawurlencode($maClient) . "/workbook/{$maWbId}",
        ]);
        $maToken = bin2hex(random_bytes(32));
        $pdo->prepare("INSERT INTO art_tokens (token, workbook_id, art_snapshot, client_name, client_email) VALUES (?, ?, ?, ?, ?)")
            ->execute([$maToken, $maWbId, $maSnap, $maClient, $maEmail]);
        echo json_encode(['success' => true, 'token' => $maToken, 'url' => "{$maScheme}://{$maHost}/art.php?t={$maToken}", 'files' => count($maFiles)]);
        break;

    case 'notify_stage_slack':
        // Fire a team Slack channel message when a workbook/shipment hits a
        // key stage (Sent for Review, Delivered → needs audit). Fire-and-
        // forget from the frontend on an operator-initiated move.
        $stTitle = trim((string)($input['title'] ?? 'Stage update'));
        $stEmoji = trim((string)($input['emoji'] ?? ':package:'));
        $stLines = $input['lines'] ?? [];
        if (!is_array($stLines)) $stLines = [];
        $stBody = implode("\n", array_map(fn($l) => (string)$l, $stLines));
        // channel:'shipments' → post via the bot to #shipments (not the CRM
        // webhook's fixed channel). Falls through to the webhook otherwise.
        if (trim((string)($input['channel'] ?? '')) === 'shipments'
            && SLACK_BOT_TOKEN !== '' && SLACK_SHIPMENTS_CHANNEL !== '' && function_exists('curl_init')) {
            $r = parker_slack_api('chat.postMessage', [
                'channel' => SLACK_SHIPMENTS_CHANNEL,
                'text'    => $stTitle,
                'blocks'  => json_encode([
                    ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => mb_substr(trim($stEmoji . ' ' . $stTitle), 0, 150), 'emoji' => true]],
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $stBody !== '' ? $stBody : $stTitle]],
                ]),
            ]);
            echo json_encode(['success' => is_array($r) && !empty($r['ok']), 'error' => (is_array($r) ? ($r['error'] ?? null) : 'no response')]);
            break;
        }
        if (SLACK_WEBHOOK_URL === '' || !function_exists('curl_init')) {
            echo json_encode(['success' => true, 'skipped' => 'no_webhook']);
            break;
        }
        $stPayload = json_encode([
            'text'   => $stTitle,
            'blocks' => [
                ['type' => 'header',  'text' => ['type' => 'plain_text', 'text' => trim($stEmoji . ' ' . $stTitle), 'emoji' => true]],
                ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $stBody !== '' ? $stBody : $stTitle]],
            ],
        ]);
        $stCh = curl_init(SLACK_WEBHOOK_URL);
        curl_setopt_array($stCh, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $stPayload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => 8,
        ]);
        curl_exec($stCh);
        $stCode = curl_getinfo($stCh, CURLINFO_HTTP_CODE);
        curl_close($stCh);
        echo json_encode(['success' => $stCode >= 200 && $stCode < 300, 'status' => $stCode]);
        break;

    case 'get_fx_rate':
        // Returns USD→CNY mid-market rate.
        // Tries XE.com first (parses __NEXT_DATA__ for CNY→USD, then inverts),
        // falls back to open.er-api.com.
        $fxRate   = null;
        $fxSource = '';

        // ① XE.com via curl
        if (function_exists('curl_init')) {
            $ch = curl_init('https://www.xe.com/currencyconverter/convert/?Amount=1&From=CNY&To=USD');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 6,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER     => [
                    'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/124.0.0.0 Safari/537.36',
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: en-US,en;q=0.5',
                ],
            ]);
            $xeHtml = curl_exec($ch);
            curl_close($ch);

            if ($xeHtml) {
                // XE embeds rates in __NEXT_DATA__ JSON — look for "mid":0.1381
                if (preg_match('/"mid"\s*:\s*([\d.]+)/', $xeHtml, $xeMatch)) {
                    $cnyToUsd = floatval($xeMatch[1]);
                    // Sanity check: 1 CNY should be between $0.05 and $1.00 USD
                    if ($cnyToUsd > 0.05 && $cnyToUsd < 1.0) {
                        $fxRate   = round(1.0 / $cnyToUsd, 6); // store as USD→CNY
                        $fxSource = 'xe';
                    }
                }
            }
        }

        // ② Fallback: open.er-api.com (free, reliable, mid-market)
        if (!$fxRate) {
            $erJson = @file_get_contents('https://open.er-api.com/v6/latest/USD');
            $erData = json_decode($erJson, true);
            if (!empty($erData['rates']['CNY'])) {
                $fxRate   = floatval($erData['rates']['CNY']);
                $fxSource = 'open.er-api';
            }
        }

        echo json_encode(['rate' => $fxRate, 'source' => $fxSource]);
        break;

    // ─── PRESENCE ──────────────────────────────────────────
    // Heartbeat: upsert caller's row; called every 5 s from the client.
    case 'update_presence':
        $uid   = $sessionUser['id'];
        $name  = $sessionUser['display_name'] ?: $sessionUser['username'];
        $wbId  = intval($input['workbook_id']   ?? 0);
        $field = substr($input['focused_field'] ?? '', 0, 255);
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', $input['color'] ?? '')
               ? $input['color'] : '#888888';
        $pdo->prepare(
            "INSERT INTO presence (user_id, display_name, workbook_id, focused_field, color)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               display_name=VALUES(display_name), workbook_id=VALUES(workbook_id),
               focused_field=VALUES(focused_field), color=VALUES(color), last_seen=NOW()"
        )->execute([$uid, $name, $wbId, $field, $color]);
        echo json_encode(['success' => true]);
        break;

    // Poll: return other active users on the same workbook (seen in last 15 s).
    case 'get_presence':
        $uid  = $sessionUser['id'];
        $wbId = intval($input['workbook_id'] ?? 0);
        $stmt = $pdo->prepare(
            "SELECT display_name, focused_field, color FROM presence
             WHERE workbook_id = ? AND user_id != ?
               AND last_seen > NOW() - INTERVAL 15 SECOND"
        );
        $stmt->execute([$wbId, $uid]);
        echo json_encode(['success' => true, 'users' => $stmt->fetchAll()]);
        break;

    // Clear: remove the caller's row immediately (on tab close / navigate away).
    case 'get_notifications':
        // Polled every ~12 s by every connected client. Returns rows for
        // the current user newer than the supplied cursor; the client
        // uses server_now as its next cursor. Limit caps a runaway burst
        // (eg every workbook in the system advancing in a minute) at a
        // sane batch size.
        $since = (string)($input['since'] ?? '');
        if ($since === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $since)) {
            $since = '1970-01-01 00:00:00';
        }
        $stmt = $pdo->prepare(
            "SELECT id, kind, title, body, url, created_at
             FROM notifications
             WHERE user_id = ? AND created_at > ?
             ORDER BY created_at ASC LIMIT 30"
        );
        $stmt->execute([$sessionUser['id'], $since]);
        $rows = $stmt->fetchAll();
        // Fractional-second precision so bursts within the same second
        // can still be cursored correctly. fmt: 'Y-m-d H:i:s.u' →
        // mysql DATETIME(3) compares the millisecond fraction.
        $now = (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
        echo json_encode([
            'success'    => true,
            'data'       => $rows,
            'server_now' => $now,
        ]);
        break;

    case 'mark_notification_read':
        $nid = (int)($input['id'] ?? 0);
        if ($nid) {
            $pdo->prepare("UPDATE notifications SET read_at = NOW() WHERE id = ? AND user_id = ?")
                ->execute([$nid, $sessionUser['id']]);
        }
        echo json_encode(['success' => true]);
        break;

    case 'clear_presence':
        $uid = $sessionUser['id'];
        $pdo->prepare("DELETE FROM presence WHERE user_id = ?")->execute([$uid]);
        echo json_encode(['success' => true]);
        break;

    // ─── LIVE CELL VALUES ─────────────────────────────────────
    // Debounced from the client on every input event. Stores the in-progress
    // value so other viewers see typing before the workbook is saved.
    case 'push_cell_value':
        $uid   = $sessionUser['id'];
        $wbId  = intval($input['workbook_id'] ?? 0);
        $field = substr($input['field_path']  ?? '', 0, 255);
        $value = (string)($input['value'] ?? '');
        if ($wbId <= 0 || $field === '') {
            echo json_encode(['success' => false, 'error' => 'workbook_id and field_path required']);
            break;
        }
        // Cap the value to keep payload bounded — anything past 8 KB is almost
        // certainly a bug, not legitimate cell content.
        if (strlen($value) > 8192) $value = substr($value, 0, 8192);
        $pdo->prepare(
            "INSERT INTO cell_values (workbook_id, field_path, value, updated_by)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               value=VALUES(value), updated_by=VALUES(updated_by), updated_at=NOW()"
        )->execute([$wbId, $field, $value, $uid]);
        // Probabilistic cleanup: ~2 % of writes purge rows older than 5 min,
        // so the table stays bounded without a cron job. The data here is
        // ephemeral — once the workbook is saved, detail_json is the source
        // of truth and these rows are no longer useful.
        if (mt_rand(1, 50) === 1) {
            $pdo->exec("DELETE FROM cell_values WHERE updated_at < NOW() - INTERVAL 5 MINUTE");
        }
        echo json_encode(['success' => true, 'server_now' => date('Y-m-d H:i:s')]);
        break;

    // Returns every cell value for this workbook updated after `since`,
    // excluding rows last touched by the caller (they already have those locally).
    // `since` is the server-side timestamp returned from the previous poll.
    case 'pull_cell_values':
        $uid   = $sessionUser['id'];
        $wbId  = intval($input['workbook_id'] ?? 0);
        $since = trim($input['since'] ?? '');
        if ($wbId <= 0) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        if ($since === '') {
            // First poll: fetch the last 60 s only — we don't want to apply
            // ancient pending values that may already be saved into detail_json.
            $stmt = $pdo->prepare(
                "SELECT field_path, value, updated_by, updated_at
                 FROM cell_values
                 WHERE workbook_id = ?
                   AND updated_by != ?
                   AND updated_at > NOW() - INTERVAL 60 SECOND
                 ORDER BY updated_at ASC"
            );
            $stmt->execute([$wbId, $uid]);
        } else {
            $stmt = $pdo->prepare(
                "SELECT field_path, value, updated_by, updated_at
                 FROM cell_values
                 WHERE workbook_id = ?
                   AND updated_by != ?
                   AND updated_at > ?
                 ORDER BY updated_at ASC"
            );
            $stmt->execute([$wbId, $uid, $since]);
        }
        $rows = $stmt->fetchAll();
        echo json_encode([
            'success'    => true,
            'updates'    => $rows,
            'server_now' => date('Y-m-d H:i:s')
        ]);
        break;

    /*
     * get_workbook_dirty — lightweight live-broadcast poll. The client
     * fires this on the existing 2-second presence heartbeat. Returns
     * just the workbook's last-write metadata (no detail_json body). If
     * the timestamp has advanced AND the writer wasn't the polling
     * user, the client knows to pull fresh detail via get_workbook_detail
     * and apply the diff to the form in-place.
     *
     * server_now is always returned so the client can baseline its
     * cursor on the first call (no-change responses still advance
     * _lastSeenUpdatedAt to avoid replaying old saves later).
     */
    case 'get_workbook_dirty':
        $wbId  = (int)($input['workbook_id'] ?? $_GET['workbook_id'] ?? 0);
        $since = trim((string)($input['since'] ?? $_GET['since'] ?? ''));
        if ($wbId <= 0) {
            echo json_encode(['success' => false, 'error' => 'workbook_id required']);
            break;
        }
        $stmt = $pdo->prepare("SELECT updated_at, updated_by FROM workbooks WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$wbId]);
        $row = $stmt->fetch();
        if (!$row) {
            echo json_encode(['success' => false, 'error' => 'workbook not found']);
            break;
        }
        // changed flag is convenience for the client — true means the
        // last write is both newer than `since` AND by a different user.
        // (Self-echo is filtered client-side via getCurrentUser() match
        // so the username comparison stays out of the SQL.)
        $changed = ($since !== '' && $row['updated_at'] > $since);
        echo json_encode([
            'success'    => true,
            'updated_at' => $row['updated_at'],
            'updated_by' => (string)($row['updated_by'] ?? ''),
            'server_now' => date('Y-m-d H:i:s'),
            'changed'    => $changed,
        ]);
        break;

    case 'email_pallet_calc':
        // Receives a Pallet Calculator run + canvas image (base64 PNG)
        // + suggestion list, builds an HTML report email, attaches the
        // canvas as a PNG, and ships it through ms_smtp_send so the
        // recipient ends up with a self-contained Pallet Report they
        // can print to PDF or forward downstream. The same suggestions
        // shown in the modal render verbatim so on-screen and emailed
        // outputs always match.
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $to = trim((string)($body['to'] ?? ''));
        $run = is_array($body['run'] ?? null) ? $body['run'] : [];
        $img = (string)($body['image'] ?? '');
        $sug = is_array($body['suggestions'] ?? null) ? $body['suggestions'] : [];
        if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['ok' => false, 'error' => 'Recipient email is invalid.']);
            break;
        }
        if (!$run || empty($run['perLayer'])) {
            echo json_encode(['ok' => false, 'error' => 'No calculation results to send. Run Calculate first.']);
            break;
        }
        $unit = ($run['unit'] ?? 'cm') === 'in' ? 'in' : 'cm';
        $fmtL = function ($cm) use ($unit) {
            return $unit === 'cm'
                ? number_format($cm, 1) . ' cm'
                : number_format($cm / 2.54, 1) . '"';
        };
        $fmtKg = function ($kg) {
            $lb = $kg * 2.20462;
            return number_format($kg, $kg < 10 ? 2 : 1) . ' kg / ' . number_format($lb, $lb < 10 ? 2 : 1) . ' lb';
        };
        // ── Stats summary table ──────────────────────────────────────
        $rows = [
            ['Pallet',            htmlspecialchars((string)($run['palLabel'] ?? '40 × 48'))],
            ['Carton dimensions', $fmtL((float)($run['pkgL'] ?? 0)) . ' × ' . $fmtL((float)($run['pkgW'] ?? 0)) . ' × ' . $fmtL((float)($run['pkgH'] ?? 0))],
            ['Layout per layer',  ((int)($run['layoutCols'] ?? 0)) . ' × ' . ((int)($run['layoutRows'] ?? 0)) . ' = <strong>' . ((int)($run['perLayer'] ?? 0)) . '</strong>'],
            ['Max layers',        (string)((int)($run['maxLayers'] ?? 0)) . ' (load height ' . ((int)($run['loadHIn'] ?? 60)) . '")'],
            ['Items per pallet',  '<strong style="color:#E8751A;">' . number_format((int)($run['totalPerPallet'] ?? 0)) . '</strong>'],
            ['Surface coverage',  ((int)($run['surfaceUse'] ?? 0)) . '%'],
        ];
        if (!empty($run['palletWtKg']))  $rows[] = ['Weight per pallet', $fmtKg((float)$run['palletWtKg'])];
        if (!empty($run['totalQty']))    $rows[] = ['Shipment qty',      number_format((int)$run['totalQty']) . ' units'];
        if (!empty($run['palletsNeeded'])) $rows[] = ['Pallets needed',  '<strong style="color:#E8751A;">' . number_format((int)$run['palletsNeeded']) . '</strong>'];
        if (!empty($run['totalWtKg']))   $rows[] = ['Total shipment wt', $fmtKg((float)$run['totalWtKg'])];
        $statsHtml = ms_detail_table($rows);
        // ── Inline canvas image (uses cid: reference for compatibility) ─
        $imgHtml = '';
        $attachments = [];
        if (preg_match('/^data:image\/(png|jpeg);base64,(.+)$/', $img, $m)) {
            $cid = 'palletviz-' . md5(uniqid('p', true)) . '@marketsculpt.com';
            $attachments[] = [
                'name'    => 'pallet-viz.png',
                'mime'    => 'image/' . $m[1],
                'data'    => $m[2],          // already base64
                'cid'     => $cid,
                'inline'  => true,
            ];
            $imgHtml = '<div style="margin:18px 0; text-align:center;"><img src="cid:' . $cid . '" alt="Pallet 3D preview" style="max-width:100%; border-radius:8px; border:1px solid #e5e7eb;" /></div>';
        }
        // ── Suggestions list ────────────────────────────────────────
        $sugHtml = '';
        if (!empty($sug)) {
            $palette = [
                'good' => '#10b981', 'warn' => '#f59e0b',
                'tip'  => '#E8751A', 'info' => '#6366f1',
            ];
            $blocks = '';
            foreach ($sug as $it) {
                $kind  = $it['kind']  ?? 'tip';
                $title = $it['title'] ?? '';
                $bdy   = $it['body']  ?? '';
                $color = $palette[$kind] ?? $palette['tip'];
                $blocks .= '<tr><td style="padding:0 0 10px;"><div style="border:1px solid ' . $color . '; border-radius:8px; padding:11px 13px; background:rgba(0,0,0,0.02);">'
                        . '<div style="font-size:12px; font-weight:700; color:' . $color . '; margin-bottom:4px;">' . htmlspecialchars($title) . '</div>'
                        . '<div style="font-size:13px; color:#1a1d2e; line-height:1.55;">' . $bdy . '</div>'
                        . '</div></td></tr>';
            }
            $sugHtml = '<h3 style="font-size:15px; color:#E8751A; margin:24px 0 12px; border-top:1px solid #e5e7eb; padding-top:16px;">Optimization &amp; Stacking Suggestions</h3>'
                     . '<table width="100%" cellpadding="0" cellspacing="0" border="0">' . $blocks . '</table>';
        }
        // ── Compose ─────────────────────────────────────────────────
        $emailBody = '<h2 style="margin:0 0 6px; font-size:22px; color:#181b26;">Pallet Calculator Report</h2>'
                   . '<p style="margin:0 0 18px; color:#6b7280; font-size:13px;">Generated on ' . date('M j, Y \a\t g:i a') . '</p>'
                   . $imgHtml
                   . $statsHtml
                   . $sugHtml
                   . '<p style="margin:22px 0 0; font-size:11px; color:#9ba3c0; line-height:1.6;">Tip: print this email to PDF from your email client (File → Print → Save as PDF) to keep a hard copy for the shipping file.</p>';
        $subject = 'Pallet Calc Report — ' . number_format((int)($run['totalPerPallet'] ?? 0)) . ' / pallet · ' . ($run['palLabel'] ?? '');
        $html = ms_email_wrap($subject, 'Pallet fit summary, suggestions, and 3D preview', $emailBody);
        $res = ms_smtp_send_with_attachments([$to], $subject, $html, $attachments);
        echo json_encode($res);
        break;

    default:
        echo json_encode(['error' => 'Unknown action', 'available' => [
            'get_clients', 'add_client', 'delete_client',
            'get_workbooks', 'get_workbook', 'add_workbook', 'update_workbook',
            'update_flow', 'delete_workbook', 'save_workbook_detail',
            'get_recent', 'get_all_data',
            'get_revisions', 'get_revision_detail', 'restore_revision',
            'get_archived', 'restore_workbook', 'restore_client',
            'permanent_delete_workbook', 'permanent_delete_client',
            'upload_image', 'upload_art_file', 'upload_client_logo', 'delete_client_logo', 'delete_image', 'upload_video',
            'fetch_tracking_status', 'cron_refresh_tracking',
            'get_users', 'add_user', 'update_user', 'delete_user', 'change_password',
            'duplicate_workbook',
            'get_inventory', 'promote_to_sku', 'remove_sku',
            'get_commissions', 'set_commission_status', 'recompute_commissions', 'reset_commissions_pending',
            'commit_order_commissions', 'get_commission_payouts', 'update_commission_payout', 'set_commission_payout_status',
            'update_presence', 'get_presence', 'clear_presence',
            'push_cell_value', 'pull_cell_values',
            'diagnose_workbook', 'diagnose_revisions', 'merge_recover_workbook',
        ]]);
}
} catch (\Throwable $e) {
    if (!headers_sent()) { header('Content-Type: application/json'); }
    http_response_code(200); // keep the client's fetch happy; error is in the body
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()]);
}
