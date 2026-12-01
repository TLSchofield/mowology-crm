<?php
declare(strict_types=1);
/**
 * /public/forgot-password.php
 *
 * Forgot Password — public standalone page (no CRM auth required).
 * Used by the iOS app: opens in Safari when user taps "Forgot password?".
 *
 * GET  → show email form
 * POST → validate email, generate token, send reset email, show success
 */

// ── Bootstrap ─────────────────────────────────────────────────────────────
$__dir = __DIR__;
for ($__i = 0; $__i < 5; $__i++) {
    if (is_file($__dir . '/app/Core/paths.php')) {
        require_once $__dir . '/app/Core/paths.php';
        break;
    }
    $__dir = dirname($__dir);
}
unset($__dir, $__i);

require_once APP_ROOT . '/Core/config.php';
require_once APP_ROOT . '/Core/Auth/auth.php';
require_once APP_ROOT . '/Core/Auth/AttemptThrottle.php';
require_once APP_ROOT . '/Core/Auth/ResetCaptcha.php';
require_once APP_ROOT . '/Services/BusinessIdentity.php';
require_once APP_ROOT . '/Modules/Auth/Services/PasswordResetRequest.php';
require_once APP_ROOT . '/Services/Messaging/MessagingService.php'; // sendCrmEmail(): SMTP + fallback + logging (was the legacy mail()-only EmailHelper)

// ── Handle POST ───────────────────────────────────────────────────────────
$sent    = false;
$error   = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (!ResetCaptcha::passes((string)($_POST['recaptcha_v3_token'] ?? ''), $_SERVER['REMOTE_ADDR'] ?? null)) {
        $error = 'Security check failed. Please try again, or call (778) 846-9273.';
    } elseif (!AttemptThrottle::takeResetSlot(getDB(), $email, (string)($_SERVER['REMOTE_ADDR'] ?? ''))) {
        // Own throttle (#9, Fable audit 2026-10-12): 3 per email and 10 per IP per hour, keyed 'reset:'
        // so it never counts toward — or locks — a login. Same page as a real request (no hint).
        $sent = true;
    } else {
        $db   = getDB();
        $user = $db->prepare("SELECT id, full_name FROM users WHERE LOWER(email) = ? AND is_active = 1 LIMIT 1");
        $user->execute([$email]);
        $row = $user->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            // Mowology's own address keeps its short link; any other business's mail names that business and links to ITS page.
            $isMowology = Tenant::isDefault();
            // No line breaks in the business name: it goes into the Subject header.
            $bizName  = $isMowology ? 'Mowology'
                : (trim((string)preg_replace('/[\r\n\x00-\x1F]+/', ' ', (string)(BusinessIdentity::get()['name'] ?? ''))) ?: 'Ittai');
            $bizHtml  = htmlspecialchars($bizName, ENT_QUOTES, 'UTF-8');
            $siteUrl  = $isMowology ? 'https://mowology.ca' : (rtrim(Tenant::appUrl(), '/') ?: Tenant::ownAddress());
            if ($siteUrl === '') {
                // No registered address means no safe link: send nothing, say the same thing as any other request.
                error_log('Web password reset: no registered address for this business - no link sent');
            } else {
            // Generate a cryptographically secure token
            $rawToken  = bin2hex(random_bytes(32));           // 64 hex chars
            $tokenHash = hash('sha256', $rawToken);

            // Same table shape as the working loginAuth flow (2026-10-12): production's password_reset_tokens has `token`
            // (the sha256 of the raw token). One live link per user; the reservation (row-locked, before anything is sent)
            // retires the older ones and refuses a second request that arrives within moments of the first.
            try {
            if (PasswordResetRequest::reserveToken($db, (int)$row['id'], $tokenHash)) {
            $expiresAt = (string)$db->query("SELECT DATE_ADD(NOW(), INTERVAL 1 HOUR)")->fetchColumn();

            $resetUrl = $isMowology
                ? 'https://mowology.ca/reset-password?token=' . urlencode($rawToken)
                : $siteUrl . '/loginAuth/reset_password.php?token=' . urlencode($rawToken);
            $footer   = $isMowology ? 'Mowology Landscaping · Vancouver, BC · (778) 846-9273' : $bizHtml . ' · Ittai';
            $accountName = $isMowology ? 'Mowology Field Manager' : $bizHtml;
            $name     = htmlspecialchars($row['full_name'] ?? 'there');

            $subject  = $isMowology ? 'Reset your Mowology password' : 'Reset your password - ' . $bizName;
            $body     = <<<HTML
            <div style="font-family:Arial,sans-serif;max-width:480px;margin:0 auto;padding:32px 24px;">
              <div style="text-align:center;margin-bottom:28px;">
                <div style="display:inline-block;background:#2D8659;border-radius:50%;width:56px;height:56px;line-height:56px;text-align:center;">
                  <span style="color:#fff;font-size:28px;">🌿</span>
                </div>
                <h2 style="color:#1A5F4A;margin:12px 0 0;">{$bizHtml}</h2>
              </div>
              <h3 style="color:#1a1a1a;margin:0 0 12px;">Reset your password</h3>
              <p style="color:#444;line-height:1.6;margin:0 0 24px;">Hi {$name},<br><br>
                We received a request to reset the password for your {$accountName} account.
                Click the button below to choose a new password. This link expires in <strong>1 hour</strong>.
              </p>
              <div style="text-align:center;margin:24px 0;">
                <a href="{$resetUrl}"
                   style="display:inline-block;background:#2D8659;color:#fff;text-decoration:none;
                          padding:14px 32px;border-radius:8px;font-weight:bold;font-size:15px;">
                  Reset Password
                </a>
              </div>
              <p style="color:#888;font-size:13px;margin:24px 0 0;line-height:1.6;">
                If you didn't request this, you can safely ignore this email — your password won't change.<br><br>
                This link will expire at {$expiresAt} (server time).
              </p>
              <hr style="border:none;border-top:1px solid #eee;margin:24px 0;">
              <p style="color:#aaa;font-size:12px;text-align:center;margin:0;">
                {$footer}
              </p>
            </div>
HTML;

            if (!sendCrmEmail($email, $subject, $body)) {
                // Nothing went out: give the reservation back so a retry a moment later is not taken for a duplicate.
                try { $db->prepare('DELETE FROM password_reset_tokens WHERE user_id = ? AND token = ?')->execute([(int)$row['id'], $tokenHash]); } catch (Throwable $e) { /* expires in an hour anyway */ }
            }
            }   // reserved
            } catch (Throwable $e) {
                // A database error or a failed send must look like any other request, and must not leave an unsent link blocking a retry.
                error_log('Web password reset error: ' . get_class($e));
                try { $db->prepare('DELETE FROM password_reset_tokens WHERE user_id = ? AND token = ?')->execute([(int)$row['id'], $tokenHash]); } catch (Throwable $e2) { /* expires in an hour anyway */ }
            }
            }   // has an address
        }

        // Always show success — avoids email enumeration
        $sent = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Forgot Password — Mowology</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

    body {
      font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
      background: #f2f2f7;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      align-items: center;
    }

    .header {
      width: 100%;
      background: linear-gradient(135deg, #2D8659 0%, #1A5F4A 100%);
      padding: 48px 24px 44px;
      text-align: center;
    }
    .header-icon {
      font-size: 40px;
      margin-bottom: 10px;
      display: block;
    }
    .header h1 {
      color: #fff;
      font-size: 26px;
      font-weight: 700;
      letter-spacing: -0.3px;
    }
    .header p {
      color: rgba(255,255,255,0.78);
      font-size: 13px;
      margin-top: 4px;
    }

    .card {
      background: #fff;
      border-radius: 16px;
      padding: 28px 24px;
      margin: -20px 20px 0;
      width: calc(100% - 40px);
      max-width: 400px;
      box-shadow: 0 4px 20px rgba(0,0,0,0.08);
    }

    h2 { font-size: 19px; color: #1a1a1a; margin-bottom: 6px; }
    .subtitle { color: #666; font-size: 14px; line-height: 1.5; margin-bottom: 20px; }

    .field label {
      display: block;
      font-size: 12px;
      font-weight: 600;
      color: #555;
      text-transform: uppercase;
      letter-spacing: 0.4px;
      margin-bottom: 6px;
    }
    .field input[type="email"] {
      width: 100%;
      padding: 12px 14px;
      border: 1px solid #ddd;
      border-radius: 10px;
      font-size: 15px;
      color: #1a1a1a;
      background: #fafafa;
      transition: border-color 0.15s;
    }
    .field input[type="email"]:focus {
      outline: none;
      border-color: #2D8659;
      background: #fff;
    }

    .error {
      background: #fff0f0;
      border: 1px solid rgba(220,0,0,0.2);
      color: #c00;
      border-radius: 8px;
      padding: 10px 14px;
      font-size: 13px;
      margin-bottom: 16px;
    }

    button[type="submit"] {
      width: 100%;
      margin-top: 18px;
      padding: 14px;
      background: #2D8659;
      color: #fff;
      border: none;
      border-radius: 12px;
      font-size: 15px;
      font-weight: 700;
      cursor: pointer;
      transition: background 0.15s;
    }
    button[type="submit"]:hover { background: #1A5F4A; }

    .back-link {
      display: block;
      text-align: center;
      margin-top: 18px;
      color: #2D8659;
      font-size: 14px;
      text-decoration: none;
    }
    .back-link:hover { text-decoration: underline; }

    /* Success state */
    .success-icon { font-size: 48px; text-align: center; margin-bottom: 12px; }
    .success-title { font-size: 19px; font-weight: 700; color: #1a1a1a; text-align: center; margin-bottom: 8px; }
    .success-body  { color: #555; font-size: 14px; line-height: 1.6; text-align: center; }
    .success-note  { color: #888; font-size: 12px; text-align: center; margin-top: 16px; line-height: 1.5; }
      @media (pointer: coarse) { .field input[type="email"] { font-size: 16px; } } /* iOS zooms on focus below 16px */
  </style>
<?= ResetCaptcha::headTags() ?>
</head>
<body>

  <div class="header">
    <span class="header-icon">🌿</span>
    <h1>Mowology</h1>
    <p>Field Manager</p>
  </div>

  <div class="card">

    <?php if ($sent): ?>

      <div class="success-icon">📬</div>
      <div class="success-title">Check your email</div>
      <div class="success-body">
        If that email address is linked to an account, we've sent a password reset link.
        It expires in <strong>1 hour</strong>.
      </div>
      <div class="success-note">
        Didn't get it? Check your spam folder or contact<br>
        <strong>(778) 846-9273</strong>
      </div>
      <a href="/forgot-password" class="back-link">Try a different email</a>

    <?php else: ?>

      <h2>Forgot your password?</h2>
      <p class="subtitle">Enter your work email and we'll send you a link to reset it.</p>

      <?php if ($error): ?>
        <div class="error"><?= htmlspecialchars($error) ?></div>
      <?php endif; ?>

      <form method="POST" action="/forgot-password" id="resetForm">
        <div class="field">
          <label for="email">Email address</label>
          <input
            type="email"
            id="email"
            name="email"
            placeholder="you@mowology.ca"
            value="<?= htmlspecialchars($_POST['email'] ?? '') ?>"
            autocomplete="email"
            required
            autofocus
          >
        </div>
        <button type="submit">Send Reset Link</button>
        <?= ResetCaptcha::formTags('resetForm') ?>
      </form>

    <?php endif; ?>

  </div>

</body>
</html>
