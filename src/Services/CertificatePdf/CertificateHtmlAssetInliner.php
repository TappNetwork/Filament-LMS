<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services\CertificatePdf;

use Closure;
use finfo;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Rewrites certificate images into data URIs before a headless PDF render.
 *
 * Only <img src>, style attributes, and <style> blocks are rewritten. Text
 * such as a learner or course name is left alone, even when it contains url().
 * Remote hosts that are private, loopback, or link-local are refused, and
 * redirects are not followed. An image that cannot be inlined fails the render.
 */
final class CertificateHtmlAssetInliner
{
    private int $inlinedBytes = 0;

    /**
     * @param  Closure(string): list<string>|null  $resolver
     */
    public function __construct(private ?Closure $resolver = null) {}

    public function inline(string $html): string
    {
        $this->inlinedBytes = 0;

        $html = preg_replace_callback(
            '/(<img\b[^>]*\bsrc\s*=\s*)([\'"])(.*?)\2/is',
            function (array $matches): string {
                return $matches[1].$matches[2].$this->inlineUrl($matches[3]).$matches[2];
            },
            $html,
        ) ?? $html;

        $html = preg_replace_callback(
            '/(<[^>]*\bstyle\s*=\s*)([\'"])(.*?)\2/is',
            function (array $matches): string {
                return $matches[1].$matches[2].$this->replaceCssUrls($matches[3]).$matches[2];
            },
            $html,
        ) ?? $html;

        return preg_replace_callback(
            '/(<style\b[^>]*>)(.*?)(<\/style>)/is',
            function (array $matches): string {
                return $matches[1].$this->replaceCssUrls($matches[2]).$matches[3];
            },
            $html,
        ) ?? $html;
    }

    private function replaceCssUrls(string $css): string
    {
        return preg_replace_callback(
            '/url\(\s*([\'"]?)(?!data:)([^)\'"]+)\1\s*\)/i',
            function (array $matches): string {
                $quote = $matches[1];
                $inlined = $this->inlineUrl($matches[2]);

                return 'url('.$quote.$inlined.$quote.')';
            },
            $css,
        ) ?? $css;
    }

    private function inlineUrl(string $url): string
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));

        if ($url === '' || str_starts_with($url, 'data:') || str_starts_with($url, '#')) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }

        $bytes = $this->bytesFor($url);
        $mime = $this->mime($bytes);

        if (! str_starts_with($mime, 'image/')) {
            $this->fail('not an image', $url);
        }

        $encoded = 'data:'.$mime.';base64,'.base64_encode($bytes);
        $next = $this->inlinedBytes + strlen($encoded);

        if ($next > $this->maxTotalBytes()) {
            $this->fail('total size', $url);
        }

        $this->inlinedBytes = $next;

        return $encoded;
    }

    private function bytesFor(string $url): string
    {
        if ($this->isBlockedUrl($url)) {
            $this->fail('blocked host', $url);
        }

        if ($this->isRemote($url)) {
            return $this->fetchRemote($url);
        }

        $sawCandidate = false;

        foreach ($this->localCandidates($url) as $path) {
            $sawCandidate = true;
            $bytes = $this->readLocal($path);

            if ($bytes !== null) {
                return $bytes;
            }
        }

        $this->fail($sawCandidate ? 'missing' : 'unreadable', $url);
    }

    /**
     * @return list<string>
     */
    private function localCandidates(string $url): array
    {
        if (str_starts_with(strtolower($url), 'file:')) {
            $path = parse_url($url, PHP_URL_PATH);

            return is_string($path) && $path !== '' ? [rawurldecode($path)] : [];
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return [];
        }

        $scheme = $parts['scheme'] ?? null;

        if (is_string($scheme) && ! in_array(strtolower($scheme), ['http', 'https'], true)) {
            return [];
        }

        if (is_string($scheme) && ! $this->isSameHost($url)) {
            return [];
        }

        $path = $parts['path'] ?? null;

        if (! is_string($path) || $path === '' || $path === '/') {
            return [];
        }

        $relative = ltrim(rawurldecode($path), '/');
        $candidates = [public_path($relative)];

        if (str_starts_with($relative, 'storage/')) {
            $candidates[] = storage_path('app/public/'.substr($relative, strlen('storage/')));
        }

        return $candidates;
    }

    private function readLocal(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        if (! is_readable($path)) {
            $this->fail('unreadable', $path);
        }

        $real = realpath($path);

        if ($real === false || ! $this->isAllowedPath($real)) {
            $this->fail('unreadable', $path);
        }

        $size = filesize($real);

        if ($size === false || $size < 1) {
            return null;
        }

        if ($size > $this->maxBytes()) {
            $this->fail('too large', $path);
        }

        $bytes = file_get_contents($real);

        if (! is_string($bytes) || $bytes === '') {
            $this->fail('unreadable', $path);
        }

        return $bytes;
    }

    private function isAllowedPath(string $real): bool
    {
        foreach ([public_path(), storage_path('app')] as $root) {
            $rootReal = realpath($root);

            if ($rootReal === false) {
                continue;
            }

            $prefix = rtrim($rootReal, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

            if ($real === $rootReal || str_starts_with($real, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isRemote(string $url): bool
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            return false;
        }

        return ! $this->isSameHost($url);
    }

    private function isSameHost(string $url): bool
    {
        $host = $this->hostOf($url);

        if ($host === null) {
            return false;
        }

        $known = [];
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($appHost) && $appHost !== '') {
            $known[] = strtolower(trim($appHost, '[]'));
        }

        if (app()->bound('request')) {
            $requestHost = request()->getHost();

            if ($requestHost !== '') {
                $known[] = strtolower($requestHost);
            }
        }

        return in_array($host, $known, true);
    }

    private function isBlockedUrl(string $url): bool
    {
        if (preg_match('#^https?://#i', $url) !== 1) {
            return false;
        }

        $host = $this->hostOf($url);

        if ($host === null) {
            return true;
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        $addresses = $this->addressesFor($host);

        if ($addresses === []) {
            return true;
        }

        foreach ($addresses as $address) {
            if ($this->isBlockedAddress($address)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function addressesFor(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        if (preg_match('/^\d+$/', $host) === 1) {
            $long = (int) $host;

            if ($long >= 0 && $long <= 4294967295) {
                return [long2ip($long)];
            }

            return [];
        }

        if ($this->resolver !== null) {
            return array_values(array_filter(
                ($this->resolver)($host),
                static fn (string $address): bool => $address !== '',
            ));
        }

        return $this->dnsAddresses($host);
    }

    /**
     * @return list<string>
     */
    private function dnsAddresses(string $host): array
    {
        $records = $this->dnsRecords($host);
        $addresses = [];

        foreach ($records as $record) {
            if (isset($record['ip']) && is_string($record['ip'])) {
                $addresses[] = $record['ip'];
            }

            if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                $addresses[] = $record['ipv6'];
            }
        }

        return $addresses;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dnsRecords(string $host): array
    {
        set_error_handler(static fn (): bool => true);

        try {
            $records = dns_get_record($host, DNS_A | DNS_AAAA);
        } finally {
            restore_error_handler();
        }

        if (! is_array($records)) {
            return [];
        }

        return $records;
    }

    private function isBlockedAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->isBlockedIpv4($ip);
        }

        $binary = inet_pton($ip);

        if ($binary === false || strlen($binary) !== 16) {
            return true;
        }

        if (substr($binary, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $mapped = inet_ntop(substr($binary, 12));

            return ! is_string($mapped) || $this->isBlockedIpv4($mapped);
        }

        if ($binary === inet_pton('::') || $binary === inet_pton('::1')) {
            return true;
        }

        $first = ord($binary[0]);
        $second = ord($binary[1]);

        // fe80::/10 link-local
        if ($first === 0xFE && ($second & 0xC0) === 0x80) {
            return true;
        }

        // fc00::/7 unique local
        return ($first & 0xFE) === 0xFC;
    }

    private function isBlockedIpv4(string $ip): bool
    {
        $address = sprintf('%u', ip2long($ip));

        foreach ([
            ['0.0.0.0', '0.255.255.255'],
            ['10.0.0.0', '10.255.255.255'],
            ['127.0.0.0', '127.255.255.255'],
            ['169.254.0.0', '169.254.255.255'],
            ['172.16.0.0', '172.31.255.255'],
            ['192.168.0.0', '192.168.255.255'],
        ] as [$start, $end]) {
            if ($address >= sprintf('%u', ip2long($start)) && $address <= sprintf('%u', ip2long($end))) {
                return true;
            }
        }

        return false;
    }

    private function fetchRemote(string $url): string
    {
        $seconds = $this->remoteTimeout();

        try {
            $response = Http::timeout($seconds)
                ->connectTimeout(min(3, $seconds))
                ->withoutRedirecting()
                ->accept('image/*')
                ->get($url);
        } catch (Throwable $exception) {
            throw new CertificateAssetInlineException(
                'Certificate image could not be inlined (remote failed): '.$this->safeUrl($url),
                previous: $exception,
            );
        }

        if ($response->redirect()) {
            $this->fail('redirect', $url);
        }

        if (! $response->successful()) {
            $this->fail('remote failed', $url);
        }

        $contentType = strtolower((string) $response->header('Content-Type'));

        if (str_contains($contentType, 'text/html')) {
            $this->fail('not an image', $url);
        }

        $body = $response->body();

        if ($body === '') {
            $this->fail('missing', $url);
        }

        if (strlen($body) > $this->maxBytes()) {
            $this->fail('too large', $url);
        }

        return $body;
    }

    private function mime(string $bytes): string
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

        if (! is_string($mime) || $mime === '') {
            return 'application/octet-stream';
        }

        if (in_array($mime, ['text/plain', 'text/xml', 'application/xml', 'text/html'], true) && str_starts_with(ltrim($bytes), '<svg')) {
            return 'image/svg+xml';
        }

        return $mime;
    }

    private function maxBytes(): int
    {
        $configured = config('filament-lms.certificates.pdf.inline.max_bytes', 5_000_000);

        return max(1, is_numeric($configured) ? (int) $configured : 5_000_000);
    }

    /**
     * Cap on the data-URI text embedded in the HTML. Cloudflare Browser
     * Rendering rejects request bodies over 50 MB; this stays well under that.
     */
    private function maxTotalBytes(): int
    {
        $configured = config('filament-lms.certificates.pdf.inline.max_total_bytes', 20_000_000);

        return max(1, is_numeric($configured) ? (int) $configured : 20_000_000);
    }

    private function remoteTimeout(): int
    {
        $configured = config('filament-lms.certificates.pdf.inline.remote_timeout', 5);

        return max(1, is_numeric($configured) ? (int) $configured : 5);
    }

    private function hostOf(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return null;
        }

        return strtolower(trim($host, '[]'));
    }

    private function safeUrl(string $url): string
    {
        $parts = parse_url($url);

        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            return $parts['scheme'].'://'.$parts['host'].($parts['path'] ?? '');
        }

        $stripped = strtok($url, '?');

        return is_string($stripped) ? $stripped : $url;
    }

    private function fail(string $reason, string $url): never
    {
        throw new CertificateAssetInlineException(
            'Certificate image could not be inlined ('.$reason.'): '.$this->safeUrl($url)
        );
    }
}
