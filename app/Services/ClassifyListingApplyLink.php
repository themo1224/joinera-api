<?php

namespace App\Services;

use App\Models\Listing;
use App\Support\ApplyUrlPreference;

/**
 * Plain admin statuses for listing apply links.
 * ready = usable company apply page; needs_better_link = anything else.
 */
class ClassifyListingApplyLink
{
    public const READY = 'ready';

    public const NEEDS_BETTER_LINK = 'needs_better_link';

    /** @var list<string> */
    public const ALL = [self::READY, self::NEEDS_BETTER_LINK];

    public function status(Listing $listing): string
    {
        $source = (string) $listing->source;
        $url = ApplyUrlPreference::listingApplyUrl(
            is_string($listing->apply_url) ? $listing->apply_url : null,
            is_string($listing->url) ? $listing->url : null,
        );

        return ApplyUrlPreference::companyApplyUrlIssue($source, $url) === null
            ? self::READY
            : self::NEEDS_BETTER_LINK;
    }

    public function isReady(Listing $listing): bool
    {
        return $this->status($listing) === self::READY;
    }
}
