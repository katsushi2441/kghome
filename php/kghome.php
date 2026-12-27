<?php
/**
 * Kurage 障害者グループホームナビ（kghome）— PHP 1枚 + SQLite で動く。
 *
 * 住所を入れると、近くの障害者グループホーム（共同生活援助）・短期入所・施設入所支援・
 * 自立生活援助・宿泊型自立訓練を距離順に返す。営業時間・電話・サイトつき。
 * 市区町村ごとに公表件数の推移と「前は載っていたのに、いまは載っていない事業所」、
 * さらに**法人ごとに何か所持っていて何か所が消えたか**を出す。
 *
 * 出どころは WAM NET（独立行政法人福祉医療機構）の障害福祉サービス等情報公表システムの
 * オープンデータ。営利・非営利を問わず二次利用できると明記されている公開データ。
 *
 * **この道具が言えること／言えないこと**
 *   言える … 公表データに載っている事業所と、その所在地・連絡先・運営法人
 *   言える … ある時点の公表件数と、番号が公表データから消えたこと
 *   言える … 同じ法人が何か所・何都道府県に持っているか
 *   言えない … 空き状況（公表されていない）。入居の可否は事業所に聞くしかない
 *   言えない … **グループホームの定員**。共同生活援助は全件で定員が空欄（2026年9月末 16,412件で実測）
 *   言えない … 「廃止した」かどうか（消えた理由までは公表データに無い）
 *   言えない … 事業所の質・支援の内容・家賃・食費（公表データに無い）
 *   公表件数の増加は事業所の増加とは限らない。自治体の登録が進んだぶんが混ざる。
 *
 * **法人は法人番号ではなく正規化した法人名で束ねている。**
 *   法人番号には入力ゆれがある（1社に13桁が6種類、13桁でない値604件、空1,513件）。
 *   番号で束ねると同じ法人がばらけて、消えた事業所を数え落とす。
 *   代わりに同名の別法人が混ざるので、画面に法人番号と都道府県を併記する。
 *
 * 置き方:
 *   kghome.php                   … このファイル
 *   kghome_data/kghome.sqlite    … データ（scripts/build_db.py が作る）
 *   kghome_data/.htaccess        … データ直読みの禁止
 *
 * heteml に置くときは、その階層の .htaccess に `AddHandler php-script .php` が要る（既定はPHP5.6）。
 */

// ── 設定 ───────────────────────────────────────────────
$SITE = 'Kurage 障害者グループホームナビ';
$DATA_DIR = __DIR__ . '/kghome_data';
$DB_PATH = $DATA_DIR . '/kghome.sqlite';
$SELF = strtok($_SERVER['SCRIPT_NAME'], '?');           // 例: /kghome.php
$GSI = 'https://msearch.gsi.go.jp/address-search/AddressSearch';
$OGP = 'https://kurage.exbridge.jp/images/ogp/kghome.png';
$KINDS = array('共同生活援助', '短期入所', '施設入所支援', '自立生活援助', '宿泊型自立訓練');
// 画面に出す通り名。「共同生活援助」は制度名で、探している家族はこの言葉で探さない
$ALIAS = array('共同生活援助' => 'グループホーム');
// 定員が公表されているのは3種別だけ。**共同生活援助は全件が空欄**（2026年9月末 16,412件で実測）なので
// 定員のカードも列も出さない。「定員が0」ではなく「公表されていない」。
$NO_CAPACITY = array('共同生活援助', '自立生活援助');
// 都道府県は JIS の順（北海道→沖縄）で出す。文字コード順に並べると「三重県」が先頭に来る。
$PREFS = array('北海道', '青森県', '岩手県', '宮城県', '秋田県', '山形県', '福島県', '茨城県', '栃木県', '群馬県',
    '埼玉県', '千葉県', '東京都', '神奈川県', '新潟県', '富山県', '石川県', '福井県', '山梨県', '長野県',
    '岐阜県', '静岡県', '愛知県', '三重県', '滋賀県', '京都府', '大阪府', '兵庫県', '奈良県', '和歌山県',
    '鳥取県', '島根県', '岡山県', '広島県', '山口県', '徳島県', '香川県', '愛媛県', '高知県',
    '福岡県', '佐賀県', '長崎県', '熊本県', '大分県', '宮崎県', '鹿児島県', '沖縄県');

try {
    $db = new PDO('sqlite:' . $DB_PATH);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Exception $e) {
    http_response_code(500); echo 'データを読み込めませんでした'; exit;
}
$META = array();
foreach ($db->query('SELECT k,v FROM meta') as $r) { $META[$r['k']] = $r['v']; }
$TPS = json_decode($META['timepoints'], true);
$LATEST = $META['latest_tp'];

// ── 行政処分の公表（2026-11-11）────────────────────────────
// 事業所名で検索して来る人が、処分の報道があった日に一気に増える（11/10 恵庭市の1事業所に238人）。
// 処分庁（都道府県・指定都市・中核市）の発表資料を、**書いてあるとおりに**転記して kghome_data/shobun.json に置く。
// 全国を機械で集める元データは無い（WAM NET のオープンデータに処分は入っていない）ので、発表資料を読んで1件ずつ足す。
// 引き当ては事業所番号（名前では引かない。同じ名前の別事業所に付けないため）。報道の記事からは足さない。
$SHOBUN = array();
$sj = @file_get_contents(dirname($DB_PATH) . '/shobun.json');
if ($sj !== false) { $sd = json_decode($sj, true); if (is_array($sd)) { $SHOBUN = $sd; } }
function ymd_ja($d) { return (int)substr($d, 0, 4) . '年' . (int)substr($d, 5, 2) . '月' . (int)substr($d, 8, 2) . '日'; }
function shobun_for($office_nos) {
    global $SHOBUN;
    $hit = array();
    foreach ($SHOBUN as $s) { if (in_array($s['office_no'], $office_nos, true)) { $hit[] = $s; } }
    usort($hit, function ($x, $y) { return strcmp($y['date'], $x['date']); });
    return $hit;
}
function shobun_html($list, $with_name = false) {
    if (!count($list)) { return ''; }
    $today = date('Y-m-d');
    $o = '<h2 id="shobun">行政処分の公表</h2>';
    foreach ($list as $s) {
        $state = '';
        if (!empty($s['from']) && !empty($s['to'])) {
            $state = $today < $s['from'] ? '（これから始まります）' : ($today > $s['to'] ? '（期間は終わっています）' : '（いま期間中です）');
        }
        $o .= '<div class="panel" style="border-left:5px solid #c9853a">'
            . '<p style="margin:0 0 10px"><b>' . h(ymd_ja($s['date'])) . '、' . h($s['authority']) . 'が'
            . ($with_name ? '「' . h($s['office_name']) . '」について' : 'この事業所について') . '、次の行政処分を公表しています。</b></p>'
            . '<div class="tscroll"><table class="t" style="min-width:0"><tbody>'
            . '<tr><th style="width:7.5em">処分の内容</th><td>' . h($s['action']) . '</td></tr>';
        if (!empty($s['from'])) {
            $o .= '<tr><th>期間</th><td>' . h(ymd_ja($s['from'])) . ' から ' . h(ymd_ja($s['to'])) . ' まで' . $state . '</td></tr>';
        }
        $o .= '<tr><th>違反事実</th><td>' . implode('<br>', array_map(function ($f) { return '・' . h($f); }, $s['facts'])) . '</td></tr>';
        if (!empty($s['amount'])) { $o .= '<tr><th>不正請求額</th><td>' . h($s['amount']) . '</td></tr>'; }
        $o .= '<tr><th>根拠法令</th><td>' . h($s['law']) . '</td></tr>'
            . '</tbody></table></div>'
            . '<p class="src" style="margin:10px 0 0">出典: <a href="' . h($s['source_url']) . '" rel="nofollow noopener" target="_blank">' . h($s['source']) . '</a>。'
            . '発表資料に書かれている内容をそのまま載せています（' . h(ymd_ja($s['checked'])) . 'に確認）。処分のくわしい内容や、いま利用している方への影響は、処分庁か事業所にお問い合わせください。</p>'
            . '</div>';
    }
    return $o;
}

// ── データの引き当て ────────────────────────────────────
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function n($v) { return number_format((int)$v); }

// ---- AI の検索に出典として引かれる形（2026-12-21）。冒頭に答えの1〜2文・見出しの下に出典/データ時点/最終更新日/件数。全ページ共通 ----
/** 見出しの下に出す「出典・データ時点・最終更新日・件数」の1行。 */
function src_line($extra = '') {
    global $META, $LATEST;
    $b = substr((string)(isset($META['built_at']) ? $META['built_at'] : ''), 0, 10);
    return '<p class="src" style="margin:-4px 0 12px">出典：<a href="' . h($META['source_url']) . '" rel="nofollow">障害福祉サービス等情報公表システム（WAM NET）</a>のオープンデータ'
         . '／データ時点：' . h(tp_label($LATEST))
         . ($b !== '' ? '／最終更新日：<time datetime="' . h($b) . '">' . h(ymd_ja($b)) . '</time>' : '')
         . ($extra !== '' ? '／' . h($extra) : '') . '</p>';
}
/** よくある質問（構造化データの FAQPage と同じ中身）を本文に出す。FAQPage はこれを出すページだけに付ける。 */
function faq_html() {
    if (empty($GLOBALS['FAQ_LD']['mainEntity'])) { return ''; }
    $o = '<h2>よくある質問</h2><div class="panel">';
    foreach ($GLOBALS['FAQ_LD']['mainEntity'] as $q) { $o .= '<h3>' . h($q['name']) . '</h3><p>' . h($q['acceptedAnswer']['text']) . '</p>'; }
    return $o . '</div>';
}

/** 202603 → 2026年3月末 */
function tp_label($tp) { return substr($tp, 0, 4) . '年' . (int)substr($tp, 4) . '月末'; }
/** 202111 と 202609 → 「4年10か月」。期間を手で書かない（時点が増えるたびに古くなる）。 */
function tp_span($from, $to) {
    $m = ((int)substr($to, 0, 4) - (int)substr($from, 0, 4)) * 12 + (int)substr($to, 4) - (int)substr($from, 4);
    $y = intdiv($m, 12); $r = $m % 12;
    return ($y ? $y . '年' : '') . ($r === 6 && $y ? '半' : ($r ? $r . 'か月' : ''));
}
/** 制度名を、探している人が使う言葉に置き換える（共同生活援助 → グループホーム）。 */
function kl($kind) { global $ALIAS; return isset($ALIAS[$kind]) ? $ALIAS[$kind] : $kind; }
/** 種別ごとの色分け。グループホームが主役。 */
function kcls($kind) { return $kind === '共同生活援助' ? 'a' : ($kind === '短期入所' ? 'b' : ''); }

/** 住所を 都道府県 と 市区町村 に割る。政令市は区ではなく市（名古屋市瑞穂区→名古屋市）。 */
function split_address($addr) {
    if (!$addr) return array(null, null);
    if (!preg_match('/^(北海道|東京都|京都府|大阪府|.{2,3}?県)/u', $addr, $m)) return array(null, null);
    $pref = $m[1];
    $rest = mb_substr($addr, mb_strlen($pref, 'UTF-8'), null, 'UTF-8');
    if (preg_match('/^(.+?市)/u', $rest, $m2)) return array($pref, $m2[1]);
    if (preg_match('/^(?:.+?郡)?(.+?[町村])/u', $rest, $m3)) return array($pref, $m3[1]);
    if (preg_match('/^(.+?区)/u', $rest, $m4)) return array($pref, $m4[1]);
    return array($pref, null);
}

/** 住所文字列から「名古屋市瑞穂区」のような区つきの表記を拾う。無ければ空。 */
function ward_of($addr, $city_key) {
    if (!$addr || !$city_key) return '';
    if (preg_match('/' . preg_quote($city_key, '/') . '(.+?区)/u', $addr, $m)) return $city_key . $m[1];
    return '';
}

/** 国土地理院の住所検索。表記をそろえ、緯度経度も取る。落ちたら座標なしで続ける。 */
function geocode($q, $GSI) {
    $out = array('title' => $q, 'lat' => null, 'lon' => null, 'ok' => false);
    $ctx = stream_context_create(array('http' => array('timeout' => 6, 'header' => "User-Agent: kghome/1.0\r\n")));
    $raw = @file_get_contents($GSI . '?q=' . rawurlencode($q), false, $ctx);
    if ($raw === false) return $out;
    $items = json_decode($raw, true);
    if (!is_array($items) || !count($items)) return $out;
    $best = null; $bestScore = -1;
    foreach ($items as $it) {
        $t = isset($it['properties']['title']) ? $it['properties']['title'] : '';
        $score = (mb_strpos($t, $q) !== false ? 2 : 0) + (mb_strpos($t, $q) === 0 ? 1 : 0);
        if ($score > $bestScore) { $bestScore = $score; $best = $it; }
    }
    if (!$best) return $out;
    $out['title'] = isset($best['properties']['title']) ? $best['properties']['title'] : $q;
    if (isset($best['geometry']['coordinates'][0])) {
        $out['lon'] = (float)$best['geometry']['coordinates'][0];
        $out['lat'] = (float)$best['geometry']['coordinates'][1];
        $out['ok'] = true;
    }
    return $out;
}

function hav($lat1, $lon1, $lat2, $lon2) {
    $r = 6371.0;
    $p = M_PI / 180;
    $a = 0.5 - cos(($lat2 - $lat1) * $p) / 2
       + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lon2 - $lon1) * $p)) / 2;
    return $r * 2 * asin(sqrt($a));
}

/** 近い事業所を距離順に。bbox で粗く絞ってから距離を計る（SQLite に三角関数が無いため）。 */
function nearby($db, $lat, $lon, $km, $kind, $limit = 40) {
    $dlat = $km / 111.0;
    $dlon = $km / (111.0 * max(cos($lat * M_PI / 180), 0.01));
    $sql = 'SELECT * FROM offices WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ?';
    $args = array($lat - $dlat, $lat + $dlat, $lon - $dlon, $lon + $dlon);
    if ($kind) { $sql .= ' AND kind = ?'; $args[] = $kind; }
    $st = $db->prepare($sql); $st->execute($args);
    $rows = array();
    foreach ($st as $r) {
        $d = hav($lat, $lon, (float)$r['lat'], (float)$r['lon']);
        if ($d > $km) continue;
        $r['km'] = $d;
        $rows[] = $r;
    }
    usort($rows, function ($a, $b) { return $a['km'] < $b['km'] ? -1 : ($a['km'] > $b['km'] ? 1 : 0); });
    return array_slice($rows, 0, $limit);
}

/** 市区町村の様子。種別ごとの件数・定員合計・公表件数の推移・消えた事業所。 */
function city_stats($db, $pref, $city_key) {
    $out = array('pref' => $pref, 'city_key' => $city_key, 'kinds' => array(),
                 'series' => array(), 'gone' => array(), 'total' => 0, 'capacity' => 0);
    $st = $db->prepare('SELECT kind, count(*) n, sum(capacity) cap, sum(capacity IS NULL) nocap
                        FROM offices WHERE pref=? AND city_key=? GROUP BY kind');
    $st->execute(array($pref, $city_key));
    foreach ($st as $r) {
        $out['kinds'][$r['kind']] = array('n' => (int)$r['n'], 'cap' => (int)$r['cap'], 'nocap' => (int)$r['nocap']);
        $out['total'] += (int)$r['n'];
        $out['capacity'] += (int)$r['cap'];
    }
    $st = $db->prepare('SELECT tp, kind, n FROM counts WHERE pref=? AND city_key=? ORDER BY tp');
    $st->execute(array($pref, $city_key));
    foreach ($st as $r) { $out['series'][$r['kind']][$r['tp']] = (int)$r['n']; }
    $st = $db->prepare('SELECT kind, name, city, corp, corp_key, capacity, last_tp FROM gone WHERE pref=? AND city_key=? ORDER BY last_tp DESC, kind, name');
    $st->execute(array($pref, $city_key));
    $out['gone'] = $st->fetchAll();
    // 政令市・東京23区は区ごとの内訳も持つ（区名での検索に応える）
    $st = $db->prepare('SELECT city, count(*) n FROM offices WHERE pref=? AND city_key=? AND city <> ? GROUP BY city ORDER BY city');
    $st->execute(array($pref, $city_key, $city_key));
    $out['wards'] = $st->fetchAll();
    return $out;
}

function national($db, $LATEST) {
    $out = array('kinds' => array(), 'total' => 0, 'capacity' => 0, 'series' => array(), 'gone' => array());
    foreach ($db->query("SELECT kind, count(*) n, sum(capacity) cap FROM offices GROUP BY kind") as $r) {
        $out['kinds'][$r['kind']] = array('n' => (int)$r['n'], 'cap' => (int)$r['cap']);
        $out['total'] += (int)$r['n'];
        $out['capacity'] += (int)$r['cap'];
    }
    foreach ($db->query('SELECT tp, kind, sum(n) n FROM counts GROUP BY tp, kind ORDER BY tp') as $r) {
        $out['series'][$r['kind']][$r['tp']] = (int)$r['n'];
    }
    foreach ($db->query('SELECT last_tp, kind, count(*) n, sum(capacity) cap FROM gone GROUP BY last_tp, kind ORDER BY last_tp') as $r) {
        $out['gone'][$r['last_tp']][$r['kind']] = array('n' => (int)$r['n'], 'cap' => (int)$r['cap']);
    }
    return $out;
}

// ── 画面の部品 ─────────────────────────────────────────
function head_html($title, $desc, $canon, $ld_extra = null) {
    global $SELF, $SITE, $OGP, $META, $LATEST, $NAT;
    $base = 'https://kurage.exbridge.jp' . $SELF;
    // FAQ の数字は手で書かない（データを入れ替えるたびに古くなる）。全国の推移から出す。
    $gh = isset($NAT['series']['共同生活援助']) ? $NAT['series']['共同生活援助'] : array();
    $sh = isset($NAT['series']['施設入所支援']) ? $NAT['series']['施設入所支援'] : array();
    $tp0 = $gh ? min(array_keys($gh)) : $LATEST;
    $gh_x = (!empty($gh[$tp0]) && isset($gh[$LATEST])) ? number_format($gh[$LATEST] / $gh[$tp0], 2) : '';
    $sh_x = (!empty($sh[$tp0]) && isset($sh[$LATEST])) ? number_format($sh[$LATEST] / $sh[$tp0], 2) : '';
    $gh_n = isset($NAT['kinds']['共同生活援助']) ? $NAT['kinds']['共同生活援助']['n'] : 0;
    $gh_cap = isset($NAT['kinds']['共同生活援助']) ? $NAT['kinds']['共同生活援助']['cap'] : 0;
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . '</title>';
    echo '<meta name="description" content="' . h($desc) . '">';
    echo '<link rel="canonical" href="' . h($base . $canon) . '">';
    echo '<meta property="og:title" content="' . h($title) . '"><meta property="og:description" content="' . h($desc) . '"><meta property="og:type" content="website">';
    echo '<meta property="og:image" content="' . h($OGP) . '">';
    echo '<meta property="og:site_name" content="' . h($SITE) . '"><meta property="og:url" content="' . h($base . $canon) . '">';
    echo '<meta property="og:locale" content="ja_JP">';
    echo '<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="' . h($OGP) . '">';
    echo '<style>'
       . ':root{--ink:#12202f;--mut:#5d6b7a;--teal:#0a9a8f;--teal-d:#087f76;--line:#dfe7ec;--bg:#f5f8fa;--red-l:#fdecea;--amber-l:#fdf6e3;--blue:#2c6fbb;--blue-l:#eaf2fb}'
       . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.8 "Noto Sans JP",system-ui,sans-serif}'
       . 'a{color:var(--teal-d)}.wrap{width:min(960px,100% - 32px);margin:0 auto}'
       . 'header{background:#fff;border-bottom:1px solid var(--line)}.hrow{display:flex;align-items:center;justify-content:space-between;gap:6px 10px;flex-wrap:wrap}.hrow .brand{padding-bottom:6px}.hcta{display:flex;gap:6px;flex-wrap:wrap;padding-top:8px}.hcta a{display:inline-block;font-size:12.5px;font-weight:700;text-decoration:none;border-radius:999px;padding:5px 11px;border:1px solid var(--line);color:var(--teal-d);background:#fff;white-space:nowrap}.hcta a.hot{background:var(--teal);border-color:var(--teal);color:#fff}@media(max-width:400px){.hcta{gap:4px}.hcta a{font-size:11.5px;padding:4px 8px}}.hcta{padding-bottom:4px}.brand{display:block;padding:14px 0 6px;font-weight:800;font-size:18px;text-decoration:none;color:var(--ink)}'
       . '.menu{display:flex;gap:14px;flex-wrap:wrap;padding-bottom:12px;font-size:14px}.menu a{text-decoration:none;color:var(--mut)}.menu a.on{color:var(--teal-d);font-weight:700}'
       . 'main{padding:22px 0 40px}h1{font-size:26px;line-height:1.4;margin:0 0 10px}h2{font-size:20px;margin:26px 0 10px}h3{font-size:16px;margin:18px 0 8px}.lead{color:var(--mut)}'
       . '.panel{background:#fff;border:1px solid var(--line);border-radius:14px;padding:18px;margin:14px 0}'
       . '.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px}'
       . '.card{border:1px solid var(--line);border-radius:12px;padding:14px;background:#fff;min-width:0}'
       . '.card.none{background:#fbfcfd}.card.lv2{border-color:#e6c98b;background:var(--amber-l)}.card.lv3{border-color:#e3a9a1;background:var(--red-l)}'
       . '.card .k{font-size:12px;color:var(--mut)}.card .v{font-size:22px;font-weight:800;margin-top:4px}.card .s{font-size:12px;color:var(--mut);margin-top:4px}'
       . '.form{display:flex;gap:10px;flex-wrap:wrap;align-items:center}'
       . '.src{font-size:12.5px;color:var(--mut);line-height:1.8}'
       . '.btn{display:inline-block;background:var(--teal);color:#fff;border:0;border-radius:10px;padding:12px 20px;font:inherit;font-weight:700;text-decoration:none;cursor:pointer}'
       . '.btn.ghost{background:#fff;color:var(--teal-d);border:1px solid var(--line)}'
       . 'input[type=text]{flex:1 1 260px;min-width:0;font-size:17px;padding:12px 14px;border:2px solid var(--line);border-radius:10px}'
       . 'select{font:inherit;padding:10px 12px;border:2px solid var(--line);border-radius:10px;background:#fff}'
       . '.tscroll{overflow-x:auto}table.t{width:100%;border-collapse:collapse;font-size:14px;min-width:460px}'
       . 'table.t th,table.t td{border-bottom:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}'
       . 'table.t th{color:var(--mut);font-size:12px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums}'
       . '.off{border:1px solid var(--line);border-radius:12px;padding:14px;background:#fff;margin:10px 0}'
       . '.off .nm{font-weight:700;font-size:17px;line-height:1.5}.off .meta{font-size:13.5px;color:var(--mut);margin-top:4px}'
       . '.tag{display:inline-block;font-size:12px;font-weight:700;border-radius:999px;padding:2px 10px;border:1px solid var(--line);background:var(--bg);color:var(--mut);margin-right:6px}'
       . '.tag.a{background:#eaf7f5;border-color:#a9ddd6;color:var(--teal-d)}.tag.b{background:var(--blue-l);border-color:#bcd4ef;color:var(--blue)}'
       . '.km{font-weight:800;color:var(--teal-d);font-variant-numeric:tabular-nums}'
       . '.bars{display:flex;gap:3px;align-items:flex-end;height:54px;margin:8px 0}'
       . '.bars i{flex:1;background:var(--teal);opacity:.75;border-radius:2px 2px 0 0;min-height:2px;display:block}'
       . '.bars i.last{opacity:1}'
       . 'footer{border-top:1px solid var(--line);padding:22px 0 40px;color:var(--mut);font-size:13px;background:#fff}ul.plain{margin:0;padding-left:20px}'
       . '</style>';
    // 当社の計測は当社の公開先でだけ読む（配布版を置いたサイトから当社へ通信しない）
    if (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp') echo '<script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script>';
    $graph = array(
        array('@type' => 'WebApplication', 'name' => $SITE,
              'url' => $base . '/', 'applicationCategory' => 'GovernmentApplication',
              'operatingSystem' => 'Web', 'inLanguage' => 'ja',
              'description' => '住所を入れると、近くの障害者グループホーム（共同生活援助）・短期入所・施設入所支援を距離順に返します。運営法人・連絡先つき。法人ごとに何か所持っているかもたどれます。',
              'offers' => array('@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'JPY'),
              'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
        array('@type' => 'Dataset',
              'name' => '障害福祉サービス等情報公表システム（障害のある人の住まい）' . tp_label($LATEST) . '時点',
              'description' => '障害者グループホーム（共同生活援助）・短期入所・施設入所支援・自立生活援助・宿泊型自立訓練の全国' . n($NAT['total']) . '事業所を、住所・緯度経度・運営法人つきで機械が読める形にしたもの。空き状況は公表されていないため含みません。共同生活援助には定員の公表がありません。',
              'url' => $base . '/data', 'inLanguage' => 'ja',
              'temporalCoverage' => substr($LATEST, 0, 4) . '-' . substr($LATEST, 4, 2),
              'creator' => array('@type' => 'Organization', 'name' => '独立行政法人福祉医療機構（WAM NET）'),
              'isBasedOn' => $META['source_url'],
              'license' => 'https://www.digital.go.jp/resources/open_data',
              'distribution' => array(
                  array('@type' => 'DataDownload', 'encodingFormat' => 'text/csv', 'contentUrl' => $base . '/data/offices.csv'),
                  array('@type' => 'DataDownload', 'encodingFormat' => 'text/csv', 'contentUrl' => $base . '/data/gone.csv'))),
        array('@type' => 'FAQPage', 'mainEntity' => array(
            array('@type' => 'Question', 'name' => '障害者グループホームと共同生活援助は同じものですか',
                  'acceptedAnswer' => array('@type' => 'Answer', 'text' => '同じものです。制度の名前が「共同生活援助」で、日常の呼び名が「グループホーム」です。障害のある人が数人で暮らし、世話人や生活支援員の支援を受ける住まいで、障害者総合支援法のサービスです。このサイトは全国の共同生活援助' . n($NAT['kinds']['共同生活援助']['n']) . 'か所を住所から探せます。高齢者の認知症グループホーム（介護保険）は別の制度で、このサイトには含みません。')),
            array('@type' => 'Question', 'name' => 'グループホームの空きや定員は分かりますか',
                  'acceptedAnswer' => array('@type' => 'Answer', 'text' => 'どちらも分かりません。空き状況は公表データに含まれず、共同生活援助については定員も公表されていません（' . ($gh_cap ? '' : n($gh_n) . '件すべて空欄であることを確認しています') . '）。家賃・食費・支援の内容も公表データにはありません。入居できるかどうかは事業所へ直接お問い合わせください。利用には市区町村が出す受給者証が要ります。')),
            array('@type' => 'Question', 'name' => '近所のグループホームは増えていますか、減っていますか',
                  'acceptedAnswer' => array('@type' => 'Answer', 'text' => '市区町村ごとに、2021年11月末から半年ごとの公表件数と、前は載っていて今は載っていない事業所の一覧を出しています。全国では共同生活援助の公表件数が' . tp_span($tp0, $LATEST) . 'で' . $gh_x . '倍になった一方、施設入所支援は' . $sh_x . '倍でほとんど変わっていません。ただし公表件数の増加には自治体の登録が進んだぶんも混ざるため、事業所数がそのまま増えたとは書きません。消えた理由（廃止・指定の取消・事業の承継・登録の更新漏れなど）も公表されていないため「廃止した」とも書きません。')),
            array('@type' => 'Question', 'name' => '同じ法人がいくつグループホームを持っているか分かりますか',
                  'acceptedAnswer' => array('@type' => 'Answer', 'text' => '分かります。法人ごとのページで、いま公表されている事業所の数・都道府県・一覧と、公表データから消えた事業所の数を出しています。共同生活援助は全国' . n($NAT['kinds']['共同生活援助']['n']) . 'か所を10,744法人が運営していて、1法人あたり平均1.49か所ですが、最も多い法人は1社で339か所を40都道府県に持っています。')),
            array('@type' => 'Question', 'name' => 'データはどこから取っていますか',
                  'acceptedAnswer' => array('@type' => 'Answer', 'text' => 'WAM NET（独立行政法人福祉医療機構）の障害福祉サービス等情報公表システムのオープンデータです。営利・非営利を問わず二次利用できると明記された公開データで、毎年3月末・9月末に更新されます。')))),
    );
    // FAQPage は、よくある質問を本文に出すページ（$SHOW_FAQ・トップ）にだけ付ける。本文に無い Q&A を構造化データに入れない（2026-12-21）
    foreach ($graph as $i => $g) {
        if ($g['@type'] === 'FAQPage') { $GLOBALS['FAQ_LD'] = $g; if (empty($GLOBALS['SHOW_FAQ'])) { unset($graph[$i]); } }
        if ($g['@type'] === 'Dataset' && !empty($META['built_at'])) { $graph[$i]['dateModified'] = substr($META['built_at'], 0, 10); }
    }
    $graph = array_values($graph);
    // $ld_extra は1件でも、配列で複数渡してもよい（BreadcrumbList と ItemList を両方出すため）
    if ($ld_extra) {
        if (isset($ld_extra['@type'])) { $graph[] = $ld_extra; }
        else { foreach ($ld_extra as $x) { $graph[] = $x; } }
    }
    echo '<script type="application/ld+json">' . json_encode(array('@context' => 'https://schema.org', '@graph' => $graph), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
    // 再販パートナー募集の枠（中身は kurage_web/partner-bar.js）。当社の公開先でだけ読む（配布版を置いたサイトからは当社へ通信しない）
    if (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp') echo '<script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</head><body><header><div class="wrap"><div class="hrow">';
    echo '<a class="brand" href="' . h($SELF) . '/">' . h($SITE) . '</a>';
    // 右上の誘導（2026-10-03）。下の窓口まで読まない人が多いので、ヘッダーにも置く。当社の公開先でだけ出す
    if (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp') {
        global $path;
        $hr = 'kghome-head';
        $op = preg_match('#^(office|corp)/#', (string)$path) ? '#for-operators'
            : 'https://exbridge.jp/contact.php?subject=' . rawurlencode('事業所の掲載・ITの相談') . '&amp;ref=' . $hr . '-contact#form';
        echo '<span class="hcta"><a class="hot"' . (strpos($op, 'contact.php') !== false ? ' rel="nofollow"' : '') . ' href="' . $op . '">事業所の方へ</a>'
           . '<a href="https://exbridge.jp/ai-it-komon.html?ref=' . $hr . '-komon">AI-IT顧問</a>'
           . '<a href="https://kurage.exbridge.jp/reseller.html?ref=' . $hr . '-reseller">販売代理店募集</a></span>';
    }
    echo '</div>';
    echo '<nav class="menu">';
    foreach (array('/' => '住所から探す', '/corps' => '運営法人から探す', '/gone' => '公表データから消えた事業所', '/data' => 'データ', '/about' => 'このサイトについて') as $u => $t) {
        echo '<a href="' . h($SELF . $u) . '">' . h($t) . '</a>';
    }
    echo '</nav></div></header><main><div class="wrap">';
}

// ── 事業所・法人の方への窓口（2026-10-03） ─────────────────────────
// 検索から来る人の大半は事業所名で来る（家族・ケアマネ）。その中にいる「事業所・法人の人」に向けて、
// 掲載の相談・AI-IT顧問契約・販売代理店の3つを目立つ形で出す。出典と直し方の説明は配布版でも出し、
// 当社への誘導は当社の公開先（kurage.exbridge.jp）でだけ出す（配布版を置いたサイトから当社へ誘導しない）。
$OP_REF = 'kghome';
function op_jump() {
    echo '<p style="margin:6px 0 14px"><a href="#for-operators" style="display:inline-block;background:var(--amber-l);border:1px solid #ecd9a6;color:#7a5a00;border-radius:999px;padding:5px 14px;font-size:13px;font-weight:700;text-decoration:none">この事業所・法人の方へ ▸</a></p>';
}
function op_box($name, $where, $src_html) {
    global $OP_REF;
    $ours = ($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp';
    $r = $OP_REF . '-' . $where;
    echo '<section id="for-operators" class="panel" style="border:2px solid var(--teal);background:#f3fbfa">';
    echo '<h2 style="margin:0 0 6px">この' . ($where === 'corp' ? '法人' : '事業所') . 'の方へ</h2>';
    echo '<p style="margin:0 0 10px">' . $src_html . '</p>';
    if ($ours) {
        $subj = rawurlencode($name . 'の掲載・ITの相談');
        echo '<div class="grid" style="margin-top:6px">';
        echo '<div class="card"><div style="font-size:16px;font-weight:800;color:var(--ink)">掲載・ITのご相談</div><div class="s" style="margin:4px 0 10px">このページの内容についてのご質問や、事業所の記録・請求・連絡の手間をシステムで減らしたいご相談を受け付けます（株式会社エクスブリッジ）。</div>'
           . '<a class="btn" rel="nofollow" href="https://exbridge.jp/contact.php?subject=' . $subj . '&amp;ref=' . h($r) . '-contact#form">相談する</a></div>';
        echo '<div class="card"><div style="font-size:16px;font-weight:800;color:var(--ink)">AI-IT顧問契約</div><div class="s" style="margin:4px 0 10px">月16時間・税別16万円で、事業所の情報システム担当を引き受けます。Copilot などのAIを入れただけでは、記録・請求・連絡の業務は自動化されません。AIがそれらの業務システムを直接操作できる土台（AIシステム基盤）を、この時間の中で作ります。愛知県内の法人が対象です。</div>'
           . '<a class="btn" href="https://exbridge.jp/ai-it-komon.html?ref=' . h($r) . '-komon">AI-IT顧問契約を見る</a>'
           . '<a href="https://exbridge.jp/pdf/ai-system-kiban.pdf#ref=' . h($r) . '-kiban" target="_blank" rel="noopener" style="display:flex;gap:8px;align-items:center;margin-top:10px;font-size:13px;font-weight:700;text-decoration:none"><img src="https://exbridge.jp/pdf/ai-system-kiban.png" alt="AIシステム基盤の資料" width="40" height="57" style="width:40px;height:auto;border:1px solid #d5dee8;border-radius:4px;background:#fff">AIシステム基盤の資料（A4・1枚・PDF）</a></div>';
        echo '<div class="card"><div style="font-size:16px;font-weight:800;color:var(--ink)">販売代理店募集</div><div class="s" style="margin:4px 0 10px">取引先や同業の事業所に、当社のAI・業務システムを紹介するだけで報酬が出ます（最大30%）。営業や導入の作業は当社が行います。</div>'
           . '<a class="btn ghost" href="https://kurage.exbridge.jp/reseller.html?ref=' . h($r) . '-reseller">販売代理店の条件を見る</a></div>';
        echo '</div>';
    }
    echo '</section>';
}

// ── ご家族向けの本の案内（2026-12-17） ─────────────────────────
// 事業所名・地域名で検索して来るのは、住まいを探している家族が多い。いまの案内（オンプレミス版・事業所の方へ）は
// 事業者向けなので、家族向けに電子書籍『障害者グループホームの選び方』を1枠出す。当社の公開先でだけ出す。
function book_box($where) {
    if (($_SERVER['HTTP_HOST'] ?? '') !== 'kurage.exbridge.jp') return;
    $u = 'https://www.exdirect.net/mind/grouphome#ref=kghome-' . $where . '-book';
    echo '<a href="' . h($u) . '" class="panel" style="display:flex;gap:14px;align-items:center;text-decoration:none;color:inherit;border:2px solid #ecd9a6;background:#fffaf0">'
       . '<img src="https://www.exdirect.net/mind/pub/grouphome/cover.jpg" alt="電子書籍『障害者グループホームの選び方』の表紙" width="72" height="115" loading="lazy" style="width:72px;height:auto;flex:none;border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.15)">'
       . '<span style="display:block"><span style="display:block;font-size:12px;font-weight:700;color:#7a5a00">ご家族向けの電子書籍</span>'
       . '<span style="display:block;font-size:17px;font-weight:800;color:var(--ink);margin:2px 0 4px">障害者グループホームの選び方</span>'
       . '<span style="display:block;font-size:13.5px;line-height:1.7">3つの型と入所施設との違い、費用の見方、見学と体験で聞くこと、契約と暮らし始めてからのことを、厚生労働省のガイドラインと全国の公表データをもとにまとめました。AI に読ませて、候補の比較や見学の質問づくりにも使えます。</span>'
       . '<span style="display:inline-block;margin-top:6px;font-size:13.5px;font-weight:700;color:var(--teal)">本の中身を見る ▸</span></span></a>';
    // 本の紹介記事（exbridge.jp）と同じシリーズの本（2026-12-21・ref は kurage-kghome-<行き先>）
    echo '<p class="src" style="margin:-4px 0 14px;font-size:13px;line-height:1.7">当社のブログにも書いています: <a href="https://exbridge.jp/vibeblog/2026-12-17-shogaisha-grouphome-erabikata-koukai-data.html#ref=kurage-kghome-exbridge-blog">障害者グループホームの選び方｜公表データで分かること・分からないこと</a>（exbridge.jp）。同じシリーズの本: <a href="https://www.exdirect.net/mind/houkago-day#ref=kurage-kghome-exdirect-houkago-day">『放課後等デイサービスの選び方』</a></p>';
}

// 「エクスブリッジについて」の欄（正本は kurage_web/exbridge-about.html。文言・数字はそちらを直してから写す）。
// 当社のサイト（kurage.exbridge.jp・proto.exbridge.jp・exbridge.jp。www. 付きも可）で動いているときだけ出す。
// お客さまが自社に置いた版には、当社の会社概要を出さない。
function exb_about_html() {
    $host = strtolower(isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '');
    $host = (string)preg_replace('/:\d+$/', '', $host);
    if (strpos($host, 'www.') === 0) $host = substr($host, 4);
    if (!in_array($host, array('kurage.exbridge.jp', 'proto.exbridge.jp', 'exbridge.jp'), true)) return '';
    return <<<'EXB_ABOUT'
<section class="exb-about" style="max-width:1080px;margin:32px auto 0;padding:18px 16px 8px;border-top:1px solid #d6dde3;font-size:13.5px;line-height:1.75;color:#33414d;background:transparent;box-sizing:border-box;text-align:left">
  <h2 style="font-size:15px;line-height:1.5;margin:0 0 6px;color:#1f2d38;font-weight:700">エクスブリッジについて</h2>
  <p style="margin:0 0 8px">このページは、名古屋のシステム開発会社・株式会社エクスブリッジが運営しています。AIを使って中小企業の業務システムを作り、保守契約・月額のシステム利用料・要件定義なしで使える買い切りの業務システムを <a href="https://kappstore.exbridge.jp/#ref=exb-about-kghome">Kurage App Store</a> で販売しています。</p>
  <dl style="display:grid;grid-template-columns:auto 1fr;gap:2px 12px;margin:0 0 8px">
    <dt style="font-weight:700">会社名</dt><dd style="margin:0">株式会社エクスブリッジ（EXBRIDGE, Inc.）</dd>
    <dt style="font-weight:700">所在地</dt><dd style="margin:0">愛知県名古屋市瑞穂区内浜町34-9 305</dd>
    <dt style="font-weight:700">設立</dt><dd style="margin:0">2004年4月</dd>
    <dt style="font-weight:700">資本金</dt><dd style="margin:0">1億250万円</dd>
    <dt style="font-weight:700">代表取締役</dt><dd style="margin:0">小嶋 篤</dd>
    <dt style="font-weight:700">法人番号</dt><dd style="margin:0">4180001056508</dd>
    <dt style="font-weight:700">事業</dt><dd style="margin:0">AIを使った業務システムの開発、Kurage App Store の運営、AI-IT顧問</dd>
  </dl>
  <p style="margin:0"><a href="https://exbridge.jp/profile.html#ref=exb-about-kghome">会社概要</a>　<a href="https://exbridge.jp/vibeblog/2026-11-03-exbridge-yameta-3tsu-hoshu-getsugaku-youken.html#ref=exb-about-kghome">エクスブリッジがやめた3つ</a>　<a href="https://exbridge.jp/ai-it-komon.html#ref=exb-about-kghome">AI-IT顧問</a>　<a href="https://exbridge.jp/contact.php#ref=exb-about-kghome">お問い合わせ</a></p>
</section>
<!-- xd-line -->
<p style="max-width:1080px;margin:0 auto;padding:6px 16px 10px;font-size:13.5px;line-height:1.75;color:#33414d;box-sizing:border-box;text-align:left">エクスブリッジは、工具・計測機器の通販 <a href="https://www.exdirect.net/#ref=xd-line-kghome">X-Direct（エックスダイレクト）</a> も運営しています。</p>
<!-- /xd-line -->
EXB_ABOUT;
}

function foot_html() {
    global $SELF, $META, $LATEST;
    echo '</div></main><footer><div class="wrap">';
    echo '<p class="src">' . h($META['attribution']) . '（' . h(tp_label($LATEST)) . '時点）<br>'
       . '出典: <a href="' . h($META['source_url']) . '" rel="nofollow">障害福祉サービス等情報公表システム オープンデータ</a>。'
       . '空き状況・支援の内容・職員の配置は公表データに含まれないため、このサイトでは表示しません。</p>';
    echo '<p class="src">提供: <a href="https://exbridge.jp/">株式会社エクスブリッジ</a>（名古屋市）／'
       . '<a href="https://kappstore.exbridge.jp/app.php?id=bf709cfc7b0bf51a&amp;ref=kghome">オンプレミス版</a>もあります。</p>';
    echo exb_about_html();
    echo '</div></footer>';
    // 関連する記事（バイブコーディング的仕事ブログ）。AI が引用するこのページからブログへ内部リンク（2026-11-04・当社の公開先だけ）
    if (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp' && @include_once __DIR__ . '/vibeblog_related.php') { echo vb_related(['グループホーム', '障害', '事業所', 'WAM NET', '福祉', '公開データ'], 'kghome'); }
    echo '</body></html>';
}

/** 住所の入力欄。どのページからでも引き直せるように置く。 */
function search_form($q = '', $kind = '', $km = 5) {
    global $SELF, $KINDS;
    echo '<form class="form" method="get" action="' . h($SELF) . '/">';
    echo '<input type="text" name="q" value="' . h($q) . '" placeholder="住所を入れる（例: 名古屋市中区三の丸3-1-1）" aria-label="住所">';
    echo '<select name="kind" aria-label="サービス種別"><option value="">すべての種別</option>';
    foreach ($KINDS as $k) { echo '<option value="' . h($k) . '"' . ($kind === $k ? ' selected' : '') . '>' . h(kl($k)) . '</option>'; }
    echo '</select>';
    echo '<select name="km" aria-label="範囲">';
    foreach (array(2, 5, 10, 20) as $v) { echo '<option value="' . $v . '"' . ((int)$km === $v ? ' selected' : '') . '>' . $v . 'km以内</option>'; }
    echo '</select>';
    echo '<button class="btn" type="submit">探す</button></form>';
}

/** 事業所1件のカード。 */
function office_card($r, $show_km = true, $show_corp = true) {
    global $SELF;
    $cls = kcls($r['kind']);
    echo '<div class="off">';
    echo '<div class="nm"><a href="' . h($SELF . '/office/' . $r['id']) . '">' . h($r['name']) . '</a></div>';
    echo '<div class="meta"><span class="tag ' . $cls . '">' . h(kl($r['kind'])) . '</span>';
    if ($show_km && isset($r['km'])) { echo '<span class="km">' . number_format($r['km'], 1) . ' km</span>'; }
    echo '</div>';
    echo '<div class="meta">' . h($r['pref'] . $r['city'] . $r['addr']) . '</div>';
    $bits = array();
    if ($r['capacity'] !== null && $r['capacity'] !== '') { $bits[] = '定員 ' . n($r['capacity']) . '人'; }
    if ($show_corp && $r['corp']) { $bits[] = '運営 <a href="' . h($SELF . '/corp/' . rawurlencode($r['corp_key'])) . '">' . h($r['corp']) . '</a>'; }
    if ($r['tel']) { $bits[] = 'TEL ' . h($r['tel']); }
    if ($r['hours_weekday']) { $bits[] = '平日 ' . h($r['hours_weekday']); }
    if ($bits) { echo '<div class="meta">' . implode('／', $bits) . '</div>'; }
    if ($r['url']) { echo '<div class="meta"><a href="' . h($r['url']) . '" rel="nofollow noopener" target="_blank">事業所のサイト</a></div>'; }
    echo '</div>';
}

/** 推移の棒グラフ（画像もJSも使わない）。 */
function bars($series, $tps) {
    $max = 1;
    foreach ($tps as $t) { if (isset($series[$t])) { $max = max($max, $series[$t]); } }
    echo '<div class="bars">';
    $i = 0;
    foreach ($tps as $t) {
        $v = isset($series[$t]) ? $series[$t] : 0;
        $i++;
        echo '<i class="' . ($i === count($tps) ? 'last' : '') . '" style="height:' . max(2, (int)round($v * 100 / $max)) . '%" title="' . h(tp_label($t) . ' ' . n($v) . '件') . '"></i>';
    }
    echo '</div>';
}

// ── ルーティング ───────────────────────────────────────
$NAT = national($db, $LATEST);
$path = isset($_SERVER['PATH_INFO']) ? trim($_SERVER['PATH_INFO'], '/') : '';
$base = 'https://kurage.exbridge.jp' . $SELF;

// 配布用 CSV。加工元が公開データなので、加工後もそのまま持ち出せる形で出す。
if ($path === 'data/offices.csv' || $path === 'data/gone.csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    $out = fopen('php://output', 'w');
    if ($path === 'data/offices.csv') {
        fputcsv($out, array('種別', '事業所番号', '事業所名', '法人名', '法人番号', '都道府県', '市区町村', '番地以降',
                            '電話', 'URL', '緯度', '経度', '定員', '平日', '土曜', '日曜', '祝日', '定休日'));
        foreach ($db->query('SELECT * FROM offices ORDER BY pref, city_key, kind, name') as $r) {
            fputcsv($out, array($r['kind'], $r['office_no'], $r['name'], $r['corp'], $r['corp_no'], $r['pref'], $r['city'], $r['addr'],
                                $r['tel'], $r['url'], $r['lat'], $r['lon'], $r['capacity'],
                                $r['hours_weekday'], $r['hours_sat'], $r['hours_sun'], $r['hours_holiday'], $r['closed']));
        }
    } else {
        fputcsv($out, array('種別', '事業所番号', '事業所名', '法人名', '法人番号', '都道府県', '市区町村', '最後の定員', '最後に公表された時点'));
        foreach ($db->query('SELECT * FROM gone ORDER BY last_tp DESC, pref, city_key, kind, name') as $r) {
            fputcsv($out, array($r['kind'], $r['office_no'], $r['name'], $r['corp'], $r['corp_no'], $r['pref'], $r['city'], $r['capacity'], tp_label($r['last_tp'])));
        }
    }
    fclose($out);
    exit;
}

// JSON API。住所を渡すと、近い事業所と市区町村の様子を返す。
if ($path === 'api') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $q = isset($_GET['q']) ? trim($_GET['q']) : '';
    $kind = isset($_GET['kind']) && in_array($_GET['kind'], $KINDS, true) ? $_GET['kind'] : '';
    $km = isset($_GET['km']) ? max(1, min(50, (int)$_GET['km'])) : 5;
    if ($q === '') { http_response_code(400); echo json_encode(array('error' => '住所（q）を指定してください'), JSON_UNESCAPED_UNICODE); exit; }
    $g = geocode($q, $GSI);
    list($pref, $city) = split_address($g['title']);
    $res = array('query' => $q, 'address' => $g['title'], 'pref' => $pref, 'city' => $city,
                 'as_of' => tp_label($LATEST), 'source' => $META['source_url'],
                 'geocoded' => $g['ok'], 'offices' => array(), 'city_stats' => null,
                 'note' => '空き状況は公表データに含まれないため返しません。定員は1日あたりの利用定員で、受け入れ可能人数ではありません。');
    if ($g['ok']) {
        foreach (nearby($db, $g['lat'], $g['lon'], $km, $kind) as $r) {
            $res['offices'][] = array('kind' => $r['kind'], 'name' => $r['name'], 'corp' => $r['corp'],
                'address' => $r['pref'] . $r['city'] . $r['addr'], 'tel' => $r['tel'], 'url' => $r['url'],
                'capacity' => $r['capacity'] === null ? null : (int)$r['capacity'],
                'lat' => (float)$r['lat'], 'lon' => (float)$r['lon'], 'km' => round($r['km'], 2));
        }
    } else {
        $res['error'] = '住所から場所を特定できませんでした（国土地理院の住所検索）。市区町村までの表示だけ返します。';
    }
    if ($pref && $city) { $res['city_stats'] = city_stats($db, $pref, preg_replace('/(.+?市).+区$/u', '$1', $city)); }
    echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

if ($path === 'robots.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\nAllow: /\nSitemap: $base/sitemap.xml\n";
    exit;
}

// サイトマップの lastmod。**データベースの更新日**を使う（毎回 now を入れない）。
// 2026-09-22 実測: kurage.exbridge.jp のサイトマップ索引29本・143,563URLのうち、
// Google が取得していたのは lastmod を持つ3本だけだった。残り26本は lastmod ゼロ。
// 2026-12-19: ファイルの更新日（FTP で送るたびに変わる）をやめ、**データの時点の月末**（202609 → 2026-09-30）にする。
// kshika と同じ考え方。1970年より前は出さない（出せないときは lastmod を付けない）。
$LASTMOD = preg_match('/^(\d{4})(\d{2})$/', (string)$LATEST, $lm) && (int)$lm[1] >= 1970 && (int)$lm[2] >= 1 && (int)$lm[2] <= 12
    ? gmdate('Y-m-t', gmmktime(0, 0, 0, (int)$lm[2], 1, (int)$lm[1])) : '';
$LM_TAG = $LASTMOD !== '' ? '<lastmod>' . $LASTMOD . '</lastmod>' : '';

if ($path === 'sitemap.xml' || preg_match('#^sitemap-(\d+)\.xml$#', $path, $sm)) {
    header('Content-Type: application/xml; charset=utf-8');
    $per = 20000;
    if ($path === 'sitemap.xml') {
        $n = (int)$db->query('SELECT count(*) FROM offices')->fetchColumn();
        $pages = (int)ceil($n / $per);
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        echo '<sitemap><loc>' . h($base . '/sitemap-0.xml') . '</loc>' . $LM_TAG . '</sitemap>';
        for ($i = 1; $i <= $pages; $i++) { echo '<sitemap><loc>' . h($base . '/sitemap-' . $i . '.xml') . '</loc>' . $LM_TAG . '</sitemap>'; }
        echo '</sitemapindex>';
        exit;
    }
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
    if ((int)$sm[1] === 0) {
        foreach (array('/', '/corps', '/gone', '/data', '/about') as $u) {
            echo '<url><loc>' . h($base . $u) . '</loc>' . $LM_TAG . '<changefreq>monthly</changefreq></url>';
        }
        foreach ($PREFS as $pp) { echo '<url><loc>' . h($base . '/pref/' . rawurlencode($pp)) . '</loc>' . $LM_TAG . '<changefreq>monthly</changefreq></url>'; }
        $st = $db->query('SELECT DISTINCT pref, city_key FROM offices ORDER BY pref, city_key');
        foreach ($st as $r) {
            echo '<url><loc>' . h($base . '/city/' . rawurlencode($r['pref']) . '/' . rawurlencode($r['city_key'])) . '</loc>' . $LM_TAG . '<changefreq>monthly</changefreq></url>';
        }
        // 法人ページは2か所以上持つ法人だけ索引に入れる。1か所しかない法人のページは
        // 事業所ページと中身が同じになるので、薄いページを量産しない。
        $st = $db->query('SELECT corp_key FROM offices GROUP BY corp_key HAVING count(*) >= 2 ORDER BY count(*) DESC');
        foreach ($st as $r) {
            echo '<url><loc>' . h($base . '/corp/' . rawurlencode($r['corp_key'])) . '</loc>' . $LM_TAG . '<changefreq>monthly</changefreq></url>';
        }
        // 政令市・東京23区は区ページも索引に入れる（「名古屋市中区 グループホーム」で探す人が多い）
        $st = $db->query('SELECT DISTINCT pref, city_key, city FROM offices WHERE city <> city_key ORDER BY pref, city_key, city');
        foreach ($st as $r) {
            echo '<url><loc>' . h($base . '/city/' . rawurlencode($r['pref']) . '/' . rawurlencode($r['city_key']) . '/' . rawurlencode($r['city'])) . '</loc>' . $LM_TAG . '<changefreq>monthly</changefreq></url>';
        }
    } else {
        $off = ($sm[1] - 1) * $per;
        $st = $db->prepare('SELECT id FROM offices ORDER BY id LIMIT ? OFFSET ?');
        $st->execute(array($per, $off));
        foreach ($st as $r) { echo '<url><loc>' . h($base . '/office/' . $r['id']) . '</loc>' . $LM_TAG . '<changefreq>yearly</changefreq></url>'; }
    }
    echo '</urlset>';
    exit;
}

if ($path === 'llms.txt') {
    header('Content-Type: text/plain; charset=utf-8');
    echo "# $SITE\n\n";
    echo "住所から、障害者グループホーム（共同生活援助）・短期入所・施設入所支援などを距離順に探せます。法人ごとの事業所数もたどれます。\n";
    echo "出どころは WAM NET（独立行政法人福祉医療機構）障害福祉サービス等情報公表システムのオープンデータ（" . tp_label($LATEST) . "時点）。\n\n";
    echo "## 収録\n";
    foreach ($NAT['kinds'] as $k => $v) { echo "- $k: " . n($v['n']) . "事業所\n"; }
    echo "- 合計 " . n($NAT['total']) . "事業所 / 緯度経度は全件あり\n\n";
    echo "## 言えないこと（重要）\n";
    echo "- 空き状況は公表データに無いので出しません。画面の「定員」は1日あたりの利用定員で、受け入れ可能人数ではありません。\n";
    echo "- 公表データから消えた事業所について、廃止したかどうかは分かりません。消えた事実だけを書いています。\n";
    echo "- 公表件数の増加は事業所の増加とは限りません。自治体の登録が進んだぶんが混ざります。\n\n";
    echo "## 使い方\n";
    echo "- 画面: $base/?q=住所&kind=共同生活援助&km=5\n";
    echo "- API : $base/api?q=住所&kind=共同生活援助&km=5 （JSON）\n";
    echo "- 都道府県: $base/pref/{都道府県}\n";
    echo "- 市区町村: $base/city/{都道府県}/{市区町村}（政令市は .../{市区町村}/{区} まで）\n";
    echo "- CSV : $base/data/offices.csv , $base/data/gone.csv\n";
    exit;
}

// ── 事業所ページ ───────────────────────────────────────
if (preg_match('#^office/(\d+)$#', $path, $m)) {
    $st = $db->prepare('SELECT * FROM offices WHERE id = ?');
    $st->execute(array((int)$m[1]));
    $o = $st->fetch();
    if (!$o) {
        // 廃止が告示で確かめられた事業所（data/closed.json → closed 表）。古い SQLite には表が無いので、無ければ素通り
        $c = false;
        try { $q = $db->prepare('SELECT * FROM closed WHERE id = ?'); if ($q) { $q->execute(array((int)$m[1])); $c = $q->fetch(); } } catch (Exception $e) { $c = false; }
        if ($c) {
            $ct = strtotime($c['closed_on']); $on = date('Y年n月j日', $ct);
            head_html($c['name'] . '（' . $c['kind'] . '・' . $c['pref'] . $c['city'] . '）は' . $on . 'に廃止されました｜' . $SITE,
                '「' . $c['name'] . '」（' . $c['kind'] . '・' . $c['pref'] . $c['city'] . '）は' . $on . 'に廃止されました。' . $c['source'] . '。近くの事業所を距離順で探せます。',
                '/office/' . $c['id']);
            echo '<h1>' . h($c['name']) . '</h1><p class="lead"><span class="tag">廃止</span>' . h($c['kind'] . '・' . $c['pref'] . $c['city']) . '</p>';
            echo '<div class="panel"><p style="margin:0;font-size:18px;font-weight:800">この事業所（' . h($c['kind']) . '）は、' . h($on) . 'に廃止されました。</p>'
               . '<p style="margin:8px 0 0">運営していた法人: ' . h($c['corp']) . '</p>'
               . '<p class="src" style="margin:8px 0 0">出典: ' . ($c['source_url'] ? '<a href="' . h($c['source_url']) . '" rel="noopener" target="_blank">' . h($c['source']) . '</a>' : h($c['source'])) . '</p></div>';
            echo '<h2>近くにある事業所</h2>';
            $near = array_slice(nearby($db, (float)$c['lat'], (float)$c['lon'], 5, '', 12), 0, 8);
            foreach ($near as $r) { office_card($r); }
            if (!$near) { echo '<p class="lead">半径5km以内に、ほかの事業所は公表データにありません。</p>'; }
            echo '<p><a class="btn ghost" href="' . h($SELF . '/city/' . rawurlencode($c['pref']) . '/' . rawurlencode($c['city_key'])) . '">' . h($c['pref'] . $c['city_key']) . 'の事業所をまとめて見る</a></p>';
            foot_html();
            exit;
        }
        http_response_code(404); head_html('見つかりません｜' . $SITE, '指定された事業所は見つかりませんでした。', '/'); echo '<h1>見つかりません</h1><p class="lead">この番号の事業所は公表データにありません。</p>'; search_form(); foot_html(); exit; }
    // 検索は事業所名で来る（2026-09 GSC: 上位の語はほぼ事業所名）。知りたいのは電話と住所なので、
    // 説明文の先頭に電話番号を置く。「定員は公表されていません」は全件同じ文になるので、定員は有るときだけ書く。
    $title = $o['name'] . '（' . kl($o['kind']) . '・' . $o['pref'] . $o['city'] . '）の電話番号・住所・運営法人';
    $desc = '「' . $o['name'] . '」（' . $o['kind'] . '）の電話は' . ($o['tel'] ? $o['tel'] : '掲載なし') . '。住所は'
          . $o['pref'] . $o['city'] . $o['addr'] . '。'
          . ($o['capacity'] !== null ? '定員' . n($o['capacity']) . '人。' : '')
          . '運営は' . $o['corp'] . '。同じ法人の他の事業所と、近くの住まいも距離順で探せます（' . tp_label($LATEST) . '時点の公表データ）。';
    $sho = shobun_for(array($o['office_no']));
    if (count($sho)) {
        $desc = ymd_ja($sho[0]['date']) . '、' . $sho[0]['authority'] . 'が行政処分（' . $sho[0]['action'] . '）を公表。' . $desc;
    }
    $ld = array('@type' => 'GovernmentService', 'name' => $o['name'],
                'serviceType' => $o['kind'], 'areaServed' => $o['pref'] . $o['city'],
                'provider' => array('@type' => 'Organization', 'name' => $o['corp']),
                'availableChannel' => array('@type' => 'ServiceChannel',
                    'serviceLocation' => array('@type' => 'Place', 'name' => $o['name'],
                        'address' => array('@type' => 'PostalAddress', 'addressRegion' => $o['pref'],
                                           'addressLocality' => $o['city'], 'streetAddress' => $o['addr'], 'addressCountry' => 'JP'),
                        'geo' => array('@type' => 'GeoCoordinates', 'latitude' => (float)$o['lat'], 'longitude' => (float)$o['lon'])),
                    'servicePhone' => $o['tel']));
    head_html($title . '｜' . $SITE, $desc, '/office/' . $o['id'], $ld);
    echo '<h1>' . h($o['name']) . '</h1>';
    echo '<p class="lead"><span class="tag ' . kcls($o['kind']) . '">' . h(kl($o['kind'])) . '</span>'
       . h($o['name'] . 'は、' . $o['corp'] . 'が運営する' . ($o['kind'] === '共同生活援助' ? '障害者グループホーム（共同生活援助）' : $o['kind']) . 'で、所在地は' . $o['pref'] . (strpos($o['addr'], $o['city']) === 0 ? '' : $o['city']) . $o['addr'] . 'です。'
           . ($o['capacity'] !== null ? '定員は' . n($o['capacity']) . '人です。' : '') . tp_label($LATEST) . '時点の公表データに載っています。') . '</p>'
       . src_line('事業所番号 ' . $o['office_no']);
    op_jump();
    echo '<div class="panel"><div class="grid">';
    if ($o['capacity'] !== null) {
        echo '<div class="card"><div class="k">定員</div><div class="v">' . n($o['capacity']) . '<span style="font-size:14px">人</span></div>'
           . '<div class="s">いま空いている人数ではありません</div></div>';
    } else {
        echo '<div class="card"><div class="k">定員</div><div class="v" style="font-size:18px">公表なし</div>'
           . '<div class="s">' . ($o['kind'] === '共同生活援助' ? '共同生活援助は定員が公表されていません' : 'この種別に定員はありません') . '</div></div>';
    }
    echo '<div class="card"><div class="k">電話</div><div class="v" style="font-size:18px">' . ($o['tel'] ? h($o['tel']) : '—') . '</div><div class="s">空きは事業所へ直接</div></div>';
    $cn = $db->prepare('SELECT count(*) FROM offices WHERE corp_key = ?');
    $cn->execute(array($o['corp_key']));
    $corp_n = (int)$cn->fetchColumn();
    echo '<div class="card"><div class="k">運営法人</div><div class="v" style="font-size:16px">'
       . '<a href="' . h($SELF . '/corp/' . rawurlencode($o['corp_key'])) . '">' . h($o['corp']) . '</a></div>'
       . '<div class="s">' . ($corp_n > 1 ? 'この法人は全国' . n($corp_n) . 'か所' : 'この法人はここ1か所のみ')
       . ($o['corp_no'] ? '／法人番号 ' . h($o['corp_no']) : '') . '</div></div>';
    echo '<div class="card"><div class="k">事業所番号</div><div class="v" style="font-size:18px">' . h($o['office_no']) . '</div><div class="s">指定 ' . h($o['designator']) . '</div></div>';
    echo '</div>';
    $hrs = array('平日' => $o['hours_weekday'], '土曜' => $o['hours_sat'], '日曜' => $o['hours_sun'], '祝日' => $o['hours_holiday']);
    $has = false; foreach ($hrs as $v) { if ($v) { $has = true; } }
    if ($has || $o['closed']) {
        echo '<h3>利用できる時間</h3><div class="tscroll"><table class="t"><tbody>';
        foreach ($hrs as $k => $v) { echo '<tr><th>' . h($k) . '</th><td>' . ($v ? h($v) : '公表なし') . '</td></tr>'; }
        if ($o['closed']) { echo '<tr><th>定休日</th><td>' . h($o['closed']) . '</td></tr>'; }
        echo '</tbody></table></div>';
    }
    if ($o['note']) { echo '<h3>事業所からの特記事項</h3><p>' . h($o['note']) . '</p>'; }
    if ($o['url']) { echo '<p><a class="btn ghost" href="' . h($o['url']) . '" rel="nofollow noopener" target="_blank">事業所のサイトを開く</a></p>'; }
    echo '</div>';
    echo shobun_html($sho);
    // 事業所名で検索して来た人の「次の一歩」。検索から来た人の7割はこの事業所ページに着地する（2026-09 GSC）。
    // 探している家族には、入居までの手順と家賃の補助を。運営している側には、掲載内容の出どころと直し方を。
    // 補助の金額と対象は、国の制度（特定障害者特別給付費）だけを書く。自治体の上乗せは額がまちまちなので書かない。
    $use = $o['kind'] === '短期入所' ? '利用' : '入居';   // 短期入所（ショートステイ）は「入居」ではない
    echo '<h2>' . $use . 'を考えている方へ</h2><div class="panel"><ol style="margin:0;padding-left:1.3em">'
       . '<li><b>相談する</b>：お住まいの市区町村の障害福祉の窓口か、相談支援事業所に相談します。見学や体験利用ができるかは、この事業所に直接たずねてください。</li>'
       . '<li><b>利用の申請をする</b>：障害福祉サービスを使うには、市区町村の支給決定（障害福祉サービス受給者証）が要ります。サービス等利用計画は相談支援事業所に作ってもらうか、本人・家族が作ることもできます。</li>'
       . '<li><b>契約する</b>：受給者証が届いたら、事業所と契約して' . ($use === '入居' ? '入居日' : '利用する日') . 'を決めます。</li></ol>'
       . ($o['kind'] === '共同生活援助'
          ? '<p style="margin:12px 0 0"><b>家賃の補助</b>：生活保護を受けている世帯や、市町村民税が非課税の世帯の方は、グループホームの家賃について国から<b>月1万円まで</b>の補足給付（特定障害者特別給付費）があります。市区町村が独自に上乗せしている場合もあるので、窓口でたずねてください。</p>'
          : '')
       . '<p class="lead" style="margin:10px 0 0;font-size:13px">空き状況・費用・支援の内容は、公表データにはありません。事業所に直接お問い合わせください。</p></div>';
    book_box('office');
    op_box($o['name'], 'office', 'このページの内容は、事業所が都道府県等に報告し、国の「障害福祉サービス等情報公表システム」で公表されているデータです。' . '内容を直すときは、公表システムでの報告内容を更新してください。当サイトは年2回（3月末・9月末時点）のオープンデータで更新します。' . '法人の事業所一覧や地域の住まいの一覧を自社のサイトで出したい場合は、<a href="https://kappstore.exbridge.jp/app.php?id=bf709cfc7b0bf51a&amp;ref=kghome-office" target="_blank" rel="noopener">このシステムのオンプレミス版</a>があります。');
    $near = nearby($db, (float)$o['lat'], (float)$o['lon'], 5, '', 12);
    echo '<h2>この住まいの近くにある事業所</h2>';
    $shown = 0;
    foreach ($near as $r) { if ((int)$r['id'] === (int)$o['id']) { continue; } office_card($r); $shown++; if ($shown >= 8) { break; } }
    if (!$shown) { echo '<p class="lead">半径5km以内に、ほかの事業所は公表データにありません。</p>'; }
    echo '<p><a class="btn ghost" href="' . h($SELF . '/city/' . rawurlencode($o['pref']) . '/' . rawurlencode($o['city_key'])) . '">'
       . h($o['pref'] . $o['city_key']) . 'のグループホームをまとめて見る</a></p>';
    // 当社の公開先でだけ、ほかの当社システムへの案内を出す（中身は kghome_ours.php・配布 ZIP には入れない）
    if (($_SERVER['HTTP_HOST'] ?? '') === 'kurage.exbridge.jp' && @include_once __DIR__ . '/kghome_ours.php') { kg_ours_office($o); }
    foot_html();
    exit;
}

// ── 運営法人の一覧 ─────────────────────────────────────
// 「どの法人が、どこに、いくつ持っているか」を主語にした画面。
// 探している家族にとっては「同じ法人が近くに他にもある」が実用になり、
// 記者や議員にとっては「まとめて消えた法人がいる」が手がかりになる。
if ($path === 'corps') {
    $kw = isset($_GET['q']) ? trim($_GET['q']) : '';
    $title = '障害者グループホームを運営している法人の一覧（事業所数の多い順）';
    $desc = '共同生活援助を運営する法人を、いま公表されている事業所の数の多い順に並べました。'
          . '都道府県の数と、公表データから消えた事業所の数つき。' . tp_label($LATEST) . '時点。';
    head_html($title . '｜' . $SITE, $desc, '/corps');
    echo '<h1>運営法人から探す</h1>';
    $ncorp = (int)$db->query("SELECT count(DISTINCT corp_key) FROM offices WHERE kind='共同生活援助'")->fetchColumn();
    $ngh = (int)$db->query("SELECT count(*) FROM offices WHERE kind='共同生活援助'")->fetchColumn();
    echo '<p class="lead">全国' . n($ngh) . 'か所のグループホームを<strong>' . n($ncorp) . '法人</strong>が運営しています'
       . '（1法人あたり平均' . number_format($ngh / max(1, $ncorp), 2) . 'か所）。'
       . 'ほとんどは1〜2か所ですが、上位には全国に数百か所を持つ法人がいます。</p>';
    echo '<div class="panel"><form class="form" method="get" action="' . h($SELF) . '/corps">';
    echo '<input type="text" name="q" value="' . h($kw) . '" placeholder="法人名で絞る（例: 社会福祉法人）" aria-label="法人名">';
    echo '<button class="btn" type="submit">絞る</button></form></div>';

    $sql = "SELECT corp_key, max(corp) corp, count(*) n, count(DISTINCT pref) np,
                   sum(CASE WHEN kind='共同生活援助' THEN 1 ELSE 0 END) gh
            FROM offices";
    $args = array();
    if ($kw !== '') { $sql .= ' WHERE corp LIKE ?'; $args[] = '%' . $kw . '%'; }
    $sql .= ' GROUP BY corp_key ORDER BY gh DESC, n DESC LIMIT 200';
    $st = $db->prepare($sql); $st->execute($args);
    $rows = $st->fetchAll();
    if (!count($rows)) {
        echo '<div class="panel"><p>その名前を含む法人は、いまの公表データにありません。</p></div>';
    } else {
        if ($kw !== '') { echo '<p class="lead">「' . h($kw) . '」を含む法人：<strong>' . n(count($rows)) . '件</strong>' . (count($rows) >= 200 ? '（多い順に200件まで）' : '') . '</p>'; }
        $goneq = $db->prepare("SELECT count(*) FROM gone WHERE corp_key=?");
        // 「消えた」は住まい全体の数。左の「グループホーム」列と基準が違うので見出しに書く
        echo '<div class="tscroll"><table class="t"><thead><tr><th>運営法人</th><th class="n">グループホーム</th><th class="n">住まい全体</th><th class="n">都道府県</th><th class="n">消えた<br><span style="font-size:11px;font-weight:400;color:var(--mut)">住まい全体</span></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $goneq->execute(array($r['corp_key']));
            $gn = (int)$goneq->fetchColumn();
            echo '<tr><td><a href="' . h($SELF . '/corp/' . rawurlencode($r['corp_key'])) . '">' . h($r['corp']) . '</a></td>'
               . '<td class="n">' . n($r['gh']) . '</td><td class="n">' . n($r['n']) . '</td>'
               . '<td class="n">' . n($r['np']) . '</td><td class="n">' . ($gn ? n($gn) : '—') . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '<p class="src">「消えた」は住まい全体（グループホーム・短期入所・施設入所支援など5種別）の数です。'
       . 'グループホームだけの内訳は法人ページでご覧ください。'
       . '<strong>消えた数だけを見ないでください</strong>——左の「グループホーム」「住まい全体」と並べて読みます。'
       . 'いまの数がそれ以上に多い法人は、法人の再編で事業所番号が付け替わった可能性が高く、住まいが無くなったという話ではありません。</p>';
    echo '<p class="src">法人は<strong>法人番号ではなく正規化した法人名</strong>で束ねています。法人番号には入力ゆれがあり'
       . '（1社に13桁が6種類、13桁でない値604件、空1,513件）、番号で束ねると同じ法人がばらけて数え落とすためです。'
       . 'そのぶん同名の別法人が混ざることがあるので、法人ページで法人番号と所在地をご確認ください。</p>';
    foot_html();
    exit;
}

// ── 法人ページ ─────────────────────────────────────────
if (preg_match('#^corp/(.+)$#', $path, $m)) {
    $ckey = rawurldecode($m[1]);
    $st = $db->prepare('SELECT * FROM offices WHERE corp_key=? ORDER BY kind, pref, city, name');
    $st->execute(array($ckey));
    $offs = $st->fetchAll();
    $st = $db->prepare('SELECT * FROM gone WHERE corp_key=? ORDER BY last_tp DESC, pref, city, name');
    $st->execute(array($ckey));
    $gones = $st->fetchAll();
    if (!count($offs) && !count($gones)) {
        http_response_code(404);
        head_html('見つかりません｜' . $SITE, 'その法人は公表データにありません。', '/corps');
        echo '<h1>見つかりません</h1><p class="lead">その法人は、いまの公表データにも、過去に公表されていた分にもありません。</p>';
        echo '<p><a class="btn ghost" href="' . h($SELF . '/corps') . '">運営法人の一覧へ</a></p>';
        foot_html(); exit;
    }
    $corp = count($offs) ? $offs[0]['corp'] : $gones[0]['corp'];
    // 法人番号は入力ゆれがあるので、**見つかったものを全部並べる**（1つに決めない）
    $nos = array();
    foreach (array_merge($offs, $gones) as $r) { if ($r['corp_no'] !== '') { $nos[$r['corp_no']] = true; } }
    $nos = array_keys($nos);

    $kc = array(); $prefs = array();
    foreach ($offs as $r) {
        $kc[$r['kind']] = (isset($kc[$r['kind']]) ? $kc[$r['kind']] : 0) + 1;
        $prefs[$r['pref']] = (isset($prefs[$r['pref']]) ? $prefs[$r['pref']] : 0) + 1;
    }
    $gh = isset($kc['共同生活援助']) ? $kc['共同生活援助'] : 0;
    $gone_after = 0;
    foreach ($gones as $r) { if ($r['last_tp'] >= '202403') { $gone_after++; } }

    $title = $corp . 'が運営する障害者グループホーム' . n($gh) . 'か所（都道府県別・一覧）';
    $desc = $corp . 'は' . tp_label($LATEST) . '時点で、障害者グループホーム（共同生活援助）' . n($gh) . 'か所を含む'
          . n(count($offs)) . 'か所を' . n(count($prefs)) . '都道府県で公表しています。'
          . (count($gones) ? '公表データから消えた事業所は' . n(count($gones)) . 'か所（最後に公表されたのが2024年3月末以降のものが' . n($gone_after) . 'か所）。' : '')
          . '消えた理由は公表されていません。';
    $ld = array('@type' => 'Organization', 'name' => $corp,
                'identifier' => count($nos) ? $nos[0] : null,
                'numberOfEmployees' => null);
    $ld = array_filter($ld, function ($v) { return $v !== null; });
    head_html($title . '｜' . $SITE, $desc, '/corp/' . rawurlencode($ckey), $ld);

    echo '<h1>' . h($corp) . '</h1>';
    op_jump();
    echo '<p class="lead">' . h(tp_label($LATEST)) . '時点で公表されている、この法人の住まいです。</p>';
    echo '<div class="panel"><div class="grid">';
    echo '<div class="card"><div class="k">グループホーム</div><div class="v">' . n($gh) . '<span style="font-size:14px">か所</span></div>'
       . '<div class="s">共同生活援助</div></div>';
    echo '<div class="card"><div class="k">住まい全体</div><div class="v">' . n(count($offs)) . '<span style="font-size:14px">か所</span></div>'
       . '<div class="s">' . h(implode('／', array_map(function ($k) use ($kc) { return kl($k) . n($kc[$k]); }, array_keys($kc)))) . '</div></div>';
    echo '<div class="card"><div class="k">広がり</div><div class="v">' . n(count($prefs)) . '<span style="font-size:14px">都道府県</span></div>'
       . '<div class="s">' . h(implode('・', array_slice(array_keys($prefs), 0, 6))) . (count($prefs) > 6 ? ' ほか' : '') . '</div></div>';
    echo '<div class="card' . (count($gones) ? ' lv2' : '') . '"><div class="k">公表データから消えた</div><div class="v">' . n(count($gones)) . '<span style="font-size:14px">か所</span></div>'
       . '<div class="s">' . (count($gones) ? '最後の公表が2024年3月末以降のもの ' . n($gone_after) . 'か所' : 'ありません') . '</div></div>';
    echo '</div>';
    if (count($nos)) {
        echo '<p class="src">法人番号: ' . h(implode('、', $nos))
           . (count($nos) > 1 ? '　<strong>この法人には公表データ上で複数の法人番号が記録されています</strong>（入力ゆれです）。' : '') . '</p>';
    } else {
        echo '<p class="src">法人番号は公表データに入っていません。</p>';
    }
    echo '</div>';
    book_box('corp');

    $sho_nos = array();
    foreach (array_merge($offs, $gones) as $r) { if ($r['office_no'] !== '' && $r['office_no'] !== null) { $sho_nos[$r['office_no']] = true; } }
    echo shobun_html(shobun_for(array_map('strval', array_keys($sho_nos))), true);

    if (count($prefs) > 1) {
        echo '<h2>都道府県別の内訳</h2><div class="panel"><div class="tscroll"><table class="t"><thead><tr><th>都道府県</th><th class="n">か所</th></tr></thead><tbody>';
        arsort($prefs);
        foreach ($prefs as $pp => $nn) {
            echo '<tr><td><a href="' . h($SELF . '/pref/' . rawurlencode($pp)) . '">' . h($pp) . '</a></td><td class="n">' . n($nn) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    if (count($gones)) {
        echo '<h2>公表データから消えた事業所</h2>';
        echo '<p class="lead">前の時点には公表されていて、' . h(tp_label($LATEST)) . '時点には載っていない事業所です。'
           . '<strong>消えた理由は公表されていません。</strong>'
           . '廃止したのか、指定が取り消されたのか、別の法人に引き継がれて番号が変わったのか、'
           . '登録が更新されなかっただけなのかは、この数字からは分かりません。</p>';
        if (count($offs) >= count($gones)) {
            echo '<p class="lead">この法人は、消えた' . n(count($gones)) . 'か所より多い<strong>' . n(count($offs)) . 'か所</strong>を'
               . 'いま公表しています。法人の再編などで事業所番号が付け替わると、古い番号は「消えた」に数えられます。'
               . '住まいが無くなったとは限りません。</p>';
        } else {
            echo '<p class="lead">この法人がいま公表しているのは<strong>' . n(count($offs)) . 'か所</strong>で、消えた'
               . n(count($gones)) . 'か所を下回ります。それでも、事業を畳んだのか、別の法人へ渡したのかは'
               . '公表データからは分かりません。</p>';
        }
        echo '<div class="tscroll"><table class="t"><thead><tr><th>最後に公表された時点</th><th>種別</th><th>事業所名</th><th>所在</th></tr></thead><tbody>';
        $shown = 0;
        foreach ($gones as $g) {
            echo '<tr><td>' . h(tp_label($g['last_tp'])) . '</td><td>' . h(kl($g['kind'])) . '</td><td>' . h($g['name']) . '</td>'
               . '<td><a href="' . h($SELF . '/city/' . rawurlencode($g['pref']) . '/' . rawurlencode($g['city_key'])) . '">' . h($g['pref'] . $g['city']) . '</a></td></tr>';
            if (++$shown >= 300) { break; }
        }
        echo '</tbody></table></div>';
        if (count($gones) > 300) { echo '<p class="src">新しいものから300件まで表示しています。全件は <a href="' . h($SELF . '/data/gone.csv') . '">CSV</a> で取れます。</p>'; }
    }

    if (count($offs)) {
        echo '<h2>いま公表されている事業所</h2>';
        $cur = ''; $shown = 0;
        foreach ($offs as $r) {
            if ($r['kind'] !== $cur) { $cur = $r['kind']; echo '<h3>' . h(kl($cur)) . '（' . n($kc[$cur]) . 'か所）</h3>'; }
            office_card($r, false, false);
            if (++$shown >= 200) { break; }
        }
        if (count($offs) > 200) { echo '<p class="src">200件まで表示しています。全件は <a href="' . h($SELF . '/data/offices.csv') . '">CSV</a> で取れます。</p>'; }
    }
    echo '<p class="src">法人は法人番号ではなく正規化した法人名で束ねています。そのため<strong>同じ名前の別法人が混ざっていることがあります</strong>。'
       . '上の法人番号と所在地でご確認ください。</p>';
    echo '<p><a class="btn ghost" href="' . h($SELF . '/corps') . '">ほかの法人を見る</a></p>';
    op_box($corp, 'corp', 'このページの内容は、事業所が都道府県等に報告し、国の「障害福祉サービス等情報公表システム」で公表されているデータです。' . '内容を直すときは、公表システムでの報告内容を更新してください。当サイトは年2回（3月末・9月末時点）のオープンデータで更新します。' . '法人の事業所一覧や地域の住まいの一覧を自社のサイトで出したい場合は、<a href="https://kappstore.exbridge.jp/app.php?id=bf709cfc7b0bf51a&amp;ref=kghome-corp" target="_blank" rel="noopener">このシステムのオンプレミス版</a>があります。');
    foot_html();
    exit;
}

// ── 都道府県ページ ─────────────────────────────────────
if (preg_match('#^pref/([^/]+)$#', $path, $m)) {
    $pref = rawurldecode($m[1]);
    if (!in_array($pref, $PREFS, true)) {
        http_response_code(404);
        head_html('見つかりません｜' . $SITE, '指定された都道府県はありません。', '/');
        echo '<h1>見つかりません</h1>'; search_form(); foot_html(); exit;
    }
    $kc = array(); $total = 0;
    $st = $db->prepare('SELECT kind, count(*) n, sum(capacity) cap FROM offices WHERE pref=? GROUP BY kind');
    $st->execute(array($pref));
    foreach ($st as $r) { $kc[$r['kind']] = array('n' => (int)$r['n'], 'cap' => (int)$r['cap']); $total += (int)$r['n']; }
    if (!$total) {
        http_response_code(404);
        head_html('見つかりません｜' . $SITE, '公表データにありません。', '/');
        echo '<h1>公表データにありません</h1>'; search_form(); foot_html(); exit;
    }
    $a = isset($kc['共同生活援助']) ? $kc['共同生活援助']['n'] : 0;
    $b = isset($kc['短期入所']) ? $kc['短期入所']['n'] : 0;
    $gone_n = 0; $gone_after = 0;
    $st = $db->prepare('SELECT last_tp, count(*) n FROM gone WHERE pref=? GROUP BY last_tp');
    $st->execute(array($pref));
    foreach ($st as $r) { $gone_n += (int)$r['n']; if ($r['last_tp'] >= '202403') { $gone_after += (int)$r['n']; } }

    $title = $pref . 'の障害者グループホーム一覧（市区町村別・' . n($a) . 'か所）';
    $desc = $pref . 'の障害者グループホーム（共同生活援助）' . n($a) . 'か所、短期入所' . n($b) . 'か所など住まい計' . n($total) . 'か所を市区町村別にまとめました。'
          . '住所・電話・運営法人つき。公表データから消えた事業所のうち、最後に公表されたのが2024年3月末以降のものは' . n($gone_after) . '件。' . tp_label($LATEST) . '時点。';
    head_html($title . '｜' . $SITE, $desc, '/pref/' . rawurlencode($pref));
    echo '<h1>' . h($pref) . 'の障害者グループホーム</h1>';
    echo '<p class="lead">' . h($pref . 'で公表されている障害者グループホーム（共同生活援助）は' . n($a) . 'か所、短期入所は' . n($b) . 'か所で、住まいは計' . n($total) . 'か所です（' . tp_label($LATEST) . '時点）。市区町村別にまとめました。') . '</p>'
       . src_line('掲載：計' . n($total) . 'か所');
    echo '<div class="panel"><div class="grid">';
    foreach ($KINDS as $k) {
        $v = isset($kc[$k]) ? $kc[$k] : null;
        echo '<div class="card' . ($v ? '' : ' none') . '"><div class="k">' . h(kl($k)) . '</div>';
        echo '<div class="v">' . ($v ? n($v['n']) . '<span style="font-size:14px">か所</span>' : '0') . '</div>';
        echo '<div class="s">' . ($v && $v['cap'] ? '定員 計' . n($v['cap']) . '人' : '定員の公表なし') . '</div></div>';
    }
    echo '</div></div>';
    book_box('pref');

    echo '<h2>公表件数の推移</h2>';
    echo '<p class="lead">半年ごとの公表件数です。<strong>事業所数そのものではありません</strong>——自治体の登録が進んだぶんも混ざります。</p>';
    $ser = array();
    $st = $db->prepare('SELECT tp, kind, sum(n) n FROM counts WHERE pref=? GROUP BY tp, kind');
    $st->execute(array($pref));
    foreach ($st as $r) { $ser[$r['kind']][$r['tp']] = (int)$r['n']; }
    echo '<div class="panel"><div class="grid">';
    foreach ($KINDS as $k) {
        if (!isset($ser[$k])) { continue; }
        $first = null; $last = null;
        foreach ($TPS as $t) { if (isset($ser[$k][$t])) { if ($first === null) { $first = $ser[$k][$t]; } $last = $ser[$k][$t]; } }
        echo '<div class="card"><div class="k">' . h(kl($k)) . '</div>';
        bars($ser[$k], $TPS);
        echo '<div class="s">' . h(tp_label($TPS[0])) . ' ' . n($first) . ' → ' . h(tp_label($LATEST)) . ' ' . n($last) . '</div></div>';
    }
    echo '</div></div>';

    if ($gone_n) {
        echo '<h2>公表データから消えた事業所</h2>';
        echo '<p class="lead">' . h($pref) . 'では、これまでに<strong>' . n($gone_n) . '件</strong>が公表データから消えています'
           . '（うち最後に公表されたのが2024年3月末以降のものが' . n($gone_after) . '件）。<strong>消えた理由は公表されていません。</strong></p>';
        $capq = $db->prepare("SELECT sum(capacity) FROM gone WHERE pref=? AND last_tp>='202403'");
        $capq->execute(array($pref));
        $cap_gone = (int)$capq->fetchColumn();
        if ($cap_gone) { echo '<p class="lead">そのうち定員が公表されていた分（短期入所・施設入所支援など）を足すと<strong>' . n($cap_gone) . '人分</strong>です。最後に公表されたときの定員の合計で、そこで暮らしていた人数ではありません。<strong>グループホームには定員の公表がない</strong>ので、この数にグループホームは入っていません。</p>'; }
        echo '<div class="tscroll"><table class="t"><thead><tr><th>最後に公表された時点</th><th>種別</th><th>事業所名</th><th>運営法人</th><th>所在</th></tr></thead><tbody>';
        $st = $db->prepare('SELECT kind, name, city, corp, corp_key, last_tp FROM gone WHERE pref=? ORDER BY last_tp DESC, city, kind, name LIMIT 300');
        $st->execute(array($pref));
        foreach ($st as $g) {
            echo '<tr><td>' . h(tp_label($g['last_tp'])) . '</td><td>' . h(kl($g['kind'])) . '</td><td>' . h($g['name']) . '</td>'
               . '<td><a href="' . h($SELF . '/corp/' . rawurlencode($g['corp_key'])) . '">' . h($g['corp']) . '</a></td>'
               . '<td>' . h($g['city']) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if ($gone_n > 300) { echo '<p class="src">新しいものから300件まで表示しています。全件は <a href="' . h($SELF . '/data/gone.csv') . '">CSV</a> で取れます。</p>'; }
    }

    echo '<h2>市区町村から選ぶ</h2><div class="panel"><div class="tscroll"><table class="t"><thead><tr><th>市区町村</th>';
    foreach ($KINDS as $k) { echo '<th class="n">' . h(str_replace(array('グループホーム', '施設入所支援', '自立生活援助', '宿泊型自立訓練'), array('GH', '入所施設', '自立生活', '宿泊訓練'), kl($k))) . '</th>'; }
    echo '<th class="n">計</th></tr></thead><tbody>';
    $rows = array();
    $st = $db->prepare('SELECT city_key, kind, count(*) n FROM offices WHERE pref=? GROUP BY city_key, kind');
    $st->execute(array($pref));
    foreach ($st as $r) { $rows[$r['city_key']][$r['kind']] = (int)$r['n']; }
    uasort($rows, function ($x, $y) { return array_sum($y) - array_sum($x); });
    foreach ($rows as $ckey => $kk) {
        echo '<tr><td><a href="' . h($SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ckey)) . '">' . h($ckey) . '</a></td>';
        foreach ($KINDS as $k) { echo '<td class="n">' . (isset($kk[$k]) ? n($kk[$k]) : '—') . '</td>'; }
        echo '<td class="n">' . n(array_sum($kk)) . '</td></tr>';
    }
    echo '</tbody></table></div><p class="src">列は左から GH（グループホーム＝共同生活援助）・短期入所・入所施設（施設入所支援）・自立生活（自立生活援助）・宿泊訓練（宿泊型自立訓練）です。</p></div>';
    echo '<h2>住所から、通える事業所を探す</h2>';
    search_form($pref);
    foot_html();
    exit;
}

// ── 市区町村ページ ─────────────────────────────────────
if (preg_match('#^city/([^/]+)/([^/]+)(?:/([^/]+))?$#', $path, $m)) {
    $pref = rawurldecode($m[1]); $ck = rawurldecode($m[2]);
    $ward = isset($m[3]) ? rawurldecode($m[3]) : '';
    $s = city_stats($db, $pref, $ck);
    $here = '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck) . ($ward ? '/' . rawurlencode($ward) : '');
    if ($ward) {
        $chk = $db->prepare('SELECT count(*) FROM offices WHERE pref=? AND city_key=? AND city=?');
        $chk->execute(array($pref, $ck, $ward));
        if (!(int)$chk->fetchColumn()) { $ward = ''; $here = '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck); }
    }
    if (!$s['total'] && !count($s['gone'])) {
        http_response_code(404);
        head_html('見つかりません｜' . $SITE, '指定された市区町村は公表データにありません。', '/');
        echo '<h1>公表データにありません</h1><p class="lead">' . h($pref . $ck) . 'のグループホームなどの住まいは、いまの公表データに載っていません。</p>';
        search_form(); foot_html(); exit;
    }
    $where = 'pref=? AND city_key=?'; $args = array($pref, $ck);
    if ($ward) { $where .= ' AND city=?'; $args[] = $ward; }
    $place = $pref . ($ward ? $ward : $ck);

    // 種別ごとの件数。区が指定されていればその区だけ数える。
    $kc = array(); $total = 0; $capsum = 0;
    $st = $db->prepare("SELECT kind, count(*) n, sum(capacity) cap, sum(capacity IS NULL) nocap FROM offices WHERE $where GROUP BY kind");
    $st->execute($args);
    foreach ($st as $r) {
        $kc[$r['kind']] = array('n' => (int)$r['n'], 'cap' => (int)$r['cap'], 'nocap' => (int)$r['nocap']);
        $total += (int)$r['n']; $capsum += (int)$r['cap'];
    }

    $a = isset($kc['共同生活援助']) ? $kc['共同生活援助']['n'] : 0;
    $b = isset($kc['短期入所']) ? $kc['短期入所']['n'] : 0;
    $title = $place . 'の障害者グループホーム一覧（' . n($a) . 'か所・運営法人つき）';
    $desc = $place . 'の障害者グループホーム（共同生活援助）' . n($a) . 'か所、短期入所' . n($b) . 'か所など住まい計' . n($total) . 'か所を、住所・電話・運営法人つきで一覧にしました。'
          . (!$ward && count($s['gone']) ? '公表データから消えた事業所' . n(count($s['gone'])) . '件も掲載。' : '')
          . tp_label($LATEST) . '時点の公表データ。空き状況は各事業所へ。';
    // **下層ページに BreadcrumbList と ItemList を出す。** 検索から着地するのはここ。
    // 2026-09-24 まで、流入を狙う市区町村ページに構造化データが1つも無かった。
    $bc = array(array('@type' => 'ListItem', 'position' => 1, 'name' => $SITE, 'item' => 'https://kurage.exbridge.jp' . $SELF . '/'),
                array('@type' => 'ListItem', 'position' => 2, 'name' => $pref, 'item' => 'https://kurage.exbridge.jp' . $SELF . '/pref/' . rawurlencode($pref)),
                array('@type' => 'ListItem', 'position' => 3, 'name' => $ck, 'item' => 'https://kurage.exbridge.jp' . $SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck)));
    if ($ward) { $bc[] = array('@type' => 'ListItem', 'position' => 4, 'name' => $ward, 'item' => 'https://kurage.exbridge.jp' . $SELF . $here); }
    $ldx = array(array('@type' => 'BreadcrumbList', 'itemListElement' => $bc));
    $lst = $db->prepare("SELECT id, name FROM offices WHERE $where ORDER BY name LIMIT 20");
    $lst->execute($args);
    $items = array(); $i = 1;
    foreach ($lst as $r) {
        $items[] = array('@type' => 'ListItem', 'position' => $i++, 'name' => $r['name'],
                         'url' => 'https://kurage.exbridge.jp' . $SELF . '/office/' . $r['id']);
    }
    if ($items) {
        $ldx[] = array('@type' => 'ItemList', 'name' => $place, 'numberOfItems' => $total,
                       'itemListOrder' => 'https://schema.org/ItemListUnordered', 'itemListElement' => $items);
    }
    head_html($title . '｜' . $SITE, $desc, $here, $ldx);

    echo '<h1>' . h($place) . 'の障害者グループホーム</h1>';
    echo '<p class="lead">' . h($place . 'で公表されている障害者グループホーム（共同生活援助）は' . n($a) . 'か所、短期入所は' . n($b) . 'か所で、住まいは計' . n($total) . 'か所です（' . tp_label($LATEST) . '時点）。') . '<strong>空きも定員も公表されていません</strong>——入れるかどうかは事業所に聞くしかありません。'
       . ($ward ? ' <a href="' . h($SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck)) . '">' . h($ck) . '全体を見る</a>' : '') . '</p>' . src_line('掲載：計' . n($total) . 'か所');
    echo '<div class="panel"><div class="grid">';
    foreach ($KINDS as $k) {
        $v = isset($kc[$k]) ? $kc[$k] : null;
        echo '<div class="card' . ($v ? '' : ' none') . '"><div class="k">' . h(kl($k)) . '</div>';
        echo '<div class="v">' . ($v ? n($v['n']) . '<span style="font-size:14px">か所</span>' : '0') . '</div>';
        echo '<div class="s">' . ($v && $v['cap'] ? '定員 計' . n($v['cap']) . '人' . ($v['nocap'] ? '（' . n($v['nocap']) . 'か所は定員の公表なし）' : '') : '定員の公表なし') . '</div></div>';
    }
    echo '</div></div>';
    book_box('city');

    if (count($s['wards'])) {
        echo '<h2>区から選ぶ</h2><div class="panel"><p class="src" style="line-height:2.4">';
        foreach ($s['wards'] as $w) {
            $on = ($w['city'] === $ward);
            echo '<a href="' . h($SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck) . '/' . rawurlencode($w['city'])) . '"'
               . ($on ? ' style="font-weight:800"' : '') . '>' . h(str_replace($ck, '', $w['city'])) . '</a>（' . n($w['n']) . '）　';
        }
        echo '</p></div>';
    }

    if (!$ward) {
        echo '<h2>公表件数の推移</h2>';
        echo '<p class="lead">半年ごとの公表件数です。<strong>事業所数そのものではありません</strong>——自治体の登録が進んだぶんも混ざります。</p>';
        echo '<div class="panel"><div class="grid">';
        foreach ($KINDS as $k) {
            if (!isset($s['series'][$k])) { continue; }
            $ser = $s['series'][$k];
            $first = null; $last = null;
            foreach ($TPS as $t) { if (isset($ser[$t])) { if ($first === null) { $first = $ser[$t]; } $last = $ser[$t]; } }
            echo '<div class="card"><div class="k">' . h(kl($k)) . '</div>';
            bars($ser, $TPS);
            echo '<div class="s">' . h(tp_label($TPS[0])) . ' ' . n($first) . ' → ' . h(tp_label($LATEST)) . ' ' . n($last) . '</div></div>';
        }
        echo '</div></div>';

        echo '<h2>公表データから消えた事業所</h2>';
        if (count($s['gone'])) {
            $recent = 0;
            foreach ($s['gone'] as $g) { if ($g['last_tp'] >= '202403') { $recent++; } }
            echo '<p class="lead">前の時点には載っていて、' . h(tp_label($LATEST)) . '時点には載っていない事業所です。'
               . 'そのうち最後に公表されたのが2024年3月末以降のものは<strong>' . n($recent) . '件</strong>です。'
               . '<strong>消えた理由は公表されていません</strong>（廃止・指定の取消・登録の更新漏れなど、どれかは分かりません）。</p>';
            $cap_gone = 0;
            foreach ($s['gone'] as $g) { if ($g['last_tp'] >= '202403') { $cap_gone += (int)$g['capacity']; } }
            if ($cap_gone) { echo '<p class="lead">そのうち定員が公表されていた分を足すと<strong>' . n($cap_gone) . '人分</strong>です。最後に公表されたときの定員の合計で、そこで暮らしていた人数ではありません。<strong>グループホームには定員の公表がない</strong>ので、この数には入っていません。</p>'; }
            echo '<div class="tscroll"><table class="t"><thead><tr><th>最後に公表された時点</th><th>種別</th><th>事業所名</th><th>運営法人</th><th>所在</th></tr></thead><tbody>';
            foreach ($s['gone'] as $g) {
                echo '<tr><td>' . h(tp_label($g['last_tp'])) . '</td><td>' . h(kl($g['kind'])) . '</td><td>' . h($g['name']) . '</td>'
                   . '<td><a href="' . h($SELF . '/corp/' . rawurlencode($g['corp_key'])) . '">' . h($g['corp']) . '</a></td>'
                   . '<td>' . h($g['city']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        } else {
            echo '<p class="lead">' . h($pref . $ck) . 'では、公表データから消えた事業所はありません。</p>';
        }
    }

    // 一覧。1ページ50件で切る（政令市は700件を超えるので、1枚に出すとスマホで開けない）
    $per = 50;
    $page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
    $pages = max(1, (int)ceil($total / $per));
    if ($page > $pages) { $page = $pages; }
    echo '<h2>事業所一覧</h2>';
    if ($pages > 1) { echo '<p class="lead">' . n($total) . 'か所のうち ' . n(($page - 1) * $per + 1) . '〜' . n(min($total, $page * $per)) . '件目（' . $page . '/' . $pages . 'ページ）</p>'; }
    $st = $db->prepare("SELECT * FROM offices WHERE $where ORDER BY kind, city, name LIMIT ? OFFSET ?");
    $st->execute(array_merge($args, array($per, ($page - 1) * $per)));
    $cur = '';
    foreach ($st as $r) {
        if ($r['kind'] !== $cur) { $cur = $r['kind']; echo '<h3>' . h(kl($cur)) . '</h3>'; }
        office_card($r, false);
    }
    if ($pages > 1) {
        echo '<p class="src" style="line-height:2.4">';
        for ($i = 1; $i <= $pages; $i++) {
            if ($i === $page) { echo '<strong>' . $i . '</strong>　'; }
            else { echo '<a href="' . h($SELF . $here . '?page=' . $i) . '">' . $i . '</a>　'; }
        }
        echo '</p>';
    }
    echo '<h2>住所から、通える事業所を探す</h2>';
    search_form($place);
    foot_html();
    exit;
}

// ── 公表データから消えた事業所（全国） ───────────────────
if ($path === 'gone') {
    $title = '障害者グループホームが公表データから消えた数の推移（全国・都道府県別・法人別）';
    $desc = '共同生活援助・短期入所・施設入所支援などについて、前の時点には公表されていて次の時点には載っていない事業所の数を、半年ごとに数えました。都道府県別と運営法人別の内訳、CSVつき。';
    head_html($title . '｜' . $SITE, $desc, '/gone');
    echo '<h1>公表データから消えた事業所</h1>';
    echo '<p class="lead">WAM NET の公表データは半年ごとに出ます。ある時点に載っていた事業所番号が、次から載らなくなることがあります。'
       . 'ここではその数を数えています。<strong>消えた理由は公表されていません。</strong>廃止したのか、指定が取り消されたのか、'
       . '登録が更新されなかっただけなのかは、この数字からは分かりません。</p>';
    echo '<div class="tscroll"><table class="t"><thead><tr><th>最後に公表された時点</th>';
    foreach ($KINDS as $k) { echo '<th class="n">' . h(kl($k)) . '</th>'; }
    echo '</tr></thead><tbody>';
    foreach ($TPS as $t) {
        if ($t === $LATEST || !isset($NAT['gone'][$t])) { continue; }
        echo '<tr><td>' . h(tp_label($t)) . '</td>';
        foreach ($KINDS as $k) {
            $v = isset($NAT['gone'][$t][$k]) ? $NAT['gone'][$t][$k] : array('n' => 0, 'cap' => 0);
            echo '<td class="n">' . n($v['n']) . ($v['cap'] ? '<br><span style="font-size:11px;color:var(--mut)">定員 ' . n($v['cap']) . '</span>' : '') . '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="src">「2024年3月末」の行は、2024年3月末時点の公表を最後に、次の時点（2024年9月末）から公表データに載っていない事業所の数です。</p>';

    echo '<h2>都道府県別（最後に公表されたのが2024年3月末以降のもの）</h2>';
    echo '<p class="lead">障害福祉サービスの報酬改定は2024年4月に行われました。その前後で分けて数えています。</p>';
    $before = array(); $after = array(); $cap_after = array();
    $st = $db->query("SELECT pref, kind, last_tp, count(*) n, sum(capacity) cap FROM gone GROUP BY pref, kind, last_tp");
    foreach ($st as $r) {
        $p0 = $r['pref']; $k0 = $r['kind'];
        if ($r['last_tp'] >= '202403') {
            $after[$p0][$k0] = (isset($after[$p0][$k0]) ? $after[$p0][$k0] : 0) + (int)$r['n'];
            if ($k0 === '共同生活援助') { $cap_after[$p0] = (isset($cap_after[$p0]) ? $cap_after[$p0] : 0) + (int)$r['cap']; }
        } else {
            $before[$p0][$k0] = (isset($before[$p0][$k0]) ? $before[$p0][$k0] : 0) + (int)$r['n'];
        }
    }
    $rows = array();
    foreach ($after as $p => $kk) {
        $a = isset($kk['共同生活援助']) ? $kk['共同生活援助'] : 0;
        $b0 = isset($before[$p]['共同生活援助']) ? $before[$p]['共同生活援助'] : 0;
        $rows[] = array('pref' => $p, 'a_after' => $a, 'a_before' => $b0,
                        'cap' => isset($cap_after[$p]) ? $cap_after[$p] : 0, 'all' => array_sum($kk));
    }
    usort($rows, function ($x, $y) { return $y['a_after'] - $x['a_after']; });
    echo '<div class="tscroll"><table class="t"><thead><tr><th>都道府県</th><th class="n">GH（最後の公表が2024年3月末以降）</th><th class="n">GH（それより前）</th><th class="n">5種別の合計</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td><a href="' . h($SELF . '/pref/' . rawurlencode($r['pref'])) . '">' . h($r['pref']) . '</a></td><td class="n">' . n($r['a_after'])
           . '</td><td class="n">' . n($r['a_before']) . '</td><td class="n">' . n($r['all']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="src">GH＝グループホーム（共同生活援助）。<strong>共同生活援助には定員の公表がない</strong>ので、消えた定員という数え方はできません。</p>';

    // ── ここがこの製品の眼目。**消えた事業所は、法人に偏る。** ────────────
    echo '<h2>運営法人ごとに見る（グループホームが消えた数の多い順）</h2>';
    echo '<p class="lead">消えた事業所は、全国にまんべんなく散っているわけではありません。'
       . '同じ法人のグループホームが、同じ時点にまとめて消えていることがあります。</p>';
    echo '<p class="lead"><strong>消えた数だけを見ないでください。</strong>右端の「いま公表されているGH」と並べて読みます。'
       . '消えた数が多くても<strong>いまの数がそれ以上に多い法人</strong>は、法人の再編などで事業所番号が付け替わった可能性が高く、'
       . '住む場所が無くなったという話ではありません。逆に<strong>消えた数が多くていまの数が少ない法人</strong>は、実際に事業を畳んだか、'
       . '指定を取り消されたか、別の法人へ渡したかのどれかです。'
       . '<strong>どちらなのかは公表データには書かれていません。</strong>'
       . 'ここで分かるのは「この法人の名前で公表されていた事業所番号が、公表データから消えた」ということだけです。</p>';
    echo '<div class="tscroll"><table class="t"><thead><tr><th>運営法人</th><th class="n">消えたGH</th><th class="n">うち最後の公表が2024年3月末以降</th><th class="n">いま公表されているGH</th></tr></thead><tbody>';
    $q = $db->query("SELECT g.corp_key, max(g.corp) corp, count(*) n,
                            sum(CASE WHEN g.last_tp >= '202403' THEN 1 ELSE 0 END) after_n
                     FROM gone g WHERE g.kind='共同生活援助'
                     GROUP BY g.corp_key ORDER BY n DESC LIMIT 40");
    $now = $db->prepare("SELECT count(*) FROM offices WHERE kind='共同生活援助' AND corp_key=?");
    foreach ($q as $r) {
        $now->execute(array($r['corp_key']));
        $live = (int)$now->fetchColumn();
        echo '<tr><td><a href="' . h($SELF . '/corp/' . rawurlencode($r['corp_key'])) . '">' . h($r['corp']) . '</a></td>'
           . '<td class="n">' . n($r['n']) . '</td><td class="n">' . n($r['after_n']) . '</td>'
           . '<td class="n">' . ($live ? n($live) : '0') . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="src">法人は<strong>法人番号ではなく正規化した法人名</strong>で束ねています。法人番号には入力ゆれがあり'
       . '（1社に13桁が6種類、13桁でない値604件、空1,513件）、番号で束ねると同じ法人がばらけて数え落とすためです。'
       . 'そのぶん同名の別法人が混ざることがあります。</p>';
    echo '<p><a class="btn ghost" href="' . h($SELF . '/data/gone.csv') . '">消えた事業所の一覧をCSVで取る</a></p>';
    echo '<h2>市区町村ごとに見る</h2>';
    search_form();
    foot_html();
    exit;
}

// ── データ ─────────────────────────────────────────────
if ($path === 'data') {
    head_html('障害者グループホームのデータをダウンロード（CSV・API）｜' . $SITE,
        '全国' . n($NAT['total']) . '事業所の一覧CSVと、住所から引けるJSON APIです。出典表示のうえ自由に使えます。', '/data');
    echo '<h1>データ</h1>';
    echo '<p class="lead">画面で見せているものと同じデータです。加工元が公開データなので、そのまま持ち出せる形で置いています。</p>';
    echo '<div class="panel"><h3>CSV</h3><ul class="plain">';
    echo '<li><a href="' . h($SELF . '/data/offices.csv') . '">offices.csv</a> — ' . n($NAT['total']) . '事業所（種別・住所・緯度経度・運営法人・営業時間・連絡先。定員は公表がある種別のみ）</li>';
    echo '<li><a href="' . h($SELF . '/data/gone.csv') . '">gone.csv</a> — 公表データから消えた事業所と、最後に公表された時点</li>';
    echo '</ul><h3>JSON API</h3>';
    echo '<p class="src">' . h($base) . '/api?q=<em>住所</em>&amp;kind=<em>種別</em>&amp;km=<em>範囲</em></p>';
    echo '<p><a class="btn ghost" href="' . h($SELF . '/api?q=' . rawurlencode('名古屋市中区三の丸3-1-1') . '&km=3') . '">試しに叩いてみる</a></p>';
    echo '<h3>出典表示</h3><p class="src">' . h($META['attribution']) . '</p></div>';
    echo '<div class="panel"><h3>収録している数</h3><div class="tscroll"><table class="t"><thead><tr><th>サービス種別</th><th class="n">事業所</th><th class="n">定員の合計</th></tr></thead><tbody>';
    foreach ($KINDS as $k) {
        $v = isset($NAT['kinds'][$k]) ? $NAT['kinds'][$k] : array('n' => 0, 'cap' => 0);
        echo '<tr><td>' . h(kl($k)) . ($k !== kl($k) ? '<br><span style="font-size:11px;color:var(--mut)">' . h($k) . '</span>' : '')
           . '</td><td class="n">' . n($v['n']) . '</td><td class="n">' . ($v['cap'] ? n($v['cap']) : '公表なし') . '</td></tr>';
    }
    echo '</tbody></table></div><p class="src"><strong>共同生活援助（グループホーム）は' . n($NAT['kinds']['共同生活援助']['n']) . '件すべて定員が空欄です。</strong>'
       . '公表項目に入っていないためで、定員が0という意味ではありません。自立生活援助には定員という考え方がありません。</p></div>';
    foot_html();
    exit;
}

// ── このサイトについて ──────────────────────────────────
if ($path === 'about') {
    head_html('このサイトについて｜' . $SITE,
        'データの出どころ、分かること、分からないことを書いています。空き状況は公表されていないため扱いません。', '/about');
    echo '<h1>このサイトについて</h1>';
    echo '<div class="panel"><h3>何が分かるか</h3><ul class="plain">'
       . '<li>住所から、通える範囲にある障害者グループホーム（共同生活援助）・短期入所・施設入所支援・自立生活援助・宿泊型自立訓練（距離順）</li>'
       . '<li>それぞれの所在地・電話・利用できる時間・事業所のサイト・運営法人</li>'
       . '<li>市区町村ごとの公表件数の推移と、公表データから消えた事業所</li>'
       . '<li><strong>運営法人ごとに、いくつ持っていて、いくつ消えたか</strong>（同じ法人が全国に何か所持っているかをたどれます）</li>'
       . '</ul></div>';
    echo '<div class="panel"><h3>何が分からないか（ここが大事です）</h3><ul class="plain">'
       . '<li><strong>空き状況は分かりません。</strong>公表データに入っていないからです。入居できるかどうかは事業所へ直接お問い合わせください。</li>'
       . '<li><strong>グループホームの定員も分かりません。</strong>共同生活援助は' . n($NAT['kinds']['共同生活援助']['n']) . '件すべて定員が空欄でした（公表項目に入っていません）。定員が出るのは短期入所・施設入所支援・宿泊型自立訓練だけです。</li>'
       . '<li><strong>家賃・食費・光熱水費は分かりません。</strong>公表データに無いからです。グループホームで実際に払う額は事業所ごとに違います。</li>'
       . '<li><strong>消えた事業所が廃止したかどうかは分かりません。</strong>公表データから消えた、という事実だけを書いています。事業が別の法人に引き継がれて、番号だけが変わった場合も「消えた」に数えられます。</li>'
       . '<li><strong>公表件数が増えた＝事業所が増えた、ではありません。</strong>自治体の登録が進んだぶんが混ざります。だから全国の増減は「公表された件数」と書いています。</li>'
       . '<li><strong>支援の内容・職員の配置・夜間の体制は分かりません。</strong>公表データに無いからです。見学してご確認ください。</li>'
       . '<li>利用には<strong>市区町村が出す受給者証</strong>が要ります。まず市区町村の障害福祉の窓口か、計画相談支援の相談支援専門員にご相談ください。</li>'
       . '<li>高齢者の<strong>認知症グループホーム（介護保険）は含みません</strong>。あれは別の制度で、データも別です。</li>'
       . '</ul></div>';
    echo '<div class="panel"><h3>法人をどう束ねているか</h3>'
       . '<p>法人ごとのページは、<strong>法人番号ではなく正規化した法人名</strong>で束ねています。'
       . '公表データの法人番号には入力ゆれがあり、1社に13桁が6種類ついていたり、13桁でない値が604件、空が1,513件あります。'
       . '番号で束ねると同じ法人がばらけて、消えた事業所を数え落とします。</p>'
       . '<p class="src">そのぶん、同じ名前の別法人（社会福祉法人◯◯会が複数の県に実在する場合など）が混ざることがあります。'
       . '法人ページには法人番号と所在地を併記しているので、そこで見分けてください。</p></div>';
    echo '<div class="panel"><h3>データの出どころ</h3>'
       . '<p>WAM NET（独立行政法人福祉医療機構）が公開している<a href="' . h($META['source_url']) . '" rel="nofollow">障害福祉サービス等情報公表システムのオープンデータ</a>です。'
       . '営利・非営利を問わず二次利用できると明記された公開データで、毎年3月末・9月末に更新されます。'
       . 'このサイトは' . h(tp_label($LATEST)) . '時点のものを使っています（取り込み ' . h($META['built_at']) . '）。</p>'
       . '<p class="src">' . h($META['attribution']) . '</p></div>';
    echo '<div class="panel"><h3>同じ仕組みを自分のところで動かす</h3>'
       . '<p>事務所・自治体・会社の名前で公開できるオンプレミス版をソースコード同梱で出しています。'
       . 'PHPが動くレンタルサーバーにファイルを置くだけで動き、判定は置いた場所で完結します（外部のAIやAPIには出しません）。</p>'
       . '<p><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=bf709cfc7b0bf51a&amp;ref=kghome-about">商品ページを見る</a></p></div>';
    foot_html();
    exit;
}

// ── トップ（住所から探す） ──────────────────────────────
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$kind = isset($_GET['kind']) && in_array($_GET['kind'], $KINDS, true) ? $_GET['kind'] : '';
$km = isset($_GET['km']) ? max(1, min(50, (int)$_GET['km'])) : 5;

$g = null; $pref = null; $city = null; $ck = null; $list = array(); $cs = null;
if ($q !== '') {
    $g = geocode($q, $GSI);
    list($pref, $city) = split_address($g['title']);
    if ($city) { $ck = preg_replace('/(.+?市).+区$/u', '$1', $city); }
    if ($g['ok']) { $list = nearby($db, $g['lat'], $g['lon'], $km, $kind); }
    if ($pref && $ck) { $cs = city_stats($db, $pref, $ck); }
}

$na = $NAT['kinds']['共同生活援助']['n'];
$nb = $NAT['kinds']['短期入所']['n'];
$ward_here = ($q !== '' && $g) ? ward_of($g['title'], $ck) : '';
$place_here = $pref . ($ward_here ? $ward_here : $ck);
if ($q !== '' && $pref && $ck) {
    $title = $place_here . 'の障害者グループホームを住所から探す（近い順）';
    $desc = $place_here . 'の近くにある障害者グループホーム（共同生活援助）・短期入所・施設入所支援を、距離順に運営法人つきで表示しました。'
          . tp_label($LATEST) . '時点の公表データ。空き状況は各事業所へお問い合わせください。';
} else {
    // **題名は全角32字以内。** head_html が '｜' . $SITE を足すので、ここは短くする。
    $title = '障害者グループホームを住所から探す';
    $desc = '住所を入れると、近くの障害者グループホーム（共同生活援助）' . n($na) . 'か所・短期入所' . n($nb) . 'か所・施設入所支援を距離順に表示します。'
          . '市区町村ごとの公表件数の推移、公表データから消えた事業所、運営法人ごとの事業所数も見られます。国のオープンデータのみ使用。';
}
$SHOW_FAQ = ($q === '');   // よくある質問を本文に出すのはトップだけ（FAQPage もトップだけ）
head_html($title . '｜' . $SITE, $desc, '/');

echo '<h1>' . ($q !== '' ? h(($pref && $ck) ? $place_here . 'の障害者グループホーム' : '検索結果') : '障害者グループホームを住所から探す') . '</h1>';
if ($q === '') {
    echo '<p class="lead">住所を入れると、近くにある障害者グループホーム（共同生活援助）・短期入所・施設入所支援などを近い順に出します。'
       . '国が公開しているデータだけを使っています。<strong>空き状況も、グループホームの定員も公表されていないので扱いません。</strong>'
       . '入れるかどうかは事業所に聞くしかありません。利用には市区町村が出す受給者証が要ります。</p>'
       . src_line('掲載：全国' . n($NAT['total']) . '事業所');
}
echo '<div class="panel">';
search_form($q, $kind, $km);
echo '</div>';
book_box($q !== '' ? 'search' : 'top');

if ($q !== '') {
    if (!$g['ok']) {
        echo '<div class="panel"><p><strong>住所から場所を特定できませんでした。</strong>'
           . '国土地理院の住所検索が応答しなかったか、住所の表記が見つかりませんでした。'
           . '「発表されていない」という意味ではありません。市区町村名だけ（例: 名古屋市中区）でもう一度お試しください。</p></div>';
    } else {
        echo '<p class="lead">' . h($g['title']) . ' から ' . (int)$km . 'km 以内'
           . ($kind ? '／' . h(kl($kind)) : '') . '：<strong>' . n(count($list)) . '件</strong>'
           . (count($list) >= 40 ? '（近い順に40件まで）' : '') . '</p>';
        if (!count($list)) {
            echo '<div class="panel"><p>この範囲には、公表データに載っている事業所がありません。範囲を広げるか、種別の指定を外してお試しください。</p></div>';
        }
        foreach ($list as $r) { office_card($r); }
    }
    if ($cs) {
        echo '<h2>' . h($pref . $ck) . 'の状況</h2>';
        echo '<div class="panel"><div class="grid">';
        foreach ($KINDS as $k) {
            $v = isset($cs['kinds'][$k]) ? $cs['kinds'][$k] : null;
            echo '<div class="card' . ($v ? '' : ' none') . '"><div class="k">' . h(kl($k)) . '</div>';
            echo '<div class="v">' . ($v ? n($v['n']) . '<span style="font-size:14px">か所</span>' : '0') . '</div>';
            echo '<div class="s">' . ($v && $v['cap'] ? '定員 計' . n($v['cap']) . '人' : '定員の公表なし') . '</div></div>';
        }
        echo '</div>';
        if (count($cs['gone'])) {
            $recent = 0;
            foreach ($cs['gone'] as $gg) { if ($gg['last_tp'] >= '202403') { $recent++; } }
            echo '<p style="margin:14px 0 0">' . h($pref . $ck) . 'では、最後に公表されたのが2024年3月末以降の<strong>' . n($recent) . '件</strong>が公表データから消えています'
               . '（全期間で' . n(count($cs['gone'])) . '件）。理由は公表されていません。</p>';
        }
        echo '<p style="margin:10px 0 0">';
        if ($ward_here) {
            echo '<a class="btn ghost" href="' . h($SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck) . '/' . rawurlencode($ward_here)) . '">'
               . h($ward_here) . 'の事業所一覧</a> ';
        }
        echo '<a class="btn ghost" href="' . h($SELF . '/city/' . rawurlencode($pref) . '/' . rawurlencode($ck)) . '">'
           . h($pref . $ck) . 'の一覧・推移・消えた事業所を見る</a></p>';
        echo '</div>';
    } elseif ($pref) {
        echo '<p class="lead">' . h($pref) . 'までは分かりましたが、市区町村を特定できませんでした。市区町村名を入れてお試しください。</p>';
    }
} else {
    echo '<h2>全国でいま公表されている数</h2>';
    echo '<div class="panel"><div class="grid">';
    foreach ($KINDS as $k) {
        $v = $NAT['kinds'][$k];
        echo '<div class="card"><div class="k">' . h(kl($k)) . '</div><div class="v">' . n($v['n']) . '<span style="font-size:14px">か所</span></div>';
        echo '<div class="s">' . ($v['cap'] ? '定員 計' . n($v['cap']) . '人' : '定員の公表なし') . '</div></div>';
    }
    echo '</div><p class="src">' . h(tp_label($LATEST)) . '時点。<strong>グループホーム（共同生活援助）は' . n($na) . '件すべて定員が空欄です</strong>——公表項目に入っていません。'
       . '定員が出ている種別も、いま受け入れられる人数ではありません。</p></div>';

    $sum_after = 0; $sum_before = 0; $cap_after = 0;
    foreach ($TPS as $t) {
        if ($t === $LATEST || !isset($NAT['gone'][$t]['共同生活援助'])) { continue; }
        $v = $NAT['gone'][$t]['共同生活援助'];
        if ($t >= '202403') { $sum_after += $v['n']; $cap_after += $v['cap']; } else { $sum_before += $v['n']; }
    }
    // この分野の眼目は「グループホームは増え、入所施設は増えていない」という対比。
    // 片方だけ出すと政策の向きが見えないので、**必ず並べて出す**。
    $ser = isset($NAT['series']['共同生活援助']) ? $NAT['series']['共同生活援助'] : array();
    $ser2 = isset($NAT['series']['施設入所支援']) ? $NAT['series']['施設入所支援'] : array();
    $first_tp = $TPS[0];
    $n_first = isset($ser[$first_tp]) ? $ser[$first_tp] : 0;
    $n_last = isset($ser[$LATEST]) ? $ser[$LATEST] : 0;
    $m_first = isset($ser2[$first_tp]) ? $ser2[$first_tp] : 0;
    $m_last = isset($ser2[$LATEST]) ? $ser2[$LATEST] : 0;
    echo '<h2>「施設から地域へ」は、数字に出ているか</h2>';
    echo '<div class="panel">';
    if ($n_first && $n_last && $m_first && $m_last) {
        echo '<div class="grid">';
        echo '<div class="card"><div class="k">グループホーム</div><div class="v">' . number_format($n_last / $n_first, 2) . '<span style="font-size:14px">倍</span></div>'
           . '<div class="s">' . h(tp_label($first_tp)) . ' ' . n($n_first) . ' → ' . n($n_last) . 'か所</div></div>';
        echo '<div class="card"><div class="k">入所施設（施設入所支援）</div><div class="v">' . number_format($m_last / $m_first, 2) . '<span style="font-size:14px">倍</span></div>'
           . '<div class="s">' . h(tp_label($first_tp)) . ' ' . n($m_first) . ' → ' . n($m_last) . 'か所</div></div>';
        echo '<div class="card lv2"><div class="k">同じ期間に公表データから消えたGH</div><div class="v">' . n($sum_after + $sum_before) . '<span style="font-size:14px">か所</span></div>'
           . '<div class="s">最後の公表が2024年3月末以降のもの ' . n($sum_after) . 'か所</div></div>';
        echo '</div>';
        echo '<p style="margin:12px 0 0">この' . h(tp_span($first_tp, $LATEST)) . 'で、グループホームの公表件数は<strong>' . number_format($n_last / $n_first, 2) . '倍</strong>になりました。'
           . '同じ期間に入所施設は<strong>' . number_format($m_last / $m_first, 2) . '倍</strong>で、ほとんど変わっていません。'
           . '「施設ではなく地域で暮らす」という方針は、少なくとも住まいの数のうえでは、この向きで動いています。</p>';
        echo '<p style="margin:10px 0 0"><strong>ただし、増えた側だけを見ると分かりません。</strong>'
           . '同じ期間に<strong>' . n($sum_after + $sum_before) . 'か所</strong>のグループホームが公表データから消えています。'
           . '最後に公表されたのが2024年3月末以降のものだけで' . n($sum_after) . 'か所、それより前は' . n($sum_before) . 'か所でした。'
           . '消えた事業所は全国に散っているのではなく、<strong>同じ法人でまとめて消える</strong>ことがあります。</p>';
    }
    echo '<p class="src"><strong>公表件数が増えた＝事業所が増えた、ではありません。</strong>自治体の登録が進んだぶんが混ざります。'
       . 'また、消えた理由は公表されていないため「廃止した」とは書きません。'
       . '事業が別の法人に引き継がれて番号だけ変わった場合も、ここでは「消えた」に数えられます。</p>';
    echo '<p><a class="btn ghost" href="' . h($SELF . '/gone') . '">都道府県別・法人別に見る</a></p>';
    echo '</div>';

    // 法人の集中。1法人あたり平均1.5か所の世界に、300か所超の法人がいる。
    echo '<h2>グループホームを運営している法人</h2>';
    $ncorp = (int)$db->query("SELECT count(DISTINCT corp_key) FROM offices WHERE kind='共同生活援助'")->fetchColumn();
    echo '<div class="panel">';
    echo '<p class="lead">全国' . n($na) . 'か所のグループホームを、<strong>' . n($ncorp) . '法人</strong>が運営しています'
       . '（1法人あたり平均' . number_format($na / max(1, $ncorp), 2) . 'か所）。'
       . 'ほとんどは1〜2か所の小さな法人ですが、上位には全国に数百か所を持つ法人がいます。</p>';
    echo '<div class="tscroll"><table class="t"><thead><tr><th>運営法人</th><th class="n">グループホーム</th><th class="n">都道府県</th></tr></thead><tbody>';
    foreach ($db->query("SELECT corp_key, max(corp) corp, count(*) n, count(DISTINCT pref) np
                         FROM offices WHERE kind='共同生活援助' GROUP BY corp_key ORDER BY n DESC LIMIT 20") as $r) {
        echo '<tr><td><a href="' . h($SELF . '/corp/' . rawurlencode($r['corp_key'])) . '">' . h($r['corp']) . '</a></td>'
           . '<td class="n">' . n($r['n']) . '</td><td class="n">' . n($r['np']) . '</td></tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="src">法人は法人番号ではなく正規化した法人名で束ねています（番号に入力ゆれがあるため。詳しくは'
       . '<a href="' . h($SELF . '/about') . '">このサイトについて</a>）。</p></div>';

    echo '<h2>都道府県から探す</h2><div class="panel"><p class="src" style="line-height:2.4">';
    $cnt = array();
    foreach ($db->query('SELECT pref, count(*) n FROM offices GROUP BY pref') as $r) { $cnt[$r['pref']] = (int)$r['n']; }
    foreach ($PREFS as $pp) {
        if (!isset($cnt[$pp])) { continue; }
        echo '<a href="' . h($SELF . '/pref/' . rawurlencode($pp)) . '">' . h($pp) . '</a>（' . n($cnt[$pp]) . '）　';
    }
    echo '</p></div>';
}
if ($q === '') { echo faq_html(); }
foot_html();
