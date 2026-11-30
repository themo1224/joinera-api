# Company-site live proof (Plan 44)

Weekly program: **N real Mode B applies** on opted-in public company URLs, then publish **eligible thank-you % by ATS**. Fixture soak stays green but is **not** the go-live gate.

**Related:** [COMPANY_SITE_SUCCESS_RATE_70_80.md](./COMPANY_SITE_SUCCESS_RATE_70_80.md) · [COMPANY_SITE_GO_LIVE.md](./COMPANY_SITE_GO_LIVE.md) · [COMPANY_SITE_STAGING_SOAK.md](./COMPANY_SITE_STAGING_SOAK.md) · repo canonical: [docs/COMPANY_SITE_LIVE_PROOF.md](../../docs/COMPANY_SITE_LIVE_PROOF.md) · [COMPANY_SITE_WEEK1_STATUS.md](./COMPANY_SITE_WEEK1_STATUS.md) (CapSolver deferred pending PM)

---

## Proof grain (locked)

| Knob | Value |
|------|--------|
| Weekly eligible N | **25** |
| Softgarden curated in the batch | **≥ 8** |
| Primary gate | All-eligible thank-you % (`ModeBThankYouKpi`) |
| Stretch signal | Softgarden slice ≥ **80%** (`softgarden` + `swisslife` URL buckets) |
| ATS buckets | `softgarden`, `personio`, `recruitee`, `onlyfy`, `swisslife`, `other` |

DoD reminder (success-rate doc): primary KPI ≥ 70% for **2 consecutive weeks** on ≥ 50 live eligible applies; Softgarden slice ≥ 80% in the same window.

---

## How runs are queued (no new submit path)

1. Curate public company **apply form** URLs (not board Easy-Apply, not bare homepage) — see **Cohort curation** below.
2. Copy [docs/live-proof/cohort.example.json](../../docs/live-proof/cohort.example.json) → `api/storage/app/live-proof/cohort.json` (gitignored under storage). List `listing_ids` / `application_ids` for the week. Validate with `php scripts/week1_validate_cohort.php`.
3. Use a **real approved** proof candidate: complete profile, Ready GMX mailbox, real CV/cover — **never invent candidate facts**.
4. **Only after CapSolver PM unlock:** Staff **queue-selected** or **force-queue** those listings only.
5. Worker + API live Mode B (headed Chrome preferred for Softgarden FRC).

**Do not**

- Turn `npm run probe:company-site-live` into a submitter (inspect-only).
- Use `run-obeta-live-apply-proof.js` for weekly KPI (bypasses ApplyAttempt / ops report).
- Prefer board Easy-Apply (`JOINERA_MODE_B_ALLOW_BOARD_APPLY=false`, worker `ALLOW_BOARD_APPLY=0`).
- Re-Absenden after `submit_clicked` — Staff/API **retry** uses `confirm_only` resume.
- **Full-queue Softgarden-heavy Week 1 for the 70% KPI until CapSolver** (`MODE_B_CAPTCHA_CAPSOLVER_API_KEY`) is PM-unlocked.

---

## Cohort curation (CapSolver deferred — do this first)

Engineering ships inventory/validate/patch tooling; **ops** fills real form URLs and the ledger. Stop before Day-0 / Staff queue until CapSolver PM unlock.

### Softgarden URL acceptance

**ACCEPT** into Softgarden curated slice when all hold:

1. Non-empty `listing.apply_url`
2. `AtsHintFromUrl` ∈ `{softgarden, swisslife}`
3. `ApplyUrlPreference::companyApplyUrlIssue` is null (not board / homepage / weak root)
4. Human or inspect-only probe confirms an apply **form** (path cues: `/Bewerbung`, `applyonline`, `/job/…`, swisslife `/apply/…`)

**REJECT** (record under cohort `rejected[]`, never in `listing_ids`): board Easy-Apply, bare homepage, weak single-segment roots, Softgarden/swisslife marketing hubs without a form path, login-only walls with no public form.

### CLIs (inspect / ledger only — never submit)

```bash
# From api/ (or php api/scripts/... from repo root)
php scripts/week1_db_snapshot.php
php scripts/week1_listing_inventory.php
php scripts/probe_intake.php

# Softgarden sparse: storage/app/live-proof/apply_url_patches.json then:
php scripts/week1_patch_apply_urls.php --dry-run
php scripts/week1_patch_apply_urls.php

# Ledger: ../../docs/live-proof/cohort.example.json → storage/app/live-proof/cohort.json
php scripts/week1_validate_cohort.php

# Optional inspect (never submits)
cd ../browser-worker && COMPANY_SITE_LIVE_URL='https://…/Bewerbung' npm run probe:company-site-live
```

`week1_write_status.php` seeds empty `cohort.json` only when missing or empty — **never wipes** filled `listing_ids`.

### Proof-candidate checklist (ops)

- [ ] Candidate **approved** (Staff)
- [ ] Profile complete for Mode B claim
- [ ] **Ready GMX** apply mailbox (never personal login email)
- [ ] Real **CV** artifact on profile
- [ ] Real **cover** path available (per-apply generation OK — never invent biography/facts)
- [ ] `JOINERA_APPLY_CAP=25` + `JOINERA_APPLY_CAP_WINDOW=weekly` (or equivalent) reviewed

### CapSolver guardrail

Do **not** Staff-queue Softgarden-heavy N=25 expecting 70% thank-you until PM unlocks CapSolver. Optional tiny headed smoke (1–2 applies) after cohort+candidate ready is ops-only and is **not** the KPI week.

---

## Week 1 ops sequence (DoD closeout)

Week 1 is the first of **two consecutive weeks** toward [SUCCESS_RATE §9](./COMPANY_SITE_SUCCESS_RATE_70_80.md). Volume must meet N=25 / Softgarden ≥8 before rate is a sign-off signal (no soft pass on low N).

1. **Preflight** — Staging soak green ([COMPANY_SITE_STAGING_SOAK.md](./COMPANY_SITE_STAGING_SOAK.md)); Mode B tests; `php artisan joinera:company-site-go-live-check`; human checklist ([COMPANY_SITE_GO_LIVE.md](./COMPANY_SITE_GO_LIVE.md)).
2. **Env (names only)** — API `JOINERA_MODE_B_DRIVER=http`, worker URL/secret, `JOINERA_MODE_B_ALLOW_BOARD_APPLY=false`. For one proof candidate use `JOINERA_APPLY_CAP=25` + `JOINERA_APPLY_CAP_WINDOW=weekly` (or ≥3 candidates × default daily 10). Worker: `MODE_B_WORKER_MODE=live`, `ALLOW_BOARD_APPLY=0`, `MODE_B_HEADLESS` unset/`0`, CapSolver + proxy + Chrome channel/profile (see below).
3. **Allowlist / curate** — Inventory → patch Softgarden forms if sparse → fill cohort → `week1_validate_cohort.php` PASS. Optional inspect-only with `COMPANY_SITE_LIVE_URL` (**never submits**).
4. **Cohort ledger** — Copy [cohort.example.json](../../docs/live-proof/cohort.example.json) → `storage/app/live-proof/cohort.json`. Fill `listing_ids` (and `application_ids` after queue). Cohort is an **ops ledger only** — KPI counts all eligible attempts in the rolling window, not cohort IDs alone.
5. **Proof candidate** — Checklist above (approved, Ready GMX, real CV/cover).
6. **CapSolver unlock** — PM provisions `MODE_B_CAPTCHA_CAPSOLVER_API_KEY` (env only). Until then: **stop** (no Softgarden-heavy KPI queue).
7. **Queue** — Staff **queue-selected** or **force-queue** those listings only.
8. **Run** — Headed live Mode B worker. Staff Plan B only for `login_wall` / `two_factor` / hard unsolved captcha. `missing_info` → Need labels. After `submit_clicked`, retry uses **`confirm_only`** (never double Absenden).
9. **Report** — `php artisan joinera:live-proof-report --days=7 --write`. Check `weekVolume` PASS/MISS for N and Softgarden count; rates are informational until volume passes.
10. **Triage** — `php api/scripts/probe_app.php <application_id>` per failure using the matrix in [COMPANY_SITE_STAFF_RESIDUAL.md](./COMPANY_SITE_STAFF_RESIDUAL.md).
11. **Sign-off** — Week 1 complete when volume flags PASS and residual top kinds are mostly login / 2FA / hard captcha (not cookie or solver-misconfig). Repeat for Week 2 toward §9 (≥50 eligible in the two-week window).

**Safety (locked)**

- Never invent candidate facts.
- Never board Easy-Apply (`JOINERA_MODE_B_ALLOW_BOARD_APPLY=false`, `ALLOW_BOARD_APPLY=0`).
- Never double-Absenden on `confirm_only`.
- Secrets = env names only in docs/commits.
- Fixture soak is preflight, **not** the go-live gate.
- No Softgarden-heavy Week 1 KPI queue until CapSolver PM unlock.

---

## Env names only (no secrets)

**API**

- `JOINERA_MODE_B_DRIVER=http`
- `JOINERA_MODE_B_WORKER_URL`
- `JOINERA_MODE_B_WORKER_SECRET`
- `JOINERA_MODE_B_ALLOW_BOARD_APPLY` (keep false)
- `JOINERA_APPLY_CAP` / `JOINERA_APPLY_CAP_WINDOW` — Week 1: prefer `25` / `weekly` on the proof candidate

**Worker**

- `MODE_B_WORKER_MODE=live`
- `MODE_B_WORKER_SECRET`
- `API_BASE_URL`
- `MODE_B_HEADLESS` — leave unset/`0` for Softgarden live
- `MODE_B_BROWSER_CHROMIUM_CHANNEL`, `MODE_B_BROWSER_PROFILE_DIR`
- `MODE_B_BROWSER_PROXY_SERVER`, `MODE_B_BROWSER_PROXY_USERNAME`, `MODE_B_BROWSER_PROXY_PASSWORD`, `MODE_B_BROWSER_PROXY_USERNAME_TEMPLATE`, `MODE_B_BROWSER_PROXY_SESSION_LABEL`
- `MODE_B_CAPTCHA_PROVIDER`, `MODE_B_CAPTCHA_CAPSOLVER_API_KEY`, `MODE_B_CAPTCHA_TRUST_MODE`, `MODE_B_CAPTCHA_ALLOW_PROXYLESS_FALLBACK`
- `MODE_B_SOFTGARDEN_CV_WAIT_MS`
- `ALLOW_BOARD_APPLY=0`

---

## Publish success by ATS

```bash
cd api
php artisan joinera:live-proof-report --days=7
php artisan joinera:live-proof-report --days=7 --write
```

- **Stdout:** JSON (`weekVolume`, `liveThankYou.byAts`, `softgardenSlice`, `plan43Signals`, optional cohort).
- **Markdown:** `api/storage/app/live-proof/YYYY-Www.md` when `--write` (includes Week volume PASS/MISS).
- **Staff UI:** `GET /api/v1/ops/reports` → `applyOutcomes.liveThankYou*` (Softgarden slice tile on Reports).
- Exit code stays **0** after write — PASS/MISS is informational; human sign-off is the gate.

### Plan 43 signals measured

| Signal | Source |
|--------|--------|
| `submit_clicked` | `form_plan.submit_clicked` |
| `captcha_resolve` | `form_plan.captcha_resolve.resolved` |
| `resume` | `form_plan.resume.mode` (`mid_flow` / `confirm_only`) |
| `softgarden_cv_not_ready` | `stop_reason` |
| `confirmation_not_found` | `stop_reason` |

Triage a failed app:

```bash
php api/scripts/probe_app.php <application_id>
```

---

## Pre-flight (still required)

- Staging soak green: [COMPANY_SITE_STAGING_SOAK.md](./COMPANY_SITE_STAGING_SOAK.md)
- `php artisan joinera:company-site-go-live-check`
- Go-live checklist: [COMPANY_SITE_GO_LIVE.md](./COMPANY_SITE_GO_LIVE.md)

---

## Out of scope (Plan 44)

Patchright · form-map / step-nav model changes · new captcha farms · inventing profile answers · board Easy-Apply as primary path · cohort-scoped KPI filter · Softgarden Absenden heuristic edits unless live triage proves a concrete bug.
