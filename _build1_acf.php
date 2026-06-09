<?php
/**
 * Adam Coleman - Build Stage 1: unified "Homepage Content" ACF group + values.
 * Loads WP with ONLY ACF active (avoids Oxygen CLI crash), imports the field
 * group, reparents the existing Showcase fields into it, populates post 7 values.
 */
define('ABSPATH', 'C:/xampp/htdocs/library/Claude Code Projects/adam-coleman/');
$conn = new mysqli('localhost','root','','adam_coleman');
$saved = $conn->query("SELECT option_value FROM wp_options WHERE option_name='active_plugins'")->fetch_row()[0];
// Load only ACF this request
$conn->query("UPDATE wp_options SET option_value='".$conn->real_escape_string(serialize(['advanced-custom-fields/acf.php']))."' WHERE option_name='active_plugins'");
$conn->close();

require ABSPATH.'wp-load.php';
global $wpdb;
$wpdb->update($wpdb->options, ['option_value'=>$saved], ['option_name'=>'active_plugins']); // restore for real

if (!function_exists('acf_import_field_group')) { fwrite(STDERR,"ACF not loaded\n"); exit(1); }

$GROUP_KEY = 'group_homepage_content';

// ---- 1. Build the unified field group (tabs + all NEW fields; showcase = tab only, fields reparented later) ----
function tab($key,$label){ return ['key'=>$key,'label'=>$label,'name'=>'','type'=>'tab','placement'=>'top','endpoint'=>0]; }
function txt($key,$name,$label,$instr=''){ return ['key'=>$key,'label'=>$label,'name'=>$name,'type'=>'text','instructions'=>$instr]; }
function url($key,$name,$label,$instr=''){ return ['key'=>$key,'label'=>$label,'name'=>$name,'type'=>'url','instructions'=>$instr]; }
function wys($key,$name,$label,$instr=''){ return ['key'=>$key,'label'=>$label,'name'=>$name,'type'=>'wysiwyg','tabs'=>'all','toolbar'=>'full','media_upload'=>1,'instructions'=>$instr]; }
function img($key,$name,$label,$instr=''){ return ['key'=>$key,'label'=>$label,'name'=>$name,'type'=>'image','return_format'=>'id','preview_size'=>'medium','library'=>'all','instructions'=>$instr]; }

$fields = [
    tab('field_hc_tab_hero','Hero'),
    txt('field_hc_hero_title','hero_title','Hero Title','Large name shown at the very top. Use &lt;br&gt; to split lines.'),
    txt('field_hc_hero_subtitle','hero_subtitle','Hero Subtitle'),

    tab('field_hc_tab_showcase','Showcase'),
    // (existing Showcase fields are reparented under this tab in step 2)

    tab('field_hc_tab_works','Works'),
    txt('field_hc_works_heading','works_heading','Works Heading'),

    tab('field_hc_tab_sd','Sound Design'),
    txt('field_hc_sd_heading','sound_design_heading','Sound Design Heading'),
    wys('field_hc_sd_text','sound_design_text','Sound Design Text'),
    url('field_hc_sd_v1','sd_video_1_url','Video 1 URL','YouTube watch URL'),
    url('field_hc_sd_v2','sd_video_2_url','Video 2 URL'),
    url('field_hc_sd_v3','sd_video_3_url','Video 3 URL'),
    url('field_hc_sd_v4','sd_video_4_url','Video 4 URL'),

    tab('field_hc_tab_ml','Music Lessons'),
    txt('field_hc_ml_heading','music_lessons_heading','Music Lessons Heading'),
    img('field_hc_ml_image','music_lessons_image','Music Lessons Image'),
    wys('field_hc_ml_text','music_lessons_text','Music Lessons Text'),
    txt('field_hc_ml_btn_text','music_lessons_button_text','Button Text'),
    url('field_hc_ml_btn_url','music_lessons_button_url','Button URL'),

    tab('field_hc_tab_about','About Me'),
    txt('field_hc_about_heading','about_heading','About Heading'),
    wys('field_hc_about_text','about_text','About Text'),
    img('field_hc_about_image','about_image','About Image'),

    tab('field_hc_tab_contact','Contact'),
    txt('field_hc_contact_heading','contact_heading','Contact Heading'),
    img('field_hc_contact_image','contact_image','Contact Image'),
    wys('field_hc_contact_text','contact_text','Contact Text'),
    url('field_hc_contact_ig','contact_instagram_url','Instagram URL'),
    url('field_hc_contact_fb','contact_facebook_url','Facebook URL'),
    url('field_hc_contact_yt','contact_youtube_url','YouTube URL'),
    url('field_hc_contact_sp','contact_spotify_url','Spotify URL'),
    url('field_hc_contact_sc','contact_soundcloud_url','SoundCloud URL'),
    url('field_hc_contact_bc','contact_bandcamp_url','Bandcamp URL'),
];

$group = [
    'key'=>$GROUP_KEY,
    'title'=>'Homepage Content',
    'fields'=>$fields,
    'location'=>[[['param'=>'page','operator'=>'==','value'=>'7']]],
    'menu_order'=>0,'position'=>'normal','style'=>'default','label_placement'=>'top',
    'instruction_placement'=>'label','active'=>true,
    'description'=>'Edit the content of each homepage section.',
];

$res = acf_import_field_group($group);
echo "Imported group: ".$res['key']." (ID ".$res['ID'].")\n";
$new_group_id = $res['ID'];

// ---- 2. Reparent existing Showcase fields into new group + renumber EVERYTHING so tabs group correctly ----
// Showcase field keys in desired display order (title, text, image, bg, btn1 txt/url, btn2 txt/url):
$showcase_keys = [
    'field_65b72630aa792', // Showcase Title
    'field_65b726211856b', // Showcase Text
    'field_65b726e8aa793', // Showcase Image
    'field_65b72fc4752de', // Showcase Background Image
    'field_65b727d7aa795', // Button 1 Text
    'field_65b72745aa794', // Button 1 URL
    'field_65b728faaa797', // Button 2 Text
    'field_65b7281baa796', // Button 2 URL
];
// Reparent them to the new group
foreach ($showcase_keys as $k) {
    $wpdb->update($wpdb->posts, ['post_parent'=>$new_group_id], ['post_name'=>$k, 'post_type'=>'acf-field']);
}
// Full desired order: walk the imported $fields array; when we hit the Showcase tab, inject showcase keys right after it.
$ordered = [];
foreach ($fields as $f) {
    $ordered[] = $f['key'];
    if ($f['key'] === 'field_hc_tab_showcase') foreach ($showcase_keys as $k) $ordered[] = $k;
}
$mo = 0;
foreach ($ordered as $k) {
    $wpdb->update($wpdb->posts, ['menu_order'=>$mo++], ['post_name'=>$k, 'post_type'=>'acf-field']);
}
echo "Reparented + reordered ".count($showcase_keys)." showcase fields; total ".count($ordered)." fields sequenced\n";

// Trash the now-empty old Showcase group
$wpdb->update($wpdb->posts, ['post_status'=>'trash'], ['ID'=>30]);
echo "Trashed old Showcase group (30)\n";

if (function_exists('acf_reset_meta')) acf_reset_meta(7);
wp_cache_flush();

// ---- 3. Populate values on post 7 (Home). Showcase values already exist; set the NEW fields. ----
$V = require 'C:/xampp/htdocs/library/Claude Code Projects/wp-smooth-moves/_build1_values.php';
foreach ($V as $name => $val) {
    update_post_meta(7, $name, $val);              // value
    // ensure ACF field-key reference meta exists
}
// Set the _name => field_key references via ACF so dynamic + admin both resolve
foreach ($V as $name => $val) {
    $fk = $wpdb->get_var($wpdb->prepare("SELECT post_name FROM {$wpdb->posts} WHERE post_type='acf-field' AND post_excerpt=%s LIMIT 1", $name));
    if ($fk) update_post_meta(7, '_'.$name, $fk);
}
echo "Set ".count($V)." field values on post 7\n";
echo "DONE stage 1\n";
