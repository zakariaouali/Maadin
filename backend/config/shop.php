<?php

return [
    // Stores whose products come first under "Most Popular" (the default on /products and the
    // home page). These are the platform's own stores, by store slug, comma separated.
    'featured_stores' => array_filter(array_map('trim', explode(',', env('FEATURED_STORES', 'marrakech-maadine')))),
];
