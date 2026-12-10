<?php
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

require_once 'db.php';

// Resolve active user via bearer token, session, or GET param
$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $headers['Authorization'] ?? $headers['authorization'] ?? $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$staff_id = '';

if (preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
    $token = $matches[1];
    $stmtToken = $pdo->prepare("SELECT staff_id FROM users WHERE auth_token = ? LIMIT 1");
    $stmtToken->execute([$token]);
    $tokenUser = $stmtToken->fetch(PDO::FETCH_ASSOC);
    if ($tokenUser) {
        $staff_id = trim($tokenUser['staff_id']);
    }
}

if (empty($staff_id)) {
    $staff_id = trim($_SESSION['staff_id'] ?? $_GET['staff_id'] ?? '');
}

if (empty($staff_id)) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized."]);
    exit;
}

try {
    $stmtUser = $pdo->prepare("SELECT staff_id, full_name, role FROM users WHERE staff_id = ? LIMIT 1");
    $stmtUser->execute([$staff_id]);
    $user = $stmtUser->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode(["success" => false, "message" => "User not found."]);
        exit;
    }

    $role = $user['role'];
    $today = date('Y-m-d');
    $notifications = [];

    if ($role === 'admin' || $role === 'super_admin') {
        // 1. Pending Overtime Claims
        $stmtOt = $pdo->query("
            SELECT c.id, c.claim_code, c.staff_id, u.full_name, c.ot_hours, c.claim_date, c.created_at
            FROM overtime_claims c
            LEFT JOIN users u ON c.staff_id = u.staff_id
            WHERE c.status = 'pending'
            ORDER BY c.id DESC
            LIMIT 10
        ");
        foreach ($stmtOt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "adm_ot_" . $row['id'],
                "title" => "Pending OT Claim",
                "message" => ($row['full_name'] ?: $row['staff_id']) . " requested " . number_format((float)$row['ot_hours'], 1) . " hrs OT (" . date('d/m', strtotime($row['claim_date'])) . ").",
                "time" => date('d/m, h:i A', strtotime($row['created_at'])),
                "link" => "admin-ot.html",
                "icon" => "bi-clock-history text-warning"
            ];
        }

        // 2. Pending Leave Applications
        $stmtLeave = $pdo->query("
            SELECT l.id, l.staff_id, u.full_name, l.leave_type, l.total_days, l.start_date, l.created_at
            FROM leave_applications l
            LEFT JOIN users u ON l.staff_id = u.staff_id
            WHERE l.status = 'pending'
            ORDER BY l.id DESC
            LIMIT 10
        ");
        foreach ($stmtLeave->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "adm_lv_" . $row['id'],
                "title" => "Pending Leave Request",
                "message" => ($row['full_name'] ?: $row['staff_id']) . " applied for " . strtoupper($row['leave_type']) . " (" . $row['total_days'] . " day/s from " . date('d/m', strtotime($row['start_date'])) . ").",
                "time" => date('d/m, h:i A', strtotime($row['created_at'])),
                "link" => "admin-leave.html",
                "icon" => "bi-calendar2-check text-primary"
            ];
        }

        // 3. New Website Inquiries
        $stmtInq = $pdo->query("
            SELECT id, sender_name, category, received_at
            FROM website_inquiries
            WHERE status = 'new'
            ORDER BY id DESC
            LIMIT 10
        ");
        foreach ($stmtInq->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "adm_inq_" . $row['id'],
                "title" => "New Website Inquiry",
                "message" => $row['sender_name'] . " sent a " . $row['category'] . ".",
                "time" => date('d/m, h:i A', strtotime($row['received_at'])),
                "link" => "admin-inquiries.html",
                "icon" => "bi-envelope-exclamation text-info"
            ];
        }

        // 4. Missed Clock-Outs (Past 7 Days)
        $stmtMissed = $pdo->prepare("
            SELECT a.id, a.staff_id, u.full_name, a.work_date
            FROM attendance_records a
            LEFT JOIN users u ON a.staff_id = u.staff_id
            WHERE a.clock_out_time IS NULL
              AND a.work_date < ?
              AND a.work_date >= DATE_SUB(?, INTERVAL 7 DAY)
            ORDER BY a.work_date DESC
            LIMIT 10
        ");
        $stmtMissed->execute([$today, $today]);
        foreach ($stmtMissed->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "adm_miss_" . $row['id'],
                "title" => "Missed Clock-Out",
                "message" => ($row['full_name'] ?: $row['staff_id']) . " did not clock out on " . date('d/m/Y', strtotime($row['work_date'])) . ".",
                "time" => date('d/m/Y', strtotime($row['work_date'])),
                "link" => "admin-attendance.html",
                "icon" => "bi-exclamation-triangle-fill text-danger"
            ];
        }
    } else {

        // STAFF / INTERN NOTIFICATIONS
        // 1. Active Off-Site Dispatch Today
        $stmtPerm = $pdo->prepare("
            SELECT id, site_location, project_name, created_at
            FROM site_permissions
            WHERE staff_id = ? AND work_date = ? AND status = 'active'
            ORDER BY id DESC LIMIT 3
        ");
        $stmtPerm->execute([$staff_id, $today]);
        foreach ($stmtPerm->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "stf_site_" . $row['id'],
                "title" => "Off-Site Punch Unlocked",
                "message" => "Assigned to " . $row['site_location'] . " (" . $row['project_name'] . ") for today.",
                "time" => "Today",
                "link" => "staff-attendance.html",
                "icon" => "bi-geo-alt-fill text-primary"
            ];
        }

        // 2. Recent OT Approvals / Rejections (Last 7 Days)
        $stmtOt = $pdo->prepare("
            SELECT id, claim_date, ot_hours, status, reviewed_at
            FROM overtime_claims
            WHERE staff_id = ?
              AND status IN ('approved', 'rejected')
              AND reviewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ORDER BY reviewed_at DESC LIMIT 5
        ");
        $stmtOt->execute([$staff_id]);
        foreach ($stmtOt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isApproved = $row['status'] === 'approved';
            $notifications[] = [
                "id" => "stf_ot_" . $row['id'] . "_" . $row['status'],
                "title" => $isApproved ? "OT Claim Approved" : "OT Claim Rejected",
                "message" => "Your OT on " . date('d/m/Y', strtotime($row['claim_date'])) . " (" . number_format((float)$row['ot_hours'], 1) . " hrs) was " . $row['status'] . ".",
                "time" => date('d/m, h:i A', strtotime($row['reviewed_at'])),
                "link" => "staff-attendance.html",
                "icon" => $isApproved ? "bi-check-circle-fill text-success" : "bi-x-circle-fill text-danger"
            ];
        }

        // 3. Recent Leave Approvals / Rejections (Last 7 Days)
        $stmtLv = $pdo->prepare("
            SELECT id, leave_type, start_date, status, admin_reply, reviewed_at
            FROM leave_applications
            WHERE staff_id = ?
              AND status IN ('approved', 'rejected')
              AND reviewed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ORDER BY reviewed_at DESC LIMIT 5
        ");
        $stmtLv->execute([$staff_id]);
        foreach ($stmtLv->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $isApproved = $row['status'] === 'approved';
            $note = !empty($row['admin_reply']) ? " Note: " . $row['admin_reply'] : "";
            $notifications[] = [
                "id" => "stf_lv_" . $row['id'] . "_" . $row['status'],
                "title" => $isApproved ? "Leave Approved" : "Leave Rejected",
                "message" => strtoupper($row['leave_type']) . " leave (" . date('d/m/Y', strtotime($row['start_date'])) . ") was " . $row['status'] . "." . $note,
                "time" => date('d/m, h:i A', strtotime($row['reviewed_at'])),
                "link" => "staff-leave.html",
                "icon" => $isApproved ? "bi-calendar-check-fill text-success" : "bi-calendar-x-fill text-danger"
            ];
        }

        // 4. Missed Clock-Out Reminder (Past 7 Days)
        $stmtMissed = $pdo->prepare("
            SELECT id, work_date
            FROM attendance_records
            WHERE staff_id = ?
              AND clock_out_time IS NULL
              AND work_date < ?
              AND work_date >= DATE_SUB(?, INTERVAL 7 DAY)
            ORDER BY work_date DESC LIMIT 5
        ");
        $stmtMissed->execute([$staff_id, $today, $today]);
        foreach ($stmtMissed->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $notifications[] = [
                "id" => "stf_miss_" . $row['id'],
                "title" => "Missed Clock-Out Reminder",
                "message" => "You forgot to clock out on " . date('d/m/Y', strtotime($row['work_date'])) . ". Please inform Admin to update it.",
                "time" => date('d/m/Y', strtotime($row['work_date'])),
                "link" => "staff-attendance.html",
                "icon" => "bi-exclamation-triangle-fill text-danger"
            ];
        }
    }

    echo json_encode([
        "success" => true,
        "count" => count($notifications),
        "notifications" => $notifications
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
}
?>