<?php
declare(strict_types=1);

/** The email a helper gets with their set-password link. Pure; layout copies the approved Ittai emails. */
final class HelperInviteEmail
{
    public const BRAND = '#233A5E';

    /** @return array{subject:string, html:string}|null  null when the link is not an https link */
    public static function build(string $helperName, string $ownerName, string $businessName, string $link, int $hours): ?array
    {
        if (!preg_match('#^https://[a-z0-9.-]+/[A-Za-z0-9._~:/?\#\[\]@!$&\'()*+,;=%-]*$#', $link)) return null;
        $esc = fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $line = fn(string $s): string => trim(mb_substr((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s), 0, 80));   // one printable line: never a header break
        $first = trim((string)(preg_split('/\s+/u', trim($helperName), -1, PREG_SPLIT_NO_EMPTY)[0] ?? '')) ?: 'there';
        $owner = $line($ownerName) !== '' ? $line($ownerName) : 'Your colleague';
        $biz = $line($businessName) !== '' ? $line($businessName) : 'the business';
        $subject = $owner . ' asked you to help with ' . $biz . ' on Ittai';
        $font = 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light only"></head>'
            . '<body style="margin:0;background:#F4F5F3;' . $font . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="560" cellpadding="0" cellspacing="0" style="max-width:560px;width:100%;background:#FFFFFF;border-radius:8px">'
            . '<tr><td style="padding:28px 28px 8px"><div style="font-size:22px;letter-spacing:.5px;color:' . self::BRAND . ';font-weight:600">Ittai</div></td></tr>'
            . '<tr><td style="padding:8px 28px 4px;font-size:16px;line-height:1.55;color:#131D17"><p style="margin:0 0 14px">Hi ' . $esc($first) . ',</p>'
            . '<p style="margin:0 0 14px">' . $esc($owner) . ' asked you to help with ' . $esc($biz) . ' on Ittai. Choose your own password and you are in.</p></td></tr>'
            . '<tr><td style="padding:6px 28px 8px"><a href="' . $esc($link) . '" style="display:inline-block;background:' . self::BRAND . ';color:#FFFFFF;text-decoration:none;padding:14px 24px;border-radius:6px;font-size:17px">Choose my password</a></td></tr>'
            . '<tr><td style="padding:18px 28px 26px;font-size:15px;line-height:1.55;color:#48534C"><p style="margin:0 0 12px">This link works for ' . (int)$hours . ' hours. If you were not expecting it, ignore this email and nothing happens.</p>'
            . '<p style="margin:0">Ittai &middot; built in Vancouver</p></td></tr></table></td></tr></table></body></html>';
        return ['subject' => $subject, 'html' => $html];
    }
}
