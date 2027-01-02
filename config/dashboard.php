<?php

// October's own visit log keeps every visitor's IP address and sets a five-year cookie. Off: we don't
// use it, and /privacy says what we keep (docs/privacy.md). Plugin::boot drops the old cookie.
return [
    'internal_traffic_statistics' => [
        'enabled' => false,
    ],
];
