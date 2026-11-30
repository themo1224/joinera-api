# Company-site go-live checklist (Plan 35)

Short launch list. Every row must be green before production Mode B volume.

## Worker

- [ ] `npm run test:form-inspect`
- [ ] `npm run test:form-match`
- [ ] `npm run test:form-fill`
- [ ] `npm run test:safe-secrets`
- [ ] `npm run test:pacing`
- [ ] `npm run test:company-site-mock`
- [ ] `npm run test:company-site-ats`
- [ ] `npm run test:company-site-soak` (Plan 34 pass)

## API

- [ ] `php artisan test --filter=ModeB` (or full `composer test` if time allows)
- [ ] Targeted: `ModeBChallengeBlockTest`, `ModeBFormPlanPersistTest`, `ApplySlotLimiterTest`, `StaffOpsReportTest`, `StaffApplicationRetryApplyTest`, `ModeBFailureCatalogTest`
- [ ] `JOINERA_MODE_B_DRIVER=http`
- [ ] `JOINERA_MODE_B_WORKER_URL` points at the worker
- [ ] `JOINERA_MODE_B_WORKER_SECRET` matches worker `MODE_B_WORKER_SECRET` (env only — never commit)
- [ ] Anti-block layers reviewed: leave null to keep inactive, or set jitter / hourly / cooldown intentionally

## Worker runtime

- [ ] `MODE_B_WORKER_MODE=live`
- [ ] Optional pacing: `MODE_B_PACING_MIN_MS` / `MODE_B_PACING_MAX_MS`
- [ ] `ALLOW_BOARD_APPLY=0` (company-site only unless a board probe is approved)

## Ops / Staff

- [ ] Overview shows success / challenge / Staff-help signals (Plan 33)
- [ ] Blocks list shows `failureLabel` + **Open company apply page** (Plans 27/31)
- [ ] Staff know: open Blocks → finish by hand on company URL → retry when cleared

## Staging proof

- [ ] Staging soak green (`docs/COMPANY_SITE_STAGING_SOAK.md`)
- [ ] At least one end-to-end apply on staging with a real-shaped company mock (or approved live inspect)
- [ ] Challenge path verified once (captcha / login wall → Staff alert → manual finish link)

## Plan 44 / 45 live-proof closeout (before Week 1 volume)

### Cohort curation (can complete while CapSolver is deferred)

- [ ] Inventory: `php scripts/week1_db_snapshot.php` + `php scripts/week1_listing_inventory.php` (usable Softgarden ≥8 path; optional `probe_intake.php`)
- [ ] Softgarden form URLs accepted per [COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md) (AtsHint + ApplyUrlPreference + form confirm); rejects in cohort `rejected[]` only
- [ ] If Softgarden sparse: ops patches same-job listings via `storage/app/live-proof/apply_url_patches.json` + `week1_patch_apply_urls.php`
- [ ] Cohort ledger: copy `docs/live-proof/cohort.example.json` → `storage/app/live-proof/cohort.json` (listing IDs filled; ops ledger only — KPI is rolling-window eligible)
- [ ] `php scripts/week1_validate_cohort.php` exits 0 (N≥25, Softgarden curated ≥8)
- [ ] Proof candidate checklist: approved, Ready GMX, real CV/cover — never invent facts
- [ ] **Guardrail:** do **not** Staff-queue Softgarden-heavy Week 1 for 70% KPI until CapSolver PM unlock

### CapSolver-gated queue (after PM unlock)

- [ ] Apply cap supports N=25: `JOINERA_APPLY_CAP=25` + `JOINERA_APPLY_CAP_WINDOW=weekly` (or ≥3 candidates × default daily 10); `joinera:company-site-go-live-check` apply-cap row reviewed
- [ ] Worker CapSolver env set: `MODE_B_CAPTCHA_PROVIDER`, `MODE_B_CAPTCHA_CAPSOLVER_API_KEY` (and trust/proxy-bound vars as needed)
- [ ] Worker proxy + Chrome: `MODE_B_BROWSER_PROXY_*`, `MODE_B_BROWSER_CHROMIUM_CHANNEL`, `MODE_B_BROWSER_PROFILE_DIR` (residential proxy may stay deferred if DE VPS headed Chrome is approved)
- [ ] Headed Softgarden: `MODE_B_HEADLESS` unset or `0`
- [ ] Board apply still off: `JOINERA_MODE_B_ALLOW_BOARD_APPLY=false`, worker `ALLOW_BOARD_APPLY=0`
- [ ] Staff know residual triage: login / 2FA / hard captcha → Plan B; `missing_info` → Need labels; solver-misconfig → env fix ([COMPANY_SITE_STAFF_RESIDUAL.md](./COMPANY_SITE_STAFF_RESIDUAL.md))
- [ ] After the week: `php artisan joinera:live-proof-report --days=7 --write` — `weekVolume` PASS for N≥25 and Softgarden ≥8
- [ ] Fixture soak green remains **preflight**, not the go-live gate ([COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md))

## Go / no-go

**Go** only if every checkbox above is green and no open P0 Mode B defects remain.

**No-go** if soak fails, secrets mismatch, board apply is accidentally enabled, Staff cannot see needs-help + company URL, CapSolver/proxy/headed Chrome unset for Softgarden Week 1 KPI queue, cohort validate fails, or apply cap blocks N=25.
