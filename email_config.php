<?php
/**
 * ============================================================================
 * email_config.php — Centralized SMTP & Email Configuration (Enterprise)
 * ============================================================================
 * All email-related settings in one place. Environment variables take
 * precedence over the defaults below for production deployments.
 *
 * SECURITY NOTES:
 *   - SMTP credentials should ONLY exist in this file or env vars
 *   - Never hardcode SMTP_PASS in other PHP files
 *   - Use getenv() for production deployments
 *   - All subject/body content is sanitized before queue insertion
 *
 * Usage:
 *   require_once __DIR__ . '/email_config.php';
 *   // Constants SMTP_HOST, SMTP_PORT, etc. are now available.
 * ============================================================================
 */

// Prevent double-definition if multiple scripts include this file
if (!defined('EMAIL_CONFIG_LOADED')) {
    define('EMAIL_CONFIG_LOADED', true);

    // ── SMTP Server ──────────────────────────────────────────────────────────
    define('SMTP_HOST',       getenv('SMTP_HOST')       ?: 'smtp.gmail.com');
    define('SMTP_PORT',       (int)(getenv('SMTP_PORT')  ?: 587));
    define('SMTP_ENCRYPTION', getenv('SMTP_ENCRYPTION')  ?: 'tls');   // 'tls' or 'ssl'
    define('SMTP_AUTH',       true);

    // ── Credentials ──────────────────────────────────────────────────────────
    // For Gmail: generate an App Password at https://myaccount.google.com/apppasswords
    // IMPORTANT: Set SMTP_PASS via environment variable for production.
    //   Windows:  setx SMTP_PASS "your-app-password"
    //   Linux:    export SMTP_PASS="your-app-password"
    define('SMTP_USER',       getenv('SMTP_USER')       ?: 'tsu.scholarship.noreply@gmail.com');
    define('SMTP_PASS',       getenv('SMTP_PASS')       ?: '');

    // ── Sender Identity ──────────────────────────────────────────────────────
    define('SMTP_FROM',       getenv('SMTP_FROM')       ?: 'tsu.scholarship.noreply@gmail.com');
    define('SMTP_FROM_NAME',  getenv('SMTP_FROM_NAME')  ?: 'TSU Scholarship System');

    // ── Queue Settings ───────────────────────────────────────────────────────
    define('EMAIL_MAX_RETRIES',  3);       // Max send attempts before marking failed
    define('EMAIL_BATCH_SIZE',   20);      // Emails processed per cron run
    define('EMAIL_RATE_LIMIT',   100);     // Max emails per minute (Gmail limit ~100/min)

    // ── Retry Backoff (seconds) ──────────────────────────────────────────────
    define('EMAIL_RETRY_DELAY_1', 0);      // Attempt 1: immediate
    define('EMAIL_RETRY_DELAY_2', 300);    // Attempt 2: 5 minutes
    define('EMAIL_RETRY_DELAY_3', 900);    // Attempt 3: 15 minutes

    // ── Template Settings ────────────────────────────────────────────────────
    define('EMAIL_TEMPLATE_DIR', __DIR__ . '/email_templates');

    // ── Logging ──────────────────────────────────────────────────────────────
    define('EMAIL_LOG_FILE',     __DIR__ . '/logs/cron_email.log');

    // ── Security ─────────────────────────────────────────────────────────────
    // Prevent email header injection in subject lines
    define('EMAIL_SANITIZE_HEADERS', true);
}
