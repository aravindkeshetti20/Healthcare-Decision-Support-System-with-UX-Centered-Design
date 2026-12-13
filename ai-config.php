<?php
/**
 * AI Symptom Checker - shared configuration.
 * Update FLASK_API_URL if the Flask service runs on a different
 * host/port (e.g. behind a reverse proxy or a separate server).
 */

if (!defined('FLASK_API_URL')) {
    define('FLASK_API_URL', 'http://127.0.0.1:5000/predict');
}

if (!defined('FLASK_API_TIMEOUT_SECONDS')) {
    define('FLASK_API_TIMEOUT_SECONDS', 6);
}
