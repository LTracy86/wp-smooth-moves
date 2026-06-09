<?php
// Extract exact homepage content + existing Showcase binding template.
$c = new mysqli('localhost','root','','adam_coleman');
$j = json_decode($c->query("SELECT meta_value FROM wp_postmeta WHERE post_id=7 AND meta_key='_ct_builder_json'")->fetch_row()[0], true);

// Index every node by ct_id, capture name/nicename/content/key options
$flat = [];
function idx($n, &$flat){
    $o = $n['options'] ?? [];
    $flat[$o['ct_id'] ?? ('x'.count($flat))] = [
        'name'     => $n['name'] ?? '',
        'nicename' => $o['nicename'] ?? '',
        'content'  => $o['ct_content'] ?? '',
        'orig'     => $o['original'] ?? [],
    ];
    foreach (($n['children'] ?? []) as $ch) idx($ch, $flat);
}
foreach (($j['children'] ?? []) as $ch) idx($ch, $flat);

// Print every text/media/link element with FULL content
foreach ($flat as $id => $e) {
    if (!in_array($e['name'], ['ct_headline','ct_text_block','ct_link_button','ct_link','ct_image','ct_video','ct_fancy_icon','ct_slide'])) continue;
    echo "--- id=$id [{$e['name']}] <{$e['nicename']}>\n";
    if ($e['content'] !== '') echo "    content: ".str_replace("\n","\\n",$e['content'])."\n";
    $o = $e['orig'];
    foreach (['ct_image','url','href','video_youtube_url','video_mp4','src'] as $k) {
        if (!empty($o[$k])) echo "    $k: ".(is_string($o[$k])?$o[$k]:json_encode($o[$k]))."\n";
    }
}

echo "\n\n========= EXISTING SHOWCASE BINDING (raw shortcode) =========\n";
$sc = $c->query("SELECT meta_value FROM wp_postmeta WHERE post_id=7 AND meta_key='_ct_builder_shortcodes'")->fetch_row()[0];
// Pull the first custom_acf_content shortcode as a template
if (preg_match("/\[oxygen[^\]]*custom_acf_content[^\]]*\]/", $sc, $m)) echo $m[0]."\n";
if (preg_match("/\[oxygen[^\]]*custom_acf_link[^\]]*\]/", $sc, $m)) echo $m[0]."\n";

echo "\n========= EXISTING SHOWCASE GROUP (post 30) location/settings =========\n";
$g = $c->query("SELECT post_content, post_excerpt FROM wp_posts WHERE ID=30")->fetch_assoc();
echo "post_content (settings): ".$g['post_content']."\n";
echo "post_excerpt: ".$g['post_excerpt']."\n";
echo "\n-- one acf-field definition (Showcase Title, post 32) --\n";
$f = $c->query("SELECT post_content, post_excerpt, post_name FROM wp_posts WHERE ID=32")->fetch_assoc();
echo "name(key): ".$f['post_name']." | slug(excerpt): ".$f['post_excerpt']."\ncontent: ".$f['post_content']."\n";
