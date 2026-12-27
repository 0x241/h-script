<?php

// Retired availability checks. Keep the dispatcher route valid for older clients,
// with the same empty response for every request and no membership lookup.
header('Cache-Control: no-store');
http_response_code(204);
