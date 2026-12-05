<?php
declare(strict_types=1);

namespace Pratyangi\Mail;

use Pratyangi\Views\ShopInfo;

/**
 * The wording of the account emails and the ONE branded layout they all use (layout()). An email passes a title, its paragraphs and an
 * optional button; the layout adds the logo, the greeting and the footer, and makes the plain-text version from the same pieces.
 * Table-based with inline CSS (Gmail, Outlook and phones); every image has an absolute address and an alt text.
 */
final class MailTemplates
{
    private const BURGUNDY = '#800020';
    private const CREAM = '#fbf3e4';
    private const GOLD = '#b77001';
    private const BAND = '#f1e6cc';
    private const INK = '#3b2b27';
    private const FONT = 'Arial,Helvetica,sans-serif';
    private const ICONS = ['facebook' => ['Facebook', 18, 18], 'youtube' => ['YouTube', 20, 14], 'instagram' => ['Instagram', 18, 18], 'whatsapp' => ['WhatsApp', 18, 18]];

    /**
     * The 6-digit code email, by purpose (email_verify | reset). The reset wording is the Node API's.
     * @return array{subject:string,text:string,html:string}
     */
    public static function code(string $purpose, string $code, int $minutes, ?string $name = null): array
    {
        if ($purpose === 'reset') {
            $subject = 'Your Pratyangi Fashions password reset code';
            $title = 'Reset your password';
            $lead = 'Use this code to set a new password.';
            $note = 'If you did not ask to reset your password, you can ignore this email.';
        } elseif ($purpose === 'account_delete') {
            $subject = 'Your ' . ShopInfo::brandName() . ' account deletion code';
            $title = 'Delete your account';
            $lead = 'Enter this code on the ' . ShopInfo::brandName() . ' website to delete your account. This cannot be undone.';
            $note = 'If you did not ask to delete your account, ignore this email and change your password.';
        } else {
            $subject = 'Your Pratyangi Fashions email verification code';
            $title = 'Confirm your email';
            $lead = 'Enter this code on the ' . ShopInfo::brandName() . ' website to confirm your email address.';
            $note = 'If you did not ask for this, you can ignore this email.';
        }
        return ['subject' => $subject] + self::layout($title, [$lead, ['code' => $code, 'note' => "This code works for {$minutes} minutes."], $note], null, $name);
    }

    /**
     * @param list<string|array{code:string,note:string}|array{rows:list<list<string>>,head?:bool,strong?:bool}> $paragraphs plain text (escaped here); an array with a code is the code box,
     *        one with rows is a small table (head = first row is a header, strong = last row is bold; the last column is right-aligned)
     * @param array{label:string,url:string}|null $button
     * @return array{text:string,html:string}
     */
    public static function layout(string $title, array $paragraphs, ?array $button = null, ?string $name = null): array
    {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $first = $name === null ? '' : explode(' ', trim($name))[0];
        $greeting = 'Hi ' . ($first !== '' ? $first : 'there') . ',';
        $site = ShopInfo::siteUrl();
        $host = preg_replace('/^www\./', '', (string) parse_url($site, PHP_URL_HOST));
        $because = 'You received this because you have an account at ' . ($host !== '' ? $host : 'pratyangi.com') . '.';
        $p = 'margin:0 0 16px;font-family:' . self::FONT . ';color:' . self::INK . ';font-size:16px;line-height:1.5;';

        $body = '<p style="' . $p . '">' . $e($greeting) . '</p>';
        $text = [$title, '', $greeting, ''];
        foreach ($paragraphs as $para) {
            if (is_array($para) && isset($para['rows'])) {
                $body .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;border-collapse:collapse;">';
                $last = count($para['rows']) - 1;
                foreach ($para['rows'] as $i => $row) {
                    $bold = (!empty($para['head']) && $i === 0) || (!empty($para['strong']) && $i === $last);
                    $body .= '<tr>';
                    foreach ($row as $c => $cell) {
                        $end = $c === count($row) - 1;
                        $pic = $c === 0 && isset($para['imgs'][$i]) ? '<img src="' . $e($para['imgs'][$i]) . '" alt="" width="48" height="60" style="float:left;margin:0 10px 0 0;border:0;border-radius:4px;object-fit:contain;background:#f3eee6;">' : ''; // P3: the item photo
                        $body .= '<td valign="top" style="padding:8px 0;border-bottom:1px solid #eadfc8;font-family:' . self::FONT . ';font-size:15px;line-height:1.4;color:' . self::INK . ';text-align:' . ($end && count($row) > 1 ? 'right' : 'left') . ';' . ($end && count($row) > 1 ? 'padding-left:12px;white-space:nowrap;' : '') . ($bold ? 'font-weight:bold;' : '') . '">' . $pic . $e($cell) . '</td>';
                    }
                    $body .= '</tr>';
                    $text[] = implode('  ', $row);
                }
                $body .= '</table>';
            } elseif (is_array($para)) {
                $body .= '<p style="margin:20px 0;text-align:center;"><span style="display:inline-block;padding:12px 24px;background:#ffffff;border:1px solid #eadfc8;border-radius:6px;font-family:' . self::FONT . ';color:' . self::BURGUNDY . ';font-size:30px;font-weight:bold;letter-spacing:8px;">' . $e($para['code']) . '</span></p>'
                    . '<p style="' . $p . 'font-size:14px;text-align:center;">' . $e($para['note']) . '</p>';
                $text[] = "Your code is {$para['code']}. {$para['note']}";
            } else {
                // a non-breaking hyphen keeps an order number such as PF-10021 on one line (HTML only; the text version is unchanged)
                $body .= '<p style="' . $p . '">' . preg_replace('/\b([A-Z]{2,4})-(\d{3,})\b/', '$1&#8209;$2', $e($para)) . '</p>';
                $text[] = $para;
            }
            $text[] = '';
        }
        if ($button !== null) {
            $body .= '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:24px auto;"><tr><td align="center" bgcolor="' . self::BURGUNDY . '" style="border-radius:6px;"><a href="' . $e($button['url']) . '" style="display:inline-block;padding:14px 32px;font-family:' . self::FONT . ';font-size:16px;font-weight:bold;color:#ffffff;text-decoration:none;">' . $e($button['label']) . '</a></td></tr></table>';
            $text[] = $button['label'] . ': ' . $button['url'];
            $text[] = '';
        }

        $img = static fn (string $src, string $alt, int $w, int $h, string $style = ''): string => '<img src="' . $e($src) . '" alt="' . $e($alt) . '" width="' . $w . '" height="' . $h . '" style="display:block;border:0;' . $style . '">';
        $logo = ShopInfo::mailLogoUrl();
        $gold = ShopInfo::mailGoldUrl(); // EP4i: the gold wordmark in the dark-mode block and the footer
        $icons = '';
        foreach (ShopInfo::social() as $network => $url) {
            [$label, $w, $h] = self::ICONS[$network];
            $icons .= '<td style="padding:0 8px;"><a href="' . $e($url) . '">' . $img($site . '/assets/images/brand/mail/' . $network . '.png', $label, $w, $h) . '</a></td>';
        }
        $company = '<strong>' . $e(ShopInfo::brandLine()) . '</strong>';
        if (ShopInfo::cin() !== '') {
            $company .= '<br>CIN: ' . $e(ShopInfo::cin());
        }
        $support = ShopInfo::email() === '' ? '' : '<p style="margin:0 0 12px;"><a href="mailto:' . $e(ShopInfo::email()) . '" style="color:' . self::BURGUNDY . ';">' . $e(ShopInfo::email()) . '</a></p>';
        // one picture, linked to the shop: the navbar logo as it looks on the site (fallback: the emblem and the name as text)
        $mark = ShopInfo::emailLogo();
        $head = $mark !== null
            ? '<a href="' . $e($site) . '"><span class="pf-light">' . $img($mark['url'], ShopInfo::brandName() . ' - Tradition Meets Elegance', $mark['width'], $mark['height'], 'margin:0 auto;max-width:100%;height:auto;') . '</span>'
                . '<span class="pf-dark" style="display:none;mso-hide:all;">' . ($gold !== null ? $img($gold, ShopInfo::brandName(), 290, 65, 'margin:0 auto;max-width:100%;height:auto;') : $img($logo, ShopInfo::brandName(), 290, 61, 'margin:0 auto;max-width:100%;height:auto;')) . '</span></a>' // v54g: dark mode shows the navbar gold logo (2x file, 290x61)
            : '<a href="' . $e($site) . '" style="font-family:' . self::FONT . ';color:' . self::BURGUNDY . ';font-size:18px;font-weight:bold;letter-spacing:2px;text-decoration:none;">' . $img($logo, ShopInfo::brandName() . ' logo', 56, 56, 'margin:0 auto 8px;') . $e(strtoupper(ShopInfo::brandName())) . '</a>';
        $center = '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto 12px;">';

        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $e($title) . '</title><meta name="color-scheme" content="light dark"><style>@media (prefers-color-scheme: dark){.pf-light{display:none!important}.pf-dark{display:block!important}}</style></head>'
            . '<body style="margin:0;padding:0;background:' . self::BURGUNDY . ';">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::BURGUNDY . ';"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:' . self::CREAM . ';border-radius:12px;border-collapse:separate;overflow:hidden;">'
            . '<tr><td align="center" style="padding:28px 24px 8px;">' . $head . '</td></tr>'
            . '<tr><td align="center" style="padding:8px 24px 20px;border-bottom:2px solid ' . self::GOLD . ';"><h1 style="margin:0;font-family:' . self::FONT . ';font-size:28px;line-height:1.25;color:' . self::BURGUNDY . ';">' . $e($title) . '</h1></td></tr>'
            . '<tr><td style="padding:28px 24px 12px;">' . $body . '</td></tr>'
            . '<tr><td align="center" style="padding:20px 24px;background:' . self::BAND . ';font-family:' . self::FONT . ';font-size:12px;line-height:1.6;color:#5a5248;">'
            . $center . '<tr><td>' . ($mark !== null ? '<span class="pf-light">' . $img($mark['url'], ShopInfo::brandName() . ' logo', 240, (int) round($mark['height'] * 240 / 290)) . '</span>' : '') . ($gold !== null ? '<span class="pf-dark"' . ($mark !== null ? ' style="display:none;mso-hide:all;"' : '') . '>' . $img($gold, ShopInfo::brandName() . ' logo', 240, 54) . '</span>' : ($mark === null ? $img($logo, ShopInfo::brandName() . ' logo', 145, 31) : '')) . '</td></tr></table>' /* EP4k: footer = light logo, gold in dark mode */ /* v54g: logo_v42 is 1160x244: 145x31 keeps its ratio (8x file = sharp) */
            . $support . ($icons === '' ? '' : $center . '<tr>' . $icons . '</tr></table>')
            . '<p style="margin:0 0 12px;">' . $company . '</p><p style="margin:0;">' . $e($because) . '</p></td></tr>'
            . '</table></td></tr></table></body></html>';

        $lines = array_filter([ShopInfo::brandLine(), ShopInfo::cin() !== '' ? 'CIN: ' . ShopInfo::cin() : '', ShopInfo::email() !== '' ? 'Support: ' . ShopInfo::email() : '']);
        return ['text' => implode("\n", $text) . "\n--\n" . implode("\n", $lines) . "\n\n" . $because, 'html' => $html];
    }
}
