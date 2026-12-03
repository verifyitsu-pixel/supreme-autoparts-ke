<?php
/**
 * Pesapal rejects address lines containing characters outside its allowed set
 * (alphanumerics, dashes, underscores, dots, colons, @) with
 * "INVALID INPUT 02". Clean billing address lines before SubmitOrderRequest
 * so a real customer address can never block the payment step.
 * Spaces are kept; disallowed characters become spaces so words stay readable.
 */
if (!function_exists('sa_pesapal_sanitize_address_line')) {
    function sa_pesapal_sanitize_address_line($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        // Transliterate accented letters where possible, then drop remaining non-ASCII.
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if (is_string($converted) && $converted !== '') {
                $value = $converted;
            }
        }
        $value = preg_replace('/[^A-Za-z0-9 \-_.:@]/', ' ', $value);
        $value = preg_replace('/\s+/', ' ', $value);
        return trim($value);
    }
}
