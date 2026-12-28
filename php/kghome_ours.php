<?php
// kghome の当社の公開先（kurage.exbridge.jp）でだけ読む部分。配布 ZIP には入れない（make_zip.py の FILES に無い）。
// ほかの当社システムの名前を配布版に混ぜないため、kghome.php 本体から分けた（2026-12-19）。

/** 事業所ページの下：日中の通い先（就労継続支援・就労移行支援）へ。グループホームの方の多くが日中に通う先で、
 *  Kurage 就労継続支援ナビの市区町村ページを Google に見つけてもらう入口にもなる（2026-12-18） */
function kg_ours_office($o) {
    echo '<h2>日中の通い先を探す</h2><p>' . h($o['pref'] . $o['city_key']) . 'の就労継続支援A型・B型、就労移行支援の事業所を、'
       . '<a href="/kshuro.php/city/' . rawurlencode($o['pref']) . '/' . rawurlencode($o['city_key']) . '">Kurage 就労継続支援ナビ</a>で、電話番号と住所つきで一覧にしています。</p>';
}

/** ご家族向けの本の案内（2026-12-17）。kghome.php の book_box() から呼ぶ（2026-12-29 に本体から移した） */
function kg_ours_book_box($where) {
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
