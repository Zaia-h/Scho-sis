<?php
/**
 * ============================================================================
 * cron_email_processor.php — Enterprise Asynchronous Email Queue Processor
 * ============================================================================
 * 
 * Architecture:
 *   1. Acquire cron lock (prevent concurrent execution)
 *   2. Atomic UPDATE to claim a batch (row-level locking)
 *   3. Send each email via PHPMailer SMTP
 *   4. Log every attempt to email_logs (with recipient, subject, trigger)
 *   5. Exponential retry backoff (immediate → 5 min → 15 min)
 *   6. Release cron lock
 *
 * Retry Strategy:
 *   Attempt 1: immediate
 *   Attempt 2: 5-minute delay  (next_retry_at = NOW() + 300s)
 *   Attempt 3: 15-minute delay (next_retry_at = NOW() + 900s)
 *   After 3 failures: status = 'failed'
 *
 * Cron Setup (every 1 minute):
 *   Windows Task Scheduler:
 *     C:\xampp\php\php.exe C:\xampp\htdocs\ScholarshipManagementSystem\cron_email_processor.php
 *   Linux crontab:
 *     * * * * * /usr/bin/php /var/www/html/ScholarshipManagementSystem/cron_email_processor.php
 *
 * Dependencies:  composer require phpmailer/phpmailer
 * ============================================================================
 */

// ── Security: CLI-only execution ─────────────────────────────────────────────
if (php_sapi_name() !== 'cli' && !defined('CRON_ALLOW_WEB')) {
    http_response_code(403);
    exit('Forbidden: CLI access only.');
}

// ── Load Configuration ───────────────────────────────────────────────────────
require_once __DIR__ . '/email_config.php';
require_once __DIR__ . '/config.php';   // provides $conn (mysqli)

// ── Load PHPMailer ───────────────────────────────────────────────────────────
$phpmailerLoaded = false;
$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
    $phpmailerLoaded = class_exists('PHPMailer\\PHPMailer\\PHPMailer');
}
if (!$phpmailerLoaded) {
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
    $logFile = defined('EMAIL_LOG_FILE') ? EMAIL_LOG_FILE : __DIR__ . '/logs/cron_email.log';
    $dir = dirname($logFile);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $ts   = date('Y-m-d H:i:s');
    $pid  = getmypid();
    $line = "[$ts] [PID:$pid] [$level] $message" . PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    echo $line;
}

// ============================================================================
// Email Logs Helper (enhanced — stores recipient, subject, trigger)
// ============================================================================

function insertEmailLog(mysqli $conn, int $queueId, string $status,
                        string $response = '', string $smtpCode = '',
                        string $recipientEmail = '', string $subject = '',
                        string $triggerEvent = ''): void
{
    $stmt = $conn->prepare(
        "INSERT INTO email_logs (queue_id, recipient_email, subject, trigger_event, status, response, smtp_code)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    if ($stmt) {
        $stmt->bind_param("issssss", $queueId, $recipientEmail, $subject, $triggerEvent, $status, $response, $smtpCode);
        $stmt->execute();
        $stmt->close();
    }
}

// ============================================================================
// Cron Lock — Prevent Concurrent Execution
// ============================================================================

/**
 * Acquire an advisory lock via the email_cron_lock table.
 * Uses SELECT ... FOR UPDATE to ensure only one worker runs at a time.
 * Lock expires after 10 minutes (safety net for crashed workers).
 */
function acquireCronLock(mysqli $conn): bool
{
    $lockTimeout = 600; // 10 minutes
    $pid = (string)getmypid();

    $conn->begin_transaction();
    try {
        // SELECT ... FOR UPDATE — blocks concurrent workers
        $stmt = $conn->prepare(
            "SELECT locked_by, locked_at, expires_at FROM email_cron_lock WHERE id = 1 FOR UPDATE"
        );
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($row && $row['locked_by'] !== null) {
            // Check if lock has expired
            $expiresAt = strtotime($row['expires_at']);
            if ($expiresAt && time() < $expiresAt) {
                // Lock is still held by another process
                $conn->rollback();
                return false;
            }
            // Lock expired — take over
            cronLog("Stale lock from PID {$row['locked_by']} expired — reclaiming.", 'WARN');
        }

        // Acquire the lock
        $expiresAtStr = date('Y-m-d H:i:s', time() + $lockTimeout);
        $upd = $conn->prepare(
            "UPDATE email_cron_lock SET locked_by = ?, locked_at = NOW(), expires_at = ? WHERE id = 1"
        );
        $upd->bind_param("ss", $pid, $expiresAtStr);
        $upd->execute();
        $upd->close();

        $conn->commit();
        return true;
    } catch (Exception $e) {
        $conn->rollback();
        cronLog("Failed to acquire cron lock: " . $e->getMessage(), 'ERROR');
        return false;
    }
}

/**
 * Release the cron lock.
 */
function releaseCronLock(mysqli $conn): void
{
    try {
        $stmt = $conn->prepare(
            "UPDATE email_cron_lock SET locked_by = NULL, locked_at = NULL, expires_at = NULL WHERE id = 1"
        );
        $stmt->execute();
        $stmt->close();
    } catch (Exception $e) {
        cronLog("Failed to release cron lock: " . $e->getMessage(), 'WARN');
    }
}

// ============================================================================
// Retry Backoff Calculator
// ============================================================================

/**
 * Calculate next_retry_at based on retry count.
 * Attempt 1: immediate (NULL)
 * Attempt 2: +5 minutes
 * Attempt 3: +15 minutes
 */
function getRetryDelay(int $retryCount): ?string
{
    $delays = [
        1 => 0,     // immediate
        2 => 300,   // 5 minutes
        3 => 900,   // 15 minutes
    ];
    $delay = $delays[$retryCount] ?? 900;
    if ($delay === 0) {
        return null; // immediate — no delay
    }
    return date('Y-m-d H:i:s', time() + $delay);
}

// ============================================================================
// Main Processing
// ============================================================================

cronLog("=== Cron email processor started ===");

// ── Step 0: Acquire cron lock (prevent concurrent execution) ─────────────────
if (!acquireCronLock($conn)) {
    cronLog("Another cron process is already running. Exiting.", 'WARN');
    $conn->close();
    exit(0);
}

cronLog("Cron lock acquired (PID: " . getmypid() . ")");

if (!$phpmailerLoaded) {
    cronLog("PHPMailer not installed. Run: composer require phpmailer/phpmailer", 'WARN');
    cronLog("Falling back to PHP mail() function.", 'WARN');
}

if (empty(SMTP_PASS) && $phpmailerLoaded) {
    cronLog("SMTP_PASS not set. Set the SMTP_PASS environment variable or edit email_config.php", 'WARN');
}

$maxRetries = defined('EMAIL_MAX_RETRIES') ? EMAIL_MAX_RETRIES : 3;
$batchSize  = defined('EMAIL_BATCH_SIZE')  ? EMAIL_BATCH_SIZE  : 20;

// ── Step 1: Atomic batch claim using UPDATE ... LIMIT ────────────────────────
//    This prevents duplicate sends even without SELECT ... FOR UPDATE.
//    Only rows whose next_retry_at has passed (or is NULL) are claimed.
$conn->begin_transaction();
try {
    // Atomically claim a batch: UPDATE pending rows → 'processing'
    $claimStmt = $conn->prepare(
        "UPDATE email_queue
         SET status = 'processing', processed_at = NOW()
         WHERE status = 'pending'
           AND retry_count < ?
           AND (next_retry_at IS NULL OR next_retry_at <= NOW())
         ORDER BY priority ASC, created_at ASC
         LIMIT ?"
    );
    $claimStmt->bind_param("ii", $maxRetries, $batchSize);
    $claimStmt->execute();
    $claimedCount = $claimStmt->affected_rows;
    $claimStmt->close();
    $conn->commit();
} catch (Exception $e) {
    $conn->rollback();
    cronLog("Failed to claim batch: " . $e->getMessage(), 'ERROR');
    releaseCronLock($conn);
    $conn->close();
    exit(1);
}

if ($claimedCount === 0) {
    cronLog("No pending emails to process.");
    cronLog("=== Cron complete ===");
    releaseCronLock($conn);
    $conn->close();
    exit(0);
}

// ── Step 2: Fetch the claimed rows ───────────────────────────────────────────
$fetchStmt = $conn->prepare(
    "SELECT id, recipient_email, subject, body, retry_count, trigger_event
     FROM email_queue
     WHERE status = 'processing'
     ORDER BY priority ASC, created_at ASC
     LIMIT ?"
);
$fetchStmt->bind_param("i", $batchSize);
$fetchStmt->execute();
$emails = $fetchStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$fetchStmt->close();

cronLog("Claimed " . count($emails) . " email(s) for processing.");

// ── Step 3: Send each email ──────────────────────────────────────────────────
$processed = 0;
$sent      = 0;
$failed    = 0;

foreach ($emails as $email) {
    $processed++;
    $id         = (int)$email['id'];
    $to         = $email['recipient_email'];
    $subj       = $email['subject'];
    $body       = $email['body'];
    $retry      = (int)$email['retry_count'];
    $trigger    = $email['trigger_event'] ?? '';

    cronLog("Processing #{$id} → {$to} [{$trigger}] (retry: {$retry})");

    // Validate email format before attempting send
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        $errMsg = "Invalid email address: $to";
        cronLog("  ✗ $errMsg", 'ERROR');

        $upd = $conn->prepare(
            "UPDATE email_queue SET status = 'failed', error_message = ?, retry_count = ? WHERE id = ?"
        );
        $newRetry = $maxRetries; // immediately fail — no point retrying invalid address
        $upd->bind_param("sii", $errMsg, $newRetry, $id);
        $upd->execute();
        $upd->close();

        insertEmailLog($conn, $id, 'failed', $errMsg, '', $to, $subj, $trigger);
        $failed++;
        continue;
    }

    $sendOk   = false;
    $errorMsg = '';
    $smtpCode = '';

    try {
        if ($phpmailerLoaded && !empty(SMTP_PASS)) {
            // ── PHPMailer + SMTP ──
            $mail = new PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = SMTP_HOST;
            $mail->SMTPAuth   = SMTP_AUTH;
            $mail->Username   = SMTP_USER;
            $mail->Password   = SMTP_PASS;
            $mail->Port       = SMTP_PORT;
            $mail->CharSet    = 'UTF-8';

            // Encryption
            if (SMTP_ENCRYPTION === 'ssl') {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
            } else {
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            }

            $mail->setFrom(SMTP_FROM, SMTP_FROM_NAME);
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = $subj;
            $mail->Body    = $body;
            $mail->AltBody = strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $body));

            $mail->send();
            $sendOk   = true;
            $smtpCode = '250';
        } else {
            // ── Fallback: PHP mail() ──
            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Content-type: text/html; charset=UTF-8\r\n";
            $headers .= "From: " . SMTP_FROM_NAME . " <" . SMTP_FROM . ">\r\n";
            $headers .= "Reply-To: " . SMTP_FROM . "\r\n";
            $headers .= "X-Mailer: TSU-ScholarshipSystem/1.0\r\n";

            $sendOk = @mail($to, $subj, $body, $headers);
            if (!$sendOk) {
                $errorMsg = 'PHP mail() returned false';
            }
        }
    } catch (PHPMailerException $e) {
        $errorMsg = 'PHPMailer: ' . $e->getMessage();
        $smtpCode = (string)($mail->getSMTPInstance()->getError()['smtp_code'] ?? '');
    } catch (Exception $e) {
        $errorMsg = 'Exception: ' . $e->getMessage();
    }

    // ── Step 4: Update queue + log result with retry backoff ─────────────────
    $conn->begin_transaction();
    try {
        if ($sendOk) {
            $upd = $conn->prepare(
                "UPDATE email_queue SET status = 'sent', sent_at = NOW(), error_message = NULL WHERE id = ?"
            );
            $upd->bind_param("i", $id);
            $upd->execute();
            $upd->close();

            insertEmailLog($conn, $id, 'sent', 'Delivered successfully', $smtpCode, $to, $subj, $trigger);

            $sent++;
            cronLog("  ✓ Sent successfully");
        } else {
            $newRetry  = $retry + 1;
            $newStatus = ($newRetry >= $maxRetries) ? 'failed' : 'pending';

            // Calculate next retry delay (exponential backoff)
            $nextRetryAt = ($newStatus === 'pending') ? getRetryDelay($newRetry) : null;

            $upd = $conn->prepare(
                "UPDATE email_queue SET status = ?, retry_count = ?, error_message = ?, next_retry_at = ? WHERE id = ?"
            );
            $upd->bind_param("sissi", $newStatus, $newRetry, $errorMsg, $nextRetryAt, $id);
            $upd->execute();
            $upd->close();

            insertEmailLog($conn, $id, 'failed', $errorMsg, $smtpCode, $to, $subj, $trigger);

            $failed++;
            $retryInfo = $nextRetryAt ? " (next retry at $nextRetryAt)" : '';
            cronLog("  ✗ Failed: {$errorMsg} (retry {$newRetry}/{$maxRetries} → {$newStatus}{$retryInfo})", 'ERROR');
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        cronLog("  ✗ Transaction error for #{$id}: " . $e->getMessage(), 'ERROR');
    }

    // Rate limiting: small delay between sends to avoid SMTP throttling
    usleep(100000); // 100ms
}

// ── Step 5: Release cron lock ────────────────────────────────────────────────
releaseCronLock($conn);

// ── Summary ──────────────────────────────────────────────────────────────────
cronLog("=== Cron complete: processed={$processed}, sent={$sent}, failed={$failed} ===");
$conn->close();
