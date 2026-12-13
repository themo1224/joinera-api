<?php

namespace App\Services;

use App\Exceptions\AiUnavailableException;
use App\Exceptions\CvMissingException;
use App\Exceptions\DocumentTooLargeForAiException;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Models\User;
use App\Services\Ai\AiReadiness;
use App\Services\Documents\IdentityMismatchGuard;
use App\Support\CvParseResult;
use App\Support\DateOfBirthPlausibility;
use App\Support\Documents\DocumentIngestionResult;
use App\Support\SanitizeProfileFreeText;

/**
 * CV-only PDF AI extraction (Claude/OpenAI via routed LlmClient).
 * Does not require passport or certificates — unlike AnalyzeApplicantDocumentsWithAi.
 */
class AnalyzeApplicantCvWithAi
{
    public function __construct(
        private readonly AnalyzeApplicantDocumentsWithAi $documentsAi,
        private readonly AiReadiness $aiReadiness,
        private readonly IdentityMismatchGuard $identityGuard,
    ) {
    }

    /**
     * @throws AiUnavailableException
     * @throws CvMissingException
     * @throws DocumentTooLargeForAiException
     * @throws DocumentsIncompleteException
     * @throws LlmRequestException
     */
    public function extract(User $user): CvParseResult
    {
        $this->aiReadiness->assertReady();

        $user->loadMissing('cvAsset');
        $cv = $user->cvAsset;
        if ($cv === null) {
            throw new CvMissingException('A CV must be uploaded before parsing.');
        }

        $analyzed = $this->documentsAi->analyzeSlot(
            applicantName: (string) $user->name,
            slotLabel: 'cv',
            disk: $cv->disk,
            path: $cv->path,
            mime: $cv->mime,
            originalName: $cv->original_name,
        );

        $fields = is_array($analyzed['fields'] ?? null) ? $analyzed['fields'] : [];
        $model = is_string($analyzed['model'] ?? null) ? $analyzed['model'] : null;

        $dateOfBirth = $this->stringField($fields, 'date_of_birth');
        $fieldFlags = [];
        $dobFlag = DateOfBirthPlausibility::evaluate($dateOfBirth);
        if ($dobFlag !== null) {
            $fieldFlags[] = [
                'field' => 'date_of_birth',
                'code' => $dobFlag,
                'value' => $dateOfBirth,
                'message' => DateOfBirthPlausibility::messageFor($dobFlag),
                'source' => 'cv',
            ];
            $dateOfBirth = null;
        }

        $suggestedName = $this->stringField($fields, 'suggested_name')
            ?? $this->stringField($fields, 'name');
        $detectedNames = $suggestedName !== null ? [$suggestedName] : [];
        $guard = $this->identityGuard->evaluate((string) $user->name, $detectedNames);
        $blocked = ! $guard['ok'];

        $freeText = SanitizeProfileFreeText::sanitizePair(
            $this->stringField($fields, 'about'),
            $this->stringField($fields, 'work_residence_note'),
        );

        $ingestion = new DocumentIngestionResult(
            preferredOccupation: $this->stringField($fields, 'preferred_occupation'),
            about: $freeText['about'],
            education: $this->stringField($fields, 'education'),
            desiredPath: $this->stringField($fields, 'desired_path'),
            educationEntries: $this->arrayField($fields, 'education_entries'),
            experiences: $this->arrayField($fields, 'experiences'),
            skills: $this->arrayField($fields, 'skills'),
            languages: $this->languageEntries($fields),
            drivingLicenses: $this->stringListField($fields, 'driving_licenses'),
            suggestedName: $suggestedName,
            dateOfBirth: $dateOfBirth,
            detectedNames: $detectedNames,
            identityGuard: $guard,
            autoApplyBlocked: $blocked,
            workResidenceNote: $freeText['work_residence_note'],
            meta: [
                'ai_status' => 'ran',
                'ai_model' => $model,
                'ai_slot_failures' => 0,
                'source' => match ((string) config('joinera.ai.driver')) {
                    'gemini' => 'gemini_pdf_cv_only',
                    'routed' => 'routed_pdf_cv_only',
                    default => 'openrouter_pdf_cv_only',
                },
                'cv_ai_parse' => true,
                'field_flags' => $fieldFlags,
                'slot_detections' => [
                    'cv' => $this->summarizeCvSlot($fields),
                ],
            ],
        );

        return CvParseResult::fromIngestion($ingestion);
    }

    /**
     * True when readiness passes without throwing. Used by ParseProfileCv to decide try/fallback.
     */
    public function isReady(): bool
    {
        return ($this->aiReadiness->check()['ready'] ?? false) === true;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function summarizeCvSlot(array $fields): array
    {
        $summary = [];
        foreach ([
            'suggested_name',
            'date_of_birth',
            'preferred_occupation',
            'about',
            'education',
            'desired_path',
            'work_residence_note',
        ] as $key) {
            $value = $this->stringField($fields, $key);
            if ($value !== null) {
                $summary[$key] = $value;
            }
        }
        foreach (['education_entries', 'experiences', 'skills', 'languages'] as $key) {
            $list = $key === 'languages'
                ? $this->languageEntries($fields)
                : $this->arrayField($fields, $key);
            if ($list !== []) {
                $summary[$key.'_count'] = count($list);
            }
        }
        $licenses = $this->stringListField($fields, 'driving_licenses');
        if ($licenses !== []) {
            $summary['driving_licenses_count'] = count($licenses);
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function stringField(array $fields, string $key): ?string
    {
        $value = $fields[$key] ?? null;
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array<string, mixed>>
     */
    private function arrayField(array $fields, string $key): array
    {
        $value = $fields[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<array{language: string, level: string}>
     */
    private function languageEntries(array $fields): array
    {
        $out = [];
        foreach ($this->arrayField($fields, 'languages') as $row) {
            if (! isset($row['language'], $row['level'])) {
                continue;
            }
            $language = trim((string) $row['language']);
            $level = trim((string) $row['level']);
            if ($language === '' || $level === '') {
                continue;
            }
            $out[] = ['language' => $language, 'level' => $level];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return list<string>
     */
    private function stringListField(array $fields, string $key): array
    {
        $value = $fields[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $out[] = trim($item);
            }
        }

        return $out;
    }
}
