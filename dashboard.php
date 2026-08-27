<?php
session_start();
require 'db.php';

// SECURITY CHECK: If there is no active session, kick them out to the login page
if (!isset($_SESSION['user_id'])) {
    header("Location: auth.php");
    exit();
}

$user_name = $_SESSION['name'];
$user_id   = (int)$_SESSION['user_id'];
$message   = '';

function ok($text) { return "<div class='alert alert-success'>$text</div>"; }
function err($text) { return "<div class='alert alert-error'>$text</div>"; }
function e($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }

// ---- CSRF protection helpers ----
function csrf_token() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}
function csrf_check() {
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
        http_response_code(403);
        die("Invalid security token. Please go back, refresh the page and try again.");
    }
}

// ---- Profile loader (reused after updates so the form always shows fresh data) ----
function load_profile($conn, $user_id) {
    $profile = ['Name' => '', 'Email' => '', 'Phone' => '', 'Address' => ''];
    $stmt = $conn->prepare("SELECT Name, Email, Phone, Address FROM Users WHERE User_ID = ?");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $stmt->bind_result($p_name, $p_email, $p_phone, $p_address);
    $stmt->fetch();
    $stmt->close();
    return ['Name' => $p_name, 'Email' => $p_email, 'Phone' => $p_phone, 'Address' => $p_address];
}

$profile = load_profile($conn, $user_id);

// Load the user's bank account (if assigned)
// NOTE: 'SYS-00000' is the internal system ledger and is never a customer account.
$account = null;
$balance = '0.00';
$account_num = "Pending Account Assignment";
$account_type = "---";
$account_status = "---";

$stmt = $conn->prepare("SELECT * FROM Accounts WHERE User_ID = ? AND Account_ID != 'SYS-00000' ORDER BY Current_Balance DESC");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$res = $stmt->get_result();
if ($res && $res->num_rows > 0) {
    $account = $res->fetch_assoc();
    $balance       = $account['Current_Balance'];
    $account_num   = $account['Account_ID'];
    $account_type  = $account['Account_Type'];
    $account_status = $account['Status'];
}
$stmt->close();

$view = isset($_GET['view']) ? $_GET['view'] : 'overview';

// ============================================================
// FORM HANDLING
// ============================================================
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_check();

    // 1. TRANSFER FUNDS
    if (isset($_POST['transfer_funds'])) {
        if (!$account) {
            $message = err("You don't have a bank account yet. Please contact the bank admin to assign one.");
        } elseif ($account_status !== 'Active') {
            $message = err("Your account is inactive. Please contact support.");
        } else {
            $receiver = preg_replace('/[^A-Za-z0-9-]/', '', trim($_POST['receiver_account']));
            $amount_str = trim($_POST['amount']);
            $amount_val = (float)$amount_str;
            $balance_val = (float)$balance;

            $errors = [];
            if (empty($receiver)) $errors[] = "Receiver account number is required.";
            if ($receiver === $account_num) $errors[] = "You cannot transfer funds to your own account.";
            if ($receiver === 'SYS-00000') $errors[] = "Transfers to the system account are not allowed.";
            if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $amount_str) || $amount_val <= 0) $errors[] = "Amount must be a valid positive number with up to 2 decimal places.";
            if ($amount_val > $balance_val) $errors[] = "Insufficient balance for this transfer.";

            if (count($errors) > 0) {
                $message = err(implode("<br>", $errors));
            } else {
                // Verify receiver exists and is active
                $chk = $conn->prepare("SELECT Account_ID FROM Accounts WHERE Account_ID = ? AND Status = 'Active'");
                $chk->bind_param("s", $receiver);
                $chk->execute();
                $chk->store_result();
                if ($chk->num_rows == 0) {
                    $message = err("Receiver account not found or is inactive. Please check the account number.");
                } else {
                    // Atomic debit (only succeeds with enough balance on an active account)
                    $deduct = $conn->prepare("UPDATE Accounts SET Current_Balance = Current_Balance - ? WHERE Account_ID = ? AND Current_Balance >= ? AND Status = 'Active'");
                    $deduct->bind_param("sss", $amount_str, $account_num, $amount_str);

                    // Credit the receiver
                    $credit = $conn->prepare("UPDATE Accounts SET Current_Balance = Current_Balance + ? WHERE Account_ID = ?");
                    $credit->bind_param("ss", $amount_str, $receiver);

                    // Log the transaction
                    $log = $conn->prepare("INSERT INTO Transactions (Sender_Account, Receiver_Account, Amount, Transaction_Type, Status) VALUES (?, ?, ?, 'Transfer', 'Completed')");
                    $log->bind_param("sss", $account_num, $receiver, $amount_str);

                    $conn->begin_transaction();
                    try {
                        $deduct->execute();
                        if ($deduct->affected_rows != 1) {
                            throw new Exception("Insufficient balance or your account is inactive.");
                        }
                        $credit->execute();
                        if ($credit->errno) {
                            throw new Exception("Failed to credit the receiver account.");
                        }
                        $log->execute();
                        if ($log->errno) {
                            throw new Exception("Failed to record the transaction.");
                        }
                        $conn->commit();
                        // Refresh the displayed balance from the database
                        $bq = $conn->prepare("SELECT Current_Balance FROM Accounts WHERE Account_ID = ?");
                        $bq->bind_param("s", $account_num);
                        $bq->execute();
                        $bq->bind_result($new_bal);
                        $bq->fetch();
                        $bq->close();
                        if ($new_bal !== null) { $balance = $new_bal; }
                        $message = ok("৳" . number_format($amount_val, 2) . " transferred to <strong>" . e($receiver) . "</strong> successfully.");
                    } catch (Exception $e) {
                        $conn->rollback();
                        $message = err("Transfer failed: " . $e->getMessage());
                    }
                }
                $chk->close();
            }
        }
    }

    // 1b. WITHDRAW FUNDS
    if (isset($_POST['withdraw_funds'])) {
        if (!$account) {
            $message = err("You don't have a bank account yet. Please contact the bank admin to assign one.");
        } elseif ($account_status !== 'Active') {
            $message = err("Your account is inactive. Please contact support.");
        } else {
            $amount_str = trim($_POST['amount']);
            $amount_val = (float)$amount_str;
            $balance_val = (float)$balance;

            $errors = [];
            if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $amount_str) || $amount_val <= 0) $errors[] = "Amount must be a valid positive number with up to 2 decimal places.";
            if ($amount_val > $balance_val) $errors[] = "Insufficient balance for this withdrawal.";

            if (count($errors) > 0) {
                $message = err(implode("<br>", $errors));
            } else {
                // Atomic debit (only succeeds with enough balance on an active account)
                $debit = $conn->prepare("UPDATE Accounts SET Current_Balance = Current_Balance - ? WHERE Account_ID = ? AND Current_Balance >= ? AND Status = 'Active'");
                $debit->bind_param("sss", $amount_str, $account_num, $amount_str);

                // Log the withdrawal (money returns to the system ledger)
                $log = $conn->prepare("INSERT INTO Transactions (Sender_Account, Receiver_Account, Amount, Transaction_Type, Status) VALUES (?, 'SYS-00000', ?, 'Withdrawal', 'Completed')");
                $log->bind_param("ss", $account_num, $amount_str);

                $conn->begin_transaction();
                try {
                    $debit->execute();
                    if ($debit->affected_rows != 1) {
                        throw new Exception("Insufficient balance or your account is inactive.");
                    }
                    $log->execute();
                    if ($log->errno) {
                        throw new Exception("Failed to record the withdrawal.");
                    }
                    $conn->commit();
                    // Refresh the displayed balance
                    $bq = $conn->prepare("SELECT Current_Balance FROM Accounts WHERE Account_ID = ?");
                    $bq->bind_param("s", $account_num);
                    $bq->execute();
                    $bq->bind_result($new_bal);
                    $bq->fetch();
                    $bq->close();
                    if ($new_bal !== null) { $balance = $new_bal; }
                    $message = ok("৳" . number_format($amount_val, 2) . " withdrawn successfully.");
                } catch (Exception $e) {
                    $conn->rollback();
                    $message = err("Withdrawal failed: " . $e->getMessage());
                }
            }
        }
    }

    // 2. UPDATE PROFILE
    if (isset($_POST['update_profile'])) {
        $name    = trim($_POST['profile_name']);
        $email   = trim($_POST['profile_email']);
        $phone   = trim($_POST['profile_phone']);
        $address = trim($_POST['profile_address']);

        $errors = [];
        if (strlen($name) < 3) $errors[] = "Full Name must be at least 3 characters long.";
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Invalid email format. Please include an '@' and a valid domain.";
        if (!preg_match("/^[0-9]{11}$/", $phone)) $errors[] = "Contact number must be exactly 11 digits (e.g., 01712345678).";
        if (empty($address)) $errors[] = "Address cannot be empty.";

        if (count($errors) > 0) {
            $message = err(implode("<br>", $errors));
        } else {
            $dup = $conn->prepare("SELECT User_ID FROM Users WHERE Email = ? AND User_ID != ?");
            $dup->bind_param("si", $email, $user_id);
            $dup->execute();
            $dup->store_result();
            if ($dup->num_rows > 0) {
                $message = err("That email is already registered to another account.");
            } else {
                $upd = $conn->prepare("UPDATE Users SET Name = ?, Email = ?, Phone = ?, Address = ? WHERE User_ID = ?");
                $upd->bind_param("ssssi", $name, $email, $phone, $address, $user_id);
                $upd->execute();
                if ($upd->errno == 0) {
                    $_SESSION['name'] = $name;
                    $user_name = $name;
                    $profile = load_profile($conn, $user_id); // refresh form values
                    $message = ok("Profile updated successfully.");
                } else {
                    $message = err("Database error while updating your profile.");
                }
            }
            $dup->close();
        }
    }

    // 3. CHANGE PASSWORD
    if (isset($_POST['change_password'])) {
        $current = $_POST['current_password'];
        $new     = $_POST['new_password'];
        $confirm = $_POST['new_password_confirm'];

        $pw = $conn->prepare("SELECT Password_Hash FROM Users WHERE User_ID = ?");
        $pw->bind_param("i", $user_id);
        $pw->execute();
        $pw->bind_result($hash);
        $pw->fetch();
        $pw->close();

        $errors = [];
        if (!password_verify($current, $hash)) $errors[] = "Current password is incorrect.";
        if (strlen($new) < 8) $errors[] = "New password must be at least 8 characters long.";
        if (!preg_match('/[A-Z]/', $new)) $errors[] = "New password must contain at least one uppercase letter.";
        if (!preg_match('/[^a-zA-Z0-9]/', $new)) $errors[] = "New password must contain at least one special character (e.g., @, #, $, %).";
        if ($new !== $confirm) $errors[] = "New passwords do not match.";

        if (count($errors) > 0) {
            $message = err(implode("<br>", $errors));
        } else {
            $new_hash = password_hash($new, PASSWORD_BCRYPT);
            $upd = $conn->prepare("UPDATE Users SET Password_Hash = ? WHERE User_ID = ?");
            $upd->bind_param("si", $new_hash, $user_id);
            $upd->execute();
            $message = $upd->errno == 0 ? ok("Password changed successfully.") : err("Database error while changing your password.");
        }
    }
}

// Recent transactions for the overview (only when an account exists)
$recent = [];
if ($account) {
    $esc = $conn->real_escape_string($account_num);
    $r = $conn->query("SELECT * FROM Transactions WHERE Sender_Account = '$esc' OR Receiver_Account = '$esc' ORDER BY Timestamp DESC LIMIT 8");
    if ($r !== false) {
        while ($row = $r->fetch_assoc()) { $recent[] = $row; }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Dashboard | Bank Ashkona</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, sans-serif; }
        :root { --primary: #0a2540; --secondary: #24b47e; --bg: #f4f7f6; --text: #333; --danger: #e25950; }

        html, body { overflow-x: hidden; width: 100%; }
        body { background-color: var(--bg); color: var(--text); display: flex; flex-direction: column; min-height: 100vh; }

        .sidebar { width: 100%; background-color: var(--primary); color: white; padding: 20px; display: flex; flex-direction: column; }
        .sidebar h2 { margin-bottom: 20px; font-size: 1.5rem; text-align: center; border-bottom: 1px solid #ffffff40; padding-bottom: 10px; color: var(--secondary); }
        .nav-links { list-style: none; flex-grow: 1; display: flex; flex-direction: column; gap: 8px; }
        .nav-links li { background-color: #ffffff10; border-radius: 5px; transition: 0.3s; }
        .nav-links li.active { border-left: 4px solid var(--secondary); background-color: rgba(255,255,255,0.05); }
        .nav-links li a { color: white; text-decoration: none; display: block; padding: 12px; font-weight: bold; }
        .nav-links li:hover { background-color: #ffffff20; }

        .main { width: 100%; padding: 20px; }
        .header { margin-bottom: 20px; border-bottom: 2px solid #ccc; padding-bottom: 10px; display: flex; flex-direction: column; gap: 10px; }

        .balance-card { background: linear-gradient(135deg, var(--primary), #1a6db5); color: white; padding: 25px; border-radius: 10px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); margin-bottom: 25px; }
        .balance-card h3 { font-weight: 400; margin-bottom: 8px; opacity: 0.9; }
        .balance-card h1 { font-size: 2.4rem; letter-spacing: 1px; }
        .balance-meta { margin-top: 10px; font-size: 0.9rem; opacity: 0.9; display: flex; flex-wrap: wrap; gap: 15px; }

        .panel { background: white; padding: 25px; border-radius: 10px; box-shadow: 0 4px 10px rgba(0,0,0,0.05); margin-bottom: 25px; }
        .panel h2 { margin-bottom: 20px; color: var(--primary); }

        .alert { padding: 12px; border-radius: 6px; margin-bottom: 20px; text-align: center; font-weight: bold; }
        .alert-success { color: var(--secondary); background: #e8f8f2; }
        .alert-error { color: var(--danger); background: #fceceb; }

        .form-group { margin-bottom: 18px; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: #555; }
        .form-group input { width: 100%; padding: 12px; border: 1px solid #ccc; border-radius: 6px; font-size: 1rem; transition: border 0.3s; }
        .form-group input:focus { outline: none; border-color: var(--secondary); }

        .btn { padding: 12px 24px; border: none; border-radius: 6px; font-weight: bold; cursor: pointer; transition: 0.3s; }
        .btn-primary { background: var(--primary); color: white; }
        .btn-primary:hover { background: #12304f; }
        .btn-secondary { background: var(--secondary); color: white; }
        .btn-secondary:hover { background: #1e996a; }

        .badge { font-weight: bold; padding: 5px 10px; border-radius: 4px; font-size: 0.85rem; display: inline-block; }
        .badge-blue { color: var(--primary); background: #eef2f5; }
        .badge-green { color: var(--secondary); background: #e8f8f2; }
        .badge-red { color: white; background: var(--danger); }
        .badge-gray { color: #666; background: #eee; }

        .table-responsive { width: 100%; overflow-x: auto; background: white; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); margin-top: 15px; }
        table { width: 100%; border-collapse: collapse; min-width: 650px; }
        th, td { padding: 14px; text-align: left; border-bottom: 1px solid #eee; vertical-align: middle; }
        th { background-color: var(--primary); color: white; }
        tr:hover { background-color: #f9f9f9; }

        .settings-grid { display: grid; grid-template-columns: 1fr; gap: 25px; }
        .settings-grid .panel { margin-bottom: 0; }

        .muted { color: #999; }
        .notice { background: #fff8e1; border: 1px solid #f0d264; color: #7a6a00; padding: 14px; border-radius: 6px; margin-bottom: 20px; }

        @media (min-width: 768px) {
            body { flex-direction: row; }
            .sidebar { width: 250px; min-height: 100vh; }
            .main { flex: 1; padding: 40px; }
            .header { flex-direction: row; justify-content: space-between; align-items: flex-end; }
            .settings-grid { grid-template-columns: 1fr 1fr; }
        }
    </style>
</head>
<body>

    <div class="sidebar">
        <h2>Bank Ashkona</h2>
        <ul class="nav-links">
            <li><a href="home.php">🏠 Home</a></li>
            <li class="<?= $view == 'overview' ? 'active' : '' ?>"><a href="dashboard.php?view=overview">Dashboard</a></li>
            <li class="<?= $view == 'transfer' ? 'active' : '' ?>"><a href="dashboard.php?view=transfer">Transfer Funds</a></li>
            <li class="<?= $view == 'withdraw' ? 'active' : '' ?>"><a href="dashboard.php?view=withdraw">Withdraw Funds</a></li>
            <li class="<?= $view == 'history' ? 'active' : '' ?>"><a href="dashboard.php?view=history">Transaction History</a></li>
            <li class="<?= $view == 'statement' ? 'active' : '' ?>"><a href="dashboard.php?view=statement">Monthly Statement</a></li>
            <li class="<?= $view == 'settings' ? 'active' : '' ?>"><a href="dashboard.php?view=settings">Settings</a></li>
            <li style="margin-top: auto; background-color: var(--danger);"><a href="logout.php">Secure Logout</a></li>
        </ul>
    </div>

    <div class="main">
        <div class="header">
            <div>
                <h2>Welcome back, <?php echo htmlspecialchars($user_name); ?>!</h2>
                <p>Account: <strong><?php echo htmlspecialchars($account_num); ?></strong></p>
            </div>
            <h3 style="color: var(--primary); text-transform: uppercase;"><?php echo htmlspecialchars($view); ?></h3>
        </div>

        <?= $message ?>

        <?php if (!$account): ?>
            <div class="notice">
                <strong>No bank account assigned yet.</strong> Your funds transfer and transaction history will be available once the bank admin assigns an account to you.
            </div>
        <?php endif; ?>

        <?php
        // ==========================================
        // VIEW: OVERVIEW
        // ==========================================
        if ($view == 'overview'): ?>
            <div class="balance-card">
                <h3>Available Balance</h3>
                <h1>৳ <?php echo number_format($balance, 2); ?></h1>
                <?php if ($account): ?>
                <div class="balance-meta">
                    <span>Type: <strong><?php echo $account_type; ?></strong></span>
                    <span>Status:
                        <?php if ($account_status == 'Active'): ?>
                            <strong style="color: #69f0ae;">Active</strong>
                        <?php else: ?>
                            <strong style="color: #ff8a80;">Inactive</strong>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>
            </div>

            <div class="panel">
                <h2>Recent Transactions</h2>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr><th>Date &amp; Time</th><th>Type</th><th>Counterparty</th><th>Direction</th><th>Amount</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                            <?php if (count($recent) > 0): ?>
                                <?php foreach ($recent as $tx): ?>
                                <tr>
                                    <td style="color: #666; font-size: 0.9rem;"><?php echo date('M d, Y h:i A', strtotime($tx['Timestamp'])); ?></td>
                                    <td>
                                        <?php if ($tx['Transaction_Type'] == 'Deposit'): ?>📥 Deposit
                                        <?php elseif ($tx['Transaction_Type'] == 'Transfer'): ?>🔄 Transfer
                                        <?php else: ?>📤 Withdrawal<?php endif; ?>
                                    </td>
                                    <td><?php echo ($tx['Sender_Account'] == $account_num) ? $tx['Receiver_Account'] : $tx['Sender_Account']; ?></td>
                                    <td>
                                        <?php if ($tx['Sender_Account'] == $account_num): ?>
                                            <span class="badge badge-red">Sent</span>
                                        <?php else: ?>
                                            <span class="badge badge-green">Received</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-weight: bold;">
                                        <?php echo ($tx['Sender_Account'] == $account_num) ? '- ' : '+ '; ?>৳ <?php echo number_format($tx['Amount'], 2); ?>
                                    </td>
                                    <td><span class="badge badge-green"><?php echo $tx['Status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="6" class="muted" style="text-align: center;">No transactions yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

        <?php
        // ==========================================
        // VIEW: TRANSFER FUNDS
        // ==========================================
        elseif ($view == 'transfer'): ?>
            <div class="panel" style="max-width: 560px;">
                <h2>Transfer Funds</h2>
                <?php if (!$account): ?>
                    <p class="muted">You need an assigned bank account before you can transfer funds.</p>
                <?php elseif ($account_status !== 'Active'): ?>
                    <p class="muted">Your account is currently inactive. Please contact support to reactivate it.</p>
                <?php else: ?>
                    <p style="margin-bottom: 20px; color: #555;">
                        Available balance: <strong>৳ <?php echo number_format($balance, 2); ?></strong>
                    </p>
                    <form method="POST" action="dashboard.php?view=transfer">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                        <div class="form-group">
                            <label>Receiver Account Number</label>
                            <input type="text" name="receiver_account" required placeholder="e.g. AC-10002" autocomplete="off">
                        </div>
                        <div class="form-group">
                            <label>Amount (৳)</label>
                            <input type="number" name="amount" min="0.01" step="0.01" required placeholder="0.00">
                        </div>
                        <button type="submit" name="transfer_funds" class="btn btn-secondary">Transfer Now</button>
                    </form>
                <?php endif; ?>
            </div>

        <?php
        // ==========================================
        // VIEW: WITHDRAW FUNDS
        // ==========================================
        elseif ($view == 'withdraw'): ?>
            <div class="panel" style="max-width: 560px;">
                <h2>Withdraw Funds</h2>
                <?php if (!$account): ?>
                    <p class="muted">You need an assigned bank account before you can withdraw funds.</p>
                <?php elseif ($account_status !== 'Active'): ?>
                    <p class="muted">Your account is currently inactive. Please contact support to reactivate it.</p>
                <?php else: ?>
                    <p style="margin-bottom: 20px; color: #555;">
                        Available balance: <strong>৳ <?php echo number_format((float)$balance, 2); ?></strong>
                    </p>
                    <form method="POST" action="dashboard.php?view=withdraw">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                        <div class="form-group">
                            <label>Amount to Withdraw (৳)</label>
                            <input type="number" name="amount" min="0.01" step="0.01" required placeholder="0.00">
                        </div>
                        <button type="submit" name="withdraw_funds" class="btn btn-secondary">Withdraw Now</button>
                    </form>
                <?php endif; ?>
            </div>

        <?php
        // ==========================================
        // VIEW: TRANSACTION HISTORY
        // ==========================================
        elseif ($view == 'history'): ?>
            <?php if ($account): ?>
                <?php
                $esc = $conn->real_escape_string($account_num);
                $h = $conn->query("SELECT * FROM Transactions WHERE Sender_Account = '$esc' OR Receiver_Account = '$esc' ORDER BY Timestamp DESC");
                $h = ($h === false) ? false : $h;
                ?>
                <h3 style="color: var(--primary); margin-bottom: 5px;">Full Transaction History</h3>
                <div class="table-responsive">
                    <table>
                        <thead>
                            <tr><th>#</th><th>Date &amp; Time</th><th>Type</th><th>Counterparty</th><th>Direction</th><th>Amount</th><th>Status</th></tr>
                        </thead>
                        <tbody>
                            <?php if ($h !== false && $h->num_rows > 0): ?>
                                <?php while ($tx = $h->fetch_assoc()): ?>
                                <tr>
                                    <td>#<?php echo $tx['Transaction_ID']; ?></td>
                                    <td style="color: #666; font-size: 0.9rem;"><?php echo date('M d, Y h:i A', strtotime($tx['Timestamp'])); ?></td>
                                    <td>
                                        <?php if ($tx['Transaction_Type'] == 'Deposit'): ?>📥 Deposit
                                        <?php elseif ($tx['Transaction_Type'] == 'Transfer'): ?>🔄 Transfer
                                        <?php else: ?>📤 Withdrawal<?php endif; ?>
                                    </td>
                                    <td><?php echo ($tx['Sender_Account'] == $account_num) ? $tx['Receiver_Account'] : $tx['Sender_Account']; ?></td>
                                    <td>
                                        <?php if ($tx['Sender_Account'] == $account_num): ?>
                                            <span class="badge badge-red">Sent</span>
                                        <?php else: ?>
                                            <span class="badge badge-green">Received</span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="font-weight: bold;">
                                        <?php echo ($tx['Sender_Account'] == $account_num) ? '- ' : '+ '; ?>৳ <?php echo number_format($tx['Amount'], 2); ?>
                                    </td>
                                    <td><span class="badge badge-green"><?php echo $tx['Status']; ?></span></td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="7" class="muted" style="text-align: center;">No transactions found.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="panel"><p class="muted">No transactions available until an account is assigned to you.</p></div>
            <?php endif; ?>

        <?php
        // ==========================================
        // VIEW: MONTHLY BANKING STATEMENT
        // ==========================================
        elseif ($view == 'statement'):
            if (!$account) {
                echo "<div class='panel'><p class='muted'>No statements available until an account is assigned to you.</p></div>";
            } else {
                $month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
                if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');
                $dt = new DateTime($month . '-01');
                $start = $dt->format('Y-m-d 00:00:00');
                $end_dt = (clone $dt)->modify('+1 month');
                $end = $end_dt->format('Y-m-d 00:00:00');
                $month_label = $dt->format('F Y');

                // Money in during the month
                $income = 0; $expense = 0; $net_since = 0;
                $q = $conn->prepare("SELECT COALESCE(SUM(Amount),0) FROM Transactions WHERE Receiver_Account = ? AND Timestamp >= ? AND Timestamp < ? AND Status = 'Completed'");
                $q->bind_param("sss", $account_num, $start, $end);
                $q->execute(); $q->bind_result($income); $q->fetch(); $q->close();

                // Money out during the month
                $q = $conn->prepare("SELECT COALESCE(SUM(Amount),0) FROM Transactions WHERE Sender_Account = ? AND Timestamp >= ? AND Timestamp < ? AND Status = 'Completed'");
                $q->bind_param("sss", $account_num, $start, $end);
                $q->execute(); $q->bind_result($expense); $q->fetch(); $q->close();

                // Net movement from the start of the selected month until now
                $q = $conn->prepare("SELECT COALESCE(SUM(CASE WHEN Receiver_Account = ? THEN Amount ELSE 0 END),0) - COALESCE(SUM(CASE WHEN Sender_Account = ? THEN Amount ELSE 0 END),0) FROM Transactions WHERE (Sender_Account = ? OR Receiver_Account = ?) AND Timestamp >= ? AND Status = 'Completed'");
                $q->bind_param("sssss", $account_num, $account_num, $account_num, $account_num, $start);
                $q->execute(); $q->bind_result($net_since); $q->fetch(); $q->close();

                $current_bal = (float)$balance;
                $opening = $current_bal - (float)$net_since;
                $closing = $opening + (float)$income - (float)$expense;

                // Counterparty breakdown: received from
                $recv = $conn->prepare("SELECT Sender_Account AS counterparty, COUNT(*) AS cnt, SUM(Amount) AS total FROM Transactions WHERE Receiver_Account = ? AND Timestamp >= ? AND Timestamp < ? AND Status = 'Completed' GROUP BY Sender_Account ORDER BY total DESC");
                $recv->bind_param("sss", $account_num, $start, $end);
                $recv->execute(); $recv_res = $recv->get_result();

                // Counterparty breakdown: sent to
                $sent = $conn->prepare("SELECT Receiver_Account AS counterparty, COUNT(*) AS cnt, SUM(Amount) AS total FROM Transactions WHERE Sender_Account = ? AND Timestamp >= ? AND Timestamp < ? AND Status = 'Completed' GROUP BY Receiver_Account ORDER BY total DESC");
                $sent->bind_param("sss", $account_num, $start, $end);
                $sent->execute(); $sent_res = $sent->get_result();

                // All monthly transactions in detail
                $q = $conn->prepare("SELECT * FROM Transactions WHERE (Sender_Account = ? OR Receiver_Account = ?) AND Timestamp >= ? AND Timestamp < ? ORDER BY Timestamp DESC");
                $q->bind_param("ssss", $account_num, $account_num, $start, $end);
                $q->execute(); $det = $q->get_result();
        ?>
                <h3 style="color: var(--primary); margin-bottom: 15px;">Monthly Banking Statement — <?= $month_label ?></h3>

                <form method="GET" action="dashboard.php" style="display: flex; align-items: center; gap: 10px; margin-bottom: 20px; flex-wrap: wrap;">
                    <input type="hidden" name="view" value="statement">
                    <label style="font-weight: 600; color: #555;">Select month:</label>
                    <input type="month" name="month" value="<?= $month ?>" style="padding: 9px 12px; border: 1px solid #ccc; border-radius: 6px;">
                    <button type="submit" class="btn btn-secondary" style="padding: 9px 18px;">View Statement</button>
                </form>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px; margin-bottom: 25px;">
                    <div style="background: #eef2f5; border-radius: 10px; padding: 20px; text-align: center;">
                        <div style="color: #666; font-size: 0.9rem;">Opening Balance</div>
                        <div style="font-size: 1.4rem; font-weight: bold; color: var(--primary);">৳ <?= number_format($opening, 2) ?></div>
                    </div>
                    <div style="background: #e8f8f2; border-radius: 10px; padding: 20px; text-align: center;">
                        <div style="color: #666; font-size: 0.9rem;">Money In (Received)</div>
                        <div style="font-size: 1.4rem; font-weight: bold; color: var(--secondary);">+ ৳ <?= number_format((float)$income, 2) ?></div>
                    </div>
                    <div style="background: #fceceb; border-radius: 10px; padding: 20px; text-align: center;">
                        <div style="color: #666; font-size: 0.9rem;">Money Out (Sent / Withdrawn)</div>
                        <div style="font-size: 1.4rem; font-weight: bold; color: var(--danger);">- ৳ <?= number_format((float)$expense, 2) ?></div>
                    </div>
                    <div style="background: linear-gradient(135deg, var(--primary), #1a6db5); border-radius: 10px; padding: 20px; text-align: center; color: white;">
                        <div style="opacity: 0.85; font-size: 0.9rem;">Closing Balance</div>
                        <div style="font-size: 1.4rem; font-weight: bold;">৳ <?= number_format($closing, 2) ?></div>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 25px;">
                    <div class="panel">
                        <h2>Received From</h2>
                        <div class="table-responsive">
                            <table>
                                <thead><tr><th>From</th><th>Count</th><th>Total</th></tr></thead>
                                <tbody>
                                    <?php if ($recv_res !== false && $recv_res->num_rows > 0): ?>
                                        <?php while ($row = $recv_res->fetch_assoc()): ?>
                                        <tr>
                                            <td><?= e($row['counterparty']) == 'SYS-00000' ? '🏦 System / Deposit' : e($row['counterparty']) ?></td>
                                            <td><?= $row['cnt'] ?></td>
                                            <td style="font-weight: bold; color: var(--secondary);">+ ৳ <?= number_format((float)$row['total'], 2) ?></td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr><td colspan="3" class="muted" style="text-align:center;">No money received this month.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="panel">
                        <h2>Sent To</h2>
                        <div class="table-responsive">
                            <table>
                                <thead><tr><th>To</th><th>Count</th><th>Total</th></tr></thead>
                                <tbody>
                                    <?php if ($sent_res !== false && $sent_res->num_rows > 0): ?>
                                        <?php while ($row = $sent_res->fetch_assoc()): ?>
                                        <tr>
                                            <td><?= e($row['counterparty']) == 'SYS-00000' ? '🏦 System / Withdrawal' : e($row['counterparty']) ?></td>
                                            <td><?= $row['cnt'] ?></td>
                                            <td style="font-weight: bold; color: var(--danger);">- ৳ <?= number_format((float)$row['total'], 2) ?></td>
                                        </tr>
                                        <?php endwhile; ?>
                                    <?php else: ?>
                                        <tr><td colspan="3" class="muted" style="text-align:center;">No money sent this month.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="panel">
                    <h2>All Transactions — <?= $month_label ?></h2>
                    <div class="table-responsive">
                        <table>
                            <thead><tr><th>#</th><th>Date &amp; Time</th><th>Type</th><th>Counterparty</th><th>Direction</th><th>Amount</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php if ($det !== false && $det->num_rows > 0): ?>
                                    <?php while ($tx = $det->fetch_assoc()): ?>
                                    <tr>
                                        <td>#<?= $tx['Transaction_ID'] ?></td>
                                        <td style="color: #666; font-size: 0.9rem;"><?= date('M d, Y h:i A', strtotime($tx['Timestamp'])) ?></td>
                                        <td>
                                            <?php if ($tx['Transaction_Type'] == 'Deposit'): ?>📥 Deposit
                                            <?php elseif ($tx['Transaction_Type'] == 'Transfer'): ?>🔄 Transfer
                                            <?php else: ?>📤 Withdrawal<?php endif; ?>
                                        </td>
                                        <td><?= ($tx['Sender_Account'] == $account_num) ? e($tx['Receiver_Account']) : e($tx['Sender_Account']) ?></td>
                                        <td>
                                            <?php if ($tx['Sender_Account'] == $account_num): ?>
                                                <span class="badge badge-red">Sent</span>
                                            <?php else: ?>
                                                <span class="badge badge-green">Received</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="font-weight: bold;">
                                            <?= ($tx['Sender_Account'] == $account_num) ? '- ' : '+ '; ?>৳ <?= number_format((float)$tx['Amount'], 2) ?>
                                        </td>
                                        <td><span class="badge badge-green"><?= e($tx['Status']) ?></span></td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="7" class="muted" style="text-align:center;">No transactions in <?= $month_label ?>.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
        <?php   }
        ?>

        <?php
        // ==========================================
        // VIEW: SETTINGS
        // ==========================================
        elseif ($view == 'settings'): ?>
            <div class="settings-grid">
                <div class="panel">
                    <h2>Personal Information</h2>
                    <form method="POST" action="dashboard.php?view=settings">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                        <div class="form-group">
                            <label>Full Name</label>
                            <input type="text" name="profile_name" required minlength="3" value="<?php echo htmlspecialchars($profile['Name']); ?>">
                        </div>
                        <div class="form-group">
                            <label>Email Address</label>
                            <input type="email" name="profile_email" required value="<?php echo htmlspecialchars($profile['Email']); ?>">
                        </div>
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="tel" name="profile_phone" required pattern="[0-9]{11}" title="Enter exactly 11 digits (e.g. 01712345678)" value="<?php echo htmlspecialchars($profile['Phone']); ?>">
                        </div>
                        <div class="form-group">
                            <label>Address</label>
                            <input type="text" name="profile_address" required value="<?php echo htmlspecialchars($profile['Address']); ?>">
                        </div>
                        <button type="submit" name="update_profile" class="btn btn-primary">Save Changes</button>
                    </form>
                </div>

                <div class="panel">
                    <h2>Change Password</h2>
                    <form method="POST" action="dashboard.php?view=settings">
                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                        <div class="form-group">
                            <label>Current Password</label>
                            <input type="password" name="current_password" required autocomplete="current-password">
                        </div>
                        <div class="form-group">
                            <label>New Password</label>
                            <input type="password" name="new_password" required minlength="8" placeholder="Min 8 chars, 1 uppercase, 1 symbol">
                        </div>
                        <div class="form-group">
                            <label>Confirm New Password</label>
                            <input type="password" name="new_password_confirm" required minlength="8">
                        </div>
                        <button type="submit" name="change_password" class="btn btn-primary">Update Password</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>

    </div>

</body>
</html>
