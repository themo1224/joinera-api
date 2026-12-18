<?php

return [
    'mailbox' => [
        // gmx_manual = Admin attaches GMX email+password after Candidate create.
        'mode' => env('JOINERA_MAILBOX_MODE', 'gmx_manual'),
        // gmx | fake — fake used in Feature tests via AppServiceProvider override.
        'driver' => env('JOINERA_MAILBOX_DRIVER', 'gmx'),
        'allowed_hosts' => array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env('JOINERA_GMX_ALLOWED_HOSTS', 'gmx.de,gmx.net')),
        ))),
        'imap' => [
            'host' => env('JOINERA_GMX_IMAP_HOST', 'imap.gmx.net'),
            // 143 + STARTTLS: implicit SSL on 993 is commonly blocked on Windows/VPN setups.
            'port' => (int) env('JOINERA_GMX_IMAP_PORT', 143),
            'encryption' => env('JOINERA_GMX_IMAP_ENCRYPTION', 'starttls'),
        ],
        'smtp' => [
            'host' => env('JOINERA_GMX_SMTP_HOST', 'mail.gmx.net'),
            'port' => (int) env('JOINERA_GMX_SMTP_PORT', 587),
            'encryption' => env('JOINERA_GMX_SMTP_ENCRYPTION', 'tls'),
        ],
        // Legacy keys kept empty so old env files do not silently re-enable Mailgun.
        'provider' => env('JOINERA_MAILBOX_PROVIDER'),
        'registrar' => env('JOINERA_DOMAIN_REGISTRAR'),
    ],
    'sites' => [
        // Add a board (N-site; no runner change):
        // (a) Choose exact source key string (must match Listing.source / sites.v1 entry).
        // (b) Implement SiteIntakeAdapter + Fake HTTP + fixtures under tests/Fixtures/intake/{key}/.
        // (c) registry->register(key) in AppServiceProvider.
        // (d) Append key to JOINERA_SITES_V1 / sites.v1 default.
        // Q12 v1 boards: ausbildung.de, azubiyo, arbeitsagentur.de (Bundesagentur Jobbörse + Ausbildungssuche).
        // Comma-separated env; Q12 boards enabled by default. Tests override via config().
        'v1' => array_values(array_filter(array_map(
            static fn (string $site): string => trim($site),
            explode(',', (string) env('JOINERA_SITES_V1', 'ausbildung.de,azubiyo,arbeitsagentur.de')),
        ))),
        'allow_non_de' => (bool) env('JOINERA_SITES_ALLOW_NON_DE', false),
        // Optional override for intake keyword crawl (tests may set a small list).
        // Empty/null → IndustryTaxonomy::intakeSearchTerms().
        'intake_search_terms' => null,
        // Include still-open listings posted within this many days (not "new today" only).
        // Deeper max_pages + lookback early-stop (when list dates exist) grow the pool.
        'intake_lookback_days' => max(1, (int) env('JOINERA_INTAKE_LOOKBACK_DAYS', 60)),
        // Unfinished intake runs older than this are closed so scrape-status cannot stick on "running".
        // Must be above RunSiteIntakeJob::$timeout (3600) so live crawls are not abandoned early.
        'intake_stale_seconds' => max(300, (int) env('JOINERA_INTAKE_STALE_SECONDS', 7200)),
        'adapters' => [
            'ausbildung_de' => [
                // Base only — crawl uses IndustryTaxonomy Suchbegriffe (?q=) per keyword.
                'search_url' => env('JOINERA_AUSBILDUNG_DE_SEARCH_URL', 'https://www.ausbildung.de/suche/'),
                'base_url' => env('JOINERA_AUSBILDUNG_DE_BASE_URL', 'https://www.ausbildung.de'),
                // Max pages per keyword (not a single open scrape). Deeper than 5 to reach older open ads.
                'max_pages' => max(1, (int) env('JOINERA_AUSBILDUNG_DE_MAX_PAGES', 20)),
                'http_timeout' => max(5, (int) env('JOINERA_AUSBILDUNG_DE_HTTP_TIMEOUT', 30)),
                // live | fake — testing env always uses Fake in AppServiceProvider.
                'http' => env('JOINERA_AUSBILDUNG_DE_HTTP', 'live'),
            ],
            'azubiyo' => [
                // Base only — crawl uses IndustryTaxonomy Suchbegriffe (?q=) per keyword.
                'search_url' => env('JOINERA_AZUBIYO_SEARCH_URL', 'https://www.azubiyo.de/stellenmarkt/'),
                'base_url' => env('JOINERA_AZUBIYO_BASE_URL', 'https://www.azubiyo.de'),
                // Max pages per keyword (not a single open scrape). Deeper than 5 to reach older open ads.
                'max_pages' => max(1, (int) env('JOINERA_AZUBIYO_MAX_PAGES', 20)),
                'http_timeout' => max(5, (int) env('JOINERA_AZUBIYO_HTTP_TIMEOUT', 60)),
                'http_connect_timeout' => max(5, (int) env('JOINERA_AZUBIYO_HTTP_CONNECT_TIMEOUT', 20)),
                'http_retries' => max(1, (int) env('JOINERA_AZUBIYO_HTTP_RETRIES', 3)),
                'http_proxy' => env('JOINERA_AZUBIYO_HTTP_PROXY', env('HTTP_PROXY')),
                'https_proxy' => env('JOINERA_AZUBIYO_HTTPS_PROXY', env('HTTPS_PROXY', env('HTTP_PROXY'))),
                'no_proxy' => env('JOINERA_AZUBIYO_NO_PROXY', env('NO_PROXY')),
                // live | fake — testing env always uses Fake in AppServiceProvider.
                'http' => env('JOINERA_AZUBIYO_HTTP', 'live'),
            ],
            'arbeitsagentur_de' => [
                'jobs_base_url' => env(
                    'JOINERA_ARBEITSAGENTUR_DE_JOBS_BASE_URL',
                    'https://rest.arbeitsagentur.de/jobboerse/jobsuche-service',
                ),
                'ausbildung_base_url' => env(
                    'JOINERA_ARBEITSAGENTUR_DE_AUSBILDUNG_BASE_URL',
                    'https://rest.arbeitsagentur.de/infosysbub/absuche',
                ),
                'portal_base_url' => env(
                    'JOINERA_ARBEITSAGENTUR_DE_PORTAL_BASE_URL',
                    'https://www.arbeitsagentur.de',
                ),
                // Max pages per keyword per channel; search uses was={Suchbegriff}.
                'max_pages' => max(1, (int) env('JOINERA_ARBEITSAGENTUR_DE_MAX_PAGES', 20)),
                'http_timeout' => max(5, (int) env('JOINERA_ARBEITSAGENTUR_DE_HTTP_TIMEOUT', 60)),
                'http_connect_timeout' => max(5, (int) env('JOINERA_ARBEITSAGENTUR_DE_HTTP_CONNECT_TIMEOUT', 20)),
                'http_retries' => max(1, (int) env('JOINERA_ARBEITSAGENTUR_DE_HTTP_RETRIES', 3)),
                'http_proxy' => env('JOINERA_ARBEITSAGENTUR_DE_HTTP_PROXY', env('HTTP_PROXY')),
                'https_proxy' => env('JOINERA_ARBEITSAGENTUR_DE_HTTPS_PROXY', env('HTTPS_PROXY', env('HTTP_PROXY'))),
                'no_proxy' => env('JOINERA_ARBEITSAGENTUR_DE_NO_PROXY', env('NO_PROXY')),
                // live | fake — testing env always uses Fake in AppServiceProvider.
                'http' => env('JOINERA_ARBEITSAGENTUR_DE_HTTP', 'live'),
                // Public clientIds (X-API-Key); not Candidate credentials.
                'jobs_api_key' => env('JOINERA_ARBEITSAGENTUR_DE_JOBS_API_KEY', 'jobboerse-jobsuche'),
                'ausbildung_api_key' => env('JOINERA_ARBEITSAGENTUR_DE_AUSBILDUNG_API_KEY', 'infosysbub-absuche'),
            ],
        ],
    ],
    'queues' => [
        'intake' => 'intake',
        'alerts' => 'alerts',
        'match' => env('JOINERA_QUEUE_MATCH', 'match'),
        'docs' => env('JOINERA_QUEUE_DOCS', 'docs'),
        'apply' => env('JOINERA_QUEUE_APPLY', 'apply'),
    ],

    // Staff ops notifications (AdminAlert bell + Telegram P0 push).
    'notifications' => [
        'push_enabled' => filter_var(env('JOINERA_NOTIFICATIONS_PUSH_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Admin UI origin for deep-links in Telegram messages (e.g. https://admin.joinera.example).
        'admin_base_url' => rtrim((string) env('JOINERA_ADMIN_BASE_URL', ''), '/'),
        // Skip duplicate P0 pushes for the same fingerprint within this window (0 = off).
        'dedupe_seconds' => max(0, (int) env('JOINERA_NOTIFICATIONS_DEDUPE_SECONDS', 120)),
        'quiet_hours' => [
            // Empty start/end = quiet hours disabled. Overnight OK (e.g. 22:00 → 07:00).
            'start' => trim((string) env('JOINERA_NOTIFICATIONS_QUIET_START', '')),
            'end' => trim((string) env('JOINERA_NOTIFICATIONS_QUIET_END', '')),
            'timezone' => (string) env('JOINERA_NOTIFICATIONS_QUIET_TZ', 'Europe/Berlin'),
        ],
        'telegram' => [
            'bot_token' => (string) env('TELEGRAM_BOT_TOKEN', ''),
            'chat_id' => (string) env('TELEGRAM_OPS_CHAT_ID', ''),
        ],
    ],

    'match' => [
        // When true (default), RematchCandidateAgainstListings SQL-prefilters
        // DE-compatible country (null, blank, or DE) and industry-compatible
        // categories, including same-ladder families and blank category so Staff
        // Review for unclear industry still runs. Empty profile industry lists
        // are not category-filtered. Existing candidate_listing_matches rows for
        // the user are always re-selected, so Proposed/Review/Skipped/Queued
        // refresh even when they fall outside the prefilter. Listings that never
        // matched and fail the prefilter are not written.
        // listings.country btree (country stored uppercase). See DOCKER.md.
        'rematch_listing_prefilter' => filter_var(
            env('JOINERA_REMATCH_LISTING_PREFILTER', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
        // Default proposed list hides weak / adjacent-ladder rows below this score.
        // Staff can pass includeWeak=1 to widen.
        'min_proposed_rank_score' => max(0, min(100, (int) env('JOINERA_MIN_PROPOSED_RANK_SCORE', 60))),
    ],

    'apply' => [
        // Q17: Applications per Candidate per active window (not profile CVs).
        'cap' => max(1, (int) env('JOINERA_APPLY_CAP', 10)),
        'cap_window' => env('JOINERA_APPLY_CAP_WINDOW', 'daily'), // daily|weekly
        // Metric #8 — after N consecutive same retryable stop_reason, pause as challenge.
        'same_stop_reason_limit' => max(1, (int) env('JOINERA_APPLY_SAME_STOP_REASON_LIMIT', 3)),
        // Phase 6 — entry/handoff scene codes trip sooner (default 2).
        'scene_handoff_stop_reason_limit' => max(1, (int) env('JOINERA_APPLY_SCENE_HANDOFF_STOP_REASON_LIMIT', 2)),
        // Applying + no open attempt + no progress → Staff-visible pause.
        'stale_applying_seconds' => max(60, (int) env('JOINERA_APPLY_STALE_APPLYING_SECONDS', 1800)),
        // Soft anti-block denials (cap/cooldown): release attempt + re-dispatch later instead of hard-fail pause.
        'slot_defer_seconds' => max(60, (int) env('JOINERA_APPLY_SLOT_DEFER_SECONDS', 3600)),
        // Global Mode B single-flight (VPS: one browser-worker). At most N apps in preparing_docs/applying.
        'max_in_flight' => max(1, (int) env('JOINERA_APPLY_MAX_IN_FLIGHT', 1)),
        // Delayed re-dispatch when serial gate denies docs/submit start.
        'in_flight_defer_seconds' => max(15, (int) env('JOINERA_APPLY_IN_FLIGHT_DEFER_SECONDS', 60)),
    ],

    // Plan 32 / P0-14 — human-like anti-block layers (null = inactive / configured=false).
    'anti_block' => [
        'jitter_min_seconds' => env('JOINERA_ANTI_BLOCK_JITTER_MIN') !== null && env('JOINERA_ANTI_BLOCK_JITTER_MIN') !== ''
            ? max(0, (int) env('JOINERA_ANTI_BLOCK_JITTER_MIN'))
            : null,
        'jitter_max_seconds' => env('JOINERA_ANTI_BLOCK_JITTER_MAX') !== null && env('JOINERA_ANTI_BLOCK_JITTER_MAX') !== ''
            ? max(0, (int) env('JOINERA_ANTI_BLOCK_JITTER_MAX'))
            : null,
        'max_per_hour_user_site' => env('JOINERA_ANTI_BLOCK_MAX_PER_HOUR') !== null && env('JOINERA_ANTI_BLOCK_MAX_PER_HOUR') !== ''
            ? max(1, (int) env('JOINERA_ANTI_BLOCK_MAX_PER_HOUR'))
            : null,
        'cooldown_seconds_after_block' => env('JOINERA_ANTI_BLOCK_COOLDOWN_SECONDS') !== null && env('JOINERA_ANTI_BLOCK_COOLDOWN_SECONDS') !== ''
            ? max(0, (int) env('JOINERA_ANTI_BLOCK_COOLDOWN_SECONDS'))
            : null,
    ],

    // Mode B browser worker (Playwright Node). Tests always bind FixtureModeBBrowserAdapter.
    'mode_b' => [
        // fixture | http — http calls the Playwright worker; fixture is local stub.
        'driver' => env('JOINERA_MODE_B_DRIVER', 'fixture'),
        'worker_url' => rtrim((string) env('JOINERA_MODE_B_WORKER_URL', 'http://127.0.0.1:3911'), '/'),
        'worker_secret' => (string) env('JOINERA_MODE_B_WORKER_SECRET', ''),
        'timeout' => max(5, (int) env('JOINERA_MODE_B_TIMEOUT', 120)),
        // Staff live browser takeover (parked Playwright / cloud live view).
        'staff_park' => [
            'ttl_minutes' => max(5, (int) env('JOINERA_MODE_B_STAFF_PARK_TTL_MINUTES', 15)),
            'continue_timeout' => max(30, (int) env('JOINERA_MODE_B_STAFF_CONTINUE_TIMEOUT', 180)),
            'abandon_timeout' => max(5, (int) env('JOINERA_MODE_B_STAFF_ABANDON_TIMEOUT', 30)),
            'max_open' => max(1, (int) env('JOINERA_MODE_B_STAFF_PARK_MAX', 4)),
        ],
        // Optional until profiles.phone exists — Softgarden often requires Telefon.
        'fallback_phone' => (string) env('JOINERA_MODE_B_FALLBACK_PHONE', ''),
        // Legacy board Easy-Apply claim/path (Azubiyo/BA love-path probes). Default off — company site only.
        'allow_board_apply' => (bool) env('JOINERA_MODE_B_ALLOW_BOARD_APPLY', false),
        // Phase 6 — kill-switch: force all Mode B AI task endpoints off (mirror worker MODE_B_AI_HEURISTIC_ONLY).
        'ai_heuristic_only' => ($modeBAiHeuristicOnly = filter_var(
            env('JOINERA_MODE_B_AI_HEURISTIC_ONLY', false),
            FILTER_VALIDATE_BOOLEAN
        )),
        // AI Step Navigator — worker POSTs scrubbed control snapshots; default off.
        'ai_step_nav' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_STEP_NAV', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_STEP_NAV_MIN_CONFIDENCE', 0.6))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_STEP_NAV_TIMEOUT', 15)),
            // Plan 41 — fuller page_text/a11y context.
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_STEP_NAV_MAX_TOKENS', 400)),
            // P1 cache TTL (seconds); unused in P0 but reserved.
            'cache_ttl_seconds' => max(0, (int) env('JOINERA_MODE_B_AI_STEP_NAV_CACHE_TTL', 604800)),
        ],
        // Plan 40 — AI form-map (label → candidate value). Prefer a stronger model than step-nav.
        'ai_form_map' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_FORM_MAP', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_FORM_MAP_MIN_CONFIDENCE', 0.7))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_FORM_MAP_TIMEOUT', 30)),
            'max_tokens' => max(128, (int) env('JOINERA_MODE_B_AI_FORM_MAP_MAX_TOKENS', 1200)),
            // Empty = driver default (OPENROUTER_MODEL / GEMINI_MODEL). Set e.g. openai/gpt-4o-mini.
            'model' => trim((string) env('JOINERA_MODE_B_AI_FORM_MAP_MODEL', '')),
        ],
        // Unexpected / blocking controls (Dokument-Typ, required selects, consent, modals).
        'ai_unexpected_controls' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_UNEXPECTED_CONTROLS', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_UNEXPECTED_CONTROLS_MIN_CONFIDENCE', 0.7))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_UNEXPECTED_CONTROLS_TIMEOUT', 30)),
            'max_tokens' => max(128, (int) env('JOINERA_MODE_B_AI_UNEXPECTED_CONTROLS_MAX_TOKENS', 900)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_UNEXPECTED_CONTROLS_MODEL', '')),
        ],
        // Thank-you / page-state second opinion after heuristic confirmSuccess miss.
        'ai_confirm' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_CONFIRM', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_CONFIRM_MIN_CONFIDENCE', 0.75))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_CONFIRM_TIMEOUT', 20)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_CONFIRM_MAX_TOKENS', 350)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_CONFIRM_MODEL', '')),
        ],
        // Phase 2 — AI scene classify when heuristic is ambiguous / low confidence.
        'ai_scene' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_SCENE', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_SCENE_MIN_CONFIDENCE', 0.7))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_SCENE_TIMEOUT', 15)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_SCENE_MAX_TOKENS', 200)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_SCENE_MODEL', '')),
        ],
        // Post-Absenden blocker / page-state classify (Pflichtfeld vs captcha vs thank-you vs other).
        'ai_blocker_classify' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_BLOCKER_CLASSIFY', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_BLOCKER_CLASSIFY_MIN_CONFIDENCE', 0.7))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_BLOCKER_CLASSIFY_TIMEOUT', 20)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_BLOCKER_CLASSIFY_MAX_TOKENS', 400)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_BLOCKER_CLASSIFY_MODEL', '')),
        ],
        // A1 — AgentTurn tool decide (AI-first; heuristics fallback).
        'ai_agent_decide' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_AGENT_DECIDE', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_AGENT_DECIDE_MIN_CONFIDENCE', 0.65))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_AGENT_DECIDE_TIMEOUT', 20)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_AGENT_DECIDE_MAX_TOKENS', 220)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_AGENT_DECIDE_MODEL', '')),
        ],
        // A2 — Apply URL quality classify (text-only; cheap chain).
        'ai_apply_url' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_APPLY_URL', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_APPLY_URL_MIN_CONFIDENCE', 0.7))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_APPLY_URL_TIMEOUT', 15)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_APPLY_URL_MAX_TOKENS', 180)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_APPLY_URL_MODEL', '')),
        ],
        // A6 — Mailbox thank-you receipt classify (text-only).
        'ai_mail_receipt' => [
            'enabled' => ! $modeBAiHeuristicOnly && filter_var(env('JOINERA_MODE_B_AI_MAIL_RECEIPT', true), FILTER_VALIDATE_BOOLEAN),
            'min_confidence' => max(0.0, min(1.0, (float) env('JOINERA_MODE_B_AI_MAIL_RECEIPT_MIN_CONFIDENCE', 0.75))),
            'timeout' => max(3, (int) env('JOINERA_MODE_B_AI_MAIL_RECEIPT_TIMEOUT', 15)),
            'max_tokens' => max(64, (int) env('JOINERA_MODE_B_AI_MAIL_RECEIPT_MAX_TOKENS', 200)),
            'model' => trim((string) env('JOINERA_MODE_B_AI_MAIL_RECEIPT_MODEL', '')),
        ],
    ],
    // P0-13 preparing_docs: cover (+ CV when category differs) via LlmClient + PdfRenderer.
    'docs' => [
        'disk' => env('JOINERA_DOCS_DISK', 'local'),
        'regenerate_max_per_hour' => max(1, (int) env('JOINERA_DOCS_REGENERATE_MAX_PER_HOUR', 3)),
        'listing_description_max_chars' => max(200, (int) env('JOINERA_DOCS_LISTING_DESCRIPTION_MAX_CHARS', 2000)),
        // Cover letters were truncating mid-word at 900; keep headroom for German closings.
        'cover_letter_max_tokens' => max(400, (int) env('JOINERA_DOCS_COVER_LETTER_MAX_TOKENS', 1800)),
        'cv_about_max_tokens' => max(200, (int) env('JOINERA_DOCS_CV_ABOUT_MAX_TOKENS', 800)),
    ],
    // Staff document ingestion (CV / passport / certs). Matching engine untouched.
    'documents' => [
        // ingestion | fixture — testing env always uses FixtureCvParser.
        'cv_parser' => env('JOINERA_CV_PARSER', 'ingestion'),
        // tesseract | null — testing env always uses NullDocumentOcrClient.
        'ocr' => env('JOINERA_DOCUMENT_OCR', 'tesseract'),
        // Residual text-only LLM gap-fill after heuristics/OCR (experiences, skills, name, DOB, …).
        // Default false to minimize tokens. Enable on staging/VPS after OPENROUTER_API_KEY (or
        // JOINERA_AI_DRIVER) is configured — heuristics alone cover clear Lebenslauf text, residual
        // fills OCR/layout misses. Env: JOINERA_DOCUMENT_RESIDUAL_LLM=true
        'residual_llm' => (bool) env('JOINERA_DOCUMENT_RESIDUAL_LLM', false),
    ],

    // LLM port for preparing_docs / cover+CV / staff document analyze.
    'ai' => [
        // routed | openrouter | gemini | fake — testing env always uses Fake in AppServiceProvider.
        'driver' => env('JOINERA_AI_DRIVER', 'routed'),
        // PHPUnit only: set true in a test to exercise live key/credit probes (Http::fake).
        'force_readiness_check' => false,
        // Staff analyze-documents (4 slots: CV + language + education + passport).
        'analyze_documents' => [
            // Parallel slot LLM calls via Laravel Concurrency (process). Gemini always sequential.
            'parallel' => filter_var(env('JOINERA_AI_ANALYZE_PARALLEL', true), FILTER_VALIDATE_BOOL),
            'max_tokens' => max(256, (int) env('JOINERA_AI_ANALYZE_MAX_TOKENS', 4096)),
            // When OpenAI is used as PDF fallback, rasterize at most this many pages to images.
            'pdf_image_max_pages' => max(1, (int) env('JOINERA_AI_OPENAI_PDF_MAX_PAGES', 4)),
        ],
        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            'base_url' => rtrim((string) env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
            'model' => env('OPENAI_MODEL', 'gpt-4o-mini'),
            'timeout' => max(5, (int) env('OPENAI_TIMEOUT', 120)),
            'connect_timeout' => max(5, (int) env('OPENAI_CONNECT_TIMEOUT', 45)),
            'retries' => max(1, (int) env('OPENAI_RETRIES', 2)),
        ],
        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'base_url' => rtrim((string) env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'), '/'),
            'version' => env('ANTHROPIC_VERSION', '2023-06-01'),
            'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5-5'),
            'timeout' => max(5, (int) env('ANTHROPIC_TIMEOUT', 180)),
            'connect_timeout' => max(5, (int) env('ANTHROPIC_CONNECT_TIMEOUT', 45)),
            'retries' => max(1, (int) env('ANTHROPIC_RETRIES', 2)),
        ],
        // Per-task provider:model chains (comma-separated env overrides).
        'tasks' => [
            'analyze_documents' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_ANALYZE_DOCUMENTS',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                ],
            ),
            'generate_cover_letter' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_GENERATE_COVER_LETTER',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                ],
            ),
            // Apply path: Softgarden/Dr Wolff — Sonnet-first for form + nav + confirm.
            'mode_b_form_map' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_FORM_MAP',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-5-mini'],
                ],
            ),
            'mode_b_step_nav' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_STEP_NAV',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-4o'],
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                ],
            ),
            'mode_b_unexpected_controls' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_UNEXPECTED_CONTROLS',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-5-mini'],
                ],
            ),
            'mode_b_confirm' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_CONFIRM',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-5-mini'],
                ],
            ),
            // Same Sonnet-first chain as other Mode B tasks (gpt-5-mini is deprecated).
            'mode_b_scene' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_SCENE',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                ],
            ),
            'mode_b_blocker_classify' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_BLOCKER_CLASSIFY',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                ],
            ),
            'mode_b_agent_decide' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_AGENT_DECIDE',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4.1'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                ],
            ),
            'mode_b_apply_url' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_APPLY_URL',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                ],
            ),
            'mode_b_mail_receipt' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_MODE_B_MAIL_RECEIPT',
                [
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                ],
            ),
            'residual_llm' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_RESIDUAL_LLM',
                [
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                    ['provider' => 'openai', 'model' => 'gpt-5-mini'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                ],
            ),
            'generate_cv_text' => \App\Support\AiTaskChain::fromEnv(
                'JOINERA_AI_TASK_GENERATE_CV_TEXT',
                [
                    ['provider' => 'openai', 'model' => 'gpt-4o-mini'],
                    ['provider' => 'openai', 'model' => 'gpt-5-mini'],
                    ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5'],
                ],
            ),
        ],
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'base_url' => rtrim((string) env(
                'GEMINI_BASE_URL',
                'https://generativelanguage.googleapis.com/v1beta',
            ), '/'),
            // Prefer lite on free tier (higher RPM/RPD). Gemini 3 Flash free is ~5 RPM / 20 RPD.
            'model' => env('GEMINI_MODEL', 'gemini-3.1-flash-lite-preview'),
            'fallback_models' => array_values(array_filter(array_map(
                static fn (string $model): string => trim($model),
                explode(',', (string) env(
                    'GEMINI_FALLBACK_MODELS',
                    'gemini-3.1-flash-lite-preview,gemini-3-flash-preview,gemini-flash-latest',
                )),
            ))),
            'timeout' => max(5, (int) env('GEMINI_TIMEOUT', 180)),
            'connect_timeout' => max(5, (int) env('GEMINI_CONNECT_TIMEOUT', 45)),
            'retries' => max(1, (int) env('GEMINI_RETRIES', 2)),
        ],
        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'base_url' => rtrim((string) env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'), '/'),
            // Primary model. For free-only experiments use openrouter/free or a *:free id.
            'model' => env('OPENROUTER_MODEL', 'openrouter/free'),
            // Comma-separated extra fallbacks tried after primary (rate-limit / downtime).
            // Keep only :free / openrouter/free entries to avoid paid surprise bills.
            'fallback_models' => array_values(array_filter(array_map(
                static fn (string $model): string => trim($model),
                explode(',', (string) env('OPENROUTER_FALLBACK_MODELS', '')),
            ))),
            'http_referer' => env('OPENROUTER_HTTP_REFERER'),
            'app_title' => env('OPENROUTER_APP_TITLE', 'Joinera'),
            // Batch PDF analyze often needs >60s (OpenRouter file-parser + model).
            'timeout' => max(5, (int) env('OPENROUTER_TIMEOUT', 180)),
            // SSL handshake to openrouter.ai can be slow on some Windows/VPN networks.
            'connect_timeout' => max(5, (int) env('OPENROUTER_CONNECT_TIMEOUT', 45)),
            'retries' => max(1, (int) env('OPENROUTER_RETRIES', 3)),
            // mistral-ocr | cloudflare-ai | native — used by staff analyze-documents PDF plugin.
            'pdf_engine' => env('OPENROUTER_PDF_ENGINE', 'mistral-ocr'),
        ],
    ],
];
