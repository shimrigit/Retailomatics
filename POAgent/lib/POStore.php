<?php
// POStore.php — DataStore adapter (spec §7) for PO records in POdir/.
// Owns the only code path that renames a PO's status suffix (spec §8.7)
// and the atomic PO##### counter (spec §8.2).

require_once __DIR__ . '/filename_utils.php';

// Tests (POAgent/tests/) define POAGENT_PODIR / POAGENT_COUNTER_DIR first — their own folders, never the real ones.
if (!defined('POAGENT_PODIR')) define('POAGENT_PODIR', __DIR__ . '/../POdir');

// The counter lives in its own directory, deliberately separate from
// POdir/ — POdir/ is gitignored (generated PO records, not source), and the
// counter must never disappear as a side effect of that (e.g. someone
// treating POdir/ as disposable and wiping it). If the counter file is ever
// lost/deleted anyway, nextPoId() below does NOT try to reconstruct it from
// existing PO records — it silently restarts at PO00001 (see
// POAgentNotes.md "what happens if the counter file gets deleted"). Worst
// case, restore it manually: create POcounter/.po_counter containing the
// last-used number as plain text.
if (!defined('POAGENT_COUNTER_DIR')) define('POAGENT_COUNTER_DIR', __DIR__ . '/../POcounter');
define('POAGENT_PO_COUNTER_FILE', POAGENT_COUNTER_DIR . '/.po_counter');

// Cap on the human-readable name stored alongside generator_id (mobile POs
// only — desktop's generator_id, "user1"/"user2"/"user3", is already
// display-friendly and never gets a separate name). 40 chars: generous
// compared to WhatsApp's own profile-name limit (25 chars) — the closest
// "industry standard" reference, since this name usually originates as
// either a WhatsApp contact name or the apps.json allowlist nickname — but
// this renders on our own screens, not a WhatsApp UI element with WhatsApp's
// tighter space constraints, so there's no reason to match it exactly.
define('POAGENT_GENERATOR_NAME_MAX_CHARS', 40);

class POStore
{
    /** Atomically allocate the next PO##### id, e.g. "PO0004" (spec §8.2). */
    public static function nextPoId(): string
    {
        if (!is_dir(POAGENT_PODIR)) {
            mkdir(POAGENT_PODIR, 0777, true);
        }
        if (!is_dir(POAGENT_COUNTER_DIR)) {
            mkdir(POAGENT_COUNTER_DIR, 0777, true);
        }

        $fh = fopen(POAGENT_PO_COUNTER_FILE, 'c+');
        if ($fh === false) {
            throw new RuntimeException('Cannot open PO counter file');
        }

        try {
            if (!flock($fh, LOCK_EX)) {
                throw new RuntimeException('Cannot lock PO counter file');
            }
            $current = (int) trim((string) stream_get_contents($fh));
            $next = $current + 1;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, (string) $next);
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        return 'PO' . str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }

    /**
     * Create a PO: allocates the ID, builds the core name, writes the JSON
     * record (status "open"), returns the full record including core_name.
     *
     * $items: [ ['barcode'=>, 'name'=>, 'qty'=>, 'unit_price_agorot'=>], ... ]
     *
     * $generatorName is a human-readable display nickname (e.g. a WhatsApp
     * contact/allowlist name for a mobile-created PO) — display only, never
     * an identity: generator_id (phone number for mobile, "user1"/"user2"/
     * "user3" for desktop) stays the sole key used for matching/filtering
     * POs. Stored once at creation time (a snapshot, like every other field
     * here) so a later rename in apps.json doesn't rewrite history. Null/
     * blank (desktop, or no session name to pull from) falls back to
     * generator_id itself, which is already display-friendly there.
     */
    public static function createPO(string $generatorId, string $supplierId, array $items, ?string $generatorName = null, ?string $deliveryDate = null, array $extra = [], string $status = 'open'): array
    {
        $poId = self::nextPoId();
        $timestamp = date('dmy-His');

        $userSeg = poagent_sanitize_segment($generatorId);
        $supplierSeg = poagent_sanitize_segment($supplierId);
        $coreName = "{$userSeg}_{$supplierSeg}_{$timestamp}_{$poId}";

        $generatorName = trim((string) $generatorName);
        if ($generatorName === '') {
            $generatorName = $generatorId;
        }
        $generatorName = mb_substr($generatorName, 0, POAGENT_GENERATOR_NAME_MAX_CHARS);

        $record = [
            'unique_id'      => $poId,
            'core_name'      => $coreName,
            'generator_id'   => $generatorId, // raw value kept in JSON body, never reconstructed from filename (§6.2)
            'generator_name' => $generatorName, // display only — see the doc comment above
            'supplier_id'    => $supplierId,
            'date_generated' => date('c'),
            'status'         => $status,   // 'open', or 'pending' = waiting for a purchasing manager (lib/Approvals.php)
            // Requested delivery date, Y-m-d — Priority requires one per order
            // line (תאריך אספקה). Null for POs created without one (WhatsApp
            // flow, older POs): priority_create.php asks for it then.
            'delivery_date'  => $deliveryDate,
            'items'          => $items,
        ] + $extra;   // e.g. 'source' => 'wa_a' (WhatsApp benchmark method); never overrides the fields above

        if (!in_array($status, ['open', 'pending'], true)) throw new InvalidArgumentException("A new PO is open or pending, not $status");
        $path = POAGENT_PODIR . "/{$coreName}_{$status}.json";
        poagent_write_json_atomic($path, $record);

        return $record;
    }

    /**
     * List PO records, optionally filtered by generator/status.
     * Filename-glob based — the naming convention IS the index (spec §8.1).
     */
    public static function listPOs(?string $generatorId = null, ?string $status = null): array
    {
        $userSeg = $generatorId !== null ? poagent_sanitize_segment($generatorId) : '*';
        $statusSeg = $status ?? '*';
        $pattern = POAGENT_PODIR . "/{$userSeg}_*_*_PO*_{$statusSeg}.json";

        $records = [];
        foreach (glob($pattern) as $path) {
            $data = json_decode(file_get_contents($path), true);
            if ($data !== null) {
                $records[] = $data;
            }
        }

        // Newest first for the history/status view (two in the same second: the higher PO number).
        usort($records, fn($a, $b) => strcmp($b['date_generated'] ?? '', $a['date_generated'] ?? '')
            ?: strcmp($b['unique_id'] ?? '', $a['unique_id'] ?? ''));
        return $records;
    }

    /** $generatorId's newest PO to $supplierId (any status but cancelled), or null — WhatsApp's "הזמן שוב". */
    public static function lastPoFor(string $generatorId, string $supplierId): ?array
    {
        foreach (self::listPOs($generatorId) as $po) {   // newest first
            if (($po['supplier_id'] ?? '') === $supplierId && ($po['status'] ?? '') !== 'cancelled') return $po;
        }
        return null;
    }

    /** The suppliers $generatorId ordered from lately, newest first, each once. */
    public static function recentSuppliersFor(string $generatorId, int $limit = 10): array
    {
        $out = [];
        foreach (self::listPOs($generatorId) as $po) {
            $s = (string) ($po['supplier_id'] ?? '');
            if ($s !== '' && ($po['status'] ?? '') !== 'cancelled' && !in_array($s, $out, true)) $out[] = $s;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /**
     * "מחיר מיטבי לכל השורות" / "מחיר מיטבי לחלק מהשורות" when lines were ordered at 0 ("מיטבי" — the supplier
     * gives the best price; what comes back is not a price gap), else ''.
     */
    public static function bestPriceNote(array $po): string
    {
        $items = $po['items'] ?? [];
        $best = count(array_filter($items, fn($it) => (int) ($it['unit_price_agorot'] ?? 0) === 0));
        if ($best === 0) return '';
        return $best === count($items) ? 'מחיר מיטבי לכל השורות' : 'מחיר מיטבי לחלק מהשורות';
    }

    /** A unit price for display: "12.50 ₪", or "מיטבי" for 0. */
    public static function priceLabel(int $agorot): string
    {
        return $agorot > 0 ? number_format($agorot / 100, 2) . ' ₪' : 'מיטבי';
    }

    /** Sum of qty * unit_price_agorot across a PO record's line items. */
    public static function totalAgorot(array $po): int
    {
        $total = 0;
        foreach ($po['items'] ?? [] as $item) {
            $total += (int) ($item['qty'] ?? 0) * (int) ($item['unit_price_agorot'] ?? 0);
        }
        return $total;
    }

    /** Load a PO by its stable core name, regardless of current status suffix (spec §6.2). */
    public static function loadByCoreName(string $coreName): ?array
    {
        foreach (glob(POAGENT_PODIR . "/{$coreName}_*.json") as $path) {
            $data = json_decode(file_get_contents($path), true);
            if ($data !== null) {
                return $data;
            }
        }
        return null;
    }

    /**
     * Rename a PO's status suffix (open/prcv/closed/cancelled) — the ONLY
     * code path allowed to change it (spec §8.7). Core name is unaffected,
     * so nothing referencing it by core name ever breaks.
     */
    public static function setStatus(string $coreName, string $newStatus): void
    {
        $current = null;
        foreach (glob(POAGENT_PODIR . "/{$coreName}_*.json") as $path) {
            $current = $path;
            break;
        }
        if ($current === null) {
            throw new RuntimeException("PO not found: $coreName");
        }

        $data = json_decode(file_get_contents($current), true);
        $data['status'] = $newStatus;

        $newPath = POAGENT_PODIR . "/{$coreName}_{$newStatus}.json";
        poagent_write_json_atomic($newPath, $data);
        if ($newPath !== $current) {
            unlink($current);
        }
    }

    /**
     * Records the PO's Priority counterpart in its JSON ("priority" key):
     * the Priority order number (PO26..., which is NOT the POAgent PO#####),
     * whether it was completed, totals, price differences. Its presence is
     * what stops the same PO from being created in Priority twice. Status
     * suffix and core name are unaffected.
     */
    public static function setPriorityInfo(string $coreName, ?array $info): void
    {
        self::updateField($coreName, 'priority', $info);
    }

    /** The purchasing-manager approval record of a PO (lib/Approvals.php). */
    public static function setApproval(string $coreName, array $approval): void
    {
        self::updateField($coreName, 'approval', $approval);
    }

    /** The orders a purchasing manager duplicated this one into (lib/Approvals.php): [{unique_id, core_name, supplier_id}]. */
    public static function setDuplicates(string $coreName, array $duplicates): void
    {
        self::updateField($coreName, 'duplicates', $duplicates);
    }

    /** Replaces the lines of a PO (a purchasing manager's edit while it waits for approval — lib/Approvals.php). */
    public static function setItems(string $coreName, array $items): void
    {
        self::updateField($coreName, 'items', array_values($items));
    }

    /** The edit history of a PO: [{at, by, by_name, changes: [Hebrew lines]}]. */
    public static function setEdits(string $coreName, array $edits): void
    {
        self::updateField($coreName, 'edits', $edits);
    }

    /** A purchasing manager's decision to close the PO (lib/Closure.php), or null to drop it (reopened). */
    public static function setClosure(string $coreName, ?array $closure): void
    {
        self::updateField($coreName, 'closure', $closure);
    }

    /** Sent to the supplier (marked by hand — done in Priority): {at, by, by_name}, or null to unmark. */
    public static function setSent(string $coreName, ?array $sent): void
    {
        self::updateField($coreName, 'sent', $sent);
    }

    /** Earlier closures that were reopened: [closure + reopened_by, reopened_by_name, reopened_at]. */
    public static function setClosureHistory(string $coreName, array $history): void
    {
        self::updateField($coreName, 'closure_history', $history);
    }

    /** The approved order sent as a PDF to the purchasing manager (lib/POPdf.php): {at, to, to_name, email, whatsapp}. */
    public static function setPdfSent(string $coreName, ?array $pdf): void
    {
        self::updateField($coreName, 'pdf_sent', $pdf);
    }

    /** Delivery notes deleted as uploaded by mistake (lib/DNDelete.php): [{dn_core_name, delivery_index, by, by_name, at, reason}]. */
    public static function setDeletedDeliveries(string $coreName, array $list): void
    {
        self::updateField($coreName, 'deleted_deliveries', $list);
    }

    /** Sets the requested delivery date (Y-m-d) of a PO that has none yet. */
    public static function setDeliveryDate(string $coreName, string $deliveryDate): void
    {
        self::updateField($coreName, 'delivery_date', $deliveryDate);
    }

    /** Sets (or, with null, removes) one top-level field of a PO's JSON. */
    private static function updateField(string $coreName, string $field, $value): void
    {
        $paths = glob(POAGENT_PODIR . "/{$coreName}_*.json");
        if (!$paths) {
            throw new RuntimeException("PO not found: $coreName");
        }
        $data = json_decode(file_get_contents($paths[0]), true);
        if ($value === null) {
            unset($data[$field]);
        } else {
            $data[$field] = $value;
        }
        poagent_write_json_atomic($paths[0], $data);
    }
}
