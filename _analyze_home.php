<?php
// Throwaway analysis: map homepage Oxygen sections + readable text.
$c = new mysqli('localhost','root','','adam_coleman');
if ($c->connect_error) die('DB: '.$c->connect_error."\n");
$r = $c->query("SELECT meta_value FROM wp_postmeta WHERE post_id=7 AND meta_key='_ct_builder_json'");
$row = $r->fetch_row();
$j = json_decode($row[0], true);
if (!$j) die("JSON parse failed\n");

$sec = 0;
function walk($node, $depth, &$sec) {
    $name = $node['name'] ?? '?';
    $opt  = $node['options'] ?? [];
    if ($name === 'ct_section') { $sec++; echo "\n===== SECTION $sec (id ".($node['id'] ?? '?').") =====\n"; }

    // Oxygen stores live values under options.original or options directly
    $txt = '';
    $orig = $opt['original'] ?? $opt;
    foreach (['ct_content','content','text','button_text'] as $k) {
        if (!empty($orig[$k]) && is_string($orig[$k])) { $txt = $orig[$k]; break; }
    }
    $url = '';
    foreach (['url','link','href'] as $k) { if (!empty($orig[$k]) && is_string($orig[$k])) { $url = $orig[$k]; break; } }
    // selector / media
    $media = '';
    foreach (['ct_image','src','poster','video_youtube_url','video_mp4'] as $k) {
        if (!empty($orig[$k]) && is_string($orig[$k])) { $media = "$k=".$orig[$k]; break; }
    }

    $pad = str_repeat('  ', $depth);
    $show = in_array($name, ['ct_headline','ct_text_block','ct_link_button','ct_link','ct_image','ct_video','ct_code_block','ct_reusable','ct_fancy_icon','ct_span','ct_slider','ct_slide']);
    if ($txt !== '' || $url || $media || $show) {
        $t = trim(preg_replace('/\s+/',' ', strip_tags($txt)));
        if (strlen($t) > 110) $t = substr($t,0,110).'...';
        $extra = '';
        if ($url) $extra .= " [url=$url]";
        if ($media) $extra .= " [$media]";
        // detect ACF dynamic data binding
        $raw = json_encode($opt);
        if (strpos($raw,'acf') !== false || strpos($raw,'ct_acf') !== false || strpos($raw,'field_') !== false) $extra .= ' {ACF-BOUND}';
        echo "$pad- $name".($t!==''?": \"$t\"":'').$extra."\n";
    }
    foreach (($node['children'] ?? []) as $ch) walk($ch, $depth+1, $sec);
}
foreach (($j['children'] ?? []) as $ch) walk($ch, 0, $sec);
echo "\nTotal sections: $sec\n";
