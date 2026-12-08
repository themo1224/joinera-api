<?php

namespace App\Services\Documents;

/**
 * Best-effort page rasterization for local OCR / OpenAI PDF fallback. Uses Imagick when available.
 */
class PdfPageImageRenderer
{
    public function isAvailable(): bool
    {
        return extension_loaded('imagick') && class_exists(\Imagick::class);
    }

    /**
     * Render 1-based page to PNG. Returns absolute path or null.
     */
    public function renderPage(string $absolutePdfPath, int $pageNumber, string $destinationPng): ?string
    {
        if (! $this->isAvailable() || ! is_file($absolutePdfPath) || $pageNumber < 1) {
            return null;
        }

        try {
            $imagick = new \Imagick;
            $imagick->setResolution(150, 150);
            $imagick->readImage($absolutePdfPath.'['.($pageNumber - 1).']');
            $imagick->setImageFormat('png');
            $imagick->writeImage($destinationPng);
            $imagick->clear();
            $imagick->destroy();
        } catch (\Throwable) {
            return null;
        }

        return is_file($destinationPng) ? $destinationPng : null;
    }

    /**
     * Rasterize the first N pages of a PDF into PNG data-URIs for multimodal chat APIs.
     *
     * @return list<string> data:image/png;base64,... URIs (empty when unavailable / failure)
     */
    public function renderPdfBytesToPngDataUris(string $pdfBytes, int $maxPages = 4): array
    {
        if (! $this->isAvailable() || $pdfBytes === '' || $maxPages < 1) {
            return [];
        }

        $tmpPdf = tempnam(sys_get_temp_dir(), 'joinera-pdf-');
        if ($tmpPdf === false) {
            return [];
        }
        $pdfPath = $tmpPdf.'.pdf';
        @unlink($tmpPdf);

        $written = @file_put_contents($pdfPath, $pdfBytes);
        if ($written === false) {
            return [];
        }

        try {
            $pageCount = $this->pageCount($pdfPath);
            if ($pageCount === null || $pageCount < 1) {
                return [];
            }

            $limit = min($pageCount, $maxPages);
            $uris = [];
            for ($page = 1; $page <= $limit; $page++) {
                $tmpPng = tempnam(sys_get_temp_dir(), 'joinera-png-');
                if ($tmpPng === false) {
                    continue;
                }
                $pngPath = $tmpPng.'.png';
                @unlink($tmpPng);

                $rendered = $this->renderPage($pdfPath, $page, $pngPath);
                if ($rendered === null) {
                    @unlink($pngPath);
                    continue;
                }

                $pngBytes = @file_get_contents($rendered);
                @unlink($pngPath);
                if (! is_string($pngBytes) || $pngBytes === '') {
                    continue;
                }

                $uris[] = 'data:image/png;base64,'.base64_encode($pngBytes);
            }

            return $uris;
        } finally {
            @unlink($pdfPath);
        }
    }

    public function pageCount(string $absolutePdfPath): ?int
    {
        if (! $this->isAvailable() || ! is_file($absolutePdfPath)) {
            return null;
        }

        try {
            $imagick = new \Imagick;
            $imagick->setResolution(72, 72);
            $imagick->readImage($absolutePdfPath);
            $count = $imagick->getNumberImages();
            $imagick->clear();
            $imagick->destroy();

            return $count > 0 ? $count : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
