<?php

declare(strict_types=1);

namespace GouveaTech\Testing\Http;

use GouveaTech\Testing\Exception\InvalidTestConfigurationException;

/**
 * An uploaded file built in memory from synthetic content. Nothing is read from the file system, so a test cannot
 * accidentally upload a real document. The client turns it into a PSR-7 UploadedFileInterface.
 */
final class SyntheticUpload
{
    private function __construct(
        public readonly string $content,
        public readonly ?string $clientFilename,
        public readonly ?string $clientMediaType,
        public readonly int $error,
    ) {
    }

    public static function fromString(string $content, ?string $clientFilename = null, ?string $clientMediaType = null): self
    {
        return new self($content, $clientFilename, $clientMediaType, UPLOAD_ERR_OK);
    }

    /** A synthetic image header followed by deterministic filler, for type-sniffing code paths. */
    public static function fakeImage(string $clientFilename = 'synthetic.png', int $bytes = 128): self
    {
        if ($bytes < 8) {
            throw new InvalidTestConfigurationException('A synthetic PNG needs at least 8 bytes.');
        }

        return new self("\x89PNG\r\n\x1a\n" . str_repeat("\0", $bytes - 8), $clientFilename, 'image/png', UPLOAD_ERR_OK);
    }

    /** An upload that failed in transport (UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_PARTIAL, ...). */
    public static function failed(int $error, ?string $clientFilename = null): self
    {
        if ($error === UPLOAD_ERR_OK || $error < 0 || $error > 8) {
            throw new InvalidTestConfigurationException('A failed upload needs one of the UPLOAD_ERR_* error codes.');
        }

        return new self('', $clientFilename, null, $error);
    }
}
