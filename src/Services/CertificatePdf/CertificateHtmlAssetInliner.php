<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services\CertificatePdf;

use finfo;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Rewrites certificate images into data URIs before a headless PDF render.
 *
 * Browsershot saves the HTML to a file:// document and blocks local file
 * access. Template media is a root-relative /storage URL or a remote URL, so
 * Chromium requests it over the network. waitUntil networkidle0 then sits
 * until that request (or a Cloudflare challenge in front of it) goes idle.
 */
final class CertificateHtmlAssetInliner
{
    private const MAX_BYTES = 5_000_000;

    private const TRANSPARENT_GIF = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

    public function inline(string $html): string
    {
        $html = preg_replace_callback(
            '/(<img\b[^>]*\bsrc\s*=\s*)([\'"])(.*?)\2/is',
            function (array $matches): string {
                $inlined = $this->inlineUrl($matches[3], true);

                return $matches[1].$matches[2].$inlined.$matches[2];
            },
            $html,
        ) ?? $html;

        return preg_replace_callback(
            '/url\(\s*([\'"]?)(?!data:)([^)\'"]+)\1\s*\)/i',
            function (array $matches): string {
                $inlined = $this->inlineUrl($matches[2], false);

                if ($inlined === 'none') {
                    return 'none';
                }

                $quote = $matches[1];

                return 'url('.$quote.$inlined.$quote.')';
            },
            $html,
        ) ?? $html;
    }

    private function inlineUrl(string $url, bool $imageTag): string
    {
        $placeholder = $imageTag ? self::TRANSPARENT_GIF : 'none';
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5));

        if ($url === '' || str_starts_with($url, 'data:')) {
            return $url === '' ? $placeholder : $url;
        }

        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }

        try {
            $bytes = $this->bytesFor($url);
        } catch (Throwable $exception) {
            $this->warn($url, $exception::class);

            return $placeholder;
        }

        if ($bytes === null) {
            $this->warn($url, 'asset could not be read');

            return $placeholder;
        }

        $mime = $this->mime($bytes);

        if (! str_starts_with($mime, 'image/')) {
            $this->warn($url, 'asset is not an image');

            return $placeholder;
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }

    private function bytesFor(string $url): ?string
    {
        foreach ($this->localCandidates($url) as $path) {
            $bytes = $this->readLocal($path);

            if ($bytes !== null) {
                return $bytes;
            }
        }

        if (preg_match('#^https?://#i', $url) !== 1 || $this->isSameHost($url)) {
            return null;
        }

        return $this->fetchRemote($url);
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
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $real = realpath($path);

        if ($real === false || ! $this->isAllowedPath($real)) {
            return null;
        }

        $size = filesize($real);

        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            return null;
        }

        $bytes = file_get_contents($real);

        return is_string($bytes) && $bytes !== '' ? $bytes : null;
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

    private function isSameHost(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return false;
        }

        $host = strtolower($host);
        $known = [];
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($appHost) && $appHost !== '') {
            $known[] = strtolower($appHost);
        }

        if (app()->bound('request')) {
            $requestHost = request()->getHost();

            if ($requestHost !== '') {
                $known[] = strtolower($requestHost);
            }
        }

        return in_array($host, $known, true);
    }

    private function fetchRemote(string $url): ?string
    {
        $timeout = config('filament-lms.certificates.pdf.browsershot.inline_remote_timeout', 5);
        $seconds = max(1, is_numeric($timeout) ? (int) $timeout : 5);

        $response = Http::timeout($seconds)
            ->connectTimeout(min(3, $seconds))
            ->accept('image/*')
            ->get($url);

        if (! $response->successful()) {
            return null;
        }

        $contentType = strtolower((string) $response->header('Content-Type'));

        if (str_contains($contentType, 'text/html')) {
            return null;
        }

        $body = $response->body();

        if ($body === '' || strlen($body) > self::MAX_BYTES) {
            return null;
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

    private function warn(string $url, string $reason): void
    {
        $parts = parse_url($url);
        $safe = $url;

        if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
            $safe = $parts['scheme'].'://'.$parts['host'].($parts['path'] ?? '');
        } else {
            $stripped = strtok($url, '?');
            $safe = is_string($stripped) ? $stripped : $url;
        }

        Log::warning('Certificate PDF left out an asset that could not be inlined.', [
            'url' => $safe,
            'reason' => $reason,
        ]);
    }
}
