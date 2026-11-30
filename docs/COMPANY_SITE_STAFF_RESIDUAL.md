# Company-site Staff residual (Plan 45)

Staff Plan B should be the **last resort** for Mode B walls: **login_wall**, **two_factor**, or **genuinely unsolved captcha**. Cookie CMP noise and CapSolver misconfig should not dominate the Blocks queue.

**Related:** [COMPANY_SITE_SUCCESS_RATE_70_80.md](./COMPANY_SITE_SUCCESS_RATE_70_80.md) · [COMPANY_SITE_LIVE_PROOF.md](./COMPANY_SITE_LIVE_PROOF.md) · [COMPANY_SITE_GO_LIVE.md](./COMPANY_SITE_GO_LIVE.md) · repo canonical: [docs/COMPANY_SITE_STAFF_RESIDUAL.md](../../docs/COMPANY_SITE_STAFF_RESIDUAL.md)

---

## Residual vs non-residual

| Kind | Role |
|------|------|
| `login_wall` | Residual — Staff finishes company login |
| `two_factor` | Residual — Staff finishes 2FA / codes |
| `captcha` | Residual — only after CapSolver/FRC/checkbox exhausted (hard wall) |
| `cookie_wall` | Non-residual wall — dismiss budget first; still may pause as last resort |
| `missing_info` | Profile Staff (Need labels) — **not** wall residual; keep Need → fill → retry |

---

## Worker behavior (Plan 45)

- **Cookie:** up to 3 dismiss passes before `cookie_wall` challenge.
- **Captcha:** CapSolver missing / mount flake → `outcome: retryable` (`captcha_solver_not_configured`, `captcha_widget_mount_timeout`, `captcha_solver_*`) — **no** BlockEvent.
- **Hard walls** still pause: `hard_captcha_wall`, `image_challenge_requires_human`, exhausted FRC (`frc_widget_unclickable`), checkbox unsolved after attempt.
- **confirm_only** resume unchanged — never double Absenden.

---

## Env names only

- `MODE_B_CAPTCHA_PROVIDER=capsolver`
- `MODE_B_CAPTCHA_CAPSOLVER_API_KEY`
- `MODE_B_CAPTCHA_TRUST_MODE` / `MODE_B_CAPTCHA_ALLOW_PROXYLESS_FALLBACK`
- `MODE_B_BROWSER_PROXY_*` (sticky session when `proxy_bound`)
- `MODE_B_CAPTCHA_MOUNT_WAIT_MS`, `MODE_B_CAPTCHA_FRC_WAIT_MS`, `MODE_B_CAPTCHA_CHECKBOX_WAIT_MS`

Without CapSolver configured, token captchas become **retryable** so ops can fix env — they should not open Staff captcha blocks.

---

## Measurement

- Ops report / Admin: **Residual pause rate** = eligible residual challenges ÷ eligible attempts (`liveThankYou.staffResidual.residualChallengeRate`).
- Also: `residualKinds`, `nonResidualKinds.cookie_wall`, `openBlocksByKind`, `missingInfoOpenBlocks`.
- Live proof markdown: `php artisan joinera:live-proof-report --days=7 --write` includes a Staff residual section.

Success signal after a Plan 44 week: top Staff work is login / 2FA / unsolved captcha — not cookie or solver-misconfig.

---

## Triage matrix (Week 1+)

Use `php api/scripts/probe_app.php <application_id>` plus `joinera:live-proof-report` `topStopReasons` / `staffResidual`.

| Signal | Action |
|--------|--------|
| `login_wall`, `two_factor`, hard `captcha` after solver exhausted | **Staff Plan B** (residual) |
| `missing_info:*` / open missing_info blocks | **Staff Need-labels** → fill → retry (not wall residual) |
| `captcha_solver_not_configured`, mount/timeout retryables, missing CapSolver/proxy | **Ops env fix** — not Staff volume; not engineering if unset |
| Dominant `cookie_wall` | Ops/consent path; code PR only if dismiss budget still fails after env green |
| Ineligible stops (`missing_company_apply_url`, board/homepage/weak URL, `cap_reached`, mailbox/profile) | **Curation / cap / candidate ops** — outside thank-you % |
| Dominant `stuck_next_no_progress`, `confirmation_not_found` (esp. post `submit_clicked`), `softgarden_cv_not_ready` **with** CapSolver+headed green | **Follow-up engineering PR** (separate from live-proof closeout) |
| Softgarden Absenden heuristic | **Do not change** unless live triage proves a concrete bug |

---

## Out of scope

Patchright · new captcha farms · form-map/step-nav model changes · inventing candidate facts · board Easy-Apply · removing `missing_info` Staff path · same-session Staff browser break-in.
