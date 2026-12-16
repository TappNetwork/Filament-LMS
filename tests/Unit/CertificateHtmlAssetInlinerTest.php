<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Illuminate\View\View;
use Tapp\FilamentLms\Http\Controllers\CertificateController;
use Tapp\FilamentLms\Services\CertificatePdf\CertificateAssetInlineException;
use Tapp\FilamentLms\Services\CertificatePdf\CertificateHtmlAssetInliner;
use Tapp\FilamentLms\Services\CertificatePdf\CloudflareCertificatePdfDriver;

function certificatePng(): string
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

    expect($png)->toBeString();

    return $png;
}

function writeCertificateAsset(string $relative, string $contents): string
{
    $directory = storage_path('app/public/'.dirname($relative));

    if (! is_dir($directory)) {
        mkdir($directory, 0777, true);
    }

    $path = storage_path('app/public/'.$relative);
    file_put_contents($path, $contents);

    return $path;
}

it('does not fetch a url() hidden in learner or course text', function () {
    Http::preventStrayRequests();

    $html = '<p>Jane url(http://169.254.169.254/latest/meta-data) completed url(http://[::1]/secret)</p>';

    expect(app(CertificateHtmlAssetInliner::class)->inline($html))->toBe($html);
});

it('refuses blocked certificate image hosts', function (string $url) {
    Http::preventStrayRequests();

    expect(fn () => app(CertificateHtmlAssetInliner::class)->inline('<img src="'.$url.'">'))
        ->toThrow(CertificateAssetInlineException::class, 'blocked host');
})->with([
    'ipv4 loopback' => 'http://127.0.0.1/latest/meta-data',
    'ipv4 decimal loopback' => 'http://2130706433/latest/meta-data',
    'ipv4 unspecified' => 'http://0.0.0.0/latest/meta-data',
    'ipv4 private 10' => 'http://10.1.2.3/a.png',
    'ipv4 private 172' => 'http://172.16.0.5/a.png',
    'ipv4 private 192' => 'http://192.168.0.5/a.png',
    'ipv4 link-local' => 'http://169.254.169.254/latest/meta-data',
    'ipv6 loopback' => 'http://[::1]/a.png',
    'ipv6 link-local' => 'http://[fe80::1]/a.png',
    'ipv6 unique local' => 'http://[fd00::1]/a.png',
    'ipv6 mapped link-local' => 'http://[::ffff:169.254.169.254]/a.png',
    'localhost' => 'http://localhost/a.png',
]);

it('refuses a hostname that resolves to a link-local address', function () {
    Http::fake();

    $inliner = new CertificateHtmlAssetInliner(fn (): array => ['169.254.169.254']);

    expect(fn () => $inliner->inline('<img src="http://metadata.example/latest/meta-data">'))
        ->toThrow(CertificateAssetInlineException::class, 'blocked host');

    Http::assertNothingSent();
});

it('refuses a private url inside a style attribute or style block', function (string $html) {
    Http::preventStrayRequests();

    expect(fn () => app(CertificateHtmlAssetInliner::class)->inline($html))
        ->toThrow(CertificateAssetInlineException::class, 'blocked host');
})->with([
    'style attribute' => '<div style="background-image: url(http://169.254.169.254/a.png)"></div>',
    'style block' => '<style>.certificate { background-image: url("http://[::1]/a.png"); }</style>',
]);

it('does not follow a redirect when inlining a certificate image', function () {
    Http::fake(function ($request) {
        if (str_contains($request->url(), '169.254.169.254')) {
            return Http::response('leaked', 200, ['Content-Type' => 'image/png']);
        }

        return Http::response('', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']);
    });

    $inliner = new CertificateHtmlAssetInliner(fn (): array => ['1.1.1.1']);

    expect(fn () => $inliner->inline('<img src="https://cdn.example.test/header.png">'))
        ->toThrow(CertificateAssetInlineException::class, 'redirect');

    Http::assertSentCount(1);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '169.254.169.254'));
});

it('fails the render when a certificate image is missing, unreadable, or not an image', function (string $html, string $reason) {
    Http::preventStrayRequests();

    expect(fn () => app(CertificateHtmlAssetInliner::class)->inline($html))
        ->toThrow(CertificateAssetInlineException::class, $reason);
})->with([
    'missing storage file' => ['<img src="/storage/certificate-inline/missing.png">', 'missing'],
    'file outside storage' => ['<img src="file:///etc/passwd">', 'unreadable'],
]);

it('fails the render when a remote certificate image is not an image', function () {
    Http::fake([
        'https://cdn.example.test/*' => Http::response('<html>challenge</html>', 200, ['Content-Type' => 'text/html']),
    ]);

    $inliner = new CertificateHtmlAssetInliner(fn (): array => ['1.1.1.1']);

    expect(fn () => $inliner->inline('<img src="https://cdn.example.test/challenge.png?X-Amz-Signature=secret">'))
        ->toThrow(CertificateAssetInlineException::class, 'not an image');
});

it('inlines an svg certificate image', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>';
    writeCertificateAsset('certificate-inline/mark.svg', $svg);

    $html = app(CertificateHtmlAssetInliner::class)->inline('<img src="/storage/certificate-inline/mark.svg">');

    expect($html)->toContain('data:image/svg+xml;base64,')
        ->and($html)->not->toContain('/storage/certificate-inline/mark.svg');
});

it('fails the render when a certificate image is over the per-image limit', function () {
    config(['filament-lms.certificates.pdf.inline.max_bytes' => 10]);
    writeCertificateAsset('certificate-inline/large.png', certificatePng());

    expect(fn () => app(CertificateHtmlAssetInliner::class)->inline('<img src="/storage/certificate-inline/large.png">'))
        ->toThrow(CertificateAssetInlineException::class, 'too large');
});

it('fails the render when inlined images pass the total size cap', function () {
    writeCertificateAsset('certificate-inline/one.png', certificatePng());

    $inliner = app(CertificateHtmlAssetInliner::class);
    $one = $inliner->inline('<img src="/storage/certificate-inline/one.png">');

    expect($one)->toContain('data:image/png;base64,');

    preg_match('/data:image\/png;base64,[A-Za-z0-9+\/=]+/', $one, $matches);
    config(['filament-lms.certificates.pdf.inline.max_total_bytes' => strlen($matches[0])]);

    expect(fn () => $inliner->inline(
        '<img src="/storage/certificate-inline/one.png"><img src="/storage/certificate-inline/one.png">'
    ))->toThrow(CertificateAssetInlineException::class, 'total size');
});

it('posts inlined certificate html to the cloudflare driver', function () {
    config([
        'app.url' => 'https://portal.example.test',
        'filament-lms.certificates.pdf.cloudflare.api_token' => 'test-token',
        'filament-lms.certificates.pdf.cloudflare.account_id' => 'acct-123',
    ]);

    writeCertificateAsset('sample/header.png', certificatePng());

    $view = Mockery::mock(View::class);
    $view->shouldReceive('render')->once()->andReturn(
        '<html><head></head><body><img src="/storage/sample/header.png" alt=""></body></html>'
    );

    $html = (new CertificateController)->htmlForPdf($view);

    Http::fake([
        'https://api.cloudflare.com/client/v4/accounts/acct-123/browser-rendering/pdf' => Http::response('%PDF-1.4 inlined', 200, [
            'Content-Type' => 'application/pdf',
        ]),
    ]);

    expect(app(CloudflareCertificatePdfDriver::class)->pdf($html))->toBe('%PDF-1.4 inlined');

    Http::assertSent(function ($request): bool {
        $body = $request->data()['html'] ?? '';

        return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acct-123/browser-rendering/pdf'
            && str_contains($body, 'data:image/png;base64,')
            && ! str_contains($body, '/storage/sample/header.png');
    });
});
