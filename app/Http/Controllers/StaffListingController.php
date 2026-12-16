<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListListingsRequest;
use App\Models\Listing;
use App\Services\BuildListingOpsItem;
use App\Services\ClassifyListingApplyLink;
use App\Services\UpdateListingCompanyApplyUrl;
use App\Support\IndustryTaxonomy;
use App\Support\ResolveListingSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class StaffListingController extends Controller
{
    public function __construct(
        private readonly BuildListingOpsItem $buildListingOpsItem,
        private readonly ClassifyListingApplyLink $classifyListingApplyLink,
        private readonly UpdateListingCompanyApplyUrl $updateListingCompanyApplyUrl,
        private readonly ResolveListingSearch $resolveListingSearch = new ResolveListingSearch,
    ) {}

    public function index(ListListingsRequest $request): JsonResponse
    {
        $page = max(1, (int) $request->integer('page', 1));
        $limit = min(100, max(1, (int) $request->integer('limit', 20)));
        $offset = ($page - 1) * $limit;

        $query = Listing::query()->orderByDesc('id');
        $searchResolved = null;

        if ($request->filled('source')) {
            $query->where('source', $request->string('source')->toString());
        }

        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind')->toString());
        }

        if ($request->filled('search')) {
            $resolved = $this->resolveListingSearch->handle(
                $request->string('search')->toString(),
            );
            $this->applySearchFilter($query, $resolved);
            if ($resolved['familyKeys'] !== []) {
                $searchResolved = [
                    'familyKeys' => $resolved['familyKeys'],
                    'labels' => $resolved['labels'],
                ];
            }
        }

        if (! $request->boolean('includeOffPath')) {
            $this->applyOnPathFilter($query);
        }

        $summary = $this->buildSummary(clone $query);

        if ($request->filled('applyLinkStatus')) {
            $status = $request->string('applyLinkStatus')->toString();
            $matchingIds = $this->idsMatchingApplyLinkStatus(clone $query, $status);
            if ($matchingIds === []) {
                return response()->json([
                    'success' => true,
                    'total' => 0,
                    'offset' => $offset,
                    'limit' => $limit,
                    'summary' => $summary,
                    'listings' => [],
                    ...(is_array($searchResolved) ? ['searchResolved' => $searchResolved] : []),
                ]);
            }
            $query->whereIn('id', $matchingIds);
        }

        $total = (clone $query)->count();
        $listings = $query->offset($offset)->limit($limit)->get();

        return response()->json([
            'success' => true,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'summary' => $summary,
            'listings' => $listings
                ->map(fn (Listing $listing): array => $this->buildListingOpsItem->handle($listing))
                ->values()
                ->all(),
            ...(is_array($searchResolved) ? ['searchResolved' => $searchResolved] : []),
        ]);
    }

    public function show(Listing $listing): JsonResponse
    {
        return response()->json($this->buildListingOpsItem->handle($listing, includeDescription: true));
    }

    public function updateApplyUrl(Request $request, Listing $listing): JsonResponse
    {
        $validated = $request->validate([
            'applyUrl' => ['required', 'string', 'max:2048'],
        ]);

        $result = $this->updateListingCompanyApplyUrl->handle($listing, $validated['applyUrl']);
        if (! $result['ok']) {
            $messages = [
                'invalid_apply_url' => 'Apply URL must be a valid http(s) link.',
                'missing_company_apply_url' => 'Company apply URL is missing.',
                'board_only_apply_url' => 'Board Easy-Apply URLs are not allowed — paste the company career form URL.',
                'homepage_only_apply_url' => 'Homepage-only links are not enough — paste the direct apply page.',
                'weak_company_apply_url' => 'That company URL is too weak — paste a direct apply/job page.',
                'search_results_apply_url' => 'Search/index links are not enough — paste the direct apply page.',
                'static_download_apply_url' => 'Brochure/PDF links are not enough — paste the direct apply page.',
            ];

            return response()->json([
                'code' => $result['code'],
                'message' => $messages[$result['code']] ?? 'Could not save company apply URL.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'rematched' => $result['rematched'],
            'listing' => $this->buildListingOpsItem->handle($result['listing'], includeDescription: true),
        ]);
    }

    /**
     * @param  Builder<Listing>  $query
     * @return array{total: int, ready: int, needsBetterLink: int, fixedThisWeek: int}
     */
    private function buildSummary(Builder $query): array
    {
        $ready = 0;
        $needsBetterLink = 0;

        // Rules-only + lean columns: never LLM-classify the full table on list.
        (clone $query)
            ->select(['id', 'source', 'apply_url', 'url'])
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$ready, &$needsBetterLink): void {
                foreach ($chunk as $listing) {
                    if ($this->classifyListingApplyLink->isReadyRulesOnly($listing)) {
                        $ready++;
                    } else {
                        $needsBetterLink++;
                    }
                }
            });

        $fixedThisWeek = (clone $query)
            ->where('apply_url_fixed_at', '>=', Carbon::now()->startOfWeek())
            ->count();

        return [
            'total' => $ready + $needsBetterLink,
            'ready' => $ready,
            'needsBetterLink' => $needsBetterLink,
            'fixedThisWeek' => $fixedThisWeek,
        ];
    }

    /**
     * @param  Builder<Listing>  $query
     * @return list<int>
     */
    private function idsMatchingApplyLinkStatus(Builder $query, string $status): array
    {
        $ids = [];

        (clone $query)
            ->select(['id', 'source', 'apply_url', 'url'])
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use (&$ids, $status): void {
                foreach ($chunk as $listing) {
                    if ($this->classifyListingApplyLink->rulesOnlyStatus($listing) === $status) {
                        $ids[] = (int) $listing->id;
                    }
                }
            });

        return $ids;
    }

    /**
     * @param  Builder<Listing>  $query
     * @param  array{
     *     term: string,
     *     familyKeys: list<string>,
     *     labels: list<string>,
     *     titleNeedles: list<string>,
     *     categoryValues: list<string>
     * }  $resolved
     */
    private function applySearchFilter(Builder $query, array $resolved): void
    {
        $like = '%'.$resolved['term'].'%';

        $query->where(function (Builder $outer) use ($resolved, $like): void {
            $outer->where('title', 'like', $like)
                ->orWhere('company', 'like', $like)
                ->orWhere('city', 'like', $like);

            if ($resolved['categoryValues'] !== []) {
                $outer->orWhereIn('category', $resolved['categoryValues']);
            }

            foreach ($resolved['titleNeedles'] as $needle) {
                $outer->orWhereRaw('LOWER(title) LIKE ?', ['%'.$needle.'%']);
            }
        });
    }

    /**
     * @param  Builder<Listing>  $query
     */
    private function applyOnPathFilter(Builder $query): void
    {
        $labels = IndustryTaxonomy::labelsForFamilyKeys(IndustryTaxonomy::knownFamilyKeys());
        $titleNeedles = [];

        foreach ([...IndustryTaxonomy::knownFamilyKeys(), ...$labels] as $label) {
            $label = mb_strtolower(trim((string) $label));
            if ($label === '' || str_contains($label, '_') || mb_strlen($label) < 3) {
                continue;
            }
            $titleNeedles[] = $label;
        }

        $titleNeedles = array_values(array_unique($titleNeedles));

        $query->where(function (Builder $outer) use ($labels, $titleNeedles): void {
            $outer->whereIn('category', $labels);

            foreach ($titleNeedles as $needle) {
                $outer->orWhereRaw('LOWER(title) LIKE ?', ['%'.$needle.'%']);
            }
        });
    }
}
