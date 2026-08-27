<?php
session_start();
require 'db.php';

// STRICT SECURITY CHECK
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    header("Location: logout.php");
    exit();
}

$admin_name = $_SESSION['name'];
$message = "";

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

// --- ROUTING ENGINE ---
$view = isset($_GET['view']) ? $_GET['view'] : 'overview';

// --- ACTION HANDLING ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_check();

    // 1. Assign Account Action
    if (isset($_POST['assign_account'])) {
        $target_user_id = (int)$_POST['target_user_id'];

        // Make sure the target user actually exists and is a Customer
        $user_chk = $conn->prepare("SELECT User_ID FROM Users WHERE User_ID = ? AND Role = 'Customer'");
        $user_chk->bind_param("i", $target_user_id);
        $user_chk->execute();
        $user_chk->store_result();
        if ($user_chk->num_rows == 0) {
            $message = "<div class='alert alert-error'>Error: Customer not found.</div>";
        } else {
            $user_chk->close();

            // Check the user does not already own an account
            $check = $conn->prepare("SELECT Account_ID FROM Accounts WHERE User_ID = ?");
            $check->bind_param("i", $target_user_id);
            $check->execute();
            $check->store_result();
            if ($check->num_rows > 0) {
                $message = "<div class='alert alert-error'>Error: User already has an account.</div>";
            } else {
                $check->close();

                // Generate a unique account ID (retry on collision)
                $new_account_id = '';
                $insert = null;
                for ($i = 0; $i < 5; $i++) {
                    $new_account_id = "AC-" . rand(10000, 99999);
                    $insert = $conn->prepare("INSERT INTO Accounts (Account_ID, User_ID, Current_Balance, Account_Type) VALUES (?, ?, 500.00, 'Savings')");
                    $insert->bind_param("si", $new_account_id, $target_user_id);
                    if ($insert->execute()) {
                        break;
                    }
                    $insert->close();
                    $new_account_id = '';
                }

                if ($new_account_id !== '') {
                    // Log the opening ৳500.00 bonus as a system deposit so statements stay consistent
                    $log = $conn->prepare("INSERT INTO Transactions (Sender_Account, Receiver_Account, Amount, Transaction_Type, Status) VALUES ('SYS-00000', ?, 500.00, 'Deposit', 'Completed')");
                    $log->bind_param("s", $new_account_id);
                    $log->execute();
                    $message = "<div class='alert alert-success'>Account <strong>" . e($new_account_id) . "</strong> assigned with a ৳500.00 bonus.</div>";
                } else {
                    $message = "<div class='alert alert-error'>Error: Could not assign an account. Please try again.</div>";
                }
            }
        }
    }

    // 2. Deposit Action
    if (isset($_POST['deposit_funds'])) {
        $target_account = preg_replace('/[^A-Za-z0-9-]/', '', trim($_POST['target_account']));
        $amount_str = trim($_POST['deposit_amount']);
        $amount_val = (float)$amount_str;

        if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $amount_str) || $amount_val <= 0) {
            $message = "<div class='alert alert-error'>Amount must be a valid positive number with up to 2 decimal places.</div>";
        } elseif ($target_account === 'SYS-00000') {
            $message = "<div class='alert alert-error'>Deposits into the system ledger account are not allowed.</div>";
        } else {
            // Verify the target account exists
            $chk = $conn->prepare("SELECT Account_ID FROM Accounts WHERE Account_ID = ?");
            $chk->bind_param("s", $target_account);
            $chk->execute();
            $chk->store_result();

            if ($chk->num_rows == 0) {
                $message = "<div class='alert alert-error'>Error: Account $target_account does not exist.</div>";
            } else {
                $chk->close();

                $update = $conn->prepare("UPDATE Accounts SET Current_Balance = Current_Balance + ? WHERE Account_ID = ?");
                $update->bind_param("ss", $amount_str, $target_account);
                $log = $conn->prepare("INSERT INTO Transactions (Sender_Account, Receiver_Account, Amount, Transaction_Type, Status) VALUES ('SYS-00000', ?, ?, 'Deposit', 'Completed')");
                $log->bind_param("ss", $target_account, $amount_str);

                // Deposit + audit log are atomic
                $conn->begin_transaction();
                try {
                    $update->execute();
                    if ($update->affected_rows != 1) {
                        throw new Exception("Failed to update the account balance.");
                    }
                    $log->execute();
                    if ($log->errno) {
                        throw new Exception("Failed to record the deposit.");
                    }
                    $conn->commit();
                    $message = "<div class='alert alert-success'>Successfully deposited ৳" . number_format($amount_val, 2) . " into " . e($target_account) . ".</div>";
                } catch (Exception $ex) {
                    $conn->rollback();
                    $message = "<div class='alert alert-error'>Deposit failed: " . $ex->getMessage() . "</div>";
                }
            }
        }
    }

    // 3. Toggle Account Status Action (The Kill Switch)
    if (isset($_POST['toggle_status'])) {
        $target_account = preg_replace('/[^A-Za-z0-9-]/', '', trim($_POST['target_account']));
        $new_status = $_POST['new_status'];

        // Only allow valid enum values (prevents arbitrary status injection)
        if (!in_array($new_status, ['Active', 'Inactive'], true)) {
            $message = "<div class='alert alert-error'>Invalid status value.</div>";
        } elseif ($target_account === 'SYS-00000') {
            $message = "<div class='alert alert-error'>The system ledger account cannot be deactivated.</div>";
        } else {
            $update = $conn->prepare("UPDATE Accounts SET Status = ? WHERE Account_ID = ?");
            $update->bind_param("ss", $new_status, $target_account);
            $update->execute();
            if ($update->errno) {
                $message = "<div class='alert alert-error'>Database Error: " . $conn->error . "</div>";
            } elseif ($update->affected_rows != 1) {
                $message = "<div class='alert alert-error'>Account not found.</div>";
            } else {
                $status_color = $new_status == 'Active' ? 'success' : 'error';
                $message = "<div class='alert alert-$status_color'>Account <strong>" . e($target_account) . "</strong> has been marked as " . e($new_status) . ".</div>";
            }
        }
    }

    // 4. Update Card Request Status
    if (isset($_POST['update_card_status'])) {
        $req_id = (int)$_POST['request_id'];
        $new_status = $_POST['new_status'];
        if (!in_array($new_status, ['Pending', 'Approved', 'Rejected'], true)) {
            $message = "<div class='alert alert-error'>Invalid status value.</div>";
        } else {
            $upd = $conn->prepare("UPDATE card_requests SET Status = ? WHERE Request_ID = ?");
            $upd->bind_param("si", $new_status, $req_id);
            $upd->execute();
            if ($upd->errno) {
                $message = "<div class='alert alert-error'>Database Error: " . $conn->error . "</div>";
            } elseif ($upd->affected_rows != 1) {
                $message = "<div class='alert alert-error'>Card request not found.</div>";
            } else {
                $message = "<div class='alert alert-success'>Card request #" . $req_id . " has been marked as " . e($new_status) . ".</div>";
            }
        }
    }

    // 5. Update Loan Request Status (+ auto-disburse on Approval)
    if (isset($_POST['update_loan_status'])) {
        $req_id = (int)$_POST['request_id'];
        $new_status = $_POST['new_status'];
        if (!in_array($new_status, ['Pending', 'Approved', 'Rejected'], true)) {
            $message = "<div class='alert alert-error'>Invalid status value.</div>";
        } else {
            $q = $conn->prepare("SELECT User_ID, Loan_Amount, Status, Disbursed_At FROM loan_requests WHERE Request_ID = ?");
            $q->bind_param("i", $req_id);
            $q->execute();
            $res = $q->get_result();
            if ($res->num_rows == 0) {
                $message = "<div class='alert alert-error'>Loan request not found.</div>";
            } else {
                $req = $res->fetch_assoc();

                if ($new_status === 'Rejected' && $req['Disbursed_At'] !== null) {
                    $message = "<div class='alert alert-error'>This loan has already been disbursed and cannot be rejected.</div>";
                }
                elseif ($new_status === 'Approved' && $req['Status'] !== 'Approved' && $req['Disbursed_At'] === null) {
                    $acc_q = $conn->prepare("SELECT Account_ID FROM Accounts WHERE User_ID = ? AND Status = 'Active'");
                    $acc_q->bind_param("i", $req['User_ID']);
                    $acc_q->execute();
                    $acc_res = $acc_q->get_result();

                    if ($acc_res->num_rows == 0) {
                        $upd = $conn->prepare("UPDATE loan_requests SET Status = 'Approved' WHERE Request_ID = ?");
                        $upd->bind_param("i", $req_id);
                        $upd->execute();
                        $message = "<div class='alert alert-success'>Loan request #" . $req_id . " approved. No active account linked — funds will be disbursed once an account is assigned.</div>";
                    } else {
                        $target_account = $acc_res->fetch_assoc()['Account_ID'];
                        $amount_str = $req['Loan_Amount'];
                        $amount_val = (float)$amount_str;

                        $conn->begin_transaction();
                        try {
                            $upd_bal = $conn->prepare("UPDATE Accounts SET Current_Balance = Current_Balance + ? WHERE Account_ID = ?");
                            $upd_bal->bind_param("ss", $amount_str, $target_account);
                            $upd_bal->execute();
                            if ($upd_bal->affected_rows != 1) throw new Exception("Failed to credit the loan amount.");

                            $log = $conn->prepare("INSERT INTO Transactions (Sender_Account, Receiver_Account, Amount, Transaction_Type, Status) VALUES ('SYS-00000', ?, ?, 'Deposit', 'Completed')");
                            $log->bind_param("ss", $target_account, $amount_str);
                            $log->execute();
                            if ($log->errno) throw new Exception("Failed to record the disbursement.");

                            $upd = $conn->prepare("UPDATE loan_requests SET Status = 'Approved', Disbursed_At = NOW() WHERE Request_ID = ?");
                            $upd->bind_param("i", $req_id);
                            $upd->execute();
                            if ($upd->affected_rows != 1) throw new Exception("Failed to update the loan request status.");

                            $conn->commit();
                            $message = "<div class='alert alert-success'>Loan request #" . $req_id . " approved — ৳" . number_format($amount_val, 2) . " disbursed to " . e($target_account) . ".</div>";
                        } catch (Exception $ex) {
                            $conn->rollback();
                            $message = "<div class='alert alert-error'>Loan disbursement failed: " . e($ex->getMessage()) . "</div>";
                        }
                    }
                }
                else {
                    $upd = $conn->prepare("UPDATE loan_requests SET Status = ? WHERE Request_ID = ?");
                    $upd->bind_param("si", $new_status, $req_id);
                    $upd->execute();
                    if ($upd->errno) {
                        $message = "<div class='alert alert-error'>Database Error: " . $conn->error . "</div>";
                    } elseif ($upd->affected_rows != 1) {
                        $message = "<div class='alert alert-error'>No change — loan request is already " . e($new_status) . ".</div>";
                    } else {
                        $message = "<div class='alert alert-success'>Loan request #" . $req_id . " has been marked as " . e($new_status) . ".</div>";
                    }
                }
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <!-- CRITICAL VIEWPORT TAG FOR MOBILE -->
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Dashboard | Bank Ashkona</title>
    <style>
        /* =========================================
           1. UNIVERSAL NO-SCROLL RESET
           ========================================= */
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, sans-serif; }
        :root { --primary: #0a2540; --secondary: #24b47e; --bg: #f4f7f6; --text: #333; --danger: #e25950; }
        
        html, body { 
            overflow-x: hidden; 
            width: 100%; 
        }

        /* =========================================
           2. MOBILE-FIRST BASE STYLES (Stacked)
           ========================================= */
        body { 
            background-color: var(--bg); 
            color: var(--text); 
            display: flex; 
            flex-direction: column; /* Stack sidebar on top of main content on phones */
            min-height: 100vh; 
        }
        
        .sidebar { 
            width: 100%; /* Full width on phones */
            background-color: var(--primary); 
            color: white; 
            padding: 20px; 
            display: flex; 
            flex-direction: column; 
        }
        .sidebar h2 { margin-bottom: 20px; font-size: 1.5rem; text-align: center; border-bottom: 1px solid #ffffff40; padding-bottom: 10px; color: var(--secondary); }
        
        .nav-links { list-style: none; flex-grow: 1; display: flex; flex-direction: column; gap: 8px; }
        .nav-links li { background-color: #ffffff10; border-radius: 5px; transition: 0.3s; }
        .nav-links li.active { border-left: 4px solid var(--secondary); background-color: rgba(255,255,255,0.05); }
        .nav-links li a { color: white; text-decoration: none; display: block; padding: 12px; font-weight: bold; }
        .nav-links li:hover { background-color: #ffffff20; }
        
        .main { 
            width: 100%; 
            padding: 20px; 
        }
        .header { 
            margin-bottom: 20px; 
            border-bottom: 2px solid #ccc; 
            padding-bottom: 10px; 
            display: flex; 
            flex-direction: column; /* Stack header text on phones */
            gap: 10px; 
        }
        
        /* Responsive Table Container (Allows swiping left/right on mobile) */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            background: white;
            border-radius: 8px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.05);
            margin-top: 15px;
        }

        table { width: 100%; border-collapse: collapse; min-width: 700px; /* Forces swipe instead of squishing text */ }
        th, td { padding: 15px; text-align: left; border-bottom: 1px solid #eee; vertical-align: middle; }
        th { background-color: var(--primary); color: white; }
        tr:hover { background-color: #f9f9f9; }
        
        /* UI Utilities */
        .alert { padding: 10px; border-radius: 5px; margin-bottom: 20px; text-align: center; font-weight: bold; }
        .alert-success { color: var(--secondary); background: #e8f8f2; }
        .alert-error { color: var(--danger); background: #fceceb; }
        
        .badge { font-weight: bold; padding: 5px 10px; border-radius: 4px; font-size: 0.9rem; display: inline-block; }
        .badge-blue { color: var(--primary); background: #eef2f5; }
        .badge-green { color: var(--secondary); background: #e8f8f2; }
        .badge-red { color: white; background: var(--danger); }
        
        .action-form { display: flex; gap: 10px; align-items: center; margin: 0; }
        .action-form input[type="number"] { padding: 8px; border: 1px solid #ccc; border-radius: 4px; width: 90px; }
        .btn-small { padding: 8px 12px; border: none; border-radius: 4px; cursor: pointer; font-weight: bold; color: white; transition: 0.2s; white-space: nowrap; }
        .btn-primary { background: var(--primary); }
        .btn-secondary { background: var(--secondary); }
        .btn-danger { background: var(--danger); }

        /* =========================================
           3. DESKTOP SHIFT (Side-by-Side Layout)
           ========================================= */
        @media (min-width: 768px) {
            body { 
                flex-direction: row; /* Switch back to side-by-side */
            }
            .sidebar { 
                width: 250px; /* Lock sidebar width */
                min-height: 100vh; 
            }
            .main { 
                flex: 1; /* Main takes remaining space */
                padding: 40px; 
            }
            .header {
                flex-direction: row; /* Put header text side-by-side */
                justify-content: space-between;
                align-items: flex-end;
            }
        }
    </style>
</head>
<body>

    <div class="sidebar">
        <h2>Admin Console</h2>
        <ul class="nav-links">
            <li><a href="home.php">🏠 Home</a></li>
            <li class="<?= $view == 'overview' ? 'active' : '' ?>"><a href="?view=overview">Overview</a></li>
            <li class="<?= $view == 'manage' ? 'active' : '' ?>"><a href="?view=manage">Manage Accounts</a></li>
            <li class="<?= $view == 'requests' ? 'active' : '' ?>"><a href="?view=requests">Card &amp; Loan Requests</a></li>
            <li class="<?= $view == 'logs' ? 'active' : '' ?>"><a href="?view=logs">System Logs</a></li>
            <li style="margin-top: auto; background-color: var(--danger);"><a href="logout.php">Secure Logout</a></li>
        </ul>
    </div>

    <div class="main">
        <div class="header">
            <div>
                <h2>Authorized Access: <?php echo htmlspecialchars($admin_name); ?></h2>
                <p>System Status: Active</p>
            </div>
            <h3 style="color: var(--primary); text-transform: uppercase;"><?php echo $view; ?></h3>
        </div>

        <?= $message ?>

        <?php 
        // ==========================================
        // VIEW: OVERVIEW
        // ==========================================
        if ($view == 'overview'): 
            $sql = "SELECT Users.User_ID, Users.Name, Users.Email, Accounts.Account_ID, Accounts.Current_Balance 
                    FROM Users LEFT JOIN Accounts ON Users.User_ID = Accounts.User_ID 
                    WHERE Users.Role = 'Customer' ORDER BY Users.Created_At DESC";
            $customers = $conn->query($sql);
        ?>
            <h3>User & Account Assignment</h3>
            <div class="table-responsive"> <!-- Wrap table for mobile swiping -->
                <table>
                    <thead><tr><th>User ID</th><th>Name</th><th>Account Number</th><th>Balance</th><th>Actions</th></tr></thead>
                    <tbody>
                        <?php while($row = $customers->fetch_assoc()): ?>
                        <tr>
                            <td><?php echo $row['User_ID']; ?></td>
                            <td><?php echo htmlspecialchars($row['Name']); ?></td>
                            <?php if(!empty($row['Account_ID'])): ?>
                                <td><span class="badge badge-blue"><?php echo $row['Account_ID']; ?></span></td>
                                <td style="font-weight: bold;">৳ <?php echo number_format($row['Current_Balance'], 2); ?></td>
                                <td>
                                    <form method="POST" action="admin_dashboard.php?view=overview" class="action-form">
                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                        <input type="hidden" name="target_account" value="<?php echo $row['Account_ID']; ?>">
                                        <input type="number" name="deposit_amount" min="0.01" step="0.01" placeholder="Amount" required>
                                        <button type="submit" name="deposit_funds" class="btn-small btn-primary">Deposit</button>
                                    </form>
                                </td>
                            <?php else: ?>
                                <td style="color: #999;">Pending</td><td style="color: #999;">---</td>
                                <td>
                                    <form method="POST" action="admin_dashboard.php?view=overview" class="action-form">
                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                        <input type="hidden" name="target_user_id" value="<?php echo $row['User_ID']; ?>">
                                        <button type="submit" name="assign_account" class="btn-small btn-secondary">Assign Account</button>
                                    </form>
                                </td>
                            <?php endif; ?>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>

        <?php 
        // ==========================================
        // VIEW: MANAGE ACCOUNTS 
        // ==========================================
        elseif ($view == 'manage'): 
            $sql = "SELECT a.Account_ID, a.Account_Type, a.Current_Balance, a.Status, u.Name 
                    FROM Accounts a JOIN Users u ON a.User_ID = u.User_ID 
                    WHERE a.Account_ID != 'SYS-00000' ORDER BY a.Account_ID ASC";
            $accounts = $conn->query($sql);
        ?>
            <h3>Active Bank Accounts Directory</h3>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>Account Number</th><th>Owner Name</th><th>Account Type</th><th>Current Balance</th><th>Status</th><th>Access Control</th></tr></thead>
                    <tbody>
                        <?php while($row = $accounts->fetch_assoc()): ?>
                        <tr>
                            <td><span class="badge badge-blue"><?php echo $row['Account_ID']; ?></span></td>
                            <td><?php echo htmlspecialchars($row['Name']); ?></td>
                            <td><?php echo $row['Account_Type']; ?></td>
                            <td style="font-weight: bold; color: var(--secondary);">৳ <?php echo number_format($row['Current_Balance'], 2); ?></td>
                            
                            <td>
                                <?php if($row['Status'] == 'Active'): ?>
                                    <span class="badge badge-green">Active</span>
                                <?php else: ?>
                                    <span class="badge badge-red">Inactive</span>
                                <?php endif; ?>
                            </td>
                            
                            <td>
                                <form method="POST" action="admin_dashboard.php?view=manage" style="margin: 0;">
                                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                    <input type="hidden" name="target_account" value="<?php echo $row['Account_ID']; ?>">
                                    <?php if($row['Status'] == 'Active'): ?>
                                        <input type="hidden" name="new_status" value="Inactive">
                                        <button type="submit" name="toggle_status" class="btn-small btn-danger">Deactivate</button>
                                    <?php else: ?>
                                        <input type="hidden" name="new_status" value="Active">
                                        <button type="submit" name="toggle_status" class="btn-small btn-secondary">Reactivate</button>
                                    <?php endif; ?>
                                </form>
                            </td>
                        </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            </div>

        <?php 
        // ==========================================
        // VIEW: CARD & LOAN REQUESTS
        // ==========================================
        elseif ($view == 'requests'): 
            $card_q = "SELECT cr.*, u.Email AS User_Email, u.Name AS User_Name FROM card_requests cr JOIN users u ON cr.User_ID = u.User_ID ORDER BY cr.Created_At DESC";
            $cards = $conn->query($card_q);
            $loan_q = "SELECT lr.*, u.Email AS User_Email, u.Name AS User_Name FROM loan_requests lr JOIN users u ON lr.User_ID = u.User_ID ORDER BY lr.Created_At DESC";
            $loans = $conn->query($loan_q);
        ?>
            <h3>Card Requests</h3>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>Req #</th><th>Customer</th><th>Type / Variant</th><th>Contact</th><th>Status</th><th>Date</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php if ($cards !== false && $cards->num_rows > 0): ?>
                            <?php while ($row = $cards->fetch_assoc()): ?>
                            <tr>
                                <td>#<?= $row['Request_ID'] ?></td>
                                <td><?= e($row['User_Name']) ?></td>
                                <td><?= e($row['Card_Type']) ?> · <?= e($row['Card_Variant']) ?></td>
                                <td><?= e($row['Phone']) ?></td>
                                <td><span class="badge <?= $row['Status'] == 'Approved' ? 'badge-green' : ($row['Status'] == 'Rejected' ? 'badge-red' : 'badge-blue') ?>"><?= e($row['Status']) ?></span></td>
                                <td style="font-size:0.85rem; color:#666;"><?= date('M d, Y h:i A', strtotime($row['Created_At'])) ?></td>
                                <td>
                                    <form method="POST" action="admin_dashboard.php?view=requests" class="action-form">
                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                        <input type="hidden" name="request_id" value="<?= $row['Request_ID'] ?>">
                                        <?php if ($row['Status'] != 'Approved'): ?>
                                            <button type="submit" name="update_card_status" value="1" class="btn-small btn-secondary" onclick="document.getElementById('card_status_<?= $row['Request_ID'] ?>').value='Approved'">Approve</button>
                                        <?php endif; ?>
                                        <?php if ($row['Status'] != 'Rejected'): ?>
                                            <button type="submit" name="update_card_status" value="2" class="btn-small btn-danger" onclick="document.getElementById('card_status_<?= $row['Request_ID'] ?>').value='Rejected'">Reject</button>
                                        <?php endif; ?>
                                        <input type="hidden" name="new_status" id="card_status_<?= $row['Request_ID'] ?>" value="">
                                    </form>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align:center; color:#999;">No card requests found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <h3 style="margin-top: 35px;">Loan Requests</h3>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>Req #</th><th>Customer</th><th>Type</th><th>Amount</th><th>Duration</th><th>Status</th><th>Disbursed</th><th>Date</th><th>Action</th></tr></thead>
                    <tbody>
                        <?php if ($loans !== false && $loans->num_rows > 0): ?>
                            <?php while ($row = $loans->fetch_assoc()): ?>
                            <tr>
                                <td>#<?= $row['Request_ID'] ?></td>
                                <td><?= e($row['User_Name']) ?></td>
                                <td><?= e($row['Loan_Type']) ?></td>
                                <td style="font-weight:bold;">৳ <?= number_format((float)$row['Loan_Amount'], 2) ?></td>
                                <td><?= $row['Duration_Months'] ?> mo</td>
                                <td><span class="badge <?= $row['Status'] == 'Approved' ? 'badge-green' : ($row['Status'] == 'Rejected' ? 'badge-red' : 'badge-blue') ?>"><?= e($row['Status']) ?></span></td>
                                <td style="font-size:0.85rem;">
                                    <?php if (!empty($row['Disbursed_At'])): ?>
                                        <span style="color:var(--secondary);">৳ <?= number_format((float)$row['Loan_Amount'], 2) ?> on <?= date('M d, Y', strtotime($row['Disbursed_At'])) ?></span>
                                    <?php elseif ($row['Status'] == 'Approved'): ?>
                                        <span style="color:#b06a00;">No account linked</span>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:0.85rem; color:#666;"><?= date('M d, Y h:i A', strtotime($row['Created_At'])) ?></td>
                                <td>
                                    <form method="POST" action="admin_dashboard.php?view=requests" class="action-form">
                                        <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                                        <input type="hidden" name="request_id" value="<?= $row['Request_ID'] ?>">
                                        <?php if ($row['Status'] != 'Approved'): ?>
                                            <button type="submit" name="update_loan_status" value="1" class="btn-small btn-secondary" onclick="document.getElementById('loan_status_<?= $row['Request_ID'] ?>').value='Approved'">Approve</button>
                                        <?php endif; ?>
                                        <?php if ($row['Status'] != 'Rejected'): ?>
                                            <button type="submit" name="update_loan_status" value="2" class="btn-small btn-danger" onclick="document.getElementById('loan_status_<?= $row['Request_ID'] ?>').value='Rejected'">Reject</button>
                                        <?php endif; ?>
                                        <input type="hidden" name="new_status" id="loan_status_<?= $row['Request_ID'] ?>" value="">
                                    </form>
                                </td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="9" style="text-align:center; color:#999;">No loan requests found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        <?php 
        // ==========================================
        // VIEW: SYSTEM LOGS
        // ==========================================
        elseif ($view == 'logs'): 
            $sql = "SELECT * FROM Transactions ORDER BY Timestamp DESC LIMIT 100";
            $logs = $conn->query($sql);
        ?>
            <h3>Global Transaction Audit Log</h3>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>Txn ID</th><th>Date & Time</th><th>Sender</th><th>Receiver</th><th>Type</th><th>Amount</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php if($logs->num_rows > 0): ?>
                            <?php while($row = $logs->fetch_assoc()): ?>
                            <tr>
                                <td>#<?php echo $row['Transaction_ID']; ?></td>
                                <td style="color: #666; font-size: 0.9rem;"><?php echo date('M d, Y h:i A', strtotime($row['Timestamp'])); ?></td>
                                <td><?php echo $row['Sender_Account']; ?></td>
                                <td><?php echo $row['Receiver_Account']; ?></td>
                                <td>
                                    <?php if($row['Transaction_Type'] == 'Deposit') echo "📥 Deposit";
                                          elseif($row['Transaction_Type'] == 'Transfer') echo "🔄 Transfer";
                                          else echo "📤 Withdrawal"; ?>
                                </td>
                                <td style="font-weight: bold;">৳ <?php echo number_format($row['Amount'], 2); ?></td>
                                <td><span class="badge badge-green"><?php echo $row['Status']; ?></span></td>
                            </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align: center; color: #999;">No transactions found in the system.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

    </div>
</body>
</html>