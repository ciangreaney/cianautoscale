<?php
// Load WordPress
require_once( dirname( __FILE__ ) . '/../../../wp-load.php' );

// Check if WooCommerce is active
if (!class_exists('WooCommerce')) {
    die('WooCommerce must be active to run this script');
}

// Create sample products first
function create_sample_products() {
    $products_data = array(
        array(
            'name' => 'Luxury Wool Blanket',
            'regular_price' => '79.99',
            'description' => 'Experience ultimate comfort with our Luxury Wool Blanket. Made from premium wool, this blanket offers exceptional warmth and softness.',
            'sku' => 'LWB001',
            'category' => 'Wool Blankets'
        ),
        array(
            'name' => 'Fleece Throw Blanket',
            'regular_price' => '49.99',
            'description' => 'Our Fleece Throw Blanket combines affordability with comfort. Super soft and easy to care for.',
            'sku' => 'FTB002',
            'category' => 'Fleece Blankets'
        ),
        array(
            'name' => 'Cotton Blanket Set',
            'regular_price' => '89.99',
            'description' => 'Set of three beautifully crafted blankets in different sizes. Made from 100% organic cotton.',
            'sku' => 'CBS003',
            'category' => 'Cotton Blankets'
        ),
        array(
            'name' => 'Weighted Blanket',
            'regular_price' => '129.99',
            'description' => 'Our Weighted Blanket provides therapeutic comfort for better sleep. Available in 15 lbs weight.',
            'sku' => 'WB004',
            'category' => 'Specialty Blankets'
        ),
        array(
            'name' => 'Merino Wool Blanket',
            'regular_price' => '149.99',
            'description' => 'Premium Merino wool blanket offering exceptional softness and temperature regulation.',
            'sku' => 'MWB005',
            'category' => 'Wool Blankets'
        )
    );

    foreach ($products_data as $product_data) {
        // Check if product already exists by SKU
        $existing_product_id = wc_get_product_id_by_sku($product_data['sku']);
        
        if (!$existing_product_id) {
            $product = new WC_Product_Simple();
            $product->set_name($product_data['name']);
            $product->set_regular_price($product_data['regular_price']);
            $product->set_description($product_data['description']);
            $product->set_sku($product_data['sku']);
            $product->set_status('publish');
            $product->set_catalog_visibility('visible');
            $product->set_stock_status('instock');
            $product->set_manage_stock(true);
            $product->set_stock_quantity(50);
            
            // Save the product
            $product_id = $product->save();
            
            // Set the product category
            $term = get_term_by('name', $product_data['category'], 'product_cat');
            if (!$term) {
                $term = wp_insert_term($product_data['category'], 'product_cat');
                if (!is_wp_error($term)) {
                    wp_set_object_terms($product_id, $term['term_id'], 'product_cat');
                }
            } else {
                wp_set_object_terms($product_id, $term->term_id, 'product_cat');
            }
            
            echo "Created product: " . $product_data['name'] . " (ID: $product_id)<br>";
        } else {
            echo "Product " . $product_data['name'] . " already exists<br>";
        }
    }
}

// Create products first
echo "<h2>Creating Products:</h2>";
create_sample_products();

// Then create orders
echo "<h2>Creating Orders:</h2>";

// Create sample orders
function create_sample_orders() {
    $orders_data = array(
        // Order 1
        array(
            'first_name' => 'John',
            'last_name' => 'Smith',
            'email' => 'john.smith@example.com',
            'phone' => '555-0123',
            'address_1' => '123 Main St',
            'city' => 'Dublin',
            'postcode' => 'D01 AB12',
            'country' => 'IE',
            'date' => '2024-03-15 10:30:45',
            'items' => array(
                array('product_id' => 2001, 'quantity' => 2)
            ),
            'total' => 159.98,
            'status' => 'completed'
        ),
        // Order 2
        array(
            'first_name' => 'Mary',
            'last_name' => 'Murphy',
            'email' => 'mary.murphy@example.com',
            'phone' => '555-0124',
            'address_1' => '45 High Street',
            'city' => 'Cork',
            'postcode' => 'T12 XY45',
            'country' => 'IE',
            'date' => '2024-03-14 15:20:30',
            'items' => array(
                array('product_id' => 2002, 'quantity' => 1)
            ),
            'total' => 49.99,
            'status' => 'completed'
        ),
        // Order 3
        array(
            'first_name' => 'Sarah',
            'last_name' => 'O\'Brien',
            'email' => 'sarah.obrien@example.com',
            'phone' => '555-0125',
            'address_1' => '78 Church Lane',
            'city' => 'Galway',
            'postcode' => 'H91 CD34',
            'country' => 'IE',
            'date' => '2024-03-13 09:15:20',
            'items' => array(
                array('product_id' => 2003, 'quantity' => 3)
            ),
            'total' => 269.97,
            'status' => 'processing'
        ),
        // Order 4
        array(
            'first_name' => 'Michael',
            'last_name' => 'Walsh',
            'email' => 'michael.walsh@example.com',
            'phone' => '555-0126',
            'address_1' => '92 River View',
            'city' => 'Limerick',
            'postcode' => 'V94 EF56',
            'country' => 'IE',
            'date' => '2024-03-12 14:45:10',
            'items' => array(
                array('product_id' => 2004, 'quantity' => 1),
                array('product_id' => 2005, 'quantity' => 1)
            ),
            'total' => 279.98,
            'status' => 'completed'
        ),
        // Order 5
        array(
            'first_name' => 'Emma',
            'last_name' => 'Kelly',
            'email' => 'emma.kelly@example.com',
            'phone' => '555-0127',
            'address_1' => '15 Sea Road',
            'city' => 'Sligo',
            'postcode' => 'F91 GH78',
            'country' => 'IE',
            'date' => '2024-03-11 11:30:00',
            'items' => array(
                array('product_id' => 2001, 'quantity' => 1),
                array('product_id' => 2002, 'quantity' => 2)
            ),
            'total' => 179.97,
            'status' => 'completed'
        ),
        // Order 6
        array(
            'first_name' => 'David',
            'last_name' => 'Ryan',
            'email' => 'david.ryan@example.com',
            'phone' => '555-0128',
            'address_1' => '34 Castle Street',
            'city' => 'Waterford',
            'postcode' => 'X91 IJ90',
            'country' => 'IE',
            'date' => '2024-03-10 16:20:15',
            'items' => array(
                array('product_id' => 2005, 'quantity' => 2)
            ),
            'total' => 299.98,
            'status' => 'processing'
        ),
        // Order 7
        array(
            'first_name' => 'Lisa',
            'last_name' => 'McCarthy',
            'email' => 'lisa.mccarthy@example.com',
            'phone' => '555-0129',
            'address_1' => '67 Park Avenue',
            'city' => 'Kilkenny',
            'postcode' => 'R95 KL12',
            'country' => 'IE',
            'date' => '2024-03-09 13:10:25',
            'items' => array(
                array('product_id' => 2003, 'quantity' => 1),
                array('product_id' => 2004, 'quantity' => 1)
            ),
            'total' => 219.98,
            'status' => 'completed'
        ),
        // Order 8
        array(
            'first_name' => 'James',
            'last_name' => 'O\'Connor',
            'email' => 'james.oconnor@example.com',
            'phone' => '555-0130',
            'address_1' => '123 Hill View',
            'city' => 'Wexford',
            'postcode' => 'Y35 MN34',
            'country' => 'IE',
            'date' => '2024-03-08 09:45:30',
            'items' => array(
                array('product_id' => 2002, 'quantity' => 3),
                array('product_id' => 2001, 'quantity' => 1)
            ),
            'total' => 229.96,
            'status' => 'on-hold'
        ),
        // Order 9
        array(
            'first_name' => 'Amy',
            'last_name' => 'Byrne',
            'email' => 'amy.byrne@example.com',
            'phone' => '555-0131',
            'address_1' => '89 Garden Avenue',
            'city' => 'Drogheda',
            'postcode' => 'D91 OP78',
            'country' => 'IE',
            'date' => '2024-03-07 17:40:50',
            'items' => array(
                array('product_id' => 2002, 'quantity' => 3)
            ),
            'total' => 149.97,
            'status' => 'processing'
        ),
        // Order 10
        array(
            'first_name' => 'Peter',
            'last_name' => 'Doyle',
            'email' => 'peter.doyle@example.com',
            'phone' => '555-0132',
            'address_1' => '55 Beach Road',
            'city' => 'Bray',
            'postcode' => 'A98 QR90',
            'country' => 'IE',
            'date' => '2024-03-06 12:25:40',
            'items' => array(
                array('product_id' => 2001, 'quantity' => 1),
                array('product_id' => 2003, 'quantity' => 1),
                array('product_id' => 2005, 'quantity' => 1)
            ),
            'total' => 319.97,
            'status' => 'completed'
        )
    );

    foreach ($orders_data as $order_data) {
        // Create the order
        $order = wc_create_order();

        // Set billing information
        $order->set_billing_first_name($order_data['first_name']);
        $order->set_billing_last_name($order_data['last_name']);
        $order->set_billing_email($order_data['email']);
        $order->set_billing_phone($order_data['phone']);
        $order->set_billing_address_1($order_data['address_1']);
        $order->set_billing_city($order_data['city']);
        $order->set_billing_postcode($order_data['postcode']);
        $order->set_billing_country($order_data['country']);

        // Set shipping information (same as billing in this case)
        $order->set_shipping_first_name($order_data['first_name']);
        $order->set_shipping_last_name($order_data['last_name']);
        $order->set_shipping_address_1($order_data['address_1']);
        $order->set_shipping_city($order_data['city']);
        $order->set_shipping_postcode($order_data['postcode']);
        $order->set_shipping_country($order_data['country']);

        // Set order date
        $order->set_date_created($order_data['date']);

        // Add products to order
        foreach ($order_data['items'] as $item) {
            $product = wc_get_product($item['product_id']);
            if ($product) {
                $order->add_product($product, $item['quantity']);
            }
        }

        // Set payment gateway
        $order->set_payment_method('cod');
        $order->set_payment_method_title('Cash on Delivery');

        // Set order status
        $order->set_status($order_data['status']);

        // Calculate and save
        $order->calculate_totals();
        $order->save();

        echo "Created order #" . $order->get_id() . " - Status: " . $order_data['status'] . "<br>";
    }
}

// Run the function
create_sample_orders();

echo "<br>All sample data created successfully!";

// Clear all caches
echo "<h2>Clearing caches:</h2>";
wc_delete_product_transients();
wc_delete_shop_order_transients();
delete_transient('wc_products_onsale');
wp_cache_flush();
echo "Caches cleared successfully!"; 