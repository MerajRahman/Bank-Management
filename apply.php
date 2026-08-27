<?php
session_start();
require 'db.php';

// Only logged-in customers can submit requests
if (!isset($_SESSION['user_id'])) {
    header("Location: auth.php");
    exit();
}
$user_id = (int)$_SESSION['user_id'];

function e($text) { return htmlspecialchars((string)$text, ENT_QUOTES, 'UTF-8'); }

// ---- CSRF helpers ----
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

// Load the user's profile to pre-fill the forms
$profile = ['Name' => '', 'Email' => '', 'Phone' => '', 'Address' => ''];
$stmt = $conn->prepare("SELECT Name, Email, Phone, Address FROM Users WHERE User_ID = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$stmt->bind_result($p_name, $p_email, $p_phone, $p_address);
$stmt->fetch();
$stmt->close();
if ($p_name !== null) { $profile = ['Name' => $p_name, 'Email' => $p_email, 'Phone' => $p_phone, 'Address' => $p_address]; }

$type = isset($_GET['type']) && in_array($_GET['type'], ['card', 'loan'], true) ? $_GET['type'] : 'card';
$message = '';
$last_id = null;

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    csrf_check();

    // ================= CARD REQUEST =================
    if (isset($_POST['card_request'])) {
        $name    = trim($_POST['c_name']);
        $email   = trim($_POST['c_email']);
        $phone   = trim($_POST['c_phone']);
        $address = trim($_POST['c_address']);
        $ctype   = $_POST['c_type'];
        $variant = $_POST['c_variant'];

        $errors = [];
        if (strlen($name) < 3) $errors[] = "Full name must be at least 3 characters.";
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Invalid email format.";
        if (!preg_match("/^[0-9]{11}$/", $phone)) $errors[] = "Contact number must be exactly 11 digits.";
        if (empty($address)) $errors[] = "Address cannot be empty.";
        if (!in_array($ctype, ['Debit', 'Credit'], true)) $errors[] = "Select a valid card type.";
        if (!in_array($variant, ['Classic', 'Gold', 'Platinum'], true)) $errors[] = "Select a valid card variant.";

        if (count($errors) > 0) {
            $message = "<div class='alert alert-error'>" . implode("<br>", $errors) . "</div>";
        } else {
            $ins = $conn->prepare("INSERT INTO card_requests (User_ID, Full_Name, Email, Phone, Card_Type, Card_Variant, Address, Status) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')");
            $ins->bind_param("issssss", $user_id, $name, $email, $phone, $ctype, $variant, $address);
            if ($ins->execute()) {
                $last_id = $ins->insert_id;
                $message = "<div class='alert alert-success'>Your $variant $ctype card request has been submitted! Reference #" . $last_id . ". Our team will review it shortly.</div>";
            } else {
                $message = "<div class='alert alert-error'>Database error while submitting your request. Please try again.</div>";
            }
            $ins->close();
        }
    }

    // ================= LOAN REQUEST =================
    elseif (isset($_POST['loan_request'])) {
        $name    = trim($_POST['l_name']);
        $email   = trim($_POST['l_email']);
        $phone   = trim($_POST['l_phone']);
        $address = trim($_POST['l_address']);
        $ltype   = $_POST['l_type'];
        $amount_str = trim($_POST['l_amount']);
        $months  = (int)$_POST['l_duration'];
        $income_str = trim($_POST['l_income']);
        $employ  = $_POST['l_employment'];

        $errors = [];
        if (strlen($name) < 3) $errors[] = "Full name must be at least 3 characters.";
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Invalid email format.";
        if (!preg_match("/^[0-9]{11}$/", $phone)) $errors[] = "Contact number must be exactly 11 digits.";
        if (empty($address)) $errors[] = "Address cannot be empty.";
        if (!in_array($ltype, ['Personal', 'Home', 'Car', 'Business', 'Student'], true)) $errors[] = "Select a valid loan type.";
        if (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $amount_str) || (float)$amount_str <= 0) $errors[] = "Loan amount must be a valid positive number.";
        if ($months < 1 || $months > 360) $errors[] = "Duration must be between 1 and 360 months.";
        if (!in_array($employ, ['Employed', 'Self-Employed', 'Business Owner', 'Student'], true)) $errors[] = "Select a valid employment status.";
        if ($income_str !== '' && (!preg_match('/^\d{1,11}(\.\d{1,2})?$/', $income_str) || (float)$income_str < 0)) $errors[] = "Monthly income must be a valid number.";

        if (count($errors) > 0) {
            $message = "<div class='alert alert-error'>" . implode("<br>", $errors) . "</div>";
        } else {
            $income_val = ($income_str === '') ? null : $income_str;
            $ins = $conn->prepare("INSERT INTO loan_requests (User_ID, Full_Name, Email, Phone, Loan_Type, Loan_Amount, Duration_Months, Monthly_Income, Employment_Status, Address, Status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending')");
            $ins->bind_param("isssssdiss", $user_id, $name, $email, $phone, $ltype, $amount_str, $months, $income_val, $employ, $address);
            if ($ins->execute()) {
                $last_id = $ins->insert_id;
                $message = "<div class='alert alert-success'>Your " . e($ltype) . " loan request for ৳" . number_format((float)$amount_str, 2) . " has been submitted! Reference #" . $last_id . ". Our team will review it shortly.</div>";
            } else {
                $message = "<div class='alert alert-error'>Database error while submitting your request. Please try again.</div>";
            }
            $ins->close();
        }
    }
}

// Load this user's existing requests
$cards = $conn->prepare("SELECT * FROM card_requests WHERE User_ID = ? ORDER BY Created_At DESC");
$cards->bind_param("i", $user_id);
$cards->execute();
$card_res = $cards->get_result();

$loans = $conn->prepare("SELECT * FROM loan_requests WHERE User_ID = ? ORDER BY Created_At DESC");
$loans->bind_param("i", $user_id);
$loans->execute();
$loan_res = $loans->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Card & Loan Requests | Bank Ashkona</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Segoe UI', Tahoma, sans-serif; }
        :root { --primary: #0a2540; --secondary: #24b47e; --bg: #f4f7f6; --text: #333; --danger: #e25950; }
        body { background-color: var(--bg); color: var(--text); min-height: 100vh; display: flex; flex-direction: column; }
        .topbar { background: var(--primary); color: white; padding: 16px 40px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .topbar .brand { font-size: 1.4rem; font-weight: bold; color: var(--secondary); cursor: pointer; }
        .topbar a.btn { color: white; text-decoration: none; background: var(--secondary); padding: 9px 18px; border-radius: 5px; font-weight: bold; }
        .wrap { max-width: 1100px; width: 100%; margin: 0 auto; padding: 30px 20px 60px; flex: 1; }
        h1 { color: var(--primary); margin-bottom: 6px; }
        .sub { color: #666; margin-bottom: 30px; }
        .tabs { display: flex; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; }
        .tabs a { padding: 10px 22px; border-radius: 6px; text-decoration: none; font-weight: bold; background: white; color: var(--primary); border: 2px solid transparent; }
        .tabs a.active { background: var(--secondary); color: white; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 25px; }
        @media (max-width: 800px) { .grid { grid-template-columns: 1fr; } }
        .panel { background: white; border-radius: 10px; padding: 25px; box-shadow: 0 4px 10px rgba(0,0,0,0.06); }
        .panel h2 { color: var(--primary); margin-bottom: 18px; font-size: 1.25rem; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 6px; font-weight: 600; color: #555; font-size: 0.9rem; }
        .form-group input, .form-group select { width: 100%; padding: 11px; border: 1px solid #ccc; border-radius: 6px; font-size: 0.95rem; }
        .form-group input:focus, .form-group select:focus { outline: none; border-color: var(--secondary); }
        .btn { padding: 12px 26px; border: none; border-radius: 6px; font-weight: bold; cursor: pointer; color: white; background: var(--secondary); font-size: 0.95rem; transition: 0.25s; }
        .btn:hover { background: #1e996a; }
        .alert { padding: 12px; border-radius: 6px; margin-bottom: 20px; text-align: center; font-weight: bold; }
        .alert-success { color: var(--secondary); background: #e8f8f2; }
        .alert-error { color: var(--danger); background: #fceceb; }
        .muted { color: #999; }
        .req-list { margin-top: 35px; }
        .req-list h3 { color: var(--primary); margin-bottom: 12px; }
        .table-responsive { width: 100%; overflow-x: auto; background: white; border-radius: 8px; box-shadow: 0 4px 6px rgba(0,0,0,0.05); }
        table { width: 100%; border-collapse: collapse; min-width: 600px; }
        th, td { padding: 12px 14px; text-align: left; border-bottom: 1px solid #eee; font-size: 0.92rem; }
        th { background: var(--primary); color: white; }
        .badge { font-weight: bold; padding: 4px 10px; border-radius: 4px; font-size: 0.82rem; }
        .badge-green { color: var(--secondary); background: #e8f8f2; }
        .badge-red { color: white; background: var(--danger); }
        .badge-gray { color: #666; background: #eee; }
        footer { background: var(--primary); color: white; text-align: center; padding: 18px; }
        footer a { color: var(--secondary); }
    </style>
</head>
<body>

<div class="topbar">
    <div class="brand" onclick="window.location.href='home.php'">Bank Ashkona</div>
    <div>
        <a class="btn" href="home.php">Home</a>
        <a class="btn" style="background: var(--danger);" href="logout.php">Logout</a>
    </div>
</div>

<div class="wrap">
    <h1>Card &amp; Loan Requests</h1>
    <p class="sub">Submit a new request and our team will review it. Track the status of your requests below.</p>

    <?= $message ?>

    <div class="tabs">
        <a href="apply.php?type=card" class="<?= $type == 'card' ? 'active' : '' ?>">Request a Card</a>
        <a href="apply.php?type=loan" class="<?= $type == 'loan' ? 'active' : '' ?>">Request a Loan</a>
    </div>

    <div class="grid">
        <?php if ($type == 'card'): ?>
            <div class="panel">
                <h2>💳 Card Request</h2>
                <form method="POST" action="apply.php?type=card">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                    <div class="form-group">
                        <label>Full Name (as per NID)</label>
                        <input type="text" name="c_name" required minlength="3" value="<?= e($profile['Name']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Email Address</label>
                        <input type="email" name="c_email" required value="<?= e($profile['Email']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Contact Number (11 digits)</label>
                        <input type="tel" name="c_phone" required pattern="[0-9]{11}" value="<?= e($profile['Phone']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Address</label>
                        <input type="text" name="c_address" required value="<?= e($profile['Address']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Card Type</label>
                        <select name="c_type" required>
                            <option value="Debit">Debit Card</option>
                            <option value="Credit">Credit Card</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Card Variant</label>
                        <select name="c_variant" required>
                            <option value="Classic">Classic</option>
                            <option value="Gold">Gold</option>
                            <option value="Platinum">Platinum</option>
                        </select>
                    </div>
                    <button type="submit" name="card_request" class="btn">Submit Card Request</button>
                </form>
            </div>

        <?php else: ?>
            <div class="panel">
                <h2>🏦 Loan Request</h2>
                <form method="POST" action="apply.php?type=loan">
                    <input type="hidden" name="csrf_token" value="<?= csrf_token() ?>">
                    <div class="form-group">
                        <label>Full Name (as per NID)</label>
                        <input type="text" name="l_name" required minlength="3" value="<?= e($profile['Name']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Email Address</label>
                        <input type="email" name="l_email" required value="<?= e($profile['Email']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Contact Number (11 digits)</label>
                        <input type="tel" name="l_phone" required pattern="[0-9]{11}" value="<?= e($profile['Phone']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Address</label>
                        <input type="text" name="l_address" required value="<?= e($profile['Address']) ?>">
                    </div>
                    <div class="form-group">
                        <label>Loan Type</label>
                        <select name="l_type" required>
                            <option value="Personal">Personal Loan</option>
                            <option value="Home">Home Loan</option>
                            <option value="Car">Car Loan</option>
                            <option value="Business">Business Loan</option>
                            <option value="Student">Student Loan</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Loan Amount (৳)</label>
                        <input type="number" name="l_amount" min="1" step="0.01" required placeholder="e.g. 500000">
                    </div>
                    <div class="form-group">
                        <label>Duration (months)</label>
                        <input type="number" name="l_duration" min="1" max="360" required placeholder="e.g. 36">
                    </div>
                    <div class="form-group">
                        <label>Monthly Income (৳)</label>
                        <input type="number" name="l_income" min="0" step="0.01" placeholder="e.g. 60000">
                    </div>
                    <div class="form-group">
                        <label>Employment Status</label>
                        <select name="l_employment" required>
                            <option value="Employed">Employed</option>
                            <option value="Self-Employed">Self-Employed</option>
                            <option value="Business Owner">Business Owner</option>
                            <option value="Student">Student</option>
                        </select>
                    </div>
                    <button type="submit" name="loan_request" class="btn">Submit Loan Request</button>
                </form>
            </div>
        <?php endif; ?>

        <div>
            <div class="panel" style="margin-bottom: 25px;">
                <h2>📋 My Card Requests</h2>
                <div class="table-responsive">
                    <table>
                        <thead><tr><th>#</th><th>Type / Variant</th><th>Status</th><th>Date</th></tr></thead>
                        <tbody>
                            <?php if ($card_res->num_rows > 0): ?>
                                <?php while ($c = $card_res->fetch_assoc()): ?>
                                <tr>
                                    <td>#<?= $c['Request_ID'] ?></td>
                                    <td><?= e($c['Card_Type']) ?> · <?= e($c['Card_Variant']) ?></td>
                                    <td><span class="badge <?= $c['Status'] == 'Approved' ? 'badge-green' : ($c['Status'] == 'Rejected' ? 'badge-red' : 'badge-gray') ?>"><?= e($c['Status']) ?></span></td>
                                    <td class="muted"><?= date('M d, Y', strtotime($c['Created_At'])) ?></td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="4" class="muted" style="text-align:center;">No card requests yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="panel">
                <h2>🏦 My Loan Requests</h2>
                <div class="table-responsive">
                    <table>
                        <thead><tr><th>#</th><th>Type</th><th>Amount</th><th>Status</th><th>Disbursed</th><th>Date</th></tr></thead>
                        <tbody>
                            <?php if ($loan_res->num_rows > 0): ?>
                                <?php while ($l = $loan_res->fetch_assoc()): ?>
                                <tr>
                                    <td>#<?= $l['Request_ID'] ?></td>
                                    <td><?= e($l['Loan_Type']) ?></td>
                                    <td>৳ <?= number_format((float)$l['Loan_Amount'], 2) ?></td>
                                    <td><span class="badge <?= $l['Status'] == 'Approved' ? 'badge-green' : ($l['Status'] == 'Rejected' ? 'badge-red' : 'badge-gray') ?>"><?= e($l['Status']) ?></span></td>
                                    <td style="font-size:0.85rem;">
                                        <?php if (!empty($l['Disbursed_At'])): ?>
                                            <span style="color:var(--secondary);">৳ <?= number_format((float)$l['Loan_Amount'], 2) ?> on <?= date('M d, Y', strtotime($l['Disbursed_At'])) ?></span>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td class="muted"><?= date('M d, Y', strtotime($l['Created_At'])) ?></td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="6" class="muted" style="text-align:center;">No loan requests yet.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<footer>
    <p>© 2026 Bank Ashkona. All rights reserved. | <a href="home.php">Home</a> | <a href="apply.php">Requests</a></p>
</footer>
</body>
</html>
