<?php

namespace App\Support;

use App\Enums\ApplyAttemptKind;
use App\Models\BlockEvent;

/**
 * Plan 31 — map machine stop/challenge codes to Staff-readable labels.
 * Worker keeps raw detail; ops payloads expose failureCode + failureLabel.
 */
final class ModeBFailureCatalog
{
    /**
     * @return array{
     *     code: string,
     *     labelEn: string,
     *     labelDe: string,
     *     severity: 'info'|'warn'|'hard'|'block',
     *     needsHelp: bool
     * }
     */
    public static function resolve(?string $stopReason, ?ApplyAttemptKind $kind = null): array
    {
        $raw = trim((string) $stopReason);
        if ($raw === '') {
            return self::entry(
                code: $kind?->value ?? 'unknown',
                labelEn: self::kindFallbackEn($kind),
                labelDe: self::kindFallbackDe($kind),
                severity: self::kindSeverity($kind),
                needsHelp: $kind === ApplyAttemptKind::Challenge,
            );
        }

        if (str_starts_with(strtolower($raw), 'missing_info:')) {
            $labels = trim(substr($raw, strlen('missing_info:')));
            $parts = [];
            foreach (explode('|', $labels) as $chunk) {
                $label = trim($chunk);
                if ($label === '') {
                    continue;
                }
                $parts[] = MissingInfoProfileTargets::humanizeLabel($label);
            }
            $parts = array_values(array_filter($parts, static fn ($s) => $s !== ''));
            $pretty = $parts !== [] ? implode(', ', $parts) : 'Required field';

            return self::entry(
                code: 'missing_info',
                labelEn: 'Need: '.$pretty,
                labelDe: 'Benötigt: '.$pretty,
                severity: 'hard',
                needsHelp: true,
            );
        }

        if (preg_match('/^external_apply:(https?:\/\/\S+)$/i', $raw, $m) === 1) {
            return self::entry(
                code: 'external_apply',
                labelEn: 'Company sent us to an external apply page',
                labelDe: 'Firma leitet auf externe Bewerbungsseite weiter',
                severity: 'hard',
                needsHelp: true,
            );
        }

        $key = strtolower($raw);
        $known = self::map()[$key] ?? null;
        if ($known !== null) {
            return self::elevateForKind($known, $kind);
        }

        // Prefix-style worker details (navigation_failed:…).
        if (str_contains($key, ':')) {
            $prefix = explode(':', $key, 2)[0];
            $knownPrefix = self::map()[$prefix] ?? null;
            if ($knownPrefix !== null) {
                return self::elevateForKind(array_merge($knownPrefix, ['code' => $prefix]), $kind);
            }
        }

        return self::entry(
            code: $key,
            labelEn: 'Apply stopped ('.$raw.')',
            labelDe: 'Bewerbung gestoppt ('.$raw.')',
            severity: self::kindSeverity($kind),
            needsHelp: $kind === ApplyAttemptKind::Challenge,
        );
    }

    /**
     * Challenge attempts are Staff pauses even when the raw stop_reason is a soft-retry code.
     *
     * @param  array{code: string, labelEn: string, labelDe: string, severity: string, needsHelp: bool}  $entry
     * @return array{code: string, labelEn: string, labelDe: string, severity: string, needsHelp: bool}
     */
    private static function elevateForKind(array $entry, ?ApplyAttemptKind $kind): array
    {
        if ($kind !== ApplyAttemptKind::Challenge) {
            return $entry;
        }

        $entry['severity'] = 'block';
        $entry['needsHelp'] = true;

        return $entry;
    }

    /**
     * Block-event observed_kind → Staff label (Plan 31 + blocks list).
     *
     * @return array{code: string, labelEn: string, labelDe: string, severity: string, needsHelp: bool}
     */
    public static function forBlockKind(string $observedKind): array
    {
        $key = strtolower(trim($observedKind));

        return self::map()[$key] ?? self::entry(
            code: $key !== '' ? $key : 'unknown_block',
            labelEn: 'Company site needs Staff help',
            labelDe: 'Firmenseite braucht Staff-Hilfe',
            severity: 'block',
            needsHelp: true,
        );
    }

    /**
     * @return array<string, array{code: string, labelEn: string, labelDe: string, severity: string, needsHelp: bool}>
     */
    private static function map(): array
    {
        return [
            BlockEvent::KIND_CAPTCHA => self::entry(
                'captcha',
                'Captcha blocked the apply — Staff must finish',
                'Captcha blockiert die Bewerbung — Staff muss fertigstellen',
                'block',
                true,
            ),
            BlockEvent::KIND_TWO_FACTOR => self::entry(
                'two_factor',
                'Login code / 2FA required — Staff must finish',
                'Login-Code / 2FA nötig — Staff muss fertigstellen',
                'block',
                true,
            ),
            BlockEvent::KIND_LOGIN_WALL => self::entry(
                'login_wall',
                'Company requires an account login',
                'Firma verlangt einen Account-Login',
                'block',
                true,
            ),
            BlockEvent::KIND_COOKIE_WALL => self::entry(
                'cookie_wall',
                'Cookie banner could not be dismissed',
                'Cookie-Banner ließ sich nicht schließen',
                'block',
                true,
            ),
            BlockEvent::KIND_SITE_BLOCKER => self::entry(
                'site_blocker',
                'This company site has a blocker — Staff must finish',
                'Diese Firmenseite hat einen Blocker — Staff muss fertigstellen',
                'block',
                true,
            ),
            BlockEvent::KIND_MISSING_INFO => self::entry(
                'missing_info',
                'Need: candidate profile fields — open profile, fill, then retry',
                'Benötigt: Bewerberprofil-Felder — Profil öffnen, ausfüllen, dann erneut versuchen',
                'block',
                true,
            ),
            'soft_signup_failed' => self::entry(
                'soft_signup_failed',
                'Automatic account signup failed',
                'Automatische Konto-Registrierung fehlgeschlagen',
                'block',
                true,
            ),
            'missing_apply_email' => self::entry(
                'missing_apply_email',
                'No GMX apply email available for signup',
                'Keine GMX-Bewerbungs-E-Mail für Registrierung',
                'block',
                true,
            ),
            'not_simple_signup' => self::entry(
                'not_simple_signup',
                'Signup page is too complex for automation',
                'Registrierungsseite zu komplex für Automation',
                'block',
                true,
            ),
            'missing_company_apply_url' => self::entry(
                'missing_company_apply_url',
                'No company apply page available',
                'Keine Firmen-Bewerbungsseite verfügbar',
                'hard',
                false,
            ),
            'board_only_apply_url' => self::entry(
                'board_only_apply_url',
                'No company apply page — board-only link',
                'Keine Firmen-Bewerbungsseite — nur Board-Link',
                'hard',
                false,
            ),
            'homepage_only_apply_url' => self::entry(
                'homepage_only_apply_url',
                'No company apply page — homepage only',
                'Keine Firmen-Bewerbungsseite — nur Startseite',
                'hard',
                false,
            ),
            'weak_company_apply_url' => self::entry(
                'weak_company_apply_url',
                'No company apply page — saved URL is too weak',
                'Keine Firmen-Bewerbungsseite — gespeicherte URL ist zu schwach',
                'hard',
                false,
            ),
            'search_results_apply_url' => self::entry(
                'search_results_apply_url',
                'No company apply page — job search/index URL',
                'Keine Firmen-Bewerbungsseite — Stellen-Such-/Index-URL',
                'hard',
                false,
            ),
            'static_download_apply_url' => self::entry(
                'static_download_apply_url',
                'No company apply page — brochure/PDF download link',
                'Keine Firmen-Bewerbungsseite — Broschüren-/PDF-Download',
                'hard',
                false,
            ),
            'apply_url_not_found' => self::entry(
                'apply_url_not_found',
                'Company apply page not found (404/410)',
                'Firmen-Bewerbungsseite nicht gefunden (404/410)',
                'hard',
                false,
            ),
            'profile_not_approved' => self::entry(
                'profile_not_approved',
                'Candidate profile is not approved yet',
                'Bewerberprofil noch nicht freigegeben',
                'hard',
                false,
            ),
            'profile_incomplete' => self::entry(
                'profile_incomplete',
                'Candidate profile is missing required apply fields',
                'Bewerberprofil unvollständig für Bewerbung',
                'hard',
                false,
            ),
            'mailbox_not_ready' => self::entry(
                'mailbox_not_ready',
                'GMX apply mailbox is not ready',
                'GMX-Bewerbungs-Postfach nicht bereit',
                'hard',
                false,
            ),
            'no_healthy_site' => self::entry(
                'no_healthy_site',
                'Board login identity is paused or missing',
                'Board-Login-Identität pausiert oder fehlt',
                'hard',
                false,
            ),
            'identity_mismatch' => self::entry(
                'identity_mismatch',
                'Browser worker returned a different candidate',
                'Browser-Worker lieferte anderen Bewerber',
                'hard',
                false,
            ),
            'missing_artifacts' => self::entry(
                'missing_artifacts',
                'CV or cover letter PDF is missing',
                'Lebenslauf oder Anschreiben-PDF fehlt',
                'hard',
                false,
            ),
            'empty_document_upload' => self::entry(
                'empty_document_upload',
                'CV or cover letter was not accepted on a present form slot (empty or site rejected upload)',
                'Lebenslauf oder Anschreiben auf vorhandenem Feld nicht übernommen (leer oder vom Portal abgelehnt)',
                'hard',
                false,
            ),
            'missing_profile_document' => self::entry(
                'missing_profile_document',
                'Required profile document (passport/language/education) is missing for upload',
                'Erforderliches Profildokument (Pass/Sprache/Abschluss) fehlt für Upload',
                'hard',
                false,
            ),
            'step_nav_not_found' => self::entry(
                'step_nav_not_found',
                'Could not find Next/Submit on this step (will retry)',
                'Weiter/Absenden auf diesem Schritt nicht gefunden (Retry)',
                'warn',
                false,
            ),
            'entry_cta_miss' => self::entry(
                'entry_cta_miss',
                'Apply entry button present but form was not entered (will retry)',
                'Bewerbungs-Einstieg sichtbar, Formular nicht erreicht (Retry)',
                'warn',
                false,
            ),
            'ats_handoff_unadopted' => self::entry(
                'ats_handoff_unadopted',
                'Left company page for an ATS host but could not continue on it (will retry)',
                'Zur ATS-Seite gewechselt, dort nicht fortgesetzt (Retry)',
                'warn',
                false,
            ),
            'ats_form_not_ready' => self::entry(
                'ats_form_not_ready',
                'Opened the ATS apply page but the form wizard was not ready yet (will retry)',
                'ATS-Bewerbungsseite geöffnet, Formular-Wizard noch nicht bereit (Retry)',
                'warn',
                false,
            ),
            'cross_origin_target_ignored' => self::entry(
                'cross_origin_target_ignored',
                'Apply opened in another origin/tab that we did not adopt (will retry)',
                'Bewerbung in anderem Tab/Origin geöffnet — nicht übernommen (Retry)',
                'warn',
                false,
            ),
            'site_blocker' => self::entry(
                'site_blocker',
                'This company site has a blocker — Staff must finish',
                'Diese Firmenseite hat einen Blocker — Staff muss fertigstellen',
                'block',
                true,
            ),
            'agent_stuck' => self::entry(
                'agent_stuck',
                'Apply agent stuck on the same page/scene — Staff must finish',
                'Apply-Agent steckt auf derselben Seite/Szene fest — Staff muss fertigstellen',
                'block',
                true,
            ),
            'agent_stop_hard' => self::entry(
                'agent_stop_hard',
                'Apply agent stopped on this company form — Take over the live browser or finish by hand',
                'Apply-Agent hat auf diesem Firmenformular gestoppt — Live-Browser übernehmen oder manuell fertigstellen',
                'block',
                true,
            ),
            'agent_budget_exhausted' => self::entry(
                'agent_budget_exhausted',
                'Apply AI budget exhausted before the form was completed — Staff must finish',
                'Apply-KI-Budget erschöpft bevor das Formular fertig war — Staff muss fertigstellen',
                'block',
                true,
            ),
            'max_steps_exceeded' => self::entry(
                'max_steps_exceeded',
                'Multi-step form exceeded step limit (will retry)',
                'Mehrstufiges Formular überschreitet Schrittlimit (Retry)',
                'warn',
                false,
            ),
            'confirmation_not_found' => self::entry(
                'confirmation_not_found',
                'Submit clicked, but no thank-you / received proof was found yet (will auto-retry)',
                'Absenden geklickt, aber noch kein Danke-/Eingangs-Nachweis (automatischer Retry)',
                'warn',
                false,
            ),
            'confirmation_ambiguous' => self::entry(
                'confirmation_ambiguous',
                'Submit clicked, but thank-you detection was unclear (will auto-retry)',
                'Absenden geklickt, Danke-Erkennung unklar (automatischer Retry)',
                'warn',
                false,
            ),
            'already_applied' => self::entry(
                'already_applied',
                'Company says this candidate already applied (or soft-rejected a duplicate)',
                'Firma meldet: Bewerbung liegt bereits vor (oder Soft-Reject bei Doppelbewerbung)',
                'hard',
                false,
            ),
            'other' => self::entry(
                'other',
                'AI page judge found no thank-you and no clear next action (honest stop)',
                'KI-Seitenurteil: keine Danke-Seite und kein klarer nächster Schritt (ehrlicher Stopp)',
                'hard',
                false,
            ),
            'page_unclear' => self::entry(
                'page_unclear',
                'AI page judge: not a captcha/login wall yet — will auto-retry navigation',
                'KI-Seitenurteil: noch keine Captcha-/Login-Wand — Navigation wird erneut versucht',
                'warn',
                false,
            ),
            'form_still_open' => self::entry(
                'form_still_open',
                'Submit clicked, but no thank-you page yet — apply form still visible (will auto-retry)',
                'Absenden geklickt, aber noch keine Danke-Seite — Formular noch sichtbar (automatischer Retry)',
                'warn',
                false,
            ),
            'form_validation' => self::entry(
                'form_validation',
                'Company form still has required/invalid fields (e.g. message too long) after submit (will auto-retry)',
                'Firmenformular hat nach Absenden noch Pflicht-/Fehlerfelder (z. B. Nachricht zu lang) (automatischer Retry)',
                'warn',
                false,
            ),
            'worker_timeout' => self::entry(
                'worker_timeout',
                'Company browser worker timed out — no response (will retry)',
                'Firmen-Browser-Worker Zeitüberschreitung — keine Antwort (Retry)',
                'warn',
                false,
            ),
            'stale_applying' => self::entry(
                'stale_applying',
                'Apply stuck in flight with no progress — paused for Staff',
                'Bewerbung hing ohne Fortschritt — für Staff pausiert',
                'block',
                true,
            ),
            'stale_claim' => self::entry(
                'stale_claim',
                'Apply attempt was abandoned mid-flight (reclaimed)',
                'Bewerbungsversuch mitten im Lauf abgebrochen (zurückgeholt)',
                'warn',
                false,
            ),
            'navigation_timeout' => self::entry(
                'navigation_timeout',
                'Company apply page failed to load (navigation timeout)',
                'Firmen-Bewerbungsseite lud nicht (Navigations-Timeout)',
                'warn',
                false,
            ),
            'captcha_solver_retryable' => self::entry(
                'captcha_solver_retryable',
                'Captcha solver had a temporary issue (will retry)',
                'Captcha-Solver hatte ein temporäres Problem (Retry)',
                'warn',
                false,
            ),
            'captcha_solver_timeout' => self::entry(
                'captcha_solver_timeout',
                'Captcha solver timed out (will retry)',
                'Captcha-Solver Zeitüberschreitung (Retry)',
                'warn',
                false,
            ),
            'captcha_solver_unavailable' => self::entry(
                'captcha_solver_unavailable',
                'Captcha solver service unavailable (will retry)',
                'Captcha-Solver-Dienst nicht verfügbar (Retry)',
                'warn',
                false,
            ),
            'captcha_solver_http_error' => self::entry(
                'captcha_solver_http_error',
                'Captcha solver HTTP error (will retry)',
                'Captcha-Solver HTTP-Fehler (Retry)',
                'warn',
                false,
            ),
            'captcha_solver_invalid_response' => self::entry(
                'captcha_solver_invalid_response',
                'Captcha solver returned an invalid response (will retry)',
                'Captcha-Solver lieferte eine ungültige Antwort (Retry)',
                'warn',
                false,
            ),
            'job_failed' => self::entry(
                'job_failed',
                'Apply job failed before a result was recorded (will retry)',
                'Bewerbungs-Job fehlgeschlagen bevor ein Ergebnis gespeichert wurde (Retry)',
                'warn',
                false,
            ),
            'softgarden_personal_incomplete' => self::entry(
                'softgarden_personal_incomplete',
                'Softgarden personal step incomplete (birth/Anrede/consent) — will retry',
                'Softgarden Persönliche Daten unvollständig (Geburt/Anrede/Consent) — Retry',
                'warn',
                false,
            ),
            'softgarden_cv_not_ready' => self::entry(
                'softgarden_cv_not_ready',
                'Softgarden CV not accepted yet — will retry',
                'Softgarden Lebenslauf noch nicht übernommen — Retry',
                'warn',
                false,
            ),
            'softgarden_waiting_letzten' => self::entry(
                'softgarden_waiting_letzten',
                'Softgarden next-step CTA never appeared (will retry)',
                'Softgarden Weiter/letzten-Schritt erschien nicht (Retry)',
                'warn',
                false,
            ),
            'form_controls_not_ready' => self::entry(
                'form_controls_not_ready',
                'Application form controls did not load in time (will retry)',
                'Bewerbungsformular-Felder luden nicht rechtzeitig (Retry)',
                'warn',
                false,
            ),
            'successfactors_spa_not_ready' => self::entry(
                'successfactors_spa_not_ready',
                'SuccessFactors application wizard did not load in time (will retry)',
                'SuccessFactors Bewerbungsassistent lud nicht rechtzeitig (Retry)',
                'warn',
                false,
            ),
            'successfactors_wizard_incomplete' => self::entry(
                'successfactors_wizard_incomplete',
                'SuccessFactors wizard step incomplete (required fields) — will retry',
                'SuccessFactors Assistentenschritt unvollständig (Pflichtfelder) — Retry',
                'warn',
                false,
            ),
            'successfactors_upload_not_ready' => self::entry(
                'successfactors_upload_not_ready',
                'SuccessFactors CV/document upload not accepted yet — will retry',
                'SuccessFactors Lebenslauf/Dokument noch nicht übernommen — Retry',
                'warn',
                false,
            ),
            'submit_failed' => self::entry(
                'submit_failed',
                'Submit step failed unexpectedly (will retry)',
                'Absenden unerwartet fehlgeschlagen (Retry)',
                'warn',
                false,
            ),
            'submit_not_found' => self::entry(
                'submit_not_found',
                'Submit button not found on the application form (will retry)',
                'Absenden-Button im Formular nicht gefunden (Retry)',
                'warn',
                false,
            ),
            'submit_click_blocked' => self::entry(
                'submit_click_blocked',
                'Submit button could not be clicked (will retry)',
                'Absenden-Button nicht klickbar (Retry)',
                'warn',
                false,
            ),
            'cap_reached' => self::entry(
                'cap_reached',
                'Apply cap reached for this candidate',
                'Bewerbungslimit für diesen Bewerber erreicht',
                'warn',
                false,
            ),
            'site_cooldown' => self::entry(
                'site_cooldown',
                'Site is in cooldown after a block',
                'Seite in Abkühlzeit nach einem Block',
                'warn',
                false,
            ),
        ];
    }

    /**
     * @return array{code: string, labelEn: string, labelDe: string, severity: string, needsHelp: bool}
     */
    private static function entry(
        string $code,
        string $labelEn,
        string $labelDe,
        string $severity,
        bool $needsHelp,
    ): array {
        return [
            'code' => $code,
            'labelEn' => $labelEn,
            'labelDe' => $labelDe,
            'severity' => $severity,
            'needsHelp' => $needsHelp,
        ];
    }

    private static function kindFallbackEn(?ApplyAttemptKind $kind): string
    {
        return match ($kind) {
            ApplyAttemptKind::Success => 'Application submitted',
            ApplyAttemptKind::Challenge => 'Company site needs Staff help',
            ApplyAttemptKind::Retryable => 'Temporary apply problem — will retry',
            ApplyAttemptKind::HardFail => 'Apply stopped',
            default => 'No stop reason recorded',
        };
    }

    private static function kindFallbackDe(?ApplyAttemptKind $kind): string
    {
        return match ($kind) {
            ApplyAttemptKind::Success => 'Bewerbung abgeschickt',
            ApplyAttemptKind::Challenge => 'Firmenseite braucht Staff-Hilfe',
            ApplyAttemptKind::Retryable => 'Vorübergehendes Problem — wird erneut versucht',
            ApplyAttemptKind::HardFail => 'Bewerbung gestoppt',
            default => 'Kein Stoppgrund erfasst',
        };
    }

    private static function kindSeverity(?ApplyAttemptKind $kind): string
    {
        return match ($kind) {
            ApplyAttemptKind::Challenge => 'block',
            ApplyAttemptKind::HardFail => 'hard',
            ApplyAttemptKind::Retryable => 'warn',
            ApplyAttemptKind::Success => 'info',
            default => 'info',
        };
    }
}
