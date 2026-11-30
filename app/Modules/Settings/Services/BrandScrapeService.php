<?php
declare(strict_types=1);

/**
 * BrandScrapeService — reads a business website and proposes branding:
 * name, logo candidates, brand-colour candidates, phone, email, address.
 *
 * It only PROPOSES. Nothing is saved; the caller shows the candidates and a
 * person picks. Network access is cURL only, with an SSRF guard (no private,
 * loopback or link-local addresses), a timeout and a size cap.
 *
 * Pure parsing lives in analyzeHtml() / extractColours() so tests need no network.
 */
class BrandScrapeService
{
    private const MAX_HTML = 2000000;   // 2 MB
    private const MAX_CSS = 600000;     // 600 KB per stylesheet
    private const MAX_IMG = 3000000;    // 3 MB
    private const TIMEOUT = 10;

    /** @return array{ok:bool,error?:string,url?:string,name?:string,logos?:array,colours?:array,phone?:string,email?:string,address?:string,notes?:array} */
    public function scrape(string $url): array
    {
        $url = $this->normaliseUrl($url);
        if ($url === null) {
            return ['ok' => false, 'error' => 'That does not look like a website address.'];
        }
        $guard = $this->hostIsPublic($url);
        if ($guard !== true) {
            return ['ok' => false, 'error' => $guard];
        }

        $page = $this->httpGet($url, self::MAX_HTML);
        if (!$page['ok']) {
            return ['ok' => false, 'error' => 'Could not read the site: ' . $page['error']];
        }
        $final = $page['final_url'] ?: $url;
        $out = $this->analyzeHtml($page['body'], $final);

        // Stylesheets: first few linked ones (same fetch rules) feed the colour count.
        $css = $out['_inline_css'];
        $n = 0;
        foreach ($out['_css_urls'] as $cssUrl) {
            if ($n++ >= 4) { break; }
            if ($this->hostIsPublic($cssUrl) !== true) { continue; }
            $r = $this->httpGet($cssUrl, self::MAX_CSS);
            if ($r['ok']) { $css .= "\n" . $r['body']; }
        }
        $colours = $this->extractColours($css, $out['theme_color']);

        // Phone, email or address missing: read the site's Contact page too (one page, same guard).
        if (($out['phone'] === '' || $out['email'] === '' || $out['address'] === '') && $out['contact_urls']) {
            $cu = $out['contact_urls'][0];
            if ($this->hostIsPublic($cu) === true) {
                $cp = $this->httpGet($cu, self::MAX_HTML);
                if ($cp['ok']) {
                    $c = $this->analyzeHtml($cp['body'], $cp['final_url'] ?: $cu);
                    foreach (['phone', 'email', 'address'] as $k) {
                        if ($out[$k] === '' && $c[$k] !== '') { $out[$k] = $c[$k]; }
                    }
                }
            }
        }

        // Logos: fetch and convert to PNG so the PDF engine can use them.
        $logos = [];
        $notes = [];
        foreach (array_slice($out['logo_urls'], 0, 4) as $lu) {
            if ($this->hostIsPublic($lu) !== true) { continue; }
            $img = $this->httpGet($lu, self::MAX_IMG);
            if (!$img['ok'] || $img['truncated']) { continue; }
            $png = $this->toPngDataUri($img['body']);
            if ($png === null) {
                $notes[] = 'Skipped a logo that is not a JPG/PNG/GIF/WebP image: ' . $lu;
                continue;
            }
            $q = $this->assessLogo($png['orig_w'], $png['orig_h']);
            $logos[] = ['source' => $lu, 'data_uri' => $png['data_uri'], 'width' => $png['orig_w'], 'height' => $png['orig_h'],
                        'quality' => $q['quality'], 'advice' => $q['advice']];
            // Dominant colours from the first usable logo join the candidates.
            if (count($logos) === 1) {
                // Logo colours are the strongest brand signal: they go first.
                $fromLogo = [];
                foreach ($png['dominant'] as $hex) {
                    $fromLogo = $this->addColour($fromLogo, $hex, 'logo');
                }
                foreach ($colours as $c) {
                    $fromLogo = $this->addColour($fromLogo, $c['hex'], $c['source']);
                }
                $colours = $fromLogo;
            }
        }
        if (!$logos) { $notes[] = 'No usable logo found. Upload one instead.'; }
        elseif ($logos[0]['quality'] !== 'good') { $notes[] = 'The best logo found is ' . ($logos[0]['quality'] === 'low' ? 'too small' : 'on the small side') . '. ' . $logos[0]['advice']; }
        if (!$colours) { $notes[] = 'No brand colours found. Pick one by hand.'; }

        return [
            'ok' => true,
            'url' => $final,
            'name' => $out['name'],
            'logos' => $logos,
            'colours' => array_slice($colours, 0, 6),
            'phone' => $out['phone'],
            'email' => $out['email'],
            'address' => $out['address'],
            'notes' => $notes,
        ];
    }

    // ---------------------------------------------------------------- parsing

    /** Pure: parse HTML. Returns candidates plus internal _css_urls/_inline_css. */
    public function analyzeHtml(string $html, string $baseUrl): array
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($doc);

        $meta = function (string $attr, string $val) use ($xp): string {
            $n = $xp->query("//meta[@$attr='$val']/@content");
            return $n && $n->length ? trim($n->item(0)->nodeValue) : '';
        };

        // Name
        $name = $meta('property', 'og:site_name');
        if ($name === '') {
            $t = $xp->query('//title');
            $title = $t && $t->length ? trim($t->item(0)->textContent) : '';
            $name = trim((string)preg_split('/\s[|\x{2013}\x{2014}-]\s/u', $title)[0]);
        }

        // Logo candidates, scored. Certification / membership badges (ISA, BBB, "certified"...) are often
        // tagged "logo" by themes, so they are pushed to the bottom; the site's own header logo, its declared
        // schema.org logo, and images named after the business rise.
        $host = strtolower((string)parse_url($baseUrl, PHP_URL_HOST));
        $hostLabel = preg_replace('/^www\./', '', $host);
        $hostLabel = explode('.', $hostLabel)[0];
        $tokens = [];
        foreach (preg_split('/[^a-z0-9]+/', strtolower($name)) as $w) { if (strlen($w) >= 4) { $tokens[] = $w; } }
        if (strlen($hostLabel) >= 4) { $tokens[] = $hostLabel; }
        $badge = '/(^|[^a-z])(isa|tcia|bbb|certif|member|badge|award|accredit|affiliat|associat|partner|insured|wcb|worksafe|google|facebook|instagram|twitter|linkedin|youtube|yelp|trustpilot|houzz|homestars|verified|seal|guarantee)/';
        $jsonLd = $this->jsonLd($xp);
        $cands = [];   // url => score
        $add = function (string $u, int $score, string $hay) use (&$cands, $badge, $tokens, $baseUrl) {
            $u = trim($u);
            if ($u === '') { return; }
            $h = strtolower($hay . ' ' . $u);
            if (preg_match($badge, $h)) { $score -= 100; }
            foreach ($tokens as $t) { if (strpos($h, $t) !== false) { $score += 15; break; } }
            $abs = $this->absoluteUrl($u, $baseUrl);
            if ($abs === null) { return; }
            $cands[$abs] = max($cands[$abs] ?? -1000, $score);
        };
        foreach ($xp->query('//img') as $img) {
            $src = $img->getAttribute('src');
            if ($src === '') { $src = $img->getAttribute('data-src'); }
            $hay = $img->getAttribute('alt') . ' ' . $img->getAttribute('class') . ' ' . $img->getAttribute('id') . ' ' . $img->getAttribute('title');
            $isLogo = stripos($src . ' ' . $hay, 'logo') !== false;
            $score = $isLogo ? 10 : 0;
            if (preg_match('/custom-logo|site-logo|navbar-brand|brand-logo|header-logo/i', $hay)) { $score += 25; }
            for ($p = $img->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
                $tag = strtolower($p->nodeName);
                if (in_array($tag, ['header', 'nav'], true) || preg_match('/(^|\s)(site-header|header|navbar|masthead|logo)(\s|$|-)/i', $p->getAttribute('class'))) { $score += 20; break; }
                if ($tag === 'footer') { $score -= 15; break; }
            }
            $a = $img->parentNode;
            if ($a instanceof DOMElement && strtolower($a->nodeName) === 'a') {
                $href = trim($a->getAttribute('href'));
                $abs = $this->absoluteUrl($href, $baseUrl);
                if ($href === '/' || $abs === rtrim($baseUrl, '/') . '/' || $abs === $baseUrl) { $score += 20; }
            }
            if ($isLogo || $score > 0) { $add($src, $score, $hay); }
        }
        foreach ($jsonLd as $node) {
            if (!empty($node['logo'])) {
                $lu = is_array($node['logo']) ? (string)($node['logo']['url'] ?? '') : (string)$node['logo'];
                $add($lu, 40, 'schema logo');
            }
        }
        foreach ($xp->query("//link[contains(@rel,'apple-touch-icon')]/@href") as $a) { $add($a->nodeValue, 20, 'apple-touch-icon'); }
        foreach ($xp->query("//link[contains(@rel,'icon')]/@href") as $a) { $add($a->nodeValue, 5, 'icon'); }
        $og = $meta('property', 'og:image');   // usually a hero photo: last resort
        if ($og !== '') { $add($og, 0, 'og:image'); }
        arsort($cands);
        $logoUrls = [];
        foreach (array_keys($cands) as $abs) {
            if (!preg_match('/\.svg(\?|$)/i', $abs)) { $logoUrls[] = $abs; }
        }

        // CSS
        $cssUrls = [];
        foreach ($xp->query("//link[@rel='stylesheet']/@href") as $a) {
            $abs = $this->absoluteUrl(trim($a->nodeValue), $baseUrl);
            if ($abs !== null) { $cssUrls[] = $abs; }
        }
        $inline = '';
        foreach ($xp->query('//style') as $s) { $inline .= "\n" . $s->textContent; }
        foreach ($xp->query('//*[@style]/@style') as $s) { $inline .= "\n" . $s->nodeValue; }

        // Contact
        $phone = '';
        foreach ($xp->query("//a[starts-with(@href,'tel:')]/@href") as $a) {
            $phone = trim(urldecode(substr($a->nodeValue, 4))); break;
        }
        $email = '';
        foreach ($xp->query("//a[starts-with(@href,'mailto:')]/@href") as $a) {
            $email = trim(explode('?', substr($a->nodeValue, 7))[0]); break;
        }
        $address = '';
        foreach ($jsonLd as $node) {
            if (!empty($node['address']) && is_array($node['address'])) {
                $a = $node['address'];
                $address = trim(implode(', ', array_filter([
                    $a['streetAddress'] ?? '', $a['addressLocality'] ?? '',
                    $a['addressRegion'] ?? '', $a['postalCode'] ?? '',
                ])));
            }
            if ($phone === '' && !empty($node['telephone'])) { $phone = (string)$node['telephone']; }
            if ($email === '' && !empty($node['email'])) { $email = (string)$node['email']; }
            if ($name === '' && !empty($node['name'])) { $name = (string)$node['name']; }
            if ($address !== '') { break; }
        }

        // Plain-text fallbacks: many small sites print the phone and email without tel:/mailto: links.
        $plain = '';
        $clone = $doc->cloneNode(true);
        $cx = new DOMXPath($clone);
        foreach ($cx->query('//script|//style|//noscript') as $n) { $n->parentNode->removeChild($n); }
        $pieces = [];
        foreach ($cx->query('//text()') as $tn) { $pieces[] = $tn->nodeValue; }
        $plain = preg_replace('/\s+/u', ' ', implode(' ', $pieces));
        if ($phone === '' && preg_match('/(?<![\d.])(?:\+?1[\s.-]?)?\(?[2-9]\d{2}\)?[\s.-]?\d{3}[\s.-]?\d{4}(?!\d)/', $plain, $pm)) {
            $phone = trim($pm[0]);
        }
        if ($email === '' && preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/', $plain, $em)) {
            $email = $em[0];
        }
        // Where a contact page might be
        $contactUrls = [];
        foreach ($xp->query('//a[@href]') as $a) {
            $hay = strtolower($a->getAttribute('href') . ' ' . trim($a->textContent));
            if (strpos($hay, 'contact') !== false) {
                $abs = $this->absoluteUrl(trim($a->getAttribute('href')), $baseUrl);
                if ($abs !== null && !in_array($abs, $contactUrls, true) && stripos($abs, 'mailto:') !== 0) { $contactUrls[] = $abs; }
            }
        }

        return [
            'name' => $name,
            'contact_urls' => $contactUrls,
            'logo_urls' => $logoUrls,
            'theme_color' => $meta('name', 'theme-color'),
            'phone' => $phone,
            'email' => $email,
            'address' => $address,
            '_css_urls' => $cssUrls,
            '_inline_css' => $inline,
        ];
    }

    /**
     * Pure: rank colours from CSS text. Custom-property colours (--primary etc.)
     * weigh more than raw frequency. Near-white, near-black and greys are dropped.
     * @return array<int,array{hex:string,source:string,score:int}>
     */
    public function extractColours(string $css, string $themeColor = ''): array
    {
        $score = [];
        $src = [];
        $bump = function (string $hex, int $w, string $s) use (&$score, &$src) {
            $hex = $this->normaliseHex($hex);
            if ($hex === null || !$this->isBrandish($hex)) { return; }
            $score[$hex] = ($score[$hex] ?? 0) + $w;
            if (!isset($src[$hex]) || $w >= 8) { $src[$hex] = $s; }
        };
        if ($themeColor !== '') { $bump($themeColor, 12, 'theme-color'); }
        if (preg_match_all('/--[\w-]*(?:primary|brand|accent|main|theme)[\w-]*\s*:\s*(#[0-9a-fA-F]{3,6})\b/i', $css, $m)) {
            foreach ($m[1] as $h) { $bump($h, 8, 'css variable'); }
        }
        if (preg_match_all('/#[0-9a-fA-F]{6}\b|#[0-9a-fA-F]{3}\b/', $css, $m)) {
            foreach ($m[0] as $h) { $bump($h, 1, 'used on site'); }
        }
        if (preg_match_all('/rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)/i', $css, $m, PREG_SET_ORDER)) {
            foreach ($m as $r) {
                $bump(sprintf('#%02X%02X%02X', min(255, (int)$r[1]), min(255, (int)$r[2]), min(255, (int)$r[3])), 1, 'used on site');
            }
        }
        arsort($score);
        // Collapse near-duplicates (within a small RGB distance) into the stronger one.
        $out = [];
        foreach ($score as $hex => $s) {
            foreach ($out as $o) {
                if ($this->distance($hex, $o['hex']) < 40) { continue 2; }
            }
            $out[] = ['hex' => $hex, 'source' => $src[$hex] ?? 'used on site', 'score' => $s];
        }
        return $out;
    }

    private function addColour(array $list, string $hex, string $source): array
    {
        foreach ($list as $o) {
            if ($this->distance($hex, $o['hex']) < 40) { return $list; }
        }
        $list[] = ['hex' => $hex, 'source' => $source, 'score' => 0];
        return $list;
    }

    // ----------------------------------------------------------------- images

    /** @return array{data_uri:string,w:int,h:int,dominant:array<int,string>}|null */
    public function toPngDataUri(string $bytes): ?array
    {
        if (!function_exists('imagecreatefromstring')) { return null; }
        $dim = @getimagesizefromstring($bytes);
        if (!$dim || $dim[0] > 4000 || $dim[1] > 4000 || $dim[0] * $dim[1] > 16000000) { return null; }
        $im = @imagecreatefromstring($bytes);
        if (!$im) { return null; }
        if (function_exists('imagepalettetotruecolor')) { imagepalettetotruecolor($im); }
        $w = imagesx($im); $h = imagesy($im);
        $origW = $w; $origH = $h;
        if ($w < 16 || $h < 16) { return null; }
        if ($w > 500) {
            $nh = (int)round($h * 500 / $w);
            $res = imagecreatetruecolor(500, $nh);
            imagealphablending($res, false); imagesavealpha($res, true);
            imagefill($res, 0, 0, imagecolorallocatealpha($res, 255, 255, 255, 127));
            imagecopyresampled($res, $im, 0, 0, 0, 0, 500, $nh, $w, $h); $im = $res; $w = 500; $h = $nh;
        }
        // Dominant colours: sample a grid, skip transparent/white/black/grey, bucket to 32 levels.
        $buckets = [];
        $rep = [];
        $step = max(1, (int)floor(min($w, $h) / 40));
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 24) & 0x7F) > 40) { continue; }
                $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
                $hex = sprintf('#%02X%02X%02X', $r, $g, $b);
                if (!$this->isBrandish($hex)) { continue; }
                $k = sprintf('#%02X%02X%02X', ($r >> 5) << 5, ($g >> 5) << 5, ($b >> 5) << 5);
                $buckets[$k] = ($buckets[$k] ?? 0) + 1;
                $rep[$k] = $hex;
            }
        }
        arsort($buckets);
        $dominant = [];
        foreach (array_keys($buckets) as $k) {
            $hex = $rep[$k];
            $ok = true;
            foreach ($dominant as $d) { if ($this->distance($hex, $d) < 60) { $ok = false; break; } }
            if ($ok) { $dominant[] = $hex; }
            if (count($dominant) >= 3) { break; }
        }
        ob_start(); imagepng($im); $png = ob_get_clean();
        return ['data_uri' => 'data:image/png;base64,' . base64_encode((string)$png), 'w' => $w, 'h' => $h, 'orig_w' => $origW, 'orig_h' => $origH, 'dominant' => $dominant];
    }

    /**
     * How a logo of this pixel size will print on the invoice, where it sits in a 190 x 64 px box.
     * Pure. ratio = native pixels per displayed pixel: 2 or more prints crisp, 1 to 2 is fine on screen
     * but soft on paper, under 1 is upscaled and blurry.
     * @return array{quality:string,advice:string,ratio:float}
     */
    public function assessLogo(int $w, int $h): array
    {
        $w = max(1, $w); $h = max(1, $h);
        $displayScale = min(190 / $w, 64 / $h);
        $ratio = round(1 / $displayScale, 2);
        if ($ratio >= 2) { return ['quality' => 'good', 'advice' => '', 'ratio' => $ratio]; }
        $needH = 128;
        $needW = (int)ceil($needH * $w / $h);
        $size = 'about ' . $needW . ' x ' . $needH . ' pixels';
        if ($ratio >= 1) {
            return ['quality' => 'ok', 'advice' => "It looks fine on screen but may print slightly soft. A PNG of $size or larger would be sharper. Upload one if you have it.", 'ratio' => $ratio];
        }
        return ['quality' => 'low', 'advice' => "It is too small and will look blurry on an invoice. Upload a larger logo, a PNG of $size or more.", 'ratio' => $ratio];
    }

    // ------------------------------------------------------------------ utils

    private function normaliseHex(string $h): ?string
    {
        $h = strtoupper(trim($h));
        if (preg_match('/^#([0-9A-F])([0-9A-F])([0-9A-F])$/', $h, $m)) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return preg_match('/^#[0-9A-F]{6}$/', $h) ? $h : null;
    }

    /** Not near-white, near-black, or grey (so it can be a brand colour). */
    private function isBrandish(string $hex): bool
    {
        $r = hexdec(substr($hex, 1, 2)); $g = hexdec(substr($hex, 3, 2)); $b = hexdec(substr($hex, 5, 2));
        $max = max($r, $g, $b); $min = min($r, $g, $b);
        if ($max > 238 && $min > 225) { return false; }  // near white
        if ($max < 40) { return false; }                 // near black
        if (($max - $min) < 28) { return false; }        // grey
        return true;
    }

    private function distance(string $a, string $b): float
    {
        $d = 0;
        foreach ([1, 3, 5] as $i) { $d += (hexdec(substr($a, $i, 2)) - hexdec(substr($b, $i, 2))) ** 2; }
        return sqrt($d);
    }

    private function jsonLd(DOMXPath $xp): array
    {
        $nodes = [];
        foreach ($xp->query("//script[@type='application/ld+json']") as $s) {
            $j = json_decode(trim($s->textContent), true);
            if (!is_array($j)) { continue; }
            $list = isset($j['@graph']) && is_array($j['@graph']) ? $j['@graph'] : (isset($j[0]) ? $j : [$j]);
            foreach ($list as $n) { if (is_array($n)) { $nodes[] = $n; } }
        }
        return $nodes;
    }

    public function normaliseUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') { return null; }
        if (!preg_match('#^https?://#i', $url)) { $url = 'https://' . $url; }
        $p = parse_url($url);
        if (!$p || empty($p['host']) || strpos($p['host'], '.') === false) { return null; }
        return $url;
    }

    public function absoluteUrl(string $href, string $base): ?string
    {
        if ($href === '' || stripos($href, 'data:') === 0 || stripos($href, 'javascript:') === 0) { return null; }
        if (preg_match('#^https?://#i', $href)) { return $href; }
        $b = parse_url($base);
        if (!$b || empty($b['host'])) { return null; }
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (strpos($href, '//') === 0) { return $b['scheme'] . ':' . $href; }
        if ($href[0] === '/') { return $origin . $href; }
        $dir = isset($b['path']) ? preg_replace('#/[^/]*$#', '/', $b['path']) : '/';
        return $origin . $dir . $href;
    }

    /** true when every address the host resolves to is public; otherwise a message. */
    public function hostIsPublic(string $url)
    {
        $r = $this->resolvePublic($url);
        return is_array($r) ? true : $r;
    }

    /** @return array<int,string>|string public IPv4 addresses, or an error message */
    private function resolvePublic(string $url)
    {
        $p = parse_url($url);
        $host = $p['host'] ?? '';
        if ($host === '' || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true)) { return 'Bad address.'; }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { return 'IPv6 addresses are not fetched.'; }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) { return 'That website address does not resolve.'; }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return 'That address points to a private network and was not fetched.';
            }
        }
        return $ips;
    }

    /**
     * GET with the SSRF guard applied to EVERY hop: resolve once, pin that IP for the
     * request (no second DNS lookup to rebind), IPv4 only, redirects followed by hand.
     * @return array{ok:bool,body:string,final_url:string,error:string,truncated:bool}
     */
    private function httpGet(string $url, int $maxBytes): array
    {
        $fail = function (string $e, string $final = '') { return ['ok' => false, 'body' => '', 'final_url' => $final, 'error' => $e, 'truncated' => false]; };
        if (!function_exists('curl_init')) { return $fail('cURL is not available'); }

        for ($hop = 0; $hop <= 4; $hop++) {
            $ips = $this->resolvePublic($url);
            if (!is_array($ips)) { return $fail($ips, $url); }
            $p = parse_url($url);
            $port = $p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80);

            $buf = '';
            $truncated = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_RESOLVE => [$p['host'] . ':' . $port . ':' . $ips[0]],
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; IttaiBrandReader/1.0)',
                CURLOPT_HTTPHEADER => ['Accept: text/html,image/*,text/css,*/*;q=0.8'],
                CURLOPT_WRITEFUNCTION => function ($c, $d) use (&$buf, &$truncated, $maxBytes) {
                    $buf .= $d;
                    if (strlen($buf) > $maxBytes) { $truncated = true; return 0; }
                    return strlen($d);
                },
            ]);
            // Some dev PHP builds point at a CA file that is not installed; fall back to the system bundle.
            $loc = function_exists('openssl_get_cert_locations') ? openssl_get_cert_locations() : [];
            if (empty(ini_get('curl.cainfo')) && !empty($loc['default_cert_file']) && !is_file($loc['default_cert_file'])) {
                foreach (['/etc/ssl/cert.pem', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/certs/ca-certificates.crt'] as $ca) {
                    if (is_file($ca)) { curl_setopt($ch, CURLOPT_CAINFO, $ca); break; }
                }
            }
            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $redirect = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $err = curl_error($ch);

            if ($code >= 300 && $code < 400 && $redirect !== '') {
                $url = $redirect;   // validated and pinned on the next pass
                continue;
            }
            if ($truncated) { return ['ok' => true, 'body' => $buf, 'final_url' => $url, 'error' => '', 'truncated' => true]; }
            if ($ok === false) { return $fail($err ?: 'request failed', $url); }
            if ($code >= 400) { return $fail('HTTP ' . $code, $url); }
            return ['ok' => true, 'body' => $buf, 'final_url' => $url, 'error' => '', 'truncated' => false];
        }
        return $fail('too many redirects', $url);
    }
}
