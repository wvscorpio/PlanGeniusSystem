<?php
declare(strict_types=1);

/**
 * view_pdf.php?id=<assignmentID>
 * Opens an assignment PDF only for the student who owns it.
 * 1) Uses the local copy in uploads/assignments if it still exists.
 * 2) Otherwise redirects to a short-lived signed link from Supabase Storage.
 */
require_once __DIR__ . '/dbConn.php';
require_once __DIR__ . '/includes/PdfStorage.php';

session_start();

$studentID = (int)($_SESSION['studentID'] ?? 0);
if ($studentID <= 0) {
    header('Location: login.php');
    exit;
}

$assignmentID = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$assignmentID) {
    http_response_code(400);
    exit('Invalid document request.');
}

try {
    $stmt = $conn->prepare('
        SELECT a."pdfFile"
        FROM "Assignment" a
        JOIN "Course" c ON a."courseID" = c."courseID"
        JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
        WHERE a."assignmentID" = :assignmentID AND s."studentID" = :studentID
        LIMIT 1
    ');
    $stmt->execute([':assignmentID' => $assignmentID, ':studentID' => $studentID]);
    $pdfFile = basename(trim((string)$stmt->fetchColumn()));
} catch (PDOException $e) {
    error_log('PlanGenius view_pdf DB error: ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to open the document right now.');
}

if ($pdfFile === '' || !preg_match('/^[A-Za-z0-9_.-]+\.pdf$/', $pdfFile)) {
    http_response_code(404);
    exit('No document is attached to this assessment.');
}

// 1) Local copy (localhost, or a file uploaded since the last Render restart)
$localPath = __DIR__ . '/uploads/assignments/' . $pdfFile;
if (is_file($localPath)) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $pdfFile . '"');
    header('Content-Length: ' . filesize($localPath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($localPath);
    exit;
}

// 2) Supabase Storage copy
$storage = new PdfStorage();
$signedUrl = $storage->signedUrl('assignments/' . $pdfFile, 300);
if ($signedUrl !== null) {
    header('Cache-Control: no-store');
    header('Location: ' . $signedUrl, true, 302);
    exit;
}

http_response_code(404);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Document not available - PlanGenius</title>
  <style>
    body { font-family: system-ui, sans-serif; background:#f8fafc; color:#334155; display:flex; align-items:center; justify-content:center; min-height:100vh; margin:0; }
    .box { background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:28px 32px; max-width:420px; text-align:center; }
    a { color:#4f46e5; font-weight:600; text-decoration:none; }
  </style>
</head>
<body>
  <div class="box">
    <h2>Document not available</h2>
    <p>This PDF could not be found on the server. Please upload the assessment brief again.</p>
    <p><a href="assignments.php">Back to Assignments</a></p>
  </div>
</body>
</html>
