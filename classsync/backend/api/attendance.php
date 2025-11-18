<?php
// Attendance API for ClassSync
require_once '../config/cors.php';
require_once '../config/database.php';
require_once '../utils/helpers.php';

$database = new Database();
$conn = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch($method) {
    case 'GET':
        if ($action === 'class') {
            getClassAttendance($conn);
        } elseif ($action === 'report') {
            getAttendanceReport($conn);
        } elseif ($action === 'stats') {
            getAttendanceStats($conn);
        }
        break;
    case 'POST':
        if ($action === 'mark') {
            markAttendance($conn);
        } elseif ($action === 'scan') {
            scanQRAttendance($conn);
        } elseif ($action === 'bulk') {
            bulkMarkAttendance($conn);
        }
        break;
    case 'PUT':
        if ($action === 'update') {
            updateAttendance($conn);
        }
        break;
    default:
        sendJsonResponse(405, 'Method not allowed');
}

function getClassAttendance($conn) {
    requireRole(['admin', 'teacher']);

    $class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : null;
    $date = isset($_GET['date']) ? sanitizeInput($_GET['date']) : date('Y-m-d');

    if (!$class_id) {
        sendJsonResponse(400, 'Class ID is required');
    }

    $attendance = getClassAttendanceStats($conn, $class_id, $date);

    sendJsonResponse(200, 'Attendance retrieved', $attendance);
}

function markAttendance($conn) {
    requireRole(['teacher', 'admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->student_id) || empty($data->class_id) || empty($data->status)) {
        sendJsonResponse(400, 'Student ID, class ID and status are required');
    }

    $student_id = intval($data->student_id);
    $class_id = intval($data->class_id);
    $status = sanitizeInput($data->status);
    $date = isset($data->date) ? sanitizeInput($data->date) : date('Y-m-d');
    $teacher_id = $_SESSION['user_id'];
    $remarks = isset($data->remarks) ? sanitizeInput($data->remarks) : null;

    if (!in_array($status, ['present', 'absent', 'late'])) {
        sendJsonResponse(400, 'Invalid status');
    }

    // Check if attendance already exists
    $query = "SELECT id FROM attendance WHERE student_id = :student_id AND date = :date";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->bindParam(':date', $date);
    $stmt->execute();

    if ($stmt->rowCount() > 0) {
        // Update existing attendance
        $attendance_id = $stmt->fetch()['id'];
        $query = "UPDATE attendance SET status = :status, teacher_id = :teacher_id, remarks = :remarks
                  WHERE id = :id";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':status', $status);
        $stmt->bindParam(':teacher_id', $teacher_id);
        $stmt->bindParam(':remarks', $remarks);
        $stmt->bindParam(':id', $attendance_id);
        $stmt->execute();

        sendJsonResponse(200, 'Attendance updated successfully');
    } else {
        // Insert new attendance
        $query = "INSERT INTO attendance (student_id, class_id, date, status, teacher_id, remarks)
                  VALUES (:student_id, :class_id, :date, :status, :teacher_id, :remarks)";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':student_id', $student_id);
        $stmt->bindParam(':class_id', $class_id);
        $stmt->bindParam(':date', $date);
        $stmt->bindParam(':status', $status);
        $stmt->bindParam(':teacher_id', $teacher_id);
        $stmt->bindParam(':remarks', $remarks);

        if ($stmt->execute()) {
            sendJsonResponse(201, 'Attendance marked successfully');
        } else {
            sendJsonResponse(500, 'Failed to mark attendance');
        }
    }
}

function scanQRAttendance($conn) {
    requireRole(['teacher', 'admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->qr_code_data) || empty($data->class_id)) {
        sendJsonResponse(400, 'QR code data and class ID are required');
    }

    $qr_code_data = sanitizeInput($data->qr_code_data);
    $class_id = intval($data->class_id);

    // Find student by QR code
    $query = "SELECT s.id, s.user_id, u.name, s.roll_no
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              WHERE s.qr_code_data = :qr_code_data AND s.class_id = :class_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':qr_code_data', $qr_code_data);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Student not found or not in this class');
    }

    $student = $stmt->fetch();
    $student_id = $student['id'];
    $date = date('Y-m-d');
    $teacher_id = $_SESSION['user_id'];

    // Check if already marked
    $query = "SELECT id, status FROM attendance WHERE student_id = :student_id AND date = :date";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->bindParam(':date', $date);
    $stmt->execute();

    if ($stmt->rowCount() > 0) {
        $attendance = $stmt->fetch();
        sendJsonResponse(200, 'Already marked ' . $attendance['status'], [
            'student' => $student,
            'status' => $attendance['status'],
            'already_marked' => true
        ]);
    }

    // Mark as present
    $query = "INSERT INTO attendance (student_id, class_id, date, status, teacher_id)
              VALUES (:student_id, :class_id, :date, 'present', :teacher_id)";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->bindParam(':date', $date);
    $stmt->bindParam(':teacher_id', $teacher_id);

    if ($stmt->execute()) {
        sendJsonResponse(201, 'Attendance marked successfully', [
            'student' => $student,
            'status' => 'present',
            'already_marked' => false
        ]);
    } else {
        sendJsonResponse(500, 'Failed to mark attendance');
    }
}

function bulkMarkAttendance($conn) {
    requireRole(['teacher', 'admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->attendances) || !is_array($data->attendances)) {
        sendJsonResponse(400, 'Attendances array is required');
    }

    $teacher_id = $_SESSION['user_id'];
    $date = isset($data->date) ? sanitizeInput($data->date) : date('Y-m-d');

    try {
        $conn->beginTransaction();

        $success_count = 0;
        $errors = [];

        foreach ($data->attendances as $attendance) {
            if (empty($attendance->student_id) || empty($attendance->class_id) || empty($attendance->status)) {
                $errors[] = "Missing required fields for student " . ($attendance->student_id ?? 'unknown');
                continue;
            }

            $student_id = intval($attendance->student_id);
            $class_id = intval($attendance->class_id);
            $status = sanitizeInput($attendance->status);

            // Check if exists
            $query = "SELECT id FROM attendance WHERE student_id = :student_id AND date = :date";
            $stmt = $conn->prepare($query);
            $stmt->bindParam(':student_id', $student_id);
            $stmt->bindParam(':date', $date);
            $stmt->execute();

            if ($stmt->rowCount() > 0) {
                // Update
                $attendance_id = $stmt->fetch()['id'];
                $query = "UPDATE attendance SET status = :status, teacher_id = :teacher_id WHERE id = :id";
                $stmt = $conn->prepare($query);
                $stmt->bindParam(':status', $status);
                $stmt->bindParam(':teacher_id', $teacher_id);
                $stmt->bindParam(':id', $attendance_id);
            } else {
                // Insert
                $query = "INSERT INTO attendance (student_id, class_id, date, status, teacher_id)
                          VALUES (:student_id, :class_id, :date, :status, :teacher_id)";
                $stmt = $conn->prepare($query);
                $stmt->bindParam(':student_id', $student_id);
                $stmt->bindParam(':class_id', $class_id);
                $stmt->bindParam(':date', $date);
                $stmt->bindParam(':status', $status);
                $stmt->bindParam(':teacher_id', $teacher_id);
            }

            if ($stmt->execute()) {
                $success_count++;
            } else {
                $errors[] = "Failed to mark attendance for student " . $student_id;
            }
        }

        $conn->commit();

        sendJsonResponse(200, "Marked $success_count attendances", [
            'success_count' => $success_count,
            'errors' => $errors
        ]);
    } catch (Exception $e) {
        $conn->rollBack();
        sendJsonResponse(500, 'Failed to mark attendances: ' . $e->getMessage());
    }
}

function getAttendanceReport($conn) {
    requireRole(['admin', 'teacher']);

    $class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : null;
    $start_date = isset($_GET['start_date']) ? sanitizeInput($_GET['start_date']) : date('Y-m-01');
    $end_date = isset($_GET['end_date']) ? sanitizeInput($_GET['end_date']) : date('Y-m-t');

    if (!$class_id) {
        sendJsonResponse(400, 'Class ID is required');
    }

    $query = "SELECT
                s.id as student_id,
                u.name as student_name,
                s.roll_no,
                COUNT(a.id) as total_days,
                SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) as present_days,
                SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END) as absent_days,
                SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END) as late_days,
                ROUND((SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) / COUNT(a.id)) * 100, 2) as percentage
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              LEFT JOIN attendance a ON s.id = a.student_id
                AND a.date BETWEEN :start_date AND :end_date
              WHERE s.class_id = :class_id
              GROUP BY s.id, u.name, s.roll_no
              ORDER BY s.roll_no";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->bindParam(':start_date', $start_date);
    $stmt->bindParam(':end_date', $end_date);
    $stmt->execute();

    $report = $stmt->fetchAll();

    sendJsonResponse(200, 'Report generated', [
        'report' => $report,
        'start_date' => $start_date,
        'end_date' => $end_date
    ]);
}

function getAttendanceStats($conn) {
    requireRole(['admin']);

    // Overall statistics
    $query = "SELECT
                COUNT(DISTINCT student_id) as total_students,
                COUNT(*) as total_records,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as total_present,
                SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as total_absent,
                ROUND((SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as overall_percentage
              FROM attendance
              WHERE date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)";

    $stmt = $conn->prepare($query);
    $stmt->execute();
    $overall = $stmt->fetch();

    // Class-wise statistics
    $query = "SELECT
                c.id as class_id,
                c.class_name,
                c.section,
                COUNT(DISTINCT s.id) as total_students,
                COUNT(a.id) as total_records,
                SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) as present_count,
                ROUND((SUM(CASE WHEN a.status = 'present' THEN 1 ELSE 0 END) / COUNT(a.id)) * 100, 2) as percentage
              FROM classes c
              LEFT JOIN students s ON c.id = s.class_id
              LEFT JOIN attendance a ON s.id = a.student_id
                AND a.date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY c.id, c.class_name, c.section
              ORDER BY c.class_name, c.section";

    $stmt = $conn->prepare($query);
    $stmt->execute();
    $classwise = $stmt->fetchAll();

    // Monthly trend
    $query = "SELECT
                DATE_FORMAT(date, '%Y-%m') as month,
                COUNT(*) as total_records,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_count,
                ROUND((SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as percentage
              FROM attendance
              WHERE date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
              GROUP BY month
              ORDER BY month";

    $stmt = $conn->prepare($query);
    $stmt->execute();
    $monthly = $stmt->fetchAll();

    sendJsonResponse(200, 'Statistics retrieved', [
        'overall' => $overall,
        'classwise' => $classwise,
        'monthly' => $monthly
    ]);
}

function updateAttendance($conn) {
    requireRole(['teacher', 'admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->id) || empty($data->status)) {
        sendJsonResponse(400, 'Attendance ID and status are required');
    }

    $id = intval($data->id);
    $status = sanitizeInput($data->status);
    $remarks = isset($data->remarks) ? sanitizeInput($data->remarks) : null;

    if (!in_array($status, ['present', 'absent', 'late'])) {
        sendJsonResponse(400, 'Invalid status');
    }

    $query = "UPDATE attendance SET status = :status, remarks = :remarks WHERE id = :id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':status', $status);
    $stmt->bindParam(':remarks', $remarks);
    $stmt->bindParam(':id', $id);

    if ($stmt->execute()) {
        sendJsonResponse(200, 'Attendance updated successfully');
    } else {
        sendJsonResponse(500, 'Failed to update attendance');
    }
}
?>
