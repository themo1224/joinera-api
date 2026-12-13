<?php

namespace App\Support;

/**
 * Milestone 2 — map missing form labels → Staff profile field keys to highlight.
 * Mirrors browser-worker form-match.profileTargetsForMissingLabel (never invents values).
 */
final class MissingInfoProfileTargets
{
    /**
     * @return list<string>
     */
    public static function forLabel(string $label): array
    {
        $hay = mb_strtolower(trim($label));

        if (preg_match('/\b(telefon|phone|handy|mobil|mobile|tel|handynummer)\b/u', $hay) === 1) {
            return ['phone'];
        }
        if (preg_match('/\b(plz|zip|postcode|postal|postleitzahl)\b/u', $hay) === 1) {
            return ['postal_code'];
        }
        if (
            (
                preg_match('/\b(stadt|city|wohnort)\b/u', $hay) === 1
                || preg_match('/(^|[^a-zäöüß])ort([^a-zäöüß]|$)/u', $hay) === 1
            )
            && preg_match('/\b(stra[sß]e|street|adresse|address|hausnummer|postleitzahl|plz|postal)\b/u', $hay) !== 1
        ) {
            return ['residence_city'];
        }
        if (preg_match('/\b(hausnummer|house\s*number|street\s*number)\b/u', $hay) === 1
            && preg_match('/\b(stra[sß]e|street)\b/u', $hay) === 1) {
            return ['street', 'house_number'];
        }
        if (preg_match('/\b(hausnummer|house\s*number|street\s*number)\b/u', $hay) === 1) {
            return ['house_number'];
        }
        if (preg_match('/\b(adresse|address|stra[sß]e|street)\b/u', $hay) === 1) {
            return ['street', 'house_number', 'postal_code', 'residence_city'];
        }
        if (preg_match('/\b(motivation|über\s*mich|ueber\s*mich|about|anschreiben|nachricht|mitteilung|bemerkung|message|kommentar)\b/u', $hay) === 1) {
            return ['about'];
        }
        // Milestone 3 — Interessen / Stärken / Hobbies → Staff About (skills silent prefer-if-present).
        if (preg_match('/\b(interesse|interessen|interest|hobb(?:y|ies)|stärken|staerken|strengths|soft\s*skills?)\b/u', $hay) === 1) {
            return ['about'];
        }
        if (preg_match('/\b(wunschberuf|occupation|preferred\s*occupation|berufswunsch)\b/u', $hay) === 1) {
            return ['preferred_occupation'];
        }
        if (preg_match('/\b(aufenthalt|visa|residence|work\s*permit|arbeitserlaubnis)\b/u', $hay) === 1) {
            return ['work_residence_note'];
        }
        if (preg_match('/staatsangeh[öo]rigkeit|nationalit[äa]t|citizenship/u', $hay) === 1) {
            return ['work_residence_note'];
        }
        if (preg_match('/\b(betreff|subject)\b/u', $hay) === 1) {
            return ['about'];
        }
        if (self::isUnmappedLabel($label)) {
            return [];
        }

        return ['about'];
    }

    /**
     * Opaque form control ids (e.g. antworten[298]) with no Staff column.
     */
    public static function isUnmappedLabel(string $label): bool
    {
        $hay = mb_strtolower(trim($label));
        $hay = rtrim($hay, " \t*");
        if ($hay === '') {
            return false;
        }
        if (preg_match('/^antworten\[\d+\]$/u', $hay) === 1) {
            return true;
        }

        $letters = preg_replace('/[^\p{L}]+/u', '', $hay) ?? '';

        return $letters === '' && preg_match('/\d/u', $hay) === 1;
    }

    /**
     * @param  list<string>  $labels
     * @return list<string>
     */
    public static function unmappedLabels(array $labels): array
    {
        $out = [];
        foreach ($labels as $label) {
            if (self::isUnmappedLabel($label)) {
                $out[] = $label;
            }
        }

        return $out;
    }

    /**
     * Parse `missing_info:A|B` stop reason into human labels.
     *
     * @return list<string>
     */
    public static function labelsFromStopReason(?string $stopReason): array
    {
        $raw = trim((string) $stopReason);
        if (! str_starts_with(strtolower($raw), 'missing_info:')) {
            return [];
        }
        $part = trim(substr($raw, strlen('missing_info:')));
        if ($part === '' || strcasecmp($part, 'required') === 0) {
            return [];
        }

        $labels = [];
        foreach (explode('|', $part) as $chunk) {
            $label = trim($chunk);
            if ($label !== '') {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    /**
     * Union of profile targets for labels, optionally preferring worker form_plan.missing[].
     *
     * @param  list<string>  $labels
     * @param  array<string, mixed>|null  $formPlan
     * @return list<string>
     */
    public static function targetsFor(array $labels, ?array $formPlan = null): array
    {
        $fromPlan = [];
        $missing = is_array($formPlan['missing'] ?? null) ? $formPlan['missing'] : [];
        foreach ($missing as $row) {
            if (! is_array($row)) {
                continue;
            }
            $targets = $row['profile_targets'] ?? null;
            if (! is_array($targets)) {
                continue;
            }
            foreach ($targets as $t) {
                if (is_string($t) && $t !== '') {
                    $fromPlan[$t] = true;
                }
            }
        }
        if ($fromPlan !== []) {
            return array_keys($fromPlan);
        }

        $out = [];
        foreach ($labels as $label) {
            foreach (self::forLabel($label) as $t) {
                $out[$t] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * Build admin deep-link path+query for applicant profile highlight.
     *
     * @param  list<string>  $labels
     * @param  list<string>  $targets
     */
    public static function profileHref(int $applicantId, array $labels, array $targets): string
    {
        $need = implode('|', $labels);
        $highlight = implode(',', $targets);
        $query = http_build_query(array_filter([
            'need' => $need !== '' ? $need : null,
            'highlight' => $highlight !== '' ? $highlight : 'about',
        ], static fn ($v) => $v !== null && $v !== ''));

        return '/dashboard/applicants/'.$applicantId.($query !== '' ? '?'.$query : '');
    }
}
