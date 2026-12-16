<?php
/**
 * NorthBridge Bank - API Entry Point
 * Stack: PHP REST API
 * Version: 1.0
 */

// Error Handling
set_exception_handler(function($e) {
    json_response("error", $e->getMessage());
});

// Load configurations
require_once 'config.php';
require_once 'Security.php';
require_once 'EmailService.php';

// CORS headers
$origin = $_SERVER['HTTP_ORIGIN'] ?? ALLOWED_ORIGIN;
header("Access-Control-Allow-Origin: " . $origin);
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, GET, OPTIONS");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

if ($_SERVER['REQUEST_METHOD'] == 'OPTIONS') {
    exit;
}

// Database Singleton using mysqli
class Database {
    private static $instance = null;
    private $conn;

    private function __construct() {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $this->conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
            $this->conn->set_charset("utf8mb4");
        } catch(Exception $e) {
            throw new Exception("Database Connection Error: " . $e->getMessage());
        }
    }

    public static function getInstance() {
        if (!self::$instance) {
            self::$instance = new Database();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->conn;
    }
}

// Response Helper
function json_response($status, $message, $data = []) {
    echo json_encode([
        "status" => $status,
        "message" => $message,
        "data" => $data
    ]);
    exit;
}

// Auth Middleware
function require_auth() {
    $headers = getallheaders();
    $authHeader = $headers['Authorization'] ?? '';

    if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
        $token = $matches[1];
        try {
            $decoded = Security::validateAccessToken($token);
            return $decoded;
        } catch (Exception $e) {
            header('HTTP/1.0 401 Unauthorized');
            json_response("error", "Unauthorized: " . $e->getMessage());
        }
    } else {
        header('HTTP/1.0 401 Unauthorized');
        json_response("error", "Unauthorized: No token provided");
    }
}

// Routing logic
$action = $_GET['action'] ?? '';

switch ($action) {
    case 'register':
        $data = json_decode(file_get_contents("php://input"), true) ?? [];

        if (empty($data['full_name']) || empty($data['email']) || empty($data['phone']) || empty($data['password'])) {
            json_response("error", "Missing required fields");
        }

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT id FROM users WHERE email = ? OR phone = ?");
        $stmt->bind_param("ss", $data['email'], $data['phone']);
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            json_response("error", "User with this email or phone already exists");
        }

        $password_hash = Security::hashData($data['password']);

        $db->begin_transaction();
        try {
            $stmt = $db->prepare("INSERT INTO users (full_name, email, phone, password_hash) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("ssss", $data['full_name'], $data['email'], $data['phone'], $password_hash);
            $stmt->execute();
            $user_id = $db->insert_id;

            $account_number = str_pad(random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
            $stmt = $db->prepare("INSERT INTO accounts (user_id, account_number) VALUES (?, ?)");
            $stmt->bind_param("is", $user_id, $account_number);
            $stmt->execute();

            $otp = Security::generateOTP();
            $expires_at = date('Y-m-d H:i:s', time() + 600);
            $stmt = $db->prepare("INSERT INTO otp_codes (user_id, code, type, expires_at) VALUES (?, ?, 'registration', ?)");
            $stmt->bind_param("iss", $user_id, $otp, $expires_at);
            $stmt->execute();

            EmailService::sendOTPEmail($data['email'], $data['full_name'], $otp, 'registration');

            $db->commit();
            json_response("success", "Registration successful. Please verify your email.", ["user_id" => $user_id]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Registration failed: " . $e->getMessage());
        }
        break;

    case 'verify_email':
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id']) || empty($data['otp'])) {
            json_response("error", "Missing required fields");
        }

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id FROM otp_codes WHERE user_id = ? AND code = ? AND type = 'registration' AND used_at IS NULL AND expires_at > NOW()");
        $stmt->bind_param("is", $data['user_id'], $data['otp']);
        $stmt->execute();
        $otp_record = $stmt->get_result()->fetch_assoc();

        if (!$otp_record) {
            json_response("error", "Invalid or expired OTP");
        }

        $db->begin_transaction();
        try {
            $stmt = $db->prepare("UPDATE otp_codes SET used_at = NOW() WHERE id = ?");
            $stmt->bind_param("i", $otp_record['id']);
            $stmt->execute();

            $stmt = $db->prepare("UPDATE users SET email_verified_at = NOW() WHERE id = ?");
            $stmt->bind_param("i", $data['user_id']);
            $stmt->execute();

            $db->commit();
            json_response("success", "Email verified successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Verification failed: " . $e->getMessage());
        }
        break;

    case 'login':
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['email']) || empty($data['password'])) {
            json_response("error", "Missing email or password");
        }

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, full_name, password_hash, pin_hash, role, status, email_verified_at FROM users WHERE email = ?");
        $stmt->bind_param("s", $data['email']);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        if (!$user || !Security::verifyData($data['password'], $user['password_hash'])) {
            json_response("error", "Invalid email or password");
        }

        if (!empty($user['pin_hash'])) {
            if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') {
                if (empty($data['pin'])) {
                    json_response("pin_required", "Transaction PIN required for login", ["user_id" => $user['id']]);
                }
                if (!Security::verifyData($data['pin'], $user['pin_hash'])) {
                    json_response("error", "Invalid Transaction PIN");
                }
            }
        }

      //  if (!$user['email_verified_at']) {
        //    json_response("error", "Email not verified", ["user_id" => $user['id']]);
        //}

        if ($user['status'] !== 'active') {
            json_response("error", "Account is " . $user['status']);
        }

        $token = Security::generateAccessToken($user['id'], $user['role']);
        $refresh_token = Security::generateRefreshToken();
        $token_hash = hash('sha256', $refresh_token);
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        $stmt = $db->prepare("INSERT INTO sessions (user_id, token_hash, device, ip_address, user_agent, last_active) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->bind_param("issss", $user['id'], $token_hash, $ua, $ip, $ua);
        $stmt->execute();

        setcookie("refresh_token", $refresh_token, [
            'expires' => time() + (30 * 24 * 60 * 60),
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Strict'
        ]);

        json_response("success", "Login successful", [
            "access_token" => $token,
            "user" => [
                "id" => $user['id'],
                "full_name" => $user['full_name'],
                "role" => $user['role']
            ]
        ]);
        break;

    case 'refresh_token':
        $token = $_COOKIE['refresh_token'] ?? '';
        if (empty($token)) json_response("error", "No refresh token");

        $db = Database::getInstance()->getConnection();
        $token_hash = hash('sha256', $token);
        $stmt = $db->prepare("SELECT user_id FROM sessions WHERE token_hash = ? AND revoked_at IS NULL");
        $stmt->bind_param("s", $token_hash);
        $stmt->execute();
        $session = $stmt->get_result()->fetch_assoc();

        if (!$session) json_response("error", "Invalid session");

        $stmt = $db->prepare("SELECT id, role FROM users WHERE id = ?");
        $stmt->bind_param("i", $session['user_id']);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        $new_access_token = Security::generateAccessToken($user['id'], $user['role']);
        json_response("success", "Token refreshed", ["access_token" => $new_access_token]);
        break;

    case 'forgot_password':
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['email'])) json_response("error", "Email required");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, full_name FROM users WHERE email = ?");
        $stmt->bind_param("s", $data['email']);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        if ($user) {
            $otp = Security::generateOTP();
            $expires_at = date('Y-m-d H:i:s', time() + 600);
            $stmt = $db->prepare("INSERT INTO otp_codes (user_id, code, type, expires_at) VALUES (?, ?, 'password_reset', ?)");
            $stmt->bind_param("iss", $user['id'], $otp, $expires_at);
            $stmt->execute();
            EmailService::sendOTPEmail($data['email'], $user['full_name'], $otp, 'password_reset');
        }
        json_response("success", "If email exists, a reset code was sent");
        break;

    case 'reset_password':
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['token']) || empty($data['password'])) json_response("error", "Missing fields");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT user_id, id FROM otp_codes WHERE code = ? AND type = 'password_reset' AND used_at IS NULL AND expires_at > NOW()");
        $stmt->bind_param("s", $data['token']);
        $stmt->execute();
        $otp = $stmt->get_result()->fetch_assoc();

        if (!$otp) json_response("error", "Invalid or expired reset code");

        $db->begin_transaction();
        try {
            $hash = Security::hashData($data['password']);
            $stmt1 = $db->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
            $stmt1->bind_param("si", $hash, $otp['user_id']);
            $stmt1->execute();

            $stmt2 = $db->prepare("UPDATE otp_codes SET used_at = NOW() WHERE id = ?");
            $stmt2->bind_param("i", $otp['id']);
            $stmt2->execute();

            $stmt3 = $db->prepare("UPDATE sessions SET revoked_at = NOW() WHERE user_id = ?");
            $stmt3->bind_param("i", $otp['user_id']);
            $stmt3->execute();

            $db->commit();
            json_response("success", "Password reset successful");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to reset password");
        }
        break;

    case 'resolve_account':
        $account_number = $_GET['account_number'] ?? '';
        if (empty($account_number)) {
            json_response("error", "Account number required");
        }

        $db = Database::getInstance()->getConnection();

        // 1. Check custom accounts first
        $stmt_custom = $db->prepare("SELECT account_name, account_number, status FROM custom_accounts WHERE account_number = ?");
        $stmt_custom->bind_param("s", $account_number);
        $stmt_custom->execute();
        $custom = $stmt_custom->get_result()->fetch_assoc();

        if ($custom) {
            if ($custom['status'] === 'suspended') {
                json_response("error", "The account you're trying to send money to has been suspended");
            }
            json_response("success", "Account resolved", [
                "account_holder_name" => $custom['account_name'],
                "account_number" => $custom['account_number'],
                "kyc_tier" => 3,
                "status" => "active",
                "is_custom" => true
            ]);
        }

        // 2. Check standard user accounts
        $stmt = $db->prepare("SELECT u.full_name as account_holder_name, a.account_number, a.kyc_tier, a.status
                              FROM accounts a JOIN users u ON a.user_id = u.id
                              WHERE a.account_number = ?");
        $stmt->bind_param("s", $account_number);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();

        if ($result) {
            if ($result['status'] === 'suspended' || $result['status'] === 'restricted' || $result['status'] === 'frozen') {
                json_response("error", "The account you're trying to send money to has been suspended");
            }
            json_response("success", "Account resolved", $result);
        } else {
            json_response("error", "Account not found or inactive");
        }
        break;

    case 'get_account_details':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT a.*, u.full_name, u.email, u.phone, u.profile_picture, u.state, u.zipcode, u.occupation, u.dob, u.sex FROM accounts a JOIN users u ON a.user_id = u.id WHERE a.user_id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $result = $stmt->get_result()->fetch_assoc();
        json_response("success", "Account details", $result);
        break;

    

case 'get_transactions':
    $user = require_auth();
    $db   = Database::getInstance()->getConnection();
 
    $sql = "
        SELECT
            t.id,
            t.type,
            t.channel,
            t.amount,
            t.fee,
            t.balance_after,
            t.narration,
            t.reference,
            t.status,
            t.created_at,
 
            -- Own account (the authenticated user)
            own_acc.account_number  AS own_account_number,
            own_usr.full_name       AS own_name,
 
            -- Counterparty (the other side of the transfer, may be NULL for
            -- deposits, fees, reversals that have no counterparty)
            cp_acc.account_number   AS counterparty_account_number,
            cp_usr.full_name        AS counterparty_name
 
        FROM transactions t
 
        JOIN  accounts own_acc ON own_acc.id = t.account_id
        JOIN  users    own_usr ON own_usr.id = own_acc.user_id
 
        LEFT JOIN accounts cp_acc ON cp_acc.id = t.counterparty_account_id
        LEFT JOIN users    cp_usr ON cp_usr.id = cp_acc.user_id
 
        WHERE t.account_id = (
            SELECT id FROM accounts WHERE user_id = ? LIMIT 1
        )
        AND (t.reference IS NULL OR t.reference NOT LIKE 'SEED%')
 
        ORDER BY t.created_at DESC
    ";
 
    $stmt = $db->prepare($sql);
    $stmt->bind_param("i", $user['sub']);
    $stmt->execute();
    $res = $stmt->get_result();
 
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        /*
         * Normalise direction:
         *
         * DEBIT  → logged-in user is the SENDER,    counterparty is RECIPIENT
         * CREDIT → logged-in user is the RECIPIENT, counterparty is SENDER
         */
        if ($row['type'] === 'debit') {
            $row['sender_name']       = $row['own_name'];
            $row['sender_account']    = $row['own_account_number'];
            $row['recipient_name']    = $row['counterparty_name'];
            $row['recipient_account'] = $row['counterparty_account_number'];
        } else {
            $row['sender_name']       = $row['counterparty_name'];
            $row['sender_account']    = $row['counterparty_account_number'];
            $row['recipient_name']    = $row['own_name'];
            $row['recipient_account'] = $row['own_account_number'];
        }
 
        // Strip raw fields — frontend doesn't need them
        unset($row['own_name'], $row['own_account_number'],
              $row['counterparty_name'], $row['counterparty_account_number']);
 
        $rows[] = $row;
    }
 
    json_response("success", "Transactions", $rows);
    break;


    case 'get_statement_data':
        $user = require_auth();
        $date_from = $_GET['date_from'] ?? '';
        $date_to = $_GET['date_to'] ?? '';
        
        if (!$date_from || !$date_to) json_response("error", "Date range required");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, balance FROM accounts WHERE user_id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $acc = $stmt->get_result()->fetch_assoc();

        $stmt2 = $db->prepare("SELECT created_at as date, narration, reference, type, amount, balance_after FROM transactions 
                               WHERE account_id = ? AND DATE(created_at) BETWEEN ? AND ? ORDER BY created_at ASC");
        $stmt2->bind_param("iss", $acc['id'], $date_from, $date_to);
        $stmt2->execute();
        $res = $stmt2->get_result();
        $txs = [];
        $totalCredits = 0;
        $totalDebits = 0;
        
        while ($row = $res->fetch_assoc()) {
            $txs[] = $row;
            if ($row['type'] === 'credit') $totalCredits += $row['amount'];
            else $totalDebits += $row['amount'];
        }

        $openingBalance = (count($txs) > 0) ? ($txs[0]['balance_after'] - ($txs[0]['type'] === 'credit' ? $txs[0]['amount'] : -$txs[0]['amount'])) : $acc['balance'];
        $closingBalance = (count($txs) > 0) ? end($txs)['balance_after'] : $acc['balance'];

        json_response("success", "Statement data", [
            "summary" => [
                "openingBalance" => (float)$openingBalance,
                "closingBalance" => (float)$closingBalance,
                "totalCredits" => (float)$totalCredits,
                "totalDebits" => (float)$totalDebits
            ],
            "transactions" => $txs
        ]);
        break;

    case 'internal_transfer':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['receiver_account_number']) || empty($data['amount']) || empty($data['pin'])) {
            json_response("error", "Missing transfer details");
        }

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT pin_hash FROM users WHERE id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        if (!Security::verifyData($data['pin'], $u['pin_hash'] ?? '')) {
            json_response("error", "Invalid transaction PIN");
        }

        $stmt1 = $db->prepare("SELECT id, balance, kyc_tier FROM accounts WHERE user_id = ?");
        $stmt1->bind_param("i", $user['sub']);
        $stmt1->execute();
        $sender = $stmt1->get_result()->fetch_assoc();
        if (!$sender) json_response("error", "Sender account not found");

        $amount = (float)$data['amount'];
        if ($amount <= 0) json_response("error", "Enter a valid amount");
        if ((float)$sender['balance'] < $amount) json_response("error", "Insufficient balance");

        $receiver_acc_number = trim($data['receiver_account_number']);
        $stmt2 = $db->prepare("SELECT id, balance, status, user_id FROM accounts WHERE account_number = ?");
        $stmt2->bind_param("s", $receiver_acc_number);
        $stmt2->execute();
        $receiver = $stmt2->get_result()->fetch_assoc();
        if (!$receiver) json_response("error", "Receiver account not found");
        if ($receiver['id'] == $sender['id']) json_response("error", "Cannot transfer to self");
        if ($receiver['status'] === 'suspended' || $receiver['status'] === 'restricted' || $receiver['status'] === 'frozen') {
            json_response("error", "The account you're trying to send money to has been suspended");
        }

        $db->begin_transaction();
        try {
            $ref = "P2P" . time() . strtoupper(bin2hex(random_bytes(3)));
            $narration = !empty($data['narration']) ? $data['narration'] : 'User Transfer';

            // Hold funds from sender immediately
            $new_sender_balance = (float)$sender['balance'] - $amount;
            $stmt_upd = $db->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
            $stmt_upd->bind_param("di", $new_sender_balance, $sender['id']);
            $stmt_upd->execute();

            // Sender debit transaction (pending)
            $stmt_debit = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, counterparty_account_id, status) VALUES (?, 'debit', 'internal_transfer', ?, ?, ?, ?, ?, 'pending')");
            $stmt_debit->bind_param("iddssi", $sender['id'], $amount, $new_sender_balance, $narration, $ref, $receiver['id']);
            $stmt_debit->execute();

            // Receiver credit transaction (pending, not yet credited to balance)
            $bal_after_r = (float)$receiver['balance'];
            $ref_c = $ref . "_C";
            $stmt_credit = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, counterparty_account_id, status) VALUES (?, 'credit', 'internal_transfer', ?, ?, ?, ?, ?, 'pending')");
            $stmt_credit->bind_param("iddssi", $receiver['id'], $amount, $bal_after_r, $narration, $ref_c, $sender['id']);
            $stmt_credit->execute();

            // Notify receiver of incoming pending transfer
            $notif_title = "Incoming Transfer Pending: $" . number_format($amount, 2);
            $notif_msg = "You have an incoming transfer of $" . number_format($amount, 2) . " from account " . $sender['id'] . " (pending admin approval).";
            // Resolve sender account number for message
            $stmt_sa = $db->prepare("SELECT account_number FROM accounts WHERE id = ?");
            $stmt_sa->bind_param("i", $sender['id']);
            $stmt_sa->execute();
            $sa = $stmt_sa->get_result()->fetch_assoc();
            $notif_msg = "You have an incoming transfer of $" . number_format($amount, 2) . " from account " . ($sa['account_number'] ?? '') . " (pending admin approval).";
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'credit', ?, ?)");
            $stmt_notif->bind_param("iss", $receiver['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Transfer submitted and pending admin approval", ["reference" => $ref, "status" => "pending"]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Transfer failed: " . $e->getMessage());
        }
        break;

    case 'internal_transfer_disabled':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['receiver_account_number']) || empty($data['amount']) || empty($data['pin'])) {
            json_response("error", "Missing transfer details");
        }

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT pin_hash FROM users WHERE id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        if (!Security::verifyData($data['pin'], $u['pin_hash'] ?? '')) {
            json_response("error", "Invalid transaction PIN");
        }

        $stmt1 = $db->prepare("SELECT id, balance, kyc_tier FROM accounts WHERE user_id = ?");
        $stmt1->bind_param("i", $user['sub']);
        $stmt1->execute();
        $sender = $stmt1->get_result()->fetch_assoc();

        // Check for custom account recipient
        $stmt_cust_tx = $db->prepare("SELECT account_name, status FROM custom_accounts WHERE account_number = ?");
        $stmt_cust_tx->bind_param("s", $data['receiver_account_number']);
        $stmt_cust_tx->execute();
        $cust_rec = $stmt_cust_tx->get_result()->fetch_assoc();

        if ($cust_rec) {
            if ($cust_rec['status'] === 'suspended') {
                json_response("error", "The account you're trying to send money to has been suspended");
            }
        }

        $stmt2 = $db->prepare("SELECT id, balance, status FROM accounts WHERE account_number = ?");
        $stmt2->bind_param("s", $data['receiver_account_number']);
        $stmt2->execute();
        $receiver = $stmt2->get_result()->fetch_assoc();

        if ($receiver && ($receiver['status'] === 'suspended' || $receiver['status'] === 'restricted' || $receiver['status'] === 'frozen')) {
            json_response("error", "The account you're trying to send money to has been suspended");
        }

        if (!$receiver && !$cust_rec) json_response("error", "Receiver account not found");
        if ($sender['id'] == $receiver['id']) json_response("error", "Cannot transfer to self");
        if ($sender['balance'] < $data['amount']) json_response("error", "Insufficient balance");

        // Tiered Limits: Tier 1 ($0), Tier 2 ($5,000), Tier 3 ($50,000)
        $limits = [1 => 1000, 2 => 5000, 3 => 500000000];
        $limit = $limits[$sender['kyc_tier']] ?? 0;

        if ($data['amount'] > $limit) {
            json_response("error", "Transfer amount exceeds your current KYC tier limit of $$limit.");
        }

        // Today's total sent
        $stmt_limit = $db->prepare("SELECT SUM(amount) FROM transactions WHERE account_id = ? AND type = 'debit' AND channel = 'internal_transfer' AND DATE(created_at) = CURDATE()");
        $stmt_limit->bind_param("i", $sender['id']);
        $stmt_limit->execute();
        $today_sent = $stmt_limit->get_result()->fetch_row()[0] ?: 0;

        if (($today_sent + $data['amount']) > $limit) {
            json_response("error", "Daily transfer limit exceeded. Remaining: $" . ($limit - $today_sent));
        }

        $db->begin_transaction();
        try {
            $ref = "NBK" . time() . strtoupper(bin2hex(random_bytes(3)));

            $stmt3 = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmt3->bind_param("di", $data['amount'], $sender['id']);
            $stmt3->execute();

            $stmt4 = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmt4->bind_param("di", $data['amount'], $receiver['id']);
            $stmt4->execute();

            $bal_after_s = $sender['balance'] - $data['amount'];
            $stmt5 = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, counterparty_account_id) VALUES (?, 'debit', 'internal_transfer', ?, ?, ?, ?, ?)");
            $stmt5->bind_param("iddssi", $sender['id'], $data['amount'], $bal_after_s, $data['narration'], $ref, $receiver['id']);
            $stmt5->execute();
            $sender_tx_id = $db->insert_id;

            $bal_after_r = $receiver['balance'] + $data['amount'];
            $ref_c = $ref . "_C";
            $stmt6 = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, counterparty_account_id) VALUES (?, 'credit', 'internal_transfer', ?, ?, ?, ?, ?)");
            $stmt6->bind_param("iddssi", $receiver['id'], $data['amount'], $bal_after_r, $data['narration'], $ref_c, $sender['id']);
            $stmt6->execute();

            // Credit Notification for receiver
              // Credit Notification for receiver
            $notif_title = "Credit Alert: $" . number_format($data['amount'], 2);
            $notif_msg = "You have received $" . number_format($data['amount'], 2) ."to your Savings Accounts";

            // . " from " . $sender['full_name'];
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES ((SELECT user_id FROM accounts WHERE id = ?), 'credit', ?, ?)");
            $stmt_notif->bind_param("iss", $receiver['id'], $notif_title, $notif_msg);
            $stmt_notif->execute();


            if ($data['amount'] > 1000000) {
                $reason = "High value transfer: $" . number_format($data['amount'], 2);
                $stmt_aml = $db->prepare("INSERT INTO aml_flags (transaction_id, reason) VALUES (?, ?)");
                $stmt_aml->bind_param("is", $sender_tx_id, $reason);
                $stmt_aml->execute();
            }

            $db->commit();
            json_response("success", "Transfer completed", ["reference" => $ref]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Transfer failed: " . $e->getMessage());
        }
        break;

   case 'get_dashboard':
    $user = require_auth();
    $db = Database::getInstance()->getConnection();

    // 1. Get Account Details
    $stmt = $db->prepare("SELECT id, balance, ledger_balance, account_number, kyc_tier FROM accounts WHERE user_id = ?");
    $stmt->bind_param("i", $user['sub']);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();

    if (!$account) {
        json_response("error", "Account not found");
        break;
    }

    $accountId = $account['id'];

    // 2. Get Recent Transactions
    $stmt2 = $db->prepare("SELECT id, type, channel, amount, narration, balance_after, created_at FROM transactions WHERE account_id = ? ORDER BY created_at DESC LIMIT 5");
    $stmt2->bind_param("i", $accountId);
    $stmt2->execute();
    $res = $stmt2->get_result();
    $txs = [];
    while ($row = $res->fetch_assoc()) {
        $txs[] = $row;
    }

    // 3. Get Totals (Credit & Debit in ONE query to save resources)
    $stmt3 = $db->prepare("
        SELECT 
            SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) AS total_credit,
            SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) AS total_debit 
        FROM transactions 
        WHERE account_id = ?
    ");
    $stmt3->bind_param("i", $accountId);
    $stmt3->execute();
    $totals = $stmt3->get_result()->fetch_assoc();

    $total_credit = $totals['total_credit'] ?? 0;
    $total_debit = $totals['total_debit'] ?? 0;

    // 4. Send Clean JSON Response
    json_response("success", "Dashboard data", array_merge($account, [
        "recent_transactions" => $txs,
        "total_credit_sum" => (float)$total_credit,
        "total_debit_sum" => (float)$total_debit
    ]));
    break;

    case 'get_kyc_status':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT a.kyc_tier, u.swap_protocol_required FROM accounts a JOIN users u ON a.user_id = u.id WHERE a.user_id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        $tier_val = (int)($row['kyc_tier'] ?? 0);
        if (!empty($row['swap_protocol_required'])) {
            $tier_val = 1; // Force swap protocol trigger
        }

        json_response("success", "KYC Status", [
            "kyc_tier" => $tier_val,
            "swap_protocol_required" => (int)($row['swap_protocol_required'] ?? 0)
        ]);
        break;

    case 'submit_kyc':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("INSERT INTO kyc_submissions (user_id, tier_requested, id_front_url, id_back_url, selfie_url, address_doc_url, status) VALUES (?, ?, ?, ?, ?, ?, 'pending')");
        $stmt->bind_param("iissss", $user['sub'], $data['tier_requested'], $data['id_front_url'], $data['id_back_url'], $data['selfie_url'], $data['address_doc_url']);
        $stmt->execute();
        json_response("success", "KYC Submitted");
        break;

    case 'deposit':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['amount']) || empty($data['asset'])) json_response("error", "Amount and crypto asset are required");

        $asset = strtoupper(trim($data['asset']));
        if (!in_array($asset, ['BTC', 'USDT', 'BNB'])) json_response("error", "Unsupported crypto asset");
        if ((float)$data['amount'] <= 0) json_response("error", "Enter a valid amount");

        $network = trim($data['network'] ?? '');
        $receipt_url = trim($data['receipt_url'] ?? '');
        $tx_hash = trim($data['tx_hash'] ?? '');

        $db = Database::getInstance()->getConnection();
        $stmt1 = $db->prepare("SELECT id, balance FROM accounts WHERE user_id = ?");
        $stmt1->bind_param("i", $user['sub']);
        $stmt1->execute();
        $acc = $stmt1->get_result()->fetch_assoc();
        if (!$acc) json_response("error", "Account not found");

        $db->begin_transaction();
        try {
            $ref = "DEP" . time() . strtoupper(bin2hex(random_bytes(3)));
            $bal_after = $acc['balance']; // Stays same until approved by admin
            $narration = "Crypto Deposit - $asset" . ($network ? " ($network)" : "") . ($tx_hash ? " | TxHash: $tx_hash" : "") . " (Pending Approval)";

            $stmt3 = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, status) VALUES (?, 'credit', 'deposit', ?, ?, ?, ?, 'pending')");
            $stmt3->bind_param("iddss", $acc['id'], $data['amount'], $bal_after, $narration, $ref);
            $stmt3->execute();

            // Store the payment proof on the user's pending protocol so the admin panel can show it
            if ($receipt_url !== '') {
                $stmt_p = $db->prepare("SELECT id FROM swap_protocols WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1");
                $stmt_p->bind_param("i", $user['sub']);
                $stmt_p->execute();
                $proto = $stmt_p->get_result()->fetch_assoc();
                if ($proto) {
                    $stmt_u = $db->prepare("UPDATE swap_protocols SET receipt_url = ?, uploaded_at = NOW() WHERE id = ?");
                    $stmt_u->bind_param("si", $receipt_url, $proto['id']);
                    $stmt_u->execute();
                } else {
                    $stmt_i = $db->prepare("INSERT INTO swap_protocols (user_id, type, status, receipt_url, uploaded_at, attempt_count) VALUES (?, 'internal', 'pending', ?, NOW(), 1)");
                    $stmt_i->bind_param("is", $user['sub'], $receipt_url);
                    $stmt_i->execute();
                }
            }

            $db->commit();
            json_response("success", "Crypto deposit submitted and pending admin approval", ["reference" => $ref]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Deposit failed: " . $e->getMessage());
        }
        break;

    case 'crypto_withdraw':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['amount']) || empty($data['asset']) || empty($data['wallet_address'])) {
            json_response("error", "Amount, crypto asset and wallet address are required");
        }

        $asset = strtoupper(trim($data['asset']));
        if (!in_array($asset, ['BTC', 'USDT', 'BNB'])) json_response("error", "Unsupported crypto asset");
        $amount = (float)$data['amount'];
        if ($amount <= 0) json_response("error", "Enter a valid amount");

        $network = trim($data['network'] ?? '');
        $address = trim($data['wallet_address']);

        $db = Database::getInstance()->getConnection();
        $stmt1 = $db->prepare("SELECT id, balance FROM accounts WHERE user_id = ?");
        $stmt1->bind_param("i", $user['sub']);
        $stmt1->execute();
        $acc = $stmt1->get_result()->fetch_assoc();
        if (!$acc) json_response("error", "Account not found");
        if ((float)$acc['balance'] < $amount) json_response("error", "Insufficient balance");

        $db->begin_transaction();
        try {
            $ref = "WDR" . time() . strtoupper(bin2hex(random_bytes(3)));
            $new_balance = (float)$acc['balance'] - $amount;
            $narration = "Crypto Withdrawal - $asset" . ($network ? " ($network)" : "") . " to $address (Pending Approval)";

            $stmt_upd = $db->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
            $stmt_upd->bind_param("di", $new_balance, $acc['id']);
            $stmt_upd->execute();

            $stmt_tx = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, status) VALUES (?, 'debit', 'external_transfer', ?, ?, ?, ?, 'pending')");
            $stmt_tx->bind_param("iddss", $acc['id'], $amount, $new_balance, $narration, $ref);
            $stmt_tx->execute();

            $db->commit();
            json_response("success", "Crypto withdrawal request submitted and pending admin approval", ["reference" => $ref]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Withdrawal failed: " . $e->getMessage());
        }
        break;

    case 'get_fixed_deposits':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT * FROM fixed_deposits WHERE account_id = (SELECT id FROM accounts WHERE user_id = ?) ORDER BY start_date DESC");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $rows = [];
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        json_response("success", "Fixed deposits", $rows);
        break;

    case 'create_fixed_deposit':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['amount']) || empty($data['tenor_days']) || empty($data['pin'])) {
            json_response("error", "Missing required fields");
        }

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT pin_hash FROM users WHERE id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();
        if (!Security::verifyData($data['pin'], $u['pin_hash'] ?? '')) {
            json_response("error", "Invalid transaction PIN");
        }

        $stmt1 = $db->prepare("SELECT id, balance, kyc_tier FROM accounts WHERE user_id = ?");
        $stmt1->bind_param("i", $user['sub']);
        $stmt1->execute();
        $acc = $stmt1->get_result()->fetch_assoc();

        if ($acc['kyc_tier'] < 3) json_response("error", "Tier 3 KYC required for fixed deposits");
        if ($acc['balance'] < $data['amount']) json_response("error", "Insufficient balance");

        $rates = [30 => 3, 90 => 4.5, 180 => 5.5, 365 => 7];
        $rate = $rates[$data['tenor_days']] ?? 3;

        $db->begin_transaction();
        try {
            $stmt2 = $db->prepare("UPDATE accounts SET balance = balance - ? WHERE id = ?");
            $stmt2->bind_param("di", $data['amount'], $acc['id']);
            $stmt2->execute();

            $start_date = date('Y-m-d');
            $maturity_date = date('Y-m-d', strtotime("+$data[tenor_days] days"));
            $stmt3 = $db->prepare("INSERT INTO fixed_deposits (account_id, principal, rate, tenor_days, start_date, maturity_date) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt3->bind_param("ididss", $acc['id'], $data['amount'], $rate, $data['tenor_days'], $start_date, $maturity_date);
            $stmt3->execute();

            $ref = "FD" . time();
            $bal_after = $acc['balance'] - $data['amount'];
            $stmt4 = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference) VALUES (?, 'debit', 'fee', ?, ?, 'Fixed Deposit Lock', ?)");
            $stmt4->bind_param("idds", $acc['id'], $data['amount'], $bal_after, $ref);
            $stmt4->execute();

            $db->commit();
            json_response("success", "Fixed deposit created");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed: " . $e->getMessage());
        }
        break;

    case 'get_user_virtual_cards':
    case 'get_card_details_basic':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, cardholder_name, card_number, card_number_last4, cvv, expiry_month, expiry_year, network, status, created_at FROM virtual_cards WHERE account_id = (SELECT id FROM accounts WHERE user_id = ?) ORDER BY created_at DESC");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $res = $stmt->get_result();
        $cards = [];
        while ($row = $res->fetch_assoc()) {
            $row['expiry'] = str_pad($row['expiry_month'], 2, '0', STR_PAD_LEFT) . "/" . substr($row['expiry_year'], -2);
            $cards[] = $row;
        }
        json_response("success", "User virtual cards", $cards);
        break;

    case 'get_card_details':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, cardholder_name, card_number, card_number_last4, cvv, expiry_month, expiry_year, network, status, created_at FROM virtual_cards WHERE account_id = (SELECT id FROM accounts WHERE user_id = ?) ORDER BY created_at DESC");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $res = $stmt->get_result();
        $cards = [];
        while ($row = $res->fetch_assoc()) {
            $row['expiry'] = str_pad($row['expiry_month'], 2, '0', STR_PAD_LEFT) . "/" . substr($row['expiry_year'], -2);
            $cards[] = $row;
        }
        if (count($cards) > 0) {
            json_response("success", "Card details", $cards[0]);
        } else {
            json_response("error", "No virtual card found");
        }
        break;

    case 'get_profile':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT u.id, u.full_name, u.email, u.phone, u.role, u.status, u.created_at, u.profile_picture, u.state, u.zipcode, u.occupation, u.dob, u.sex,
                                     a.account_number, a.balance, a.ledger_balance, a.currency, a.swift_code, a.routing_code, a.transfer_limit, a.account_type, a.kyc_tier
                              FROM users u LEFT JOIN accounts a ON u.id = a.user_id WHERE u.id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $profile = $stmt->get_result()->fetch_assoc();
        json_response("success", "Profile data", $profile);
        break;



    case 'get_notifications':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 20");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) { $rows[] = $row; }
        json_response("success", "Notifications", $rows);
        break;

    case 'get_notification':
        $user = require_auth();
        $id = $_GET['id'] ?? '';
        if (!$id) json_response("error", "Notification ID required");
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT * FROM notifications WHERE id = ? AND user_id = ?");
        $stmt->bind_param("ii", $id, $user['sub']);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();
        if ($res) json_response("success", "Notification details", $res);
        else json_response("error", "Notification not found");
        break;

    case 'mark_notif_read':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['id'])) json_response("error", "ID required");
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?");
        $stmt->bind_param("ii", $data['id'], $user['sub']);
        $stmt->execute();
        json_response("success", "Marked as read");
        break;

    case 'update_profile':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($_GET['full_name']) || empty($_GET['phone'])) json_response("error", "Missing fields");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE users SET full_name = ?, phone = ? WHERE id = ?");
        $stmt->bind_param("ssi", $_GET['full_name'], $_GET['phone'], $user['sub']);
        $stmt->execute();
        json_response("success", "Profile updated");
        break;

    case 'set_pin':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($_GET['pin'])) json_response("error", "PIN required");

        $db = Database::getInstance()->getConnection();
        $pin_hash = Security::hashData($_GET['pin']);
        $stmt = $db->prepare("UPDATE users SET pin_hash = ? WHERE id = ?");
        $stmt->bind_param("si", $pin_hash, $user['sub']);
        $stmt->execute();
        json_response("success", "Transaction PIN updated");
        break;

    case 'verify_pin':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $pin = $data['pin'] ?? $_GET['pin'] ?? '';
        if (empty($pin)) {
            json_response("error", "PIN is required");
        }

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT pin_hash FROM users WHERE id = ?");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $u = $stmt->get_result()->fetch_assoc();

        if (empty($u['pin_hash'])) {
            if ($pin === '1234') {
                json_response("success", "PIN verified");
            } else {
                json_response("error", "Invalid transaction PIN");
            }
        } else if (Security::verifyData($pin, $u['pin_hash'])) {
            json_response("success", "PIN verified");
        } else {
            json_response("error", "Invalid transaction PIN");
        }
        break;

    case 'freeze_card':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE virtual_cards SET status = IF(status='active', 'frozen', 'active') WHERE account_id = (SELECT id FROM accounts WHERE user_id = ?)");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        json_response("success", "Card status updated");
        break;

    case 'create_virtual_card':
    case 'save_virtual_card':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];

        $cardholder_name = trim($data['cardholder_name'] ?? '');
        $raw_card_number = preg_replace('/\s+/', '', $data['card_number'] ?? '');
        $cvv = trim($data['cvv'] ?? '');
        $expiry_month = (int)($data['expiry_month'] ?? 0);
        $expiry_year = (int)($data['expiry_year'] ?? 0);
        $network = strtolower(trim($data['network'] ?? 'visa'));

        if (empty($cvv) || $expiry_month < 1 || $expiry_month > 12 || $expiry_year < 2020) {
            json_response("error", "Please provide valid virtual card details (CVV, expiry month & year).");
        }

        if (!empty($raw_card_number) && strlen($raw_card_number) < 12) {
            json_response("error", "Please provide a valid card number.");
        }

        if (empty($cardholder_name)) {
            $cardholder_name = "Cardholder";
        }

        $last4 = $raw_card_number ? substr($raw_card_number, -4) : '****';

        $db = Database::getInstance()->getConnection();
        $stmt_acc = $db->prepare("SELECT id FROM accounts WHERE user_id = ?");
        $stmt_acc->bind_param("i", $user['sub']);
        $stmt_acc->execute();
        $acc = $stmt_acc->get_result()->fetch_assoc();

        if (!$acc) {
            json_response("error", "Account not found for user.");
        }

        $stmt = $db->prepare("INSERT INTO virtual_cards (account_id, cardholder_name, card_number, card_number_last4, cvv, expiry_month, expiry_year, network, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'active')");
        $stmt->bind_param("issssiis", $acc['id'], $cardholder_name, $raw_card_number, $last4, $cvv, $expiry_month, $expiry_year, $network);
        $stmt->execute();

        json_response("success", "Virtual card added successfully");
        break;

    case 'admin_get_virtual_cards':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT vc.*, u.full_name, u.email, u.phone, a.account_number
                           FROM virtual_cards vc
                           JOIN accounts a ON vc.account_id = a.id
                           JOIN users u ON a.user_id = u.id
                           ORDER BY vc.created_at DESC");
        $cards = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $row['expiry'] = str_pad($row['expiry_month'], 2, '0', STR_PAD_LEFT) . "/" . substr($row['expiry_year'], -2);
                $cards[] = $row;
            }
        }
        json_response("success", "All virtual cards", $cards);
        break;

    case 'admin_toggle_virtual_card_status':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['card_id'])) json_response("error", "Card ID required");

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT vc.id, vc.status, vc.card_number_last4, vc.network, u.id AS user_id, u.full_name
                               FROM virtual_cards vc
                               JOIN accounts a ON vc.account_id = a.id
                               JOIN users u ON a.user_id = u.id
                               WHERE vc.id = ?");
        $stmt->bind_param("i", $data['card_id']);
        $stmt->execute();
        $card = $stmt->get_result()->fetch_assoc();

        if (!$card) json_response("error", "Virtual card not found");

        $new_status = ($card['status'] === 'disabled') ? 'active' : 'disabled';

        $stmt = $db->prepare("UPDATE virtual_cards SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $new_status, $card['id']);
        $stmt->execute();

        $last4 = $card['card_number_last4'] ?: '****';
        if ($new_status === 'disabled') {
            $title = "Card Disabled";
            $message = "Your virtual card ending in {$last4} has been disabled by the bank and can no longer be used for payments. Please contact support for assistance.";
        } else {
            $title = "Card Re-enabled";
            $message = "Your virtual card ending in {$last4} has been re-enabled and can now be used for payments.";
        }

        $stmt = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'card_status', ?, ?)");
        $stmt->bind_param("iss", $card['user_id'], $title, $message);
        $stmt->execute();

        json_response("success", "Card " . ($new_status === 'disabled' ? 'disabled' : 'enabled'), ['status' => $new_status]);
        break;

    case 'admin_toggle_swap_protocol':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (!isset($data['user_id']) || !isset($data['required'])) json_response("error", "Missing params");

        $db = Database::getInstance()->getConnection();
        $req = $data['required'] ? 1 : 0;
        $stmt = $db->prepare("UPDATE users SET swap_protocol_required = ? WHERE id = ?");
        $stmt->bind_param("ii", $req, $data['user_id']);
        $stmt->execute();

        json_response("success", "Swap protocol status updated for user");
        break;

    case 'admin_get_custom_accounts':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT * FROM custom_accounts ORDER BY created_at DESC");
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $rows[] = $row;
            }
        }
        json_response("success", "Custom accounts list", $rows);
        break;

    case 'admin_create_custom_account':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['account_number']) || empty($data['account_name'])) {
            json_response("error", "Account number and name are required");
        }

        $db = Database::getInstance()->getConnection();
        $status = ($data['status'] ?? 'active') === 'suspended' ? 'suspended' : 'active';
        $stmt = $db->prepare("INSERT INTO custom_accounts (account_number, account_name, status) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $data['account_number'], $data['account_name'], $status);
        if ($stmt->execute()) {
            json_response("success", "Custom account created successfully");
        } else {
            json_response("error", "Failed to create custom account or account number already exists");
        }
        break;

    case 'admin_toggle_custom_account_status':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['id']) || empty($data['status'])) json_response("error", "Missing params");

        $status = $data['status'] === 'suspended' ? 'suspended' : 'active';
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE custom_accounts SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $status, $data['id']);
        $stmt->execute();

        json_response("success", "Custom account status updated");
        break;

    case 'admin_get_analytics':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();

        $stats = [];
        $stats['total_users'] = $db->query("SELECT COUNT(*) FROM users")->fetch_row()[0];
        $stats['active_accounts'] = $db->query("SELECT COUNT(*) FROM accounts WHERE status = 'active'")->fetch_row()[0];
        $stats['total_balance'] = $db->query("SELECT SUM(balance) FROM accounts")->fetch_row()[0] ?: 0;
        $stats['pending_kyc'] = $db->query("SELECT COUNT(*) FROM kyc_submissions WHERE status = 'pending'")->fetch_row()[0];

        json_response("success", "Analytics data", $stats);
        break;

    case 'admin_get_users':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT u.id, u.full_name, u.email, u.phone, u.role, u.status, u.swap_protocol_required, u.profile_picture,
                                  u.state, u.zipcode, u.occupation, u.dob, u.sex,
                                  a.account_number, a.balance, a.ledger_balance, a.kyc_tier, a.swift_code, a.routing_code, a.transfer_limit, a.currency,
                                  latest_otp.code AS latest_transfer_otp,
                                  latest_otp.used_at AS latest_transfer_otp_used_at,
                                  latest_otp.expires_at AS latest_transfer_otp_expires_at
                           FROM users u 
                           JOIN accounts a ON u.id = a.user_id 
                           LEFT JOIN (
                               SELECT o1.*
                               FROM otp_codes o1
                               INNER JOIN (
                                   SELECT user_id, MAX(id) as max_id
                                   FROM otp_codes
                                   WHERE type = 'transfer'
                                   GROUP BY user_id
                               ) o2 ON o1.id = o2.max_id
                           ) latest_otp ON u.id = latest_otp.user_id
                           ORDER BY u.created_at DESC");
        $users = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) { $users[] = $row; }
        }
        json_response("success", "User list", $users);
        break;

    case 'admin_create_user':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['full_name']) || empty($data['email']) || empty($data['phone']) || empty($data['password'])) {
            json_response("error", "Full name, email, phone, and password are required.");
        }

        $db = Database::getInstance()->getConnection();

        $stmt = $db->prepare("SELECT id FROM users WHERE email = ? OR phone = ?");
        $stmt->bind_param("ss", $data['email'], $data['phone']);
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            json_response("error", "User with this email or phone already exists.");
        }

        $password_hash = Security::hashData($data['password']);
        $state = $data['state'] ?? '';
        $zipcode = $data['zipcode'] ?? '';
        $occupation = $data['occupation'] ?? '';
        $dob = $data['dob'] ?? '';
        $sex = $data['sex'] ?? 'Male';

        $db->begin_transaction();
        try {
            $stmt = $db->prepare("INSERT INTO users (full_name, email, phone, password_hash, email_verified_at, state, zipcode, occupation, dob, sex, status) VALUES (?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, 'active')");
            $stmt->bind_param("sssssssss", $data['full_name'], $data['email'], $data['phone'], $password_hash, $state, $zipcode, $occupation, $dob, $sex);
            $stmt->execute();
            $user_id = $db->insert_id;

            $account_number = !empty($data['account_number']) ? $data['account_number'] : str_pad(random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
            $balance = isset($data['balance']) ? (float)$data['balance'] : 0.00;
            $ledger_balance = isset($data['ledger_balance']) ? (float)$data['ledger_balance'] : $balance;
            $currency = !empty($data['currency']) ? $data['currency'] : 'GBP';
            $swift_code = !empty($data['swift_code']) ? $data['swift_code'] : 'STRCGB2L';
            $routing_code = !empty($data['routing_code']) ? $data['routing_code'] : '10-20-30';
            $kyc_tier = isset($data['kyc_tier']) ? (int)$data['kyc_tier'] : 2;
            $transfer_limit = isset($data['transfer_limit']) ? (float)$data['transfer_limit'] : 200000.00;
            $account_type = !empty($data['account_type']) ? $data['account_type'] : 'Savings Account';

            $stmt_acc = $db->prepare("INSERT INTO accounts (user_id, account_number, balance, ledger_balance, currency, swift_code, routing_code, kyc_tier, transfer_limit, account_type, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active')");
            $stmt_acc->bind_param("isddsssids", $user_id, $account_number, $balance, $ledger_balance, $currency, $swift_code, $routing_code, $kyc_tier, $transfer_limit, $account_type);
            $stmt_acc->execute();

            $db->commit();
            json_response("success", "User account created successfully!", ["user_id" => $user_id, "account_number" => $account_number]);
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to create user account: " . $e->getMessage());
        }
        break;

    case 'admin_update_user_full':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id'])) {
            json_response("error", "User ID is required");
        }

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $user_id = (int)$data['user_id'];

            // Update users table
            $stmt1 = $db->prepare("UPDATE users SET full_name = ?, email = ?, phone = ?, profile_picture = ?, state = ?, zipcode = ?, occupation = ?, dob = ?, sex = ?, status = ? WHERE id = ?");
            $stmt1->bind_param("ssssssssssi",
                $data['full_name'],
                $data['email'],
                $data['phone'],
                $data['profile_picture'],
                $data['state'],
                $data['zipcode'],
                $data['occupation'],
                $data['dob'],
                $data['sex'],
                $data['status'],
                $user_id
            );
            $stmt1->execute();

            // Update accounts table
            $stmt2 = $db->prepare("UPDATE accounts SET account_number = ?, balance = ?, ledger_balance = ?, currency = ?, swift_code = ?, routing_code = ?, kyc_tier = ?, transfer_limit = ?, account_type = ? WHERE user_id = ?");
            $stmt2->bind_param("sddsssidsi",
                $data['account_number'],
                $data['balance'],
                $data['ledger_balance'],
                $data['currency'],
                $data['swift_code'],
                $data['routing_code'],
                $data['kyc_tier'],
                $data['transfer_limit'],
                $data['account_type'],
                $user_id
            );
            $stmt2->execute();

            $db->commit();
            json_response("success", "User account updated successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to update user account: " . $e->getMessage());
        }
        break;

    case 'admin_seed_transactions':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id']) || empty($data['transactions']) || !is_array($data['transactions'])) {
            json_response("error", "User ID and transactions array are required");
        }

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $user_id = (int)$data['user_id'];
            $stmt_acc = $db->prepare("SELECT id, balance FROM accounts WHERE user_id = ?");
            $stmt_acc->bind_param("i", $user_id);
            $stmt_acc->execute();
            $acc = $stmt_acc->get_result()->fetch_assoc();

            if (!$acc) {
                throw new Exception("Account not found for this user");
            }

            $current_balance = (float)$acc['balance'];

            foreach ($data['transactions'] as $tx) {
                $ref = "SEED" . time() . strtoupper(bin2hex(random_bytes(3)));
                $amount = (float)($tx['amount'] ?? 0);
                $type = ($tx['type'] === 'debit') ? 'debit' : 'credit';
                $narration = $tx['narration'] ?? $tx['description'] ?? 'Seeded Transaction';
                $created_at = !empty($tx['created_at']) ? $tx['created_at'] : (!empty($tx['date']) ? $tx['date'] : date('Y-m-d H:i:s'));

                // Ensure valid datetime format
                if (strlen($created_at) === 10) {
                    $created_at .= " " . sprintf("%02d:%02d:%02d", rand(8, 18), rand(0, 59), rand(0, 59));
                }

                $stmt_tx = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, status, created_at) VALUES (?, ?, 'adjustment', ?, ?, ?, ?, 'completed', ?)");
                $stmt_tx->bind_param("issdsss", $acc['id'], $type, $amount, $current_balance, $narration, $ref, $created_at);
                $stmt_tx->execute();
            }

            $db->commit();
            json_response("success", count($data['transactions']) . " transactions seeded successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to seed transactions: " . $e->getMessage());
        }
        break;

    case 'admin_get_kyc_queue':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT k.*, u.full_name, u.email FROM kyc_submissions k JOIN users u ON k.user_id = u.id WHERE k.status = 'pending' ORDER BY k.created_at ASC");
        $queue = [];
        while ($row = $res->fetch_assoc()) { $queue[] = $row; }
        json_response("success", "KYC Queue", $queue);
        break;

    case 'admin_get_transactions':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT t.*, u.full_name as user_name, a.account_number,
                                 cp_u.full_name as counterparty_name, cp_a.account_number as counterparty_account_number
                           FROM transactions t
                           JOIN accounts a ON t.account_id = a.id
                           JOIN users u ON a.user_id = u.id
                           LEFT JOIN accounts cp_a ON t.counterparty_account_id = cp_a.id
                           LEFT JOIN users cp_u ON cp_a.user_id = cp_u.id
                           WHERE (t.reference IS NULL OR t.reference NOT LIKE 'SEED%')
                           ORDER BY t.created_at DESC");
        $txs = [];
        while ($row = $res->fetch_assoc()) {
            if ($row['type'] === 'debit') {
                $row['sender_name'] = $row['user_name'];
                $row['sender_account'] = $row['account_number'];
                $row['recipient_name'] = $row['counterparty_name'] ?? 'System/Other';
                $row['recipient_account'] = $row['counterparty_account_number'] ?? 'N/A';
            } else {
                $row['sender_name'] = $row['counterparty_name'] ?? 'System/Other';
                $row['sender_account'] = $row['counterparty_account_number'] ?? 'N/A';
                $row['recipient_name'] = $row['user_name'];
                $row['recipient_account'] = $row['account_number'];
            }
            $txs[] = $row;
        }
        json_response("success", "Transactions", $txs);
        break;

    case 'admin_review_kyc':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['submission_id']) || empty($data['decision'])) json_response("error", "Missing fields");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("UPDATE kyc_submissions SET status = ?, reviewed_by = ?, reviewed_at = NOW(), rejection_reason = ? WHERE id = ?");
            $reason = $data['rejection_reason'] ?? null;
            $stmt->bind_param("sisi", $data['decision'], $user['sub'], $reason, $data['submission_id']);
            $stmt->execute();

            if ($data['decision'] === 'approved') {
                $stmt2 = $db->prepare("SELECT user_id, tier_requested FROM kyc_submissions WHERE id = ?");
                $stmt2->bind_param("i", $data['submission_id']);
                $stmt2->execute();
                $sub = $stmt2->get_result()->fetch_assoc();

                $stmt3 = $db->prepare("UPDATE accounts SET kyc_tier = ? WHERE user_id = ?");
                $stmt3->bind_param("ii", $sub['tier_requested'], $sub['user_id']);
                $stmt3->execute();
            }

            $db->commit();
            json_response("success", "KYC reviewed successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to review KYC: " . $e->getMessage());
        }
        break;

    case 'admin_get_aml_flags':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT f.*, t.amount, t.narration, t.reference, u.full_name as user_name
                              FROM aml_flags f
                              JOIN transactions t ON f.transaction_id = t.id
                              JOIN accounts a ON t.account_id = a.id
                              JOIN users u ON a.user_id = u.id
                              ORDER BY f.created_at DESC");
        $stmt->execute();
        $rows = [];
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        json_response("success", "AML Flags", $rows);
        break;

    case 'admin_resolve_aml_flag':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['flag_id']) || empty($data['decision'])) json_response("error", "Missing fields");

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE aml_flags SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ?");
        $stmt->bind_param("sii", $data['decision'], $user['sub'], $data['flag_id']);
        $stmt->execute();

        if ($data['decision'] === 'escalated') {
            // Freeze user account as an example action
            $stmt2 = $db->prepare("UPDATE users SET status = 'suspended' WHERE id = (SELECT user_id FROM accounts WHERE id = (SELECT account_id FROM transactions WHERE id = (SELECT transaction_id FROM aml_flags WHERE id = ?)))");
            $stmt2->bind_param("i", $data['flag_id']);
            $stmt2->execute();
        }

        json_response("success", "AML Flag resolved");
        break;

    case 'admin_adjust_balance':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id']) || !isset($data['amount']) || empty($data['type'])) {
            json_response("error", "Missing fields");
        }

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            // Get current account info
            $stmt = $db->prepare("SELECT id, balance FROM accounts WHERE user_id = ?");
            $stmt->bind_param("i", $data['user_id']);
            $stmt->execute();
            $acc = $stmt->get_result()->fetch_assoc();

            if (!$acc) throw new Exception("Account not found");

            $amount = (float)$data['amount'];
            $new_balance = ($data['type'] === 'credit') ? ($acc['balance'] + $amount) : ($acc['balance'] - $amount);

            if ($new_balance < 0) throw new Exception("Insufficient balance for deduction");

            // Update balance
            $stmt2 = $db->prepare("UPDATE accounts SET balance = ? WHERE id = ?");
            $stmt2->bind_param("di", $new_balance, $acc['id']);
            $stmt2->execute();

            // Record transaction
            $ref = "ADJ" . time() . strtoupper(bin2hex(random_bytes(3)));
            $narration = $data['narration'] ?? "Admin Adjustment";
            $stmt3 = $db->prepare("INSERT INTO transactions (account_id, type, channel, amount, balance_after, narration, reference, status) VALUES (?, ?, 'adjustment', ?, ?, ?, ?, 'completed')");
            $stmt3->bind_param("isddss", $acc['id'], $data['type'], $amount, $new_balance, $narration, $ref);
            $stmt3->execute();

            // Notify the user about the balance change
            $notif_title = ($data['type'] === 'credit' ? "Funds Added: $" : "Funds Deducted: $") . number_format($amount, 2);
            $notif_msg = ($data['type'] === 'credit' ? "An admin has added $" : "An admin has deducted $") . number_format($amount, 2) . " " . ($data['type'] === 'credit' ? "to" : "from") . " your account balance.";
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'admin_message', ?, ?)");
            $stmt_notif->bind_param("iss", $data['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Balance adjusted successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to adjust balance: " . $e->getMessage());
        }
        break;

    case 'admin_send_notification':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id']) || empty($data['title']) || empty($data['message'])) {
            json_response("error", "Missing fields");
        }

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'admin_message', ?, ?)");
        $stmt->bind_param("iss", $data['user_id'], $data['title'], $data['message']);

        if ($stmt->execute()) {
            json_response("success", "Notification sent successfully");
        } else {
            json_response("error", "Failed to send notification");
        }
        break;

    case 'admin_update_user_status':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['user_id']) || empty($data['status'])) {
            json_response("error", "Missing fields");
        }

        $valid_statuses = ['active', 'suspended', 'frozen', 'closed'];
        if (!in_array($data['status'], $valid_statuses)) {
            json_response("error", "Invalid status");
        }

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE users SET status = ? WHERE id = ?");
        $stmt->bind_param("si", $data['status'], $data['user_id']);

        if ($stmt->execute()) {
            json_response("success", "User status updated to " . $data['status']);
        } else {
            json_response("error", "Failed to update user status");
        }
        break;

    case 'get_beneficiaries':
        $user = require_auth();
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT * FROM beneficiaries WHERE user_id = ? ORDER BY created_at DESC");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) { $rows[] = $row; }
        json_response("success", "Beneficiaries", $rows);
        break;

    case 'add_beneficiary':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['account_number']) || empty($data['account_name'])) json_response("error", "Missing fields");
        
        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("INSERT INTO beneficiaries (user_id, account_number, account_name) VALUES (?, ?, ?)");
        $stmt->bind_param("iss", $user['sub'], $data['account_number'], $data['account_name']);
        $stmt->execute();
        json_response("success", "Beneficiary added");
        break;

    case 'create_swap_protocol':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        $type = $data['type'] ?? 'internal';

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("INSERT INTO swap_protocols (user_id, type, status) VALUES (?, ?, 'pending')");
        $stmt->bind_param("is", $user['sub'], $type);
        $stmt->execute();
        json_response("success", "Swap protocol initiated");
        break;

    case 'upload_swap_receipt':
        $user = require_auth();
        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['receipt_url'])) json_response("error", "Receipt URL required");

        $db = Database::getInstance()->getConnection();

        // Find existing pending swap protocol
        $stmt = $db->prepare("SELECT id, uploaded_at, attempt_count FROM swap_protocols WHERE user_id = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1");
        $stmt->bind_param("i", $user['sub']);
        $stmt->execute();
        $proto = $stmt->get_result()->fetch_assoc();

        if (!$proto) {
            $stmt = $db->prepare("INSERT INTO swap_protocols (user_id, type, status, receipt_url, uploaded_at, attempt_count) VALUES (?, 'internal', 'pending', ?, NOW(), 1)");
            $stmt->bind_param("is", $user['sub'], $data['receipt_url']);
            $stmt->execute();
        } else {
            $uploaded = strtotime($proto['uploaded_at']);
            $attempt_count = $proto['attempt_count'];
            if ($proto['uploaded_at'] && (time() - $uploaded > (5 * 3600))) {
                $attempt_count++;
            }
            $stmt = $db->prepare("UPDATE swap_protocols SET receipt_url = ?, uploaded_at = NOW(), attempt_count = ? WHERE id = ?");
            $stmt->bind_param("sii", $data['receipt_url'], $attempt_count, $proto['id']);
            $stmt->execute();
        }

        json_response("success", "Receipt uploaded successfully");
        break;

    case 'check_swap_protocol_status':
        $user = require_auth();
        $type = $_GET['type'] ?? 'internal';

        $db = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT status, receipt_url, uploaded_at, created_at, attempt_count FROM swap_protocols WHERE user_id = ? AND type = ? ORDER BY created_at DESC LIMIT 1");
        $stmt->bind_param("is", $user['sub'], $type);
        $stmt->execute();
        $res = $stmt->get_result()->fetch_assoc();

        if ($res) {
            $is_expired = false;
            if ($res['status'] === 'pending' && $res['uploaded_at']) {
                $uploaded = strtotime($res['uploaded_at']);
                if (time() - $uploaded > (5 * 3600)) {
                    $is_expired = true;
                }
            }

            if ($res['status'] === 'completed') {
                json_response("success", "Swap protocol approved", ["status" => "completed"]);
            } else {
                json_response("error", "Swap protocol pending", [
                    "status" => "pending",
                    "has_receipt" => !empty($res['receipt_url']),
                    "is_expired" => $is_expired,
                    "uploaded_at" => $res['uploaded_at'],
                    "attempt_count" => (int)$res['attempt_count']
                ]);
            }
        } else {
            json_response("error", "Swap protocol not found", ["status" => "not_found"]);
        }
        break;

    case 'admin_get_swap_protocols':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT s.*, u.full_name, u.email, a.kyc_tier
                           FROM swap_protocols s
                           JOIN users u ON s.user_id = u.id
                           JOIN accounts a ON u.id = a.user_id
                           ORDER BY s.created_at DESC");
        $rows = [];
        while ($row = $res->fetch_assoc()) { $rows[] = $row; }
        json_response("success", "Swap protocols", $rows);
        break;

    case 'admin_get_pending_deposits':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT t.id as transaction_id, t.account_id, t.amount, t.narration, t.reference, t.channel, t.status, t.created_at,
                                  a.account_number, a.balance, u.id as user_id, u.full_name, u.email,
                                  s.receipt_url
                           FROM transactions t
                           JOIN accounts a ON t.account_id = a.id
                           JOIN users u ON a.user_id = u.id
                           LEFT JOIN swap_protocols s ON u.id = s.user_id AND s.status = 'pending'
                           WHERE t.channel = 'deposit' AND t.status = 'pending'
                           ORDER BY t.created_at DESC");
        $deposits = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $deposits[] = $row;
            }
        }
        json_response("success", "Pending deposits", $deposits);
        break;

    case 'admin_approve_deposit':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.account_id, t.amount, t.status, a.user_id, a.balance FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();

            if (!$tx) throw new Exception("Deposit transaction not found");
            if ($tx['status'] !== 'pending') throw new Exception("Transaction is not pending");

            $new_balance = $tx['balance'] + $tx['amount'];

            // 1. Credit account balance
            $stmt_acc = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmt_acc->bind_param("di", $tx['amount'], $tx['account_id']);
            $stmt_acc->execute();

            // 2. Mark transaction as completed
            $stmt_tx = $db->prepare("UPDATE transactions SET status = 'completed', balance_after = ? WHERE id = ?");
            $stmt_tx->bind_param("di", $new_balance, $tx['id']);
            $stmt_tx->execute();

            // 3. Mark swap protocol completed if present
            $stmt_sp = $db->prepare("UPDATE swap_protocols SET status = 'completed', completed_at = NOW() WHERE user_id = ? AND status = 'pending'");
            $stmt_sp->bind_param("i", $tx['user_id']);
            $stmt_sp->execute();

            // 4. Send Notification
            $notif_title = "Deposit Approved: $" . number_format($tx['amount'], 2);
            $notif_msg = "Your deposit of $" . number_format($tx['amount'], 2) . " has been approved and credited to your account balance.";
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'credit', ?, ?)");
            $stmt_notif->bind_param("iss", $tx['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Deposit approved and user balance credited successfully");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to approve deposit: " . $e->getMessage());
        }
        break;

    case 'admin_reject_deposit':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.amount, t.status, a.user_id FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();

            if (!$tx) throw new Exception("Deposit transaction not found");

            // 1. Mark transaction as failed
            $stmt_tx = $db->prepare("UPDATE transactions SET status = 'failed' WHERE id = ?");
            $stmt_tx->bind_param("i", $tx['id']);
            $stmt_tx->execute();

            // 2. Send Notification
            $reason = $data['reason'] ?? "Receipt or payment details could not be verified.";
            $notif_title = "Deposit Declined: $" . number_format($tx['amount'], 2);
            $notif_msg = "Your deposit of $" . number_format($tx['amount'], 2) . " was declined. Reason: " . $reason;
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'deposit_rejected', ?, ?)");
            $stmt_notif->bind_param("iss", $tx['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Deposit declined");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to decline deposit: " . $e->getMessage());
        }
        break;

    case 'admin_get_pending_withdrawals':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT t.id as transaction_id, t.account_id, t.amount, t.narration, t.reference, t.channel, t.status, t.created_at,
                                  a.account_number, a.balance, u.id as user_id, u.full_name, u.email
                           FROM transactions t
                           JOIN accounts a ON t.account_id = a.id
                           JOIN users u ON a.user_id = u.id
                           WHERE t.channel = 'external_transfer' AND t.status = 'pending' AND t.narration LIKE 'Crypto Withdrawal%'
                           ORDER BY t.created_at DESC");
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) { $rows[] = $row; }
        }
        json_response("success", "Pending withdrawals", $rows);
        break;

    case 'admin_approve_withdrawal':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.amount, t.status, a.user_id FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();
            if (!$tx) throw new Exception("Withdrawal transaction not found");
            if ($tx['status'] !== 'pending') throw new Exception("Transaction is not pending");

            $stmt_tx = $db->prepare("UPDATE transactions SET status = 'completed' WHERE id = ?");
            $stmt_tx->bind_param("i", $tx['id']);
            $stmt_tx->execute();

            $notif_title = "Withdrawal Approved: $" . number_format($tx['amount'], 2);
            $notif_msg = "Your crypto withdrawal of $" . number_format($tx['amount'], 2) . " has been approved and sent.";
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'debit', ?, ?)");
            $stmt_notif->bind_param("iss", $tx['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Withdrawal approved");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to approve withdrawal: " . $e->getMessage());
        }
        break;

    case 'admin_reject_withdrawal':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.account_id, t.amount, t.status, a.user_id FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();
            if (!$tx) throw new Exception("Withdrawal transaction not found");
            if ($tx['status'] !== 'pending') throw new Exception("Transaction is not pending");

            // Refund the held amount back to the user balance
            $stmt_refund = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmt_refund->bind_param("di", $tx['amount'], $tx['account_id']);
            $stmt_refund->execute();

            $stmt_tx = $db->prepare("UPDATE transactions SET status = 'failed' WHERE id = ?");
            $stmt_tx->bind_param("i", $tx['id']);
            $stmt_tx->execute();

            $reason = $data['reason'] ?? "Withdrawal could not be processed.";
            $notif_title = "Withdrawal Declined: $" . number_format($tx['amount'], 2);
            $notif_msg = "Your crypto withdrawal of $" . number_format($tx['amount'], 2) . " was declined and the funds were returned to your balance. Reason: " . $reason;
            $stmt_notif = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'deposit_rejected', ?, ?)");
            $stmt_notif->bind_param("iss", $tx['user_id'], $notif_title, $notif_msg);
            $stmt_notif->execute();

            $db->commit();
            json_response("success", "Withdrawal declined and funds refunded");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to decline withdrawal: " . $e->getMessage());
        }
        break;

    case 'admin_get_pending_transfers':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $db = Database::getInstance()->getConnection();
        $res = $db->query("SELECT t.id as transaction_id, t.account_id, t.amount, t.narration, t.reference, t.status, t.created_at,
                                  a.account_number, u.id as user_id, u.full_name, u.email,
                                  cp_a.account_number as counterparty_account, cp_u.full_name as counterparty_name
                           FROM transactions t
                           JOIN accounts a ON t.account_id = a.id
                           JOIN users u ON a.user_id = u.id
                           LEFT JOIN accounts cp_a ON t.counterparty_account_id = cp_a.id
                           LEFT JOIN users cp_u ON cp_a.user_id = cp_u.id
                           WHERE t.channel = 'internal_transfer' AND t.status = 'pending' AND t.type = 'debit'
                           ORDER BY t.created_at DESC");
        $rows = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) { $rows[] = $row; }
        }
        json_response("success", "Pending transfers", $rows);
        break;

    case 'admin_approve_transfer':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.account_id, t.amount, t.reference, t.status, t.counterparty_account_id, a.user_id FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();
            if (!$tx) throw new Exception("Transfer transaction not found");
            if ($tx['status'] !== 'pending') throw new Exception("Transaction is not pending");

            $receiver_account_id = (int)$tx['counterparty_account_id'];
            $ref_c = $tx['reference'] . "_C";

            // Credit receiver balance now
            $stmt_upd = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmt_upd->bind_param("di", $tx['amount'], $receiver_account_id);
            $stmt_upd->execute();

            // Mark both transactions completed
            $stmt_tx1 = $db->prepare("UPDATE transactions SET status = 'completed' WHERE id = ?");
            $stmt_tx1->bind_param("i", $tx['id']);
            $stmt_tx1->execute();

            // update receiver credit tx balance_after to reflect credited balance
            $stmt_bal = $db->prepare("SELECT balance FROM accounts WHERE id = ?");
            $stmt_bal->bind_param("i", $receiver_account_id);
            $stmt_bal->execute();
            $rb = $stmt_bal->get_result()->fetch_assoc();
            $stmt_upd2 = $db->prepare("UPDATE transactions SET status = 'completed', balance_after = ? WHERE reference = ? AND status = 'pending'");
            $stmt_upd2->bind_param("ds", $rb['balance'], $ref_c);
            $stmt_upd2->execute();

            // Notify sender
            $notif_title_s = "Transfer Approved: $" . number_format($tx['amount'], 2);
            $notif_msg_s = "Your transfer of $" . number_format($tx['amount'], 2) . " has been approved.";
            $stmt_notif_s = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'debit', ?, ?)");
            $stmt_notif_s->bind_param("iss", $tx['user_id'], $notif_title_s, $notif_msg_s);
            $stmt_notif_s->execute();

            // Notify receiver
            $stmt_ru = $db->prepare("SELECT user_id FROM accounts WHERE id = ?");
            $stmt_ru->bind_param("i", $receiver_account_id);
            $stmt_ru->execute();
            $ru = $stmt_ru->get_result()->fetch_assoc();
            $notif_title_r = "Transfer Received: $" . number_format($tx['amount'], 2);
            $notif_msg_r = "You have received $" . number_format($tx['amount'], 2) . " (transfer approved).";
            $stmt_notif_r = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'credit', ?, ?)");
            $stmt_notif_r->bind_param("iss", $ru['user_id'], $notif_title_r, $notif_msg_r);
            $stmt_notif_r->execute();

            $db->commit();
            json_response("success", "Transfer approved");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to approve transfer: " . $e->getMessage());
        }
        break;

    case 'admin_reject_transfer':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['transaction_id'])) json_response("error", "Transaction ID is required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("SELECT t.id, t.account_id, t.amount, t.reference, t.status, t.counterparty_account_id, a.user_id FROM transactions t JOIN accounts a ON t.account_id = a.id WHERE t.id = ?");
            $stmt->bind_param("i", $data['transaction_id']);
            $stmt->execute();
            $tx = $stmt->get_result()->fetch_assoc();
            if (!$tx) throw new Exception("Transfer transaction not found");
            if ($tx['status'] !== 'pending') throw new Exception("Transaction is not pending");

            $receiver_account_id = (int)$tx['counterparty_account_id'];
            $ref_c = $tx['reference'] . "_C";

            // Refund held amount to sender
            $stmt_refund = $db->prepare("UPDATE accounts SET balance = balance + ? WHERE id = ?");
            $stmt_refund->bind_param("di", $tx['amount'], $tx['account_id']);
            $stmt_refund->execute();

            // Mark both transactions failed
            $stmt_tx1 = $db->prepare("UPDATE transactions SET status = 'failed' WHERE id = ?");
            $stmt_tx1->bind_param("i", $tx['id']);
            $stmt_tx1->execute();

            $stmt_tx2 = $db->prepare("UPDATE transactions SET status = 'failed' WHERE reference = ? AND status = 'pending'");
            $stmt_tx2->bind_param("s", $ref_c);
            $stmt_tx2->execute();

            $reason = $data['reason'] ?? "Transfer could not be processed.";

            // Notify sender
            $notif_title_s = "Transfer Declined: $" . number_format($tx['amount'], 2);
            $notif_msg_s = "Your transfer of $" . number_format($tx['amount'], 2) . " was declined and the funds were returned. Reason: " . $reason;
            $stmt_notif_s = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'debit', ?, ?)");
            $stmt_notif_s->bind_param("iss", $tx['user_id'], $notif_title_s, $notif_msg_s);
            $stmt_notif_s->execute();

            // Notify receiver
            $stmt_ru = $db->prepare("SELECT user_id FROM accounts WHERE id = ?");
            $stmt_ru->bind_param("i", $receiver_account_id);
            $stmt_ru->execute();
            $ru = $stmt_ru->get_result()->fetch_assoc();
            $notif_title_r = "Incoming Transfer Cancelled: $" . number_format($tx['amount'], 2);
            $notif_msg_r = "The pending transfer of $" . number_format($tx['amount'], 2) . " was cancelled by the bank.";
            $stmt_notif_r = $db->prepare("INSERT INTO notifications (user_id, type, title, message) VALUES (?, 'credit', ?, ?)");
            $stmt_notif_r->bind_param("iss", $ru['user_id'], $notif_title_r, $notif_msg_r);
            $stmt_notif_r->execute();

            $db->commit();
            json_response("success", "Transfer declined and funds refunded");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to decline transfer: " . $e->getMessage());
        }
        break;

    case 'admin_complete_swap_protocol':
        $user = require_auth();
        if ($user['role'] !== 'admin' && $user['role'] !== 'super_admin') json_response("error", "Forbidden");

        $data = json_decode(file_get_contents("php://input"), true) ?? [];
        if (empty($data['protocol_id'])) json_response("error", "Protocol ID required");

        $db = Database::getInstance()->getConnection();
        $db->begin_transaction();
        try {
            $stmt = $db->prepare("UPDATE swap_protocols SET status = 'completed', completed_at = NOW() WHERE id = ?");
            $stmt->bind_param("i", $data['protocol_id']);
            $stmt->execute();

            // If it's an internal swap, maybe upgrade tier?
            // The existing memory says it's used for Tier 1 users to perform transfers.
            // Requirement says: "when the user the user details is shown, it prompts the user about the swap protocol again independent of the user tier untill the admin approves the swap protocol"

            $stmt_get = $db->prepare("SELECT user_id, type FROM swap_protocols WHERE id = ?");
            $stmt_get->bind_param("i", $data['protocol_id']);
            $stmt_get->execute();
            $proto = $stmt_get->get_result()->fetch_assoc();

            if ($proto && $proto['type'] === 'internal') {
                $stmt_up = $db->prepare("UPDATE accounts SET kyc_tier = GREATEST(kyc_tier, 2) WHERE user_id = ?");
                $stmt_up->bind_param("i", $proto['user_id']);
                $stmt_up->execute();
            }

            $db->commit();
            json_response("success", "Swap protocol approved");
        } catch (Exception $e) {
            $db->rollback();
            json_response("error", "Failed to approve swap protocol");
        }
        break;

    case 'get_external_banks':
       $banks = [
    ["id" => 1, "name" => "Industrial and Commercial Bank of China (ICBC)"],
    ["id" => 2, "name" => "China Construction Bank"],
    ["id" => 3, "name" => "Agricultural Bank of China"],
    ["id" => 4, "name" => "Bank of China"],
    ["id" => 5, "name" => "Sberbank (Russia)"],
    ["id" => 6, "name" => "VTB Bank (Russia)"],
    ["id" => 7, "name" => "Gazprombank (Russia)"],
    ["id" => 8, "name" => "Mitsubishi UFJ Financial Group (Japan)"],
    ["id" => 9, "name" => "Sumitomo Mitsui Financial Group (Japan)"],
    ["id" => 10, "name" => "Mizuho Financial Group (Japan)"],
    ["id" => 11, "name" => "Bank of Communications (China)"],
    ["id" => 12, "name" => "Postal Savings Bank of China"],
    ["id" => 13, "name" => "China Merchants Bank"],
    ["id" => 14, "name" => "Industrial Bank (China)"],
    ["id" => 15, "name" => "Shanghai Pudong Development Bank"],
    ["id" => 16, "name" => "China CITIC Bank"],
    ["id" => 17, "name" => "Alfa-Bank (Russia)"],
    ["id" => 18, "name" => "Rosselkhozbank (Russian Agricultural Bank)"],
    ["id" => 19, "name" => "Bank Otkritie (Russia)"],
    ["id" => 20, "name" => "Tinkoff Bank (Russia)"],
    ["id" => 21, "name" => "State Bank of India"],
    ["id" => 22, "name" => "HDFC Bank (India)"],
    ["id" => 23, "name" => "ICICI Bank (India)"],
    ["id" => 24, "name" => "DBS Bank (Singapore)"],
    ["id" => 25, "name" => "OCBC Bank (Singapore)"],
    ["id" => 26, "name" => "United Overseas Bank (Singapore)"],
    ["id" => 27, "name" => "Maybank (Malaysia)"],
    ["id" => 28, "name" => "CIMB Bank (Malaysia)"],
    ["id" => 29, "name" => "Public Bank Berhad (Malaysia)"],
    ["id" => 30, "name" => "Kasikornbank (Thailand)"],
    ["id" => 31, "name" => "Siam Commercial Bank (Thailand)"],
    ["id" => 32, "name" => "Bangkok Bank (Thailand)"],
    ["id" => 33, "name" => "Vietcombank (Vietnam)"],
    ["id" => 34, "name" => "Joint Stock Commercial Bank for Investment and Development of Vietnam (BIDV)"],
    ["id" => 35, "name" => "Bank Central Asia (Indonesia)"],
    ["id" => 36, "name" => "Bank Mandiri (Indonesia)"],
    ["id" => 37, "name" => "Bank Rakyat Indonesia"],
    ["id" => 38, "name" => "Kookmin Bank (South Korea)"],
    ["id" => 39, "name" => "Shinhan Bank (South Korea)"],
    ["id" => 40, "name" => "Hana Bank (South Korea)"],
    ["id" => 41, "name" => "Woori Bank (South Korea)"],
    ["id" => 42, "name" => "Cathay United Bank (Taiwan)"],
    ["id" => 43, "name" => "CTBC Bank (Taiwan)"],
    ["id" => 44, "name" => "Bank of Taiwan"],
    ["id" => 45, "name" => "BDO Unibank (Philippines)"],
    ["id" => 46, "name" => "Metropolitan Bank and Trust Company (Philippines)"],
    ["id" => 47, "name" => "Bank of the Philippine Islands"],
    ["id" => 48, "name" => "Habib Bank (Pakistan)"],
    ["id" => 49, "name" => "National Bank of Pakistan"],
    ["id" => 50, "name" => "MCB Bank (Pakistan)"],
    ["id" => 51, "name" => "Bank of Ceylon (Sri Lanka)"],
    ["id" => 52, "name" => "Commercial Bank of Ceylon"],
    ["id" => 53, "name" => "Sonali Bank (Bangladesh)"],
    ["id" => 54, "name" => "Islami Bank Bangladesh"],
    ["id" => 55, "name" => "Promsvyazbank (Russia)"],
    ["id" => 56, "name" => "Raiffeisenbank Russia"],
    ["id" => 57, "name" => "Sovcombank (Russia)"],
    ["id" => 58, "name" => "Bank Saint Petersburg (Russia)"],
    ["id" => 59, "name" => "Ping An Bank (China)"],
    ["id" => 60, "name" => "Huaxia Bank (China)"],
    ["id" => 61, "name" => "China Minsheng Bank"],
    ["id" => 62, "name" => "China Everbright Bank"],
    ["id" => 63, "name" => "Bank of Beijing"],
    ["id" => 64, "name" => "Bank of Shanghai"],
    ["id" => 65, "name" => "Bank of Nanjing"],
    ["id" => 66, "name" => "Bank of Ningbo"],
    ["id" => 67, "name" => "Zheshang Bank (China)"],
    ["id" => 68, "name" => "Shengjing Bank (China)"],
    ["id" => 69, "name" => "Bank of Chongqing"],
    ["id" => 70, "name" => "Bank of Chengdu"],
    ["id" => 71, "name" => "Resona Holdings (Japan)"],
    ["id" => 72, "name" => "Fukuoka Financial Group (Japan)"],
    ["id" => 73, "name" => "Chiba Bank (Japan)"],
    ["id" => 74, "name" => "Bank of Yokohama (Japan)"],
    ["id" => 75, "name" => "Shizuoka Bank (Japan)"],
    ["id" => 76, "name" => "Axis Bank (India)"],
    ["id" => 77, "name" => "Punjab National Bank (India)"],
    ["id" => 78, "name" => "Bank of Baroda (India)"],
    ["id" => 79, "name" => "Canara Bank (India)"],
    ["id" => 80, "name" => "Union Bank of India"],
    ["id" => 81, "name" => "Industrial Bank of Korea"],
    ["id" => 82, "name" => "Nonghyup Bank (South Korea)"],
    ["id" => 83, "name" => "Busan Bank (South Korea)"],
    ["id" => 84, "name" => "Daegu Bank (South Korea)"],
    ["id" => 85, "name" => "Standard Chartered Korea"],
    ["id" => 86, "name" => "Krung Thai Bank (Thailand)"],
    ["id" => 87, "name" => "TMBThanachart Bank (Thailand)"],
    ["id" => 88, "name" => "Bank of Ayudhya (Thailand)"],
    ["id" => 89, "name" => "RHB Bank (Malaysia)"],
    ["id" => 90, "name" => "AmBank (Malaysia)"],
    ["id" => 91, "name" => "Hong Leong Bank (Malaysia)"],
    ["id" => 92, "name" => "Alliance Bank (Malaysia)"],
    ["id" => 93, "name" => "Bank Negara Indonesia"],
    ["id" => 94, "name" => "Bank Danamon (Indonesia)"],
    ["id" => 95, "name" => "Bank Permata (Indonesia)"],
    ["id" => 96, "name" => "Bank Syariah Indonesia"],
    ["id" => 97, "name" => "VietinBank (Vietnam)"],
    ["id" => 98, "name" => "Military Commercial Joint Stock Bank (Vietnam)"],
    ["id" => 99, "name" => "Techcombank (Vietnam)"],
    ["id" => 100, "name" => "Sacombank (Vietnam)"],
    ["id" => 101, "name" => "Rosbank (Russia)"],
    ["id" => 102, "name" => "Uralsib Bank (Russia)"],
    ["id" => 103, "name" => "Bank of Hangzhou (China)"],
    ["id" => 104, "name" => "Bank of Suzhou (China)"],
    ["id" => 105, "name" => "Bank of Guiyang (China)"]
];

        json_response("success", "Banks fetched", $banks);
        break;

    case 'logout':
        $token = $_COOKIE['refresh_token'] ?? '';
        if ($token) {
            $db = Database::getInstance()->getConnection();
            $token_hash = hash('sha256', $token);
            $stmt = $db->prepare("UPDATE sessions SET revoked_at = NOW() WHERE token_hash = ?");
            $stmt->bind_param("s", $token_hash);
            $stmt->execute();
        }
        setcookie("refresh_token", "", time() - 3600, "/");
        json_response("success", "Logged out");
        break;

    default:
        json_response("error", "Invalid action specified.");
        break;
}
