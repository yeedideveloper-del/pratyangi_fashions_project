# AUDIT1 storefront-php (2026-11-04, after v13 build; read-only, nothing changed)

Status: DONE / NEEDS WORK / NOT RELEVANT / UNVERIFIED. Proof is file:line or a test name. "Local" = checked in this code, not on the staging/live server.

Totals: DONE 22, NEEDS WORK 10, NOT RELEVANT 0, UNVERIFIED 5 (37 items).

## Top 10 by risk to real customers
| # | Item | When |
|---|---|---|
| 1 | No self-service data download / account delete (only "write to us", PolicyPages.php privacy "Your rights") | before live |
| 2 | Terms + privacy acceptance not stored (no version, no time); signup checkbox only (auth/signup.php:12) | before live |
| 3 | Logs are deleted on size rotation (Logger.php:158-160), not kept >= 1 year | before live |
| 4 | Prices shown before tax with "x% tax, added" (catalog/product.php:25, partials/products.php:39); customers expect GST-inclusive prices | before live |
| 5 | No 18+ confirmation at signup; only Terms text "You must be 18 or older" | before live |
| 6 | Privacy notice has no right to complain to the Data Protection Board (only Grievance Officer) | before live |
| 7 | No gzip/brotli in public/.htaccess: every HTML/CSS/JS goes uncompressed on mobile data | before live |
| 8 | Secure cookie flag depends on APP_ENV=production on the server (App.php:551); confirm staging/live settings | before live |
| 9 | Home LCP 4.7 s at 390px slow-4G (PERFORMANCE.md), target <= 2.5 s; product images have no srcset/sizes | after live |
| 10 | Keyboard navigation and colour contrast never tested | after live |

## A. Security
| Item | Status | Proof |
|---|---|---|
| Session cookie HttpOnly, SameSite=Lax, Secure | DONE | Http/Response.php:123-130; Secure = isProduction (App.php:551) |
| Secrets never in public/ or JS | DONE | public/ holds only index.php, .htaccess, assets, errors, icons; no key names in public/assets/*.js |
| Prepared SQL | DONE | every query uses prepare(); the 2 raw ->query() calls (Shipping/Shipments.php:123,135) use only class constants |
| Server-side validation | DONE | Auth/Validator.php; http/db tests (db_accounts_test, db_address_test) |
| XSS escaping | DONE | View::e on every printed value (Views/View.php, partials/empty_state.php:16) |
| Tool routes locked (server-check, preview) | DONE | tools/server_check.php:11-13 404 unless key matches; demo screens only with DEMO_UI (App.php:106) |
| Rate limits | DONE | Http/RateLimiter.php:21-40 (login 10/15 min, reset 5/15 min, otp, payment, photo) |
| CORS | DONE | Http/Cors.php:19 exact allow-list, no wildcard |
| Security headers (CSP, HSTS, XFO, nosniff, Referrer-Policy) | DONE | App.php:77-90 (CSP keeps style-src 'unsafe-inline', minor) |
| CSRF | DONE | Http/Csrf.php:9 Origin check + SameSite=Lax |
| Reset / OTP code expiry | DONE | Auth/OtpRepo.php:61 (expires_at > now, consumed_at null) |
| Profile photo type/size limits | DONE | Auth/ProfilePhoto.php:15-17,45-49 (5 MB, JPG/PNG, pixel cap, GD re-encode); profile_photo_test |
| Server-side price before payment | DONE | Orders/OrderPricer.php:11; db_order_test "price tampering ignored" |
| Debug off in production | DONE | bootstrap.php:10 display_errors 0; Config.php:145 APP_ENV defaults to production |
| sql/, tools/, docs/, .git, backups not reachable | DONE (local) | docroot is public/ only; public/.htaccess denies dotfiles; staging docroot not re-checked |
| Dependency list | NEEDS WORK | vendored mail library in app/ with no list of name + version (build_deploy.ps1 header) |

## B. Legal / DPDP
| Item | Status | Proof |
|---|---|---|
| Privacy notice itemised (data, purpose, withdraw, delete, complain, processors) | NEEDS WORK | Web/PolicyPages.php:92-112 has all except complaint to the Data Protection Board |
| Terms + privacy acceptance stored with version + time | NEEDS WORK | auth/signup.php:12 checkbox; no column/table stores it |
| 18+ confirmation | NEEDS WORK | only Terms text (PolicyPages.php terms "Your account") |
| Separate marketing consent | DONE | Auth/ConsentRepo.php:7-40, per channel, time + source + IP; db_consent_numbers_test |
| Data download + account delete | NEEDS WORK | by email only (privacy "Your rights") |
| Retention clean-up codes / sessions / rate_limits | DONE | SessionRepo.php:48, OtpRepo.php:89, RateLimiter.php:110 (shop_password_resets: no purge found) |
| Logs kept >= 1 year | NEEDS WORK | Support/Logger.php:158-160 deletes the older rotated file |
| Price incl. GST before checkout | NEEDS WORK | tax shown "added" on top (catalog/product.php:25, shop/checkout.php:17) |
| No dark patterns / fake timers / unsupported claims | DONE | no countdown/hurry text in app/Views or public/assets (only OTP resend timers in auth.js) |
| Alt text | UNVERIFIED | browser_img_test checks images load; alt quality not checked |
| Contrast AA | UNVERIFIED | no test |
| Keyboard navigation | UNVERIFIED | no test |

## C. Speed
| Item | Status | Proof |
|---|---|---|
| gzip / brotli | NEEDS WORK | public/.htaccess: no mod_deflate / brotli block |
| Static caching | DONE | public/.htaccess: ?v= css/js 1 year immutable, fonts 1 year, images 1 day |
| Image formats / lazy / sizes | NEEDS WORK | home.php: webp + loading=lazy; partials/products.php: no srcset/sizes; public/assets/images 4 MB |
| N+1 queries | UNVERIFIED | not traced |
| Indexes | DONE | sql/005_orders.sql:39-45; sql/009_shipments.sql (awb, shipment) |
| External timeouts | DONE | Erp/ErpClient.php:219-220, Payments/HttpRazorpay.php:77-78, Sms/HttpSmsGateway.php:88-89, Shipping/DelhiveryHttpClient.php:88-89, Auth/GoogleVerifier.php:38 (SMTP not checked) |
| Third-party scripts | DONE | only Google sign-in on sign-in pages, Razorpay on payment (App.php:168,173) |
| JS per page | UNVERIFIED | 15 files, 260 KB total in public/assets; per-page list not counted |
| Core Web Vitals baseline | NEEDS WORK | PERFORMANCE.md: home LCP 4.7 s |
