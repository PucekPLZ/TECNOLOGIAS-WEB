<?php

/*
|--------------------------------------------------------------------------
| Shop settings used by the checkout (change them here, nowhere else)
|--------------------------------------------------------------------------
*/

// Delivery methods. Prices are in cents.
// free_over_cents: the method is free when goods (after discount) reach it.
const SHIPPING_METHODS = [
    'standard' => [
        'name' => 'Standard delivery',
        'description' => 'Delivery to your address',
        'price_cents' => 495,
        'free_over_cents' => 6000,
        'needs_address' => true
    ],
    'express' => [
        'name' => 'Express delivery',
        'description' => 'Faster delivery to your address',
        'price_cents' => 995,
        'free_over_cents' => null,
        'needs_address' => true
    ],
    'pickup' => [
        'name' => 'Store pickup',
        'description' => 'Collect your order in one of our stores',
        'price_cents' => 0,
        'free_over_cents' => null,
        'needs_address' => false
    ]
];

// Countries we deliver to (ISO code => name)
const SHIPPING_COUNTRIES = ['ES' => 'Spain'];

// Prices already include VAT. These rates are only used to work out the VAT
// amount stored in orders.tax_total (key = products.product_type).
// In Spain, prescription glasses and contact lenses usually have the reduced
// 4% rate, and sunglasses and accessories the general 21%. These values are
// a reasonable starting point: confirm them with the client's accountant.
const VAT_RATE_BY_PRODUCT_TYPE = [
    'eyeglasses' => 4,
    'lenses' => 4,
    'contact_lenses' => 4,
    'sunglasses' => 21,
    'accessory' => 21,
    'other' => 21
];

const VAT_RATE_DEFAULT_PERCENT = 21;     // unknown product types
const VAT_RATE_SHIPPING_PERCENT = 21;    // delivery is charged at the general rate

// An order that is not paid within this time is cancelled and its stock released
const ORDER_PAYMENT_WINDOW_MINUTES = 30;

const ORDER_NOTE_MAX_LENGTH = 500;

// Payment step. This project uses a SIMULATED payment ("demo" provider): no
// card data is ever asked for or stored. When PAYMENT_DEMO_MODE is true the
// payment form offers a "simulate a declined payment" box, to test failures.
const PAYMENT_DEMO_MODE = true;
const PAYMENT_METHODS = [
    'card' => 'Credit or debit card',
    'paypal' => 'PayPal',
    'bizum' => 'Bizum'
];
