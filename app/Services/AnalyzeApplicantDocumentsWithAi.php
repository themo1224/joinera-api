<?php

namespace App\Services;

use App\Contracts\LlmClient;
use App\Enums\DocumentAssetKind;
use App\Enums\ParseStatus;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\DocumentTooLargeForAiException;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Models\Profile;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Ai\AiReadiness;
use App\Services\Documents\ApplyPassportDateOfBirth;
use App\Services\Documents\ExtractPassportDateOfBirth;
use App\Services\Documents\IdentityMismatchGuard;
use App\Services\Documents\Parsers\PassportMrzParser;
use App\Support\AiTask;
use App\Support\CvParseResult;
use App\Support\DateOfBirthPlausibility;
use App\Support\Documents\DocumentIngestionResult;
use App\Support\Documents\PassportDobExtraction;
use App\Support\MergeProfileStructuredLists;
use App\Support\SanitizeProfileFreeText;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AnalyzeApplicantDocumentsWithAi
{
    private const MAX_BYTES_PER_FILE = 8 * 1024 * 1024;

    /** Identity keys where passport (and MRZ) must beat earlier slots such as CV. */
    private const IDENTITY_KEYS = ['suggested_name', 'name', 'date_of_birth'];

    public function __construct(
        private readonly LlmClient $llm,
        private readonly IdentityMismatchGuard $identityGuard,
        private readonly AiReadiness $aiReadiness,
        private readonly PassportMrzParser $mrzParser = new PassportMrzParser,
        private readonly ?ExtractPassportDateOfBirth $extractPassportDateOfBirth = null,
        private readonly ?ApplyPassportDateOfBirth $applyPassportDateOfBirth = null,
    ) {
    }

    private function passportDobExtractor(): ExtractPassportDateOfBirth
    {
        return $this->extractPassportDateOfBirth ?? app(ExtractPassportDateOfBirth::class);
    }

    private function passportDobApplier(): ApplyPassportDateOfBirth
    {
        return $this->applyPassportDateOfBirth ?? app(ApplyPassportDateOfBirth::class);
    }

    /**
     * @return array{profile: Profile, result: CvParseResult, ingestion: DocumentIngestionResult}
     *
     * @throws AiUnavailableException
     * @throws DocumentsIncompleteException
     * @throws DocumentTooLargeForAiException
     * @throws LlmRequestException
     */
    public function handle(User $user): array
    {
        // Block before any PDF bytes are loaded or sent to the provider.
        $this->aiReadiness->assertReady();

        $user->loadMissing(['cvAsset', 'profileDocumentAssets']);

        $cv = $user->cvAsset;
        $docs = $user->profileDocumentAssets->keyBy(
            static fn (ProfileDocumentAsset $asset): string => $asset->kind instanceof DocumentAssetKind
                ? $asset->kind->value
                : (string) $asset->kind
        );

        $passport = $docs->get(DocumentAssetKind::Passport->value);
        $language = $docs->get(DocumentAssetKind::LanguageCert->value);
        $education = $docs->get(DocumentAssetKind::EducationCert->value);

        if ($cv === null || $passport === null || $language === null || $education === null) {
            throw new DocumentsIncompleteException(
                'Upload CV, passport, language certificate, and education certificate before AI analyze.'
            );
        }

        // Passport last so identity merge can overwrite CV hallucinations.
        $slots = [
            ['label' => 'cv', 'disk' => $cv->disk, 'path' => $cv->path, 'mime' => $cv->mime, 'name' => $cv->original_name],
            ['label' => 'language_cert', 'disk' => $language->disk, 'path' => $language->path, 'mime' => $language->mime, 'name' => $language->original_name],
            ['label' => 'education_cert', 'disk' => $education->disk, 'path' => $education->path, 'mime' => $education->mime, 'name' => $education->original_name],
            ['label' => 'passport', 'disk' => $passport->disk, 'path' => $passport->path, 'mime' => $passport->mime, 'name' => $passport->original_name],
        ];

        $analyzed = $this->analyzeAllSlots($slots, (string) $user->name);

        /** @var array<string, array<string, mixed>> $slotFields */
        $slotFields = $analyzed['slotFields'];
        $models = $analyzed['models'];
        $failures = $analyzed['failures'];
        $lastFailure = $analyzed['lastFailure'];
        $passportMrz = $analyzed['passportMrz'];
        $dobSource = $analyzed['dobSource'];

        if ($slotFields === [] && $failures > 0) {
            $detail = $lastFailure?->getMessage() ?: 'unknown AI error';
            throw new LlmRequestException(
                'AI could not analyze the documents: '.$detail,
                $lastFailure?->getCode() ?: null,
                $lastFailure,
            );
        }

        $merged = [];
        foreach (['cv', 'language_cert', 'education_cert', 'passport'] as $label) {
            if (! isset($slotFields[$label])) {
                continue;
            }
            $merged = $this->mergeFields($merged, $slotFields[$label], $label);
            if ($label === 'passport' && $this->stringField($slotFields[$label], 'date_of_birth') !== null && $dobSource === null) {
                $dobSource = 'passport';
            }
        }

        if ($dobSource === null && $this->stringField($merged, 'date_of_birth') !== null) {
            $dobSource = $this->inferDobSource($slotFields);
        }

        $fieldFlags = [];
        $dateOfBirth = $this->stringField($merged, 'date_of_birth');
        $dobFlag = DateOfBirthPlausibility::evaluate($dateOfBirth);
        if ($dobFlag !== null) {
            $fieldFlags[] = [
                'field' => 'date_of_birth',
                'code' => $dobFlag,
                'value' => $dateOfBirth,
                'message' => DateOfBirthPlausibility::messageFor($dobFlag),
                'source' => $dobSource,
            ];
            unset($merged['date_of_birth']);
            $dateOfBirth = null;
            $dobSource = null;
        }

        $suggestedName = $this->stringField($merged, 'suggested_name')
            ?? $this->stringField($merged, 'name');
        $detectedNames = $suggestedName !== null ? [$suggestedName] : [];
        if (! empty($passportMrz['full_name']) && is_string($passportMrz['full_name'])) {
            $detectedNames[] = $passportMrz['full_name'];
        }

        $guard = $this->identityGuard->evaluate((string) $user->name, $detectedNames);
        $blocked = ! $guard['ok'];

        $slotDetections = $this->summarizeSlotDetections($slotFields);
        $freeText = SanitizeProfileFreeText::sanitizePair(
            $this->stringField($merged, 'about'),
            $this->stringField($merged, 'work_residence_note'),
        );

        $ingestion = new DocumentIngestionResult(
            preferredOccupation: $this->stringField($merged, 'preferred_occupation'),
            about: $freeText['about'],
            education: $this->stringField($merged, 'education'),
            desiredPath: $this->stringField($merged, 'desired_path'),
            educationEntries: $this->arrayField($merged, 'education_entries'),
            experiences: $this->arrayField($merged, 'experiences'),
            skills: $this->arrayField($merged, 'skills'),
            languages: $this->languageEntries($merged),
            drivingLicenses: $this->stringListField($merged, 'driving_licenses'),
            suggestedName: $suggestedName,
            dateOfBirth: $dateOfBirth,
            detectedNames: array_values(array_unique($detectedNames)),
            identityGuard: $guard,
            passport: $passportMrz,
            autoApplyBlocked: $blocked,
            meta: [
                'ai_status' => 'ran',
                'ai_model' => $models[0] ?? null,
                'ai_slot_failures' => $failures,
                'source' => match ((string) config('joinera.ai.driver')) {
                    'gemini' => 'gemini_pdf_per_slot',
                    'routed' => 'routed_pdf_per_slot',
                    default => 'openrouter_pdf_per_slot',
                },
                'parallel_slots' => $analyzed['parallel'],
                'dob_source' => $dobSource,
                'slot_detections' => $slotDetections,
                'field_flags' => $fieldFlags,
            ],
            workResidenceNote: $freeText['work_residence_note'],
        );

        $result = CvParseResult::fromIngestion($ingestion);
        $profile = $user->ensureProfile();
        $this->applyResult($user, $profile, $result);

        if (! $result->autoApplyBlocked) {
            $dobFlag = null;
            foreach ($fieldFlags as $row) {
                if (($row['field'] ?? null) === 'date_of_birth' && is_array($row)) {
                    $dobFlag = $row;
                    break;
                }
            }
            // Only touch DOB provenance when analyze produced a DOB, a flag, or a passport/MRZ source.
            if ($dateOfBirth !== null || $dobFlag !== null
                || PassportDobExtraction::isTrustedPassportSource($dobSource)) {
                $extraction = $this->passportDobExtractor()->fromKnown(
                    $dateOfBirth,
                    $dobSource,
                    is_array($passportMrz) ? $passportMrz : [],
                    $dobFlag,
                );
                $this->passportDobApplier()->apply($profile, $extraction, upgradeWeaker: true, save: false);
            }
        }

        $profile->parse_status = ParseStatus::Parsed;
        $profile->save();
        $user->save();

        return [
            'profile' => $profile->fresh() ?? $profile,
            'result' => $result,
            'ingestion' => $ingestion,
        ];
    }

    /**
     * Public entry for Concurrency child processes (resolves this service from the container).
     *
     * @return array{fields: array<string, mixed>, model: string}
     *
     * @throws DocumentTooLargeForAiException
     * @throws DocumentsIncompleteException
     * @throws LlmRequestException
     */
    public function analyzeSlot(
        string $applicantName,
        string $slotLabel,
        string $disk,
        string $path,
        ?string $mime,
        ?string $originalName,
    ): array {
        return $this->analyzeOneSlot(
            applicantName: $applicantName,
            slotLabel: $slotLabel,
            disk: $disk,
            path: $path,
            mime: $mime,
            originalName: $originalName,
        );
    }

    /**
     * @param  list<array{label: string, disk: string, path: string, mime: ?string, name: ?string}>  $slots
     * @return array{
     *   slotFields: array<string, array<string, mixed>>,
     *   models: list<string>,
     *   failures: int,
     *   lastFailure: ?LlmRequestException,
     *   passportMrz: array<string, mixed>,
     *   dobSource: ?string,
     *   parallel: bool
     * }
     */
    private function analyzeAllSlots(array $slots, string $applicantName): array
    {
        if ($this->shouldAnalyzeSequentially()) {
            return $this->analyzeSlotsSequentially($slots, $applicantName);
        }

        return $this->analyzeSlotsInParallel($slots, $applicantName);
    }

    private function shouldAnalyzeSequentially(): bool
    {
        if ((string) config('joinera.ai.driver') === 'gemini') {
            return true;
        }

        if (! (bool) config('joinera.ai.analyze_documents.parallel', true)) {
            return true;
        }

        // Child processes re-resolve LlmClient from the container; keep sequential for test doubles.
        if (app()->runningUnitTests()) {
            return true;
        }

        return false;
    }

    /**
     * @param  list<array{label: string, disk: string, path: string, mime: ?string, name: ?string}>  $slots
     * @return array{
     *   slotFields: array<string, array<string, mixed>>,
     *   models: list<string>,
     *   failures: int,
     *   lastFailure: ?LlmRequestException,
     *   passportMrz: array<string, mixed>,
     *   dobSource: ?string,
     *   parallel: bool
     * }
     */
    private function analyzeSlotsSequentially(array $slots, string $applicantName): array
    {
        $slotFields = [];
        $models = [];
        $failures = 0;
        $lastFailure = null;
        $passportMrz = [];
        $dobSource = null;
        $slotIndex = 0;

        foreach ($slots as $slot) {
            if ($slotIndex > 0 && (string) config('joinera.ai.driver') === 'gemini') {
                // Free Gemini RPM is tiny (often 5–15/min). Space PDF calls so one analyze doesn't 403.
                sleep(5);
            }
            $slotIndex++;

            try {
                $part = $this->analyzeOneSlot(
                    applicantName: $applicantName,
                    slotLabel: $slot['label'],
                    disk: $slot['disk'],
                    path: $slot['path'],
                    mime: $slot['mime'],
                    originalName: $slot['name'],
                );
                $processed = $this->postProcessSlotFields($slot['label'], $part['fields']);
                $slotFields[$slot['label']] = $processed['fields'];
                $models[] = $part['model'];
                if ($processed['passportMrz'] !== []) {
                    $passportMrz = $processed['passportMrz'];
                }
                if ($processed['dobFromMrz']) {
                    $dobSource = 'mrz';
                }
            } catch (LlmRequestException $e) {
                $failures++;
                $lastFailure = $e;
            }
        }

        return [
            'slotFields' => $slotFields,
            'models' => $models,
            'failures' => $failures,
            'lastFailure' => $lastFailure,
            'passportMrz' => $passportMrz,
            'dobSource' => $dobSource,
            'parallel' => false,
        ];
    }

    /**
     * @param  list<array{label: string, disk: string, path: string, mime: ?string, name: ?string}>  $slots
     * @return array{
     *   slotFields: array<string, array<string, mixed>>,
     *   models: list<string>,
     *   failures: int,
     *   lastFailure: ?LlmRequestException,
     *   passportMrz: array<string, mixed>,
     *   dobSource: ?string,
     *   parallel: bool
     * }
     */
    private function analyzeSlotsInParallel(array $slots, string $applicantName): array
    {
        $tasks = [];
        foreach ($slots as $slot) {
            $label = $slot['label'];
            $disk = $slot['disk'];
            $path = $slot['path'];
            $mime = $slot['mime'];
            $name = $slot['name'];

            $tasks[$label] = static function () use ($applicantName, $label, $disk, $path, $mime, $name): array {
                try {
                    $part = app(AnalyzeApplicantDocumentsWithAi::class)->analyzeSlot(
                        $applicantName,
                        $label,
                        $disk,
                        $path,
                        $mime,
                        $name,
                    );

                    return [
                        'ok' => true,
                        'fields' => $part['fields'],
                        'model' => $part['model'],
                        'error' => null,
                    ];
                } catch (LlmRequestException $e) {
                    return [
                        'ok' => false,
                        'fields' => [],
                        'model' => null,
                        'error' => [
                            'message' => $e->getMessage(),
                            'code' => $e->getCode(),
                        ],
                    ];
                } catch (Throwable $e) {
                    // Non-LLM hard failures (missing file, oversize) should fail the whole analyze.
                    throw $e;
                }
            };
        }

        /** @var array<string, array{ok: bool, fields: array<string, mixed>, model: ?string, error: ?array{message: string, code: int|string|null}}> $raw */
        $raw = Concurrency::driver('process')->run($tasks);

        $slotFields = [];
        $models = [];
        $failures = 0;
        $lastFailure = null;
        $passportMrz = [];
        $dobSource = null;

        foreach (['cv', 'language_cert', 'education_cert', 'passport'] as $label) {
            if (! isset($raw[$label]) || ! is_array($raw[$label])) {
                $failures++;
                continue;
            }

            $row = $raw[$label];
            if (($row['ok'] ?? false) !== true) {
                $failures++;
                $message = is_array($row['error'] ?? null)
                    ? (string) ($row['error']['message'] ?? 'AI slot failed')
                    : 'AI slot failed';
                $code = is_array($row['error'] ?? null) ? ($row['error']['code'] ?? null) : null;
                $lastFailure = new LlmRequestException($message, is_int($code) ? $code : null);
                continue;
            }

            $fields = is_array($row['fields'] ?? null) ? $row['fields'] : [];
            $processed = $this->postProcessSlotFields($label, $fields);
            $slotFields[$label] = $processed['fields'];
            if (is_string($row['model'] ?? null) && $row['model'] !== '') {
                $models[] = $row['model'];
            }
            if ($processed['passportMrz'] !== []) {
                $passportMrz = $processed['passportMrz'];
            }
            if ($processed['dobFromMrz']) {
                $dobSource = 'mrz';
            }
        }

        return [
            'slotFields' => $slotFields,
            'models' => $models,
            'failures' => $failures,
            'lastFailure' => $lastFailure,
            'passportMrz' => $passportMrz,
            'dobSource' => $dobSource,
            'parallel' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{fields: array<string, mixed>, passportMrz: array<string, mixed>, dobFromMrz: bool}
     */
    private function postProcessSlotFields(string $slotLabel, array $fields): array
    {
        if ($slotLabel !== 'passport') {
            return ['fields' => $fields, 'passportMrz' => [], 'dobFromMrz' => false];
        }

        $mrzApplied = $this->applyPassportMrz($fields);

        return [
            'fields' => $mrzApplied['fields'],
            'passportMrz' => $mrzApplied['mrz'] ?? [],
            'dobFromMrz' => ($mrzApplied['dob_from_mrz'] ?? false) === true,
        ];
    }

    /**
     * @return array{fields: array<string, mixed>, model: string}
     *
     * @throws DocumentTooLargeForAiException
     * @throws DocumentsIncompleteException
     * @throws LlmRequestException
     */
    private function analyzeOneSlot(
        string $applicantName,
        string $slotLabel,
        string $disk,
        string $path,
        ?string $mime,
        ?string $originalName,
    ): array {
        $filePart = $this->contentPartForAsset($slotLabel, $disk, $path, $mime, $originalName);

        $options = [
            'task' => AiTask::ANALYZE_DOCUMENTS,
            'temperature' => 0,
            'max_tokens' => max(256, (int) config('joinera.ai.analyze_documents.max_tokens', 4096)),
        ];

        // OpenRouter PDF plugin only — Gemini/Anthropic use native inline PDF/image parts.
        if ((string) config('joinera.ai.driver') === 'openrouter') {
            $engine = trim((string) config('joinera.ai.openrouter.pdf_engine', 'mistral-ocr'));
            if ($engine === '') {
                $engine = 'mistral-ocr';
            }
            $options['plugins'] = [
                [
                    'id' => 'file-parser',
                    'pdf' => ['engine' => $engine],
                ],
            ];
        }

        $chat = $this->llm->chat([
            [
                'role' => 'system',
                'content' => 'You extract structured Joinera applicant profile fields from one uploaded CV or certificate PDF/image. Reply with JSON only.',
            ],
            [
                'role' => 'user',
                'content' => [
                    [
                        'type' => 'text',
                        'text' => $this->extractionPrompt($applicantName, $slotLabel),
                    ],
                    $filePart,
                ],
            ],
        ], $options);

        return [
            'fields' => $this->decodeFields($chat->content),
            'model' => $chat->model,
        ];
    }

    private function extractionPrompt(string $applicantName, string $slotLabel): string
    {
        $focus = match ($slotLabel) {
            'cv' => 'Focus on experiences, skills, education_entries, about, work_residence_note, preferred_occupation, and languages when present on the CV.',
            'language_cert' => 'Focus on languages with CEFR levels (A1–C2 or native) from this certificate.',
            'education_cert' => 'Focus on education summary and education_entries (degrees, schools, programs, dates, status).',
            'passport' => 'Focus on suggested_name, date_of_birth, and mrz_text when an MRZ is visible.',
            default => 'Extract every grounded profile field supported by this document.',
        };

        $mrzHint = $slotLabel === 'passport'
            ? ' If a passport MRZ (machine-readable zone) is visible, include mrz_text with the raw MRZ lines exactly.'
            : '';

        return "Applicant display name so far: {$applicantName}\n"
            ."Document slot: {$slotLabel}\n"
            ."{$focus}\n"
            .'Extract Joinera profile fields from this document. Return ONLY compact JSON with keys among: '
            .'suggested_name, date_of_birth, preferred_occupation, about, work_residence_note, education, education_entries, '
            .'experiences, skills, languages, driving_licenses, desired_path, mrz_text.'."\n"
            .'Shapes:'."\n"
            .'- education_entries: list of {level, institution, program, start, end, status, grade_note}'."\n"
            .'- experiences: list of {title, organization, location, start, end, current, description}'."\n"
            .'- skills: list of {name, level} (level may be null; optional source explicit|inferred)'."\n"
            .'- languages: list of {language, level} with CEFR A1-C2 or native'."\n"
            .'- work_residence_note: short note on work permit / residence / visa status when the CV states it'."\n"
            .'Use ISO date YYYY-MM-DD for date_of_birth. '
            .'Extract EVERY grounded skill, education entry, and experience supported by the document '
            .'(including skills clearly entailed by job titles/duty bullets). '
            .'Do not invent names, employers, degrees, languages, or dates not supported by the document. '
            .'Never copy select option lists, UI placeholders like "(nicht ausgewählt)" / "Bitte wählen", or form chrome into about or work_residence_note. '
            .'Leave keys out rather than guessing.'.$mrzHint;
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{fields: array<string, mixed>, mrz: array<string, mixed>, dob_from_mrz: bool}
     */
    private function applyPassportMrz(array $fields): array
    {
        $chunks = [];
        $mrzText = $this->stringField($fields, 'mrz_text');
        if ($mrzText !== null) {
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

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergeFields(array $base, array $incoming, string $slotLabel): array
    {
        foreach (['suggested_name', 'name', 'date_of_birth', 'preferred_occupation', 'about', 'work_residence_note', 'education', 'desired_path'] as $key) {
            if (! isset($incoming[$key]) || ! is_string($incoming[$key]) || trim($incoming[$key]) === '') {
                continue;
            }
            $value = trim($incoming[$key]);
            $isIdentity = in_array($key, self::IDENTITY_KEYS, true);
            if ($isIdentity && $slotLabel === 'passport') {
                $base[$key] = $value;
                continue;
            }
            if (! isset($base[$key]) || $base[$key] === null || $base[$key] === '') {
                $base[$key] = $value;
            }
        }

        $base['education_entries'] = MergeProfileStructuredLists::mergeEducationEntries(
            $this->arrayField($base, 'education_entries'),
            $this->arrayField($incoming, 'education_entries'),
        );
        $base['experiences'] = MergeProfileStructuredLists::mergeExperiences(
            $this->arrayField($base, 'experiences'),
            $this->arrayField($incoming, 'experiences'),
        );
        $base['skills'] = MergeProfileStructuredLists::mergeSkills(
            $this->arrayField($base, 'skills'),
            $this->arrayField($incoming, 'skills'),
        );

        $langMap = [];
        foreach ($this->languageEntries($base) as $row) {
            $langMap[$row['language']] = $row;
        }
        foreach ($this->languageEntries($incoming) as $row) {
            $langMap[$row['language']] ??= $row;
        }
        if ($langMap !== []) {
            $base['languages'] = array_values($langMap);
        }

        $licenses = array_values(array_unique([
            ...$this->stringListField($base, 'driving_licenses'),
            ...$this->stringListField($incoming, 'driving_licenses'),
        ]));
        if ($licenses !== []) {
            $base['driving_licenses'] = $licenses;
        }

        return $base;
    }

    /**
     * @param  array<string, array<string, mixed>>  $slotFields
     */
    private function inferDobSource(array $slotFields): ?string
    {
        foreach (['passport', 'education_cert', 'language_cert', 'cv'] as $label) {
            if ($this->stringField($slotFields[$label] ?? [], 'date_of_birth') !== null) {
                return $label;
            }
        }

        return null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $slotFields
     * @return array<string, array<string, mixed>>
     */
    private function summarizeSlotDetections(array $slotFields): array
    {
        $out = [];
        foreach ($slotFields as $label => $fields) {
            $summary = [];
            foreach (['suggested_name', 'date_of_birth', 'preferred_occupation', 'about', 'work_residence_note', 'education', 'desired_path'] as $key) {
                $value = $this->stringField($fields, $key);
                if ($value !== null) {
                    $summary[$key] = $value;
                }
            }
            foreach (['education_entries', 'experiences', 'skills', 'languages', 'driving_licenses'] as $key) {
                if ($key === 'driving_licenses') {
                    $list = $this->stringListField($fields, $key);
                } elseif ($key === 'languages') {
                    $list = $this->languageEntries($fields);
                } else {
                    $list = $this->arrayField($fields, $key);
                }
                if ($list !== []) {
                    $summary[$key.'_count'] = count($list);
                }
            }
            if ($this->stringField($fields, 'mrz_text') !== null) {
                $summary['mrz_text_present'] = true;
            }
            if ($summary !== []) {
                $out[$label] = $summary;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function contentPartForAsset(
        string $slotLabel,
        string $disk,
        string $path,
        ?string $mime,
        ?string $originalName,
    ): array {
        if (! Storage::disk($disk)->exists($path)) {
            throw new DocumentsIncompleteException("Stored {$slotLabel} file is missing.");
        }

        $size = (int) Storage::disk($disk)->size($path);
        if ($size <= 0) {
            throw new DocumentsIncompleteException("Stored {$slotLabel} file is empty.");
        }
        if ($size > self::MAX_BYTES_PER_FILE) {
            throw new DocumentTooLargeForAiException(
                "{$slotLabel} exceeds the 8MB AI analyze limit. Split or compress the PDF."
            );
        }

        $bytes = Storage::disk($disk)->get($path);
        if (! is_string($bytes) || $bytes === '') {
            throw new DocumentsIncompleteException("Stored {$slotLabel} file could not be read.");
        }

        $mime = strtolower(trim((string) ($mime ?: '')));
        $filename = $originalName !== null && trim($originalName) !== ''
            ? basename($originalName)
            : basename($path);
        $isPdf = str_contains($mime, 'pdf') || str_ends_with(strtolower($filename), '.pdf');

        if ($isPdf) {
            return [
                'type' => 'file',
                'file' => [
                    'filename' => $filename !== '' ? $filename : $slotLabel.'.pdf',
                    'file_data' => 'data:application/pdf;base64,'.base64_encode($bytes),
                ],
            ];
        }

        $imageMime = match (true) {
            str_contains($mime, 'png') => 'image/png',
            str_contains($mime, 'webp') => 'image/webp',
            str_contains($mime, 'gif') => 'image/gif',
            default => 'image/jpeg',
        };

        return [
            'type' => 'image_url',
            'image_url' => [
                'url' => 'data:'.$imageMime.';base64,'.base64_encode($bytes),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeFields(string $content): array
    {
        $trimmed = trim($content);
        if ($trimmed === '') {
            return [];
        }

        if (preg_match('/\{.*\}/s', $trimmed, $m)) {
            $trimmed = $m[0];
        }

        try {
            $decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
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

    /**
     * Explicit "Fill profile from documents" replaces extracted fields with the new AI result.
     */
    private function applyResult(User $user, Profile $profile, CvParseResult $result): void
    {
        if ($result->autoApplyBlocked) {
            return;
        }

        $replaced = [];

        $suggestedName = $result->effectiveSuggestedName();
        if ($suggestedName !== null) {
            $user->name = $suggestedName;
        }

        foreach ($result->presentStructuredFields() as $field => $value) {
            // DOB is persisted via ApplyPassportDateOfBirth (source + staff protection).
            if ($field === 'date_of_birth') {
                continue;
            }
            $profile->{$field} = $value;
            $replaced[] = $field;
        }

        if (in_array('education_entries', $replaced, true) && ! in_array('education', $replaced, true)) {
            $profile->syncEducationFromEntries();
            if ($profile->fieldHasParseContent('education')) {
                $replaced[] = 'education';
            }
        } else {
            $profile->syncEducationFromEntriesIfEmpty();
        }

        if ($replaced !== []) {
            $profile->master_cv_body = null;
            $profile->clearEditedFlags($replaced);
        }
    }
}
