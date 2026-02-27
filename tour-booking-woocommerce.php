<?php
/**
 * Plugin Name: Tour Booking for WooCommerce
 * Description: Adds tour-focused booking controls, booking modes, room selection, and participant details to WooCommerce products.
 * Version: 0.3.0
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
        private const CART_PARTICIPANT_COUNT_KEY = 'tbw_participant_count';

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
            add_action('woocommerce_before_add_to_cart_button', [$this, 'render_participant_count_ui']);
            add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_room_selection'], 10, 3);
            add_filter('woocommerce_add_to_cart_validation', [$this, 'validate_person_capacity'], 20, 3);
            add_filter('woocommerce_add_cart_item_data', [$this, 'add_cart_item_data'], 10, 3);
            add_filter('woocommerce_get_item_data', [$this, 'render_cart_item_data'], 10, 2);
            add_action('woocommerce_before_calculate_totals', [$this, 'apply_single_room_supplement']);

            add_action('woocommerce_before_order_notes', [$this, 'render_checkout_participant_fields']);
            add_action('woocommerce_after_checkout_validation', [$this, 'validate_checkout_participant_fields'], 10, 2);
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

            if (! $product instanceof WC_Product || ! $this->is_room_selection_enabled($product->get_id())) {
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

        public function render_participant_count_ui(): void
        {
            global $product;

            if (! $product instanceof WC_Product) {
                return;
            }

            $max_persons = (int) $product->get_meta(self::META_MAX_PERSONS, true);
            if ($max_persons <= 0) {
                return;
            }

            $selected = isset($_POST[self::CART_PARTICIPANT_COUNT_KEY]) ? absint(wp_unslash($_POST[self::CART_PARTICIPANT_COUNT_KEY])) : 1;
            $selected = max(1, min($max_persons, $selected));

            echo '<div class="tbw-participant-count">';
            echo '<h4>' . esc_html__('Number of Participants', 'tbw') . '</h4>';
            printf(
                '<input type="number" name="%1$s" min="1" max="%2$d" step="1" value="%3$d" required />',
                esc_attr(self::CART_PARTICIPANT_COUNT_KEY),
                $max_persons,
                $selected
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

            $participant_count = isset($_POST[self::CART_PARTICIPANT_COUNT_KEY]) ? absint(wp_unslash($_POST[self::CART_PARTICIPANT_COUNT_KEY])) : 0;

            if ($participant_count < 1) {
                wc_add_notice(__('Please enter the number of participants for this tour.', 'tbw'), 'error');

                return false;
            }

            if ($participant_count > $max_persons) {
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

            if ($max_persons > 0) {
                $participant_count = isset($_POST[self::CART_PARTICIPANT_COUNT_KEY]) ? absint(wp_unslash($_POST[self::CART_PARTICIPANT_COUNT_KEY])) : 0;
                if ($participant_count > 0) {
                    $cart_item_data[self::CART_PARTICIPANT_COUNT_KEY] = min($participant_count, $max_persons);
                }
            }

            if (! isset($cart_item_data[self::CART_PARTICIPANT_COUNT_KEY])) {
                $cart_item_data[self::CART_PARTICIPANT_COUNT_KEY] = 1;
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

            if (isset($cart_item[self::CART_PARTICIPANT_COUNT_KEY])) {
                $item_data[] = [
                    'name' => __('Participants', 'tbw'),
                    'value' => (string) absint($cart_item[self::CART_PARTICIPANT_COUNT_KEY]),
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

                $participant_count = isset($cart_item[self::CART_PARTICIPANT_COUNT_KEY]) ? max(1, absint($cart_item[self::CART_PARTICIPANT_COUNT_KEY])) : 1;
                $base_price = (float) $product->get_price('edit');
                $product->set_price($base_price + ($supplement * $participant_count));
            }
        }

        public function render_checkout_participant_fields(WC_Checkout $checkout): void
        {
            if (! WC()->cart instanceof WC_Cart) {
                return;
            }

            echo '<div id="tbw-participant-details"><h3>' . esc_html__('Tour Participant Details', 'tbw') . '</h3>';

            foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
                $participant_count = isset($cart_item[self::CART_PARTICIPANT_COUNT_KEY]) ? absint($cart_item[self::CART_PARTICIPANT_COUNT_KEY]) : 0;
                if ($participant_count < 1) {
                    continue;
                }

                $product_name = isset($cart_item['data']) && $cart_item['data'] instanceof WC_Product ? $cart_item['data']->get_name() : __('Tour', 'tbw');
                echo '<h4>' . esc_html(sprintf(__('%s - Participants', 'tbw'), $product_name)) . '</h4>';

                for ($i = 1; $i <= $participant_count; $i++) {
                    echo '<p><strong>' . esc_html(sprintf(__('Participant %d', 'tbw'), $i)) . '</strong></p>';

                    woocommerce_form_field(
                        "tbw_participants[{$cart_item_key}][{$i}][name]",
                        [
                            'type' => 'text',
                            'class' => ['form-row-wide'],
                            'label' => sprintf(__('Participant %d Name', 'tbw'), $i),
                            'required' => true,
                        ],
                        $checkout->get_value("tbw_participants[{$cart_item_key}][{$i}][name]")
                    );

                    woocommerce_form_field(
                        "tbw_participants[{$cart_item_key}][{$i}][email]",
                        [
                            'type' => 'email',
                            'class' => ['form-row-first'],
                            'label' => sprintf(__('Participant %d Email', 'tbw'), $i),
                            'required' => true,
                        ],
                        $checkout->get_value("tbw_participants[{$cart_item_key}][{$i}][email]")
                    );

                    woocommerce_form_field(
                        "tbw_participants[{$cart_item_key}][{$i}][phone]",
                        [
                            'type' => 'text',
                            'class' => ['form-row-last'],
                            'label' => sprintf(__('Participant %d Phone', 'tbw'), $i),
                            'required' => true,
                        ],
                        $checkout->get_value("tbw_participants[{$cart_item_key}][{$i}][phone]")
                    );

                    woocommerce_form_field(
                        "tbw_participants[{$cart_item_key}][{$i}][age]",
                        [
                            'type' => 'number',
                            'class' => ['form-row-wide'],
                            'label' => sprintf(__('Participant %d Age', 'tbw'), $i),
                            'required' => true,
                            'custom_attributes' => [
                                'min' => '0',
                                'step' => '1',
                            ],
                        ],
                        $checkout->get_value("tbw_participants[{$cart_item_key}][{$i}][age]")
                    );
                }
            }

            echo '</div>';
        }

        public function validate_checkout_participant_fields(array $data, WP_Error $errors): void
        {
            if (! WC()->cart instanceof WC_Cart) {
                return;
            }

            $posted = isset($_POST['tbw_participants']) && is_array($_POST['tbw_participants']) ? wp_unslash($_POST['tbw_participants']) : [];

            foreach (WC()->cart->get_cart() as $cart_item_key => $cart_item) {
                $participant_count = isset($cart_item[self::CART_PARTICIPANT_COUNT_KEY]) ? absint($cart_item[self::CART_PARTICIPANT_COUNT_KEY]) : 0;
                if ($participant_count < 1) {
                    continue;
                }

                for ($i = 1; $i <= $participant_count; $i++) {
                    $row = isset($posted[$cart_item_key][$i]) && is_array($posted[$cart_item_key][$i]) ? $posted[$cart_item_key][$i] : [];

                    $name = isset($row['name']) ? trim((string) $row['name']) : '';
                    $email = isset($row['email']) ? trim((string) $row['email']) : '';
                    $phone = isset($row['phone']) ? trim((string) $row['phone']) : '';
                    $age = isset($row['age']) ? absint($row['age']) : 0;

                    if ('' === $name || '' === $email || '' === $phone || $age <= 0 || ! is_email($email)) {
                        $errors->add(
                            'tbw_participant_fields',
                            sprintf(__('Please complete valid details for Participant %d.', 'tbw'), $i)
                        );

                        return;
                    }
                }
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

            if (isset($values[self::CART_PARTICIPANT_COUNT_KEY])) {
                $item->add_meta_data(__('Participants', 'tbw'), (string) absint($values[self::CART_PARTICIPANT_COUNT_KEY]), true);
            }

            $posted = isset($_POST['tbw_participants']) && is_array($_POST['tbw_participants']) ? wp_unslash($_POST['tbw_participants']) : [];
            if (! isset($posted[$cart_item_key]) || ! is_array($posted[$cart_item_key])) {
                return;
            }

            foreach ($posted[$cart_item_key] as $index => $participant) {
                if (! is_array($participant)) {
                    continue;
                }

                $name = isset($participant['name']) ? sanitize_text_field($participant['name']) : '';
                $email = isset($participant['email']) ? sanitize_email($participant['email']) : '';
                $phone = isset($participant['phone']) ? sanitize_text_field($participant['phone']) : '';
                $age = isset($participant['age']) ? absint($participant['age']) : 0;

                if ('' === $name && '' === $email && '' === $phone && 0 === $age) {
                    continue;
                }

                $item->add_meta_data(
                    sprintf(__('Participant %d', 'tbw'), absint($index)),
                    sprintf('Name: %1$s | Email: %2$s | Phone: %3$s | Age: %4$d', $name, $email, $phone, $age),
                    true
                );
            }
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
