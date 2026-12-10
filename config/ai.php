<?php

// Ye file ai ki Laravel configuration ke liye hai.

return [
    'timeout_ms' => (int) env('AI_REQUEST_TIMEOUT_MS', 30000),
    'context_message_limit' => (int) env('AI_CONTEXT_MESSAGE_LIMIT', 20),
    'max_output_tokens' => (int) env('AI_MAX_OUTPUT_TOKENS', 1024),
];
