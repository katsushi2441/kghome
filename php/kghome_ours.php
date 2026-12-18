<?php
// kghome の当社の公開先（kurage.exbridge.jp）でだけ読む部分。配布 ZIP には入れない（make_zip.py の FILES に無い）。
// ほかの当社システムの名前を配布版に混ぜないため、kghome.php 本体から分けた（2026-12-19）。

/** 事業所ページの下：日中の通い先（就労継続支援・就労移行支援）へ。グループホームの方の多くが日中に通う先で、
 *  Kurage 就労継続支援ナビの市区町村ページを Google に見つけてもらう入口にもなる（2026-12-18） */
function kg_ours_office($o) {
    echo '<h2>日中の通い先を探す</h2><p>' . h($o['pref'] . $o['city_key']) . 'の就労継続支援A型・B型、就労移行支援の事業所を、'
       . '<a href="/kshuro.php/city/' . rawurlencode($o['pref']) . '/' . rawurlencode($o['city_key']) . '">Kurage 就労継続支援ナビ</a>で、電話番号と住所つきで一覧にしています。</p>';
}
