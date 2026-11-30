<?php

if (!class_exists('XmlExportWooCommerceOrder')) {
    class XmlExportWooCommerceOrder
    {
        public static $is_active = true;

        public static $order_sections = array();
        public static $order_items_per_line = false;
        public static $orders_data = null;
        public static $exportQuery = null;

        private $init_fields = array(
            array(
                'name' => 'Order ID',
                'type' => 'woo_order',
                'options' => 'order',
                'label' => 'ID'
            ),
            array(
                'name' => 'Order Key',
                'type' => 'woo_order',
                'options' => 'order',
                'label' => '_order_key'
            ),
            array(
                'name' => 'Title',
                'type' => 'woo_order',
                'options' => 'order',
                'label' => 'post_title'
            )
        );

        private $order_core_fields = array();

        public function __construct()
        {
            $this->order_core_fields = array('_prices_include_tax', '_customer_ip_address', '_customer_user_agent', '_created_via', '_order_version', '_payment_method', '_cart_discount_tax', '_order_shipping_tax', '_recorded_sales', '_order_stock_reduced', '_recorded_coupon_usage_counts', '_transaction_id');

            if (!class_exists('WooCommerce')
                or (XmlExportEngine::$exportOptions['export_type'] == 'specific' and !in_array('shop_order', XmlExportEngine::$post_types))
                or (XmlExportEngine::$exportOptions['export_type'] == 'advanced' and strpos(XmlExportEngine::$exportOptions['wp_query'], 'shop_order') === false)) {
                self::$is_active = false;
                return;
            }

            self::$is_active = true;

            if (empty(PMXE_Plugin::$session)) // if cron execution
            {
                $id = isset($_GET['export_id']) ? absint(wp_unslash($_GET['export_id'])) : 0;
                $export = new PMXE_Export_Record();
                $export->getById($id);
                if (!$export->isEmpty() and $export->options['export_to'] == 'csv') {
                    $this->init_additional_data();
                }
            } else {
                $this->init_additional_data();
            }

            add_filter("wp_all_export_available_sections", array(&$this, "filter_available_sections"), 10, 1);
            add_filter("wp_all_export_csv_rows", array(&$this, "filter_csv_rows"), 10, 2);
            add_filter("wp_all_export_init_fields", array(&$this, "filter_init_fields"), 10, 1);

            self::$order_sections = $this->available_sections();

        }

        // [FILTERS]

        /**
         *
         * Filter Init Fields
         *
         */
        public function filter_init_fields($init_fields)
        {
            return $this->init_fields;
        }

        /**
         *
         * Filter Sections in Available Data
         *
         */
        public function filter_available_sections($sections)
        {
            return array();
        }

        // [\FILTERS]

        public function init(& $existing_meta_keys = array())
        {

            if (!self::$is_active) return;

            if (!empty($existing_meta_keys)) {
                foreach (self::$order_sections as $slug => $section) :
                    if (isset($section['meta']) && is_array($section['meta'])) {
                        foreach ($section['meta'] as $cur_meta_key => $cur_meta_label) {
                            foreach ($existing_meta_keys as $key => $record_meta_key) {
                                if ($record_meta_key == $cur_meta_key) {
                                    unset($existing_meta_keys[$key]);
                                    break;
                                }
                            }
                        }
                    }

                endforeach;

                foreach ($this->order_core_fields as $core_field):

                    foreach ($existing_meta_keys as $key => $record_meta_key) {
                        if ($record_meta_key == $core_field) {
                            unset($existing_meta_keys[$key]);
                            break;
                        }
                    }

                endforeach;

                foreach ($existing_meta_keys as $key => $record_meta_key) {
                    self::$order_sections['cf']['meta'][$record_meta_key] = array(
                        'name' => $record_meta_key,
                        'label' => $record_meta_key,
                        'options' => '',
                        'type' => 'cf'
                    );
                }
            }

            global $wpdb;
            $table_prefix = $wpdb->prefix;

            $product_data = $this->available_order_default_product_data();

            $meta_keys = $wpdb->get_results("SELECT DISTINCT {$table_prefix}woocommerce_order_itemmeta.meta_key FROM {$table_prefix}woocommerce_order_itemmeta");
            if (!empty($meta_keys)) {
                foreach ($meta_keys as $meta_key) {
                    if (strpos($meta_key->meta_key, "pa_") !== 0 and empty(self::$order_sections['cf']['meta'][$meta_key->meta_key]) and empty($product_data[$meta_key->meta_key]))
                        self::$order_sections['other']['meta'][$meta_key->meta_key] = $this->fix_titles(array(
                            'name' => $meta_key->meta_key,
                            'label' => $meta_key->meta_key,
                            'options' => 'items',
                            'type' => 'woo_order'
                        ));
                }
            }

            foreach ($this->order_core_fields as $core_field):

                self::$order_sections['other']['meta'][$core_field] = $this->fix_titles(array(
                    'name' => $core_field,
                    'label' => $core_field,
                    'options' => '',
                    'type' => 'cf'
                ));

            endforeach;
        }

        /**
         *
         * Helper method to fix fields title
         *
         */
        protected function fix_titles($field)
        {
            if (is_array($field)) {
                $field['name'] = $this->fix_title($field['name']);
            } else {
                $field = $this->fix_title($field);
            }
            return $field;
        }

        /**
         *
         * Helper method to fix single title
         *
         */
        protected function fix_title($title)
        {
            $uc_title = ucwords(trim(str_replace("_", " ", $title)));

            return stripos($uc_title, "width") === false ? str_ireplace(array('id', 'url', 'sku'), array('ID', 'URL', 'SKU'), $uc_title) : $uc_title;
        }

        public function init_additional_data()
        {

            if (!self::$is_active || empty(XmlExportEngine::$exportQuery)) return;

            global $wpdb;

            $table_prefix = $wpdb->prefix;

            if($this->isHPOSEnabled()) {
                $query = XmlExportEngine::$exportQuery->getQuery();
                $query = preg_replace("%(SQL_CALC_FOUND_ROWS|LIMIT.*)%", "", $query);
                $in_orders = str_replace("SELECT * FROM ", "SELECT {$wpdb->prefix}wc_orders.id FROM ", $query);

            } else {
                $in_orders = preg_replace("%(SQL_CALC_FOUND_ROWS|LIMIT.*)%", "", XmlExportEngine::$exportQuery->request);
                $in_orders = str_replace("{$table_prefix}posts.*", "{$table_prefix}posts.ID", $in_orders);
            }

            if (!empty($in_orders)) {

                if (empty(self::$orders_data['line_items_max_count'])) {
                    self::$orders_data['line_items_max_count'] = $wpdb->get_var($wpdb->prepare("SELECT max(cnt) as line_items_count FROM ( 
                    SELECT order_id, COUNT(*) as cnt FROM {$table_prefix}woocommerce_order_items 
                        WHERE {$table_prefix}woocommerce_order_items.order_item_type = %s AND {$table_prefix}woocommerce_order_items.order_id IN (" . $in_orders . ") GROUP BY order_id) AS T3", 'line_item'));
                }

                if (empty(self::$orders_data['variations'])) {
                    self::$orders_data['variations'] = $wpdb->get_results($wpdb->prepare("SELECT meta_key FROM {$table_prefix}woocommerce_order_itemmeta 
                        WHERE {$table_prefix}woocommerce_order_itemmeta.meta_key LIKE %s AND {$table_prefix}woocommerce_order_itemmeta.order_item_id IN (
                            SELECT {$table_prefix}woocommerce_order_items.order_item_id FROM {$table_prefix}woocommerce_order_items 
                            WHERE {$table_prefix}woocommerce_order_items.order_item_type = %s AND {$table_prefix}woocommerce_order_items.order_id IN (" . $in_orders . ") ) GROUP BY meta_key", 'pa_%', 'line_item'));
                }

                if (!empty(PMXE_Plugin::$session)) {
                    PMXE_Plugin::$session->set('orders_data', self::$orders_data);
                    PMXE_Plugin::$session->save_data();
                }
            }
        }

        // Used only while constructing compatibility headers for existing free templates.
        private $acfs = array();

        protected function prepare_export_data($record, $options, $elId, $preview)
        {
            if ($this->isHPOSEnabled()) {
                $orderId = $record->order_id ?? $record->id ?? $record->ID;
                !isset($record->id) && $record->id = $record->ID;
            } else {
                $orderId = $record->ID;
            }
            // Keep the empty section slots of saved free exports.
            $data = array('items' => array(), 'taxes' => array(), 'shipping' => array(), 'coupons' => array(), 'surcharge' => array());
            if (!empty($options['cc_value'][$elId]) && in_array($options['cc_options'][$elId], array('order', 'customer'))) {
                $fieldSnipped = (!empty($options['cc_php'][$elId]) and !empty($options['cc_code'][$elId])) ? $options['cc_code'][$elId] : false;
                $data = array_replace($data, $this->prepare_order_customer_data($record, $options, $elId, $orderId, wc_get_order($orderId), $fieldSnipped));
            }
            return $data;
        }

        protected function prepare_order_customer_data($record, $options, $elId, $orderId, $internalOrder, $fieldSnipped, $paid = false)
        {
            $data = array();


                    if($this->isHPOSEnabled()) {
                        $elName = $options['cc_value'][$elId];
                        if($elName === 'ID') {
                            $elName = 'id';
                        }
                    } else {
                        $elName = $options['cc_value'][$elId];
                    }

                    if($this->isHPOSEnabled()) {
                        $metaName = 'get'. $options['cc_value'][$elId];

                        if($metaName === 'get_order_currency') {
                            $metaName = 'get_currency';
                        }

                        if($metaName === 'get_order_total') {
                            $metaName = 'get_total';
                        }

                        if(method_exists('WC_Order', $metaName)) {
                            $data[$options['cc_name'][$elId]] = (!$paid || strpos($options['cc_value'][$elId], "_") === 0) ? $internalOrder->$metaName() : $record->{$elName};
                        } else {

                            if($elName === 'post_date') {
                                $elName = 'date_created_gmt';
                            }
                            else if($elName === 'post_status') {
                                $elName = 'status';
                            } else if($elName === 'post_excerpt') {
                                $elName = 'customer_note';
                            }
                            if($elName != 'post_title') {
                                $data[$options['cc_name'][$elId]] = (strpos($options['cc_value'][$elId], "_") === 0) ? $internalOrder->get_meta($options['cc_value'][$elId]) : $record->{$elName};
                            } else {
                                $data[$options['cc_name'][$elId]] = $this->get_hpos_order_title($internalOrder);
                            }
                        }
                    } else {
                        $data[$options['cc_name'][$elId]] = (strpos($options['cc_value'][$elId], "_") === 0) ? get_post_meta($orderId, $options['cc_value'][$elId], true) : $record->{$options['cc_value'][$elId]};
                    }
                    switch ($options['cc_value'][$elId]) {
                        case 'ID':
                            if ($this->isHPOSEnabled()) {
                                $data[$options['cc_name'][$elId]] = $record->order_id ?? $record->id;
                            } else {
                                $data[$options['cc_name'][$elId]] = $record->ID;
                            }
                            break;
                        case 'post_title':
                            $data[$options['cc_name'][$elId]] = str_replace("&ndash;", '-', $data[$options['cc_name'][$elId]]);
                            break;
                        case 'post_date':
                            if ($this->isHPOSEnabled()) {
                                $data[$options['cc_name'][$elId]] = prepare_date_field_value($options['cc_settings'][$elId], strtotime($internalOrder->get_date_created()), "Y-m-d H:i:s");

                            } else {
                                $data[$options['cc_name'][$elId]] = prepare_date_field_value($options['cc_settings'][$elId], get_post_time('U', true, $orderId), "Y-m-d H:i:s");
                            }
                            break;
                        case '_completed_date':
                            if($this->isHPOSEnabled()) {
                                $_completed_date = $internalOrder->get_date_completed();
                                $_completed_date_unix = empty($_completed_date) ? '' : strtotime($_completed_date);
                                $data[$options['cc_name'][$elId]] = empty($_completed_date_unix) ? '' : prepare_date_field_value($options['cc_settings'][$elId], $_completed_date_unix, "Y-m-d H:i:s");
                            } else {
                                $_completed_date = get_post_meta($orderId, '_completed_date', true);
                                $_completed_date_unix = empty($_completed_date) ? '' : strtotime($_completed_date);
                                $data[$options['cc_name'][$elId]] = empty($_completed_date_unix) ? '' : prepare_date_field_value($options['cc_settings'][$elId], $_completed_date_unix, "Y-m-d H:i:s", $paid);
                            }
                            break;
                        case '_date_paid':
                            $_paid_date = $internalOrder->get_date_paid();
                            $_paid_date_unix = empty($_paid_date) ? '' : strtotime($_paid_date);

                            $data[$options['cc_name'][$elId]] = empty($_paid_date_unix) ? '' : prepare_date_field_value($options['cc_settings'][$elId], $_paid_date_unix, "Y-m-d H:i:s");

                            break;
                        case '_customer_user_email':
                            if($this->isHPOSEnabled()) {
                                $customer_user_id = $internalOrder->get_customer_id();
                                $user = $customer_user_id ? get_user_by('id', $customer_user_id) : false;
                                $data[$options['cc_name'][$elId]] = ($user && $user->user_email) ? $user->user_email : $internalOrder->get_billing_email();
                            } else {
                                $customer_user_id = get_post_meta($orderId, '_customer_user', true);
                                if ($customer_user_id) {
                                    $user = get_user_by('id', $customer_user_id);
                                    if ($user) {
                                        $data[$options['cc_name'][$elId]] = $user->user_email;
                                    }
                                }
                                if (empty($data[$options['cc_name'][$elId]])) $data[$options['cc_name'][$elId]] = get_post_meta($orderId, '_billing_email', true);
                            }
                            break;

                        case '_customer_user':
                            if($this->isHPOSEnabled()) {
                                $data[$options['cc_name'][$elId]] = $internalOrder->get_customer_id();
                            } else {
                                $customer_user_id = get_post_meta($orderId, '_customer_user', true);
                            }

                            if (empty($data[$options['cc_name'][$elId]])) $data[$options['cc_name'][$elId]] = $this->isHPOSEnabled() ? $internalOrder->get_billing_email() : get_post_meta($orderId, '_billing_email', true);

                            break;
                    }

                        $data[$options['cc_name'][$elId]] = pmxe_filter($data[$options['cc_name'][$elId]], $fieldSnipped);

            return $data;
        }




        public function export_csv(&$article, &$titles, $record, $options, $elId, $preview)
        {
            if (!self::$is_active) return;
            foreach ($this->prepare_export_data($record, $options, $elId, $preview) as $key => $data) {
                if (!in_array($key, array('items', 'taxes', 'shipping', 'coupons', 'surcharge', 'refunds'))) wp_all_export_write_article($article, $key, $data);
            }
        }

        public function filter_csv_rows($articles, $options)
        {
            return $articles;
        }

        // Compatibility headers for saved free exports, including their empty paid columns.
        public function get_element_header(&$headers, $options, $element_key)
        {
            $value = $options['cc_value'][$element_key];
            $name = $options['cc_name'][$element_key];
            $add = function($header) use (&$headers) { if (!in_array($header, $headers)) $headers[] = $header; };
            // Saved free templates can include these empty columns.
            if (in_array($value, array('tax_order_item_name', 'tax_rate', 'tax_amount'))) {
                $add(str_replace(' (per tax)', '', $name));
                if ($value === 'tax_rate') $add('Rate Name');
                return;
            }
            if ($value === 'discount_amount' || $value === 'fee_line_total') {
                $add(str_replace($value === 'discount_amount' ? '(per coupon)' : ' (per surcharge)', '', $name));
                $add($value === 'discount_amount' ? 'Coupon Code' : 'Fee Name');
                return;
            }
            $per_row = $options['order_item_per_row'] || $options['xml_template_type'] === 'custom';
            $count = empty(self::$orders_data['line_items_max_count']) ? 0 : self::$orders_data['line_items_max_count'];
            if ($value === '__product_variation') {
                if ($count && !empty(self::$orders_data['variations'])) {
                    for ($n = 1; $n <= ($per_row ? 1 : $count); $n++) {
                        foreach (self::$orders_data['variations'] as $variation) {
                            $add($name . ($per_row ? '' : ' #' . $n) . ' (' . sanitize_title(str_replace('pa_', '', $variation->meta_key)) . ')');
                        }
                    }
                }
                return;
            }
            if ($options['cc_options'][$element_key] === 'items' || strpos($options['cc_label'][$element_key], 'item_data__') !== false) {
                $element_headers = array();
                if ($options['cc_options'][$element_key] === 'items') {
                    $element_headers[] = $name;
                } elseif ($options['cc_type'][$element_key] === 'woo') {
                    XmlExportEngine::$woo_export->get_element_header($element_headers, $options, $element_key);
                } elseif ($options['cc_type'][$element_key] !== 'acf') {
                    $element_headers[] = !empty($name) ? $name : 'untitled_' . $element_key;
                }
                foreach ($element_headers as $header) {
                    for ($n = 1; $n <= ($per_row ? 1 : $count); $n++) $add($header . ($per_row ? '' : ' #' . $n));
                }
                return;
            }
            if (!in_array($name, $headers)) {
                $headers[] = $name;
            } else {
                $i = 0;
                do { $header = $name . '_' . md5($i++); } while (in_array($header, $headers));
                $headers[] = $header;
            }
        }



        public function export_xml(& $xmlWriter, $record, $options, $elId, $preview)
        {

            if (!self::$is_active) return;

            if($this->isHPOSEnabled()) {
                $orderId = $record->order_id ?? $record->id;
            } else {
                $orderId = $record->ID;
            }

            $data_to_export = $this->prepare_export_data($record, $options, $elId, $preview);

            foreach ($data_to_export as $key => $data) {
                if (in_array($key, array('items', 'taxes', 'shipping', 'coupons', 'surcharge', 'refunds'))) continue;


                    $element_name_ns = '';
                    $element_name = str_replace("-", "_", preg_replace('/[^a-z0-9:_]/i', '', $key));
                    if (strpos($element_name, ":") !== false) {
                        $element_name_parts = explode(":", $element_name);
                        $element_name_ns = (empty($element_name_parts[0])) ? '' : $element_name_parts[0];
                        $element_name = (empty($element_name_parts[1])) ? 'untitled_' . $elId : $element_name_parts[1];
                    }

                    $xmlWriter = apply_filters('wp_all_export_add_before_element', $xmlWriter, $element_name, XmlExportEngine::$exportID, $orderId);

                    $xmlWriter->beginElement($element_name_ns, $element_name, null);
                    !is_null($data) && $xmlWriter->writeData($data, $element_name);
                    $xmlWriter->closeElement();

                    $xmlWriter = apply_filters('wp_all_export_add_after_element', $xmlWriter, $element_name, XmlExportEngine::$exportID, $orderId);

            }
        }

        public static function prepare_child_exports($export, $is_cron = false)
        {
            $queue_exports = array();

            $exportList = new PMXE_Export_List();

            global $wpdb;

            $table_prefix = $wpdb->prefix;
            $pmxe_prefix = PMXE_Plugin::getInstance()->getTablePrefix();

            $in_orders = $wpdb->prepare("SELECT DISTINCT post_id FROM {$pmxe_prefix}posts WHERE export_id = %d AND iteration = %d", $export->id, $export->iteration - 1);

            foreach ($exportList->getBy('parent_id', $export->id)->convertRecords() as $child_export) {

                $whereClause = "";

                switch ($child_export->export_post_type) {
                    case 'product':

                        if ($export->options['order_include_poducts']) {
                            $queue_exports[] = $child_export->id;

                            if (!$export->options['order_include_all_poducts']) {

                                $in_products = $wpdb->prepare("SELECT order_item_meta.meta_value as product_id FROM {$table_prefix}posts as posts INNER JOIN {$pmxe_prefix}posts AS order_export ON posts.ID = post_id INNER JOIN {$table_prefix}woocommerce_order_items AS order_items ON posts.ID = order_id INNER JOIN {$table_prefix}woocommerce_order_itemmeta AS order_item_meta ON order_items.order_item_id = order_item_meta.order_item_id WHERE order_export.export_id = %d AND order_export.iteration = %d AND order_items.order_item_type = 'line_item' AND order_item_meta.meta_key = '_product_id' GROUP BY product_id", $export->id, $export->iteration - 1);

                                $whereClause = " AND ({$table_prefix}posts.ID IN (" . $in_products . ") OR {$table_prefix}posts.post_parent IN (" . $in_products . "))";

                            }
                        }

                        break;

                    case 'shop_coupon':

                        if ($export->options['order_include_coupons']) {
                            $queue_exports[] = $child_export->id;

                            if (!$export->options['order_include_all_coupons']) {
                                $whereClause = " AND {$table_prefix}posts.post_title IN (" . $wpdb->prepare("SELECT order_item_name FROM {$table_prefix}woocommerce_order_items 
                        WHERE {$table_prefix}woocommerce_order_items.order_item_type = %s AND {$table_prefix}woocommerce_order_items.order_id IN (" . $in_orders . ") GROUP BY order_item_name", 'coupon') . ")";
                            }
                        }

                        break;

                    case 'shop_customer':

                        if ($export->options['order_include_customers']) {
                            $queue_exports[] = $child_export->id;

                            if (!$export->options['order_include_all_customers']) {
                                $whereClause = " AND {$table_prefix}users.ID IN (" . $wpdb->prepare("SELECT meta_value FROM {$table_prefix}postmeta WHERE meta_key = %s AND post_id IN (" . $in_orders . ") GROUP BY meta_value", "_customer_user") . ")";
                            }
                        }

                        break;

                    default:
                        # code...
                        break;
                }
                $child_export_options = $child_export->options;
                $child_export_options['whereclause'] = $whereClause;
                $child_export->set(array(
                    'triggered' => $is_cron ? 1 : 0,
                    'processing' => 0,
                    'exported' => 0,
                    'executing' => $is_cron ? 0 : 1,
                    'canceled' => 0,
                    'options' => $child_export_options
                ))->save();
            }
            return $queue_exports;
        }

        public function get_fields_options(&$fields, $field_keys = array())
        {

            if (!self::$is_active) return;

            foreach (self::$order_sections as $slug => $section) :
                if (!empty($section['meta'])):
                    foreach ($section['meta'] as $cur_meta_key => $field) {

                        $field_key = (is_array($field)) ? $field['name'] : $field;

                        if (!in_array($field_key, $field_keys)) continue;

                        $fields['ids'][] = 1;
                        $fields['cc_label'][] = (is_array($field)) ? $field['label'] : $cur_meta_key;
                        $fields['cc_php'][] = '';
                        $fields['cc_code'][] = '';
                        $fields['cc_sql'][] = '';
                        $fields['cc_options'][] = (is_array($field)) ? $field['options'] : $slug;
                        $fields['cc_type'][] = (is_array($field)) ? $field['type'] : 'woo_order';
                        $fields['cc_value'][] = (is_array($field)) ? $field['label'] : $cur_meta_key;
                        $fields['cc_name'][] = $field_key;
                        $fields['cc_settings'][] = '';
                    }

                endif;
                if (!empty($section['additional'])) {
                    foreach ($section['additional'] as $sub_slug => $sub_section) {
                        if(isset($sub_section['meta']) && is_array($sub_section['meta'])) {
                            foreach ($sub_section['meta'] as $field) {

                                $field_key = (is_array($field)) ? $field['name'] : $field;

                                if (!in_array($field_key, $field_keys)) continue;

                                $fields['ids'][] = 1;
                                $fields['cc_label'][] = 'item_data__' . ((is_array($field)) ? $field['label'] : $field);
                                $fields['cc_php'][] = '';
                                $fields['cc_code'][] = '';
                                $fields['cc_sql'][] = '';
                                $fields['cc_options'][] = 'item_data';
                                $fields['cc_type'][] = (is_array($field)) ? $field['type'] : $sub_slug;
                                $fields['cc_value'][] = 'item_data__' . ((is_array($field)) ? $field['label'] : $field);
                                $fields['cc_name'][] = $field_key;
                                $fields['cc_settings'][] = '';
                            }
                        }
                    }
                }
            endforeach;

        }

        public function render(& $i)
        {
            if (!self::$is_active) return;

            foreach (self::$order_sections as $slug => $section) :
                if ($slug === 'addons') {
                    foreach (XmlExportEngine::get_addons() as $addon) do_action("pmxe_render_{$addon}_addon", $i);
                } else if (!empty($section['meta']) or !empty($section['additional'])):
                    ?>
                    <p class="wpae-available-fields-group"><?php echo esc_html($section['title']); ?><span
                                class="wpae-expander">+</span></p>
                    <?php if (class_exists('Pmwe\\Pro\\Orders\\OrderSections') || ($slug != 'items' && $slug != 'taxes' && $slug != 'fees' && $slug != 'notes' && $slug != 'refunds')) { ?>
                    <div class="wpae-custom-field">
                        <ul>
                            <?php if (!empty($section['meta'])): ?>
                                <li>
                                    <div class="default_column" rel="">
                                        <label class="wpallexport-element-label"><?php echo esc_html__("All", "wp_all_export_plugin") . ' ' . esc_html($section['title']) . ' ' . esc_html__("Data", "wp_all_export_plugin"); ?></label>
                                        <input type="hidden" name="rules[]" value="pmxe_<?php echo esc_attr($slug); ?>"/>
                                    </div>
                                </li>
                                <?php
                                foreach ($section['meta'] as $cur_meta_key => $field) {
                                    $is_auto_field = ( isset( $field['auto'] ) && ! empty( $field['auto'] ) || ( XmlExportEngine::$is_auto_generate_enabled && ( isset( $this->post['export_type'] ) && 'specific' != $this->post['export_type'] ) ) );
                                    ?>
                                    <li class="pmxe_<?php echo esc_attr($slug); ?>  <?php if ($is_auto_field) echo 'wp_all_export_auto_generate'; ?>">
                                        <div class="custom_column" rel="<?php echo esc_attr($i + 1); ?>">
                                            <label class="wpallexport-xml-element"><?php echo esc_attr((is_array($field)) ? $field['name'] : $field); ?></label>
                                            <input type="hidden" name="ids[]" value="1"/>
                                            <input type="hidden" name="cc_label[]"
                                                   value="<?php echo esc_attr((is_array($field)) ? $field['label'] : $cur_meta_key); ?>"/>
                                            <input type="hidden" name="cc_php[]" value=""/>
                                            <input type="hidden" name="cc_code[]" value=""/>
                                            <input type="hidden" name="cc_sql[]" value=""/>
                                            <input type="hidden" name="cc_options[]"
                                                   value="<?php echo esc_attr((is_array($field)) ? $field['options'] : $slug); ?>"/>
                                            <input type="hidden" name="cc_type[]"
                                                   value="<?php echo esc_attr((is_array($field)) ? $field['type'] : 'woo_order'); ?>"/>
                                            <input type="hidden" name="cc_value[]"
                                                   value="<?php echo esc_attr((is_array($field)) ? $field['label'] : $cur_meta_key); ?>"/>
                                            <input type="hidden" name="cc_name[]"
                                                   value="<?php echo esc_attr((is_array($field)) ? $field['name'] : $field); ?>"/>
                                            <input type="hidden" name="cc_settings[]" value=""/>
                                            <input type="hidden" name="cc_combine_multiple_fields[]"
                                                   value="<?php echo esc_attr((is_array($field) && isset($field['cc_combine_multiple_fields'])) ? $field['cc_combine_multiple_fields'] : ''); ?>"/>
                                            <input type="hidden" name="cc_combine_multiple_fields_value[]"
                                                   value="<?php echo esc_attr((is_array($field) && isset($field['cc_combine_multiple_fields_value'])) ? $field['cc_combine_multiple_fields_value'] : ''); ?>"/>

                                        </div>
                                    </li>
                                    <?php
                                    $i++;
                                }
                            endif;

                            if (!empty($section['additional'])) {
                                foreach ($section['additional'] as $sub_slug => $sub_section) {
                                    ?>
                                    <li class="available_sub_section">
                                        <p class="wpae-available-fields-group"><?php echo esc_html($sub_section['title']); ?><span
                                                    class="wpae-expander">+</span></p>
                                        <div class="wpae-custom-field">
                                            <ul>
                                                <li>
                                                    <div class="default_column" rel="">
                                                        <label class="wpallexport-element-label"><?php echo esc_html("All" . ' ' . $sub_section['title']); ?></label>
                                                        <input type="hidden" name="rules[]"
                                                               value="<?php echo esc_attr("pmxe_" . $slug . "_" . $sub_slug); ?>"/>
                                                    </div>
                                                </li>
                                                <?php
                                                foreach ($sub_section['meta'] as $field) {
                                                    ?>
                                                    <li class="<?php echo esc_attr("pmxe_" . $slug); ?>_<?php echo esc_html($sub_slug); ?>">
                                                        <div class="custom_column" rel="<?php echo($i + 1); ?>">
                                                            <label class="wpallexport-xml-element"><?php echo esc_html((is_array($field)) ? $field['name'] : $field); ?></label>
                                                            <input type="hidden" name="ids[]" value="1"/>
                                                            <input type="hidden" name="cc_label[]"
                                                                   value="<?php echo esc_attr("item_data__" . (is_array($field)) ? $field['label'] : $field); ?>"/>
                                                            <input type="hidden" name="cc_php[]" value=""/>
                                                            <input type="hidden" name="cc_code[]" value=""/>
                                                            <input type="hidden" name="cc_sql[]" value=""/>
                                                            <input type="hidden" name="cc_options[]" value="item_data"/>
                                                            <input type="hidden" name="cc_type[]"
                                                                   value="<?php echo esc_attr((is_array($field)) ? $field['type'] : $sub_slug); ?>"/>
                                                            <input type="hidden" name="cc_value[]"
                                                                   value="<?php echo esc_attr("item_data__echo" . (is_array($field)) ? $field['label'] : $field); ?>"/>
                                                            <input type="hidden" name="cc_name[]"
                                                                   value="<?php echo esc_attr((is_array($field)) ? $field['name'] : $field); ?>"/>
                                                            <input type="hidden" name="cc_settings[]" value=""/>
                                                            <input type="hidden" name="cc_combine_multiple_fields[]"
                                                                   value="<?php echo esc_attr((is_array($field) && isset($field['cc_combine_multiple_fields'])) ? $field['cc_combine_multiple_fields'] : ''); ?>"/>
                                                            <input type="hidden"
                                                                   name="cc_combine_multiple_fields_value[]"
                                                                   value="<?php echo esc_attr((is_array($field) && isset($field['cc_combine_multiple_fields_value'])) ? $field['cc_combine_multiple_fields_value'] : ''); ?>"/>

                                                        </div>
                                                    </li>
                                                    <?php
                                                    $i++;
                                                }
                                                ?>
                                            </ul>
                                    </li>
                                    <?php
                                }
                            }

                            ?>
                        </ul>
                    </div>
                <?php } else {
                        echo '<div class="wpae-custom-field"><div class="wpallexport-free-edition-notice">';
                        if(PMXE_EDITION === 'free') {
                            if ($slug == 'items') {
                                ?>

                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/checkout/?edd_action=add_to_cart&download_id=5839955&discount=welcome-upgrade-169&edd_options%5Bprice_id%5D=1&utm_source=export-plugin-free&utm_medium=upgrade-notice&utm_campaign=export-order-items">
                                    Upgrade to the WooCommerce Export Package to Export Order Items</a>
                                <?php
                            } else if ($slug == 'taxes') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/checkout/?edd_action=add_to_cart&download_id=5839955&discount=welcome-upgrade-169&edd_options%5Bprice_id%5D=1&utm_source=export-plugin-free&utm_medium=upgrade-notice&utm_campaign=export-order-taxes-shipping">
                                    Upgrade to the WooCommerce Export Package to Export Taxes &amp; Shipping</a>
                                <?php
                            } else if ($slug == 'fees') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/checkout/?edd_action=add_to_cart&download_id=5839955&discount=welcome-upgrade-169&edd_options%5Bprice_id%5D=1&utm_source=export-plugin-free&utm_medium=upgrade-notice&utm_campaign=export-order-fees-discounts">
                                    Upgrade to the WooCommerce Export Package to Export Fees &amp; Discounts</a>
                                <?php
                            } else if ($slug == 'notes') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/checkout/?edd_action=add_to_cart&download_id=5839955&discount=welcome-upgrade-169&edd_options%5Bprice_id%5D=1&utm_source=export-plugin-free&utm_medium=upgrade-notice&utm_campaign=export-order-notes">
                                    Upgrade to the WooCommerce Export Package to Export Order Notes</a>
                                <?php
                            } else if ($slug == 'refunds') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/checkout/?edd_action=add_to_cart&download_id=5839955&discount=welcome-upgrade-169&edd_options%5Bprice_id%5D=1&utm_source=export-plugin-free&utm_medium=upgrade-notice&utm_campaign=export-order-refunds">
                                    Upgrade to the WooCommerce Export Package to Export Order Refunds</a>
                                <?php
                            }
                        } else {
                            if ($slug == 'items') {
                                ?>

                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/portal/downloads">
                                    Purchase the WooCommerce Export Add-On Pro to Export Order Items</a>
                                <?php
                            } else if ($slug == 'taxes') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/portal/downloads">
                                    Purchase the WooCommerce Export Add-On Pro to Export Taxes &amp; Shipping</a>
                                <?php
                            } else if ($slug == 'fees') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/portal/downloads">
                                    Purchase the WooCommerce Export Add-On Pro to Export Fees &amp; Discounts</a>
                                <?php
                            } else if ($slug == 'notes') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/portal/downloads">
                                    Purchase the WooCommerce Export Add-On Pro to Export Order Notes</a>
                                <?php
                            } else if ($slug == 'refunds') {
                                ?>
                                <a class="upgrade_link" target="_blank"
                                   href="https://www.wpallimport.com/portal/downloads">
                                    Purchase the WooCommerce Export Add-On Pro to Export Order Refunds</a>
                                <?php
                            }
                        }

                        echo '</div></div>';
                }
                    ?>
                    <?php
                endif;
            endforeach;
        }

        public function render_new_field()
        {

            if (!self::$is_active) return;

            if (!class_exists('Pmwe\\Pro\\Orders\\OrderSections')) {
            unset(self::$order_sections['items']);
            unset(self::$order_sections['taxes']);
            unset(self::$order_sections['fees']);
            unset(self::$order_sections['notes']);
            unset(self::$order_sections['refunds']);
            }
            ?>
            <select class="wp-all-export-chosen-select" name="column_value_type" style="width:350px;">
                <?php
                foreach (self::$order_sections as $slug => $section) :
                    if (!isset($section['title'])) continue;
                    ?>
                    <optgroup label="<?php echo esc_attr($section['title']); ?>">
                        <?php
                        foreach ($section['meta'] as $cur_meta_key => $field) {
                            $field_label = is_array($field) ? $field['label'] : $cur_meta_key;
                            $field_type = is_array($field) ? $field['type'] : 'woo_order';
                            $field_name = is_array($field) ? $field['name'] : $field;
                            $field_options = is_array($field) ? $field['options'] : $slug;
                            ?>
                            <option
                                    value="<?php echo esc_attr($field_type); ?>"
                                    label="<?php echo esc_attr($field_label); ?>"
                                    options="<?php echo esc_attr($field_options); ?>"><?php echo esc_html($field_name); ?></option>
                            <?php
                        }
                        ?>
                    </optgroup>
                    <?php
                    if (!empty($section['additional'])) {
                        foreach ($section['additional'] as $sub_slug => $sub_section) {
                            ?>
                            <optgroup label="<?php echo esc_attr($sub_section['title']); ?>">

                                <?php foreach ($sub_section['meta'] as $field): ?>

                                    <?php
                                    $field_label = 'item_data__' . (is_array($field) ? $field['label'] : $field);
                                    $field_type = is_array($field) ? $field['type'] : $sub_slug;
                                    $field_name = is_array($field) ? $field['name'] : $field;
                                    $field_options = 'item_data';
                                    ?>
                                    <option
                                            value="<?php echo esc_attr($field_type); ?>"
                                            label="<?php echo esc_attr($field_label); ?>"
                                            options="<?php echo esc_attr($field_options); ?>"><?php echo esc_html($field_name); ?></option>

                                <?php endforeach; ?>

                            </optgroup>
                            <?php
                        }
                    }

                endforeach;

                if (XmlExportEngine::get_addons_service()->isAcfAddonActive() && (!class_exists('Pmwe\\Pro\\Orders\\OrderSections') || !apply_filters('wp_all_export_disable_acf', false))) {
                    // Render Available ACF
                    XmlExportEngine::$acf_export->render_new_field();
                }
                ?>

                <optgroup label="Advanced">
                    <option value="sql" label="sql"><?php _e("SQL Query", "wp_all_export_plugin"); ?></option>
                </optgroup>

            </select>
            <?php
        }

        public function render_filters()
        {

            if (!self::$is_active) return;
            $exclude = array('__product_variation', 'post_type', '__line_item_id', '__line_item_title', '_line_tax', '_line_tax_data', '_wc_rating_count', '_wc_review_count', '_default_attributes', '_product_attributes');
            foreach (self::$order_sections as $slug => $section) :
                ?>
                <optgroup label="<?php echo esc_attr($section['title']); ?>">
                    <?php
                    foreach ($section['meta'] as $cur_meta_key => $field) {
                        $field_label = is_array($field) ? $field['label'] : $cur_meta_key;
                        $field_type = is_array($field) ? $field['type'] : 'woo_order';
                        $field_name = is_array($field) ? $field['name'] : $field;
                        $field_options = is_array($field) ? $field['options'] : $slug;

                        switch ($field_options) {
                            case 'order':
                            case 'customer':
                                if (strpos($field_label, '_') === 0):
                                    ?>
                                    <option value="<?php echo esc_attr('cf_' . $field_label); ?>"><?php echo esc_html($field_name); ?></option>
                                    <?php
                                else:
                                    ?>
                                    <option value="<?php echo esc_attr($field_label); ?>"><?php echo esc_html($field_name); ?></option>
                                    <?php
                                endif;
                                break;

                            case 'refunds':
                                break;
                            default:
                                switch ($field_type) {
                                    case 'cf':
                                        ?>
                                        <option value="<?php echo esc_attr('cf_' . $field_label); ?>"><?php echo esc_html($field_name); ?></option>
                                        <?php
                                        break;
                                    case 'cats':
                                    case 'attr':
                                        ?>
                                        <option value="<?php echo esc_attr('tx_' . $field_label); ?>"><?php echo esc_html($field_name); ?></option>
                                        <?php
                                        break;
                                    default:
                                        ?>
                                        <option value="<?php echo esc_attr($field_label); ?>"><?php echo esc_html($field_name); ?></option>
                                        <?php
                                        break;
                                }
                                break;
                        }
                    }
                    ?>
                </optgroup>
                <?php

            endforeach;

        }

        public function available_sections()
        {

            if (class_exists('Pmwe\\Pro\\Orders\\OrderSections')) {
                return $this->paid_sections();
            }

            $sections = array(
                'order' => array(
                    'title' => __('Order', 'wp_all_export_plugin'),
                    'meta' => $this->available_order_data()
                ),
                'customer' => array(
                    'title' => __('Customer', 'wp_all_export_plugin'),
                    'meta' => $this->available_customer_data()
                ),
                'items' => array(
                    'title' => __('Items', 'wp_all_export_plugin'),
                    'meta' => $this->available_order_default_product_data(),
                    'additional' => $this->available_order_items_data()
                ),
                'taxes' => array(
                    'title' => __('Taxes & Shipping', 'wp_all_export_plugin'),
                    'meta' => $this->available_order_data()
                ),
                'fees' => array(
                    'title' => __('Fees & Discounts', 'wp_all_export_plugin'),
                    'meta' => $this->available_order_fees_data()
                ),
                'notes' => array(
                    'title' => __('Notes', 'wp_all_export_plugin'),
                    'meta' => array(
                        'comment_content' => __('Note Content', 'wp_all_export_plugin'),
                        'comment_date' => __('Note Date', 'wp_all_export_plugin'),
                        'visibility' => __('Note Visibility', 'wp_all_export_plugin'),
                        'comment_author' => __('Note User Name', 'wp_all_export_plugin'),
                        'comment_author_email' => __('Note User Email', 'wp_all_export_plugin')
                    )
                ),
                'refunds' => array(
                    'title' => __('Refunds', 'wp_all_export_plugin'),
                    'meta' => array(
                        '_refund_total' => __('Refund Total', 'wp_all_export_plugin'),
                        'refund_id' => __('Refund ID', 'wp_all_export_plugin'),
                        'refund_amount' => __('Refund Amounts', 'wp_all_export_plugin'),
                        'refund_reason' => __('Refund Reason', 'wp_all_export_plugin'),
                        'refund_date' => __('Refund Date', 'wp_all_export_plugin'),
                        'refund_author_email' => __('Refund Author Email', 'wp_all_export_plugin')
                    )
                ),
                'cf' => array(
                    'title' => __('Custom Fields', 'wp_all_export_plugin'),
                    'meta' => array()
                ),
                'other' => array(
                    'title' => __('Other', 'wp_all_export_plugin'),
                    'meta' => array()
                )
            );

            return apply_filters('wp_all_export_available_order_sections_filter', $sections);

        }

        /*
         * Define the keys for orders informations to export
         */
        public function available_order_data()
        {
            $data = array(
                'ID' => __('Order ID', 'wp_all_export_plugin'),
                '_order_key' => __('Order Key', 'wp_all_export_plugin'),
                'post_date' => __('Order Date', 'wp_all_export_plugin'),
                '_completed_date' => __('Completed Date', 'wp_all_export_plugin'),
                'post_title' => __('Title', 'wp_all_export_plugin'),
                'post_status' => __('Order Status', 'wp_all_export_plugin'),
                '_order_currency' => __('Order Currency', 'wp_all_export_plugin'),
                '_payment_method_title' => __('Payment Method Title', 'wp_all_export_plugin'),
                '_order_total' => __('Order Total', 'wp_all_export_plugin')
            );

            if (class_exists('Pmwe\\Pro\\Orders\\OrderSections')) $data = \Pmwe\Pro\Orders\OrderSections::order_fields($data);
            return apply_filters('wp_all_export_available_order_data_filter', $data);
        }

        /*
         * Define the keys for general product informations to export
         */
        public function available_order_default_product_data()
        {
            $data = ['ID' => 'id'];
            return $data;
        }

        public function available_order_items_data()
        {

            $data = ['ID' => 'id'];
            return $data;
        }

        public function available_order_fees_data()
        {

            $data = ['ID' => 'id'];
            return $data;
        }

        public function available_customer_data()
        {

            $main_fields = array(
                '_customer_user' => __('Customer User ID', 'wp_all_export_plugin'),
                'post_excerpt' => __('Customer Note', 'wp_all_export_plugin')
            );

            $data = array_merge($main_fields, $this->available_billing_information_data(), $this->available_shipping_information_data());

            return apply_filters('wp_all_export_available_user_data_filter', $data);

        }

        public function available_billing_information_data()
        {

            $keys = array(
                '_billing_first_name', '_billing_last_name', '_billing_company',
                '_billing_address_1', '_billing_address_2', '_billing_city',
                '_billing_postcode', '_billing_country', '_billing_state',
                '_billing_email', '_customer_user_email', '_billing_phone'
            );

            $data = $this->generate_friendly_titles($keys, 'billing');

            return apply_filters('wp_all_export_available_billing_information_data_filter', $data);

        }

        public function available_shipping_information_data()
        {

            $keys = array(
                '_shipping_first_name', '_shipping_last_name', '_shipping_company',
                '_shipping_address_1', '_shipping_address_2', '_shipping_city',
                '_shipping_postcode', '_shipping_country', '_shipping_state'
            );

            $data = $this->generate_friendly_titles($keys, 'shipping');

            return apply_filters('wp_all_export_available_shipping_information_data_filter', $data);

        }

        public function generate_friendly_titles($keys, $keyword = '')
        {
            $data = array();
            foreach ($keys as $key) {

                $key1 = $this->fix_titles(str_replace('_', ' ', $key));
                $key2 = '';

                if (strpos($key1, $keyword) !== false) {
                    $key1 = str_replace($keyword, '', $key1);
                    $key2 = ' (' . __($keyword, 'wp_all_export_plugin') . ')';
                }

                $data[$key] = __(trim($key1), 'wp_all_export_plugin') . $key2;

                if ('_billing_email' == $key) $data[$key] = __('Billing Email Address', 'wp_all_export_plugin');
                if ('_customer_user_email' == $key) $data[$key] = __('Customer Account Email Address', 'wp_all_export_plugin');

            }
            return $data;
        }

        public static function prepare_import_template($exportOptions, &$templateOptions, $element_name, $ID)
        {
            if (class_exists('Pmwe\\Pro\\Orders\\OrderSections')) {
                return \Pmwe\Pro\Orders\OrderSections::prepare_import_template($exportOptions, $templateOptions, $element_name, $ID);
            }
            return self::prepare_free_import_template($exportOptions, $templateOptions, $element_name, $ID);
        }

        public static function prepare_free_import_template($exportOptions, &$templateOptions, $element_name, $ID)
        {

            if (!self::$is_active) return;

            $options = $exportOptions;

            $element_type = $options['cc_value'][$ID];

            $is_xml_template = $options['export_to'] == 'xml';

            $implode_delimiter = XmlExportEngine::$implode;

            $billing_keys = array(
                '_billing_first_name', '_billing_last_name', '_billing_company',
                '_billing_address_1', '_billing_address_2', '_billing_city',
                '_billing_postcode', '_billing_country', '_billing_state',
                '_billing_email', '_billing_phone'
            );

            $shipping_keys = array(
                '_shipping_first_name', '_shipping_last_name', '_shipping_company',
                '_shipping_address_1', '_shipping_address_2', '_shipping_city',
                '_shipping_postcode', '_shipping_country', '_shipping_state'
            );

            switch ($element_type) {
                case 'ID':
                    $templateOptions['unique_key'] = '{' . $element_name . '[1]}';
                    $templateOptions['tmp_unique_key'] = '{' . $element_name . '[1]}';
                    break;

                case 'post_title':
                    $templateOptions['title'] = '{' . $element_name . '[1]}';
                    $templateOptions['is_update_title'] = 1;
                    break;

                case 'post_status':
                    $templateOptions['is_update_status'] = 1;
                    $templateOptions['pmwi_order']['status'] = 'xpath';
                    $templateOptions['pmwi_order']['status_xpath'] = '{' . $element_name . '[1]}';
                    break;

                case 'post_date':
                    $templateOptions['is_update_dates'] = 1;
                    $templateOptions['pmwi_order']['date'] = '{' . $element_name . '[1]}';
                    break;

                case '_customer_user_email':
                    $templateOptions['pmwi_order']['billing_source_match_by'] = 'email';
                    $templateOptions['pmwi_order']['billing_source_email'] = '{' . $element_name . '[1]}';
                    $templateOptions['pmwi_order']['is_update_billing_details'] = 1;
                    $templateOptions['pmwi_order']['is_update_shipping_details'] = 1;
                    //$templateOptions['pmwi_order']['guest' . $element_type] = '{'. $element_name .'[1]}';
                    break;

                case 'post_excerpt':
                    $templateOptions['is_update_excerpt'] = 1;
                    $templateOptions['pmwi_order']['customer_provided_note'] = '{' . $element_name . '[1]}';
                    break;

                case '_transaction_id':
                    $templateOptions['pmwi_order']['transaction_id'] = '{' . $element_name . '[1]}';
                    break;

                case '_payment_method':
                    $templateOptions['pmwi_order']['payment_method'] = 'xpath';
                    $templateOptions['pmwi_order']['payment_method_xpath'] = '{' . $element_name . '[1]}';
                    $templateOptions['pmwi_order']['is_update_payment'] = 1;
                    break;

                // Order Total
                case '_order_total':
                    $templateOptions['pmwi_order']['order_total_logic'] = 'manually';
                    $templateOptions['pmwi_order']['order_total_xpath'] = '{' . $element_name . '[1]}';
                    break;
                default:
                    if (in_array($element_type, $billing_keys)) {
                        $templateOptions['pmwi_order']['guest' . $element_type] = '{' . $element_name . '[1]}';
                    }
                    if (in_array($element_type, $shipping_keys)) {
                        $templateOptions['pmwi_order'][ltrim($element_type, '_')] = '{' . $element_name . '[1]}';
                    }
                    break;
            }

        }

        /**
         * __get function.
         *
         * @access public
         * @param mixed $key
         * @return mixed
         */
        public function __get($key)
        {
            return $this->get($key);
        }

        /**
         * Get a session variable
         *
         * @param string $key
         * @param  mixed $default used if the session variable isn't set
         * @return mixed value of session variable
         */
        public function get($key, $default = null)
        {
            return isset($this->{$key}) ? $this->{$key} : $default;
        }

        protected function get_hpos_order_title($order)
        {
            if (!$order) {
                return '';
            }

            $orderId = $order->get_id();
            if ('shop_order' === get_post_type($orderId)) {
                $title = get_post_field('post_title', $orderId);
                if (is_string($title) && '' !== $title) {
                    return $title;
                }
            }

            $created = $order->get_date_created();
            if (!$created) {
                return '';
            }

            return 'Order &ndash; ' . gmdate('M d, Y @ h:i A', $created->getTimestamp());
        }

        /**
         * @return mixed
         */
        public function isHPOSEnabled()
        {
            return class_exists('Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        }

    }
}
