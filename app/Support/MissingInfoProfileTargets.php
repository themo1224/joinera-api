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
        if (
            preg_match('/\b(schulabschluss|graduation|abschlussart|höchster\s+schulabschluss)\b/u', $hay) === 1
            && preg_match('/deutschland\s+gemacht|gemacht\?/u', $hay) !== 1
        ) {
            return ['education'];
        }
        if (
            preg_match('/\b(ausbildungsbeginn|beginn\s+der\s+ausbildung|start\s+der\s+ausbildung|eintrittstermin|available\s*from|verfügbar\s*ab)\b/u', $hay) === 1
        ) {
            return ['available_from'];
        }
        if (
            preg_match('/\b(schwerbehinder|disability|behindertenausweis)\b/u', $hay) === 1
            || preg_match('/\b(bevorzugter\s+standort|welchem\s+standort|welchen\s+standort|standort\s+interess)\b/u', $hay) === 1
            || preg_match('/\b(beschäftigung\s+bei|bereits\s+beschäftigt|already\s+employ|beim\s+arbeitgeber)\b/u', $hay) === 1
        ) {
            return ['about'];
        }
        if (preg_match('/\b(betreff|subject)\b/u', $hay) === 1) {
            return ['about'];
        }
        // Login credentials — never Staff About; worker remaps to login_wall Take over.
        if (self::isCredentialLabel($label)) {
            return [];
        }
        // Job-board filters / captcha — Take over or skip; never About Label:value.
        if (self::isNonProfileMissingLabel($label)) {
            return [];
        }
        if (self::isUnmappedLabel($label)) {
            return [];
        }

        return ['about'];
    }

    /**
     * Job listing filters and captcha — not Staff profile Need fields.
     */
    public static function isNonProfileMissingLabel(string $label): bool
    {
        $hay = mb_strtolower(trim($label));
        $hay = preg_replace('/[*：:]+/u', ' ', $hay) ?? $hay;
        $hay = preg_replace('/\s+/u', ' ', trim($hay)) ?? $hay;
        if ($hay === '') {
            return false;
        }

        if (preg_match('/filter-label|tx_dwfbjobs|dwfbjobs|\[filter\]\[|v-0-filter-label/iu', $hay) === 1) {
            return true;
        }

        // Job-board search widgets / upload a11y chrome — never Staff About inputs.
        if (preg_match('/stichwortsuche|keyword\s*search|suchbegriff/iu', $hay) === 1) {
            return true;
        }
        if (self::isA11yChromeLabel($label)) {
            return true;
        }

        if (preg_match(
            '/captcha|sicherheitsabfrage|sicherheitszeichen|recaptcha|spamschutz|abgebildeten\s+zeichen/iu',
            $hay,
        ) === 1) {
            return true;
        }

        return preg_match('/sicherheitsabfrage\s*\(\s*captcha\s*\)/iu', $hay) === 1;
    }

    /**
     * Screen-reader / upload instruction text mistaken for a form question.
     */
    public static function isA11yChromeLabel(string $label): bool
    {
        $hay = trim($label);
        if ($hay === '') {
            return false;
        }

        return preg_match(
            '/drücken\s+sie\s+die\s+eingabetaste|press\s+(enter|the\s+enter)|um\s+das\s+dokument\s+hochzuladen|to\s+upload\s+the\s+document|Datei\s+hierher\s+ziehen|drag\s+(and\s+)?drop\s+(a\s+)?file/iu',
            $hay,
        ) === 1;
    }

    /**
     * Username / password / portal login labels — not profile Need fields.
     */
    public static function isCredentialLabel(string $label): bool
    {
        $hay = mb_strtolower(trim($label));
        $hay = preg_replace('/[*：:]+/u', ' ', $hay) ?? $hay;
        $hay = preg_replace('/\s+/u', ' ', trim($hay)) ?? $hay;
        if ($hay === '') {
            return false;
        }
        if (preg_match('/\b(passwort|password|passwd|kennwort|passwortwiederholung|password\s*confirm|confirm\s*password|repeat\s*password|passwort\s*wiederholen)\b/u', $hay) === 1) {
            return true;
        }

        return preg_match('/\b(username|user\s*name|benutzername|benutzer|login|user[\s_-]?id|userid|kennung|sap[\s_-]?alias)\b/u', $hay) === 1;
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
        // Opaque ui-id / ATS machine codes (raw or humanized) — Staff paste / Take over path.
        if (preg_match('/^ui-id-\d+$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^custom_attribute_\d+$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^form_data\d*$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^label[_-]?lg[_-]?[a-z0-9_]+$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^label_[a-z]{1,6}_\w+$/u', $hay) === 1 && preg_match('/[äöüß]/u', $hay) !== 1) {
            return true;
        }
        if (preg_match('/^form$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^empty_required_select$/u', $hay) === 1) {
            return true;
        }
        if (preg_match('/^required (field|dropdown)$/u', $hay) === 1) {
            return true;
        }

        $letters = preg_replace('/[^\p{L}]+/u', '', $hay) ?? '';

        return $letters === '' && preg_match('/\d/u', $hay) === 1;
    }

    /**
     * Trap machine codes / opaque DOM ids that must not be shown raw to Staff.
     */
    public static function isWeakLabel(string $label): bool
    {
        $hay = trim($label);
        if ($hay === '') {
            return true;
        }
        if (preg_match('/^(empty_required_select|empty_required_hidden|aria-invalid|form_validation|required(\s+fields?|\s+selects?)?|select|field|hidden|form)$/iu', $hay) === 1) {
            return true;
        }
        if (preg_match('/^placeholder:/iu', $hay) === 1) {
            return true;
        }
        if (preg_match('/^ui-id-\d+$/iu', $hay) === 1) {
            return true;
        }
        if (preg_match('/^custom_attribute_\d+$/iu', $hay) === 1) {
            return true;
        }
        if (preg_match('/^form_data\d*$/iu', $hay) === 1) {
            return true;
        }
        if (self::isA11yChromeLabel($hay)) {
            return true;
        }

        return false;
    }

    /**
     * Turn stop_reason / form_plan fragments into Staff-readable Need labels.
     */
    public static function humanizeLabel(string $label): string
    {
        $raw = trim($label);
        if ($raw === '') {
            return '';
        }
        if (self::isA11yChromeLabel($raw) || self::isNonProfileMissingLabel($raw)) {
            return '';
        }
        if (preg_match('/^empty_required_select$/iu', $raw) === 1) {
            return 'Required dropdown';
        }
        if (preg_match('/^empty_required_hidden$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^aria-invalid$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^form$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^placeholder:/iu', $raw) === 1) {
            $inner = trim(substr($raw, strlen('placeholder:')));
            if (
                $inner !== ''
                && mb_strlen($inner) <= 60
                && preg_match('/bitte\s*w[äa]hlen|please\s*select|wählen\s*sie|nicht\s*ausgew/iu', $inner) !== 1
            ) {
                return $inner;
            }

            return 'Required dropdown';
        }
        if (preg_match('/^ui-id-\d+$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^custom_attribute_\d+$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^form_data\d*$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^label[_-]?lg[_-]?[a-z0-9_]+$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^label_[a-z]{1,6}_\w+$/iu', $raw) === 1 && preg_match('/[äöüß]/u', $raw) !== 1) {
            return 'Required field';
        }
        if (preg_match('/^required(\s+fields?|\s+selects?)?$/iu', $raw) === 1) {
            return 'Required field';
        }
        if (preg_match('/^powermail_field_(.+)$/iu', $raw, $m) === 1) {
            return self::humanizeTechnicalToken($m[1]);
        }
        if (preg_match('/tx_powermail_pi1\[field\]\[([^\]]+)\]/iu', $raw, $m) === 1) {
            return self::humanizeTechnicalToken($m[1]);
        }

        // Inspect often glues the control type onto the visible label.
        $stripped = preg_replace(
            '/\s+(multiselect|select-one|select|dropdown|checkbox|radio|textarea|fileinput|file)$/iu',
            '',
            $raw,
        ) ?? $raw;
        $stripped = trim(preg_replace('/\s+/u', ' ', $stripped) ?? $stripped);
        if ($stripped !== '' && strcasecmp($stripped, $raw) !== 0) {
            return $stripped;
        }

        return $raw;
    }

    /**
     * @internal
     */
    public static function humanizeTechnicalToken(string $token): string
    {
        $t = trim($token);
        if ($t === '') {
            return 'Required field';
        }
        if (preg_match('/^ui-id-\d+$/iu', $t) === 1) {
            return 'Required field';
        }
        // Opaque ATS ids — never "Custom attribute 5099531" style titles.
        if (
            preg_match('/^custom_attribute_\d+$/iu', $t) === 1
            || preg_match('/^form_data\d*$/iu', $t) === 1
            || preg_match('/^form$/iu', $t) === 1
        ) {
            return 'Required field';
        }
        // Captcha is Take-over only — never a Staff About title.
        if (preg_match('/sicherheit|captcha|abfrage|spam|recaptcha/iu', $t) === 1) {
            return '';
        }
        if (preg_match('/zeugnis/iu', $t) === 1) {
            return 'Zeugnis';
        }
        if (preg_match('/lebenslauf|\bcv\b|resume/iu', $t) === 1) {
            return 'Lebenslauf';
        }
        if (preg_match('/anschreiben|motivation|cover/iu', $t) === 1) {
            return 'Anschreiben';
        }
        if (preg_match('/foto|photo|passbild/iu', $t) === 1) {
            return 'Foto';
        }
        $spaced = preg_replace('/[_-]+/u', ' ', $t) ?? $t;
        $spaced = preg_replace('/([a-zäöüß])([A-ZÄÖÜ])/u', '$1 $2', $spaced) ?? $spaced;
        $spaced = trim(preg_replace('/\s+/u', ' ', $spaced) ?? $spaced);
        if ($spaced === '') {
            return 'Required field';
        }

        return mb_strtoupper(mb_substr($spaced, 0, 1)).mb_substr($spaced, 1);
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
        $seen = [];
        foreach (explode('|', $part) as $chunk) {
            $label = trim($chunk);
            if (
                $label === ''
                || self::isCredentialLabel($label)
                || self::isNonProfileMissingLabel($label)
            ) {
                continue;
            }
            $human = self::humanizeLabel($label);
            if (
                $human === ''
                || self::isCredentialLabel($human)
                || self::isNonProfileMissingLabel($human)
            ) {
                continue;
            }
            $key = mb_strtolower($human);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $labels[] = $human;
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
