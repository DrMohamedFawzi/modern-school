<?php
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Database configuration
$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'aegis_x';

$conn = null;
$db_fallback = false;

try {
    $conn = new mysqli($db_host, $db_user, $db_pass);
    if ($conn->connect_error) {
        throw new Exception("Connection failed: " . $conn->connect_error);
    }
    
    // Create DB if not exists
    $conn->query("CREATE DATABASE IF NOT EXISTS $db_name DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $conn->select_db($db_name);
    
    // Ensure all tables exist
    $conn->query("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) UNIQUE NOT NULL,
        password VARCHAR(255) NOT NULL,
        email VARCHAR(100) UNIQUE NOT NULL,
        role VARCHAR(20) NOT NULL,
        official_name VARCHAR(150) NOT NULL,
        qr_code_hash VARCHAR(128) UNIQUE NOT NULL,
        institution_id INT DEFAULT NULL,
        is_approved TINYINT DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS classes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        class_code VARCHAR(50) UNIQUE NOT NULL,
        class_name VARCHAR(150) NOT NULL,
        teacher_id INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $conn->query("CREATE TABLE IF NOT EXISTS enrollment_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        class_id INT NOT NULL,
        status VARCHAR(20) DEFAULT 'pending',
        requested_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $conn->query("CREATE TABLE IF NOT EXISTS exams (
        id INT AUTO_INCREMENT PRIMARY KEY,
        exam_code VARCHAR(50) UNIQUE NOT NULL,
        exam_title VARCHAR(255) NOT NULL,
        class_id INT DEFAULT NULL,
        questions_json TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    
    $conn->query("CREATE TABLE IF NOT EXISTS exam_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        exam_code VARCHAR(50) NOT NULL,
        current_seed VARCHAR(50) NOT NULL,
        score DECIMAL(5,2) DEFAULT 0.00,
        integrity_index INT DEFAULT 100,
        status VARCHAR(20) DEFAULT 'active',
        started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    
    $conn->query("CREATE TABLE IF NOT EXISTS violations (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        exam_code VARCHAR(50) NOT NULL,
        violation_type VARCHAR(100) NOT NULL,
        details TEXT,
        severity VARCHAR(20) DEFAULT 'medium',
        detected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS heartbeats (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        exam_code VARCHAR(50) NOT NULL,
        status VARCHAR(20) NOT NULL,
        duration_seconds INT DEFAULT 0,
        detected_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    $conn->query("CREATE TABLE IF NOT EXISTS fingerprints (
        id INT AUTO_INCREMENT PRIMARY KEY,
        student_id INT NOT NULL,
        user_agent TEXT,
        screen_resolution VARCHAR(50),
        canvas_hash VARCHAR(128),
        webgl_vendor VARCHAR(255),
        webgl_renderer VARCHAR(255),
        is_headless TINYINT(1) DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // ─── Auto-Migration: add missing columns to existing tables ──────────────
    // Users table — add columns added in later schema versions
    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS institution_id INT DEFAULT NULL");
    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS is_approved TINYINT DEFAULT 1");
    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS official_name VARCHAR(150) NOT NULL DEFAULT ''");
    $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS qr_code_hash VARCHAR(128) DEFAULT NULL");

    // Exams table — add class_id column if missing
    $conn->query("ALTER TABLE exams ADD COLUMN IF NOT EXISTS class_id INT DEFAULT NULL");
    // ─────────────────────────────────────────────────────────────────────────

} catch (Exception $e) {
    $db_fallback = true;
}

$action = isset($_GET['action']) ? $_GET['action'] : '';

// Helper function to save file-based logs
function log_to_file($type, $data) {
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    $file = $dir . '/' . $type . '.json';
    $current = [];
    if (file_exists($file)) {
        $current = json_decode(file_get_contents($file), true) ?: [];
    }
    if (!isset($data['id'])) {
        $data['id'] = count($current) + 1;
    }
    if (!isset($data['detected_at']) && !isset($data['created_at'])) {
        $data['detected_at'] = date('Y-m-d H:i:s');
    }
    $current[] = $data;
    file_put_contents($file, json_encode($current, JSON_PRETTY_PRINT));
    return $data;
}

function read_from_file($type) {
    $file = __DIR__ . '/logs/' . $type . '.json';
    if (file_exists($file)) {
        return json_decode(file_get_contents($file), true) ?: [];
    }
    return [];
}

function update_file_logs($type, $updated_list) {
    $file = __DIR__ . '/logs/' . $type . '.json';
    file_put_contents($file, json_encode($updated_list, JSON_PRETTY_PRINT));
}

$input = json_decode(file_get_contents('php://input'), true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // REGISTER
    if ($action === 'register') {
        $username = $input['username'] ?? '';
        $password = password_hash($input['password'] ?? '', PASSWORD_DEFAULT);
        $email = $input['email'] ?? '';
        $role = $input['role'] ?? 'student';
        $official_name = $input['official_name'] ?? '';
        // institution_id: NULL for institutions themselves and students, required only for teachers
        $institution_id = (!empty($input['institution_id']) && $input['institution_id'] > 0) ? (int)$input['institution_id'] : null;
        // Teachers require admin approval; institutions and students are auto-approved
        $is_approved = ($role === 'teacher') ? 0 : 1;
        $qr_code_hash = 'qr_' . md5($email . time());

        if (!$db_fallback) {
            // Use separate query path depending on whether institution_id is provided
            if ($institution_id !== null) {
                $stmt = $conn->prepare("INSERT INTO users (username, password, email, role, official_name, qr_code_hash, institution_id, is_approved) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                if (!$stmt) {
                    echo json_encode(['status' => 'error', 'message' => 'prepare failed: ' . $conn->error]);
                    exit;
                }
                $stmt->bind_param("ssssssii", $username, $password, $email, $role, $official_name, $qr_code_hash, $institution_id, $is_approved);
            } else {
                $stmt = $conn->prepare("INSERT INTO users (username, password, email, role, official_name, qr_code_hash, is_approved) VALUES (?, ?, ?, ?, ?, ?, ?)");
                if (!$stmt) {
                    echo json_encode(['status' => 'error', 'message' => 'prepare failed: ' . $conn->error]);
                    exit;
                }
                $stmt->bind_param("ssssssi", $username, $password, $email, $role, $official_name, $qr_code_hash, $is_approved);
            }
            
            if ($stmt->execute()) {
                $user_id = $stmt->insert_id;
                $stmt->close();
                echo json_encode([
                    'status' => 'success',
                    'user' => ['id' => $user_id, 'username' => $username, 'role' => $role, 'official_name' => $official_name, 'qr_code' => $qr_code_hash, 'is_approved' => $is_approved]
                ]);
            } else {
                $err = $stmt ? $stmt->error : $conn->error;
                echo json_encode(['status' => 'error', 'message' => 'فشل الحفظ: ' . $err]);
            }
        } else {
            $users = read_from_file('users');
            foreach ($users as $u) {
                if ($u['username'] === $username || $u['email'] === $email) {
                    echo json_encode(['status' => 'error', 'message' => 'Username or email already exists']);
                    exit;
                }
            }
            $new_user = [
                'username' => $username,
                'password' => $password,
                'email' => $email,
                'role' => $role,
                'official_name' => $official_name,
                'qr_code_hash' => $qr_code_hash,
                'institution_id' => $institution_id,
                'is_approved' => $is_approved
            ];
            $saved = log_to_file('users', $new_user);
            echo json_encode([
                'status' => 'success',
                'user' => ['id' => $saved['id'], 'username' => $username, 'role' => $role, 'official_name' => $official_name, 'qr_code' => $qr_code_hash, 'is_approved' => $is_approved]
            ]);
        }
        exit;
    }

    // LOGIN
    if ($action === 'login') {
        $username = $input['username'] ?? '';
        $password = $input['password'] ?? '';

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->bind_param("s", $username);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                if (password_verify($password, $row['password'])) {
                    if ((int)$row['is_approved'] === 0) {
                        echo json_encode(['status' => 'error', 'message' => 'بانتظار موافقة مدير المؤسسة على تفعيل حسابك كمعلم.']);
                        exit;
                    }
                    echo json_encode([
                        'status' => 'success',
                        'user' => ['id' => $row['id'], 'username' => $row['username'], 'role' => $row['role'], 'official_name' => $row['official_name'], 'qr_code' => $row['qr_code_hash'], 'institution_id' => $row['institution_id']]
                    ]);
                    exit;
                }
            }
            echo json_encode(['status' => 'error', 'message' => 'اسم المستخدم أو كلمة المرور غير صحيحة.']);
        } else {
            $users = read_from_file('users');
            foreach ($users as $u) {
                if ($u['username'] === $username && password_verify($password, $u['password'])) {
                    if ((int)$u['is_approved'] === 0) {
                        echo json_encode(['status' => 'error', 'message' => 'بانتظار موافقة مدير المؤسسة على تفعيل حسابك كمعلم.']);
                        exit;
                    }
                    echo json_encode([
                        'status' => 'success',
                        'user' => ['id' => $u['id'], 'username' => $u['username'], 'role' => $u['role'], 'official_name' => $u['official_name'], 'qr_code' => $u['qr_code_hash'], 'institution_id' => $u['institution_id']]
                    ]);
                    exit;
                }
            }
            echo json_encode(['status' => 'error', 'message' => 'اسم المستخدم أو كلمة المرور غير صحيحة.']);
        }
        exit;
    }

    // QR LOGIN
    if ($action === 'qr_login') {
        $qr_hash = $input['qr_code_hash'] ?? '';

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT * FROM users WHERE qr_code_hash = ?");
            $stmt->bind_param("s", $qr_hash);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                if ((int)$row['is_approved'] === 0) {
                    echo json_encode(['status' => 'error', 'message' => 'بانتظار موافقة مدير المؤسسة على تفعيل حسابك.']);
                    exit;
                }
                echo json_encode([
                    'status' => 'success',
                    'user' => ['id' => $row['id'], 'username' => $row['username'], 'role' => $row['role'], 'official_name' => $row['official_name'], 'qr_code' => $row['qr_code_hash'], 'institution_id' => $row['institution_id']]
                ]);
                exit;
            }
            echo json_encode(['status' => 'error', 'message' => 'رمز QR غير صالح.']);
        } else {
            $users = read_from_file('users');
            foreach ($users as $u) {
                if ($u['qr_code_hash'] === $qr_hash) {
                    if ((int)$u['is_approved'] === 0) {
                        echo json_encode(['status' => 'error', 'message' => 'بانتظار موافقة مدير المؤسسة على تفعيل حسابك.']);
                        exit;
                    }
                    echo json_encode([
                        'status' => 'success',
                        'user' => ['id' => $u['id'], 'username' => $u['username'], 'role' => $u['role'], 'official_name' => $u['official_name'], 'qr_code' => $u['qr_code_hash'], 'institution_id' => $u['institution_id']]
                    ]);
                    exit;
                }
            }
            echo json_encode(['status' => 'error', 'message' => 'رمز QR غير صالح.']);
        }
        exit;
    }

    // APPROVE TEACHER (INSTITUTION ADMIN ACTION)
    if ($action === 'approve_teacher') {
        $teacher_id = (int)($input['teacher_id'] ?? 0);
        $status = (int)($input['status'] ?? 1); // 1 = approved, 0 = rejected/blocked

        if (!$db_fallback) {
            $stmt = $conn->prepare("UPDATE users SET is_approved = ? WHERE id = ? AND role = 'teacher'");
            $stmt->bind_param("ii", $status, $teacher_id);
            $stmt->execute();
            $stmt->close();
        }
        
        $users = read_from_file('users');
        foreach ($users as &$u) {
            if ((int)$u['id'] === $teacher_id && $u['role'] === 'teacher') {
                $u['is_approved'] = $status;
                break;
            }
        }
        update_file_logs('users', $users);

        echo json_encode(['status' => 'success', 'message' => 'Teacher approval updated successfully']);
        exit;
    }

    // CREATE CLASS
    if ($action === 'create_class') {
        $class_name = $input['class_name'] ?? 'Classroom';
        $teacher_id = (int)($input['teacher_id'] ?? 0);
        $class_code = 'CLS_' . substr(md5($class_name . time()), 0, 6);

        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO classes (class_code, class_name, teacher_id) VALUES (?, ?, ?)");
            $stmt->bind_param("ssi", $class_code, $class_name, $teacher_id);
            $stmt->execute();
            $stmt->close();
        }

        log_to_file('classes', [
            'class_code' => $class_code,
            'class_name' => $class_name,
            'teacher_id' => $teacher_id
        ]);

        echo json_encode(['status' => 'success', 'class_code' => $class_code]);
        exit;
    }

    // SUBMIT ENROLLMENT TO A SPECIFIC CLASS
    if ($action === 'submit_enrollment') {
        $student_id = (int)($input['student_id'] ?? 0);
        $class_code = $input['class_code'] ?? '';
        $class_id = 0;

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT id FROM classes WHERE class_code = ?");
            $stmt->bind_param("s", $class_code);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($row = $res->fetch_assoc()) {
                $class_id = $row['id'];
            }
            $stmt->close();
        } else {
            $classes = read_from_file('classes');
            foreach ($classes as $c) {
                if ($c['class_code'] === $class_code) {
                    $class_id = $c['id'];
                    break;
                }
            }
        }

        if ($class_id === 0) {
            echo json_encode(['status' => 'error', 'message' => 'رمز الفصل غير صحيح أو غير موجود!']);
            exit;
        }

        // Save request
        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO enrollment_requests (student_id, class_id, status) VALUES (?, ?, 'pending')");
            $stmt->bind_param("ii", $student_id, $class_id);
            $stmt->execute();
            $stmt->close();
        }

        log_to_file('enrollment_requests', [
            'student_id' => $student_id,
            'class_id' => $class_id,
            'status' => 'pending'
        ]);

        echo json_encode(['status' => 'success', 'message' => 'تم تقديم طلب الانضمام للفصل الدراسي بنجاح!']);
        exit;
    }

    // APPROVE/REJECT ENROLLMENT
    if ($action === 'approve_enrollment') {
        $request_id = (int)($input['request_id'] ?? 0);
        $status = $input['status'] ?? 'approved'; // 'approved', 'rejected'

        if (!$db_fallback) {
            $stmt = $conn->prepare("UPDATE enrollment_requests SET status = ? WHERE id = ?");
            $stmt->bind_param("si", $status, $request_id);
            $stmt->execute();
            $stmt->close();
        }
        
        $reqs = read_from_file('enrollment_requests');
        foreach ($reqs as &$r) {
            if ((int)$r['id'] === $request_id) {
                $r['status'] = $status;
                break;
            }
        }
        update_file_logs('enrollment_requests', $reqs);

        echo json_encode(['status' => 'success', 'message' => 'Student enrollment status updated']);
        exit;
    }

    // CREATE EXAM LINKED TO CLASS
    if ($action === 'create_exam') {
        $exam_code = $input['exam_code'] ?? '';
        $exam_title = $input['exam_title'] ?? 'General Exam';
        $class_id = isset($input['class_id']) ? (int)$input['class_id'] : null;
        $questions_json = json_encode($input['questions'] ?? []);

        if (empty($exam_code)) {
            $exam_code = 'EXAM_' . substr(md5(time()), 0, 6);
        }

        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO exams (exam_code, exam_title, class_id, questions_json) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE exam_title = ?, class_id = ?, questions_json = ?");
            $stmt->bind_param("ssisiss", $exam_code, $exam_title, $class_id, $questions_json, $exam_title, $class_id, $questions_json);
            $stmt->execute();
            $stmt->close();
        }

        log_to_file('exams', [
            'exam_code' => $exam_code,
            'exam_title' => $exam_title,
            'class_id' => $class_id,
            'questions' => $input['questions'] ?? []
        ]);

        echo json_encode(['status' => 'success', 'exam_code' => $exam_code]);
        exit;
    }

    // LOG HEARTBEAT
    if ($action === 'log_heartbeat') {
        $student_id = (int)($input['student_id'] ?? 1);
        $exam_code = $input['exam_code'] ?? 'DEFAULT';
        $status = $input['status'] ?? 'online';
        $duration = (int)($input['duration_seconds'] ?? 0);

        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO heartbeats (student_id, exam_code, status, duration_seconds) VALUES (?, ?, ?, ?)");
            $stmt->bind_param("issi", $student_id, $exam_code, $status, $duration);
            $stmt->execute();
            $stmt->close();
        }

        log_to_file('heartbeats', [
            'student_id' => $student_id,
            'exam_code' => $exam_code,
            'status' => $status,
            'duration_seconds' => $duration
        ]);

        echo json_encode(['status' => 'success', 'message' => 'Heartbeat state logged']);
        exit;
    }

    // LOG VIOLATION
    if ($action === 'log_violation') {
        $student_id = (int)($input['student_id'] ?? 1);
        $exam_code = $input['exam_code'] ?? 'DEFAULT';
        $violation_type = $input['violation_type'] ?? 'UNKNOWN';
        $details = $input['details'] ?? '';
        $severity = $input['severity'] ?? 'medium';

        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO violations (student_id, exam_code, violation_type, details, severity) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("issss", $student_id, $exam_code, $violation_type, $details, $severity);
            $stmt->execute();
            $stmt->close();
        }

        log_to_file('violations', [
            'student_id' => $student_id,
            'exam_code' => $exam_code,
            'violation_type' => $violation_type,
            'details' => $details,
            'severity' => $severity
        ]);

        echo json_encode(['status' => 'success', 'message' => 'Violation logged']);
        exit;
    }

    // UPDATE SEED
    if ($action === 'update_seed') {
        $student_id = (int)($input['student_id'] ?? 1);
        $exam_code = $input['exam_code'] ?? 'DEFAULT';
        $seed = $input['seed'] ?? '1000';

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT id FROM exam_sessions WHERE student_id = ? AND exam_code = ? AND status = 'active'");
            $stmt->bind_param("is", $student_id, $exam_code);
            $stmt->execute();
            $res = $stmt->get_result();
            if ($res->num_rows > 0) {
                $stmt2 = $conn->prepare("UPDATE exam_sessions SET current_seed = ? WHERE student_id = ? AND exam_code = ? AND status = 'active'");
                $stmt2->bind_param("sis", $seed, $student_id, $exam_code);
                $stmt2->execute();
                $stmt2->close();
            } else {
                $stmt2 = $conn->prepare("INSERT INTO exam_sessions (student_id, exam_code, current_seed, status) VALUES (?, ?, ?, 'active')");
                $stmt2->bind_param("iss", $student_id, $exam_code, $seed);
                $stmt2->execute();
                $stmt2->close();
            }
            $stmt->close();
        }

        log_to_file('sessions', [
            'student_id' => $student_id,
            'exam_code' => $exam_code,
            'seed' => $seed,
            'status' => 'active'
        ]);

        echo json_encode(['status' => 'success', 'message' => 'Active seed updated']);
        exit;
    }

    // FINISH EXAM
    if ($action === 'finish_exam') {
        $student_id = (int)($input['student_id'] ?? 1);
        $exam_code = $input['exam_code'] ?? 'DEFAULT';
        $score = (float)($input['score'] ?? 0.00);
        $integrity_index = (int)($input['integrity_index'] ?? 100);

        if (!$db_fallback) {
            $stmt = $conn->prepare("UPDATE exam_sessions SET score = ?, integrity_index = ?, status = 'completed' WHERE student_id = ? AND exam_code = ?");
            $stmt->bind_param("diis", $score, $integrity_index, $student_id, $exam_code);
            $stmt->execute();
            $stmt->close();
        }

        $sessions = read_from_file('sessions');
        foreach ($sessions as &$s) {
            if ((int)$s['student_id'] === $student_id && $s['exam_code'] === $exam_code) {
                $s['score'] = $score;
                $s['integrity_index'] = $integrity_index;
                $s['status'] = 'completed';
                break;
            }
        }
        update_file_logs('sessions', $sessions);

        echo json_encode(['status' => 'success', 'message' => 'Exam result saved']);
        exit;
    }

    // REGISTER FINGERPRINT
    if ($action === 'register_fingerprint') {
        $student_id = (int)($input['student_id'] ?? 1);
        $user_agent = $input['user_agent'] ?? '';
        $resolution = $input['resolution'] ?? '';
        $canvas_hash = $input['canvas_hash'] ?? '';
        $webgl_vendor = $input['webgl_vendor'] ?? '';
        $webgl_renderer = $input['webgl_renderer'] ?? '';
        $is_headless = isset($input['is_headless']) ? (int)$input['is_headless'] : 0;

        if (!$db_fallback) {
            $stmt = $conn->prepare("INSERT INTO fingerprints (student_id, user_agent, screen_resolution, canvas_hash, webgl_vendor, webgl_renderer, is_headless) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("isssssi", $student_id, $user_agent, $resolution, $canvas_hash, $webgl_vendor, $webgl_renderer, $is_headless);
            $stmt->execute();
            $stmt->close();
        }
        
        log_to_file('fingerprints', [
            'student_id' => $student_id,
            'user_agent' => $user_agent,
            'resolution' => $resolution,
            'canvas_hash' => $canvas_hash,
            'webgl_vendor' => $webgl_vendor,
            'webgl_renderer' => $webgl_renderer,
            'is_headless' => $is_headless
        ]);

        echo json_encode(['status' => 'success', 'message' => 'Fingerprint saved']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    
    // GET INSTITUTIONS
    if ($action === 'get_institutions') {
        $institutions = [];
        if (!$db_fallback) {
            $res = $conn->query("SELECT id, official_name FROM users WHERE role = 'institution'");
            while ($row = $res->fetch_assoc()) {
                $institutions[] = $row;
            }
        } else {
            $users = read_from_file('users');
            foreach ($users as $u) {
                if ($u['role'] === 'institution') {
                    $institutions[] = ['id' => $u['id'], 'official_name' => $u['official_name']];
                }
            }
        }
        echo json_encode(['status' => 'success', 'institutions' => $institutions]);
        exit;
    }

    // GET TEACHERS PENDING APPROVAL (FOR INSTITUTION ADMIN)
    if ($action === 'get_teachers_pending') {
        $inst_id = (int)($_GET['institution_id'] ?? 0);
        $teachers = [];

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT id, username, email, official_name, is_approved FROM users WHERE role = 'teacher' AND institution_id = ?");
            $stmt->bind_param("i", $inst_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $teachers[] = $row;
            }
            $stmt->close();
        } else {
            $users = read_from_file('users');
            foreach ($users as $u) {
                if ($u['role'] === 'teacher' && (int)$u['institution_id'] === $inst_id) {
                    $teachers[] = [
                        'id' => $u['id'],
                        'username' => $u['username'],
                        'email' => $u['email'],
                        'official_name' => $u['official_name'],
                        'is_approved' => $u['is_approved']
                    ];
                }
            }
        }

        echo json_encode(['status' => 'success', 'teachers' => $teachers]);
        exit;
    }

    // GET CLASSES BY TEACHER
    if ($action === 'get_classes') {
        $teacher_id = (int)($_GET['teacher_id'] ?? 0);
        $classes = [];

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT * FROM classes WHERE teacher_id = ?");
            $stmt->bind_param("i", $teacher_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $classes[] = $row;
            }
            $stmt->close();
        } else {
            $cls = read_from_file('classes');
            foreach ($cls as $c) {
                if ((int)$c['teacher_id'] === $teacher_id) {
                    $classes[] = $c;
                }
            }
        }

        echo json_encode(['status' => 'success', 'classes' => $classes]);
        exit;
    }

    // GET ENROLLMENTS QUEUE FOR TEACHER'S CLASSES
    if ($action === 'get_enrollments') {
        $teacher_id = (int)($_GET['teacher_id'] ?? 0);
        $requests = [];

        if (!$db_fallback) {
            $stmt = $conn->prepare("SELECT r.id, r.status, r.requested_at, u.official_name, u.username, c.class_name 
                                    FROM enrollment_requests r 
                                    JOIN users u ON r.student_id = u.id 
                                    JOIN classes c ON r.class_id = c.id 
                                    WHERE c.teacher_id = ?");
            $stmt->bind_param("i", $teacher_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $requests[] = $row;
            }
            $stmt->close();
        } else {
            $reqs = read_from_file('enrollment_requests');
            $users = read_from_file('users');
            $cls = read_from_file('classes');

            foreach ($reqs as $r) {
                // Find class
                $target_class = null;
                foreach ($cls as $c) {
                    if ((int)$c['id'] === (int)$r['class_id'] && (int)$c['teacher_id'] === $teacher_id) {
                        $target_class = $c;
                        break;
                    }
                }

                if ($target_class) {
                    // Find user
                    $student = null;
                    foreach ($users as $u) {
                        if ((int)$u['id'] === (int)$r['student_id']) {
                            $student = $u;
                            break;
                        }
                    }
                    if ($student) {
                        $requests[] = [
                            'id' => $r['id'],
                            'status' => $r['status'],
                            'official_name' => $student['official_name'],
                            'username' => $student['username'],
                            'class_name' => $target_class['class_name']
                        ];
                    }
                }
            }
        }

        echo json_encode(['status' => 'success', 'requests' => $requests]);
        exit;
    }

    // GET STUDENT APPROVED CLASSES & EXAMS
    if ($action === 'get_student_dashboard') {
        $student_id = (int)($_GET['student_id'] ?? 0);
        
        $classes = [];
        $exams = [];

        if (!$db_fallback) {
            // Get student classes (where status is approved)
            $stmt = $conn->prepare("SELECT c.id, c.class_name, c.class_code, u.official_name as teacher_name 
                                    FROM enrollment_requests r 
                                    JOIN classes c ON r.class_id = c.id 
                                    JOIN users u ON c.teacher_id = u.id 
                                    WHERE r.student_id = ? AND r.status = 'approved'");
            $stmt->bind_param("i", $student_id);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $classes[] = $row;
            }
            $stmt->close();

            // Get exams for these approved classes
            if (count($classes) > 0) {
                $class_ids = array_map(function($c) { return $c['id']; }, $classes);
                $ids_placeholder = implode(',', $class_ids);
                $q_res = $conn->query("SELECT exam_code, exam_title, class_id FROM exams WHERE class_id IN ($ids_placeholder)");
                while ($row = $q_res->fetch_assoc()) {
                    $exams[] = $row;
                }
            }
        } else {
            $reqs = read_from_file('enrollment_requests');
            $cls = read_from_file('classes');
            $users = read_from_file('users');
            $ex_list = read_from_file('exams');

            // Filter classes
            $approved_class_ids = [];
            foreach ($reqs as $r) {
                if ((int)$r['student_id'] === $student_id && $r['status'] === 'approved') {
                    $approved_class_ids[] = (int)$r['class_id'];
                }
            }

            foreach ($cls as $c) {
                if (in_array((int)$c['id'], $approved_class_ids)) {
                    // Find teacher name
                    $t_name = 'Teacher';
                    foreach ($users as $u) {
                        if ((int)$u['id'] === (int)$c['teacher_id']) {
                            $t_name = $u['official_name'];
                            break;
                        }
                    }
                    $classes[] = [
                        'id' => $c['id'],
                        'class_name' => $c['class_name'],
                        'class_code' => $c['class_code'],
                        'teacher_name' => $t_name
                    ];
                }
            }

            // Filter exams
            foreach ($ex_list as $ex) {
                if (in_array((int)$ex['class_id'], $approved_class_ids)) {
                    $exams[] = [
                        'exam_code' => $ex['exam_code'],
                        'exam_title' => $ex['exam_title'],
                        'class_id' => $ex['class_id']
                    ];
                }
            }
        }

        echo json_encode([
            'status' => 'success',
            'classes' => $classes,
            'exams' => $exams
        ]);
        exit;
    }

    // GET SYSTEM DATA (TEACHER PORTAL)
    if ($action === 'get_dashboard_data') {
        $violations = [];
        $heartbeats = [];
        $sessions = [];
        
        if (!$db_fallback) {
            $v_res = $conn->query("SELECT v.*, u.official_name FROM violations v JOIN users u ON v.student_id = u.id ORDER BY v.detected_at DESC");
            while ($row = $v_res->fetch_assoc()) { $violations[] = $row; }

            $h_res = $conn->query("SELECT h.*, u.official_name FROM heartbeats h JOIN users u ON h.student_id = u.id ORDER BY h.detected_at DESC");
            while ($row = $h_res->fetch_assoc()) { $heartbeats[] = $row; }

            $s_res = $conn->query("SELECT s.*, u.official_name FROM exam_sessions s JOIN users u ON s.student_id = u.id ORDER BY s.updated_at DESC");
            while ($row = $s_res->fetch_assoc()) { $sessions[] = $row; }
        } else {
            $v_data = read_from_file('violations');
            $h_data = read_from_file('heartbeats');
            $s_data = read_from_file('sessions');
            $users = read_from_file('users');

            $users_map = [];
            foreach ($users as $u) { $users_map[$u['id']] = $u['official_name']; }

            foreach ($v_data as $v) {
                $v['official_name'] = $users_map[$v['student_id']] ?? 'طالب تجريبي';
                $violations[] = $v;
            }
            foreach ($h_data as $h) {
                $h['official_name'] = $users_map[$h['student_id']] ?? 'طالب تجريبي';
                $heartbeats[] = $h;
            }
            foreach ($s_data as $s) {
                $s['official_name'] = $users_map[$s['student_id']] ?? 'طالب تجريبي';
                $sessions[] = $s;
            }
        }

        echo json_encode([
            'status' => 'success',
            'violations' => $violations,
            'heartbeats' => $heartbeats,
            'sessions' => $sessions
        ]);
        exit;
    }
}

echo json_encode(['status' => 'error', 'message' => 'Invalid API Route']);
