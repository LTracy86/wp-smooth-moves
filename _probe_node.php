<?php
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/'; $_SERVER['REQUEST_METHOD']='GET';
define('ABSPATH','C:/xampp/htdocs/library/Claude Code Projects/adam-coleman/');
require ABSPATH.'wp-load.php';
$sc = oxy_get_post_meta(7,'ct_builder_shortcodes',true);
$tree = parse_shortcodes($sc, false, false);

// Find a headline (id 42 "Works"), an image (id 199), a link (id 351) and print their node structure
$targets = [42=>'headline', 199=>'image', 351=>'link', 655=>'ml-button'];
function find_node($nodes, $id, &$out){
    foreach($nodes as $n){
        $opt = $n['options'] ?? [];
        if (($opt['ct_id'] ?? null) == $id) { $out = $n; return true; }
        if (!empty($n['children']) && find_node($n['children'],$id,$out)) return true;
    }
    return false;
}
foreach ($targets as $id=>$label){
    $node=null;
    if (find_node($tree['content'],$id,$node)){
        echo "===== $label (ct_id=$id) =====\n";
        echo "top keys: ".implode(', ',array_keys($node))."\n";
        echo "name: ".($node['name']??'?')."\n";
        echo "content: ".var_export($node['content']??null,true)."\n";
        $o = $node['options']??[];
        echo "options keys: ".implode(', ',array_keys($o))."\n";
        if (isset($o['original'])) echo "original keys: ".implode(', ',array_keys($o['original']))."\n";
        if (isset($o['original']['url'])) echo "original.url: ".$o['original']['url']."\n";
        if (isset($o['original']['attachment_id'])) echo "original.attachment_id: ".var_export($o['original']['attachment_id'],true)."\n";
        echo "children count: ".(isset($node['children'])?count($node['children']):0)."\n\n";
    } else echo "NOT FOUND: $id\n\n";
}
