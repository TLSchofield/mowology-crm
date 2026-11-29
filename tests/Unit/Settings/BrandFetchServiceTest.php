<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BrandFetchServiceTest extends TestCase
{
    /** @var string */
    private $root;
    /** @var string */
    private $uploadDir;

    protected function setUp(): void
    {
        if (!function_exists('imagepng')) $this->markTestSkipped('GD is required');
        $this->root = sys_get_temp_dir() . '/brand_fetch_' . uniqid('', true);
        $this->uploadDir = $this->root . '/proposal';
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->uploadDir)) foreach (glob($this->uploadDir . '/*') ?: [] as $file) @unlink($file);
        @rmdir($this->uploadDir); @rmdir($this->root);
    }

    public function test_relative_logo_resolves_and_proposal_is_written_only_in_upload_dir(): void
    {
        $png = $this->png(300, 100, [31, 78, 121]);
        $routes = [
            'https://example.com/company/index.html' => $this->response('<html><head><meta name="theme-color" content="#159"><meta property="og:site_name" content="Example Group"></head><body><header><img class="site-logo" src="../images/logo.png"></header></body></html>', 'text/html'),
            'https://example.com/images/logo.png' => $this->response($png, 'image/png'),
        ];
        $result = $this->service($routes)->propose('example.com/company/index.html');
        $this->assertTrue($result['ok'], $result['reason']);
        $this->assertSame('https://example.com/images/logo.png', $result['logoSource']);
        $this->assertSame('Example Group', $result['siteName']);
        $this->assertContains('#115599', $result['colors']);
        $this->assertSame([$this->uploadDir . '/logo-proposal.png'], glob($this->uploadDir . '/*'));
        $this->assertSame(['proposal'], array_values(array_diff(scandir($this->root), ['.', '..'])));
    }

    public function test_private_redirect_is_refused(): void
    {
        $routes = ['https://example.com/' => ['status' => 302, 'headers' => ['location' => 'http://127.0.0.1/logo'], 'body' => '']];
        $result = $this->service($routes)->propose('https://example.com/');
        $this->assertFalse($result['ok']);
        $this->assertSame('That address is not allowed', $result['reason']);
    }

    public function test_page_over_limit_and_timeout_preserve_fetcher_reason(): void
    {
        $large = ['https://example.com/' => $this->response(str_repeat('x', 5 * 1024 * 1024), 'text/html')];
        $this->assertSame('Response too large', $this->service($large)->propose('example.com')['reason']);
        $timeout = ['https://example.com/' => ['code' => 'timeout', 'error' => 'Timed out']];
        $this->assertSame('Timed out', $this->service($timeout)->propose('example.com')['reason']);
    }

    public function test_no_logo_and_svg_only_have_specific_reasons(): void
    {
        $none = ['https://example.com/' => $this->response('<html><title>Plain | Home</title></html>', 'text/html')];
        $result = $this->service($none)->propose('example.com');
        $this->assertSame('No logo found', $result['reason']);
        $this->assertSame('Plain', $result['siteName']);

        $svg = ['https://example.com/' => $this->response('<header><img alt="Logo" src="/logo.svg"></header>', 'text/html')];
        $result = $this->service($svg)->propose('example.com');
        $this->assertStringContainsString('SVG', $result['reason']);
    }

    public function test_data_logo_is_skipped_and_invalid_image_is_rejected(): void
    {
        $data = ['https://example.com/' => $this->response('<header><img alt="logo" src="data:image/png;base64,AAAA"></header>', 'text/html')];
        $this->assertSame('No logo found', $this->service($data)->propose('example.com')['reason']);

        $fake = [
            'https://example.com/' => $this->response('<header><img alt="logo" src="/logo.png"></header>', 'text/html'),
            'https://example.com/logo.png' => $this->response('not an image', 'image/png'),
        ];
        $result = $this->service($fake)->propose('example.com');
        $this->assertFalse($result['ok']);
        $this->assertSame("We couldn't read that logo", $result['reason']);
        $this->assertFileDoesNotExist($this->uploadDir . '/logo-proposal.png');
    }

    public function test_css_colors_follow_theme_color_and_one_stylesheet(): void
    {
        $routes = [
            'https://example.com/' => $this->response('<head><meta name="theme-color" content="#123"><link rel="stylesheet" href="/brand.css"></head><nav><img id="logo" src="/logo.png"></nav>', 'text/html'),
            'https://example.com/brand.css' => $this->response(':root { --brand: #a33a22; --color-primary: #1f4e79; }', 'text/css'),
            'https://example.com/logo.png' => $this->response($this->png(150, 150, [20, 100, 180]), 'image/png'),
        ];
        $result = $this->service($routes)->propose('example.com');
        $this->assertTrue($result['ok'], $result['reason']);
        $this->assertSame(['#112233', '#A33A22', '#1F4E79'], array_slice($result['colors'], 0, 3));
    }

    public function test_resolution_grades_ask_for_the_original_when_not_good(): void
    {
        $this->assertSame('good', BrandFetchService::grade(600, 200));
        $this->assertSame('good', BrandFetchService::grade(100, 300));   // a tall mark
        $this->assertSame('low', BrandFetchService::grade(200, 100));
        $this->assertSame('low', BrandFetchService::grade(300, 300));
        $this->assertSame('unusable', BrandFetchService::grade(80, 64));
        $this->assertSame('unusable', BrandFetchService::grade(119, 119));
    }

    public function test_a_good_logo_does_not_ask_and_a_low_one_asks_without_being_enlarged(): void
    {
        $good = ['https://example.com/' => $this->response('<header><img alt="logo" src="/logo.png"></header>', 'text/html'),
                 'https://example.com/logo.png' => $this->response($this->png(600, 200, [20, 100, 180]), 'image/png')];
        $result = $this->service($good)->propose('example.com');
        $this->assertTrue($result['ok'], $result['reason']);
        $this->assertSame('good', $result['logoQuality']);
        $this->assertSame('600x200', $result['logoPixels']);
        $this->assertFalse($result['askForOriginal']);

        $low = ['https://example.com/' => $this->response('<header><img alt="logo" src="/logo.png"></header>', 'text/html'),
                'https://example.com/logo.png' => $this->response($this->png(200, 100, [20, 100, 180]), 'image/png')];
        $result = $this->service($low)->propose('example.com');
        $this->assertTrue($result['ok'], $result['reason']);
        $this->assertSame('low', $result['logoQuality']);
        $this->assertTrue($result['askForOriginal']);
        $size = getimagesize($result['logoFile']);
        $this->assertSame(200, $size[0]);   // never upscaled
    }

    public function test_a_logo_under_120_px_is_not_used_and_asks_for_the_original(): void
    {
        $small = ['https://example.com/' => $this->response('<header><img alt="logo" src="/logo.png"></header>', 'text/html'),
                  'https://example.com/logo.png' => $this->response($this->png(100, 100, [20, 100, 180]), 'image/png')];
        $result = $this->service($small)->propose('example.com');
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('too small', $result['reason']);
        $this->assertTrue($result['askForOriginal']);
        $this->assertFileDoesNotExist($this->uploadDir . '/logo-proposal.png');
    }

    public function test_svg_only_and_no_logo_ask_for_the_original(): void
    {
        $svg = ['https://example.com/' => $this->response('<header><img alt="Logo" src="/logo.svg"></header>', 'text/html')];
        $this->assertTrue($this->service($svg)->propose('example.com')['askForOriginal']);
        $none = ['https://example.com/' => $this->response('<html><title>Plain</title></html>', 'text/html')];
        $this->assertTrue($this->service($none)->propose('example.com')['askForOriginal']);
    }

    public function test_a_tiny_file_declaring_a_huge_picture_is_refused_before_decoding(): void
    {
        $ihdr = pack('N', 20000) . pack('N', 20000) . "\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr))
             . pack('N', 0) . 'IEND' . pack('N', crc32('IEND'));
        $bomb = ['https://example.com/' => $this->response('<header><img alt="logo" src="/logo.png"></header>', 'text/html'),
                 'https://example.com/logo.png' => $this->response($png, 'image/png')];
        $result = $this->service($bomb)->propose('example.com');
        $this->assertFalse($result['ok']);
        $this->assertSame("We couldn't read that logo", $result['reason']);
        $this->assertFileDoesNotExist($this->uploadDir . '/logo-proposal.png');
    }

    private function service(array $routes): BrandFetchService
    {
        $resolver = function (string $host): array { return $host === 'example.com' ? ['93.184.216.34'] : ['127.0.0.1']; };
        $transport = function (string $url, string $host, int $port, string $ip, array $opts) use ($routes): array {
            if (!isset($routes[$url])) return ['status' => 404, 'headers' => [], 'body' => ''];
            $response = $routes[$url];
            if (!empty($response['code'])) return $response;
            if (strlen((string)($response['body'] ?? '')) > (int)$opts['max_bytes']) return ['code' => 'too_large', 'error' => 'Response too large'];
            return $response;
        };
        return new BrandFetchService(new SafeHttpFetcher([], $resolver, $transport), $this->uploadDir);
    }

    private function response(string $body, string $type): array
    {
        return ['status' => 200, 'headers' => ['content-type' => $type], 'body' => $body, 'code' => null, 'error' => null];
    }

    private function png(int $width, int $height, array $rgb): string
    {
        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]); imagefill($image, 0, 0, $color);
        ob_start(); imagepng($image); $png = (string)ob_get_clean(); unset($image);
        return $png;
    }
}
