<?php
// Authentication API for ClassSync
require_once '../config/cors.php';
require_once '../config/database.php';
require_once '../utils/helpers.php';

$database = new Database();
$conn = $database->getConnection();

$method = $_SERVER['REQUEST_METHOD'];
$action = isset($_GET['action']) ? $_GET['action'] : '';

switch($method) {
    case 'POST':
        if ($action === 'login') {
            login($conn);
        } elseif ($action === 'logout') {
            logout();
        } elseif ($action === 'register') {
            register($conn);
        }
        break;
    case 'GET':
        if ($action === 'check') {
            checkSession();
        }
        break;
    default:
        sendJsonResponse(405, 'Method not allowed');
}

function login($conn) {
    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->email) || empty($data->password)) {
        sendJsonResponse(400, 'Email and password are required');
    }

    $email = sanitizeInput($data->email);
    $password = $data->password;

    $query = "SELECT id, name, email, password, role, is_active FROM users WHERE email = :email";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':email', $email);
    $stmt->execute();

    if ($stmt->rowCount() === 0) {
        sendJsonResponse(401, 'Invalid credentials');
    }

    $user = $stmt->fetch();

    if (!$user['is_active']) {
        sendJsonResponse(403, 'Account is inactive. Contact administrator.');
    }

    if (!verifyPassword($password, $user['password'])) {
        sendJsonResponse(401, 'Invalid credentials');
    }

    // Set session
    $_SESSION['user_id'] = $user['id'];
    $_SESSION['name'] = $user['name'];
    $_SESSION['email'] = $user['email'];
    $_SESSION['role'] = $user['role'];

    // Get additional info based on role
    $additionalInfo = [];
    if ($user['role'] === 'student') {
        $query = "SELECT s.id as student_id, s.class_id, s.roll_no, s.qr_code_data,
                         c.class_name, c.section
                  FROM students s
                  LEFT JOIN classes c ON s.class_id = c.id
                  WHERE s.user_id = :user_id";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':user_id', $user['id']);
        $stmt->execute();
        $additionalInfo = $stmt->fetch();
        $_SESSION['student_id'] = $additionalInfo['student_id'];
    } elseif ($user['role'] === 'teacher') {
        $query = "SELECT id as teacher_id, department FROM teachers WHERE user_id = :user_id";
        $stmt = $conn->prepare($query);
        $stmt->bindParam(':user_id', $user['id']);
        $stmt->execute();
        $additionalInfo = $stmt->fetch();
        $_SESSION['teacher_id'] = $additionalInfo['teacher_id'];
    }

    sendJsonResponse(200, 'Login successful', [
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'role' => $user['role']
        ],
        'additional' => $additionalInfo
    ]);
}

function logout() {
    session_destroy();
    sendJsonResponse(200, 'Logout successful');
}

function checkSession() {
    if (isLoggedIn()) {
        sendJsonResponse(200, 'Session valid', [
            'user_id' => $_SESSION['user_id'],
            'name' => $_SESSION['name'],
            'email' => $_SESSION['email'],
            'role' => $_SESSION['role']
        ]);
    } else {
        sendJsonResponse(401, 'No active session');
    }
}

function register($conn) {
    requireRole(['admin']);

    $data = json_decode(file_get_contents("php://input"));

    if (empty($data->name) || empty($data->email) || empty($data->password) || empty($data->role)) {
        sendJsonResponse(400, 'Name, email, password and role are required');
    }

    $name = sanitizeInput($data->name);
    $email = sanitizeInput($data->email);
    $password = hashPassword($data->password);
    $role = sanitizeInput($data->role);

    if (!validateEmail($email)) {
        sendJsonResponse(400, 'Invalid email format');
    }

    if (!in_array($role, ['admin', 'teacher', 'student'])) {
        sendJsonResponse(400, 'Invalid role');
    }

    // Check if email exists
    $query = "SELECT id FROM users WHERE email = :email";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':email', $email);
    $stmt->execute();

    if ($stmt->rowCount() > 0) {
        sendJsonResponse(409, 'Email already exists');
    }

    // Insert user
    $query = "INSERT INTO users (name, email, password, role) VALUES (:name, :email, :password, :role)";
    $stmt = $conn->prepare($query);
    $stmt->bindParam(':name', $name);
    $stmt->bindParam(':email', $email);
    $stmt->bindParam(':password', $password);
    $stmt->bindParam(':role', $role);

    if ($stmt->execute()) {
        $user_id = $conn->lastInsertId();
        sendJsonResponse(201, 'User created successfully', ['user_id' => $user_id]);
    } else {
        sendJsonResponse(500, 'Failed to create user');
    }
}
?>
