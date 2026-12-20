<?php
defined('ABSPATH') || exit;

/** Preserve Woo attribute order, including values WooCommerce also puts in the variation title. */
function tuma_pos_variation_attributes($variation) {
    $attributes = array();
    foreach ($variation->get_attributes() as $key => $value) {
        if ((string) $value === '') {
            continue; // Any value.
        }
        $key = preg_replace('/^attribute_/', '', $key);
        if (taxonomy_exists($key)) {
            $term = get_term_by('slug', $value, $key);
            if ($term && !is_wp_error($term) && (string) $term->name !== '') {
                $value = $term->name;
            }
        }
        $name = trim(wp_strip_all_tags(wc_attribute_label($key, $variation)));
        $value = trim(wp_strip_all_tags(html_entity_decode(rawurldecode((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($value !== '') {
            $attributes[] = array('name' => $name !== '' ? $name : $key, 'value' => $value);
        }
    }
    return $attributes;
}

function tuma_pos_label_fields($variation) {
    $attributes = tuma_pos_variation_attributes($variation);
    $details = array();
    foreach ($attributes as $attribute) {
        $details[] = $attribute['name'] . ': ' . $attribute['value'];
    }
    return array('variation_attributes' => $attributes, 'variation_details' => implode(', ', $details));
}

function tuma_pos_variant_sku($variation) {
    // The storefront SKU inherits the parent SKU when the child has none.
    $sku = trim((string) $variation->get_sku('edit'));
    return $sku !== '' ? $sku : tuma_generated_sku($variation->get_id());
}

/** Repair only linked children. No prices, stock, active flags, or full catalog replacement. */
function tuma_repair_variant_labels($product, $token, $child_ids = null) {
    $result = array('synced' => 0, 'skipped' => 0, 'errors' => array());
    $product_id = $product->get_meta('_tuma_product_id');
    $rows = array();
    foreach ($child_ids ?? $product->get_children() as $child_id) {
        $child = wc_get_product($child_id);
        $variant_id = $child ? $child->get_meta('_tuma_variant_id') : null;
        $attributes = $child ? tuma_pos_variation_attributes($child) : array();
        if (!$product_id || !$variant_id || !$attributes) {
            $result['skipped']++;
            continue;
        }
        $rows[] = array('id' => (string) $variant_id, 'sku' => tuma_pos_variant_sku($child), 'variation_attributes' => $attributes);
    }
    foreach (array_chunk($rows, 500) as $batch) {
        $response = tuma_pos_api_request('https://api.tuma.co.ke/products/' . rawurlencode($product_id),
            $token, array('variant_labels' => $batch), 'PUT');
        $count = $response['body']['data']['labels_synced'] ?? null;
        if (!$response['success'] || $count !== count($batch)) {
            $result['errors'][] = $product->get_name() . ' (#' . $product->get_id() . '): ' .
                ($response['success'] ? 'Label repair is unavailable on the current API.' : wp_strip_all_tags((string) $response['message']));
            continue;
        }
        $result['synced'] += $count;
    }
    return $result;
}

// WooCommerce clears get_changes() on save. Collect the changed IDs before the
// admin saves them, then send one labels-only batch after all children are saved.
add_action('woocommerce_admin_process_variation_object', 'tuma_track_variation_label_edit');
function tuma_track_variation_label_edit($variation) {
    if (!isset($variation->get_changes()['attributes']) || !$variation->get_meta('_tuma_variant_id')) {
        return;
    }
    $parent_id = $variation->get_parent_id();
    $GLOBALS['tuma_edited_variation_labels'][$parent_id][$variation->get_id()] = true;
}

add_action('woocommerce_ajax_save_product_variations', 'tuma_send_edited_variation_labels', 30);
function tuma_send_edited_variation_labels($parent_id) {
    $changes = $GLOBALS['tuma_edited_variation_labels'][$parent_id] ?? array();
    unset($GLOBALS['tuma_edited_variation_labels'][$parent_id]);
    if (!$changes) {
        return;
    }
    $settings = get_option('woocommerce_tuma_payments_settings', array());
    if (($settings['enable_pos_sync'] ?? 'no') !== 'yes' || ($settings['enable_website_product_sync'] ?? 'yes') !== 'yes') {
        return;
    }
    $parent = wc_get_product($parent_id);
    if (!$parent || !$parent->is_type('variable') || $parent->get_status() !== 'publish' || !$parent->get_meta('_tuma_product_id')) {
        return;
    }
    $token = tuma_get_api_token();
    if (!$token || tuma_repair_variant_labels($parent, $token, array_keys($changes))['errors']) {
        error_log('Tuma variation label update failed for product ' . $parent_id . '. Retry with Repair POS variation labels.');
    }
}

add_action('wp_ajax_tuma_repair_labels', 'tuma_handle_label_repair');
function tuma_handle_label_repair() {
    check_ajax_referer('tuma_repair_labels', 'nonce');
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(array('message' => 'Permission denied'), 403);
    }
    $token = tuma_get_api_token();
    if (!$token) {
        wp_send_json_error(array('message' => 'Tuma authentication failed.'));
    }
    $page = max(1, absint($_POST['page'] ?? 1));
    $products = wc_get_products(array(
        'status' => array('publish', 'private', 'draft'), 'type' => 'variable',
        'limit' => 5, 'page' => $page, 'orderby' => 'ID', 'order' => 'ASC',
    ));
    $result = array('synced' => 0, 'skipped' => 0, 'errors' => array(), 'more' => count($products) === 5);
    foreach ($products as $product) {
        $repair = tuma_repair_variant_labels($product, $token);
        $result['synced'] += $repair['synced'];
        $result['skipped'] += $repair['skipped'];
        $result['errors'] = array_merge($result['errors'], $repair['errors']);
    }
    wp_send_json_success($result);
}
