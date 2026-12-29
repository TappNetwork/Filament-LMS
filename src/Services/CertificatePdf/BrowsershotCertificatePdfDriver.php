<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services\CertificatePdf;

use RuntimeException;
use Spatie\Browsershot\Browsershot;
use Tapp\FilamentLms\Contracts\CertificatePdfDriver;

/**
 * Optional local/dev driver. Requires Node, Puppeteer, and spatie/browsershot.
 * Do not use this as the production driver on Laravel Cloud.
 */
final class BrowsershotCertificatePdfDriver implements CertificatePdfDriver
{
    /**
     * Puppeteer lifecycle events. networkidle0 waits until every connection is
     * idle, which times out when a certificate image never finishes.
     *
     * @var list<string>
     */
    private const WAIT_UNTIL = ['load', 'domcontentloaded', 'networkidle0', 'networkidle2'];

    public function pdf(string $html): string
    {
        if (! class_exists(Browsershot::class)) {
            throw new RuntimeException(
                'Certificate PDF driver [browsershot] requires spatie/browsershot. '.
                'Install it or set FILAMENT_LMS_CERTIFICATE_PDF_DRIVER=cloudflare.'
            );
        }

        return $this->browsershot($html)->pdf();
    }

    public function browsershot(string $html): Browsershot
    {
        // Match filament-certificate-builder: Letter landscape with zero margins so a
        // full-bleed 11in×8.5in canvas does not spill footer content onto a blank page 2.
        // waitUntil load (not networkidle0) returns when the document finishes.
        // Assets are inlined first, so a slow or blocked image cannot hold the page open.
        $browsershot = Browsershot::html($html)
            ->noSandbox()
            ->format('Letter')
            ->margins(0, 0, 0, 0)
            ->landscape((bool) config('filament-lms.certificates.pdf.landscape', true))
            ->timeout($this->timeoutSeconds())
            ->setOption('waitUntil', $this->waitUntil());

        if ((bool) config('filament-lms.certificates.pdf.print_background', true)) {
            $browsershot->showBackground();
        }

        return $browsershot;
    }

    private function waitUntil(): string
    {
        $configured = config('filament-lms.certificates.pdf.browsershot.wait_until', 'load');
        $value = is_string($configured) ? strtolower(trim($configured)) : '';

        return in_array($value, self::WAIT_UNTIL, true) ? $value : 'load';
    }

    private function timeoutSeconds(): int
    {
        $timeout = config('filament-lms.certificates.pdf.browsershot.timeout', 30);
        $seconds = is_numeric($timeout) ? (int) $timeout : 30;

        return max(1, $seconds);
    }
}
