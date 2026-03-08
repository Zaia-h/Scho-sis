<?php
/**
 * ============================================================================
 * cron.php — Asynchronous Email Queue Processor
 * ============================================================================
 * Fetches pending emails from the `email_queue` table and sends them via
 * PHPMailer (SMTP). Retries up to 3 times on failure.
 *
 * Usage (cron job — every 5 minutes):
 *   php /path/to/ScholarshipManagementSystem/cron.php
 *
 * Or via cPanel / Windows Task Scheduler:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\ScholarshipManagementSystem\cron.php
 *
 * Configuration:
 *   Set SMTP credentials via environment variables or edit the constants below.
 *
 * Dependencies:
 *   - PHPMailer (installed via Composer: composer require phpmailer/phpmailer)
 *   - Or manual include from vendor directory
 * ============================================================================
 */

// Allow CLI execution only (security measure)
if (php_sapi_name() !== 'cli' && !defined('CRON_ALLOW_WEB')) {
    http_response_code(403);
    exit('Forbidden: CLI access only.');
}

// ============================================================================
// Configuration
// ============================================================================

// SMTP settings — override via environment variables for production
define('SMTP_HOST',     getenv('SMTP_HOST')     ?: 'smtp.gmail.com');
define('SMTP_PORT',     getenv('SMTP_PORT')     ?: 587);
define('SMTP_USER',     getenv('SMTP_USER')     ?: 'tsu.scholarship.noreply@gmail.com');
define('SMTP_PASS',     getenv('SMTP_PASS')     ?: '');
define('SMTP_FROM',     getenv('SMTP_FROM')     ?: 'tsu.scholarship.noreply@gmail.com');
define('SMTP_FROM_NAME', getenv('SMTP_FROM_NAME') ?: 'TSU Scholarship System');

// Maximum retries before marking as Failed
define('MAX_RETRIES', 3);

// Batch size per cron run
define('BATCH_SIZE', 50);

// Log file
define('CRON_LOG', __DIR__ . '/logs/cron_email.log');

// ============================================================================
// Bootstrap
// ============================================================================

require_once __DIR__ . '/config.php'; // provides $conn (mysqli)

// Attempt to load PHPMailer
$phpmailerLoaded = false;
$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
    $phpmailerLoaded = class_exists('PHPMailer\\PHPMailer\\PHPMailer');
}

if (!$phpmailerLoaded) {
    // Check if PHPMailer is in a common manual location
    $manualPath = __DIR__ . '/vendor/phpmailer/phpmailer/src/PHPMailer.php';
    if (file_exists($manualPath)) {
        require_once $manualPath;
        require_once __DIR__ . '/vendor/phpmailer/phpmailer/src/SMTP.php';
        require_once __DIR__ . '/vendor/phpmailer/phpmailer/src/Exception.php';
        $phpmailerLoaded = true;
    }
}

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

// ============================================================================
// Logging Helper
// ============================================================================

function cronLog(string $message, string $level = 'INFO'): void
{
    $dir = dirname(CRON_LOG);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $ts = date('Y-m-d H:i:s');
    $line = "[$ts] [$level] $message" . PHP_EOL;
    file_put_contents(CRON_LOG, $line, FILE_APPEND | LOCK_EX);

    // Also echo for CLI visibility
    echo $line;
}

// ============================================================================
// Main Processing Loop
// ============================================================================

cronLog("=== Cron email processor started ===");

if (!$phpmailerLoaded) {
    cronLog("PHPMailer not installed. Run: composer require phpmailer/phpmailer", 'ERROR');
    cronLog("Falling back to PHP mail() function.", 'WARN');
}

if (empty(SMTP_PASS) && $phpmailerLoaded) {
    cronLog("SMTP_PASS not set. Set the SMTP_PASS environment variable.", 'WARN');
}

// Fetch pending emails
$stmt = $conn->prepare(
    "SELECT id, recipient_email, subject, body, retry_count
     FROM email_queue
     WHERE status = 'Pending' AND retry_count < ?
     ORDER BY created_at ASC
     LIMIT ?"
);
$maxRetries = MAX_RETRIES;
$batchSize  = BATCH_SIZE;
$stmt->bind_param("ii", $maxRetries, $batchSize);
$stmt->execute();
$result = $stmt->get_result();
$emails = $result->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$processed = 0;
$sent      = 0;
$failed    = 0;

foreach ($emails as $email) {
    $processed++;
    $id    = (int)$email['id'];
    $to    = $email['recipient_email'];
    $subj  = $email['subject'];
    $body  = $email['body'];
    $retry = (int)$email['retry_count'];

    cronLog("Processing email #{$id} → {$to} (retry: {$retry})");

    $sendOk = false;
    $errorMsg = '';

    try {
        if ($phpmailerLoaded && !empty(SMTP_PASS)) {
            // Send via PHPMailer SMTP
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = true;
            $mail->Username   = SMTP_USER;
            $mail->Password   = SMTP_PASS;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port       = SMTP_PORT;

            $mail->setFrom(SMTP_FROM, SMTP_FROM_NAME);
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = $subj;
            $mail->Body    = $body;
            $mail->AltBody = strip_tags($body);

            $mail->send();
            $sendOk = true;
        } else {
            // Fallback to PHP mail()
            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Content-type: text/html; charset=UTF-8\r\n";
            $headers .= "From: " . SMTP_FROM_NAME . " <" . SMTP_FROM . ">\r\n";

            $sendOk = @mail($to, $subj, $body, $headers);
            if (!$sendOk) {
                $errorMsg = 'PHP mail() returned false';
            }
        }
    } catch (PHPMailerException $e) {
        $errorMsg = 'PHPMailer: ' . $e->getMessage();
    } catch (Exception $e) {
        $errorMsg = 'Exception: ' . $e->getMessage();
    }

    if ($sendOk) {
        // Mark as Sent
        $upd = $conn->prepare(
            "UPDATE email_queue SET status = 'Sent', sent_at = NOW(), error_message = NULL WHERE id = ?"
        );
        $upd->bind_param("i", $id);
        $upd->execute();
        $upd->close();
        $sent++;
        cronLog("  ✓ Sent successfully");
    } else {
        // Increment retry
        $newRetry = $retry + 1;
        $newStatus = ($newRetry >= MAX_RETRIES) ? 'Failed' : 'Pending';

        $upd = $conn->prepare(
            "UPDATE email_queue SET status = ?, retry_count = ?, error_message = ? WHERE id = ?"
        );
        $upd->bind_param("sisi", $newStatus, $newRetry, $errorMsg, $id);
        $upd->execute();
        $upd->close();
        $failed++;
        cronLog("  ✗ Failed: {$errorMsg} (retry {$newRetry}/{$maxRetries}, status → {$newStatus})", 'ERROR');
    }
}

cronLog("=== Cron complete: processed={$processed}, sent={$sent}, failed={$failed} ===");

$conn->close();
