<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function wc_get_product($id) { return $GLOBALS['catalog'][$id] ?? false; }
function taxonomy_exists($key) { return $key === 'pa_color'; }
function get_term_by($field, $value, $key) {
    return (object) array('name' => ucwords(str_replace('-', ' ', $value)));
}
function is_wp_error($value) { return false; }
function wp_strip_all_tags($text) { return strip_tags($text); }
function wc_attribute_label($key, $product) { return ucfirst(str_replace('pa_', '', $key)); }
function get_option($key, $default) { return $GLOBALS['settings']; }
function tuma_generated_sku($id) { return 'WC-' . $id; }
function tuma_get_api_token() { return 'local'; }
function tuma_pos_api_request($url, $token, $payload, $method) {
    $GLOBALS['requests'][] = array($method, $url, $payload);
    return array('success' => true, 'body' => array('data' => array('labels_synced' => count($payload['variant_labels']))));
}
function expect_label($ok, $message) {
    if (!$ok) throw new RuntimeException($message);
}
class ProductFixture {
    public $id, $sku, $attributes, $meta, $changes = array();
    public function __construct($id, $sku, $attributes, $meta) {
        $this->id = $id;
        $this->sku = $sku;
        $this->attributes = $attributes;
        $this->meta = $meta;
    }
    public function get_id() { return $this->id; }
    public function get_sku($context = 'view') { return $context === 'edit' ? $this->sku : ($this->sku ?: 'PARENT'); }
    public function get_parent_id() { return 1; }
    public function get_children() { return array(2, 3, 4, 5); }
    public function get_attributes() { return $this->attributes; }
    public function get_changes() { return $this->changes; }
    public function is_type($type) { return $type === 'variable' && $this->id === 1; }
    public function get_status() { return 'publish'; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function get_name() { return 'Girls Plain Stockings Large White'; }
}
require __DIR__.'/../includes/variation-labels.php';
$settings = array('enable_pos_sync' => 'yes');
$requests = array();
$catalog = array(
    1 => new ProductFixture(1, 'PARENT', array(), array('_tuma_product_id'=>'parent')),
    2 => new ProductFixture(2, 'KTS029', array('size'=>'Large','attribute_pa_color'=>'white'), array('_tuma_variant_id'=>'v2')),
    3 => new ProductFixture(3, 'KTS030', array('size'=>'Large','pa_color'=>'black'), array('_tuma_variant_id'=>'v3')),
    4 => new ProductFixture(4, '', array('color'=>''), array('_tuma_variant_id'=>'v4')),
    5 => new ProductFixture(5, 'KTS031', array('color'=>'Mustard'), array())
);
$fields = tuma_pos_label_fields($catalog[2]);
expect_label($fields['variation_details'] === 'Size: Large, Color: White', 'Values in the title must still be exported');
expect_label(tuma_pos_variant_sku($catalog[4]) === 'WC-4', 'Inheriting the parent SKU would merge unrelated variants');
$bottle = new ProductFixture(6, 'WB041', array('pa_color'=>'baby-pink','style'=>'','size'=>'0'), array());
expect_label(tuma_pos_label_fields($bottle)['variation_details'] === 'Color: Baby Pink, Size: 0', 'Taxonomy label or zero size was lost');
$bottle->attributes = array('color'=>'Rock%20Grey &amp; Blue');
expect_label(tuma_pos_label_fields($bottle)['variation_details'] === 'Color: Rock Grey & Blue', 'Custom color was not decoded');
$result = tuma_repair_variant_labels($catalog[1], 'local');
expect_label($result === array('synced'=>2, 'skipped'=>2, 'errors'=>array()), 'Incorrect repair totals');
list($method, $url, $payload) = $requests[0];
expect_label($method === 'PUT' && $url === 'https://api.tuma.co.ke/products/parent', 'Wrong repair target');
expect_label(array_keys($payload) === array('variant_labels'), 'Full product replacement during repair');
expect_label($payload['variant_labels'][0] === array('id'=>'v2','sku'=>'KTS029','variation_attributes'=>$fields['variation_attributes']), 'Unexpected variant data');
$catalog[2]->changes = array('stock_quantity'=>4);
tuma_track_variation_label_edit($catalog[2]);
tuma_send_edited_variation_labels(1);
expect_label(count($requests) === 1, 'Stock edits should not trigger a label sync');
$catalog[2]->attributes['attribute_pa_color'] = 'baby-pink';
$catalog[2]->changes = array('attributes'=>$catalog[2]->attributes);
tuma_track_variation_label_edit($catalog[2]);
tuma_send_edited_variation_labels(1);
expect_label(count($requests) === 2 && count($requests[1][2]['variant_labels']) === 1, 'Only the edited variant should be sent');
expect_label($requests[1][2]['variant_labels'][0]['variation_attributes'][1]['value'] === 'Baby Pink', 'Edited color is missing');
$settings['enable_website_product_sync'] = 'no';
tuma_track_variation_label_edit($catalog[2]);
tuma_send_edited_variation_labels(1);
expect_label(count($requests) === 2, 'Automatic sync should respect gateway settings');
if (in_array('--payload', $argv, true)) {
    echo json_encode(array('create'=>$fields,'repair'=>$requests[1][2]));
} else {
    echo "WooCommerce variation checks passed\n";
}
