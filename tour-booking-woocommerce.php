<?php
/**
 * Plugin Name: Tour Booking for WooCommerce
 * Description: Adds tour-focused booking controls, booking modes, and mandatory room selection to WooCommerce products.
 * Version: 0.2.0
 * Author: Codex
 * Requires Plugins: woocommerce
 */

if (! defined('ABSPATH')) {
    exit;
}

if (! class_exists('TBW_Tour_Booking_Plugin')) {
    class TBW_Tour_Booking_Plugin
    {
        private const META_ENABLE_ROOM_SELECTION = '_tbw_enable_room_selection';
        private const META_SINGLE_SUPPLEMENT = '_tbw_single_room_supplement';
        private const META_BOOKING_MODE = '_tbw_booking_mode';
        private const META_TOUR_START_DATE = '_tbw_tour_start_date';
        private const META_TOUR_END_DATE = '_tbw_tour_end_date';
        private const META_MAX_PERSONS = '_tbw_max_persons';

        private const CART_ROOM_TYPE_KEY = 'tbw_room_type';
        private const CART_BOOKING_MODE_KEY = 'tbw_booking_mode';

        public function __construct()
        {
            add_action('init', [$this, 'bootstrap']);
        }

        public function bootstrap(): void
        {
            if (! class_exists('WooCommerce')) {
                return;
            }

            add_action('woocommerce_product_options_general_product_data', [$this, 'render_product_fields']);
            add_action('woocommerce_admin_process_product_object', [$this, 'save_product_fields']);

            add_action('woocommerce_before_add_to_cart_button', [$this, 'render_room_selection_ui']);
            add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_room_selection'], 10, 3);
            add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_person_capacity'], 20, 3);
            add_filter('woocommerce_add_cart_item_data', [$this, 'add_cart_item_data'], 10, 3);
            add_filter('woocommerce_get_item_data', [$this, 'render_cart_item_data'], 10, 2);
            add_action('woocommerce_before_calculate_totals', [$this, 'apply_single_room_supplement']);

            add_action('woocommerce_checkout_create_order_line_item', [$this, 'store_order_item_meta'], 10, 4);
        }

        public function render_product_fields(): void
        {
            echo '<div class="options_group">';

            woocommerce_wp_select([
                'id' => self::META_BOOKING_MODE,
                'label' => __('Tour Booking Mode', 'tbw'),
                'description' => __('How this tour should be booked.', 'tbw'),
                'desc_tip' => true,
                'options' => [
                    'instant' => __('Instant Bookable', 'tbw'),
                    'waitlist' => __('Waitlist / Availability-Based', 'tbw'),
                    'inquiry' => __('Inquiry / Request to Book', 'tbw'),
                ],
            ]);

            woocommerce_wp_checkbox([
                'id' => self::META_ENABLE_ROOM_SELECTION,
                'label' => __('Enable Room Selection', 'tbw'),
                'description' => __('Require travelers to choose Shared Room or Single Room before checkout.', 'tbw'),
            ]);

            woocommerce_wp_text_input([
                'id' => self::META_SINGLE_SUPPLEMENT,
                'label' => __('Single Room Supplement', 'tbw'),
                'description' => __('Fixed additional amount per traveler for selecting Single Room.', 'tbw'),
                'desc_tip' => true,
                'type' => 'number',
                'custom_attributes' => [
                    'step' => '0.01',
                    'min' => '0',
                ],
            ]);

            woocommerce_wp_text_input([
                'id' => self::META_TOUR_START_DATE,
                'label' => __('Tour Start Date', 'tbw'),
                'description' => __('Start date for this tour.', 'tbw'),
                'desc_tip' => true,
                'type' => 'date',
            ]);

            woocommerce_wp_text_input([
                'id' => self::META_TOUR_END_DATE,
                'label' => __('Tour End Date', 'tbw'),
                'description' => __('End date for this tour.', 'tbw'),
                'desc_tip' => true,
                'type' => 'date',
            ]);

            woocommerce_wp_text_input([
                'id' => self::META_MAX_PERSONS,
                'label' => __('Accommodate Persons (Max)', 'tbw'),
                'description' => __('Maximum number of travelers allowed for this tour.', 'tbw'),
                'desc_tip' => true,
                'type' => 'number',
                'custom_attributes' => [
                    'step' => '1',
                    'min' => '1',
                ],
            ]);

            echo '</div>';
        }

        public function save_product_fields(WC_Product $product): void
        {
            $booking_mode = isset($_POST[self::META_BOOKING_MODE]) ? sanitize_text_field(wp_unslash($_POST[self::META_BOOKING_MODE])) : 'instant';
            $booking_mode = in_array($booking_mode, ['instant', 'waitlist', 'inquiry'], true) ? $booking_mode : 'instant';

            $enable_room_selection = isset($_POST[self::META_ENABLE_ROOM_SELECTION]) ? 'yes' : 'no';

            $supplement = isset($_POST[self::META_SINGLE_SUPPLEMENT]) ? wc_format_decimal(wp_unslash($_POST[self::META_SINGLE_SUPPLEMENT])) : '0';
            $tour_start_date = isset($_POST[self::META_TOUR_START_DATE]) ? sanitize_text_field(wp_unslash($_POST[self::META_TOUR_START_DATE])) : '';
            $tour_end_date = isset($_POST[self::META_TOUR_END_DATE]) ? sanitize_text_field(wp_unslash($_POST[self::META_TOUR_END_DATE])) : '';
            $max_persons = isset($_POST[self::META_MAX_PERSONS]) ? absint(wp_unslash($_POST[self::META_MAX_PERSONS])) : 0;

            if (! $this->is_valid_date($tour_start_date)) {
                $tour_start_date = '';
            }

            if (! $this->is_valid_date($tour_end_date)) {
                $tour_end_date = '';
            }

            if ('' !== $tour_start_date && '' !== $tour_end_date && strtotime($tour_end_date) < strtotime($tour_start_date)) {
                $tour_end_date = $tour_start_date;
            }

            $product->update_meta_data(self::META_BOOKING_MODE, $booking_mode);
            $product->update_meta_data(self::META_ENABLE_ROOM_SELECTION, $enable_room_selection);
            $product->update_meta_data(self::META_SINGLE_SUPPLEMENT, $supplement);
            $product->update_meta_data(self::META_TOUR_START_DATE, $tour_start_date);
            $product->update_meta_data(self::META_TOUR_END_DATE, $tour_end_date);
            $product->update_meta_data(self::META_MAX_PERSONS, $max_persons > 0 ? (string) $max_persons : '');
        }

        public function render_room_selection_ui(): void
        {
            global $product;

            if (! $product instanceof WC_Product) {
                return;
            }

            if (! $this->is_room_selection_enabled($product->get_id())) {
                return;
            }

            echo '<div class="tbw-room-selection">';
            echo '<h4>' . esc_html__('Room Type', 'tbw') . '</h4>';

            $field_name = self::CART_ROOM_TYPE_KEY;
            $selected = isset($_POST[$field_name]) ? sanitize_text_field(wp_unslash($_POST[$field_name])) : '';

            printf(
                '<label><input type="radio" name="%1$s" value="shared" %2$s required /> %3$s</label><br/>',
                esc_attr($field_name),
                checked('shared', $selected, false),
                esc_html__('Shared Room (included in base price)', 'tbw')
            );
            printf(
                '<label><input type="radio" name="%1$s" value="single" %2$s required /> %3$s</label>',
                esc_attr($field_name),
                checked('single', $selected, false),
                esc_html__('Single Room (supplement applies)', 'tbw')
            );

            echo '</div>';
        }

        public function validate_room_selection(bool $passed, int $product_id, int $quantity): bool
        {
            if (! $this->is_room_selection_enabled($product_id)) {
                return $passed;
            }

            $room_type = isset($_POST[self::CART_ROOM_TYPE_KEY]) ? sanitize_text_field(wp_unslash($_POST[self::CART_ROOM_TYPE_KEY])) : '';
            if (! in_array($room_type, ['shared', 'single'], true)) {
                wc_add_notice(__('Please choose a room type before adding this tour to your booking.', 'tbw'), 'error');

                return false;
            }

            return $passed;
        }

        public function add_cart_item_data(array $cart_item_data, int $product_id, int $variation_id): array
        {
            $target_product_id = $variation_id ?: $product_id;
            $product = wc_get_product($target_product_id);

            if (! $product instanceof WC_Product) {
                return $cart_item_data;
            }

            $booking_mode = (string) $product->get_meta(self::META_BOOKING_MODE, true);
            $booking_mode = in_array($booking_mode, ['instant', 'waitlist', 'inquiry'], true) ? $booking_mode : 'instant';
            $cart_item_data[self::CART_BOOKING_MODE_KEY] = $booking_mode;

            $tour_start = (string) $product->get_meta(self::META_TOUR_START_DATE, true);
            if ('' !== $tour_start) {
                $cart_item_data['tbw_tour_start_date'] = $tour_start;
            }

            $tour_end = (string) $product->get_meta(self::META_TOUR_END_DATE, true);
            if ('' !== $tour_end) {
                $cart_item_data['tbw_tour_end_date'] = $tour_end;
            }

            $max_persons = (int) $product->get_meta(self::META_MAX_PERSONS, true);
            if ($max_persons > 0) {
                $cart_item_data['tbw_max_persons'] = $max_persons;
            }

            if ($this->is_room_selection_enabled($target_product_id)) {
                $room_type = isset($_POST[self::CART_ROOM_TYPE_KEY]) ? sanitize_text_field(wp_unslash($_POST[self::CART_ROOM_TYPE_KEY])) : '';
                if (in_array($room_type, ['shared', 'single'], true)) {
                    $cart_item_data[self::CART_ROOM_TYPE_KEY] = $room_type;
                }
            }

            return $cart_item_data;
        }

        public function render_cart_item_data(array $item_data, array $cart_item): array
        {
            if (isset($cart_item[self::CART_ROOM_TYPE_KEY])) {
                $item_data[] = [
                    'name' => __('Room Type', 'tbw'),
                    'value' => $cart_item[self::CART_ROOM_TYPE_KEY] === 'single'
                        ? __('Single Room', 'tbw')
                        : __('Shared Room', 'tbw'),
                ];
            }

            if (isset($cart_item[self::CART_BOOKING_MODE_KEY])) {
                $labels = [
                    'instant' => __('Instant Bookable', 'tbw'),
                    'waitlist' => __('Waitlist / Availability-Based', 'tbw'),
                    'inquiry' => __('Inquiry / Request to Book', 'tbw'),
                ];
                $mode = $cart_item[self::CART_BOOKING_MODE_KEY];
                $item_data[] = [
                    'name' => __('Booking Mode', 'tbw'),
                    'value' => $labels[$mode] ?? $labels['instant'],
                ];
            }

            if (isset($cart_item['tbw_tour_start_date'])) {
                $item_data[] = [
                    'name' => __('Tour Start', 'tbw'),
                    'value' => $this->format_date_for_display((string) $cart_item['tbw_tour_start_date']),
                ];
            }

            if (isset($cart_item['tbw_tour_end_date'])) {
                $item_data[] = [
                    'name' => __('Tour End', 'tbw'),
                    'value' => $this->format_date_for_display((string) $cart_item['tbw_tour_end_date']),
                ];
            }

            if (isset($cart_item['tbw_max_persons'])) {
                $item_data[] = [
                    'name' => __('Accommodate Persons (Max)', 'tbw'),
                    'value' => (string) absint($cart_item['tbw_max_persons']),
                ];
            }

            return $item_data;
        }

        public function apply_single_room_supplement(WC_Cart $cart): void
        {
            if (is_admin() && ! defined('DOING_AJAX')) {
                return;
            }

            foreach ($cart->get_cart() as $cart_item) {
                if (! isset($cart_item[self::CART_ROOM_TYPE_KEY]) || 'single' !== $cart_item[self::CART_ROOM_TYPE_KEY]) {
                    continue;
                }

                if (empty($cart_item['data']) || ! $cart_item['data'] instanceof WC_Product) {
                    continue;
                }

                $product = $cart_item['data'];
                $supplement = (float) $product->get_meta(self::META_SINGLE_SUPPLEMENT, true);
                if ($supplement <= 0) {
                    continue;
                }

                $base_price = (float) $product->get_price('edit');
                $product->set_price($base_price + $supplement);
            }
        }

        public function store_order_item_meta(WC_Order_Item_Product $item, string $cart_item_key, array $values, WC_Order $order): void
        {
            if (isset($values[self::CART_ROOM_TYPE_KEY])) {
                $item->add_meta_data(
                    __('Room Type', 'tbw'),
                    'single' === $values[self::CART_ROOM_TYPE_KEY] ? __('Single Room', 'tbw') : __('Shared Room', 'tbw'),
                    true
                );
            }

            if (isset($values[self::CART_BOOKING_MODE_KEY])) {
                $labels = [
                    'instant' => __('Instant Bookable', 'tbw'),
                    'waitlist' => __('Waitlist / Availability-Based', 'tbw'),
                    'inquiry' => __('Inquiry / Request to Book', 'tbw'),
                ];
                $mode = $values[self::CART_BOOKING_MODE_KEY];
                $item->add_meta_data(__('Booking Mode', 'tbw'), $labels[$mode] ?? $labels['instant'], true);
            }

            if (isset($values['tbw_tour_start_date'])) {
                $item->add_meta_data(__('Tour Start', 'tbw'), $values['tbw_tour_start_date'], true);
            }

            if (isset($values['tbw_tour_end_date'])) {
                $item->add_meta_data(__('Tour End', 'tbw'), $values['tbw_tour_end_date'], true);
            }

            if (isset($values['tbw_max_persons'])) {
                $item->add_meta_data(__('Accommodate Persons (Max)', 'tbw'), (string) absint($values['tbw_max_persons']), true);
            }
        }

        public function validate_person_capacity(bool $passed, int $product_id, int $quantity): bool
        {
            $product = wc_get_product($product_id);
            if (! $product instanceof WC_Product) {
                return $passed;
            }

            $max_persons = (int) $product->get_meta(self::META_MAX_PERSONS, true);
            if ($max_persons <= 0) {
                return $passed;
            }

            $existing_quantity = 0;
            if (WC()->cart instanceof WC_Cart) {
                $quantities = WC()->cart->get_cart_item_quantities();
                $existing_quantity = isset($quantities[$product_id]) ? (int) $quantities[$product_id] : 0;
            }

            if (($existing_quantity + $quantity) > $max_persons) {
                wc_add_notice(
                    sprintf(
                        __('Only %d travelers can be accommodated for this tour.', 'tbw'),
                        $max_persons
                    ),
                    'error'
                );

                return false;
            }

            return $passed;
        }

        private function is_room_selection_enabled(int $product_id): bool
        {
            $product = wc_get_product($product_id);
            if (! $product instanceof WC_Product) {
                return false;
            }

            return 'yes' === $product->get_meta(self::META_ENABLE_ROOM_SELECTION, true);
        }

        private function is_valid_date(string $value): bool
        {
            if ('' === $value) {
                return false;
            }

            $date = DateTime::createFromFormat('Y-m-d', $value);

            return false !== $date && $date->format('Y-m-d') === $value;
        }

        private function format_date_for_display(string $value): string
        {
            if (! $this->is_valid_date($value)) {
                return $value;
            }

            $timestamp = strtotime($value);

            return false !== $timestamp ? wp_date(get_option('date_format'), $timestamp) : $value;
        }
    }

    new TBW_Tour_Booking_Plugin();
}
