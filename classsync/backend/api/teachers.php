<?php
// Teachers API for ClassSync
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
            listTeachers($conn);
        } elseif ($action === 'details') {
            getTeacherDetails($conn);
        }
        break;
    case 'POST':
        if ($action === 'create') {
            createTeacher($conn);
        }
        break;
    case 'PUT':
        if ($action === 'update') {
            updateTeacher($conn);
        }
        break;
    case 'DELETE':
        if ($action === 'delete') {
            deleteTeacher($conn);
        }
        break;
    default:
        sendJsonResponse(405, 'Method not allowed');
}

function listTeachers($conn) {
    requireRole(['admin']);

    $query = "SELECT t.id, u.name, u.email, t.department, t.qualification, t.contact,
                     COUNT(DISTINCT c.id) as class_count
              FROM teachers t
              INNER JOIN users u ON t.user_id = u.id
              LEFT JOIN classes c ON u.id = c.teacher_id
              WHERE u.is_active = 1
              GROUP BY t.id, u.name, u.email, t.department, t.qualification, t.contact
              ORDER BY u.name";

    $stmt = $conn->prepare($query);
    $stmt->execute();

    $teachers = $stmt->fetchAll();
    sendJsonResponse(200, 'Teachers retrieved', $teachers);
}

function getTeacherDetails($conn) {
    requireRole(['admin', 'teacher']);

    $teacher_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    // Teachers can only view their own details
    if ($_SESSION['role'] === 'teacher' && !$teacher_id) {
        $teacher_id = $_SESSION['teacher_id'];
    }

    if (!$teacher_id) {
        sendJsonResponse(400, 'Teacher ID is required');
    }

    $query = "SELECT t.id, u.name, u.email, t.department, t.qualification, t.contact, u.id as user_id
              FROM teachers t
              INNER JOIN users u ON t.user_id = u.id
              WHERE t.id = :teacher_id";

    $stmt = $conn->prepare($query);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Teacher not found');
    }

    $teacher = $stmt->fetch();
    sendJsonResponse(200, 'Teacher details retrieved', $teacher);
}

function createTeacher($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->name) || empty($data->email) || empty($data->password)) {
        sendJsonResponse(400, 'Name, email and password are required');
    }

    try {
        $conn->beginTransaction();

        // Create user
        $name = sanitizeInput($data->name);
        $email = sanitizeInput($data->email);
        $password = hashPassword($data->password);

        $query = "INSERT INTO users (name, email, password, role) VALUES (:name, :email, :password, 'teacher')";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':name', $name);
        $stmt->bindParam(':email', $email);
        $stmt->bindParam(':password', $password);
        $stmt->execute();

        $user_id = $conn->lastInsertId();

        // Create teacher record
        $department = isset($data->department) ? sanitizeInput($data->department) : null;
        $qualification = isset($data->qualification) ? sanitizeInput($data->qualification) : null;
        $contact = isset($data->contact) ? sanitizeInput($data->contact) : null;

        $query = "INSERT INTO teachers (user_id, department, qualification, contact)
                  VALUES (:user_id, :department, :qualification, :contact)";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':department', $department);
        $stmt->bindParam(':qualification', $qualification);
        $stmt->bindParam(':contact', $contact);
        $stmt->execute();

        $teacher_id = $conn->lastInsertId();

        $conn->commit();

        sendJsonResponse(201, 'Teacher created successfully', [
            'teacher_id' => $teacher_id,
            'user_id' => $user_id
        ]);
    } catch (Exception $e) {
        $conn->rollBack();
        sendJsonResponse(500, 'Failed to create teacher: ' . $e->getMessage());
    }
}

function updateTeacher($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->id)) {
        sendJsonResponse(400, 'Teacher ID is required');
    }

    $teacher_id = intval($data->id);

    // Get user_id
    $query = "SELECT user_id FROM teachers WHERE id = :teacher_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Teacher not found');
    }

    $teacher = $stmt->fetch();
    $user_id = $teacher['user_id'];

    try {
        $conn->beginTransaction();

        // Update user info
        if (isset($data->name) || isset($data->email)) {
            $updates = [];
            $params = [':user_id' => $user_id];

            if (isset($data->name)) {
                $updates[] = "name = :name";
                $params[':name'] = sanitizeInput($data->name);
            }
            if (isset($data->email)) {
                $updates[] = "email = :email";
                $params[':email'] = sanitizeInput($data->email);
            }

            $query = "UPDATE users SET " . implode(", ", $updates) . " WHERE id = :user_id";
            $stmt = $conn->prepare($query);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
        }

        // Update teacher info
        if (isset($data->department) || isset($data->qualification) || isset($data->contact)) {
            $updates = [];
            $params = [':teacher_id' => $teacher_id];

            if (isset($data->department)) {
                $updates[] = "department = :department";
                $params[':department'] = sanitizeInput($data->department);
            }
            if (isset($data->qualification)) {
                $updates[] = "qualification = :qualification";
                $params[':qualification'] = sanitizeInput($data->qualification);
            }
            if (isset($data->contact)) {
                $updates[] = "contact = :contact";
                $params[':contact'] = sanitizeInput($data->contact);
            }

            $query = "UPDATE teachers SET " . implode(", ", $updates) . " WHERE id = :teacher_id";
            $stmt = $conn->prepare($query);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->execute();
        }

        $conn->commit();
        sendJsonResponse(200, 'Teacher updated successfully');
    } catch (Exception $e) {
        $conn->rollBack();
        sendJsonResponse(500, 'Failed to update teacher: ' . $e->getMessage());
    }
}

function deleteTeacher($conn) {
    requireRole(['admin']);

    $teacher_id = isset($_GET['id']) ? intval($_GET['id']) : null;

    if (!$teacher_id) {
        sendJsonResponse(400, 'Teacher ID is required');
    }

    // Get user_id
    $query = "SELECT user_id FROM teachers WHERE id = :teacher_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':teacher_id', $teacher_id);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(404, 'Teacher not found');
    }

    $teacher = $stmt->fetch();
    $user_id = $teacher['user_id'];

    // Soft delete by deactivating user
    $query = "UPDATE users SET is_active = 0 WHERE id = :user_id";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':user_id', $user_id);

    if ($stmt->execute()) {
        sendJsonResponse(200, 'Teacher deleted successfully');
    } else {
        sendJsonResponse(500, 'Failed to delete teacher');
    }
}
?>
