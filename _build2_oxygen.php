<?php
/**
 * Adam Coleman - Build Stage 2: wire homepage Oxygen elements to ACF fields.
 * Edits the parsed Oxygen tree by ct_id, then re-serializes with Oxygen's own
 * parse_components_tree() which validly re-signs the whole tree bottom-up.
 * Inner [oxygen] dynamic-data shortcodes are signed by us (method validated).
 */
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
define('ABSPATH','C:/xampp/htdocs/library/Claude Code Projects/adam-coleman/');
require ABSPATH.'wp-load.php';
global $oxygen_signature, $wpdb;

// ---- binding builders (inner [oxygen] shortcodes, self-signed) ----
function oxy_bind($data, $field){
    global $oxygen_signature;
    $atts = ['data'=>$data, 'settings_path'=>$field, 'settings_page'=>'false'];
    $sig  = $oxygen_signature->generate_signature('oxygen', $atts, null);
    return "[oxygen ct_sign_sha256='$sig' data='$data' settings_path='$field' settings_page='false' ]";
}
function bind_content($field){ return oxy_bind('custom_acf_content', $field); }
function bind_link($field){ return oxy_bind('custom_acf_link', $field); }
function bind_image($field){ return oxy_bind('custom_acf_image_id', $field); }

// ---- edit maps ----
$TEXT = [ // ct_id => acf field  (sets options.ct_content)
    421=>'hero_title', 422=>'hero_subtitle', 42=>'works_heading',
    217=>'sound_design_heading', 249=>'sound_design_text',
    297=>'music_lessons_heading', 204=>'music_lessons_text',
    92=>'about_heading', 304=>'about_text',
    101=>'contact_heading', 284=>'contact_text',
    655=>'music_lessons_button_text', // also gets url below
];
$IMAGE = [ 306=>'music_lessons_image', 199=>'about_image', 472=>'contact_image' ];
$LINK  = [ // ct_id => field (sets options.original.url)
    655=>'music_lessons_button_url',
    351=>'contact_instagram_url', 353=>'contact_facebook_url', 355=>'contact_youtube_url',
    357=>'contact_spotify_url', 359=>'contact_soundcloud_url', 361=>'contact_bandcamp_url',
];

// ---- load + backup ----
$sc = oxy_get_post_meta(7,'ct_builder_shortcodes',true);
$json = oxy_get_post_meta(7,'ct_builder_json',true);
update_post_meta(7,'_acfbak_shortcodes',$sc);
update_post_meta(7,'_acfbak_json',$json);
echo "Backed up originals (".strlen($sc)." sc / ".strlen($json)." json)\n";

$tree = parse_shortcodes($sc, false, false);

// ---- walk + edit ----
$hits = ['text'=>0,'image'=>0,'link'=>0];
function edit_tree(&$nodes, $TEXT, $IMAGE, $LINK, &$hits){
    foreach ($nodes as &$n){
        $id = $n['options']['ct_id'] ?? null;
        if ($id !== null){
            if (isset($TEXT[$id])){ $n['options']['ct_content'] = bind_content($TEXT[$id]); $hits['text']++; }
            if (isset($IMAGE[$id])){
                $n['options']['original']['attachment_id'] = bind_image($IMAGE[$id]);
                unset($n['options']['original']['attachment_url'], $n['options']['original']['attachment_height'], $n['options']['original']['attachment_width']);
                $hits['image']++;
            }
            if (isset($LINK[$id])){ $n['options']['original']['url'] = bind_link($LINK[$id]); $hits['link']++; }
        }
        if (!empty($n['children'])) edit_tree($n['children'], $TEXT, $IMAGE, $LINK, $hits);
    }
    unset($n);
}
edit_tree($tree['content'], $TEXT, $IMAGE, $LINK, $hits);
echo "Edits applied - text:{$hits['text']} image:{$hits['image']} link:{$hits['link']}\n";

// ---- re-serialize + re-sign whole tree ----
$resigned = parse_components_tree($tree['content']);
echo "Re-signed shortcodes length: ".strlen($resigned)."\n";
oxy_update_post_meta(7,'ct_builder_shortcodes',$resigned);

// ---- regenerate JSON from edited tree (so builder is not stale) ----
$json_tree = ct_base64_encode_decode_tree($tree['content'], true);
oxy_update_post_meta(7,'ct_builder_json', addslashes(json_encode(
    ['id'=>0,'name'=>'root','depth'=>0,'children'=>$json_tree], JSON_UNESCAPED_UNICODE
)));
echo "JSON regenerated\n";

// ---- clear Oxygen CSS cache so it regenerates ----
if (function_exists('oxygen_vsb_cache_delete_css_files_for_post')) oxygen_vsb_cache_delete_css_files_for_post(7);
$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE post_id=7 AND meta_key='ct_css_cache'");
delete_transient('ct_components_css');
update_option('oxygen_vsb_cache_invalidated', time());
echo "Cache cleared. DONE stage 2 (main batch).\n";
