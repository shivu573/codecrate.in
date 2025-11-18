<?php
// Helper functions for ClassSync

function generateQRCode($data) {
    // Generate unique QR code data
    return strtoupper(substr(md5($data . time()), 0, 16));
}

function generateSessionToken() {
    return bin2hex(random_bytes(32));
}

function hashPassword($password) {
    return password_hash($password, PASSWORD_BCRYPT);
}

function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

function sendJsonResponse($status, $message, $data = null) {
    http_response_code($status);
    $response = [
        'status' => $status,
        'message' => $message
    ];

    if ($data !== null) {
        $response['data'] = $data;
    }

    echo json_encode($response);
    exit;
}

function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

function isLoggedIn() {
    return isset($_SESSION['user_id']) && isset($_SESSION['role']);
}

function requireRole($allowed_roles) {
    if (!isLoggedIn()) {
        sendJsonResponse(401, 'Unauthorized: Please login');
    }

    if (!in_array($_SESSION['role'], $allowed_roles)) {
        sendJsonResponse(403, 'Forbidden: Insufficient permissions');
    }
}

function sanitizeInput($data) {
    return htmlspecialchars(strip_tags(trim($data)));
}

function getMonthlyAttendanceStats($conn, $student_id, $months = 6) {
    $query = "SELECT
                DATE_FORMAT(date, '%Y-%m') as month,
                COUNT(*) as total_days,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_days,
                ROUND((SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as percentage
              FROM attendance
              WHERE student_id = :student_id
                AND date >= DATE_SUB(CURDATE(), INTERVAL :months MONTH)
              GROUP BY month
              ORDER BY month ASC";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->bindParam(':months', $months);
    $stmt->execute();

    return $stmt->fetchAll();
}

function getClassAttendanceStats($conn, $class_id, $date = null) {
    if ($date === null) {
        $date = date('Y-m-d');
    }

    $query = "SELECT
                s.id as student_id,
                u.name as student_name,
                s.roll_no,
                COALESCE(a.status, 'absent') as status
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              LEFT JOIN attendance a ON s.id = a.student_id AND a.date = :date
              WHERE s.class_id = :class_id
              ORDER BY s.roll_no ASC";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->bindParam(':date', $date);
    $stmt->execute();

    return $stmt->fetchAll();
}

function generateStudentQRData($student_id, $user_id) {
    return "STUDENT_" . $student_id . "_" . substr(md5($user_id . time()), 0, 8);
}
?>
