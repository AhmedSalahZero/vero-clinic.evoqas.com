<?php

namespace App\Support;

/**
 * What an uploaded file really IS, not just what it is called.
 *
 * Laravel's `mimes:pdf` accepts a file whose NAME ends in .pdf even when its CONTENT is something else (a program, a web page).
 * `mimetypes:` looks at the content. Every upload uses both, so a renamed file is refused.
 */
final class UploadRules
{
    /** PDF and pictures (receipts, scans, lab and imaging files, adjustment attachments). */
    public const PDF_IMAGES = 'application/pdf,image/jpeg,image/png,image/webp';

    /** PDF, pictures and Word files (patient and employee documents). Older systems report a Word file as a zip or an OLE container, so those are listed too. */
    public const DOCUMENTS = 'application/pdf,image/jpeg,image/png,image/webp,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/zip,application/x-ole-storage,application/CDFV2';

    public static function pdfImages(): string
    {
        return 'mimetypes:'.self::PDF_IMAGES;
    }

    public static function documents(): string
    {
        return 'mimetypes:'.self::DOCUMENTS;
    }
}
