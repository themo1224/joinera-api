<?php

namespace App\Http\Controllers;

use App\Enums\MatchStatus;
use App\Enums\Role;
use App\Exceptions\ApplyCapExceededException;
use App\Exceptions\MatchNotInReviewException;
use App\Exceptions\MatchNotProposedException;
use App\Exceptions\MatchNotRejectableException;
use App\Exceptions\MatchNotSkippedException;
use App\Exceptions\MissingCompanyApplyUrlException;
use App\Http\Requests\ListMatchesRequest;
use App\Http\Requests\QueueSelectedMatchesRequest;
use App\Models\CandidateListingMatch;
use App\Models\User;
use App\Services\ApproveReviewMatch;
use App\Services\BuildMatchOpsItem;
use App\Services\ForceQueueCandidateListingMatch;
use App\Services\MarkMatchNotAFit;
use App\Services\QueueSelectedCandidateListingMatches;
use App\Services\ResolveApplyCapUsage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

class StaffMatchController extends Controller
{
    public function __construct(
        private readonly BuildMatchOpsItem $buildMatchOpsItem,
        private readonly ForceQueueCandidateListingMatch $forceQueue,
        private readonly QueueSelectedCandidateListingMatches $queueSelected,
        private readonly MarkMatchNotAFit $markNotAFit,
        private readonly ApproveReviewMatch $approveReview,
        private readonly ResolveApplyCapUsage $resolveApplyCapUsage,
    ) {
    }

    public function index(ListMatchesRequest $request): JsonResponse
    {
        $status = MatchStatus::from($request->string('status')->toString());
        $page = max(1, (int) $request->integer('page', 1));
        $limit = min(100, max(1, (int) $request->integer('limit', 20)));
        $offset = ($page - 1) * $limit;

        $query = CandidateListingMatch::query()
            ->where('status', $status)
            ->whereHas('user', fn ($q) => $q->where('role', Role::User))
            ->with(['user', 'listing', 'application', 'forceQueuedBy'])
            // Null rank_score last, then higher score, then newer id (recency).
            ->orderByRaw('case when rank_score is null then 1 else 0 end')
            ->orderByDesc('rank_score')
            ->orderByDesc('id');

        $userId = null;
        if ($request->filled('userId')) {
            $userId = (int) $request->integer('userId');
            $query->where('user_id', $userId);
        }

        if ($request->filled('source')) {
            $source = $request->string('source')->toString();
            $query->whereHas('listing', fn ($q) => $q->where('source', $source));
        }

        $total = (clone $query)->count();
        $matches = $query->offset($offset)->limit($limit)->get();

        $payload = [
            'success' => true,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'matches' => $matches
                ->map(fn (CandidateListingMatch $match): array => $this->buildMatchOpsItem->handle($match))
                ->values()
                ->all(),
        ];

        if ($userId !== null) {
            $candidate = User::query()->where('role', Role::User)->find($userId);
            if ($candidate !== null) {
                $payload['applyCap'] = $this->resolveApplyCapUsage->handle($candidate);
            }
        }

        return response()->json($payload);
    }

    public function queueSelected(QueueSelectedMatchesRequest $request): JsonResponse
    {
        $userId = (int) $request->integer('userId');
        /** @var list<int> $matchIds */
        $matchIds = array_map('intval', $request->input('matchIds', []));

        $candidate = User::query()->where('role', Role::User)->find($userId);

        if ($candidate === null) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $result = $this->queueSelected->handle($candidate, $matchIds, $request->user());
        } catch (ApplyCapExceededException $exception) {
            return response()->json([
                'code' => 'apply_cap_reached',
                'message' => $exception->getMessage(),
                'applyCap' => $exception->applyCap,
            ], 409);
        } catch (MissingCompanyApplyUrlException $exception) {
            return response()->json([
                'code' => 'missing_company_apply_url',
                'message' => $this->missingCompanyApplyUrlMessage($exception->reason()),
            ], 422);
        } catch (MatchNotProposedException) {
            return response()->json([
                'code' => 'match_not_proposed',
                'message' => 'Only proposed matches can be queued.',
            ], 409);
        } catch (InvalidArgumentException $exception) {
            $code = $exception->getMessage();
            if ($code === 'queue_selected_not_found') {
                return response()->json([
                    'code' => 'not_found',
                    'message' => 'Not found.',
                ], 404);
            }

            return response()->json([
                'code' => 'validation_error',
                'message' => 'Invalid queue selection.',
            ], 422);
        }

        return response()->json([
            'matches' => array_map(
                fn (CandidateListingMatch $match): array => $this->buildMatchOpsItem->handle($match),
                $result['matches'],
            ),
            'applications' => array_map(
                fn ($application): array => $this->buildMatchOpsItem->applicationPayload($application),
                $result['applications'],
            ),
            'applyCap' => $result['applyCap'],
        ]);
    }

    public function forceQueue(Request $request, CandidateListingMatch $match): JsonResponse
    {
        $match->loadMissing('user');

        if ($match->user === null || $match->user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $result = $this->forceQueue->handle($match, $request->user());
        } catch (ApplyCapExceededException $exception) {
            return response()->json([
                'code' => 'apply_cap_reached',
                'message' => $exception->getMessage(),
                'applyCap' => $exception->applyCap,
            ], 409);
        } catch (MissingCompanyApplyUrlException $exception) {
            return response()->json([
                'code' => 'missing_company_apply_url',
                'message' => $this->missingCompanyApplyUrlMessage($exception->reason()),
            ], 422);
        } catch (MatchNotSkippedException) {
            return response()->json([
                'code' => 'match_not_skipped',
                'message' => 'Only skipped matches can be force-queued.',
            ], 409);
        }

        return response()->json([
            'match' => $this->buildMatchOpsItem->handle($result['match']),
            'application' => $this->buildMatchOpsItem->applicationPayload($result['application']),
            'applyCap' => $result['applyCap'] ?? null,
        ]);
    }

    public function notAFit(CandidateListingMatch $match): JsonResponse
    {
        $match->loadMissing('user');

        if ($match->user === null || $match->user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $updated = $this->markNotAFit->handle($match);
        } catch (MatchNotRejectableException) {
            return response()->json([
                'code' => 'match_not_rejectable',
                'message' => 'Only proposed or review matches can be marked not a fit.',
            ], 409);
        }

        return response()->json([
            'match' => $this->buildMatchOpsItem->handle($updated),
        ]);
    }

    public function approveReview(CandidateListingMatch $match): JsonResponse
    {
        $match->loadMissing('user');

        if ($match->user === null || $match->user->role !== Role::User) {
            return response()->json([
                'code' => 'not_found',
                'message' => 'Not found.',
            ], 404);
        }

        try {
            $updated = $this->approveReview->handle($match);
        } catch (MatchNotInReviewException) {
            return response()->json([
                'code' => 'match_not_in_review',
                'message' => 'Only review matches can be approved to proposed.',
            ], 409);
        }

        return response()->json([
            'match' => $this->buildMatchOpsItem->handle($updated),
        ]);
    }

    private function missingCompanyApplyUrlMessage(string $reason): string
    {
        return match ($reason) {
            'board_only_apply_url' => 'Only matches with an off-board company apply URL can be queued.',
            'homepage_only_apply_url' => 'Only matches with a direct company apply page can be queued - homepage-only links are not enough.',
            'weak_company_apply_url' => 'Only matches with a direct company apply page can be queued - the saved company URL is too weak.',
            default => 'Only matches with a real company apply URL can be queued.',
        };
    }
}
