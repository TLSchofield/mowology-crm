<?php
declare(strict_types=1);

/**
 * DesktopLoginEmail — the one email an owner gets right after claiming their account, with the address of the web
 * version (Tim, 2026-12-04: "once Sam claims his account we should send an email with the link for the ittai desktop
 * login"; "it should be sent from Ittai CRM"). Sent once, by signup-confirm.php, after the claim has been saved; a
 * failed send never undoes or delays the claim. Tenant-neutral wording: the name and the business's own host are the
 * only inputs. Pure: no database, no sending (sendEmail does that). Layout copies the install email Tim approved.
 *
 * No namespace / no autoloader in production: require_once.
 */
final class DesktopLoginEmail
{
    public const SUBJECT = 'Ittai on your computer';
    public const BRAND = '#233A5E';

    /** First word of the owner's name, or "there" when none is usable. */
    public static function firstName(string $fullName): string
    {
        $first = trim((string)(preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY)[0] ?? ''));
        return ($first === '' || mb_strlen($first) > 40) ? 'there' : $first;
    }

    /** A plain lower-case host name ("heritage.ittai.ca"), else null: nothing else is ever put into a link. */
    public static function safeHost(string $host): ?string
    {
        $h = strtolower($host);   // not trimmed: a host with stray spaces or a newline is refused, never repaired
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $h) === 1 ? $h : null;
    }

    /** @return array{subject:string, html:string}|null  null when the host is not a plain host name (nothing is sent) */
    public static function build(string $fullName, string $host): ?array
    {
        $h = self::safeHost($host);
        if ($h === null) return null;
        $name = htmlspecialchars(self::firstName($fullName), ENT_QUOTES, 'UTF-8');
        $link = 'https://' . $h;
        $font = 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light only"><title>' . self::SUBJECT . '</title></head>'
            . '<body style="margin:0;background:#F4F5F3;' . $font . '">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#FFFFFF;border-radius:8px">'
            . '<tr><td style="padding:28px 28px 8px"><div style="font-size:22px;letter-spacing:.5px;color:' . self::BRAND . ';font-weight:600">Ittai</div></td></tr>'
            . '<tr><td style="padding:8px 28px 4px;font-size:16px;line-height:1.55;color:#131D17">'
            . '<p style="margin:0 0 14px">Hi ' . $name . ',</p>'
            . '<p style="margin:0 0 14px">You are in. Ittai also works on your computer, in any web browser, with the same email and password you chose on your phone.</p>'
            . '<p style="margin:0 0 14px">The computer version is best for the big jobs: sitting down with quotes, invoices and your books.</p></td></tr>'
            . '<tr><td style="padding:6px 28px 8px"><a href="' . $link . '" style="display:inline-block;background:' . self::BRAND
            . ';color:#FFFFFF;text-decoration:none;padding:14px 24px;border-radius:6px;font-size:17px">Open Ittai on your computer</a></td></tr>'
            . '<tr><td style="padding:18px 28px 6px;font-size:16px;line-height:1.55;color:#131D17">'
            . '<p style="margin:0 0 14px">Bookmark it: <b>' . $h . '</b>. If you forget your password, tap "Forgot your password?" on that page.</p>'
            . '<p style="margin:0 0 14px">If anything looks wrong, reply to this email or call (778) 846-9273.</p>'
            . '<p style="margin:0">Thanks,<br>Tim</p></td></tr>'
            . '<tr><td style="padding:22px 28px 26px;font-size:13px;color:#48534C">Ittai &middot; built in Vancouver</td></tr>'
            . '</table></td></tr></table></body></html>';
        return ['subject' => self::SUBJECT, 'html' => $html];
    }
}
