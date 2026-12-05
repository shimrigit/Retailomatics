<?php
// Screen 2 — main menu (spec §4.1). Two audiences:
//   • Desktop  — reached via index.php (pick user1/2/3). Full menu incl.
//     "switch user".
//   • Mobile   — reached via m/index.php (WhatsApp login link). Identified by
//     phone number; menu is PO-create + upload DN + history + logout.
//     "switch user" is desktop-only (identity there is the phone number, not
//     a pickable list). DN upload branches to a phone-camera/gallery capture
//     screen instead of desktop's local-folder browser — see dn_select_po.php.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
$generatorId = poagent_require_generator();

$isMobile    = !empty($_SESSION['poagent_mobile']);
$displayName = $_SESSION['poagent_display_name'] ?? $generatorId;

poagent_render_head('POAgent – תפריט ראשי');
?>
<h2>שלום, <?= htmlspecialchars($displayName) ?></h2>
<?php require_once __DIR__ . '/lib/Approvals.php';
if (poagent_is_purchasing_manager($generatorId)): $waiting = count(poagent_pending_approvals()); ?>
<a class="btn" href="approvals.php" style="<?= $waiting ? 'background:#8e44ad' : 'background:#7f8c8d' ?>">
    ✅ אישור הזמנות<?= $waiting ? " — {$waiting} ממתינות" : ' (אין ממתינות)' ?></a>
<div class="row-gap"></div>
<?php endif; ?>

<a class="btn" href="po_supplier.php">➕ צור הזמנת רכש (PO)</a>
<div class="row-gap"></div>
<a class="btn" href="dn_select_po.php">📷 העלה תעודת משלוח</a>
<div class="row-gap"></div>
<a class="btn secondary" href="po_list.php<?= $isMobile ? '?mine=1' : '' ?>">📋 היסטוריית הזמנות</a>
<div class="row-gap"></div>
<?php require_once __DIR__ . '/lib/UserRoles.php'; if (poagent_is_purchasing_manager($generatorId) || poagent_is_bou($generatorId)): ?>
<a class="btn secondary" href="reports.php">📊 דוחות</a>
<div class="row-gap"></div>
<?php endif; ?>
<?php if ($isMobile): ?>
<a class="btn secondary" href="m/logout.php">🚪 יציאה</a>
<?php else: ?>
<a class="btn secondary" href="users.php">👥 משתמשים והרשאות</a>
<div class="row-gap"></div>
<a class="btn secondary" href="notifications.php">🔔 נוטיפיקציות</a>
<div class="row-gap"></div>
<a class="btn secondary" href="links.php">🔗 קישור מחירונים</a>
<div class="row-gap"></div>
<?php require_once __DIR__ . '/lib/UserRoles.php'; if (poagent_is_purchasing_manager($generatorId) || poagent_is_bou($generatorId)): ?>
<a class="btn secondary" href="compliance.php">🔍 בדיקת תאימות מול פריוריטי</a>
<div class="row-gap"></div>
<?php endif; ?>
<a class="btn secondary" href="index.php?logout=1">🚪 יציאה / החלף משתמש</a>
<?php endif; ?>

<?php poagent_render_foot(); ?>
