<?php

namespace App\Services\Apply;

use App\Enums\ModeBBrowserOutcome;

final readonly class ModeBBrowserResult
{
    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    public function __construct(
        public ModeBBrowserOutcome $outcome,
        public ?string $confirmationReference = null,
        public ?string $detail = null,
        public ?array $formPlan = null,
        public ?string $staffSessionId = null,
        public ?string $liveViewUrl = null,
        public ?string $expiresAt = null,
    ) {}

    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    public static function success(string $confirmationReference, ?array $formPlan = null): self
    {
        return new self(ModeBBrowserOutcome::Success, $confirmationReference, formPlan: $formPlan);
    }

    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    public static function identityMismatch(?string $detail = null, ?array $formPlan = null): self
    {
        return new self(ModeBBrowserOutcome::IdentityMismatch, detail: $detail, formPlan: $formPlan);
    }

    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    public static function challenge(
        ?string $detail = null,
        ?array $formPlan = null,
        ?string $staffSessionId = null,
        ?string $liveViewUrl = null,
        ?string $expiresAt = null,
    ): self {
        return new self(
            ModeBBrowserOutcome::Challenge,
            detail: $detail,
            formPlan: $formPlan,
            staffSessionId: $staffSessionId,
            liveViewUrl: $liveViewUrl,
            expiresAt: $expiresAt,
        );
    }

    /**
     * @param  array<string, mixed>|null  $formPlan
     */
    public static function retryable(?string $detail = null, ?array $formPlan = null): self
    {
        return new self(ModeBBrowserOutcome::Retryable, detail: $detail, formPlan: $formPlan);
    }
}
