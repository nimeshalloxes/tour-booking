# Tour Booking for WooCommerce

A lightweight WordPress plugin that adds tour-booking-specific controls to WooCommerce:

- Booking modes per tour product:
  - Instant Bookable
  - Waitlist / Availability-Based
  - Inquiry / Request to Book
- Mandatory room type selection (when enabled):
  - Shared Room (included in base price)
  - Single Room (adds a fixed supplement per traveler)
- Tour schedule and capacity fields:
  - Tour Start Date
  - Tour End Date
  - Accommodate Persons (max travelers)
- Participant collection flow:
  - Select number of participants on the product page
  - Enter each participant's name, email, phone, and age during checkout
- Capacity validation on add-to-cart so bookings cannot exceed maximum travelers.
- Room type, booking mode, tour schedule, participant count, and participant details are saved in WooCommerce order data.

## Install

1. Copy this plugin into `wp-content/plugins/tour-booking-woocommerce`.
2. Activate **Tour Booking for WooCommerce** from WordPress admin.
3. Ensure WooCommerce is active.

## Configure a tour product

In **Products > Edit Product > General**:

- Set **Tour Booking Mode**.
- Enable **Room Selection** if required for the tour.
- Set **Single Room Supplement** amount.
- Set **Tour Start Date** and **Tour End Date**.
- Set **Accommodate Persons (Max)** to cap travelers.

On the product page, users must choose room type (if enabled) and the number of participants before adding to cart. At checkout, participant details are required for each traveler.
