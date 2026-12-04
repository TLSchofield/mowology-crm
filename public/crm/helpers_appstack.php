<?php
/**
 * Your helpers — the owner invites up to 2 helpers (3 places with the owner) and chooses with six toggles what each may do
 * (Tim, 2026-12-04). Plain choices: one primary button per card, expected answer on the right, removal asks first.
 * Logic lives in app/Modules/Team/Services (HelperInviteService, HelperGrants, UserSeatPolicy); this page only draws and posts.
 * Owner only.
 */
require_once __DIR__ . '/../loginAuth/auth.php';
require_once 'includes/functions.php';
require_once APP_ROOT . '/Services/Messaging/MessagingService.php';
require_once APP_ROOT . '/Modules/Team/Services/HelperInviteService.php';
require_once APP_ROOT . '/Modules/Team/Services/HelperInviteEmail.php';

requireLogin();
$user = getCurrentUser();
requirePermission('users.manage');

$db = getDB();
$svc = new HelperInviteService($db, Tenant::isDefault());
$pageTitle = 'Your helpers';
$activePage = 'helpers';

$isOwner = true;
try { $svc->requireOwner((int)$user['id']); } catch (InvalidArgumentException $e) { $isOwner = false; }

$flash = ''; $flashType = 'success'; $newLink = null; $newLinkFor = '';
$groupsPosted = static function (): array {
    $out = [];
    foreach (array_keys(HelperGrants::GROUPS) as $k) if (!empty($_POST['g_' . $k])) $out[] = $k;
    return $out;
};

if ($isOwner && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $flash = 'That did not go through. Please try again.'; $flashType = 'danger';
    } else {
        $action = (string)($_POST['action'] ?? '');
        try {
            if ($action === 'invite' || $action === 'resend') {
                if ($action === 'resend') {
                    $uid = (int)($_POST['user_id'] ?? 0);
                    $row = null;
                    foreach ($svc->helpers() as $hh) if ((int)$hh['id'] === $uid) $row = $hh;
                    if (!$row) throw new InvalidArgumentException('That person is not a helper here.');
                    $name = (string)$row['full_name']; $email = (string)$row['email']; $groups = $row['groups'];
                } else {
                    $name = (string)($_POST['name'] ?? ''); $email = (string)($_POST['email'] ?? ''); $groups = $groupsPosted();
                }
                $r = $svc->invite($name, $email, (int)$user['id'], $groups, Tenant::appUrl());
                $biz = (string)($db->query('SELECT company_name FROM business_settings ORDER BY id ASC LIMIT 1')->fetchColumn() ?: '');
                $on = $db->prepare('SELECT full_name FROM users WHERE id = ?'); $on->execute([(int)$user['id']]);
                $first = trim((string)(preg_split('/\s+/u', trim((string)$on->fetchColumn()), -1, PREG_SPLIT_NO_EMPTY)[0] ?? ''));
                $mail = HelperInviteEmail::build($name, $first, $biz, $r['link'], HelperInviteService::LINK_HOURS);
                $sent = false;
                if ($mail !== null) {
                    try { $res = sendEmail(strtolower(trim($email)), $mail['subject'], $mail['html'], null, 'Ittai', [], [], 'help@ittai.ca'); $sent = !empty($res['success']); }
                    catch (Throwable $e) { error_log('[helpers] Invite email failed: ' . get_class($e)); }
                }
                $newLink = $r['link']; $newLinkFor = $email;
                $flash = $sent ? 'Invitation sent to ' . $email . '.' : 'The invitation is ready, but the email did not go out. Share the link below instead.';
                $flashType = $sent ? 'success' : 'warning';
            } elseif ($action === 'update') {
                $svc->updateGrants((int)($_POST['user_id'] ?? 0), $groupsPosted(), (int)$user['id']);
                $flash = 'Saved.';
            } elseif ($action === 'remove') {
                $flash = $svc->revoke((int)($_POST['user_id'] ?? 0), (int)$user['id']) ? 'Removed. Their place is free again.' : 'That person is not a helper here.';
            }
        } catch (InvalidArgumentException $e) {
            $flash = $e->getMessage(); $flashType = 'danger';
        } catch (Throwable $e) {
            error_log('[helpers] ' . get_class($e) . ': ' . $e->getMessage());
            $flash = 'Something went wrong. Please try again.'; $flashType = 'danger';
        }
    }
}

// Post, then redirect, then show the answer once: a refresh or a second click can never send a second invitation.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $flash !== '') {
    $_SESSION['helpers_flash'] = ['text' => $flash, 'type' => $flashType, 'link' => $newLink, 'for' => $newLinkFor];
    header('Location: /crm/helpers_appstack.php');
    exit;
}
if (!empty($_SESSION['helpers_flash']) && is_array($_SESSION['helpers_flash'])) {
    $f = $_SESSION['helpers_flash']; unset($_SESSION['helpers_flash']);
    $flash = (string)($f['text'] ?? ''); $flashType = (string)($f['type'] ?? 'success');
    $newLink = isset($f['link']) && is_string($f['link']) ? $f['link'] : null; $newLinkFor = (string)($f['for'] ?? '');
}

$csrfToken = generateCSRFToken();
$helpers = $isOwner ? $svc->helpers() : [];
$activeHelpers = array_values(array_filter($helpers, fn($x) => (int)$x['is_active'] === 1));
$removed = array_values(array_filter($helpers, fn($x) => (int)$x['is_active'] !== 1));
$max = UserSeatPolicy::max(Tenant::isDefault());
$used = $isOwner ? $svc->seatsUsed() : 0;
$canAdd = UserSeatPolicy::canAdd($used, $max);
$describe = HelperGrants::describe();
$extraHead = '<script defer src="/crm/js/mw-helpers.js"></script>';

/** One toggle row: the whole row is the click target. */
$toggleRows = static function (array $on, string $idPrefix) use ($describe): void {
    foreach ($describe as $g) {
        $id = $idPrefix . '-' . $g['key'];
        echo '<label class="mw-helper-toggle" for="' . h($id) . '">'
            . '<span class="mw-helper-toggle-text"><span class="mw-helper-toggle-label">' . h($g['label']) . '</span>'
            . '<span class="mw-helper-toggle-hint">' . h($g['hint']) . '</span></span>'
            . '<span class="mw-toggle-switch mw-helper-switch"><input type="checkbox" id="' . h($id) . '" name="g_' . h($g['key']) . '" value="1"' . (in_array($g['key'], $on, true) ? ' checked' : '') . ' data-needs="' . h(implode(' ', HelperGrants::GROUPS[$g['key']][3])) . '"><span class="mw-toggle-slider"></span></span>'
            . '</label>';
    }
};
?>
<?php include 'includes/appstack_head.php'; ?>

          <div class="mw-page-header">
            <div class="mw-page-header-left">
              <h1 class="mw-page-title">Your helpers</h1>
              <?php if ($isOwner): ?>
              <p class="mw-page-subtitle"><?php echo $max === null ? 'People who work in your business.' : 'You and up to ' . ($max - 1) . ' helpers. ' . (int)$used . ' of ' . (int)$max . ' places used.'; ?></p>
              <?php endif; ?>
            </div>
          </div>

<?php if (!$isOwner): ?>
          <div class="card mw-helper-card"><p class="mw-helper-note">Only the owner can add or change helpers.</p></div>
<?php else: ?>
<?php if ($flash !== ''): ?>
          <div class="alert alert-<?php echo h($flashType); ?>" role="status"><?php echo h($flash); ?></div>
<?php endif; ?>
<?php if ($newLink !== null): ?>
          <div class="card mw-helper-card mw-helper-link" id="helper-new-link">
            <h2 class="mw-helper-heading">Share it yourself instead</h2>
            <p class="mw-helper-note">This link lets <?php echo h($newLinkFor); ?> choose a password. It works once, for <?php echo (int)HelperInviteService::LINK_HOURS; ?> hours.</p>
            <div class="mw-helper-linkrow">
              <input type="text" class="form-control" id="helper-link-field" value="<?php echo h($newLink); ?>" readonly aria-label="Invitation link">
              <button type="button" class="btn btn-primary" id="helper-copy" data-target="helper-link-field">Copy link</button>
            </div>
          </div>
<?php endif; ?>

<?php if ($canAdd): ?>
          <form method="post" class="card mw-helper-card" id="helper-invite" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrfToken); ?>">
            <input type="hidden" name="action" value="invite">
            <h2 class="mw-helper-heading">Invite a helper</h2>
            <div class="mw-form-row">
              <div class="mw-form-group"><label for="helper-name">Name</label><input type="text" class="form-control" id="helper-name" name="name" maxlength="120" required autocomplete="off"></div>
              <div class="mw-form-group"><label for="helper-email">Email</label><input type="email" class="form-control" id="helper-email" name="email" required autocomplete="off" autocapitalize="none" spellcheck="false"></div>
            </div>
            <h3 class="mw-helper-subheading">What can they do?</h3>
            <div class="mw-helper-toggles"><?php $toggleRows(HelperGrants::DEFAULT_ON, 'new'); ?></div>
            <p class="mw-helper-note">They will never be able to change settings, invite people, manage users or post to the books. They choose their own password; you never see it.</p>
            <div class="mw-helper-actions"><button type="submit" class="btn btn-primary">Send invitation</button></div>
          </form>
<?php else: ?>
          <div class="card mw-helper-card"><p class="mw-helper-note"><?php echo h(UserSeatPolicy::fullMessage($max)); ?></p></div>
<?php endif; ?>

<?php if (!$activeHelpers && $canAdd): ?>
          <p class="mw-helper-empty">No helpers yet. A partner or assistant can look after receipts, the schedule and more. You choose what they can do.</p>
<?php endif; ?>

<?php foreach ($activeHelpers as $hp): $hid = (int)$hp['id']; $invited = empty($hp['last_login']); ?>
          <form method="post" class="card mw-helper-card" id="helper-<?php echo $hid; ?>">
            <input type="hidden" name="csrf_token" value="<?php echo h($csrfToken); ?>">
            <input type="hidden" name="user_id" value="<?php echo $hid; ?>">
            <div class="mw-helper-head">
              <div><h2 class="mw-helper-heading"><?php echo h($hp['full_name']); ?></h2><div class="mw-helper-email"><?php echo h($hp['email']); ?></div></div>
              <span class="mw-helper-status<?php echo $invited ? ' is-waiting' : ''; ?>"><?php echo $invited ? 'Invited, not signed in yet' : 'Signed in ' . h(date('M j', strtotime((string)$hp['last_login']))); ?></span>
            </div>
            <div class="mw-helper-toggles"><?php $toggleRows($hp['groups'], 'h' . $hid); ?></div>
            <div class="mw-helper-actions mw-helper-actions-split">
              <button type="submit" name="action" value="remove" class="btn btn-outline-secondary" data-confirm="Remove <?php echo h($hp['full_name']); ?>? They lose access now. Their place becomes free.">Remove</button>
              <?php if ($invited): ?><button type="submit" name="action" value="resend" class="btn btn-outline-secondary">Send a new link</button><?php endif; ?>
              <button type="submit" name="action" value="update" class="btn btn-primary">Save changes</button>
            </div>
          </form>
<?php endforeach; ?>

<?php if ($removed): ?>
          <p class="mw-helper-note">Removed: <?php echo h(implode(', ', array_map(fn($x) => $x['full_name'], $removed))); ?>. Invite the same email again to bring someone back.</p>
<?php endif; ?>
<?php endif; ?>

<?php include 'includes/appstack_footer.php'; ?>
