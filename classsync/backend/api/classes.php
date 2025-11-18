<?php
// Classes API for ClassSync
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
            listClasses($conn);
        } elseif ($action === 'details') {
            getClassDetails($conn);
        } elseif ($action === 'teacher') {
            getTeacherClasses($conn);
        }
        break;
    case 'POST':
        if ($action === 'create') {
            createClass($conn);
        } elseif ($action === 'generate-qr') {
            generateClassQR($conn);
        }
        break;
    case 'PUT':
        if ($action === 'update') {
            updateClass($conn);
        }
        break;
    case 'DELETE':
        if ($action === 'delete') {
            deleteClass($conn);
        }
        break;
    default:
        sendJsonResponse(405, 'Method not allowed');
}

function listClasses($conn) {
    requireRole(['admin', 'teacher']);

    $query = "SELECT c.id, c.class_name, c.section, c.academic_year,
                     u.name as teacher_name, u.id as teacher_id,
                     COUNT(DISTINCT s.id) as student_count
              FROM classes c
              LEFT JOIN users u ON c.teacher_id = u.id
              LEFT JOIN students s ON c.id = s.class_id
              GROUP BY c.id, c.class_name, c.section, c.academic_year, u.name, u.id
              ORDER BY c.class_name, c.section";

    $stmt = $conn->prepare($query);
    $stmt->execute();

    $classes = $stmt->fetchAll();
    sendJsonResponse(200, 'Classes retrieved', $classes);
}

function getClassDetails($conn) {
    requireRole(['admin', 'teacher', 'student']);

    $class_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    if (!$class_id) {
        sendJsonResponse(400, 'Class ID is required');
    }

    $query = "SELECT c.id, c.class_name, c.section, c.academic_year,
                     u.name as teacher_name, u.email as teacher_email, u.id as teacher_id,
                     COUNT(DISTINCT s.id) as student_count
              FROM classes c
              LEFT JOIN users u ON c.teacher_id = u.id
              LEFT JOIN students s ON c.id = s.class_id
              WHERE c.id = :class_id
              GROUP BY c.id, c.class_name, c.section, c.academic_year, u.name, u.email, u.id";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Class not found');
    }

    $class = $stmt->fetch();
    sendJsonResponse(200, 'Class details retrieved', $class);
}

function getTeacherClasses($conn) {
    requireRole(['teacher']);

    $teacher_id = $_SESSION['user_id'];

    $query = "SELECT c.id, c.class_name, c.section, c.academic_year,
                     COUNT(DISTINCT s.id) as student_count
              FROM classes c
              LEFT JOIN students s ON c.id = s.class_id
              WHERE c.teacher_id = :teacher_id
              GROUP BY c.id, c.class_name, c.section, c.academic_year
              ORDER BY c.class_name, c.section";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->execute();

    $classes = $stmt->fetchAll();
    sendJsonResponse(200, 'Teacher classes retrieved', $classes);
}

function createClass($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->class_name) || empty($data->academic_year)) {
        sendJsonResponse(400, 'Class name and academic year are required');
    }

    $class_name = sanitizeInput($data->class_name);
    $section = isset($data->section) ? sanitizeInput($data->section) : null;
    $teacher_id = isset($data->teacher_id) ? intval($data->teacher_id) : null;
    $academic_year = sanitizeInput($data->academic_year);

    $query = "INSERT INTO classes (class_name, section, teacher_id, academic_year)
              VALUES (:class_name, :section, :teacher_id, :academic_year)";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_name', $class_name);
    $stmt->bindParam(':section', $section);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->bindParam(':academic_year', $academic_year);

    if ($stmt->execute()) {
        $class_id = $conn->lastInsertId();
        sendJsonResponse(201, 'Class created successfully', ['class_id' => $class_id]);
    } else {
        sendJsonResponse(500, 'Failed to create class');
    }
}

function updateClass($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->id)) {
        sendJsonResponse(400, 'Class ID is required');
    }

    $class_id = intval($data->id);

    $updates = [];
    $params = [':class_id' => $class_id];

    if (isset($data->class_name)) {
        $updates[] = "class_name = :class_name";
        $params[':class_name'] = sanitizeInput($data->class_name);
    }
    if (isset($data->section)) {
        $updates[] = "section = :section";
        $params[':section'] = sanitizeInput($data->section);
    }
    if (isset($data->teacher_id)) {
        $updates[] = "teacher_id = :teacher_id";
        $params[':teacher_id'] = intval($data->teacher_id);
    }
    if (isset($data->academic_year)) {
        $updates[] = "academic_year = :academic_year";
        $params[':academic_year'] = sanitizeInput($data->academic_year);
    }

    if (count($updates) === 0) {
        sendJsonResponse(400, 'No fields to update');
    }

    $query = "UPDATE classes SET " . implode(", ", $updates) . " WHERE id = :class_id";
    $stmt = $conn->prepare($query);

    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }

    if ($stmt->execute()) {
        sendJsonResponse(200, 'Class updated successfully');
    } else {
        sendJsonResponse(500, 'Failed to update class');
    }
}

function deleteClass($conn) {
    requireRole(['admin']);

    $class_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    if (!$class_id) {
        sendJsonResponse(400, 'Class ID is required');
    }

    // Check if class has students
    $query = "SELECT COUNT(*) as count FROM students WHERE class_id = :class_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->execute();

    $result = $stmt->fetch();
    if ($result['count'] > 0) {
        sendJsonResponse(400, 'Cannot delete class with students. Remove students first.');
    }

    $query = "DELETE FROM classes WHERE id = :class_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':class_id', $class_id);

    if ($stmt->execute()) {
        sendJsonResponse(200, 'Class deleted successfully');
    } else {
        sendJsonResponse(500, 'Failed to delete class');
    }
}

function generateClassQR($conn) {
    requireRole(['teacher', 'admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->class_id)) {
        sendJsonResponse(400, 'Class ID is required');
    }

    $class_id = intval($data->class_id);
    $teacher_id = $_SESSION['user_id'];

    // Generate session token for QR
    $session_token = generateSessionToken();
    $expires_at = date('Y-m-d H:i:s', strtotime('+15 minutes'));

    $query = "INSERT INTO qr_sessions (teacher_id, class_id, session_token, expires_at)
              VALUES (:teacher_id, :class_id, :session_token, :expires_at)";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->bindParam(':class_id', $class_id);
    $stmt->bindParam(':session_token', $session_token);
    $stmt->bindParam(':expires_at', $expires_at);

    if ($stmt->execute()) {
        // Return URL format for QR code
        $qr_url = "https://classsync.com/scan?session=" . $session_token;

        sendJsonResponse(200, 'Session QR generated', [
            'session_token' => $session_token,
            'qr_url' => $qr_url,
            'expires_at' => $expires_at,
            'class_id' => $class_id
        ]);
    } else {
        sendJsonResponse(500, 'Failed to generate QR session');
    }
}
?>
