<?php

namespace App\Services;

use App\Contracts\MailboxInboundSync;
use App\Enums\MailboxState;
use App\Events\CandidateMatchRecomputeRequested;
use App\Exceptions\MailboxAddressRejectedException;
use App\Exceptions\MailboxAuthFailedException;
use App\Exceptions\MailboxProviderUnsetException;
use App\Exceptions\MailboxTakenException;
use App\Exceptions\SitesUnconfiguredException;
use App\Exceptions\UnknownSiteException;
use App\Jobs\SyncGmxMailboxJob;
use App\Models\MailboxIdentity;
use App\Models\SiteIdentity;
use App\Models\User;
use App\Support\GmxAddressValidator;
use App\Support\StrongPortalPassword;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

class AttachGmxMailbox
{
    public function __construct(
        private readonly MailboxInboundSync $inboundSync,
        private readonly GmxAddressValidator $validator,
        private readonly RecordMailboxDisconnectedAlert $recordMailboxDisconnectedAlert,
        private readonly StoreSiteIdentity $storeSiteIdentity,
    ) {
    }

    /**
     * @throws MailboxProviderUnsetException
     * @throws MailboxAddressRejectedException
     * @throws MailboxTakenException
     * @throws MailboxAuthFailedException
     */
    public function handle(User $user, string $address, string $password): MailboxIdentity
    {
        $this->assertConfigured();

        $normalized = $this->validator->normalize($address);

        if (! $this->validator->isAllowed($normalized)) {
            throw new MailboxAddressRejectedException('invalid_gmx_address');
        }

        if (trim($password) === '') {
            throw new MailboxAddressRejectedException('password_required');
        }

        if (! StrongPortalPassword::isValid($password)) {
            throw new MailboxAddressRejectedException('password_weak');
        }

        $taken = MailboxIdentity::query()
            ->where('address', $normalized)
            ->where('user_id', '!=', $user->id)
            ->exists();

        if ($taken) {
            throw new MailboxTakenException;
        }

        $domain = $this->validator->host($normalized);

        try {
            $mailbox = MailboxIdentity::query()->firstOrNew(['user_id' => $user->id]);
            $mailbox->fill([
                'domain' => $domain,
                'address' => $normalized,
                'password' => $password,
                'provider' => 'gmx',
                'state' => MailboxState::Pending,
                'last_sync_error' => null,
            ]);
            $mailbox->save();
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw new MailboxTakenException;
            }

            throw $exception;
        }

        try {
            $this->inboundSync->verify($normalized, $password);
        } catch (MailboxAuthFailedException $exception) {
            $mailbox->forceFill([
                'state' => MailboxState::Failed,
                'last_sync_error' => 'gmx_auth_failed',
            ])->save();

            $this->recordMailboxDisconnectedAlert->handle($mailbox, 'gmx_auth_failed');

            throw $exception;
        }

        $mailbox->forceFill([
            'state' => MailboxState::Ready,
            'last_sync_error' => null,
        ])->save();

        $this->provisionSiteIdentitiesFromGmx($user, $normalized, $password);

        $ready = $mailbox->fresh() ?? $mailbox;
        CandidateMatchRecomputeRequested::dispatch($user->id);
        SyncGmxMailboxJob::dispatch($ready->id);

        return $ready;
    }

    private function provisionSiteIdentitiesFromGmx(User $user, string $address, string $password): void
    {
        foreach ($this->configuredSites() as $site) {
            $existing = SiteIdentity::query()
                ->where('user_id', $user->id)
                ->where('site', $site)
                ->first();

            if ($existing !== null) {
                $currentLogin = strtolower(trim((string) $existing->site_login));
                if ($currentLogin !== '' && $currentLogin !== strtolower($address)) {
                    // Staff already set a different board login — do not clobber.
                    continue;
                }
            }

            try {
                $this->storeSiteIdentity->handle($user, $site, $address, $password);
            } catch (SitesUnconfiguredException|UnknownSiteException $exception) {
                Log::warning('gmx.site_identity.fanout_skipped', [
                    'user_id' => $user->id,
                    'site' => $site,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function configuredSites(): array
    {
        $sites = config('joinera.sites.v1', []);

        if (! is_array($sites)) {
            return [];
        }

        return array_values(array_filter(
            $sites,
            static fn (mixed $site): bool => is_string($site) && $site !== '',
        ));
    }

    private function assertConfigured(): void
    {
        $mode = config('joinera.mailbox.mode');

        if (! is_string($mode) || $mode === '') {
            throw new MailboxProviderUnsetException;
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = (string) ($exception->errorInfo[1] ?? '');

        return $sqlState === '23000'
            || $driverCode === '19'
            || str_contains(strtolower($exception->getMessage()), 'unique');
    }
}
