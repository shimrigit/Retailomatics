<?php
// UserProfiles.php — what a user is beyond FU / BOU (lib/UserRoles.php), and how to reach them.
// Config: POAgent/user_profiles.json (git-ignored — it holds e-mail addresses):
//   { "<generator_id>": { "pm": true, "email": "a@b.c", "lists": ["dn_variance"] }, ... }
//   pm     — "מנהל רכש" (purchasing manager). Only a BOU can be one: a pm flag on an FU is ignored.
//            A purchasing manager's own orders need no approval; he approves everyone else's.
//   email  — where the notifications go (until WhatsApp notifications are allowed by Meta).
//   lists  — distribution lists the user is on, besides "purchasing_managers" (= every pm):
//            dn_variance — a delivery note with a quantity / price different from the order.
// Edited on users.php.
require_once __DIR__ . '/UserRoles.php';

if (!defined('POAGENT_USER_PROFILES_FILE')) define('POAGENT_USER_PROFILES_FILE', __DIR__ . '/../user_profiles.json');   // tests use their own

/** The distribution lists: key → Hebrew name. "purchasing_managers" is everyone marked pm (not chosen per user). */
const POAGENT_NOTIFY_LISTS = [
    'purchasing_managers' => 'מנהלי רכש',
    'dn_variance'         => 'פערים בתעודות',
];

function poagent_profiles_read(): array
{
    $d = json_decode((string) @file_get_contents(POAGENT_USER_PROFILES_FILE), true);
    return is_array($d) ? $d : [];
}

/** Changes one user's profile (pm / email / lists); an emptied profile is removed. */
function poagent_profile_save(string $id, bool $pm, string $email, array $lists): void
{
    $email = trim($email);
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException("כתובת מייל לא תקינה: {$email}");
    $lists = array_values(array_intersect($lists, array_keys(POAGENT_NOTIFY_LISTS)));
    $lists = array_values(array_diff($lists, ['purchasing_managers']));
    $all = poagent_profiles_read();
    $p = array_filter(['pm' => $pm ?: null, 'email' => $email ?: null, 'lists' => $lists ?: null], fn($v) => $v !== null);
    if ($p) $all[$id] = $p; else unset($all[$id]);
    $json = json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $tmp = POAGENT_USER_PROFILES_FILE . '.tmp';
    if (file_put_contents($tmp, $json . "\n") === false || !rename($tmp, POAGENT_USER_PROFILES_FILE)) throw new RuntimeException('שמירה נכשלה: user_profiles.json');
}

function poagent_profile(string $id): array
{
    return poagent_profiles_read()[$id] ?? [];
}

/** מנהל רכש: marked pm AND a BOU. */
function poagent_is_purchasing_manager(string $id): bool
{
    return !empty(poagent_profile($id)['pm']) && poagent_is_bou($id);
}

function poagent_user_email(string $id): string
{
    return (string) (poagent_profile($id)['email'] ?? '');
}

/** The user ids on a list (purchasing_managers = every purchasing manager). */
function poagent_list_members(string $list): array
{
    $out = [];
    foreach (poagent_profiles_read() as $id => $p) {
        $in = $list === 'purchasing_managers' ? (!empty($p['pm']) && poagent_is_bou((string) $id)) : in_array($list, (array) ($p['lists'] ?? []), true);
        if ($in) $out[] = (string) $id;
    }
    return $out;
}
