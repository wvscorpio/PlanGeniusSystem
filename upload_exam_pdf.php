<?php
session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);
header('Content-Type: application/json');
include 'dbConn.php';

$studentID = $_SESSION['studentID'] ?? null;
if (!$studentID) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

// Validate file upload
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_FILES['pdf'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'No file provided']);
    exit;
}

$file = $_FILES['pdf'];
$maxFileSize = 10 * 1024 * 1024; // 10MB limit

// Validate file format and size
if ($file['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'error' => 'File upload failed: ' . $file['error']]);
    exit;
}

if ($file['size'] > $maxFileSize) {
    echo json_encode(['success' => false, 'error' => 'File size exceeds 10MB limit']);
    exit;
}

// Check MIME type
$mimeType = mime_content_type($file['tmp_name']);
if ($mimeType !== 'application/pdf') {
    echo json_encode(['success' => false, 'error' => 'Only PDF files are allowed.']);
    exit;
}

// Create uploads directory for exam timetables
$uploadsDir = __DIR__ . '/uploads/exams';
if (!is_dir($uploadsDir)) {
    mkdir($uploadsDir, 0755, true);
}

// --- AUTOMATIC ORPHAN FILE CLEANUP ---
// Delete exam timetable PDFs older than 1 hour that are not linked to any exam record
try {
    $dbPdfsStmt = $conn->query('SELECT DISTINCT "pdfFile" FROM "Exam" WHERE "pdfFile" IS NOT NULL AND "pdfFile" != \'\'');
    $activePdfsSet = array_flip(array_map('basename', $dbPdfsStmt->fetchAll(PDO::FETCH_COLUMN)));

    foreach (glob($uploadsDir . '/*.pdf') ?: [] as $diskFile) {
        if (!isset($activePdfsSet[basename($diskFile)]) && filemtime($diskFile) < time() - 3600) {
            @unlink($diskFile);
        }
    }
} catch (Exception $e) {
    // Continue if cleanup fails
}

// Generate unique filename
$filename = 'exam_timetable_' . time() . '_' . uniqid() . '.pdf';
$filePath = $uploadsDir . '/' . $filename;

// Move uploaded file
if (!move_uploaded_file($file['tmp_name'], $filePath)) {
    echo json_encode(['success' => false, 'error' => 'Failed to save file']);
    exit;
}

// Run Python extraction
$pythonPath = 'python'; // or 'python3' depending on system
$command = escapeshellcmd($pythonPath) . " " . escapeshellarg(__DIR__ . '/processor/exam_processor.py') . " --extract-exam " . escapeshellarg($filePath);
$output = shell_exec($command . ' 2>&1');

if ($output === null) {
    unlink($filePath);
    echo json_encode([
        'success' => false,
        'error' => 'PDF extraction service unavailable. Please enter exam details manually.',
        'filePath' => $filename
    ]);
    exit;
}

$extractedData = json_decode($output, true);

if (!$extractedData || !isset($extractedData['success'])) {
    unlink($filePath);
    echo json_encode([
        'success' => false,
        'error' => $extractedData['error'] ?? 'Failed to extract PDF content.',
        'raw_output' => $output // Optional debug info
    ]);
    exit;
}

if (!$extractedData['success']) {
    unlink($filePath);
    echo json_encode([
        'success' => false,
        'error' => $extractedData['error']
    ]);
    exit;
}

// Return success with extracted data and filename
echo json_encode([
    'success' => true,
    'extractedData' => $extractedData['data'] ?? $extractedData['exams'] ?? $extractedData,
    'filePath' => $filename
]);