<?php

namespace App\Services;

use App\Contracts\CvParser;
use App\Enums\ParseStatus;
use App\Exceptions\AiUnavailableException;
use App\Exceptions\CvMissingException;
use App\Exceptions\CvUnreadableException;
use App\Exceptions\DocumentTooLargeForAiException;
use App\Exceptions\DocumentsIncompleteException;
use App\Exceptions\LlmRequestException;
use App\Models\Profile;
use App\Models\User;
use App\Support\CvParseResult;
use Throwable;

class ParseProfileCv
{
    public function __construct(
        private readonly CvParser $parser,
        private readonly AnalyzeApplicantCvWithAi $analyzeCvWithAi,
    ) {
    }

    /**
     * @return array{profile: Profile, result: CvParseResult}
     *
     * @throws CvUnreadableException
     * @throws CvMissingException
     */
    public function handle(User $user): array
    {
        $profile = $user->ensureProfile();
        $asset = $user->cvAsset;

        if ($asset === null) {
            throw new CvMissingException('A CV must be uploaded before parsing.');
        }

        $asset->loadMissing('user');

        try {
            $result = $this->resolveResult($user);
        } catch (CvUnreadableException $exception) {
            $profile->parse_status = ParseStatus::ParseFailed;
            $profile->save();

            throw $exception;
        }

        $this->applyResult($user, $profile, $result);
        $profile->parse_status = ParseStatus::Parsed;
        $profile->save();
        $user->save();

        return [
            'profile' => $profile->fresh() ?? $profile,
            'result' => $result,
        ];
    }

    /**
     * Prefer PDF AI extraction when useful; otherwise fall back to ingestion heuristics.
     *
     * @throws CvUnreadableException
     * @throws CvMissingException
     */
    private function resolveResult(User $user): CvParseResult
    {
        $aiResult = $this->tryAiExtract($user);
        if ($aiResult !== null && $this->hasUsefulExtraction($aiResult)) {
            return $aiResult;
        }

        return $this->parser->parse($user->cvAsset);
    }

    private function tryAiExtract(User $user): ?CvParseResult
    {
        if (! $this->analyzeCvWithAi->isReady()) {
            return null;
        }

        try {
            return $this->analyzeCvWithAi->extract($user);
        } catch (AiUnavailableException|DocumentTooLargeForAiException|DocumentsIncompleteException|LlmRequestException|CvMissingException) {
            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function hasUsefulExtraction(CvParseResult $result): bool
    {
        if ($result->effectiveSuggestedName() !== null) {
            return true;
        }

        return $result->presentFields() !== [] || $result->presentStructuredFields() !== [];
    }

    /**
     * Explicit Parse CV replaces extracted fields (new CV / re-parse), including prior staff values.
     */
    private function applyResult(User $user, Profile $profile, CvParseResult $result): void
    {
        if ($result->autoApplyBlocked) {
            return;
        }

        $replaced = [];

        foreach ($result->presentFields() as $field => $value) {
            $profile->{$field} = $value;
            $replaced[] = $field;
        }

        $suggestedName = $result->effectiveSuggestedName();
        if ($suggestedName !== null) {
            $user->name = $suggestedName;
        }

        foreach ($result->presentStructuredFields() as $field => $value) {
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
            // Drop stale master CV text so the editor rebuilds from the new profile fields.
            $profile->master_cv_body = null;
            $profile->clearEditedFlags($replaced);
        }
    }
}
