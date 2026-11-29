<?php
declare(strict_types=1);

/** Fetches an untrusted website and creates a local, rasterised brand proposal. */
final class BrandFetchService
{
    /** @var SafeHttpFetcher */
    private $fetcher;
    /** @var string */
    private $uploadDir;

    public function __construct(SafeHttpFetcher $fetcher, string $uploadDir)
    {
        $this->fetcher = $fetcher;
        $this->uploadDir = rtrim($uploadDir, DIRECTORY_SEPARATOR);
    }

    public function propose(string $websiteUrl): array
    {
        // askForOriginal is true unless a logo of good print quality was found: the preview then asks the owner to
        // upload their original (plan 2026-11-26-tenant-branding-from-website, resolution check).
        $out = ['ok' => false, 'reason' => '', 'logoFile' => '', 'logoSource' => '', 'colors' => [],
                'palette' => BrandPalette::build([]), 'siteName' => '',
                'logoPixels' => '', 'logoQuality' => '', 'askForOriginal' => true];
        try {
            $url = $this->normaliseAddress($websiteUrl);
            if ($url === '') { $out['reason'] = 'That address is not allowed'; return $out; }
            $page = $this->fetcher->fetch($url, ['max_bytes' => 3 * 1024 * 1024, 'timeout' => 8,
                                                   'allowed_types' => ['text/html', 'application/xhtml+xml']]);
            if (empty($page['ok']) || (int)($page['status'] ?? 0) >= 400) {
                $out['reason'] = $this->fetchReason($page);
                return $out;
            }
            $finalUrl = (string)($page['url'] ?? $url);
            $dom = $this->parseHtml((string)$page['body']);
            if (!$dom) { $out['reason'] = "We couldn't read that website"; return $out; }
            $xpath = new DOMXPath($dom);
            $out['siteName'] = $this->siteName($xpath);
            $candidates = $this->logoCandidates($xpath, $finalUrl);
            if (!$candidates['urls']) {
                $out['reason'] = $candidates['svg'] ? 'Only an SVG logo was found; SVG logos are not supported' : 'No logo found';
                return $out;
            }

            $logo = null; $logoSource = ''; $quality = ''; $pixels = ''; $tooSmall = false;
            foreach ($candidates['urls'] as $candidate) {
                $imageResult = $this->fetcher->fetch($candidate, ['max_bytes' => 1536 * 1024, 'timeout' => 8, 'allowed_types' => null]);
                if (empty($imageResult['ok']) || (int)($imageResult['status'] ?? 0) >= 400) continue;
                $bytes = (string)$imageResult['body'];
                // Read the size from the header BEFORE decoding: a tiny file can declare a huge picture, and decoding it
                // exhausts memory with a fatal error that no catch can stop.
                $info = @getimagesizefromstring($bytes);
                if ($info === false) continue;
                $width = (int)$info[0]; $height = (int)$info[1];
                if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000 || $width * $height > 16000000) continue;
                if (min($width, $height) < 64) continue;
                $grade = self::grade($width, $height);
                if ($grade === 'unusable') { $tooSmall = true; continue; }
                $decoded = @imagecreatefromstring($bytes);
                if ($decoded === false) continue;
                $logo = $this->scaleLogo($decoded, $width, $height);
                unset($decoded);
                $logoSource = $candidate; $quality = $grade; $pixels = $width . 'x' . $height;
                break;
            }
            if (!$logo) {
                $out['reason'] = $tooSmall ? 'That logo is too small to print clearly. Please upload your original logo' : "We couldn't read that logo";
                return $out;
            }

            $colors = $this->pageColors($xpath, $finalUrl);
            foreach ($this->logoColors($logo) as $color) $colors[] = $color;
            $colors = $this->normaliseColors($colors);
            $file = $this->writeLogo($logo);
            unset($logo);
            if ($file === '') { $out['reason'] = "We couldn't save that logo"; return $out; }

            $out['ok'] = true; $out['logoFile'] = $file; $out['logoSource'] = $logoSource;
            $out['colors'] = $colors; $out['palette'] = BrandPalette::build($colors);
            $out['logoPixels'] = $pixels; $out['logoQuality'] = $quality; $out['askForOriginal'] = $quality !== 'good';
            return $out;
        } catch (Throwable $e) {
            $out['reason'] = "We couldn't read that website";
            return $out;
        }
    }

    /**
     * How well a logo of this size prints (a header logo is about 50 mm wide, so about 400 px at 200 dpi).
     * good: 400 px wide or more, or a tall mark 160 px high or more. low: usable but soft. unusable: under 120 px.
     */
    public static function grade(int $width, int $height): string
    {
        if (max($width, $height) < 120) return 'unusable';
        if ($width >= 400 || ($height > $width && $height >= 160)) return 'good';
        return 'low';
    }

    private function normaliseAddress(string $url): string
    {
        $url = trim($url);
        if ($url === '') return '';
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) $url = 'https://' . $url;
        $parts = @parse_url($url);
        if (!$parts || empty($parts['host']) || !isset($parts['scheme']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) return '';
        $host = (string)$parts['host'];
        if (strpos($host, ':') !== false) $host = '[' . trim($host, '[]') . ']';
        return strtolower((string)$parts['scheme']) . '://' . $host
             . (isset($parts['port']) ? ':' . (int)$parts['port'] : '')
             . ((string)($parts['path'] ?? '') !== '' ? (string)$parts['path'] : '/')
             . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private function fetchReason(array $result): string
    {
        $code = (string)($result['code'] ?? '');
        if (in_array($code, ['blocked_host', 'blocked_ip', 'bad_scheme', 'bad_port', 'userinfo'], true)) return 'That address is not allowed';
        $error = trim((string)($result['error'] ?? ''));
        return $error !== '' ? $error : "We couldn't read that website";
    }

    private function parseHtml(string $html)
    {
        if ($html === '') return null;
        $dom = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $flags = defined('LIBXML_NONET') ? LIBXML_NONET : 0;
        $ok = @$dom->loadHTML($html, $flags);
        libxml_clear_errors(); libxml_use_internal_errors($old);
        return $ok ? $dom : null;
    }

    private function logoCandidates(DOMXPath $xpath, string $base): array
    {
        $groups = [];
        $groups[] = $this->attributeValues($xpath, "//img[(ancestor::header or ancestor::nav or ancestor::*[contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'header') or contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'navbar') or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'header') or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'navbar')]) and (contains(translate(@src,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'logo') or contains(translate(@alt,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'logo') or contains(translate(@class,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'logo') or contains(translate(@id,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),'logo'))]", 'src');
        $groups[] = $this->sizedLinks($xpath, "//link[contains(concat(' ',translate(@rel,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),' '),' apple-touch-icon ')]");
        $groups[] = $this->attributeValues($xpath, "//meta[translate(@property,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='og:image']", 'content');
        $groups[] = $this->sizedLinks($xpath, "//link[contains(concat(' ',translate(@rel,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),' '),' icon ')]");
        $urls = []; $svg = false;
        foreach ($groups as $group) foreach ($group as $value) {
            $value = trim($value);
            if ($value === '' || stripos($value, 'data:') === 0) continue;
            $resolved = $this->resolveUrl($base, $value);
            if ($resolved === '') continue;
            $path = (string)(parse_url($resolved, PHP_URL_PATH) ?? '');
            if (strtolower(substr($path, -4)) === '.svg') { $svg = true; continue; }
            if (!in_array($resolved, $urls, true)) $urls[] = $resolved;
        }
        return ['urls' => $urls, 'svg' => $svg];
    }

    private function attributeValues(DOMXPath $xpath, string $query, string $attribute): array
    {
        $out = []; $nodes = $xpath->query($query);
        if ($nodes) foreach ($nodes as $node) if ($node instanceof DOMElement) $out[] = $node->getAttribute($attribute);
        return $out;
    }

    private function sizedLinks(DOMXPath $xpath, string $query): array
    {
        $items = []; $nodes = $xpath->query($query); $order = 0;
        if ($nodes) foreach ($nodes as $node) if ($node instanceof DOMElement) {
            $size = 0; if (preg_match('/(\d+)\s*x\s*(\d+)/i', $node->getAttribute('sizes'), $m)) $size = max((int)$m[1], (int)$m[2]);
            $items[] = ['href' => $node->getAttribute('href'), 'size' => $size, 'order' => $order++];
        }
        usort($items, function ($a, $b) { return $a['size'] === $b['size'] ? $a['order'] <=> $b['order'] : $b['size'] <=> $a['size']; });
        return array_column($items, 'href');
    }

    private function resolveUrl(string $base, string $relative): string
    {
        $absolute = SafeHttpFetcher::resolveLocation($base, html_entity_decode(trim($relative), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($absolute === null) return '';
        $parts = parse_url($absolute);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return '';
        $segments = [];
        foreach (explode('/', (string)($parts['path'] ?? '/')) as $segment) {
            if ($segment === '' || $segment === '.') continue;
            if ($segment === '..') { array_pop($segments); continue; }
            $segments[] = $segment;
        }
        $path = '/' . implode('/', $segments);
        $authority = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $authority . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private function scaleLogo($source, int $width, int $height)
    {
        $newWidth = min(600, $width); $newHeight = (int)max(1, round($height * ($newWidth / $width)));
        $out = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($out, false); imagesavealpha($out, true);
        $transparent = imagecolorallocatealpha($out, 0, 0, 0, 127); imagefill($out, 0, 0, $transparent);
        imagecopyresampled($out, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        return $out;
    }

    private function pageColors(DOMXPath $xpath, string $base): array
    {
        $colors = $this->attributeValues($xpath, "//meta[translate(@name,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='theme-color']", 'content');
        $css = '';
        $styles = $xpath->query('//style'); if ($styles) foreach ($styles as $style) $css .= "\n" . $style->textContent;
        $links = $xpath->query("//link[contains(concat(' ',translate(@rel,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz'),' '),' stylesheet ')]");
        if ($links && $links->length > 0 && $links->item(0) instanceof DOMElement) {
            $href = $this->resolveUrl($base, $links->item(0)->getAttribute('href'));
            if ($href !== '') {
                $result = $this->fetcher->fetch($href, ['max_bytes' => 500 * 1024, 'timeout' => 8, 'allowed_types' => ['text/css']]);
                if (!empty($result['ok'])) $css .= "\n" . (string)$result['body'];
            }
        }
        if (preg_match_all('/:root\s*\{([^}]*)\}/is', $css, $blocks)) foreach ($blocks[1] as $block) {
            if (preg_match_all('/--(?:primary|brand|accent|main|color-primary)[a-z0-9_-]*\s*:\s*(#[0-9a-f]{3}(?:[0-9a-f]{3})?)/i', $block, $matches)) {
                foreach ($matches[1] as $color) $colors[] = $color;
            }
        }
        return $colors;
    }

    private function logoColors($image): array
    {
        $sample = imagecreatetruecolor(32, 32); imagealphablending($sample, false); imagesavealpha($sample, true);
        imagecopyresampled($sample, $image, 0, 0, 0, 0, 32, 32, imagesx($image), imagesy($image));
        $counts = [];
        for ($y = 0; $y < 32; $y++) for ($x = 0; $x < 32; $x++) {
            $rgba = imagecolorat($sample, $x, $y); $alpha = ($rgba >> 24) & 0x7F; if ($alpha > 96) continue;
            $r = ($rgba >> 16) & 0xFF; $g = ($rgba >> 8) & 0xFF; $b = $rgba & 0xFF;
            $hex = sprintf('#%02X%02X%02X', $r & 0xF0, $g & 0xF0, $b & 0xF0);
            if (TenantBrand::luminance($hex) > 0.92 || max($r, $g, $b) - min($r, $g, $b) < 12) continue;
            $counts[$hex] = ($counts[$hex] ?? 0) + 1;
        }
        unset($sample); arsort($counts);
        return array_slice(array_keys($counts), 0, 3);
    }

    private function normaliseColors(array $colors): array
    {
        $out = []; foreach ($colors as $color) { $hex = TenantBrand::hex((string)$color); if ($hex !== '' && !in_array($hex, $out, true)) $out[] = $hex; }
        return $out;
    }

    private function siteName(DOMXPath $xpath): string
    {
        $values = $this->attributeValues($xpath, "//meta[translate(@property,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')='og:site_name']", 'content');
        $name = trim((string)($values[0] ?? ''));
        if ($name === '') { $nodes = $xpath->query('//title'); $name = $nodes && $nodes->length ? trim((string)$nodes->item(0)->textContent) : ''; $name = preg_split('/\s*[|\-–]\s*/u', $name, 2)[0]; }
        return function_exists('mb_substr') ? mb_substr($name, 0, 80) : substr($name, 0, 80);
    }

    private function writeLogo($image): string
    {
        if ($this->uploadDir === '' || is_link($this->uploadDir) || (file_exists($this->uploadDir) && !is_dir($this->uploadDir))) return '';
        if (!is_dir($this->uploadDir) && !@mkdir($this->uploadDir, 0775, true)) return '';
        $realDir = realpath($this->uploadDir); if ($realDir === false || !is_writable($realDir)) return '';
        $file = $realDir . DIRECTORY_SEPARATOR . 'logo-proposal.png';
        if (is_link($file)) return '';
        return @imagepng($image, $file) ? $file : '';
    }
}
