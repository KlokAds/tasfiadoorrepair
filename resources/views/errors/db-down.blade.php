@include('errors.brand', [
    'code' => 503,
    'title' => 'Very busy for a moment',
    'message' => 'Too many people are opening the website right now. This page will load again by itself in a few seconds. If it is urgent, please call or WhatsApp us.',
    'search' => false,
    'retry' => true,
    'refresh' => 20,
])
