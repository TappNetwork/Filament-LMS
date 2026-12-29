<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Services\CertificatePdf;

use RuntimeException;

/**
 * A certificate image could not be embedded in the PDF HTML.
 * The download controller reports this and shows the learner a generic error.
 */
final class CertificateAssetInlineException extends RuntimeException {}
