<?php
session_start();
require_once 'config.php';

// ==============================
// CSRF TOKEN HELPERS
// ==============================
function generate_csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function validate_csrf_token($token) {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

// ==============================
// REGISTER NEW USER
// ==============================
if (isset($_POST['register'])) {

    // CSRF validation
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['register_error'] = "Invalid form submission. Please try again.";
        $_SESSION['active_form'] = 'register';
        header("Location: index.php");
        exit();
    }

    $name = trim($_POST['name']);
    $email = trim($_POST['email']);
    $password = $_POST['password'];
    $role = $_POST['role'];
    $student_number = trim($_POST['student_number'] ?? '');

    // Validate student number
    if (empty($student_number)) {
        $_SESSION['register_error'] = "Student Number is required.";
        $_SESSION['active_form'] = 'register';
        header("Location: index.php");
        exit();
    }

    // DATA PRIVACY CHECK
    if (!isset($_POST['privacy'])) {
        $_SESSION['register_error'] = "You must accept the Data Privacy Policy.";
        $_SESSION['active_form'] = 'register';
        header("Location: index.php");
        exit();
    }

    // PASSWORD RULES
    $passwordPattern = "/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^a-zA-Z0-9]).{8,}$/";

    if (!preg_match($passwordPattern, $password)) {
        $_SESSION['register_error'] =
            "Password must be at least 8 characters and include uppercase, lowercase, number, and special character.";
        $_SESSION['active_form'] = 'register';
        header("Location: index.php");
        exit();
    }

    // CHECK EMAIL (prepared statement)
    $checkStmt = $conn->prepare("SELECT email FROM users WHERE email = ?");
    $checkStmt->bind_param("s", $email);
    $checkStmt->execute();
    $checkEmail = $checkStmt->get_result();

    if ($checkEmail->num_rows > 0) {
        $_SESSION['register_error'] = "Email is already registered!";
        $_SESSION['active_form'] = 'register';
        $checkStmt->close();
        header("Location: index.php");
        exit();
    }
    $checkStmt->close();

    // HASH PASSWORD before storing
    $hashed_password = password_hash($password, PASSWORD_DEFAULT);

    // INSERT USER (prepared statement)
    $insertStmt = $conn->prepare("INSERT INTO users (name, email, password, role, student_number) VALUES (?, ?, ?, ?, ?)");
    $insertStmt->bind_param("sssss", $name, $email, $hashed_password, $role, $student_number);
    $insertStmt->execute();
    $insertStmt->close();

    $_SESSION['register_success'] = "Account created successfully. You can now login.";
    header("Location: index.php");
    exit();
}

// ==============================
// LOGIN USER
// ==============================
if (isset($_POST['login'])) {

    // CSRF validation
    if (!validate_csrf_token($_POST['csrf_token'] ?? '')) {
        $_SESSION['login_error'] = "Invalid form submission. Please try again.";
        $_SESSION['active_form'] = 'login';
        header("Location: index.php");
        exit();
    }

    $email = trim($_POST['email']);
    $password = $_POST['password'];

    // Prepared statement to prevent SQL injection
    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if ($result->num_rows > 0) {
        $user = $result->fetch_assoc();

        // Secure password verification using password_verify()
        if (password_verify($password, $user['password'])) {

            // Regenerate session ID to prevent session fixation
            session_regenerate_id(true);

            // ==============================
            // SET SESSION VARIABLES
            // ==============================
            $_SESSION['name'] = $user['name'];
            $_SESSION['email'] = $user['email'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['student_id'] = $user['id'];

            // Student number from users table (fallback to id if column not yet added)
            $_SESSION['student_number'] = !empty($user['student_number']) ? $user['student_number'] : (string)$user['id'];

            // Generate a new CSRF token for the authenticated session
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

            // ==============================
            // REDIRECT BASED ON ROLE
            // ==============================
            if ($user['role'] === 'admin') {
                // Check if Flask is already running on port 5000
                $socket = @fsockopen('127.0.0.1', 5000, $errno, $errstr, 1);
                if ($socket) {
                    // Flask already running
                    fclose($socket);
                } else {
                    // Start the Flask AHP server in background (Windows)
                    $pythonScript = __DIR__ . '/ahpT.py';
                    pclose(popen("start /B python \"$pythonScript\"", "r"));
                    // Wait for Flask to initialize
                    sleep(3);
                    // Verify Flask started
                    $retries = 5;
                    while ($retries > 0) {
                        $socket = @fsockopen('127.0.0.1', 5000, $errno, $errstr, 1);
                        if ($socket) {
                            fclose($socket);
                            break;
                        }
                        usleep(500000); // 0.5 second
                        $retries--;
                    }
                }
                // Build signed handoff URL for Flask auto-login
                $handoff_secret = 'tsu-php-flask-handoff-secret-2024';
                $ts = time();
                $admin_email = $user['email'];
                $admin_name = $user['name'];
                $token = hash_hmac('sha256', $admin_email . '|' . $ts, $handoff_secret);
                $handoff_url = 'http://127.0.0.1:5000/auto_login?'
                    . 'email=' . urlencode($admin_email)
                    . '&name=' . urlencode($admin_name)
                    . '&ts=' . $ts
                    . '&token=' . $token;
                header("Location: $handoff_url");
            } else {
                header("Location: student_page.php");
            }
            exit();

        } else {
            $_SESSION['login_error'] = 'Incorrect email or password';
        }

    } else {
        $_SESSION['login_error'] = 'Incorrect email or password';
    }

    $stmt->close();
    $_SESSION['active_form'] = 'login';
    header("Location: index.php");
    exit();
}
?>
