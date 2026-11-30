# Company-site apply — Success Rate Plan (70–80%)

**Status:** Proposed (2026-11-29)  
**Audience:** Product owner + engineering  
**Goal:** Real employer **thank-you / application received** on **70–80%** of eligible Mode B applies.  
**Priority lock:** Success rate first. Speed, cost, and AI tokens are allowed to be high.

**Canonical copy:** [docs/COMPANY_SITE_SUCCESS_RATE_70_80.md](../../docs/COMPANY_SITE_SUCCESS_RATE_70_80.md)  
**Related:** [COMPANY_SITE_APPLY_PLANS.md](./COMPANY_SITE_APPLY_PLANS.md) (Plans 1–35) · `browser-worker/AGENTS.md`

---

## 1. What “70–80%” means (denominator)

Count only applies that start with a **verified company apply-form URL** (not board Easy-Apply, not bare homepage).

| Metric | Definition | Target |
|--------|------------|--------|
| **Primary** | `thank-you confirmed` ÷ `attempts that opened a real company form URL` | **70–80%** |
| Stretch slice | Same, Softgarden / known ATS only | **80–85%** |
| Out of scope for this % | Matches with no usable URL (intake miss) — track separately as intake yield |

**Success = live thank-you**, not mock soak, not “filled form”, not Staff “Mark submitted” without proof.

---

## 2. Honest ceiling reminder

| Mode | Realistic max |
|------|---------------|
| Best engineering + solvers + AI + Staff for login/2FA only | **~70–80%** |
| Softgarden-like curated | **~80–85%** |
| 90%+ all sites, zero humans | **Not realistic** |

This plan aims at the **70–80%** band. Anything left is login/2FA, dead pages, or questions no one answered.

---

## 3. Tools / modules we need

| # | Tool | Why | Must have? |
|---|------|-----|------------|
| T1 | **Paid captcha solver API** (e.g. CapSolver / 2Captcha / Anti-Captcha) | Clears reCAPTCHA / hCaptcha / Turnstile / many FriendlyCaptcha walls that kill submit today | **Yes** for 70%+ |
| T2 | **Sticky residential proxies (DE)** | Fewer IP / risk-score rejects; bind proxy session to captcha token | **Yes** |
| T3 | **Real Chrome channel** (not only bundled Chromium) + persistent profile per candidate×site | Lower bot fingerprint vs bare Playwright | **Yes** |
| T4 | **Anti-detect / patched browser** (e.g. Patchright or managed browser CDP) | Survive Cloudflare / enterprise bot walls on career hosts | Strongly recommended |
| T5 | **Live apply proof harness** | Measure real thank-yous weekly (not fixtures) | **Yes** (measurement) |
| T6 | **Observability** (attempt funnel + stop_reason + captcha method + ATS hint) | Know which 20–30% still fail | **Yes** |

**Policy unlock required:** Plans 1–35 / current worker **ban captcha farms and stealth**. To chase 70–80%, Product must explicitly allow **T1 + T3/T4** (document ToS/legal acceptance).

---

## 4. AI we should use

| Layer | Model class | Job | Notes |
|-------|-------------|-----|--------|
| **Form brain** | Strong multimodal / large text model (e.g. GPT-5-class or Claude Opus-class) | List fields, map candidate→labels, refuse inventing | Prefer accuracy over cheap |
| **Step nav** | Same tier (or dedicated tool-calling model) | When heuristics miss Next / cards / path CTAs — see full page, pick one safe click | Raise AI budget; allow more calls per apply |
| **Custom Q answers** | Same tier + structured profile memory | Map Staff-filled About / labeled answers → arbitrary form labels on retry | Critical for unattended rate |
| **Confirm success** | Smaller / fast model OK as second opinion | Ambiguous thank-you pages | Keep regex primary; AI secondary |
| **Do not use AI for** | Captcha image puzzles | Use solver API (T1), not vision guessing | More reliable |

**Rule:** More tokens are fine. Cap only on **unsafe** actions (login/LinkedIn/Cancel blocklist stays).

---

## 5. Code to improve (by area)

### 5.1 Intake → usable apply URL (biggest free win)

| Change | Where |
|--------|--------|
| Never persist bare homepage as `apply_url` | `ApplyUrlPreference`, AA Ausbildung adapter |
| Harden Azubiyo interstitial → company deep link | `AzubiyoExternalApplyResolver` |
| Prefer real apply path over listing/board URL | All intake adapters |
| Pre-queue probe: URL opens a form (or mark `needs_company_apply_link`) | New claim/queue gate |
| Live catalog filled with real public apply URLs (submit-allowed in staging) | `real-sites-catalog.json` + soak |

### 5.2 Browser worker — submit path

| Change | Where |
|--------|--------|
| Integrate captcha solver (token inject + wait verify) | `captcha-resolve.js` (replace “pause only” for supported types) |
| Proxy + Chrome channel + persistent context | `company-site.js` / server launch |
| Longer step budget; resume mid-wizard when possible | `company-site.js`, Laravel retry |
| Stronger Softgarden FRC + Absenden settle | Softgarden paths in `form-fill.js` |
| Upload settle for dropzones / remounts | `form-fill.js` |
| Thank-you confirmation: poll longer; reduce false negatives | `confirmSuccess` |

### 5.3 Form brain / matching

| Change | Where |
|--------|--------|
| Generic `Label: value` mapper from About / Staff notes | `form-match.js`, `ModeBCandidatePack` |
| Dedicated phone (and PLZ) profile fields in Staff UI | Applicant form + pack |
| AI match fallback when heuristics miss required field | New internal AI map endpoint (like step-nav) |
| Never invent; but **do** reuse Staff answers on retry | missing_info loop |

### 5.4 Staff assist (only for residual)

| Change | Where |
|--------|--------|
| Same-session break-in **or** clear “robot stopped — finish this URL” (today’s model) | Prefer: solver first; Staff only login/2FA |
| Faster “Need: labels” + highlight + retry | Already partly done — finish custom Q round-trip |

### 5.5 Measurement

| Change | Where |
|--------|--------|
| Weekly live cohort report: thank-you % by ATS / stop_reason | Ops report + new live soak job |
| Kill vanity metrics (fixture soak ≠ production success) | Docs + dashboards |

---

## 6. Logic to change (product rules)

| Current rule | Change for 70–80% |
|--------------|-------------------|
| No captcha farms / token APIs | **Allow** paid solvers for supported captcha types |
| Captcha → Staff opens URL in their browser | **Solver in robot session first**; Staff only if solver fails or login/2FA |
| AI step-nav small budget | **Raise** max AI nav calls / page snapshots per apply |
| Custom questions → pause forever if unmapped | **Staff fill once → map on retry** (generic label answers) |
| Retry from step 0 | Prefer **idempotent resume** / fewer wasted attempts |
| Live probe never submits | Staging **allowed submit** on opted-in public posts for proof |
| Success-first already locked | Keep; do not re-optimize for speed |

**Keep unchanged:** never invent candidate facts; never prefer board Easy-Apply; hard nav blocklist (Login/LinkedIn/Cancel/destructive).

---

## 7. Work packages (Plans 36–45)

| # | Plan | Outcome |
|---|------|---------|
| **36** | **Success denominator + live KPI** | Define eligible attempt; dashboard = real thank-you % |
| **37** | **Intake URL quality** | Queue only verified form URLs; homepage/board never “ready” |
| **38** | **Captcha solver integration** | T1 in `captcha-resolve`; audit method; fail→Staff |
| **39** | **Browser trust stack** | Chrome + sticky DE proxy + persistent profile (± Patchright) |
| **40** | **AI form-map upgrade** | Strong model maps all labels; custom Q round-trip |
| **41** | **AI step-nav budget** | More calls, full-page context, stuck recovery |
| **42** | **Wizard durability** | Mid-flow resume / less restart-from-zero |
| **43** | **Upload + Softgarden harden** | CV settle, Absenden, FRC before submit |
| **44** | **Live proof program** | Weekly N real applies; publish success by ATS — see [COMPANY_SITE_LIVE_PROOF.md](../../docs/COMPANY_SITE_LIVE_PROOF.md) (`joinera:live-proof-report`, Softgarden slice on ops report) |
| **45** | **Staff residual only** | Login/2FA/unsolved captcha only; shrink pause rate — see [COMPANY_SITE_STAFF_RESIDUAL.md](./COMPANY_SITE_STAFF_RESIDUAL.md) (`staffResidual` on ops report + CapSolver/cookie fail taxonomy) |

---

## 8. Expected lift (rough)

| Package | Approx. thank-you lift |
|---------|------------------------|
| 37 Intake URLs | +5–12 pp on queued set |
| 38 Captcha solvers | +5–12 pp |
| 39 Browser trust | +4–10 pp |
| 40–41 Better AI | +5–10 pp |
| 42–43 Durability / Softgarden | +3–8 pp |
| Combined (overlap) | lands in **~70–80%** on eligible URLs |

---

## 9. Definition of done

1. **Primary KPI ≥ 70%** for 2 consecutive weeks on ≥ 50 live eligible applies.  
2. Softgarden/curated slice **≥ 80%** in the same window.  
3. Top stop reasons after that are mostly **login / 2FA / no Staff answer** — not captcha, not bad URL, not “stuck next”.  
4. Fixture soak remains green but is **not** the go-live gate; **live thank-you %** is.

**Week 1 closeout (Plans 44–45):** Ops runs the live-proof sequence in [COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md) (N=25, Softgarden ≥8, headed worker, residual triage). That is the first of the two consecutive weeks — not a new Plan 46. Full §9 still needs Week 2 and ≥50 eligible in the two-week window. Softgarden Absenden / form-map / Patchright remain out of scope unless live triage proves a concrete bug.

---

## 10. One-line PO decision

**To reach 70–80%, approve:** captcha solver + residential proxy + stronger AI form/nav + intake URL gate + live measurement.  
Without the captcha/policy unlock, expect to stay near **Staff-babysat ~55–60%**, not 70–80%.
