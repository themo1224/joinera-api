<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Support\SanitizeProfileFreeText;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class SanitizeProfileFreeTextCommand extends Command
{
    protected $signature = 'profiles:sanitize-free-text
                            {--dry-run : Preview changes without saving (default behavior when neither --dry-run nor --apply)}
                            {--apply : Persist sanitized about / work_residence_note}
                            {--user= : Limit to one candidate user id}
                            {--limit=100 : Max profiles to scan}';

    protected $description = 'Strip form/UI junk from profile about and work_residence_note (safe, heuristic-matched only)';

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

        $query = Profile::query()
            ->where(function (Builder $inner): void {
                $inner->whereNotNull('about')
                    ->orWhereNotNull('work_residence_note');
            })
            ->orderBy('id');

        if ($userId !== null) {
            $query->where('user_id', $userId);
        }

        $scanned = 0;
        $matched = 0;
        $changed = 0;

        $query->chunkById(50, function ($profiles) use ($dryRun, $limit, &$scanned, &$matched, &$changed): bool {
            foreach ($profiles as $profile) {
                if ($scanned >= $limit) {
                    return false;
                }
                $scanned++;

                /** @var Profile $profile */
                $about = is_string($profile->about) ? $profile->about : null;
                $note = is_string($profile->work_residence_note) ? $profile->work_residence_note : null;

                $looksJunk = ($about !== null && SanitizeProfileFreeText::isFormJunkBlob($about))
                    || ($note !== null && SanitizeProfileFreeText::isFormJunkBlob($note))
                    || ($about !== null && preg_match('/nicht\s*ausgew[äa]hlt/iu', $about) === 1)
                    || ($note !== null && preg_match('/nicht\s*ausgew[äa]hlt/iu', $note) === 1);

                if (! $looksJunk) {
                    continue;
                }

                $matched++;
                $pair = SanitizeProfileFreeText::sanitizePair($about, $note);
                $newAbout = $pair['about'];
                $newNote = $pair['work_residence_note'];

                if ($newAbout === $about && $newNote === $note) {
                    continue;
                }

                $changed++;
                $this->line(sprintf(
                    'user_id=%d profile_id=%d%s',
                    $profile->user_id,
                    $profile->id,
                    $dryRun ? ' [dry-run]' : ' [apply]',
                ));
                $this->line('  about before: '.$this->snippet($about));
                $this->line('  about after:  '.$this->snippet($newAbout));
                $this->line('  note before:  '.$this->snippet($note));
                $this->line('  note after:   '.$this->snippet($newNote));

                if (! $dryRun) {
                    $profile->about = $newAbout;
                    $profile->work_residence_note = $newNote;
                    $profile->save();
                }
            }

            return $scanned < $limit;
        });

        $this->info(sprintf(
            'Scanned %d, junk-matched %d, would-change/changed %d (%s).',
            $scanned,
            $matched,
            $changed,
            $dryRun ? 'dry-run' : 'applied',
        ));

        return self::SUCCESS;
    }

    private function snippet(?string $value): string
    {
        if ($value === null || $value === '') {
            return '(empty)';
        }

        $oneLine = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_strlen($oneLine) > 160 ? mb_substr($oneLine, 0, 157).'...' : $oneLine;
    }
}
