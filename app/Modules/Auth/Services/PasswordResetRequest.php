<?php
declare(strict_types=1);

/**
 * app/Modules/Auth/Services/PasswordResetRequest.php — "email me a reset link" for the phone app (2026-11-29).
 *
 * The same steps as the web page (public/loginAuth/forgot_password.php): throttle (3 per email / 10 per IP per hour,
 * AttemptThrottle), look the person up, store a hashed one-hour token, send the link through sendCrmEmail. The
 * caller answers the same thing whether or not anything was sent, so an email's existence never shows.
 *
 * The phone cannot use the web page (it needs a browser session and reCAPTCHA), so the throttle alone holds it.
 * The ittai.ca directory has no database of its own: it forwards the request to each business's own address and
 * vouches for the phone's IP with a signature (forwardSignature), so one shared server IP never uses up the hour's slots.
 * Nothing here logs an email address; a failure logs the user id only.
 */
final class PasswordResetRequest
{
    /** A forwarded request older than this many seconds is refused. */
    public const FORWARD_MAX_AGE = 120;

    public static function validEmail(string $email): bool
    {
        return strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function forwardSignature(string $secret, int $ts, string $ip, string $email): string
    {
        return hash_hmac('sha256', $ts . '|' . $ip . '|' . strtolower(trim($email)), $secret);
    }

    /** True when $header ("<ts>.<signature>") is a fresh signature by this install's secret for this ip and email. */
    public static function forwardIsValid(string $secret, string $header, string $ip, string $email, int $now): bool
    {
        if ($secret === '' || !preg_match('/^(\d{9,12})\.([0-9a-f]{64})$/', $header, $m)) return false;
        $ts = (int)$m[1];
        if ($now - $ts > self::FORWARD_MAX_AGE || $ts - $now > 30) return false;
        return hash_equals(self::forwardSignature($secret, $ts, $ip, $email), $m[2]);
    }

    /**
     * Do the work for one email at the business whose database is $db. Returns nothing the caller may show.
     * $siteUrl: the business's registered address (never the request's Host header). '' means no link can be sent.
     */
    public static function request(PDO $db, string $email, string $ip, string $siteUrl, string $bizName): void
    {
        $email = strtolower(trim($email));
        if (!self::validEmail($email)) return;
        if (!AttemptThrottle::takeResetSlot($db, $email, $ip)) return;
        try {
            $stmt = $db->prepare('SELECT id, email, full_name FROM users WHERE email = ? AND is_active = 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();
            if (!$user) return;
            if ($siteUrl === '') {
                error_log('Phone password reset: no registered address for this business - no link sent');
                return;
            }
            $token = bin2hex(random_bytes(32));
            $db->prepare('INSERT INTO password_reset_tokens (user_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))')
               ->execute([$user['id'], hash('sha256', $token)]);
            $href = htmlspecialchars($siteUrl . '/loginAuth/reset_password.php?token=' . $token, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $biz = htmlspecialchars($bizName, ENT_QUOTES, 'UTF-8');
            $body = "<html><body style='font-family: Arial, sans-serif; line-height: 1.6; color: #131D17;'>"
                . "<div style='max-width: 600px; margin: 0 auto; padding: 20px;'><h2>Password Reset Request</h2>"
                . '<p>Hi ' . htmlspecialchars((string)$user['full_name'], ENT_QUOTES, 'UTF-8') . ',</p>'
                . "<p>We received a request to reset your password for {$biz}.</p>"
                . "<p style='margin: 30px 0;'><a href='{$href}' style='background: #233A5E; color: #FFFFFF; padding: 14px 28px; text-decoration: none; border-radius: 8px; display: inline-block;'>Reset Password</a></p>"
                . "<p>Or copy and paste this link into your browser:</p><p style='word-break: break-all; color: #48534C;'>{$href}</p>"
                . "<p><strong>This link will expire in 1 hour.</strong></p>"
                . "<p>If you didn't request this password reset, you can safely ignore this email.</p>"
                . "<hr style='border: none; border-top: 1px solid #eee; margin: 30px 0;'><p style='color: #48534C; font-size: 12px;'>{$biz} · Ittai</p></div></body></html>";
            require_once CRM_INCLUDES . '/messaging.php';
            if (sendCrmEmail((string)$user['email'], 'Reset your password - ' . $bizName, $body)) {
                $db->prepare('DELETE FROM password_reset_tokens WHERE user_id = ? AND token <> ?')->execute([$user['id'], hash('sha256', $token)]);
            } else {
                error_log('Phone password reset: email NOT sent to user #' . (int)$user['id']);
            }
            if (function_exists('logActivity')) logActivity((int)$user['id'], null, 'Password reset requested', 'From the phone app');
        } catch (Throwable $e) {
            error_log('Phone password reset error: ' . get_class($e));
        }
    }
}
