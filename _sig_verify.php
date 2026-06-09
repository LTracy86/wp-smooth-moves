<?php
// CHECKPOINT: prove we can reproduce Oxygen element signatures before editing anything.
define('ABSPATH', 'C:/xampp/htdocs/library/Claude Code Projects/adam-coleman/');
// Disable plugins during bootstrap to avoid Oxygen CLI crashes
$wpcfg = file_get_contents(ABSPATH.'wp-config.php');
preg_match("/define\(\s*'DB_NAME'\s*,\s*'([^']+)'/", $wpcfg, $m); $DB=$m[1];
$conn = new mysqli('localhost','root','',$DB);
$r = $conn->query("SELECT option_value FROM wp_options WHERE option_name='active_plugins'");
$saved = $r->fetch_row()[0];
$conn->query("UPDATE wp_options SET option_value='a:0:{}' WHERE option_name='active_plugins'");
$conn->close();

require ABSPATH.'wp-load.php';
// restore plugin list in DB (we just don't load them this request)
$wpdb_local = $GLOBALS['wpdb'];
$wpdb_local->update($wpdb_local->options, ['option_value'=>$saved], ['option_name'=>'active_plugins']);

require_once ABSPATH.'wp-content/plugins/oxygen/component-framework/signature.class.php';
$sig = new OXYGEN_VSB_Signature();
echo "Private key length: ".strlen($sig->get_key())."\n\n";

// Pull the shortcodes, extract the Subtitle headline (ct_id 422, content "Musician, Composer, Sound Designer")
$sc = get_post_meta(7, 'ct_builder_shortcodes', true);
if (!$sc) $sc = $wpdb_local->get_var("SELECT meta_value FROM {$wpdb_local->postmeta} WHERE post_id=7 AND meta_key='_ct_builder_shortcodes'");

// Match: [ct_headline ct_sign_sha256='X' ct_options='{...422...}']CONTENT[/ct_headline]
if (preg_match("/\[ct_headline\s+ct_sign_sha256='([0-9a-f]+)'\s+ct_options='(\{[^']*\"ct_id\":422[^']*\})'\](.*?)\[\/ct_headline\]/s", $sc, $mm)) {
    $known_sig = $mm[1];
    $opts_str  = $mm[2];
    $content   = $mm[3];
    echo "Known signature: $known_sig\n";
    echo "Inner content:   ".var_export($content, true)."\n";

    // Reproduce. Oxygen parses shortcode atts -> args; signature uses args WITHOUT sig.
    $args = ['ct_options' => $opts_str];
    $recomputed = $sig->generate_signature('ct_headline', $args, $content);
    echo "Recomputed:      $recomputed\n";
    echo ($recomputed === $known_sig) ? "\n*** MATCH - signing reproduced ***\n" : "\n!!! NO MATCH - args/serialize differ\n";

    // If no match, try variants
    if ($recomputed !== $known_sig) {
        $v2 = $sig->generate_signature('ct_headline', ['ct_sign_sha256'=>$known_sig,'ct_options'=>$opts_str], $content);
        echo "  variant w/sig-in-args: $v2 ".($v2===$known_sig?"MATCH":"")."\n";
        $v3 = hash_hmac('sha256', serialize(['ct_headline', $args, $content]), $sig->get_key());
        echo "  variant raw serialize: $v3 ".($v3===$known_sig?"MATCH":"")."\n";
    }
} else {
    echo "Could not locate the id=422 headline shortcode\n";
}
