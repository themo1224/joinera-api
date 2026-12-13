<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalStatus;
use App\Enums\DocumentAssetKind;
use App\Enums\Role;
use App\Events\CandidateMatchRecomputeRequested;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\CvMissingException;
use App\Exceptions\CvUnreadableException;
use App\Exceptions\DocumentTooLargeForAiException;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Http\Requests\StoreCvRequest;
use App\Http\Requests\StoreProfileDocumentRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Models\Profile;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\AnalyzeApplicantDocumentsWithAi;
use App\Services\CvStorage;
use App\Services\Docs\ReadProfileMasterCvText;
use App\Services\Docs\RenderProfileMasterCvPreview;
use App\Services\Docs\UpdateProfileMasterCvText;
use App\Services\Documents\ApplyPassportDateOfBirth;
use App\Services\Documents\ExtractPassportDateOfBirth;
use App\Services\ParseProfileCv;
use App\Services\ParseProfileDocument;
use App\Services\ProfileDocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StaffProfileController extends Controller
{
    private const MATCH_INPUT_FIELDS = [
        'industry',
        'province',
        'language',
        'education',
        'desired_path',
        'desired_path_types',
        'preferred_occupation',
        'exclusion_keywords',
    ];

    public function __construct(
        private readonly CvStorage $cvStorage,
        private readonly ProfileDocumentStorage $documentStorage,
        private readonly ParseProfileCv $parseProfileCv,
        private readonly ParseProfileDocument $parseProfileDocument,
        private readonly AnalyzeApplicantDocumentsWithAi $analyzeApplicantDocumentsWithAi,
        private readonly ReadProfileMasterCvText $readMasterCvText,
        private readonly UpdateProfileMasterCvText $updateMasterCvText,
        private readonly RenderProfileMasterCvPreview $renderMasterCvPreview,
        private readonly ExtractPassportDateOfBirth $extractPassportDateOfBirth,
        private readonly ApplyPassportDateOfBirth $applyPassportDateOfBirth,
    ) {}

    public function show(User $user): JsonResponse
    {
        $profile = $user->ensureProfile();
        $user->loadMissing(['cvAsset', 'profileDocumentAssets']);

        return response()->json($profile->toStaffArray($user->cvAsset));
    }

    public function update(UpdateProfileRequest $request, User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $profile = $user->ensureProfile();
        $fields = $request->validatedFields();

        if ($fields !== []) {
            $before = $this->matchInputSnapshot($profile);
            $dobPatched = array_key_exists('date_of_birth', $fields);
            $dobValue = $dobPatched ? $fields['date_of_birth'] : null;
            if ($dobPatched) {
                unset($fields['date_of_birth']);
            }
            $profile->fill($fields);
            if ($dobPatched) {
                $this->applyPassportDateOfBirth->markManual(
                    $profile,
                    is_string($dobValue) ? $dobValue : null,
                );
            }
            $profile->syncEducationFromEntriesIfEmpty();
            $editedKeys = array_keys($fields);
            if ($dobPatched) {
                $editedKeys[] = 'date_of_birth';
            }
            $profile->markFieldsEdited($editedKeys);
            $profile->save();

            if ($before !== $this->matchInputSnapshot($profile)) {
                CandidateMatchRecomputeRequested::dispatch($user->id);
            }
        }

        $user->loadMissing(['cvAsset', 'profileDocumentAssets']);

        return response()->json($profile->fresh()->toStaffArray($user->cvAsset));
    }

    public function approve(Request $request, User $user): JsonResponse
    {
        $profile = $user->ensureProfile();
        $wasApproved = $profile->approval === ApprovalStatus::Approved;
        $profile->approveOnce($request->user());

        if (! $wasApproved && $profile->approval === ApprovalStatus::Approved) {
            CandidateMatchRecomputeRequested::dispatch($user->id);
        }

        $user->loadMissing(['cvAsset', 'profileDocumentAssets']);

        return response()->json($profile->fresh()->toStaffArray($user->cvAsset));
    }

    public function storeCv(StoreCvRequest $request, User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $profile = $user->ensureProfile();
        $this->cvStorage->store($user, $request->file('cv'));
        $user->load(['cvAsset', 'profileDocumentAssets']);

        return response()->json($profile->fresh()->toStaffArray($user->cvAsset), 201);
    }

    public function showCvText(User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $profile = $user->ensureProfile();
        $result = $this->readMasterCvText->handle($profile);

        return response()->json([
            'success' => true,
            'text' => $result['text'],
            'source' => $result['source'],
            'hasStored' => $result['hasStored'],
        ]);
    }

    public function updateCvText(Request $request, User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $text = $request->input('text');
        if (! is_string($text)) {
            return response()->json([
                'code' => 'validation_error',
                'message' => 'Text is required.',
            ], 422);
        }

        $profile = $user->ensureProfile();
        $result = $this->updateMasterCvText->handle($profile, $text);
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $result['message'],
            ], $result['status']);
        }

        return response()->json([
            'success' => true,
            'userId' => $user->id,
        ]);
    }

    public function previewCv(User $user): StreamedResponse|JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $result = $this->renderMasterCvPreview->handle($user);
        if (! $result['ok']) {
            return response()->json([
                'code' => $result['code'],
                'message' => $result['message'],
            ], $result['status']);
        }

        $bytes = $result['bytes'];
        $filename = $result['filename'];

        return response()->streamDownload(
            static function () use ($bytes): void {
                echo $bytes;
            },
            $filename,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ],
        );
    }

    public function parse(User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $parsed = $this->parseProfileCv->handle($user);
        } catch (CvMissingException) {
            return response()->json([
                'code' => 'cv_missing',
                'message' => 'A CV must be uploaded before parsing.',
            ], 422);
        } catch (CvUnreadableException) {
            return response()->json([
                'code' => 'cv_unreadable',
                'message' => 'The CV could not be read.',
            ], 422);
        }

        $user->load(['cvAsset', 'profileDocumentAssets']);

        return response()->json([
            ...$parsed['profile']->toStaffArray($user->cvAsset),
            'ingestion' => $parsed['result']->ingestion,
        ]);
    }

    public function downloadDocument(User $user, string $kind): StreamedResponse|JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $documentKind = DocumentAssetKind::tryFrom($kind);
        if ($documentKind !== DocumentAssetKind::Photo) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $user->loadMissing('profileDocumentAssets');

        /** @var ProfileDocumentAsset|null $asset */
        $asset = $user->profileDocumentAssets
            ->first(static function (ProfileDocumentAsset $row) use ($documentKind): bool {
                $rowKind = $row->kind instanceof DocumentAssetKind
                    ? $row->kind
                    : DocumentAssetKind::tryFrom((string) $row->kind);

                return $rowKind === $documentKind;
            });

        if ($asset === null || ! Storage::disk($asset->disk)->exists($asset->path)) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $filename = $asset->original_name ?: ($documentKind->value.'-'.$user->id);
        $mime = $asset->mime ?: 'application/octet-stream';

        return Storage::disk($asset->disk)->response(
            $asset->path,
            $filename,
            [
                'Content-Type' => $mime,
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ],
        );
    }

    public function storeDocument(StoreProfileDocumentRequest $request, User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        $kind = DocumentAssetKind::from((string) $request->validated('kind'));
        $asset = $this->documentStorage->store($user, $kind, $request->file('document'));

        $ingestion = null;
        $parseError = null;

        if ($kind->isParsable()) {
            try {
                $parsed = $this->parseProfileDocument->handleAsset($user, $asset);
                $ingestion = $parsed['ingestion']->toStaffPayload();
            } catch (CvUnreadableException $e) {
                $parseError = $e->getMessage();
            }
        }

        if ($kind === DocumentAssetKind::Passport) {
            $profile = $user->ensureProfile();
            $extraction = $this->extractPassportDateOfBirth->fromAsset(
                $asset,
                (string) $user->name,
                withLlm: false,
            );
            $this->applyPassportDateOfBirth->apply($profile, $extraction, upgradeWeaker: true);
        }

        $user->load(['cvAsset', 'profileDocumentAssets']);
        $profile = $user->ensureProfile();

        return response()->json([
            ...$profile->fresh()->toStaffArray($user->cvAsset),
            'uploaded_document' => $asset->toPublicArray(),
            'ingestion' => $ingestion,
            'parse_error' => $parseError,
        ], 201);
    }

    public function analyzeDocuments(User $user): JsonResponse
    {
        if ($user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $analyzed = $this->analyzeApplicantDocumentsWithAi->handle($user);
        } catch (AiUnavailableException $e) {
            return response()->json([
                'code' => $e->errorCode,
                'message' => $e->getMessage(),
            ], 503);
        } catch (DocumentsIncompleteException $e) {
            return response()->json([
                'code' => 'documents_incomplete',
                'message' => $e->getMessage(),
            ], 422);
        } catch (DocumentTooLargeForAiException $e) {
            return response()->json([
                'code' => 'document_too_large',
                'message' => $e->getMessage(),
            ], 422);
        } catch (LlmRequestException $e) {
            if ($e->status === 402) {
                return response()->json([
                    'code' => AiUnavailableException::CODE_NO_CREDIT,
                    'message' => 'No AI credit remaining.',
                ], 503);
            }

            return response()->json([
                'code' => 'ai_analyze_failed',
                'message' => $e->getMessage() !== ''
                    ? $e->getMessage()
                    : 'AI document analyze failed.',
            ], 422);
        }

        $user->load(['cvAsset', 'profileDocumentAssets']);

        return response()->json([
            ...$analyzed['profile']->toStaffArray($user->cvAsset),
            'ingestion' => $analyzed['ingestion']->toStaffPayload(),
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private function matchInputSnapshot(Profile $profile): array
    {
        $snapshot = [];

        foreach (self::MATCH_INPUT_FIELDS as $field) {
            $value = $profile->{$field};
            if (is_array($value)) {
                $snapshot[$field] = array_values($value);
            } elseif (is_string($value)) {
                $snapshot[$field] = $value;
            } else {
                $snapshot[$field] = null;
            }
        }

        return $snapshot;
    }
}
