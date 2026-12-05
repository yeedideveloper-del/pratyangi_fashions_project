# Performance

## Before (2026-11-04, local, v13 code)
Setup: tools\start_dev.ps1 (shop 127.0.0.1:8100, scratch ERP 8095), headless Chrome, 390x844 mobile, CPU 4x slower, slow 4G (150 ms, 1.6 Mbps down), cache off, cold load + 5 s quiet. LCP/CLS from PerformanceObserver, TBT = sum of long tasks over 50 ms. One run per page.

| Page | LCP ms | CLS | TBT ms | After (FIX2) LCP / CLS / TBT |
|---|---|---|---|---|
| home `/` | 4668 | 0 | 191 | **1504** / 0 / 16 (gzip on); 3672 / 0 / 17 with no gzip |
| collection `/collection/sarees` | 3172 | 0 | 25 | not re-measured |
| new arrivals `/new-arrivals` | 3188 | 0 | 0 | not re-measured |
| product `/product?sku=IT-BADIMG-1` | 2656 | 0 | 0 | not re-measured |
| bag `/bag` | 2492 | 0 | 0 | not re-measured |
| account `/account` (signed out: 302 to login) | 3044 | 0 | 5 | not re-measured |

## After (2026-11-04, FIX2 code)
Same script and settings as Before. Changes: hero `stage.webp` preloaded (`fetchpriority=high`), gzip (mod_deflate) in `public/.htaccess`. Already in place before FIX2: srcset/sizes on product and card pictures, CSS/JS linked as `name?v=<hash>` and kept 1 year (`immutable`), HTML `private, no-cache`.
php -S cannot gzip, so the "gzip on" run used a local router (php -S + gzencode for CSS/JS/SVG/HTML, the .htaccess cache rule) on 127.0.0.1:8101, standing in for Apache mod_deflate. With gzip the two big style sheets drop from 109 KB + 97 KB to 21 KB + 22 KB; they were what held the first paint (done at 3.4 s before, 1.25 s after). The stage picture is the LCP element in both. One run each.

Notes: local php -S, no gzip, scratch-ERP products. The product is the scratch ERP's first item (broken-image test SKU), so its LCP is not typical. Account was measured signed out. Single runs: expect about ±10%.
