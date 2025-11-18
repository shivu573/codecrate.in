<?php
// Students API for ClassSync
require_once '../config/cors.php';
require_once '../config/database.php';
require_once '../utils/helpers.php';

$database = new Database();
$conn = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch($method) {
    case 'GET':
        if ($action === 'list') {
            listStudents($conn);
        } elseif ($action === 'details') {
            getStudentDetails($conn);
        } elseif ($action === 'attendance') {
            getStudentAttendance($conn);
        } elseif ($action === 'qr') {
            getStudentQR($conn);
        }
        break;
    case 'POST':
        if ($action === 'create') {
            createStudent($conn);
        }
        break;
    case 'PUT':
        if ($action === 'update') {
            updateStudent($conn);
        }
        break;
    case 'DELETE':
        if ($action === 'delete') {
            deleteStudent($conn);
        }
        break;
    default:
        sendJsonResponse(405, 'Method not allowed');
}

function listStudents($conn) {
    requireRole(['admin', 'teacher']);

    $class_id = isset($_GET['class_id']) ? intval($_GET['class_id']) : null;

    $query = "SELECT s.id, s.roll_no, u.name, u.email, c.class_name, c.section, s.qr_code_data
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              LEFT JOIN classes c ON s.class_id = c.id
              WHERE u.is_active = 1";

    if ($class_id) {
        $query .= " AND s.class_id = :class_id";
    }

    $query .= " ORDER BY c.class_name, s.roll_no";

    $stmt = $conn->prepare($query);
    if ($class_id) {
        $stmt->bindParam(':class_id', $class_id);
    }
    $stmt->execute();

    $students = $stmt->fetchAll();
    sendJsonResponse(200, 'Students retrieved', $students);
}

function getStudentDetails($conn) {
    requireRole(['admin', 'teacher', 'student']);

    $student_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    // Students can only view their own details
    if ($_SESSION['role'] === 'student') {
        $student_id = $_SESSION['student_id'];
    }

    if (!$student_id) {
        sendJsonResponse(400, 'Student ID is required');
    }

    $query = "SELECT s.id, s.roll_no, s.qr_code_data, s.qr_code_image, s.parent_contact,
                     s.date_of_birth, u.name, u.email, c.class_name, c.section, c.id as class_id
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              LEFT JOIN classes c ON s.class_id = c.id
              WHERE s.id = :student_id";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Student not found');
    }

    $student = $stmt->fetch();
    sendJsonResponse(200, 'Student details retrieved', $student);
}

function getStudentAttendance($conn) {
    requireRole(['admin', 'teacher', 'student']);

    $student_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    // Students can only view their own attendance
    if ($_SESSION['role'] === 'student') {
        $student_id = $_SESSION['student_id'];
    }

    if (!$student_id) {
        sendJsonResponse(400, 'Student ID is required');
    }

    $months = isset($_GET['months']) ? intval($_GET['months']) : 6;

    $stats = getMonthlyAttendanceStats($conn, $student_id, $months);

    // Get overall stats
    $query = "SELECT
                COUNT(*) as total_days,
                SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) as present_days,
                SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_days,
                ROUND((SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END) / COUNT(*)) * 100, 2) as percentage
              FROM attendance
              WHERE student_id = :student_id
                AND date >= DATE_SUB(CURDATE(), INTERVAL :months MONTH)";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->bindParam(':months', $months);
    $stmt->execute();

    $overall = $stmt->fetch();

    sendJsonResponse(200, 'Attendance retrieved', [
        'monthly' => $stats,
        'overall' => $overall
    ]);
}

function getStudentQR($conn) {
    requireRole(['student', 'admin', 'teacher']);

    $student_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    // Students can only view their own QR
    if ($_SESSION['role'] === 'student') {
        $student_id = $_SESSION['student_id'];
    }

    if (!$student_id) {
        sendJsonResponse(400, 'Student ID is required');
    }

    $query = "SELECT s.qr_code_data, u.name, s.roll_no, c.class_name, c.section
              FROM students s
              INNER JOIN users u ON s.user_id = u.id
              LEFT JOIN classes c ON s.class_id = c.id
              WHERE s.id = :student_id";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Student not found');
    }

    $student = $stmt->fetch();
    sendJsonResponse(200, 'QR data retrieved', $student);
}

function createStudent($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->name) || empty($data->email) || empty($data->password) ||
        empty($data->roll_no) || empty($data->class_id)) {
        sendJsonResponse(400, 'Name, email, password, roll_no and class_id are required');
    }

    try {
        $conn->beginTransaction();

        // Create user
        $name = sanitizeInput($data->name);
        $email = sanitizeInput($data->email);
        $password = hashPassword($data->password);
        $roll_no = sanitizeInput($data->roll_no);
        $class_id = intval($data->class_id);

        $query = "INSERT INTO users (name, email, password, role) VALUES (:name, :email, :password, 'student')";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':email', $email);
        $stmt->bindParam(':password', $password);
        $stmt->execute();

        $user_id = $conn->lastInsertId();

        // Generate QR code data
        $qr_code_data = generateStudentQRData($user_id, $user_id);

        // Create student record
        $query = "INSERT INTO students (user_id, class_id, roll_no, qr_code_data, parent_contact, date_of_birth)
                  VALUES (:user_id, :class_id, :roll_no, :qr_code_data, :parent_contact, :dob)";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':class_id', $class_id);
        $stmt->bindParam(':roll_no', $roll_no);
        $stmt->bindParam(':qr_code_data', $qr_code_data);

        $parent_contact = isset($data->parent_contact) ? sanitizeInput($data->parent_contact) : null;
        $dob = isset($data->date_of_birth) ? sanitizeInput($data->date_of_birth) : null;
        $stmt->bindParam(':parent_contact', $parent_contact);
        $stmt->bindParam(':dob', $dob);

        $stmt->execute();
        $student_id = $conn->lastInsertId();

        $conn->commit();

        sendJsonResponse(201, 'Student created successfully', [
            'student_id' => $student_id,
            'user_id' => $user_id,
            'qr_code_data' => $qr_code_data
        ]);
    } catch (Exception $e) {
        $conn->rollBack();
        sendJsonResponse(500, 'Failed to create student: ' . $e->getMessage());
    }
}

function updateStudent($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->id)) {
        sendJsonResponse(400, 'Student ID is required');
    }

    $student_id = intval($data->id);

    // Get user_id
    $query = "SELECT user_id FROM students WHERE id = :student_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Student not found');
    }

    $student = $stmt->fetch();
    $user_id = $student['user_id'];

    try {
        $conn->beginTransaction();

        // Update user info
        if (isset($data->name) || isset($data->email)) {
            $query = "UPDATE users SET ";
            $updates = [];

            if (isset($data->name)) {
                $updates[] = "name = :name";
            }
            if (isset($data->email)) {
                $updates[] = "email = :email";
            }

            $query .= implode(", ", $updates) . " WHERE id = :user_id";
            $stmt = $conn->prepare($query);

            if (isset($data->name)) {
                $name = sanitizeInput($data->name);
                $stmt->bindParam(':name', $name);
            }
            if (isset($data->email)) {
                $email = sanitizeInput($data->email);
                $stmt->bindParam(':email', $email);
            }

            $stmt->bindParam(':user_id', $user_id);
            $stmt->execute();
        }

        // Update student info
        $query = "UPDATE students SET ";
        $updates = [];

        if (isset($data->class_id)) {
            $updates[] = "class_id = :class_id";
        }
        if (isset($data->roll_no)) {
            $updates[] = "roll_no = :roll_no";
        }
        if (isset($data->parent_contact)) {
            $updates[] = "parent_contact = :parent_contact";
        }

        if (count($updates) > 0) {
            $query .= implode(", ", $updates) . " WHERE id = :student_id";
            $stmt = $conn->prepare($query);

            if (isset($data->class_id)) {
                $class_id = intval($data->class_id);
                $stmt->bindParam(':class_id', $class_id);
            }
            if (isset($data->roll_no)) {
                $roll_no = sanitizeInput($data->roll_no);
                $stmt->bindParam(':roll_no', $roll_no);
            }
            if (isset($data->parent_contact)) {
                $parent_contact = sanitizeInput($data->parent_contact);
                $stmt->bindParam(':parent_contact', $parent_contact);
            }

            $stmt->bindParam(':student_id', $student_id);
            $stmt->execute();
        }

        $conn->commit();
        sendJsonResponse(200, 'Student updated successfully');
    } catch (Exception $e) {
        $conn->rollBack();
        sendJsonResponse(500, 'Failed to update student: ' . $e->getMessage());
    }
}

function deleteStudent($conn) {
    requireRole(['admin']);

    $student_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    if (!$student_id) {
        sendJsonResponse(400, 'Student ID is required');
    }

    // Get user_id
    $query = "SELECT user_id FROM students WHERE id = :student_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':student_id', $student_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Student not found');
    }

    $student = $stmt->fetch();
    $user_id = $student['user_id'];

    // Soft delete by deactivating user
    $query = "UPDATE users SET is_active = 0 WHERE id = :user_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':user_id', $user_id);

    if ($stmt->execute()) {
        sendJsonResponse(200, 'Student deleted successfully');
    } else {
        sendJsonResponse(500, 'Failed to delete student');
    }
}
?>
