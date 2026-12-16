<?php

namespace App\Services;

use App\Models\Listing;
use App\Services\Apply\SuggestModeBApplyUrl;
use App\Support\ApplyUrlPreference;

/**
 * Plain admin statuses for listing apply links.
 * ready = usable company apply page; needs_better_link = anything else.
 *
 * Staff list/summary use {@see rulesOnlyStatus} (no LLM). AI refine stays on
 * {@see status} / {@see claimIssue} for intentional single-listing checks.
 */
class ClassifyListingApplyLink
{
    public const READY = 'ready';

    public const NEEDS_BETTER_LINK = 'needs_better_link';

    /** @var list<string> */
    public const ALL = [self::READY, self::NEEDS_BETTER_LINK];

    /** AI classes that are queue-eligible when rules also pass. */
    private const AI_READY_CLASSES = ['form_ready', 'job_landing'];

    /** AI classes that always need a better link. */
    private const AI_BAD_CLASSES = ['homepage', 'board', 'search', 'dead'];

    public function __construct(
        private readonly SuggestModeBApplyUrl $suggestApplyUrl,
    ) {
    }

    /**
     * Cheap rules-only status for Staff list, summary, and filters.
     * Never calls the LLM — safe to run over the full listings table.
     */
    public function rulesOnlyStatus(Listing $listing): string
    {
        $source = (string) $listing->source;
        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        if ($url === null || $url === '') {
            return self::NEEDS_BETTER_LINK;
        }

        return ApplyUrlPreference::companyApplyUrlIssue($source, $url) === null
            ? self::READY
            : self::NEEDS_BETTER_LINK;
    }

    public function isReadyRulesOnly(Listing $listing): bool
    {
        return $this->rulesOnlyStatus($listing) === self::READY;
    }

    /**
     * AI-assisted status (fail-closed with hard rules). Do not use for bulk list/summary.
     */
    public function status(Listing $listing): string
    {
        $source = (string) $listing->source;
        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $url);
        // Hard missing / empty — never ask AI.
        if ($url === null || $url === '' || $issue === 'missing_company_apply_url') {
            return self::NEEDS_BETTER_LINK;
        }

        $ai = $this->suggestApplyUrl->handle([
            'url' => $url,
            'source' => $source,
            'title' => is_string($listing->title) ? $listing->title : null,
            'company' => is_string($listing->company) ? $listing->company : null,
            'listing_url' => is_string($listing->url) ? $listing->url : null,
        ]);

        if (($ai['source'] ?? null) === 'ai' && is_string($ai['class'] ?? null)) {
            $class = $ai['class'];
            if (in_array($class, self::AI_BAD_CLASSES, true)) {
                return self::NEEDS_BETTER_LINK;
            }
            if (in_array($class, self::AI_READY_CLASSES, true)) {
                // Fail-closed: rules still win when they flag homepage/board/search.
                return $issue === null ? self::READY : self::NEEDS_BETTER_LINK;
            }
        }

        return $issue === null ? self::READY : self::NEEDS_BETTER_LINK;
    }

    public function isReady(Listing $listing): bool
    {
        return $this->status($listing) === self::READY;
    }

    /**
     * Claim-time helper: rules issue, then AI may demote when class is bad.
     * Fail-closed: rules still block even if AI says form_ready.
     *
     * @return string|null hard-fail reason or null when OK
     */
    public function claimIssue(string $source, ?string $url, ?Listing $listing = null): ?string
    {
        $issue = ApplyUrlPreference::companyApplyUrlIssue($source, $url);
        if ($url === null || trim($url) === '' || $issue === 'missing_company_apply_url') {
            return $issue ?? 'missing_company_apply_url';
        }

        $ai = $this->suggestApplyUrl->handle([
            'url' => $url,
            'source' => $source,
            'title' => $listing && is_string($listing->title) ? $listing->title : null,
            'company' => $listing && is_string($listing->company) ? $listing->company : null,
            'listing_url' => $listing && is_string($listing->url) ? $listing->url : null,
        ]);

        if (($ai['source'] ?? null) === 'ai' && is_string($ai['class'] ?? null)) {
            $class = $ai['class'];
            if (in_array($class, self::AI_BAD_CLASSES, true)) {
                return match ($class) {
                    'homepage' => 'homepage_only_apply_url',
                    'board' => 'board_only_apply_url',
                    'search' => 'search_results_apply_url',
                    default => 'missing_company_apply_url',
                };
            }
        }

        return $issue;
    }
}
