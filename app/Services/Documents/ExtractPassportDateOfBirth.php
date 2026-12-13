<?php

namespace App\Services\Documents;

use App\Contracts\DocumentOcrClient;
use App\Enums\PageTextKind;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\DocumentTooLargeForAiException;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Ai\AiReadiness;
use App\Services\AnalyzeApplicantDocumentsWithAi;
use App\Services\Documents\Parsers\EducationCertParser;
use App\Services\Documents\Parsers\PassportMrzParser;
use App\Support\DateOfBirthPlausibility;
use App\Support\Documents\LetterSpacingNormalizer;
use App\Support\Documents\PassportDobExtraction;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Extract DOB from a passport asset: MRZ preferred, then heuristic/LLM passport text.
 * Never invents a birthday.
 */
class ExtractPassportDateOfBirth
{
    public function __construct(
        private readonly PdfPageTextExtractor $extractor,
        private readonly PageTriage $triage,
        private readonly LetterSpacingNormalizer $normalizer,
        private readonly PassportMrzParser $mrzParser,
        private readonly EducationCertParser $educationCertParser,
        private readonly DocumentOcrClient $ocr,
        private readonly PdfPageImageRenderer $pageRenderer,
        private readonly AiReadiness $aiReadiness,
    ) {
    }

    /**
     * Build extraction from an already-merged analyze result (MRZ / passport LLM / weaker).
     *
     * @param  array{code?: string, value?: ?string, message?: string, source?: ?string}|null  $flag
     * @param  array<string, mixed>  $mrz
     */
    public function fromKnown(
        ?string $dateOfBirth,
        ?string $source,
        array $mrz = [],
        ?array $flag = null,
    ): PassportDobExtraction {
        if ($flag !== null && isset($flag['code']) && is_string($flag['code'])) {
            return new PassportDobExtraction(
                source: $source ?? (isset($flag['source']) && is_string($flag['source']) ? $flag['source'] : null),
                flag: [
                    'code' => $flag['code'],
                    'value' => isset($flag['value']) && is_string($flag['value']) ? $flag['value'] : null,
                    'message' => isset($flag['message']) && is_string($flag['message'])
                        ? $flag['message']
                        : DateOfBirthPlausibility::messageFor($flag['code']),
                    'source' => isset($flag['source']) && is_string($flag['source']) ? $flag['source'] : $source,
                ],
                mrz: $mrz,
            );
        }

        return $this->finalize($dateOfBirth, $source, $mrz);
    }

    /**
     * @param  bool  $withLlm  When true and MRZ/heuristic miss, run passport-slot LLM
     */
    public function fromAsset(
        ProfileDocumentAsset $asset,
        string $applicantName = '',
        bool $withLlm = false,
    ): PassportDobExtraction {
        $text = $this->readPassportText($asset);
        $extraction = $this->fromText($text);

        if ($extraction->hasValidDob() || ! $withLlm) {
            return $extraction;
        }

        return $this->withPassportLlm($asset, $applicantName, $extraction);
    }

    public function fromUserPassport(User $user, bool $withLlm = false): PassportDobExtraction
    {
        $user->loadMissing('profileDocumentAssets');
        $passport = $user->profileDocumentAssets->first(
            static function (ProfileDocumentAsset $asset): bool {
                $kind = $asset->kind;

                return ($kind instanceof \App\Enums\DocumentAssetKind
                    ? $kind->value
                    : (string) $kind) === 'passport';
            }
        );

        if ($passport === null) {
            return new PassportDobExtraction(
                flag: [
                    'code' => 'passport_missing',
                    'value' => null,
                    'message' => 'No passport document on file.',
                    'source' => null,
                ],
            );
        }

        return $this->fromAsset($passport, (string) $user->name, $withLlm);
    }

    public function fromText(string $text): PassportDobExtraction
    {
        $normalized = $this->normalizer->normalize($text);
        $chunks = trim($text) !== '' ? [$text, $normalized] : [];

        $mrz = $this->mrzParser->parseFromText(implode("\n", $chunks));
        if (is_array($mrz) && ! empty($mrz['date_of_birth']) && is_string($mrz['date_of_birth'])) {
            return $this->finalize($mrz['date_of_birth'], PassportDobExtraction::SOURCE_MRZ, $mrz);
        }

        // DE passport translation / visual DOB lines (same as DocumentIngestionPipeline fallback).
        if ($normalized !== '') {
            $eduLike = $this->educationCertParser->parse($normalized);
            if (! empty($eduLike['date_of_birth']) && is_string($eduLike['date_of_birth'])) {
                return $this->finalize(
                    $eduLike['date_of_birth'],
                    PassportDobExtraction::SOURCE_PASSPORT,
                    is_array($mrz) ? $mrz : [],
                );
            }
        }

        return $this->finalize(null, null, is_array($mrz) ? $mrz : []);
    }

    /**
     * @param  array<string, mixed>  $mrz
     */
    private function finalize(?string $dateOfBirth, ?string $source, array $mrz = []): PassportDobExtraction
    {
        $dob = is_string($dateOfBirth) ? trim($dateOfBirth) : null;
        if ($dob === '') {
            $dob = null;
        }

        if ($dob === null) {
            return new PassportDobExtraction(
                source: $source,
                flag: [
                    'code' => 'unreadable',
                    'value' => null,
                    'message' => 'Passport date of birth could not be read.',
                    'source' => $source,
                ],
                mrz: $mrz,
            );
        }

        $code = DateOfBirthPlausibility::evaluate($dob);
        if ($code !== null) {
            return new PassportDobExtraction(
                source: $source,
                flag: [
                    'code' => $code,
                    'value' => $dob,
                    'message' => DateOfBirthPlausibility::messageFor($code),
                    'source' => $source,
                ],
                mrz: $mrz,
            );
        }

        return new PassportDobExtraction(
            dateOfBirth: $dob,
            source: $source,
            mrz: $mrz,
        );
    }

    private function readPassportText(ProfileDocumentAsset $asset): string
    {
        if (! Storage::disk($asset->disk)->exists($asset->path)) {
            return '';
        }

        $absolute = Storage::disk($asset->disk)->path($asset->path);
        $mime = (string) ($asset->mime ?? '');
        $isPdf = str_contains($mime, 'pdf') || str_ends_with(strtolower($asset->path), '.pdf');

        if (! $isPdf) {
            if (! $this->ocr->isAvailable()) {
                return '';
            }

            return $this->ocr->recognizeFile($absolute, ['deu', 'eng']);
        }

        try {
            $pageTexts = $this->extractor->extractPageTexts($absolute);
        } catch (Throwable) {
            $pageTexts = [''];
        }

        $parts = [];
        foreach ($pageTexts as $index => $raw) {
            $kind = $this->triage->classify($raw);
            $needsOcr = in_array($kind, [PageTextKind::Scan, PageTextKind::Empty, PageTextKind::Hybrid], true)
                || $this->triage->looksLikeGarbledExtract($raw);

            $text = $raw;
            if ($needsOcr && $this->ocr->isAvailable() && $this->pageRenderer->isAvailable()) {
                $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'joinera-passport-ocr-'.uniqid('', true).'.png';
                $rendered = $this->pageRenderer->renderPage($absolute, $index + 1, $tmp);
                if ($rendered !== null) {
                    $ocrText = $this->ocr->recognizeFile($rendered, ['deu', 'eng']);
                    @unlink($rendered);
                    if ($ocrText !== '') {
                        $text = $ocrText;
                    }
                }
            }

            // Force-treat all pages as passport text (kind is known).
            if (trim($text) !== '') {
                $parts[] = $text;
            }
        }

        return implode("\n\n", $parts);
    }

    private function withPassportLlm(
        ProfileDocumentAsset $asset,
        string $applicantName,
        PassportDobExtraction $prior,
    ): PassportDobExtraction {
        try {
            $this->aiReadiness->assertReady();
        } catch (AiUnavailableException) {
            return $prior;
        }

        try {
            $documentsAi = app(AnalyzeApplicantDocumentsWithAi::class);
            $part = $documentsAi->analyzeSlot(
                $applicantName !== '' ? $applicantName : 'Applicant',
                'passport',
                $asset->disk,
                $asset->path,
                $asset->mime,
                $asset->original_name,
            );
            $fields = is_array($part['fields'] ?? null) ? $part['fields'] : [];
            $mrzApplied = $this->applyMrzToFields($fields);
            $dob = null;
            $source = null;
            $mrz = $mrzApplied['mrz'];

            if (($mrzApplied['dob_from_mrz'] ?? false) === true
                && ! empty($mrz['date_of_birth'])
                && is_string($mrz['date_of_birth'])) {
                $dob = $mrz['date_of_birth'];
                $source = PassportDobExtraction::SOURCE_MRZ;
            } elseif (! empty($mrzApplied['fields']['date_of_birth'])
                && is_string($mrzApplied['fields']['date_of_birth'])) {
                $dob = trim($mrzApplied['fields']['date_of_birth']);
                $source = PassportDobExtraction::SOURCE_PASSPORT;
            }

            return $this->finalize($dob, $source, $mrz !== [] ? $mrz : $prior->mrz);
        } catch (DocumentTooLargeForAiException|DocumentsIncompleteException|LlmRequestException|Throwable) {
            return $prior;
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{fields: array<string, mixed>, mrz: array<string, mixed>, dob_from_mrz: bool}
     */
    private function applyMrzToFields(array $fields): array
    {
        $chunks = [];
        $mrzText = isset($fields['mrz_text']) && is_string($fields['mrz_text'])
            ? trim($fields['mrz_text'])
            : '';
        if ($mrzText !== '') {
            $chunks[] = $mrzText;
        }
        foreach ($fields as $value) {
            if (is_string($value) && trim($value) !== '') {
                $chunks[] = $value;
            }
        }

        $mrz = $this->mrzParser->parseFromText(implode("\n", $chunks));
        if ($mrz === null) {
            return ['fields' => $fields, 'mrz' => [], 'dob_from_mrz' => false];
        }

        $dobFromMrz = false;
        if (! empty($mrz['date_of_birth']) && is_string($mrz['date_of_birth'])) {
            $fields['date_of_birth'] = $mrz['date_of_birth'];
            $dobFromMrz = true;
        }
        if (! empty($mrz['full_name']) && is_string($mrz['full_name'])) {
            $fields['suggested_name'] = $mrz['full_name'];
        }

        return ['fields' => $fields, 'mrz' => $mrz, 'dob_from_mrz' => $dobFromMrz];
    }
}
