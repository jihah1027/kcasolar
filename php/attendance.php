<?php
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

require_once 'db.php';

// Support both Bearer tokens and standard PHP sessions/POST/GET seamlessly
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
    $staff_id = $_SESSION['staff_id'] ?? $_POST['staff_id'] ?? $_GET['staff_id'] ?? '';
    $staff_id = trim($staff_id);
}

if (empty($staff_id)) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Unauthorized. Please log in."]);
    exit;
}

$stmtAuthRole = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
$stmtAuthRole->execute([$staff_id]);
$authRole = $stmtAuthRole->fetchColumn() ?: 'staff';

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$today = date('Y-m-d');

define('KCA_HQ_LAT', 4.539150);
define('KCA_HQ_LNG', 101.055950);
define('KCA_HQ_RADIUS_M', 200.0);

function kca_distance_meters($lat1, $lng1, $lat2, $lng2) {
    $earthRadius = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLng / 2) * sin($dLng / 2);
    return $earthRadius * (2 * atan2(sqrt($a), sqrt(1 - $a)));
}

function kca_active_site_perm(PDO $pdo, $staffId, $workDate) {
    $stmt = $pdo->prepare("
        SELECT id, site_location, project_name
        FROM site_permissions
        WHERE staff_id = ? AND work_date = ? AND status = 'active'
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([$staffId, $workDate]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

try {
    // 1. Get Status & History
    if ($action === 'get_status') {
        $todayPunch = null;
        $activeSitePerm = null;
        $todayOt = null;
        $history = [];

        try {
            $stmt = $pdo->prepare("SELECT * FROM attendance_records WHERE staff_id = ? AND work_date = ? LIMIT 1");
            $stmt->execute([$staff_id, $today]);
            $todayPunch = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}

        try {
            $stmtPerm = $pdo->prepare("
                SELECT * FROM site_permissions 
                WHERE staff_id = ? AND work_date = ? AND status = 'active' 
                ORDER BY id DESC LIMIT 1
            ");
            $stmtPerm->execute([$staff_id, $today]);
            $activeSitePerm = $stmtPerm->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}

        try {
            $stmtOt = $pdo->prepare("SELECT * FROM overtime_claims WHERE staff_id = ? AND claim_date = ? ORDER BY id DESC LIMIT 1");
            $stmtOt->execute([$staff_id, $today]);
            $todayOt = $stmtOt->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}

        try {
            $stmtHistory = $pdo->prepare("
                SELECT 
                    a.work_date, 
                    a.clock_in_time, 
                    a.clock_out_time, 
                    a.work_hours, 
                    CASE 
                        WHEN c.status = 'approved' THEN COALESCE(c.ot_hours, a.ot_hours)
                        WHEN c.status = 'rejected' THEN 0.00
                        ELSE a.ot_hours
                    END AS ot_hours, 
                    a.status,
                    c.status AS ot_status,
                    c.admin_note AS ot_admin_note
                FROM attendance_records a
                LEFT JOIN overtime_claims c ON a.staff_id = c.staff_id AND a.work_date = c.claim_date
                WHERE a.staff_id = ? 
                ORDER BY a.work_date DESC 
                LIMIT 7
            ");
            $stmtHistory->execute([$staff_id]);
            $history = $stmtHistory->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {}

        // Backend Safety Guard: Ensure today's active punch is always included in the history list
        if ($todayPunch && !empty($todayPunch['clock_in_time'])) {
            $foundToday = false;
            foreach ($history as $h) {
                if ($h['work_date'] === $today) {
                    $foundToday = true;
                    break;
                }
            }
            if (!$foundToday) {
                array_unshift($history, [
                    "work_date" => $today,
                    "clock_in_time" => $todayPunch['clock_in_time'],
                    "clock_out_time" => $todayPunch['clock_out_time'] ?? null,
                    "work_hours" => $todayPunch['work_hours'] ?? "0.0",
                    "ot_hours" => $todayPunch['ot_hours'] ?? "0.0",
                    "status" => $todayPunch['status'] ?? "Office",
                    "ot_status" => $todayOt['status'] ?? null,
                    "ot_admin_note" => $todayOt['admin_note'] ?? null
                ]);
            }
        }

        $openPriorShift = null;
        try {
            $stmtOpen = $pdo->prepare("
                SELECT id, work_date, clock_in_time, clock_in_location, status
                FROM attendance_records
                WHERE staff_id = ? AND work_date < ? AND clock_in_time IS NOT NULL AND clock_out_time IS NULL
                ORDER BY work_date DESC, id DESC LIMIT 1
            ");
            $stmtOpen->execute([$staff_id, $today]);
            $openPriorShift = $stmtOpen->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Exception $e) {}

        echo json_encode([
            "success" => true,
            "role" => $authRole,
            "has_offsite_access" => (bool)$activeSitePerm,
            "open_prior_shift" => $openPriorShift,
            "today_punch" => $todayPunch,
            "site_permission" => $activeSitePerm,
            "today_ot" => $todayOt,
            "history" => $history
        ]);
        exit;
    }

    // 2. Clock-In
    if ($action === 'clock_in') {
        if ($authRole === 'super_admin') {
            echo json_encode(["success" => false, "message" => "Super Admins are exempt from Clock In / Clock Out."]);
            exit;
        }

        $lat = $_POST['lat'] ?? null;
        $lng = $_POST['lng'] ?? null;
        $location = trim($_POST['location'] ?? 'Main Office');
        $status = trim($_POST['status'] ?? 'Active');
        $currentTime = date('H:i:s');

        $stmtCheck = $pdo->prepare("SELECT id FROM attendance_records WHERE staff_id = ? AND work_date = ? LIMIT 1");
        $stmtCheck->execute([$staff_id, $today]);
        if ($stmtCheck->fetch()) {
            echo json_encode(["success" => false, "message" => "You have already clocked in today."]);
            exit;
        }

        $activePerm = kca_active_site_perm($pdo, $staff_id, $today);
        $hasCoords  = ($lat !== null && $lat !== '' && $lng !== null && $lng !== '');

        if (!$activePerm) {
            if (!$hasCoords) {
                echo json_encode(["success" => false, "message" => "GPS location is required to clock in."]);
                exit;
            }
            $dist = kca_distance_meters(floatval($lat), floatval($lng), KCA_HQ_LAT, KCA_HQ_LNG);
            if ($dist > KCA_HQ_RADIUS_M) {
                $over = round($dist - KCA_HQ_RADIUS_M);
                echo json_encode([
                    "success" => false,
                    "message" => "Punch blocked: You are {$over}m outside Main Office perimeter. Only a Super Admin can grant off-site access."
                ]);
                exit;
            }
            $location = 'Main Office';
            $status   = 'Office';
        } else {
            $location = $activePerm['site_location'] ?: $location;
            $status   = 'Site';
        }

        $preOtHours = 0.00;
        $stmtPreOt = $pdo->prepare("SELECT ot_hours FROM overtime_claims WHERE staff_id = ? AND claim_date = ? AND status = 'approved' ORDER BY id DESC LIMIT 1");
        $stmtPreOt->execute([$staff_id, $today]);
        if ($rowPreOt = $stmtPreOt->fetch(PDO::FETCH_ASSOC)) {
            $preOtHours = floatval($rowPreOt['ot_hours']);
        }

        $stmtInsert = $pdo->prepare("
            INSERT INTO attendance_records 
            (staff_id, work_date, clock_in_time, clock_in_lat, clock_in_lng, clock_in_location, ot_hours, status) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtInsert->execute([$staff_id, $today, $currentTime, $lat, $lng, $location, $preOtHours, $status]);

        echo json_encode([
            "success" => true,
            "message" => "Clock-in recorded successfully!",
            "time_in" => date('H:i', strtotime($currentTime)),
            "location" => $location
        ]);
        exit;
    }

    // 3. Clock-Out
    if ($action === 'clock_out') {
        if ($authRole === 'super_admin') {
            echo json_encode(["success" => false, "message" => "Super Admins are exempt from Clock In / Clock Out."]);
            exit;
        }

        $lat = $_POST['lat'] ?? null;
        $lng = $_POST['lng'] ?? null;
        $location = trim($_POST['location'] ?? 'Main Office');
        $currentTime = date('H:i:s');

        $stmt = $pdo->prepare("SELECT id, clock_in_time FROM attendance_records WHERE staff_id = ? AND work_date = ? LIMIT 1");
        $stmt->execute([$staff_id, $today]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$record || empty($record['clock_in_time'])) {
            echo json_encode(["success" => false, "message" => "Cannot clock out without clocking in first."]);
            exit;
        }

        $activePerm = kca_active_site_perm($pdo, $staff_id, $today);
        $hasCoords  = ($lat !== null && $lat !== '' && $lng !== null && $lng !== '');

        if (!$activePerm) {
            if (!$hasCoords) {
                echo json_encode(["success" => false, "message" => "GPS location is required to clock out."]);
                exit;
            }
            $dist = kca_distance_meters(floatval($lat), floatval($lng), KCA_HQ_LAT, KCA_HQ_LNG);
            if ($dist > KCA_HQ_RADIUS_M) {
                $over = round($dist - KCA_HQ_RADIUS_M);
                echo json_encode([
                    "success" => false,
                    "message" => "Punch blocked: You are {$over}m outside Main Office perimeter. Only a Super Admin can grant off-site access."
                ]);
                exit;
            }
            $location = 'Main Office';
            $finalStatus = 'Office';
        } else {
            $location = $activePerm['site_location'] ?: $location;
            $finalStatus = 'Site';
        }

        $timeIn = strtotime($record['clock_in_time']);
        $timeOut = strtotime($currentTime);
        $diffSeconds = max(0, $timeOut - $timeIn);
        $workedHours = round($diffSeconds / 3600, 2);

        $stmtUpdate = $pdo->prepare("
            UPDATE attendance_records 
            SET clock_out_time = ?, clock_out_lat = ?, clock_out_lng = ?, clock_out_location = ?, work_hours = ?, status = ? 
            WHERE id = ?
        ");
        $stmtUpdate->execute([$currentTime, $lat, $lng, $location, $workedHours, $finalStatus, $record['id']]);

        echo json_encode([
            "success" => true,
            "message" => "Clock-out recorded successfully!",
            "time_out" => date('H:i', strtotime($currentTime)),
            "worked_hours" => $workedHours
        ]);
        exit;
    }

    // 4. Submit Overtime (OT) Request with Duplicate Guard & Custom Date Support
    if ($action === 'submit_ot') {
        $otHours = floatval($_POST['ot_hours'] ?? 0);
        $reason = trim($_POST['reason'] ?? '');
        $projectName = trim($_POST['project_name'] ?? 'Daily Operations OT');
        $claimCode = 'OT-' . strtoupper(substr(md5(uniqid(rand(), true)), 0, 6));

        $claimDate = trim($_POST['claim_date'] ?? $today);

        if ($otHours <= 0 || empty($reason)) {
            echo json_encode(["success" => false, "message" => "Please provide valid OT hours and task reason."]);
            exit;
        }

        $stmtCheckOt = $pdo->prepare("SELECT id, status FROM overtime_claims WHERE staff_id = ? AND claim_date = ? LIMIT 1");
        $stmtCheckOt->execute([$staff_id, $claimDate]);
        $existingClaim = $stmtCheckOt->fetch(PDO::FETCH_ASSOC);

        if ($existingClaim) {
            echo json_encode([
                "success" => false, 
                "message" => "An OT claim for date {$claimDate} has already been submitted (Status: " . ucfirst($existingClaim['status']) . ")."
            ]);
            exit;
        }

        $hourlyRate = 15.00;
        $totalAmount = $otHours * $hourlyRate;

        $stmtOt = $pdo->prepare("
            INSERT INTO overtime_claims 
            (claim_code, staff_id, claim_date, ot_hours, requested_hours, hourly_rate, total_amount, project_name, reason, status) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending')
        ");
        $stmtOt->execute([$claimCode, $staff_id, $claimDate, $otHours, $otHours, $hourlyRate, $totalAmount, $projectName, $reason]);

        $stmtUpdateRecord = $pdo->prepare("UPDATE attendance_records SET ot_hours = ? WHERE staff_id = ? AND work_date = ?");
        $stmtUpdateRecord->execute([$otHours, $staff_id, $claimDate]);

        echo json_encode([
            "success" => true,
            "message" => "OT request submitted for review.",
            "claim_code" => $claimCode,
            "ot_hours" => $otHours
        ]);
        exit;
    }

// 5. Admin: Fetch All Overtime Claims
    if ($action === 'admin_get_ot') {
        $stmt = $pdo->prepare("
            SELECT 
                c.id,
                c.claim_code,
                c.staff_id,
                u.full_name AS staff_name,
                u.role AS claimer_role,
                u.department AS claimer_department,
                c.claim_date,
                c.ot_hours,
                CASE 
                    WHEN c.requested_hours > 0 THEN c.requested_hours 
                    ELSE c.ot_hours 
                END AS requested_hours,
                c.hourly_rate,
                c.total_amount,
                c.project_name,
                c.reason,
                c.admin_note,
                c.status,
                c.reviewed_by,
                r.full_name AS reviewer_name,
                DATE_FORMAT(c.reviewed_at, '%d/%m/%Y, %h:%i %p') AS formatted_reviewed_at,
                a.clock_in_time,
                a.clock_out_time,
                a.work_hours,
                a.clock_out_location,
                a.clock_in_location AS att_location
            FROM overtime_claims c
            LEFT JOIN users u ON c.staff_id = u.staff_id
            LEFT JOIN users r ON c.reviewed_by = r.staff_id
            LEFT JOIN attendance_records a ON c.staff_id = a.staff_id AND c.claim_date = a.work_date
            ORDER BY c.id DESC
        ");
        $stmt->execute();
        $claims = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        echo json_encode(["success" => true, "claims" => $claims]);
        exit;
    }

    // 6. Admin: Review / Re-Edit Overtime Claim
    if ($action === 'admin_review_ot') {
        $claim_id = $_POST['claim_id'] ?? '';
        $status = $_POST['status'] ?? 'approved';
        if (!in_array($status, ['approved', 'rejected'], true)) {
            $status = 'approved';
        }
        $approved_hours = floatval($_POST['approved_hours'] ?? 0);
        $admin_id = trim($_POST['admin_id'] ?? $staff_id);

        $stmt = $pdo->prepare("SELECT * FROM overtime_claims WHERE id = ? LIMIT 1");
        $stmt->execute([$claim_id]);
        $claim = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$claim) {
            echo json_encode(["success" => false, "message" => "Claim record not found in database."]);
            exit;
        }

        $stmtClaimer = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtClaimer->execute([$claim['staff_id']]);
        $claimer = $stmtClaimer->fetch(PDO::FETCH_ASSOC);
        $claimerRole = $claimer['role'] ?? 'staff';

        $stmtReviewer = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtReviewer->execute([$admin_id]);
        $reviewer = $stmtReviewer->fetch(PDO::FETCH_ASSOC);
        $reviewerRole = $reviewer['role'] ?? '';

        if ($claimerRole === 'admin' && $reviewerRole !== 'super_admin') {
            echo json_encode([
                "success" => false,
                "message" => "Unauthorized. Only a Super Admin can approve, reject, or edit an Admin's overtime claim."
            ]);
            exit;
        }

        if (array_key_exists('admin_note', $_POST)) {
            $noteTrim = trim($_POST['admin_note']);
            $admin_note = ($noteTrim !== '') ? $noteTrim : null;
        } else {
            $admin_note = $claim['admin_note'] ?? null;
        }

        $hourly_rate = floatval($claim['hourly_rate'] ?? 15.00);
        $final_hours = ($status === 'approved') ? max(0, $approved_hours) : 0.00;
        $total_amount = ($status === 'approved') ? ($final_hours * $hourly_rate) : 0.00;

        $stmtUpdate = $pdo->prepare("
            UPDATE overtime_claims 
            SET status = ?, ot_hours = ?, total_amount = ?, admin_note = ?, reviewed_by = ?, reviewed_at = NOW() 
            WHERE id = ?
        ");
        $stmtUpdate->execute([$status, $final_hours, $total_amount, $admin_note, $admin_id, $claim['id']]);

        $stmtAtt = $pdo->prepare("UPDATE attendance_records SET ot_hours = ? WHERE staff_id = ? AND work_date = ?");
        $stmtAtt->execute([$final_hours, $claim['staff_id'], $claim['claim_date']]);

        echo json_encode([
            "success" => true,
            "message" => "Claim successfully updated in database."
        ]);
        exit;
    }

    // 7. Dispatch List
    if ($action === 'admin_get_dispatch') {
        $roleFilter = ($authRole === 'super_admin')
            ? "('staff', 'intern', 'admin')"
            : "('staff', 'intern')";

        $stmt = $pdo->prepare("
            SELECT 
                u.staff_id,
                u.full_name,
                u.role,
                u.phone,
                u.department,
                p.id AS permission_id,
                p.site_location AS destination,
                p.project_name AS task_details,
                p.work_date,
                p.validity,
                COALESCE(p.status, 'office') AS dispatch_status,
                a.clock_in_time,
                a.clock_out_time,
                a.status AS punch_status,
                (
                    SELECT up.work_date
                    FROM site_permissions up
                    WHERE up.staff_id = u.staff_id
                      AND up.work_date > ?
                      AND up.status = 'active'
                    ORDER BY up.work_date ASC
                    LIMIT 1
                ) AS upcoming_date,
                (
                    SELECT up.site_location
                    FROM site_permissions up
                    WHERE up.staff_id = u.staff_id
                      AND up.work_date > ?
                      AND up.status = 'active'
                    ORDER BY up.work_date ASC
                    LIMIT 1
                ) AS upcoming_destination
            FROM users u
            LEFT JOIN site_permissions p ON u.staff_id = p.staff_id 
                AND p.work_date = ? 
                AND p.status = 'active'
            LEFT JOIN attendance_records a ON u.staff_id = a.staff_id 
                AND a.work_date = ?
            WHERE u.role IN {$roleFilter} AND u.status = 'active'
            ORDER BY u.staff_id ASC
        ");
        $stmt->execute([$today, $today, $today, $today]);
        $staffList = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        echo json_encode(["success" => true, "staff" => $staffList]);
        exit;
    }

    // 8. Save Dispatch
    if ($action === 'admin_save_dispatch') {
        $target_staff_id = trim($_POST['target_staff_id'] ?? '');
        $destination = trim($_POST['destination'] ?? '');
        $task_details = trim($_POST['task_details'] ?? '');
        $work_date = trim($_POST['effective_date'] ?? $today);
        $validity = trim($_POST['validity'] ?? 'Today (Exp 23:59 pm)');
        $dispatch_action = $_POST['dispatch_action'] ?? 'grant';

        if (empty($target_staff_id)) {
            echo json_encode(["success" => false, "message" => "Target Staff ID is required."]);
            exit;
        }

        $stmtTarget = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtTarget->execute([$target_staff_id]);
        $targetRole = $stmtTarget->fetchColumn() ?: 'staff';

        if (in_array($targetRole, ['admin', 'super_admin'], true) && $authRole !== 'super_admin') {
            echo json_encode(["success" => false, "message" => "Only a Super Admin can grant or revoke off-site access for an Admin."]);
            exit;
        }

        if ($dispatch_action === 'revoke') {
            $stmtRevoke = $pdo->prepare("UPDATE site_permissions SET status = 'revoked' WHERE staff_id = ? AND work_date = ?");
            $stmtRevoke->execute([$target_staff_id, $work_date]);
            echo json_encode(["success" => true, "message" => "Off-site permission revoked. Staff reverted to Main Office."]);
            exit;
        }

        $stmtDeactivate = $pdo->prepare("UPDATE site_permissions SET status = 'expired' WHERE staff_id = ? AND work_date = ?");
        $stmtDeactivate->execute([$target_staff_id, $work_date]);

        $stmtInsert = $pdo->prepare("
            INSERT INTO site_permissions 
            (staff_id, project_name, site_location, work_date, validity, status) 
            VALUES (?, ?, ?, ?, ?, 'active')
        ");
        $stmtInsert->execute([
            $target_staff_id,
            $task_details,
            $destination,
            $work_date,
            $validity
        ]);

        echo json_encode([
            "success" => true,
            "message" => "Off-site permission successfully granted for " . $target_staff_id . "!"
        ]);
        exit;
    }

    // 9. Get all staff attendance records
    if ($action === 'get_admin_attendance') {
        $stmt = $pdo->prepare("
            SELECT
                a.id,
                a.staff_id,
                u.full_name AS staff_name,
                u.role AS staff_role,
                u.department,
                a.work_date,
                a.clock_in_time,
                a.clock_in_lat,
                a.clock_in_lng,
                a.clock_in_location,
                a.clock_out_time,
                a.clock_out_lat,
                a.clock_out_lng,
                a.clock_out_location,
                a.work_hours,
                CASE
                    WHEN c.status = 'approved' THEN COALESCE(c.ot_hours, a.ot_hours)
                    WHEN c.status = 'rejected' THEN 0.00
                    ELSE a.ot_hours
                END AS ot_hours,
                a.status AS punch_status
            FROM attendance_records a
            JOIN users u ON a.staff_id = u.staff_id
            LEFT JOIN overtime_claims c ON a.staff_id = c.staff_id AND a.work_date = c.claim_date
            ORDER BY a.work_date DESC, a.clock_in_time DESC
        ");
        $stmt->execute();
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Also fetch all active staff so Monthly Summary can include 0-day staff
        $stmtStaff = $pdo->query("
            SELECT staff_id, full_name, department, role
            FROM users
            WHERE status = 'active'
            ORDER BY staff_id ASC
        ");
        $staffList = $stmtStaff->fetchAll(PDO::FETCH_ASSOC) ?: [];

        echo json_encode([
            "success" => true,
            "records" => $records,
            "staff_list" => $staffList
        ]);
        exit;
    }

    // 9b. Admin fix missed clock-out time
    if ($action === 'admin_fix_clockout') {
        $record_id = intval($_POST['record_id'] ?? 0);
        $clock_out_raw = trim($_POST['clock_out_time'] ?? '');
        $clock_out_loc = trim($_POST['clock_out_location'] ?? '');

        if (!$record_id || !$clock_out_raw) {
            echo json_encode(["success" => false, "message" => "Record ID and clock-out time are required."]);
            exit;
        }

        // Normalize HH:MM to HH:MM:SS
        if (preg_match('/^\d{2}:\d{2}$/', $clock_out_raw)) {
            $clock_out_time = $clock_out_raw . ':00';
        } elseif (preg_match('/^\d{2}:\d{2}:\d{2}$/', $clock_out_raw)) {
            $clock_out_time = $clock_out_raw;
        } else {
            echo json_encode(["success" => false, "message" => "Invalid clock-out time format."]);
            exit;
        }

        $stmtRec = $pdo->prepare("SELECT id, staff_id, work_date, clock_in_time, clock_in_location FROM attendance_records WHERE id = ? LIMIT 1");
        $stmtRec->execute([$record_id]);
        $rec = $stmtRec->fetch(PDO::FETCH_ASSOC);

        if (!$rec) {
            echo json_encode(["success" => false, "message" => "Attendance record not found."]);
            exit;
        }

        $stmtOwner = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtOwner->execute([$rec['staff_id']]);
        $ownerRole = $stmtOwner->fetchColumn() ?: 'staff';

        if (in_array($ownerRole, ['admin', 'super_admin'], true) && $authRole !== 'super_admin') {
            echo json_encode(["success" => false, "message" => "Only a Super Admin can fix or set an Admin's clock-out."]);
            exit;
        }

        $timeIn = strtotime($rec['work_date'] . ' ' . $rec['clock_in_time']);
        $timeOut = strtotime($rec['work_date'] . ' ' . $clock_out_time);

        if ($timeOut <= $timeIn) {
            echo json_encode(["success" => false, "message" => "Clock-out time must be later than clock-in time (" . substr($rec['clock_in_time'], 0, 5) . ")."]);
            exit;
        }

        $workedHours = round(($timeOut - $timeIn) / 3600, 2);
        $finalLocation = $clock_out_loc !== '' ? $clock_out_loc : ($rec['clock_in_location'] ?: 'Main Office');
        $finalStatus = (strtolower($finalLocation) === 'main office') ? 'Office' : 'Site';

        $stmtUpd = $pdo->prepare("
            UPDATE attendance_records
            SET clock_out_time = ?, clock_out_location = ?, work_hours = ?, status = ?
            WHERE id = ?
        ");
        $stmtUpd->execute([$clock_out_time, $finalLocation, $workedHours, $finalStatus, $record_id]);

        echo json_encode([
            "success" => true,
            "message" => "Clock-out time updated to " . substr($clock_out_time, 0, 5) . " (" . number_format($workedHours, 2) . " hrs).",
            "clock_out_time" => $clock_out_time,
            "work_hours" => number_format($workedHours, 2, '.', ''),
            "status" => $finalStatus
        ]);
        exit;
    }

    // 10. Admin: Delete Single Attendance Record
    if ($action === 'admin_delete_attendance') {
        $record_id = intval($_POST['record_id'] ?? 0);
        if (!$record_id) {
            echo json_encode(["success" => false, "message" => "Attendance record ID is required."]);
            exit;
        }

        $stmtCheck = $pdo->prepare("SELECT id, staff_id FROM attendance_records WHERE id = ? LIMIT 1");
        $stmtCheck->execute([$record_id]);
        $delRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);
        if (!$delRow) {
            echo json_encode(["success" => false, "message" => "Attendance record not found."]);
            exit;
        }

        $stmtOwner = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtOwner->execute([$delRow['staff_id']]);
        $ownerRole = $stmtOwner->fetchColumn() ?: 'staff';

        if (in_array($ownerRole, ['admin', 'super_admin'], true) && $authRole !== 'super_admin') {
            echo json_encode(["success" => false, "message" => "Only a Super Admin can delete an Admin's attendance log."]);
            exit;
        }

        $pdo->prepare("DELETE FROM attendance_records WHERE id = ?")->execute([$record_id]);

        echo json_encode([
            "success" => true,
            "message" => "Attendance log deleted successfully."
        ]);
        exit;
    }

    // 11. Admin: Delete single OT claim
    if ($action == 'admin_delete_ot') {
        $claim_id = intval($_POST['claim_id'] ?? 0);
        $admin_id = trim($_POST['admin_id'] ?? $staff_id);

        if (!$claim_id) {
            echo json_encode(["success" => false, "message" => "Overtime claim ID is required."]);
            exit;
        }

        $stmt = $pdo->prepare("SELECT * FROM overtime_claims WHERE id = ? LIMIT 1");
        $stmt->execute([$claim_id]);
        $claim = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$claim) {
            echo json_encode(["success" => false, "message" => "Overtime claim not found."]);
            exit;
        }

        $stmtClaimer = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtClaimer->execute([$claim['staff_id']]);
        $claimerRole = $stmtClaimer->fetchColumn() ?: 'staff';

        $stmtReviewer = $pdo->prepare("SELECT role FROM users WHERE staff_id = ? LIMIT 1");
        $stmtReviewer->execute([$admin_id]);
        $reviewerRole = $stmtReviewer->fetchColumn() ?: '';

        if ($claimerRole === 'admin' && $reviewerRole !== 'super_admin') {
            echo json_encode([
                "success" => false,
                "message" => "Only a Super Admin can delete an Admin's overtime claim."
            ]);
            exit;
        }

        $pdo->prepare("DELETE FROM overtime_claims WHERE id = ?")->execute([$claim_id]);
        $pdo->prepare("UPDATE attendance_records SET ot_hours = 0.00 where staff_id = ? AND work_date = ?")
        ->execute([$claim['staff_id'], $claim['claim_date']]);

        echo json_encode([
            "success" => true,
            "message" => "Overtime claim deleted and timesheet OT hours reset to 0."
        ]);
        exit;
    }

    // 11b. Super Admin Only: Edit GPS coordinates & location on Staff or Admin attendance
    if ($action === 'admin_update_gps') {
        if ($authRole !== 'super_admin') {
            echo json_encode([
                "success" => false,
                "message" => "Only a Super Admin can edit attendance GPS coordinates."
            ]);
            exit;
        }

        $record_id = intval($_POST['record_id'] ?? 0);
        $leg = trim($_POST['leg'] ?? 'in'); // 'in' or 'out'
        $latRaw = trim($_POST['lat'] ?? '');
        $lngRaw = trim($_POST['lng'] ?? '');
        $loc = trim($_POST['location'] ?? '');

        if (!$record_id || !in_array($leg, ['in', 'out'], true)) {
            echo json_encode(["success" => false, "message" => "Invalid record ID or punch leg."]);
            exit;
        }

        if ($latRaw === '' || $lngRaw === '' || !is_numeric($latRaw) || !is_numeric($lngRaw)) {
            echo json_encode(["success" => false, "message" => "Valid latitude and longitude are required."]);
            exit;
        }

        $lat = floatval($latRaw);
        $lng = floatval($lngRaw);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            echo json_encode(["success" => false, "message" => "Coordinates are out of valid range."]);
            exit;
        }

        $stmtRec = $pdo->prepare("SELECT id, clock_in_location, clock_out_location FROM attendance_records WHERE id = ? LIMIT 1");
        $stmtRec->execute([$record_id]);
        $rec = $stmtRec->fetch(PDO::FETCH_ASSOC);
        if (!$rec) {
            echo json_encode(["success" => false, "message" => "Attendance record not found."]);
            exit;
        }

        if ($leg === 'in') {
            $finalLoc = $loc !== '' ? $loc : ($rec['clock_in_location'] ?: 'Main Office');
            $pdo->prepare("
                UPDATE attendance_records
                SET clock_in_lat = ?, clock_in_lng = ?, clock_in_location = ?
                WHERE id = ?
            ")->execute([$lat, $lng, $finalLoc, $record_id]);
        } else {
            $finalLoc = $loc !== '' ? $loc : ($rec['clock_out_location'] ?: ($rec['clock_in_location'] ?: 'Main Office'));
            $pdo->prepare("
                UPDATE attendance_records
                SET clock_out_lat = ?, clock_out_lng = ?, clock_out_location = ?
                WHERE id = ?
            ")->execute([$lat, $lng, $finalLoc, $record_id]);
        }

        echo json_encode([
            "success" => true,
            "message" => "GPS coordinates updated (" . number_format($lat, 6) . ", " . number_format($lng, 6) . ")."
        ]);
        exit;
    }

    echo json_encode(["success" => false, "message" => "Invalid action specified."]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Database error: " . $e->getMessage()]);
}
?>