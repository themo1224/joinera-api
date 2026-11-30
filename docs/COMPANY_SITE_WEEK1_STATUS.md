# Week 1 live proof — status

**Date:** 2026-11-30  
**Related:** [COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md) · [COMPANY_SITE_SUCCESS_RATE_70_80.md](./COMPANY_SITE_SUCCESS_RATE_70_80.md) · [COMPANY_SITE_GO_LIVE.md](./COMPANY_SITE_GO_LIVE.md)

---

## CapSolver decision (locked for now)

**Skipped for now — pending PM.**

- We are **not** provisioning `MODE_B_CAPTCHA_CAPSOLVER_API_KEY` until PM approves spend/ToS.
- Softgarden/token captchas will stay **retryable / residual**, not the 70% path.
- DE VPS (headed Chrome) may still run; residential proxy also deferred unless PM unlocks later.
- This does **not** change §9 DoD: live thank-you ≥70% for 2 weeks still needs CapSolver (or equivalent) for Softgarden-heavy volume.

Env names left scaffolded empty: `MODE_B_CAPTCHA_PROVIDER=capsolver`, `MODE_B_CAPTCHA_CAPSOLVER_API_KEY=` (root `.env` / worker).

---

## Already green (engineering / env)

- `JOINERA_APPLY_CAP=25` + `JOINERA_APPLY_CAP_WINDOW=weekly`
- Board apply off; Mode B driver=http; headed Softgarden (`MODE_B_HEADLESS=0`)
- `joinera:company-site-go-live-check` hard pass + apply-cap warn false
- Baseline `joinera:live-proof-report` exists (`weekVolume` MISS — N=0)
- Cohort curation tooling: `week1_listing_inventory.php`, `week1_validate_cohort.php`, `week1_patch_apply_urls.php`, safe `week1_write_status.php` (does not wipe filled cohort)

---

## Next step

**Cohort ready / waiting on CapSolver PM.**

Engineering path is shipped. Ops still must:

1. Run inventory (`week1_db_snapshot` / `week1_listing_inventory`) and curate ≥8 usable Softgarden/swisslife **form** URLs + enough other company forms for N=25.
2. If Softgarden sparse: patch same-job listings via `apply_url_patches.json` + `week1_patch_apply_urls.php`.
3. Fill `api/storage/app/live-proof/cohort.json` and pass `week1_validate_cohort.php`.
4. Prep one proof candidate (approved, Ready GMX, real CV/cover — never invent facts).
5. **Do not** Staff-queue Softgarden-heavy Week 1 for the 70% KPI until PM unlocks CapSolver.

Optional after cohort+candidate: small headed smoke (1–2 applies) to measure captcha/stop mix — KPI week still waits on CapSolver + full N=25.

See curation rules + CLIs in [COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md) (Cohort curation section).

---

## Ask PM

Approve CapSolver top-up (~$5–10 is enough for Weeks 1–2 solve volume) + ToS, then resume Day-0 unlock → queue → `joinera:live-proof-report --days=7 --write`.
