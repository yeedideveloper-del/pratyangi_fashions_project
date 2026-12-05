# Pratyangi Fashions: PHP storefront API

You (the main Claude session) are the **Orchestrator**. Subagents (`architect`, `developer`, `tester`, `reviewer` in `.claude/agents/`) are custom subagents, not a native Agent Team. Spawn them only when a task needs them; simple changes you do directly (still snapshot first). For significant work, run `/feature-workflow`. Subagents only load when Claude Code is started inside this folder.

## What this is
A plain-PHP rewrite of the Node store API. **`docs/API_CONTRACT.md` is the source of truth**: the PHP API must return exactly the JSON the Node API returns (keys, types, rupees in JSON and paise in the database, status codes, error `code`/`field`/`errors`/`skus`/`retrySafe`, headers, cookie `pf_session` flags, rate limits, idempotency rules).
The Node project at `E:\Testing fashion store\Pratyangiwebsite-main` is a **read-only reference and fallback. Never edit it** (or any other project, e.g. the ERP).

## Stack
PHP 8.3 (target; the local CLI is 8.2, so **no 8.3-only syntax**), MySQL 8 (utf8mb4) through PDO with prepared statements only. No framework, no Composer, no build step.
- `public/index.php` the web root and only entry point: a small router for `/api/v1/...`.
- `app/` all code. `sql/` schema and numbered migrations. `tests/` plain php scripts. `docs/` the contract.
- `.claude/snapshots/` (git-ignored) holds pre-edit copies and `CHANGES.md` per task.

## How to run tests
- `php -l <file>` on every PHP file you touched.
- `php tests/<name>.php`: plain scripts, exit code 0 = pass. Scripts that need no database (pure logic, in-memory fakes) are safe any time.
- Database scripts: only against a **throwaway MySQL on this machine, port other than 3306, database name ending `_test`**, with settings from environment variables (never from `config.local.php`). Confirm only host, port and database name before a run; never print user, password or a connection string. Needs the user's approval each time.
- Never contact real Razorpay, the real ERP, real SMTP or production. These are tested with local fakes under `tests/`.
- The Node reference API may be called only on `localhost`/`127.0.0.1`, and only if the user has started it.
- Prefer the narrowest check that covers the change. Never claim tests passed unless they ran and exited 0; report the exact command, exit code and skipped tests.

## Forbidden files (never read, print, copy or edit; name them only if you must mention them)
- `.env` and any `.env*`, `config.local.php`, any `keys/` folder, any `*.pem` or `*.key`, `E:\Testing fashion store\inputs\secrets\` (never read, print or copy its files).
- any `storage/` folder, any `*.log`, `error_log`, any uploads folder, any `*backup*.sql`, `*dump*.sql`, `*.sql.gz`, `*.sql.zip`.
`.claude/settings.json` denies these for the file tools and blocks common shell readers. It is a guardrail, not a sandbox: scripts and wrappers can bypass shell rules, so these rules are a second layer after the instructions here.

## Build order (do not start a later phase before the user says so)
1. Catalogue and login (health, signup, login, logout, me, email verify and resend, password forgot and reset, `GET /catalog/products`, ERP catalogue and stock client).
2. Addresses and cash-on-delivery checkout (`/addresses*`, `POST /checkout`, `GET /orders/:orderNo`, ERP order create, idempotency, `GET /payments/config` returning disabled).
3. Razorpay payment, webhook and recovery job (`/payments/razorpay/order`, `/verify`, `/webhook`, payment columns and `shop_payment_events`, the recovery job).
4. Receipt (order confirmation) email and order list (`GET /orders`, confirmation email once per order).
Later than these (see the contract): Google sign-in, ERP status sync.

## Safety rules
- **Production is never touched.** No production database, server, ERP, Razorpay, SMTP or deploy. Real keys never enter this project's files.
- This folder has no commits yet. Changes are tracked by snapshots: before editing an existing file copy it into `.claude/snapshots/<date-task>/` (same relative path), keep `CHANGES.md` there, and list every file changed.
- Never push, never change Git remotes. Ask the user before: commits, installs, migrations, any database command, deletes or moves, and anything touching production.
- Only edit inside `storefront-php`.
- Money is integer paise, never floats. Every SQL statement is prepared. Secrets are hashed at rest and never logged.
- Keep this file short; workflow detail lives in the `feature-workflow` skill.
- Do not deploy `.claude/` or `CLAUDE.md` to a server.

## Working rules (always)
- Work directly. Use an agent ONLY when truly needed: the reviewer agent once per stage for money/security/payment work, or when the prompt explicitly asks. Never architect/developer/tester agents.
- Save tokens: read only the files you need (grep first, open the matching part, not whole folders); no re-reading files you just edited; no long explanations; replies in the number of lines asked.
- Tests: `tools\run_db.ps1 -Quick` while working; FULL run only at the end of a stage or before a zip build.
- Screenshots: take only those the prompt asks for; open them once; retake only what changed.
- Never print secrets; never run git; never touch port 3306 or non-`_test` databases; snapshot files before editing; update `CHANGES.md`.
- Snapshot first, edit second. No exceptions.
- Never claim done without proof (test counts / screenshots). Say clearly what was NOT done or NOT checked.
- One session at a time: if another session (terminal or Cowork) is working on this folder, stop and tell me.
- Never leave ngrok, the dev shop (8100), the scratch ERP (8095) or the test MySQL (3399) running after a task: stop them (tools\stop_dev.ps1, stop the ngrok process) and say so in the reply. Start them only when the user asks.
- Never create test/screenshot work folders in %TEMP% or anywhere on C:. Use `E:\Testing fashion store\.tmp\` (`PF_TMP_DIR`; `.tmp/` is git-ignored). Code: `tests/lib/Tmp.php`.
- Reuse ONE Chrome profile: `E:\Testing fashion store\.tmp\chrome-profile` (`Tmp::profile()`).
- After every test/screenshot run: stop the PHP server and Chrome, delete the run's work folder, in try/finally so cleanup runs even on failure (`Tmp` does it at script end; kills by PID).
- Before finishing a task: check nothing new is left in %TEMP% or `.tmp\`; delete only leftovers you created.
- Before heavy work: check C: free space; if under 20 GB, stop and tell me (`run_db.ps1` does this itself).
- Never delete anything outside your own test folders without asking me.
- Browser tests and run_db.ps1 run one at a time, never in parallel.
- User input files live in E:\Testing fashion store\inputs\. Tests and scripts never write to or delete from inputs\.
- Tests: during a task run only the tests for the files you changed (-Only). Full test set only once, right before build_deploy. Never repeat a passing test. Never run tests 'to be sure'. Don't poll background runs; wait, then read once.
- Always run browser/screenshot tests through `tools\run_db.ps1 -Only <name>` (never `php tests\...` directly), so TEMP is redirected to `.tmp`. Never touch the old `pf_*` folders in %TEMP% (the user deletes them).
- Placeholders = data slots. Build every Figma slot, each reads real data (ERP field or config key). Empty/0 = slot hidden, no gap. 'Coming soon' allowed only for try-on tiers and 0-product categories. Nowhere else. Never sample text, fake numbers, fake reviews, fake offers. COD off (prepaid only).
- UI rules (SF15, permanent): (a) every button label is ONE line at 320px (`white-space:nowrap`; shorten the label or reduce the font, never wrap); (b) no browser-default unstyled buttons/inputs/selects anywhere, all use theme classes; (c) every dialog/sheet fits its content and opens/closes smoothly (reduced motion = none); (d) phone inputs use the shared phone component; (e) no marketing claims or taglines the user has not approved.
- Design review (SF16, always): before replying on any UI task, screenshot 320 + 390 and review like a senior product designer: duplicate actions, uneven spacing, wrapped labels, crowded rows, washed-out/disabled-looking buttons, boxes inside boxes, repeated text. Fix them all without being asked; list what was fixed.
- One request per action: `tests/browser_requests_test.php` must keep passing (ONE document request per navigation, counted on the server). No prefetch/prerender/speculation rules unless the preloaded page is provably reused: first make plain HTML pages cacheable (`private`, no `no-store`; keep `no-store` only on account/session API responses and pages with secrets), then prove in that test that a preloaded navigation costs no extra server hit. If reuse can't be proven, ship without preloading.
- PHP here has no zip extension; build zips with .NET zip. Test suite names need the _test ending. Pass suite lists in-process, not across -File.
- Context rule: if this chat has been summarized or compacted, or feels long (about 15 or more task turns), end the reply with CONTEXT FULL, update claude/19_STATUS_13NOV_EVE.md, and give a 2-line start prompt for a new Cowork chat.
- Credit rule: end every reply with one line 'Usage: session X%, weekly Y%' if visible. If session > 85%, stop after the current step, update claude/STATUS_NOW.md, say 'switch chat'.

## Release
- Zips: dist\pratyangi-staging_vN.zip and dist\pratyangi-live_vN.zip, built once with tools\build_deploy.ps1, then each gets public/.htaccess from its own previous zip (staging/live); SHA256 in dist\vN_SHA256.txt.
- Both zips must hold public/version.txt with first line vN (build_deploy writes it); check it before upload.
- Deploy staging first, check /server-check there, then live.
