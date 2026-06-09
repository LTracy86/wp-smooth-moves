<?php
/** PROBE (read-only): can we load Oxygen in CLI + round-trip the shortcodes + reproduce an [oxygen] sig? */
$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/library/Claude%20Code%20Projects/adam-coleman/';
$_SERVER['SERVER_NAME']  = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
define('ABSPATH', 'C:/xampp/htdocs/library/Claude Code Projects/adam-coleman/');
require ABSPATH.'wp-load.php';

echo "WP loaded. Oxygen functions:\n";
echo "  parse_shortcodes: ".(function_exists('parse_shortcodes')?'YES':'no')."\n";
echo "  parse_components_tree: ".(function_exists('parse_components_tree')?'YES':'no')."\n";
global $oxygen_signature;
echo "  \$oxygen_signature: ".(isset($oxygen_signature)?'YES':'no')."\n";

// Reproduce the showcase IMAGE inner [oxygen] signature (known good: d77652919a459353515302a8843e2ed55802314507685331fb796c0c5fac2a1e)
if (isset($oxygen_signature)) {
    $atts = ['data'=>'custom_acf_image_id','settings_path'=>'showcase_image','settings_page'=>'false'];
    $h = $oxygen_signature->generate_signature('oxygen', $atts, null);
    echo "\n[oxygen image-id] recomputed: $h\n";
    echo "  expected:                    d77652919a459353515302a8843e2ed55802314507685331fb796c0c5fac2a1e\n";
    echo "  ".($h==='d77652919a459353515302a8843e2ed55802314507685331fb796c0c5fac2a1e'?'*** MATCH ***':'NO MATCH')."\n";
    // content link sig (known: b24646a92b4c6003681b4881786abd9dfd4c2cb3fec99fa6a6dc49447e13cd62 for showcase_button_1_url)
    $atts2 = ['data'=>'custom_acf_link','settings_path'=>'showcase_button_1_url','settings_page'=>'false'];
    $h2 = $oxygen_signature->generate_signature('oxygen', $atts2, null);
    echo "\n[oxygen acf-link] recomputed: $h2\n  expected:                   b24646a92b4c6003681b4881786abd9dfd4c2cb3fec99fa6a6dc49447e13cd62\n  ".($h2==='b24646a92b4c6003681b4881786abd9dfd4c2cb3fec99fa6a6dc49447e13cd62'?'*** MATCH ***':'NO MATCH')."\n";
}

// Round-trip test (NO SAVE): parse + re-serialize the homepage, compare
if (function_exists('parse_shortcodes') && function_exists('parse_components_tree')) {
    $sc = oxy_get_post_meta(7, 'ct_builder_shortcodes', true);
    echo "\nOriginal shortcodes length: ".strlen($sc)."\n";
    $tree = parse_shortcodes($sc, false, false);
    echo "Parsed tree top-level children: ".(isset($tree['content'])?count($tree['content']):'?')."\n";
    $resigned = parse_components_tree($tree['content']);
    echo "Re-serialized length: ".strlen($resigned)."\n";
    echo "Identical to original: ".($resigned===$sc?'YES (perfect round-trip)':'no (differs)')."\n";
    // Show first divergence if differs
    if ($resigned !== $sc) {
        $min = min(strlen($sc), strlen($resigned));
        for ($i=0;$i<$min;$i++){ if($sc[$i]!==$resigned[$i]){ echo "First diff at byte $i:\n  orig: ...".substr($sc,max(0,$i-30),80)."\n  new:  ...".substr($resigned,max(0,$i-30),80)."\n"; break; } }
    }
}
