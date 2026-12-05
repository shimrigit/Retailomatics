<?php
// PO detail view — reached from po_list.php's single unified action column
// (explicit request: unite the old separate DN column / VS column / view
// column, and unite the three separate pages they led to). Three panels
// side by side: PO on the RIGHT (always — same shared renderer,
// poagent_render_po_detail(), as po_success.php right after creation),
// then one row per delivery, each with the DN photo+data in the MIDDLE and
// its VS (variance report) on the LEFT. PO panel is sticky since it doesn't
// change per delivery; a PO can have more than one delivery (spec §5), so
// multiple DN/VS row-pairs stack under the shared PO panel.
session_start();
require_once __DIR__ . '/lib/ui_common.php';
require_once __DIR__ . '/lib/POStore.php';
require_once __DIR__ . '/lib/DNStore.php';
require_once __DIR__ . '/lib/VSStore.php';
require_once __DIR__ . '/lib/DiffEngine.php';
require_once __DIR__ . '/lib/UserRoles.php';
require_once __DIR__ . '/lib/Closure.php';
require_once __DIR__ . '/lib/POPdf.php';
require_once __DIR__ . '/lib/DNDelete.php';
$generatorId = poagent_require_generator();
$isBou = poagent_is_bou($generatorId);
$isPm = poagent_is_purchasing_manager($generatorId);

$coreName = $_GET['core_name'] ?? '';
// Core names are always <user>_<supplier>_<ddmmyy-His>_PO#####, built
// server-side by POStore::createPO() — reject anything that couldn't be one
// of ours before it ever reaches glob() in loadByCoreName().
$po = (is_string($coreName) && preg_match('/^[A-Za-z0-9_-]+$/', $coreName))
    ? POStore::loadByCoreName($coreName)
    : null;

if (!$po) {
    header('Location: po_list.php');
    exit;
}

$dns = DNStore::listForPo($coreName);
$vsByDnReference = [];
foreach (VSStore::listForPo($coreName) as $vs) {
    $vsByDnReference[$vs['dn_reference'] ?? ''] = $vs;
}
// A photo an FU uploaded but no BOU has processed yet (see lib/UserRoles.php)
// — DNStore::listForPo() above can't see it at all (it only finds finalized
// DN JSON, which doesn't exist until OCR has run), so without this it looked
// like the PO had no delivery at all, still inviting a new upload while one
// was already pending.
$pending = DNStore::findPendingImage($coreName);

$flash = $_SESSION['poagent_close_flash'] ?? null;
unset($_SESSION['poagent_close_flash']);
poagent_render_head('POAgent – הזמנה ' . ($po['unique_id'] ?? ''), 2000);
?>
<h2>הזמנת רכש — <?= htmlspecialchars($po['unique_id'] ?? '') ?></h2>
<?php poagent_render_nav(['חזרה להיסטוריה' => 'po_list.php', 'חזרה לתפריט' => 'main_menu.php']); ?>

<div class="poagent-sticky-layout">

    <div class="poagent-sticky-panel" style="flex:1 1 360px;">
        <?php poagent_render_po_detail($po); ?>
        <?php poagent_render_priority_link($po); ?>
        <?php if ($flash): ?>
            <p style="padding:8px 12px;border-radius:8px;background:<?= $flash['ok'] ? '#eef7ee' : '#fdecea' ?>"><?= htmlspecialchars($flash['msg']) ?></p>
        <?php endif; ?>
        <?php // "Sent to the supplier": done in Priority, marked here by hand (lib/Closure.php)
        if (in_array($po['status'] ?? '', ['open', 'prcv', 'preocr', 'closed'], true)): ?>
            <form method="post" action="po_close.php" style="margin-top:12px">
                <input type="hidden" name="core_name" value="<?= htmlspecialchars($coreName) ?>">
                <?php if (!empty($po['sent'])): ?>
                    <span style="color:#155724"><?= htmlspecialchars(poagent_sent_label($po)) ?></span>
                    <input type="hidden" name="act" value="unsent">
                    <button type="submit" style="display:inline;width:auto;background:none;border:none;color:#888;text-decoration:underline;cursor:pointer;padding:0 6px;font-size:13px">בטל סימון</button>
                <?php elseif (in_array($po['status'] ?? '', ['open', 'preocr'], true)): ?>
                    <input type="hidden" name="act" value="sent">
                    <button type="submit" class="btn secondary" style="margin:0">📤 סמן: נשלחה לספק</button>
                <?php endif; ?>
            </form>
        <?php endif; ?>
        <?php // the approved order as a PDF to forward to the supplier (lib/POPdf.php)
        if (in_array($po['status'] ?? '', ['open', 'prcv', 'preocr', 'closed'], true)): ?>
            <div style="margin-top:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap">
                <a class="btn secondary" style="margin:0;width:auto;padding:8px 14px" href="po_pdf.php?core_name=<?= urlencode($coreName) ?>" target="_blank">📄 הזמנה ב-PDF</a>
                <form method="post" action="po_pdf.php" style="margin:0">
                    <input type="hidden" name="core_name" value="<?= htmlspecialchars($coreName) ?>">
                    <button type="submit" style="display:inline;width:auto;background:none;border:none;color:#2c6fbb;text-decoration:underline;cursor:pointer;padding:0;font-size:13px">שלח אליי (מייל<?= preg_match('/^\d{9,15}$/', $generatorId) ? ' + וואטסאפ' : '' ?>)</button>
                </form>
                <?php if (!empty($po['pdf_sent'])): ?><span class="muted" style="font-size:12px">נשלח ל<?= htmlspecialchars($po['pdf_sent']['to_name'] ?: $po['pdf_sent']['to']) ?> · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($po['pdf_sent']['at']))) ?> · <?= htmlspecialchars(poagent_po_pdf_label($po['pdf_sent']) ?: ($po['pdf_sent']['error'] ?? '')) ?></span><?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($isPm && in_array($po['status'] ?? '', ['open', 'prcv', 'preocr'], true)):
            $endAct = poagent_end_action($po); $isCancel = $endAct === 'cancel'; $outstanding = poagent_close_outstanding($po); ?>
            <details class="close-po" style="margin-top:18px;border:1px solid #c9d3df;border-radius:8px;padding:10px 14px">
                <summary style="cursor:pointer;font-weight:bold"><?= $isCancel ? '✖ בטל הזמנה' : '🔒 סגור הזמנה' ?> (החלטת מנהל רכש)</summary>
                <?php if (!in_array($endAct, ['close', 'cancel'], true)): ?>
                    <p class="muted"><?= htmlspecialchars($endAct) ?></p>
                <?php else: ?>
                    <p style="font-size:14px;color:#555;margin:8px 0">
                        <?php if ($isCancel): ?>
                            לא הגיע עדיין כלום להזמנה — היא תבוטל (לא נמחקת: נשארת ברשימה ובדוחות).
                            <?php if (!empty($po['sent'])): ?><br><strong style="color:#a94400">⚠ ההזמנה סומנה כנשלחה לספק — עדכן אותו על הביטול.</strong><?php endif; ?>
                        <?php else: ?>
                            ההזמנה תיסגר ולא יחכו יותר לפריטים. תעודות המשלוח והפערים נשמרים כמו שהם.
                            <?php if ($outstanding): ?><br><strong>לא סופקו:</strong>
                                <?= htmlspecialchars(implode(' · ', array_map(fn($o) => "{$o['name']} ({$o['received']}/{$o['ordered']})", $outstanding))) ?>
                            <?php endif; ?>
                        <?php endif; ?>
                    </p>
                    <form method="post" action="po_close.php">
                        <input type="hidden" name="core_name" value="<?= htmlspecialchars($coreName) ?>">
                        <input type="hidden" name="act" value="<?= $endAct ?>">
                        <?php $first = true; foreach ($isCancel ? POAGENT_CANCEL_REASONS : POAGENT_CLOSE_REASONS as $k => $t): ?>
                            <label style="display:block;margin:4px 0"><input type="radio" name="reason" value="<?= $k ?>" style="width:auto" <?= $first ? 'checked' : '' ?>> <?= htmlspecialchars($t) ?></label>
                        <?php $first = false; endforeach; ?>
                        <input type="text" name="note" placeholder="הערה (חובה ב&quot;אחר&quot;)" style="width:100%;margin:6px 0">
                        <button type="submit" class="btn" onclick="return confirm('<?= $isCancel ? 'לבטל את ההזמנה?' : 'לסגור את ההזמנה?' ?>')"><?= $isCancel ? '✖ בטל הזמנה' : '🔒 סגור הזמנה' ?></button>
                    </form>
                <?php endif; ?>
            </details>
        <?php endif; ?>
        <?php $pCancel = ($po['closure']['kind'] ?? 'close') === 'cancel';
        if (poagent_closure_priority_pending($po)): ?>
            <div style="margin-top:14px;background:#fff4e5;border:1px solid #f0c27b;border-radius:8px;padding:10px 14px">
                <strong>⚠ ההזמנה עדיין פתוחה בפריוריטי<?= !empty($po['priority']['po_number']) ? ' (' . htmlspecialchars($po['priority']['po_number']) . ')' : '' ?></strong>
                <?php if ($pCancel): ?>
                    — בטל אותה שם ידנית, ואז סמן כאן.
                    <?php if (!empty($po['sent'])): ?><br>היא סומנה כנשלחה לספק — עדכן אותו על הביטול.<?php endif; ?>
                <?php else: ?>
                    — עם יתרה שלא תסופק:
                    <?= htmlspecialchars(implode(' · ', array_map(fn($o) => "{$o['name']} {$o['missing']}", $po['closure']['outstanding'] ?? []))) ?>.
                    <br>סגור אותה שם ידנית, ואז סמן כאן.
                <?php endif; ?>
                <form method="post" action="po_close.php" style="margin-top:8px">
                    <input type="hidden" name="core_name" value="<?= htmlspecialchars($coreName) ?>">
                    <input type="hidden" name="act" value="priority_closed">
                    <button type="submit" class="btn"><?= $pCancel ? '✔ ביטלתי בפריוריטי' : '✔ סגרתי בפריוריטי' ?></button>
                </form>
            </div>
        <?php elseif (!empty($po['closure']['priority_closed_at'])): ?>
            <p class="muted" style="margin-top:10px">✔ <?= $pCancel ? 'בוטלה' : 'נסגרה' ?> גם בפריוריטי — סומן ע"י <?= htmlspecialchars($po['closure']['priority_closed_by_name'] ?? '') ?>
                · <?= htmlspecialchars(date('d/m/Y H:i', strtotime($po['closure']['priority_closed_at']))) ?></p>
        <?php endif; ?>
        <?php if (!empty($po['closure'])): ?>
            <p class="muted" style="margin-top:10px;font-size:13px">ההזמנה סופית. כדי להמשיך — הזמנה חדשה (או שכפול).</p>
        <?php endif; ?>
    </div>

    <div class="poagent-sticky-fill" style="flex:3 1 900px; display:flex; flex-direction:column; gap:36px;">
        <?php if (($po['status'] ?? '') === 'pending'): ?>
            <p class="muted">⏳ ההזמנה ממתינה לאישור מנהל רכש — תעודות משלוח נקלטות רק אחרי האישור.</p>
        <?php elseif (empty($dns) && $pending === null): ?>
            <p class="muted">טרם התקבלו תעודות משלוח עבור הזמנה זו.</p>
            <?php if (in_array($po['status'] ?? '', ['open', 'prcv'], true)):   // not for a cancelled / closed order ?>
                <a class="btn" href="dn_select_po.php">📷 העלה תעודת משלוח</a>
            <?php endif; ?>
        <?php else: ?>
            <?php $vsRecordsSoFar = []; ?>
            <?php foreach ($dns as $i => $dn): ?>
                <?php
                    $matchingVs = $vsByDnReference[$dn['dn_core_name'] ?? ''] ?? null;
                    if ($matchingVs !== null) {
                        $vsRecordsSoFar[] = $matchingVs;
                    }
                ?>
                <div>
                    <h3 style="margin-top:0;color:#555">
                        משלוח #<?= $i + 1 ?>
                        <?php if (!empty($dn['extracted_at'])): ?>
                            <span class="muted" style="font-size:16px;font-weight:normal">
                                (<?= htmlspecialchars(date('d/m/Y H:i', strtotime($dn['extracted_at']))) ?>)
                            </span>
                        <?php endif; ?>
                    </h3>
                    <div style="display:flex; flex-wrap:wrap; gap:24px; align-items:flex-start;">
                        <div style="flex:1 1 420px; min-width:0;">
                            <h4 style="margin-top:0;color:#555">📄 תעודת משלוח (DN)</h4>
                            <?php poagent_render_dn_pages($dn['image_filename'] ?? '', 'תמונת תעודת משלוח', '65vh'); ?>
                            <div class="row-gap"></div>
                            <?php poagent_render_dn_detail($dn); ?>
                        </div>
                        <div style="flex:1 1 420px; min-width:0;">
                            <h4 style="margin-top:0;color:#555">📊 דוח שונות (VS)</h4>
                            <?php if ($matchingVs !== null): ?>
                                <?php poagent_render_vs_detail($matchingVs); ?>
                                <?php
                                    // Cumulative: reflects everything received up to and
                                    // including THIS delivery — same "remaining" philosophy
                                    // as the Diff Engine itself, not just this one VS in isolation.
                                    poagent_render_variance_summary(DiffEngine::summarizeForPo($po, $vsRecordsSoFar), POStore::bestPriceNote($po));
                                    poagent_render_priority_receive_link($po, $dn);
                                ?>
                                <?php // a delivery note uploaded by mistake: the last one can be deleted (lib/DNDelete.php)
                                if ($i === count($dns) - 1 && poagent_dn_delete_blocker($po, (string) ($dn['dn_core_name'] ?? ''), $generatorId) === ''): ?>
                                    <details style="margin-top:14px;border:1px solid #e3c4c4;border-radius:8px;padding:8px 12px">
                                        <summary style="cursor:pointer;color:#a33">🗑 מחק תעודה זו (הועלתה בטעות)</summary>
                                        <form method="post" action="dn_delete.php" style="margin-top:8px">
                                            <input type="hidden" name="po_core_name" value="<?= htmlspecialchars($coreName) ?>">
                                            <input type="hidden" name="dn_core_name" value="<?= htmlspecialchars((string) $dn['dn_core_name']) ?>">
                                            <input type="text" name="reason" placeholder="למה? (למשל: תעודה של ספק אחר)" maxlength="200" style="width:100%">
                                            <p class="muted" style="font-size:13px;margin:6px 0">התעודה ודוח השונות שלה יוסרו מההזמנה (נשמרים בצד), והסטטוס יחושב מחדש. מייל פערים שכבר נשלח לא מבוטל.</p>
                                            <button type="submit" class="btn secondary" style="margin:0;width:auto" onclick="return confirm('למחוק את התעודה מההזמנה?')">🗑 מחק תעודה</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            <?php else: ?>
                                <p class="muted">לא נמצא דוח שונות עבור תעודה זו.</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <?php // The next delivery of a partly received PO (one pending photo at a time — see dn_select_po.php).
            if ($pending === null && in_array($po['status'] ?? '', ['open', 'prcv'], true)): ?>
                <div>
                    <a class="btn" href="<?= !empty($_SESSION['poagent_mobile']) ? 'dn_capture.php' : 'dn_browse.php' ?>?po_core_name=<?= urlencode($coreName) ?>">
                        📷 העלה תעודת משלוח נוספת</a>
                </div>
            <?php endif; ?>

            <?php if ($pending !== null): ?>
                <div>
                    <h3 style="margin-top:0;color:#555">
                        משלוח #<?= count($dns) + 1 ?> &nbsp;<span class="badge preocr">ממתין לעיבוד OCR</span>
                    </h3>
                    <div style="display:flex; flex-wrap:wrap; gap:24px; align-items:flex-start;">
                        <div style="flex:1 1 420px; min-width:0;">
                            <h4 style="margin-top:0;color:#555">📄 תעודת משלוח (DN) — טרם עובדה</h4>
                            <?php poagent_render_dn_pages($pending['image_filename'], 'תמונת תעודת משלוח (ממתינה לעיבוד)', '65vh'); ?>
                            <p class="muted row-gap">
                                התמונה נשמרה וממתינה לעיבוד OCR על ידי צוות המשרד. לא ניתן להעלות תעודה
                                נוספת עד שתמונה זו תעובד או תימחק.
                            </p>
                            <?php if ($isBou): ?>
                                <a class="btn" href="dn_process_ocr.php?po_core_name=<?= urlencode($coreName) ?>">🔄 עבד OCR עכשיו</a>
                                <div class="row-gap"></div>
                            <?php endif; ?>
                            <form method="post" action="dn_delete_pending.php"
                                  onsubmit="return confirm('למחוק את התמונה הממתינה? ניתן יהיה להעלות תמונה חדשה מיד אחרי.');">
                                <input type="hidden" name="po_core_name" value="<?= htmlspecialchars($coreName) ?>">
                                <button type="submit" class="btn secondary">🗑️ מחק ותעלה מחדש</button>
                            </form>
                        </div>
                        <div style="flex:1 1 420px; min-width:0;">
                            <p class="muted">דוח שונות יופק לאחר עיבוד ה-OCR.</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

</div>

<div class="row-gap"></div>
<a class="btn secondary" href="po_list.php">חזרה להיסטוריה</a>
<div class="row-gap"></div>
<a class="btn secondary" href="main_menu.php">חזרה לתפריט</a>
<?php poagent_render_foot(); ?>
