<?php

namespace App\Console\Commands;

use App\Enums\DocumentAssetKind;
use App\Models\Profile;
use App\Models\ProfileDocumentAsset;
use App\Models\User;
use App\Services\Documents\ApplyPassportDateOfBirth;
use App\Services\Documents\ExtractPassportDateOfBirth;
use App\Support\Documents\PassportDobExtraction;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

class BackfillPassportDateOfBirthCommand extends Command
{
    protected $signature = 'profiles:backfill-passport-dob
                            {--dry-run : Preview changes without saving (default when --apply absent)}
                            {--apply : Persist extracted DOB / flags}
                            {--user= : Limit to one candidate user id}
                            {--limit=100 : Max applicants to process}
                            {--chunk=25 : Query chunk size}
                            {--only-null : Only profiles with null date_of_birth (default true)}
                            {--upgrade-weaker : Also overwrite non-manual weaker sources when extract is mrz/passport}
                            {--with-llm : Passport-slot LLM when MRZ/heuristic miss (costly)}';

    protected $description = 'Backfill profiles.date_of_birth from stored passport files (MRZ preferred; never invents)';

    public function __construct(
        private readonly ExtractPassportDateOfBirth $extractPassportDateOfBirth,
        private readonly ApplyPassportDateOfBirth $applyPassportDateOfBirth,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $dryRun = ! $apply || (bool) $this->option('dry-run');
        if ($apply && $this->option('dry-run')) {
            $dryRun = true;
            $this->warn('--dry-run wins over --apply; no writes.');
        }

        $userOption = $this->option('user');
        $userId = is_numeric($userOption) ? (int) $userOption : null;
        $limit = max(1, (int) $this->option('limit'));
        $chunk = max(1, (int) $this->option('chunk'));
        $withLlm = (bool) $this->option('with-llm');
        $upgradeWeaker = (bool) $this->option('upgrade-weaker');

        // Default: only-null. --upgrade-weaker expands the selection; --only-null forces null-only.
        $onlyNull = ! $upgradeWeaker;
        if ($this->input->hasParameterOption('--only-null')) {
            $onlyNull = true;
        }

        $passportUserIds = ProfileDocumentAsset::query()
            ->where('kind', DocumentAssetKind::Passport->value)
            ->distinct()
            ->pluck('user_id');

        $query = Profile::query()
            ->whereIn('user_id', $passportUserIds)
            ->orderBy('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        if ($onlyNull) {
            $query->whereNull('date_of_birth');
        } elseif ($upgradeWeaker) {
            $query->where(function (Builder $inner): void {
                $inner->whereNull('date_of_birth')
                    ->orWhereNull('date_of_birth_source')
                    ->orWhereNotIn('date_of_birth_source', [
                        PassportDobExtraction::SOURCE_MANUAL,
                        PassportDobExtraction::SOURCE_MRZ,
                    ]);
            });
        }

        $scanned = 0;
        $counts = [
            'fill' => 0,
            'upgrade' => 0,
            'flag' => 0,
            'skip' => 0,
            'protected' => 0,
            'error' => 0,
        ];

        $allowUpgrade = $upgradeWeaker || $onlyNull;

        $query->chunkById($chunk, function ($profiles) use (
            $dryRun,
            $limit,
            $withLlm,
            $allowUpgrade,
            &$scanned,
            &$counts,
        ): bool {
            foreach ($profiles as $profile) {
                if ($scanned >= $limit) {
                    return false;
                }
                $scanned++;

                /** @var Profile $profile */
                try {
                    $user = User::query()->find($profile->user_id);
                    if ($user === null) {
                        $counts['skip']++;
                        $this->line(sprintf('user_id=%d action=skip reason=no_user%s', $profile->user_id, $dryRun ? ' [dry-run]' : ''));

                        continue;
                    }

                    $extraction = $this->extractPassportDateOfBirth->fromUserPassport($user, $withLlm);
                    $oldDob = $profile->date_of_birth?->format('Y-m-d') ?? 'null';
                    $oldSource = is_string($profile->date_of_birth_source) ? $profile->date_of_birth_source : 'null';
                    // Fill null always; overwrite weaker only when --upgrade-weaker.
                    $doUpgrade = $profile->date_of_birth === null || $allowUpgrade;

                    $target = $profile;
                    if ($dryRun) {
                        $target = $profile->replicate();
                        $target->exists = true;
                        $target->id = $profile->id;
                        $target->user_edited_fields = $profile->user_edited_fields;
                    }

                    $result = $this->applyPassportDateOfBirth->apply(
                        $target,
                        $extraction,
                        upgradeWeaker: $doUpgrade,
                        save: ! $dryRun,
                    );

                    $action = $result['action'];
                    $counts[$action] = ($counts[$action] ?? 0) + 1;
                    $this->line(sprintf(
                        'user_id=%d action=%s old=%s/%s new=%s/%s flag=%s%s',
                        $profile->user_id,
                        $action,
                        $oldDob,
                        $oldSource,
                        $result['date_of_birth'] ?? 'null',
                        $result['source'] ?? 'null',
                        is_array($result['flag'] ?? null) ? ($result['flag']['code'] ?? 'null') : 'null',
                        $dryRun ? ' [dry-run]' : ' [apply]',
                    ));
                } catch (Throwable $e) {
                    $counts['error']++;
                    $this->error(sprintf(
                        'user_id=%d action=error message=%s',
                        $profile->user_id,
                        $e->getMessage(),
                    ));
                }
            }

            return $scanned < $limit;
        });

        $this->info(sprintf(
            'Scanned %d (fill=%d upgrade=%d flag=%d skip=%d protected=%d error=%d) (%s).',
            $scanned,
            $counts['fill'],
            $counts['upgrade'],
            $counts['flag'],
            $counts['skip'],
            $counts['protected'],
            $counts['error'],
            $dryRun ? 'dry-run' : 'applied',
        ));

        return self::SUCCESS;
    }
}
