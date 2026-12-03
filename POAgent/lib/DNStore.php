<?php
// DNStore.php — DataStore adapter (spec §7) for DN images/records in DNdir/.
// Stage 1 (spec §9 step 3): image import only — copy a chosen local photo
// into DNdir/, named per spec §6.3. OCR extraction (DNOcr, Stage 2) and
// writing the finalized DN JSON record (finalize(), Stage 3) land later.

// A delivery note of several pages (sent from WhatsApp, whatsapp/dn_chat.php):
// page 1 is "<dn_core_name>.<ext>" as always, page N is "<dn_core_name>_p<N>.<ext>"
// next to it. Everything that works with page 1 still does; pagePaths() /
// pageFilenames() give all of them (OCR, the photo panels).

require_once __DIR__ . '/filename_utils.php';

// Tests (POAgent/tests/) define it first — their own folder.
if (!defined('POAGENT_DNDIR')) define('POAGENT_DNDIR', __DIR__ . '/../DNdir');

class DNStore
{
    private const ALLOWED_IMAGE_EXT = ['jpg', 'jpeg', 'png'];

    /** Every page of the DN whose page 1 is $firstPath, in order (page 1 first). */
    public static function pagePaths(string $firstPath): array
    {
        $base = pathinfo($firstPath, PATHINFO_FILENAME);
        $pages = [];
        foreach (glob(dirname($firstPath) . '/' . $base . '_p*.*') ?: [] as $p) {
            if (preg_match('/_p(\d+)\.(jpe?g|png)$/i', $p, $m) && pathinfo($p, PATHINFO_FILENAME) === "{$base}_p{$m[1]}") {
                $pages[(int) $m[1]] = $p;
            }
        }
        ksort($pages);
        return array_merge([$firstPath], array_values($pages));
    }

    /** The same by file name (DNdir/), for the photo panels. */
    public static function pageFilenames(string $firstFilename): array
    {
        return array_map('basename', self::pagePaths(POAGENT_DNDIR . '/' . basename($firstFilename)));
    }

    /**
     * Saves a DN's pages (image bytes, in order) for a PO — page 1 under a new
     * dn_core_name, the rest as its _p2, _p3… Same naming as the uploads, so
     * the result is an ordinary pending DN (no JSON yet) for the office's OCR.
     * $pages: [['bytes' => ..., 'ext' => 'jpg'|'png'], ...]
     * Returns ['dn_core_name', 'image_path', 'image_filename', 'pages' => [paths]].
     */
    public static function importPages(string $poCoreName, array $pages): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $poCoreName)) {
            throw new InvalidArgumentException('Invalid PO core name');
        }
        if (!$pages) {
            throw new RuntimeException('no pages');
        }
        foreach ($pages as $p) {
            if (!in_array($p['ext'] ?? '', self::ALLOWED_IMAGE_EXT, true)) throw new RuntimeException('סוג קובץ לא נתמך');
        }
        [$dnCoreName, $firstPath] = self::allocateDestPath($poCoreName, $pages[0]['ext']);
        $paths = [];
        foreach ($pages as $i => $p) {
            $path = $i === 0 ? $firstPath : POAGENT_DNDIR . "/{$dnCoreName}_p" . ($i + 1) . ".{$p['ext']}";
            if (file_put_contents($path, $p['bytes']) === false) {
                foreach ($paths as $done) @unlink($done);
                throw new RuntimeException('שגיאה בשמירת התמונה ל-DNdir');
            }
            $paths[] = $path;
        }
        self::discardPendingExcept($poCoreName, $dnCoreName);
        return ['dn_core_name' => $dnCoreName, 'image_path' => $firstPath, 'image_filename' => basename($firstPath), 'pages' => $paths];
    }

    /**
     * Resolve the default folder the DN folder-browser opens in: the real
     * (possibly OneDrive-redirected) Desktop's "DN pictures" folder if it
     * exists, else the same folder name under a non-redirected Desktop,
     * else Desktop itself, else the user's home directory as a last resort
     * — so a machine that hasn't set up "DN pictures" yet still opens
     * somewhere sane instead of erroring.
     */
    public static function defaultBrowseDir(): string
    {
        $home = getenv('USERPROFILE') ?: getenv('HOME') ?: '';
        $candidates = [
            $home . '\\OneDrive\\Desktop\\DN pictures',
            $home . '\\Desktop\\DN pictures',
            $home . '\\OneDrive\\Desktop',
            $home . '\\Desktop',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_dir($candidate)) {
                return $candidate;
            }
        }
        return $home !== '' ? $home : sys_get_temp_dir();
    }

    /**
     * Copy a chosen local image file into DNdir/, named per spec §6.3:
     * <PO_core_name>_DN_<ddmmyy-hhmmss>.<ext> — original extension kept
     * (real WhatsApp-sourced photos are .jpeg; see NPharmonized/process.php
     * for the same convention elsewhere in this codebase).
     *
     * Returns ['dn_core_name', 'image_path', 'image_filename'].
     */
    public static function importImage(string $poCoreName, string $sourcePath): array
    {
        // Same core-name whitelist convention as po_view.php's core_name
        // guard — PO core names are always plain sanitized segments, never
        // containing anything outside this set.
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $poCoreName)) {
            throw new InvalidArgumentException('Invalid PO core name');
        }
        if (!is_file($sourcePath)) {
            throw new RuntimeException("קובץ המקור לא נמצא: $sourcePath");
        }

        $ext = strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMAGE_EXT, true)) {
            throw new RuntimeException(
                "סוג קובץ לא נתמך: .$ext (נתמכים: " . implode(', ', self::ALLOWED_IMAGE_EXT) . ')'
            );
        }

        [$dnCoreName, $destPath] = self::allocateDestPath($poCoreName, $ext);

        if (!copy($sourcePath, $destPath)) {
            throw new RuntimeException('שגיאה בהעתקת הקובץ ל-DNdir');
        }
        self::discardPendingExcept($poCoreName, $dnCoreName);

        return [
            'dn_core_name'   => $dnCoreName,
            'image_path'     => $destPath,
            'image_filename' => basename($destPath),
        ];
    }

    /**
     * Mobile counterpart of importImage() — the photo arrives as an HTTP
     * upload (phone camera/gallery via dn_capture.php) instead of a path on
     * this machine's own filesystem. $file is one $_FILES[...] entry.
     * Same naming convention, same return shape, so the caller (dn_import.php)
     * doesn't need to know which path a given delivery came in through.
     */
    public static function importUploadedImage(string $poCoreName, array $file): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $poCoreName)) {
            throw new InvalidArgumentException('Invalid PO core name');
        }

        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('לא נבחרה תמונה');
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException("שגיאה בהעלאת התמונה (קוד $error)");
        }
        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
            throw new RuntimeException('קובץ שהועלה לא תקין');
        }

        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMAGE_EXT, true)) {
            // A phone camera capture sometimes reports a filename with no
            // real extension (e.g. "image.tmp" / a bare blob name) — sniff
            // the actual image type from its bytes instead of rejecting a
            // perfectly good photo over a missing/odd name.
            $info = @getimagesize($tmpPath);
            $ext = match ($info[2] ?? null) {
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_PNG  => 'png',
                default        => $ext,
            };
        }
        if (!in_array($ext, self::ALLOWED_IMAGE_EXT, true)) {
            throw new RuntimeException(
                'סוג קובץ לא נתמך' . ($ext !== '' ? ": .$ext" : '')
                . ' (נתמכים: ' . implode(', ', self::ALLOWED_IMAGE_EXT) . ')'
            );
        }

        [$dnCoreName, $destPath] = self::allocateDestPath($poCoreName, $ext);

        if (!move_uploaded_file($tmpPath, $destPath)) {
            throw new RuntimeException('שגיאה בשמירת התמונה שהועלתה ל-DNdir');
        }
        self::discardPendingExcept($poCoreName, $dnCoreName);

        return [
            'dn_core_name'   => $dnCoreName,
            'image_path'     => $destPath,
            'image_filename' => basename($destPath),
        ];
    }

    /**
     * Shared by importImage()/importUploadedImage() — the spec §6.3 naming
     * convention (<PO_core_name>_DN_<ddmmyy-hhmmss>.<ext>), plus a same-second
     * collision guard. Ensures DNdir/ exists.
     *
     * @return array{0: string, 1: string} [dn_core_name, dest_path]
     */
    private static function allocateDestPath(string $poCoreName, string $ext): array
    {
        if (!is_dir(POAGENT_DNDIR)) {
            mkdir(POAGENT_DNDIR, 0777, true);
        }

        $timestamp = date('dmy-His');
        $dnCoreName = "{$poCoreName}_DN_{$timestamp}";
        $destPath = POAGENT_DNDIR . "/{$dnCoreName}.{$ext}";

        if (file_exists($destPath)) {
            $dnCoreName .= '-' . substr(uniqid(), -4);
            $destPath = POAGENT_DNDIR . "/{$dnCoreName}.{$ext}";
        }

        return [$dnCoreName, $destPath];
    }

    /**
     * Write the finalized DN JSON record to DNdir/ (spec §6.3), alongside
     * the already-copied image from importImage(). Stage 3 (barcode
     * matching + manual review UI) is simplified for now — see caller
     * (dn_import.php) — but the write path itself is the real one the
     * eventual Review screen will also use.
     */
    public static function finalize(string $dnCoreName, array $data): void
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $dnCoreName)) {
            throw new InvalidArgumentException('Invalid DN core name');
        }
        $path = POAGENT_DNDIR . "/{$dnCoreName}.json";
        poagent_write_json_atomic($path, $data);
    }

    /** One finalized DN record by its core name, or null. */
    public static function loadByCoreName(string $dnCoreName): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $dnCoreName)) {
            return null;
        }
        $path = POAGENT_DNDIR . "/{$dnCoreName}.json";
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        return is_array($data) ? $data : null;
    }

    /**
     * The DN's goods receipt in Priority (GR26..., see
     * PriorityTasks::receiveGoods()) — stored in the DN record's "priority"
     * field, like a PO's Priority order (POStore::setPriorityInfo()).
     */
    public static function setPriorityInfo(string $dnCoreName, array $info): void
    {
        $data = self::loadByCoreName($dnCoreName);
        if ($data === null) {
            throw new RuntimeException("DN not found: $dnCoreName");
        }
        $data['priority'] = $info;
        poagent_write_json_atomic(POAGENT_DNDIR . "/{$dnCoreName}.json", $data);
    }

    /**
     * The pending, not-yet-OCR'd photo for a PO — an FU's upload (see
     * UserRoles.php) saves the image via importImage()/importUploadedImage()
     * but never calls finalize(), so it sits in DNdir/ with no matching
     * "<dn_core_name>.json" alongside it. That gap IS the "pending" marker —
     * no separate state file needed, matching this codebase's existing
     * filename-glob-is-the-index convention (spec §8.1). A PO should only
     * ever have at most one of these at a time (dn_select_po.php excludes a
     * PO already in "preocr" from taking a second delivery) — if more than
     * one somehow exists, the newest (by the timestamp baked into the
     * filename) is returned.
     *
     * Returns ['dn_core_name', 'image_path', 'image_filename'] or null.
     */
    public static function findPendingImage(string $poCoreName): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $poCoreName)) {
            return null;
        }
        $extPattern = '{' . implode(',', self::ALLOWED_IMAGE_EXT) . '}';
        $matches = glob(POAGENT_DNDIR . "/{$poCoreName}_DN_*.{$extPattern}", GLOB_BRACE) ?: [];
        $pending = [];
        foreach ($matches as $path) {
            $dnCoreName = pathinfo($path, PATHINFO_FILENAME);
            if (preg_match('/_p\d+$/', $dnCoreName)) {
                continue;   // page 2+ of a DN, not a DN of its own
            }
            if (!is_file(POAGENT_DNDIR . "/{$dnCoreName}.json")) {
                $pending[] = ['dn_core_name' => $dnCoreName, 'image_path' => $path, 'image_filename' => basename($path)];
            }
        }
        if (empty($pending)) {
            return null;
        }
        usort($pending, fn($a, $b) => strcmp($b['dn_core_name'], $a['dn_core_name']));
        return $pending[0];
    }

    /**
     * A new photo for a PO replaces the one still waiting for OCR (user, Dec 3 2026): uploading again means
     * "this one instead" — before, each upload (or a review left unconfirmed) piled up another pending photo.
     * Deletes every pending photo of the PO (all its pages) except $keepDnCoreName. Finalized DNs (with a JSON)
     * are never touched. Returns how many were deleted.
     */
    public static function discardPendingExcept(string $poCoreName, string $keepDnCoreName = ''): int
    {
        $n = 0;
        for ($guard = 0; $guard < 50; $guard++) {
            $extPattern = '{' . implode(',', self::ALLOWED_IMAGE_EXT) . '}';
            $found = null;
            foreach (glob(POAGENT_DNDIR . "/{$poCoreName}_DN_*.{$extPattern}", GLOB_BRACE) ?: [] as $path) {
                $core = pathinfo($path, PATHINFO_FILENAME);
                if (preg_match('/_p\d+$/', $core) || $core === $keepDnCoreName || is_file(POAGENT_DNDIR . "/{$core}.json")) continue;
                $found = $path;
                break;
            }
            if ($found === null) break;
            foreach (self::pagePaths($found) as $page) @unlink($page);
            if (is_file($found)) break;   // could not delete — don't loop on it
            $n++;
        }
        return $n;
    }

    /**
     * All finalized DN records for a PO (spec §6.3 filename convention),
     * ordered oldest-first by extracted_at. Filename-glob based, same
     * convention as POStore::listPOs()/VSStore::listForPo() (spec §8.1).
     * Matches on "_DN_" only, so VS records ("_VS_...") for the same PO are
     * never picked up here.
     */
    public static function listForPo(string $poCoreName): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $poCoreName)) {
            return [];
        }
        $records = [];
        foreach (glob(POAGENT_DNDIR . "/{$poCoreName}_DN_*.json") as $path) {
            $data = json_decode(file_get_contents($path), true);
            if ($data !== null) {
                $records[] = $data;
            }
        }
        usort($records, fn($a, $b) => strcmp($a['extracted_at'] ?? '', $b['extracted_at'] ?? ''));
        return $records;
    }
}
