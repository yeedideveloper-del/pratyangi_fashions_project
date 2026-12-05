<?php
declare(strict_types=1);

// No database, no network. FIX2: "Use my location" and pincode -> city/state (app/Shipping/Geocoder.php, routes, address-book.js initGeo).
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/Helpers.php';

use Pratyangi\Shipping\Geocoder;

$t = new TestCase('geo_test');
$rev = '{"address":{"road":"Road No. 5","suburb":"Banjara Hills","city":"Hyderabad","state":"Telangana","postcode":"500 034","country_code":"in"}}';
$pinAnswer = '[{"address":{"city":"Hyderabad","state":"Telangana","postcode":"500034","country_code":"in"}}]';

$t->test('reverse: address fields, one call per position a day, nothing about the position on disk', function () use ($t, $rev): void {
    $dir = Tmp::dir('pf_geo_');
    $calls = [];
    $fetch = static function (string $url) use (&$calls, $rev): ?string { $calls[] = $url; return $rev; };
    $g = new Geocoder($dir, new FixedClock(1_800_000_000), str_repeat('p', 40), null, $fetch);
    $want = ['street' => 'Road No. 5, Banjara Hills', 'city' => 'Hyderabad', 'state' => 'Telangana', 'pincode' => '500034'];
    $t->same($want, $g->reverse(17.41234, 78.43456));
    $t->same($want, $g->reverse(17.41234, 78.43456), 'second time from the cache');
    $t->same(1, count($calls), 'one Nominatim call');
    $t->contains('https://nominatim.openstreetmap.org/reverse?format=jsonv2&addressdetails=1&zoom=18&lat=17.412340&lon=78.434560', $calls[0]);
    $disk = '';
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) as $f) {
        $disk .= is_file($f) ? basename($f) . file_get_contents($f) : '';
    }
    $t->ok(!str_contains($disk, '17.41') && !str_contains($disk, '78.43'), 'no coordinate in any cache file name or body');
    $t->same(null, $g->reverse(95.0, 10.0), 'out of range: no call');
    $t->same(1, count($calls));
});

$t->test('reverse: outside India, a failed call, no pepper = no cache', function () use ($t): void {
    $dir = Tmp::dir('pf_geo_');
    $n = 0;
    $g = new Geocoder($dir, new FixedClock(1_800_000_000), null, null, static function () use (&$n): ?string { $n++; return $n === 1 ? '{"address":{"city":"Paris","country_code":"fr"}}' : null; });
    $t->same(null, $g->reverse(48.85, 2.35));
    $t->same(null, $g->reverse(48.85, 2.35), 'a failed call answers null');
    $t->same(2, $n, 'nothing cached without a pepper');
});

$t->test('Nominatim policy: identifying User-Agent, at least 1 second between calls', function () use ($t, $pinAnswer): void {
    $t->contains('PratyangiFashions-Shop/1.0', Geocoder::USER_AGENT);
    $t->same('© OpenStreetMap contributors', Geocoder::ATTRIBUTION);
    $times = [];
    $g = new Geocoder(Tmp::dir('pf_geo_'), new FixedClock(1_800_000_000), null, null, static function () use (&$times, $pinAnswer): ?string { $times[] = microtime(true); return $pinAnswer; });
    $g->pincode('500034');
    $g->pincode('500035');
    $t->ok($times[1] - $times[0] >= 0.99, 'second call waited ' . round($times[1] - $times[0], 3) . ' s');
    $t->same(['city' => 'Hyderabad', 'state' => 'Telangana'], $g->pincode('500034'), 'from the cache');
    $t->same(2, count($times));
    $t->same(null, $g->pincode('012345'), 'bad pincode: no call');
});

$t->test('routes: reverse needs sign-in and never takes the position in the URL; pincode ?fill=1 adds city and state', function () use ($t, $pinAnswer): void {
    $app = Helpers::app();
    $r = $app->handle(Helpers::request('POST', '/api/v1/geo/reverse', ['Origin' => Helpers::ORIGIN], ['lat' => 17.4, 'lon' => 78.4]));
    $t->same(401, $r->status(), 'signed out');
    $app->geocoder(static fn (): ?string => $pinAnswer);
    $plain = json_decode($app->handle(Helpers::request('GET', '/api/v1/pincode/500034'))->body(), true);
    $t->same(null, $plain['city'], 'the product page check is unchanged (no lookup)');
    $filled = json_decode($app->handle(Helpers::request('GET', '/api/v1/pincode/500034?fill=1'))->body(), true);
    $t->same(['Hyderabad', 'Telangana', '© OpenStreetMap contributors'], [$filled['city'], $filled['state'], $filled['attribution']]);
    $t->same([20, 3600, false], \Pratyangi\Http\RateLimiter::BUCKETS['geo']);
});

$t->test('the address form has the button and a live status line', function () use ($t): void {
    $html = \Pratyangi\Views\View::render('partials/address_dialog', []);
    $t->contains('<button type="button" class="pf_geoBtn" data-pf-geo>', $html);
    $t->contains('Use my location</button><p class="mdI9xa_note" data-pf-geo-status role="status" aria-live="polite"></p>', $html);
});

$t->test('address-book.js: permission asked only on tap; denied = clear message; success fills; pincode fills only empty fields', function () use ($t): void {
    $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/address-book.js');
    $t->ok(preg_match('/\(function initGeo\(\) \{.*?\n  \}\)\(\);/s', $js, $m) === 1, 'initGeo block');
    $harness = <<<'JS'
function El(tag){this.tagName=tag;this.value='';this.attrs={};this.ls={};this.textContent='';this.disabled=false;this.options=[];}
El.prototype.getAttribute=function(k){return k in this.attrs?this.attrs[k]:null};El.prototype.setAttribute=function(k,v){this.attrs[k]=String(v)};
El.prototype.removeAttribute=function(k){delete this.attrs[k]};El.prototype.addEventListener=function(e,f){this.ls[e]=f};El.prototype.dispatchEvent=function(){return true};
var f={street:new El('INPUT'),city:new El('INPUT'),state:new El('SELECT'),pincode:new El('INPUT')};
f.state.options=[{value:''},{value:'Telangana'},{value:'Karnataka'}];
var btn=new El('BUTTON'),status=new El('P'),out={},asked=0,posts=[],mode='deny';
var doc={querySelector:function(s){if(s==='[data-pf-geo]')return btn;if(s==='[data-pf-geo-status]')return status;var k=(s.match(/data-pf-field="(\w+)"/)||[])[1];return f[k]||null;}};
var answer={street:'Road No. 5',city:'Hyderabad',state:'telangana',pincode:'500034',attribution:'© OpenStreetMap contributors'};
var win={Event:function(t,o){this.type=t;this.bubbles=!!(o&&o.bubbles)},document:doc,navigator:{geolocation:{getCurrentPosition:function(ok,bad){asked++;if(mode==='deny')bad({code:1});else ok({coords:{latitude:17.4,longitude:78.4}});}}},
  fetch:function(url,o){posts.push([url,o&&o.method||'GET',o&&o.body||'']);var d=url.indexOf('/pincode/')>0?{city:'Mysuru',state:'Karnataka'}:answer;
    return Promise.resolve({ok:true,json:function(){return Promise.resolve(d);}});}};
(function(win){var doc=win.document;
JS;
    $harness .= $m[0] . <<<'JS'
out.askedBeforeTap=asked;
btn.ls.click();out.denied=status.textContent;out.btnBack=!btn.disabled;
mode='ok';btn.ls.click();
setTimeout(function(){out.filled=[f.street.value,f.city.value,f.state.value,f.pincode.value];out.ok=status.textContent;out.post=posts[0];
  f.city.value='My typed city';f.city.ls.input();f.state.value='';f.pincode.value='570001';f.pincode.ls.input();
  setTimeout(function(){out.afterPin=[f.city.value,f.state.value];out.pinUrl=posts[1][0];console.log(JSON.stringify(out));},20);},20);
})(win);
JS;
    $file = Tmp::dir('pf_geojs_') . '/h.js';
    file_put_contents($file, $harness);
    $p = proc_open(['node', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $raw = $p === false ? null : stream_get_contents($pipes[1]);
    $err = $p === false ? '' : stream_get_contents($pipes[2]);
    if ($p !== false) {
        proc_close($p);
    }
    if ($err !== '') {
        $t->ok(false, 'node: ' . substr($err, 0, 400));
        return;
    }
    if (!is_string($raw) || $raw === '') {
        echo "  SKIP   node not available\n";
        return;
    }
    $o = json_decode($raw, true);
    $t->same(0, $o['askedBeforeTap'], 'no permission prompt before the tap');
    $t->same('Location permission was not given. Please type your address.', $o['denied']);
    $t->ok($o['btnBack'], 'the button works again after a refusal');
    $t->same(['Road No. 5', 'Hyderabad', 'Telangana', '500034'], $o['filled'], 'state matched to the list ignoring case');
    $t->contains('Please check it', $o['ok']);
    $t->contains('© OpenStreetMap contributors', $o['ok']);
    $t->same(['/api/v1/geo/reverse', 'POST', '{"lat":17.4,"lon":78.4}'], $o['post'], 'the position goes in a POST body only');
    $t->same(['My typed city', 'Karnataka'], $o['afterPin'], 'a typed city is kept; the empty state is filled');
    $t->same('/api/v1/pincode/570001?fill=1', $o['pinUrl']);
});

exit($t->finish());
