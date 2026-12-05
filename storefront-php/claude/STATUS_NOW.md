# STATUS NOW (after p24b)

Built: dist\pratyangi-staging_v50.zip + pratyangi-live_v50.zip (version.txt v50, not deployed). SQL to run before the newsletter form: dist\pratyangi-v50_update.sql (sql/020_newsletter.sql). Notes: dist\pratyangi-v50_NOTES.md. SHA256: dist\v50_SHA256.txt.

Done since v49 (all green, snapshots in .claude/snapshots/p21*, p22*, p23*, p24*):
- p21-p21d home hero (reference docs/reference/hero_ref_v50.png), served webp copies in public/assets/hero (originals excluded from zips by tools/build_deploy.ps1), cookie card.
- p22/p22b Shiprocket login lock (30 min, one warn) and paused login does not use an attempt; cron line for tools/shipments_job.php is in dist notes (every 15 min).
- p23-p23e home sections to match docs/reference/home_full_ref_v50.png: category circles + arrows, shared .pf_soonBadge tag, empty-state cards (reviews, offers), newsletter (POST /api/v1/newsletter/subscribe, table newsletter_subscribers), footer app badges removed (TODO in footer.php).
- p24 delivery card in the pincode box (server field "eta"), mobile "Try it on with AI" pill, smaller YEEDI card.
- p24b: "Your Try-On Access" + "How access grows" moved after "Loved by our Customers" (partials/tryon_access.php, #try-access); free-delivery strip hides once the pincode card shows.

Open / waiting on the owner:
- Try-on tier texts and limits (do not change).
- "100% secure checkout with Razorpay" / "Shipping across India" on the Why cards were approved by the owner in p23d.
- Payments row in the footer still hidden while payments are off. Newsletter sends no mail yet.
- Final visual check of the new section order and the pincode strip (only tests ran for p24b).

Rules to keep: snapshot first; each test once to .tmp\<task>_<test>.txt; browser tests only through tools\run_db.ps1 -Only <name>; stop ngrok, dev shop 8100, ERP 8095 and MySQL 3399 after every task.
