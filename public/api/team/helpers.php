<?php
declare(strict_types=1);

/**
 * /api/team/helpers.php — the owner's helpers (Tim, 2026-12-04: up to 3 people per business; the owner chooses with toggles
 * what a helper may do, then invites them). Bearer JWT, OWNER ONLY (HelperInviteService refuses anyone else).
 *   GET                                     -> {ok, groups:[{key,label,hint,default}], helpers:[...], seats:{used,max}}
 *   POST {action:"invite", name, email, groups:[...], send_email:bool}
 *                                           -> {ok, user_id, link, expires_at, groups, emailed}
 *   POST {action:"update", user_id, groups} -> {ok, groups}
 *   POST {action:"remove", user_id}         -> {ok}
 * Errors: {ok:false, error:"<sentence the screen can show>"} with 400 (or 403 for a non-owner).
 * The helper's set-password link is shown only to the owner, and (when send_email) emailed to the helper once. Never logged.
 */
if (!defined('APP_ROOT')) {
    $__dir = __DIR__;
    for ($__i = 0; $__i < 6; $__i++) { $__dir = dirname($__dir); if (is_file($__dir . '/app/Core/paths.php')) { require_once $__dir . '/app/Core/paths.php'; break; } }
    unset($__dir, $__i);
}
require_once APP_ROOT . '/Core/config.php';
require_once APP_ROOT . '/Core/Auth/JwtAuth.php';
require_once APP_ROOT . '/Services/Messaging/MessagingService.php';
require_once APP_ROOT . '/Modules/Team/Services/HelperInviteService.php';
require_once APP_ROOT . '/Modules/Team/Services/HelperInviteEmail.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'POST'], true)) { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'Method not allowed']); exit; }
$jwtUser = requireJwt();
$ownerId = (int)$jwtUser['id'];
$db = getDB();
$svc = new HelperInviteService($db, Tenant::isDefault());
$fail = static function (string $msg, int $code = 400): void { http_response_code($code); echo json_encode(['ok' => false, 'error' => $msg]); exit; };

try {
    if ($method === 'GET') {
        $svc->requireOwner($ownerId);   // the list holds names and email addresses: owner only
        $max = UserSeatPolicy::max(Tenant::isDefault());
        echo json_encode(['ok' => true, 'groups' => HelperGrants::describe(), 'helpers' => $svc->helpers(),
            'seats' => ['used' => $svc->seatsUsed(), 'max' => $max]]);
        exit;
    }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) $fail('Send the details as JSON.');
    $action = (string)($in['action'] ?? '');
    if ($action === 'invite') {
        $r = $svc->invite((string)($in['name'] ?? ''), (string)($in['email'] ?? ''), $ownerId, $in['groups'] ?? null, Tenant::appUrl());
        $emailed = false;
        if (!empty($in['send_email'])) {
            $businessName = (string)($db->query('SELECT company_name FROM business_settings ORDER BY id ASC LIMIT 1')->fetchColumn() ?: '');
            $on = $db->prepare('SELECT full_name FROM users WHERE id = ?'); $on->execute([$ownerId]);
            $ownerName = trim((string)(preg_split('/\s+/u', trim((string)$on->fetchColumn()), -1, PREG_SPLIT_NO_EMPTY)[0] ?? ''));
            $mail = HelperInviteEmail::build((string)$in['name'], $ownerName, $businessName, $r['link'], HelperInviteService::LINK_HOURS);
            if ($mail !== null) {
                try {
                    $sent = sendEmail(strtolower(trim((string)$in['email'])), $mail['subject'], $mail['html'], null, 'Ittai', [], [], 'help@ittai.ca');
                    $emailed = !empty($sent['success']);
                    if (!$emailed) error_log('[helpers] Invite email not sent: ' . (string)($sent['error'] ?? 'unknown'));
                } catch (Throwable $e) { error_log('[helpers] Invite email failed: ' . get_class($e)); }
            }
        }
        echo json_encode(['ok' => true, 'user_id' => $r['user_id'], 'link' => $r['link'], 'expires_at' => $r['expires_at'], 'groups' => $r['groups'], 'emailed' => $emailed]);
        exit;
    }
    if ($action === 'update') { echo json_encode(['ok' => true, 'groups' => $svc->updateGrants((int)($in['user_id'] ?? 0), $in['groups'] ?? null, $ownerId)]); exit; }
    if ($action === 'remove') { echo json_encode(['ok' => $svc->revoke((int)($in['user_id'] ?? 0), $ownerId)]); exit; }
    $fail('Unknown action.');
} catch (InvalidArgumentException $e) {
    $fail($e->getMessage(), $e->getMessage() === 'Only the owner can do this.' ? 403 : 400);
} catch (Throwable $e) {
    error_log('[helpers] ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    $fail('Something went wrong. Try again.', 500);
}
