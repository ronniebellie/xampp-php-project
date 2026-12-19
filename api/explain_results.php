<?php
/**
 * Personalized AI explanations are disabled.
 * Reject before reading the request body, opening a session, or contacting a provider.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
http_response_code(410);
echo json_encode([
    'error' => 'Personalized AI explanations are unavailable. Calculator takeaways remain on the page.',
]);
exit;
