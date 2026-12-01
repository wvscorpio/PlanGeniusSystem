<?php
include 'dbConn.php';
session_start();
date_default_timezone_set('Asia/Kuala_Lumpur');
require_once __DIR__ . '/schedule_Manager.php';
require_once __DIR__ . '/includes/PdfStorage.php';
$errors = [];
$message = '';

$studentID = trim($_SESSION['studentID'] ?? '');

// Ensure student is logged in
if ($studentID === '') {
    header('Location: login.php');
    exit;
}

function calculatePriority($targetDate) {
    $today = new DateTime('today');
    $target = new DateTime($targetDate);
    
    // Past due assignments require urgent attention, set to High priority
    if ($target < $today) {
        return 'High';
    }
    
    $daysRemaining = $today->diff($target)->days;
    
    if ($daysRemaining <= 3) { 
        return 'High'; 
    } elseif ($daysRemaining <= 7) { 
        return 'Medium'; 
    } else { 
        return 'Low'; 
    }
}

// Helper to save or replace subtasks for an assignment
function parseAndSaveSubtasks($conn, $assignmentID, $subTasksInput) {
    // Clear existing subtasks
    $delStmt = $conn->prepare('DELETE FROM "SubTask" WHERE "assignmentID" = :assignmentID');
    $delStmt->execute([':assignmentID' => $assignmentID]);

    $rawList = [];
    if (is_array($subTasksInput)) {
        $rawList = $subTasksInput;
    } else if (is_string($subTasksInput)) {
        $decoded = json_decode($subTasksInput, true);
        if (is_array($decoded)) {
            $rawList = $decoded;
        } else {
            $rawList = array_filter(array_map('trim', explode("\n", $subTasksInput)));
        }
    }

    $insertStmt = $conn->prepare('
        INSERT INTO "SubTask" ("assignmentID", "subTaskDescription", "isCompleted", "orderNo")
        VALUES (:assignmentID, :subTaskDescription, :isCompleted, :orderNo)
    ');

    $orderNo = 1;
    foreach ($rawList as $item) {
        $desc = '';
        $isCompleted = false;

        if (is_array($item)) {
            $desc = $item['subTaskDescription']
                 ?? $item['text']
                 ?? $item['description']
                 ?? $item['title']
                 ?? $item['step']
                 ?? $item['task']
                 ?? '';
            $isCompleted = !empty($item['isCompleted']) || !empty($item['checked']);
        } else if (is_string($item)) {
            $itemStr = trim($item);
            if ($itemStr === '') continue;

            if (preg_match('/^\[(x|X)\]\s*(.*)/', $itemStr, $matches)) {
                $isCompleted = true;
                $desc = $matches[2];
            } elseif (preg_match('/^\[\s*\]\s*(.*)/', $itemStr, $matches)) {
                $isCompleted = false;
                $desc = $matches[1];
            } else {
                $isCompleted = false;
                $desc = $itemStr;
            }
        }

        // Safely strip leading bullets without risking NULL on UTF-8 characters
        $cleaned = preg_replace('/^[\-\*•\>]\s*/u', '', trim((string)$desc));
        $desc = ($cleaned !== null) ? trim($cleaned) : trim((string)$desc);
        if ($desc === '') continue;

        $insertStmt->bindValue(':assignmentID', (int)$assignmentID, PDO::PARAM_INT);
        $insertStmt->bindValue(':subTaskDescription', $desc, PDO::PARAM_STR);
        $insertStmt->bindValue(':isCompleted', (bool)$isCompleted, PDO::PARAM_BOOL);
        $insertStmt->bindValue(':orderNo', $orderNo++, PDO::PARAM_INT);
        $insertStmt->execute();
    }
}

// Handle JSON requests (AJAX API Actions)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && strpos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === 0) {
    header('Content-Type: application/json');
    $input = json_decode(file_get_contents('php://input'), true);

    if (!is_array($input)) {
        echo json_encode(['success' => false, 'error' => 'Invalid JSON payload']);
        exit;
    }

    $action = trim($input['action'] ?? '');

    // ACTION: ADD ASSIGNMENT
    if ($action === 'addAssignment') {
        $assignmentTitle = trim($input['assignmentTitle'] ?? '');
        $courseID = intval($input['courseID'] ?? 0);
        $dueDate = trim($input['dueDate'] ?? '');
        $dueTime = trim($input['dueTime'] ?? '');
        $taskStatus = trim($input['taskStatus'] ?? 'Not Started');
        $assignmentType = trim($input['assignmentType'] ?? 'Assignment');
        $subTasks = $input['subTasks'] ?? '';
        $pdfFile = trim($input['pdfFile'] ?? '');
        $pdfHash = null;

        $filePath = ($pdfFile !== '') ? __DIR__ . '/uploads/assignments/' . basename($pdfFile) : null;

        // A PDF brief without a deadline: use today's date (Malaysian time) so it can still be saved.
        // The page then opens the edit form so the student can set the real due date.
        $dueDateMissing = false;
        if ($dueDate === '' && $pdfFile !== '') {
            $dueDate = (new DateTime('today', new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d');
            $dueDateMissing = true;
        }

        // Cleanup helper to delete orphaned PDF on validation failure
        $cleanupPdf = function() use ($filePath) {
            if ($filePath && file_exists($filePath)) {
                @unlink($filePath);
            }
        };

        if ($assignmentTitle === '' || !$courseID || $dueDate === '') {
            $cleanupPdf();
            echo json_encode(['success' => false, 'error' => 'Title, course, and due date are required.']);
            exit;
        }

        // --- DUE DATE VALIDATION ---
        try {
            $currentDate = new DateTime('today');
            $assignmentDate = new DateTime($dueDate);
            if ($assignmentDate < $currentDate) {
                $cleanupPdf();
                echo json_encode(['success' => false, 'error' => 'The assignment due date (' . $dueDate . ') has already passed. Please upload an upcoming assessment.']);
                exit;
            }
        } catch (Exception $e) {
            $cleanupPdf();
            echo json_encode(['success' => false, 'error' => 'Invalid due date format detected.']);
            exit;
        }

        try {
            $courseCheck = $conn->prepare('
                SELECT 1 FROM "Course" c 
                JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID" 
                WHERE c."courseID" = :courseID AND s."studentID" = :studentID
            ');
            $courseCheck->execute([':courseID' => $courseID, ':studentID' => $studentID]);
            if (!$courseCheck->fetch()) {
                $cleanupPdf();
                echo json_encode(['success' => false, 'error' => 'Selected course was not found or is unauthorized.']);
                exit;
            }

            if ($pdfFile !== '' && $filePath && file_exists($filePath)) {
                $pdfHash = hash_file('sha256', $filePath);
                
                $hashCheck = $conn->prepare('
                    SELECT 1 FROM "Assignment" a
                    JOIN "Course" c ON a."courseID" = c."courseID"
                    JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
                    WHERE s."studentID" = :studentID AND a."pdfHash" = :pdfHash
                    LIMIT 1
                ');
                $hashCheck->execute([':studentID' => $studentID, ':pdfHash' => $pdfHash]);
                if ($hashCheck->fetch()) {
                    $cleanupPdf();
                    echo json_encode(['success' => false, 'error' => 'This exact assessment PDF has already been uploaded.']);
                    exit;
                }
            }

            // DUPLICATE RECORD VALIDATION
            $dupCheck = $conn->prepare('
                SELECT 1 FROM "Assignment" a
                JOIN "Course" c ON a."courseID" = c."courseID"
                JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
                WHERE s."studentID" = :studentID
                  AND a."courseID" = :courseID
                  AND LOWER(a."assignmentTitle") = LOWER(:assignmentTitle)
                  AND LOWER(a."assignmentType") = LOWER(:assignmentType)
                LIMIT 1
            ');
            $dupCheck->execute([
                ':studentID' => $studentID,
                ':courseID' => $courseID,
                ':assignmentTitle' => $assignmentTitle,
                ':assignmentType' => $assignmentType
            ]);
            
            if ($dupCheck->fetch()) {
                $cleanupPdf();
                echo json_encode(['success' => false, 'error' => 'Duplicate detected: An assessment with this title and type already exists for this course.']);
                exit;
            }

            $conn->beginTransaction(); // <-- ADD THIS

            $priorityLevel = calculatePriority($dueDate);

            // Use empty string '' when no PDF is uploaded so NOT NULL on "pdfFile" does not fail
            // (empty('') still evaluates to true in PHP, so the PDF icon remains hidden)
            $dbPdfFile = ($pdfFile === '') ? '' : basename($pdfFile);

            $stmt = $conn->prepare('
                INSERT INTO "Assignment" (
                    "courseID", "assignmentTitle", "dueDate", "dueTime", "taskStatus", 
                    "priorityLevel", "pdfFile", "pdfHash", "assignmentType", "studentID"
                )
                VALUES (
                    :courseID, :assignmentTitle, :dueDate, :dueTime, :taskStatus, 
                    :priorityLevel, :pdfFile, :pdfHash, :assignmentType, :studentID
                )
                RETURNING "assignmentID"
            ');

            $stmt->execute([
                ':courseID'        => $courseID,
                ':assignmentTitle' => $assignmentTitle,
                ':dueDate'         => $dueDate,
                ':dueTime'         => $dueTime !== '' ? $dueTime : null,
                ':taskStatus'      => $taskStatus,
                ':priorityLevel'   => $priorityLevel,
                ':pdfFile'         => $dbPdfFile,
                ':pdfHash'         => $pdfHash,
                ':assignmentType'  => $assignmentType,
                ':studentID'       => $studentID
            ]);

            $newAssignmentID = $stmt->fetchColumn();

            // Save Subtasks into SubTask table
            parseAndSaveSubtasks($conn, $newAssignmentID, $subTasks);

            $conn->commit(); // <-- ADD THIS

            // Keep a permanent copy in Supabase Storage (Render's disk is wiped on restart)
            if ($dbPdfFile !== '' && $filePath && is_file($filePath)) {
                $pdfStorage = new PdfStorage();
                if ($pdfStorage->isEnabled() && !$pdfStorage->upload($filePath, 'assignments/' . $dbPdfFile)) {
                    error_log('PlanGenius: could not copy ' . $dbPdfFile . ' to Supabase Storage');
                }
            }

            // Generate schedule + notifications for this assignment
            try {
                $scheduleManager = new ScheduleManager($conn);
                $semStmt = $conn->prepare('SELECT s."startDate", s."endDate" FROM "Course" c JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID" WHERE c."courseID" = :courseID AND s."studentID" = :studentID LIMIT 1');
                $semStmt->execute([':courseID' => $courseID, ':studentID' => $studentID]);
                $sem = $semStmt->fetch(PDO::FETCH_ASSOC);
                $semStart = $sem['startDate'] ?? date('Y-m-d');
                $semEnd = $sem['endDate'] ?? date('Y-m-d');

                $subStmt = $conn->prepare('SELECT "subTaskID", "subTaskDescription", "isCompleted" FROM "SubTask" WHERE "assignmentID" = :assignmentID ORDER BY "orderNo" ASC');
                $subStmt->execute([':assignmentID' => $newAssignmentID]);
                $subtasks = [];
                foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $st) {
                    $subtasks[] = [
                        'subTaskID' => $st['subTaskID'],
                        'subTaskDescription' => $st['subTaskDescription'],
                        'isCompleted' => ($st['isCompleted'] === true || $st['isCompleted'] === 't' || $st['isCompleted'] == 1)
                    ];
                }

                $scheduleManager->syncAssignmentSchedule(
                    $studentID, 
                    $newAssignmentID, 
                    $dueDate, 
                    $subtasks, 
                    $semStart, 
                    $semEnd, 
                    $assignmentType
                );
            } catch (Exception $e) {
                // continue silently
            }

            echo json_encode(['success' => true, 'assignmentID' => (int)$newAssignmentID, 'dueDateMissing' => $dueDateMissing]);
            exit;
        } catch (PDOException $e) {
            if ($conn->inTransaction()) { // <-- ADD THESE 3 LINES
                $conn->rollBack();
            }
            $cleanupPdf();
            echo json_encode([
                'success' => false,
                'error' => 'Database error: ' . $e->getMessage()
            ]);
            exit;
        }
    }

    // ACTION: UPDATE ASSIGNMENT
    if ($action === 'updateAssignment') {
        $assignmentID = intval($input['assignmentID'] ?? 0);
        $assignmentTitle = trim($input['assignmentTitle'] ?? '');
        $dueDate = trim($input['dueDate'] ?? '');
        $dueTime = trim($input['dueTime'] ?? '');
        $taskStatus = trim($input['taskStatus'] ?? 'Not Started');
        $assignmentType = trim($input['assignmentType'] ?? 'Assignment');
        $subTasks = $input['subTasks'] ?? '';

        if (!$assignmentID || $assignmentTitle === '' || $dueDate === '') {
            echo json_encode(['success' => false, 'error' => 'Title and due date are required']);
            exit;
        }

        try {
            $check = $conn->prepare('
                SELECT 1 FROM "Assignment" a
                JOIN "Course" c ON a."courseID" = c."courseID"
                JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
                WHERE a."assignmentID" = :assignmentID AND s."studentID" = :studentID
            ');
            $check->execute([':assignmentID' => $assignmentID, ':studentID' => $studentID]);
            if (!$check->fetch()) {
                echo json_encode(['success' => false, 'error' => 'Assignment not found or unauthorized']);
                exit;
            }

            $priorityLevel = calculatePriority($dueDate);

            $stmt = $conn->prepare('
                UPDATE "Assignment" 
                SET "assignmentTitle" = :assignmentTitle, "dueDate" = :dueDate, "dueTime" = :dueTime, "taskStatus" = :taskStatus, "priorityLevel" = :priorityLevel, "assignmentType" = :assignmentType
                WHERE "assignmentID" = :assignmentID
            ');
            $stmt->execute([
                ':assignmentTitle' => $assignmentTitle,
                ':dueDate' => $dueDate,
                ':dueTime' => $dueTime !== '' ? $dueTime : null,
                ':taskStatus' => $taskStatus,
                ':priorityLevel' => $priorityLevel,
                ':assignmentType' => $assignmentType,
                ':assignmentID' => $assignmentID
            ]);

            // Save Subtasks into SubTask table
            parseAndSaveSubtasks($conn, $assignmentID, $subTasks);

            // Re-sync schedule + notifications
            try {
                $scheduleManager = new ScheduleManager($conn);
                $semStmt = $conn->prepare('SELECT s."startDate", s."endDate" FROM "Course" c JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID" WHERE c."courseID" = (SELECT "courseID" FROM "Assignment" WHERE "assignmentID" = :assignmentID) AND s."studentID" = :studentID LIMIT 1');
                $semStmt->execute([':assignmentID' => $assignmentID, ':studentID' => $studentID]);
                $sem = $semStmt->fetch(PDO::FETCH_ASSOC);
                $semStart = $sem['startDate'] ?? date('Y-m-d');
                $semEnd = $sem['endDate'] ?? date('Y-m-d');

                $subStmt = $conn->prepare('SELECT "subTaskID", "subTaskDescription", "isCompleted" FROM "SubTask" WHERE "assignmentID" = :assignmentID ORDER BY "orderNo" ASC');
                $subStmt->execute([':assignmentID' => $assignmentID]);
                $subtasks = [];
                foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $st) {
                    $subtasks[] = [
                        'subTaskID' => $st['subTaskID'],
                        'subTaskDescription' => $st['subTaskDescription'],
                        'isCompleted' => ($st['isCompleted'] === true || $st['isCompleted'] === 't' || $st['isCompleted'] == 1)
                    ];
                }

                if ($taskStatus === 'Completed') {
                    $delS = $conn->prepare('DELETE FROM "Schedule" WHERE "referenceID" = :ref AND "referenceType" = \'Assignment\'');
                    $delS->execute([':ref' => $assignmentID]);
                } else {
                    $scheduleManager->syncAssignmentSchedule($studentID, $assignmentID, $dueDate, $subtasks, $semStart, $semEnd);
                }
            } catch (Exception $e) {
                // ignore
            }

            echo json_encode(['success' => true]);
            exit;
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Failed to update assignment']);
            exit;
        }
    }

    // ACTION: UPDATE SUBTASK PROGRESS & TASK STATUS
    if ($action === 'updateSubtaskProgress') {
        $assignmentID = intval($input['assignmentID'] ?? 0);
        $subTasks = $input['subTasks'] ?? [];
        $taskStatus = trim($input['taskStatus'] ?? 'Not Started');

        try {
            $check = $conn->prepare('
                SELECT 1 FROM "Assignment" a
                JOIN "Course" c ON a."courseID" = c."courseID"
                JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
                WHERE a."assignmentID" = :assignmentID AND s."studentID" = :studentID
            ');
            $check->execute([':assignmentID' => $assignmentID, ':studentID' => $studentID]);
            if (!$check->fetch()) {
                echo json_encode(['success' => false, 'error' => 'Unauthorized']);
                exit;
            }

            $stmt = $conn->prepare('UPDATE "Assignment" SET "taskStatus" = :taskStatus WHERE "assignmentID" = :assignmentID');
            $stmt->execute([':taskStatus' => $taskStatus, ':assignmentID' => $assignmentID]);

            // Update subtasks
            parseAndSaveSubtasks($conn, $assignmentID, $subTasks);

            // Re-sync schedule for this assignment
            try {
                $scheduleManager = new ScheduleManager($conn);
                $aStmt = $conn->prepare('SELECT "dueDate", "courseID" FROM "Assignment" WHERE "assignmentID" = :assignmentID');
                $aStmt->execute([':assignmentID' => $assignmentID]);
                $aRow = $aStmt->fetch(PDO::FETCH_ASSOC);
                if ($aRow) {
                    $dueDate = $aRow['dueDate'];
                    $courseID = $aRow['courseID'];
                    $semStmt = $conn->prepare('SELECT s."startDate", s."endDate" FROM "Course" c JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID" WHERE c."courseID" = :courseID AND s."studentID" = :studentID LIMIT 1');
                    $semStmt->execute([':courseID' => $courseID, ':studentID' => $studentID]);
                    $sem = $semStmt->fetch(PDO::FETCH_ASSOC);
                    $semStart = $sem['startDate'] ?? date('Y-m-d');
                    $semEnd = $sem['endDate'] ?? date('Y-m-d');

                    $subStmt = $conn->prepare('SELECT "subTaskID", "subTaskDescription", "isCompleted" FROM "SubTask" WHERE "assignmentID" = :assignmentID ORDER BY "orderNo" ASC');
                    $subStmt->execute([':assignmentID' => $assignmentID]);
                    $subtasks = [];
                    foreach ($subStmt->fetchAll(PDO::FETCH_ASSOC) as $st) {
                        $subtasks[] = [
                            'subTaskID' => $st['subTaskID'],
                            'subTaskDescription' => $st['subTaskDescription'],
                            'isCompleted' => ($st['isCompleted'] === true || $st['isCompleted'] === 't' || $st['isCompleted'] == 1)
                        ];
                    }

                    if ($taskStatus === 'Completed') {
                        $delS = $conn->prepare('DELETE FROM "Schedule" WHERE "referenceID" = :ref AND "referenceType" = \'Assignment\'');
                        $delS->execute([':ref' => $assignmentID]);
                    } else {
                        $scheduleManager->syncAssignmentSchedule($studentID, $assignmentID, $dueDate, $subtasks, $semStart, $semEnd);
                    }
                }
            } catch (Exception $e) {
                // ignore
            }

            echo json_encode(['success' => true]);
            exit;
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Failed to save progress']);
            exit;
        }
    }

    // ACTION: DELETE ASSIGNMENT
    if ($action === 'deleteAssignment') {
        $assignmentID = intval($input['assignmentID'] ?? 0);
        try {
            $check = $conn->prepare('
                SELECT a."pdfFile" FROM "Assignment" a
                JOIN "Course" c ON a."courseID" = c."courseID"
                JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
                WHERE a."assignmentID" = :assignmentID AND s."studentID" = :studentID
            ');
            $check->execute([':assignmentID' => $assignmentID, ':studentID' => $studentID]);
            $assignmentRow = $check->fetch(PDO::FETCH_ASSOC);
            if (!$assignmentRow) {
                echo json_encode(['success' => false, 'error' => 'Assignment not found or unauthorized']);
                exit;
            }

            $delAssignment = $conn->prepare('DELETE FROM "Assignment" WHERE "assignmentID" = :assignmentID');
            $delAssignment->execute([':assignmentID' => $assignmentID]);

            // Remove the attached PDF (local copy and Supabase Storage copy)
            $deletedPdf = basename(trim((string)($assignmentRow['pdfFile'] ?? '')));
            if ($deletedPdf !== '') {
                $localPdf = __DIR__ . '/uploads/assignments/' . $deletedPdf;
                if (is_file($localPdf)) {
                    @unlink($localPdf);
                }
                (new PdfStorage())->delete('assignments/' . $deletedPdf);
            }
            
            try {
                $delS = $conn->prepare('DELETE FROM "Schedule" WHERE "referenceID" = :ref AND "referenceType" = \'Assignment\'');
                $delS->execute([':ref' => $assignmentID]);
                $delN = $conn->prepare('DELETE FROM "Notification" WHERE "studentID" = :studentID AND "notificationMessage" LIKE :pat');
                $delN->execute([':studentID' => $studentID, ':pat' => '%Assignment%']);
            } catch (Exception $e) {
                // ignore
            }
            
            echo json_encode(['success' => true]);
            exit;
        } catch (PDOException $e) {
            echo json_encode(['success' => false, 'error' => 'Failed to delete assignment']);
            exit;
        }
    }
}

// Fetch Courses
$courses = [];
try {
    $stmt = $conn->prepare('
        SELECT DISTINCT c."courseID", c."courseCode", c."courseName", s."semesterName"
        FROM "Course" c
        JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
        WHERE s."studentID" = :studentID
          AND CURRENT_DATE >= s."startDate" 
          AND CURRENT_DATE <= s."endDate"
        ORDER BY c."courseCode"
    ');
    $stmt->execute([':studentID' => $studentID]);
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $errors[] = 'Failed to fetch courses.';
}

// Fetch Assignments and Categorize
$assignments = [];
$activeGrouped = [];
$completedGrouped = [];

try {
    $stmt = $conn->prepare('
        SELECT a.*, c."courseCode", c."courseName"
        FROM "Assignment" a
        JOIN "Course" c ON a."courseID" = c."courseID"
        JOIN "SemesterPlan" s ON c."semesterID" = s."semesterID"
        WHERE s."studentID" = :studentID
        AND CURRENT_DATE >= s."startDate" 
        AND CURRENT_DATE <= s."endDate"
        ORDER BY c."courseCode", a."dueDate" ASC
    ');
    $stmt->execute([':studentID' => $studentID]);
    $assignments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch Subtasks for all assignments
    $assignmentIDs = array_column($assignments, 'assignmentID');
    $subtasksMap = [];

    if (!empty($assignmentIDs)) {
        $inClause = implode(',', array_fill(0, count($assignmentIDs), '?'));
        $subStmt = $conn->prepare("
            SELECT \"subTaskID\", \"assignmentID\", \"subTaskDescription\", \"isCompleted\", \"orderNo\"
            FROM \"SubTask\"
            WHERE \"assignmentID\" IN ($inClause)
            ORDER BY \"orderNo\" ASC
        ");
        $subStmt->execute($assignmentIDs);
        $allSubtasks = $subStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allSubtasks as $st) {
            $st['isCompleted'] = ($st['isCompleted'] === true || $st['isCompleted'] === 't' || $st['isCompleted'] == 1);
            $subtasksMap[$st['assignmentID']][] = $st;
        }
    }

    $today = new DateTime('today');
    
    foreach ($assignments as &$a) {
        $a['subTasks'] = $subtasksMap[$a['assignmentID']] ?? [];

        $dueDateObj = new DateTime($a['dueDate']);
        
        // Dynamic status calculation
        $calculatedStatus = $a['taskStatus'];
        if ($a['taskStatus'] !== 'Completed' && $dueDateObj < $today) {
            $calculatedStatus = 'Past Due';
        }

        // Dynamic priority calculation based on current date
        $calculatedPriority = calculatePriority($a['dueDate']);

        // Persist priority or status updates to database if they changed over time
        if ($a['priorityLevel'] !== $calculatedPriority || $a['taskStatus'] !== $calculatedStatus) {
            $a['priorityLevel'] = $calculatedPriority;
            $a['taskStatus'] = $calculatedStatus;

            $updStmt = $conn->prepare('
                UPDATE "Assignment" 
                SET "priorityLevel" = :priorityLevel, "taskStatus" = :taskStatus 
                WHERE "assignmentID" = :assignmentID
            ');
            $updStmt->execute([
                ':priorityLevel' => $calculatedPriority,
                ':taskStatus'    => $calculatedStatus,
                ':assignmentID'  => $a['assignmentID']
            ]);
        }

        $courseHeader = $a['courseCode'] . ' - ' . $a['courseName'];
        
        if ($a['taskStatus'] === 'Completed') {
            if (!isset($completedGrouped[$courseHeader])) $completedGrouped[$courseHeader] = [];
            $completedGrouped[$courseHeader][] = $a;
        } else {
            if (!isset($activeGrouped[$courseHeader])) $activeGrouped[$courseHeader] = [];
            $activeGrouped[$courseHeader][] = $a;
        }
    }
    unset($a);
} catch (PDOException $e) {
    $errors[] = 'Failed to fetch assignments.';
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Assignments - PlanGenius</title>
    <link rel="stylesheet" href="css/style.css">
    <script src="https://unpkg.com/@phosphor-icons/web"></script>
    <script src="js/focus-item.js"></script>
    <style>
        /* Enhanced Smart PDF Upload Modal Styles */
        #addAssignmentModal {
            max-width: 520px;
            border-radius: 16px;
        }

        .smart-modal-header {
            padding: 20px 24px 16px;
            background: linear-gradient(180deg, #f8fafc 0%, #ffffff 100%);
            border-bottom: 1px solid #e2e8f0;
        }

        .smart-modal-title-group {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .smart-modal-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: #eef2ff;
            color: #4f46e5;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .smart-modal-subtitle {
            font-size: 12.5px;
            color: #64748b;
            margin-top: 2px;
        }

        .smart-step-block {
            margin-bottom: 20px;
            transition: opacity 0.25s ease;
        }

        .smart-step-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 10px;
        }

        .smart-step-label {
            display: flex;
            align-items: center;
            gap: 9px;
            font-size: 13.5px;
            font-weight: 700;
            color: #0f172a;
        }

        .step-num-badge {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            background: #4f46e5;
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: background-color 0.2s ease, color 0.2s ease;
        }

        .step-num-badge.muted {
            background: #e2e8f0;
            color: #64748b;
        }

        .step-status-pill {
            font-size: 11px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 999px;
            background: #f1f5f9;
            color: #64748b;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }

        .step-status-pill.ready {
            background: #dcfce7;
            color: #15803d;
        }

        .step-status-pill.active-pill {
            background: #eef2ff;
            color: #4f46e5;
        }

        #pdfCourseSelect {
            height: 44px;
            border-radius: 10px;
            border: 1.5px solid #cbd5e1;
            font-weight: 500;
            background-color: #ffffff;
        }

        #pdfCourseSelect:focus {
            border-color: #4f46e5;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.12);
        }

        .enhanced-drop-zone {
            border: 2px dashed #c7d2fe;
            border-radius: 14px;
            padding: 32px 20px;
            text-align: center;
            cursor: pointer;
            background: linear-gradient(180deg, #fafbff 0%, #f5f7ff 100%);
            transition: all 0.2s ease;
        }

        .enhanced-drop-zone:hover,
        .enhanced-drop-zone.dragover {
            border-color: #4f46e5;
            background: #eef2ff;
            transform: translateY(-1px);
        }

        .disabled-section .enhanced-drop-zone {
            border-color: #e2e8f0;
            background: #f8fafc;
        }

        .drop-icon-circle {
            width: 54px;
            height: 54px;
            margin: 0 auto 14px;
            border-radius: 50%;
            background: #e0e7ff;
            color: #4f46e5;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 26px;
            transition: transform 0.2s ease;
        }

        .disabled-section .drop-icon-circle {
            background: #e2e8f0;
            color: #94a3b8;
        }

        .enhanced-drop-zone:hover .drop-icon-circle {
            transform: scale(1.06);
        }

        .drop-title-main {
            font-size: 15px;
            font-weight: 700;
            color: #1e293b;
            margin-bottom: 4px;
        }

        .drop-subtitle-main {
            font-size: 13px;
            color: #64748b;
            margin-bottom: 16px;
        }

        .drop-browse-link {
            color: #4f46e5;
            font-weight: 600;
            text-decoration: underline;
            text-underline-offset: 2px;
        }

        .drop-capability-pills {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .cap-pill {
            font-size: 11px;
            font-weight: 600;
            padding: 3px 9px;
            border-radius: 6px;
            background: #ffffff;
            color: #475569;
            border: 1px solid #e2e8f0;
        }

        /* File Processing Card */
        .file-preview-bar {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 10px 14px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 10px;
            margin-bottom: 14px;
        }

        .file-preview-bar i {
            font-size: 22px;
            color: #dc2626;
            flex-shrink: 0;
        }

        .file-preview-meta {
            min-width: 0;
            flex: 1;
        }

        .file-preview-name {
            font-size: 13px;
            font-weight: 600;
            color: #0f172a;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .file-preview-size {
            font-size: 11.5px;
            color: #64748b;
        }

        /* Inline Error Recovery Card */
        .upload-error-card {
            margin-top: 14px;
            padding: 14px 16px;
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-left: 4px solid #dc2626;
            border-radius: 10px;
            display: none;
        }

        .upload-error-title {
            font-size: 13.5px;
            font-weight: 700;
            color: #991b1b;
            display: flex;
            align-items: center;
            gap: 6px;
            margin-bottom: 4px;
        }

        .upload-error-msg {
            font-size: 12.5px;
            color: #7f1d1d;
            line-height: 1.45;
            margin-bottom: 10px;
        }

        .modal-mode-footer {
            margin-top: 18px;
            padding-top: 14px;
            border-top: 1px solid #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12.5px;
            color: #64748b;
        }

        .mode-switch-link {
            background: none;
            border: none;
            color: #4f46e5;
            font-weight: 600;
            font-size: 12.5px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 0;
        }

        .mode-switch-link:hover {
            text-decoration: underline;
        }

        @keyframes spin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        .animate-spin {
            display: inline-block;
            animation: spin 1s linear infinite;
        }
    </style>
</head>
<body>
    <?php 
    $current_page = 'assignments';
    include 'includes/sidebar.php'; 
    ?>

    <main class="main-content">
        <?php include 'includes/header.php'; ?>

        <?php
            // Calculate Summary Metrics for Top KPI Bar
            $kpiPastDue = 0;
            $kpiDueSoon = 0;
            $kpiOngoing = 0;
            $kpiCompleted = 0;
            $todayDt = new DateTime('today');

            foreach ($assignments as $item) {
                if ($item['taskStatus'] === 'Completed') {
                    $kpiCompleted++;
                } else {
                    if ($item['taskStatus'] === 'Past Due') $kpiPastDue++;
                    if ($item['taskStatus'] === 'Ongoing') $kpiOngoing++;
                    $dObj = new DateTime($item['dueDate']);
                    if ($dObj >= $todayDt && $todayDt->diff($dObj)->days <= 7) {
                        $kpiDueSoon++;
                    }
                }
            }
        ?>

        <div class="dashboard-container">
            <div class="page-header flex-between">
                <div>
                    <h1 class="page-title">Assignments Management</h1>
                    <p class="page-subtitle">Manage your coursework and track progress</p>
                </div>
                <button class="btn btn-primary" onclick="openAddAssessmentModal()">
                    <i class="ph ph-plus"></i> Add Assignment
                </button>
            </div>

            <?php if (count($assignments) > 0): ?>
            <!-- TOP URGENCY SUMMARY CARDS -->
            <div class="summary-grid">
                <div class="summary-card urgent" onclick="triggerFilterByName('Past Due')">
                    <div class="summary-icon"><i class="ph-fill ph-warning-circle"></i></div>
                    <div>
                        <div class="summary-value"><?= $kpiPastDue ?></div>
                        <div class="summary-label">Past Due</div>
                    </div>
                </div>
                <div class="summary-card soon" onclick="triggerFilterByName('High Priority')">
                    <div class="summary-icon"><i class="ph-fill ph-clock-countdown"></i></div>
                    <div>
                        <div class="summary-value"><?= $kpiDueSoon ?></div>
                        <div class="summary-label">Due Within 7 Days</div>
                    </div>
                </div>
                <div class="summary-card ongoing" onclick="triggerFilterByName('Ongoing')">
                    <div class="summary-icon"><i class="ph-fill ph-spinner-gap"></i></div>
                    <div>
                        <div class="summary-value"><?= $kpiOngoing ?></div>
                        <div class="summary-label">In Progress</div>
                    </div>
                </div>
                <div class="summary-card done" onclick="triggerFilterByName('Completed')">
                    <div class="summary-icon"><i class="ph-fill ph-check-circle"></i></div>
                    <div>
                        <div class="summary-value"><?= $kpiCompleted ?></div>
                        <div class="summary-label">Completed</div>
                    </div>
                </div>
            </div>

            <!-- ORGANIZED SEARCH & GROUPED FILTERS -->
            <div class="filter-toolbar-card">
                <div class="search-row">
                    <div class="search-input-wrap">
                        <i class="ph ph-magnifying-glass"></i>
                        <input type="text" id="searchInput" class="form-control" placeholder="Search by course code, course name, or assignment title..." oninput="handleSearch(event)">
                    </div>
                    <button type="button" class="btn-reset-filters" id="resetFiltersBtn" onclick="resetAllFilters()">
                        <i class="ph-bold ph-arrow-counter-clockwise"></i> Reset Filters
                    </button>
                </div>

                <div class="filter-groups-row">
                    <div class="filter-group" id="statusFilterGroup">
                        <span class="filter-group-label">Status:</span>
                        <button class="filter-pill status-pill active" data-status="All" onclick="setStatusFilter('All', this)">All (<?= count($assignments) ?>)</button>
                        <button class="filter-pill status-pill" data-status="Not Started" onclick="setStatusFilter('Not Started', this)">Not Started</button>
                        <button class="filter-pill status-pill" data-status="Ongoing" onclick="setStatusFilter('Ongoing', this)">Ongoing (<?= $kpiOngoing ?>)</button>
                        <button class="filter-pill status-pill" data-status="Completed" onclick="setStatusFilter('Completed', this)">Completed (<?= $kpiCompleted ?>)</button>
                        <button class="filter-pill status-pill" data-status="Past Due" onclick="setStatusFilter('Past Due', this)">Past Due (<?= $kpiPastDue ?>)</button>
                    </div>

                    <div class="filter-divider"></div>

                    <div class="filter-group" id="priorityFilterGroup">
                        <span class="filter-group-label">Priority:</span>
                        <button class="filter-pill priority-pill active" data-priority="All" onclick="setPriorityFilter('All', this)">Any</button>
                        <button class="filter-pill priority-pill" data-priority="High" onclick="setPriorityFilter('High', this)">High</button>
                        <button class="filter-pill priority-pill" data-priority="Medium" onclick="setPriorityFilter('Medium', this)">Medium</button>
                        <button class="filter-pill priority-pill" data-priority="Low" onclick="setPriorityFilter('Low', this)">Low</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="empty-state-card" id="emptyState" style="<?= count($assignments) > 0 ? 'display:none' : '' ?>">
                <i class="ph ph-file-dashed" style="font-size: 48px; color: #cbd5e1; margin-bottom: 16px; display: block;"></i>
                <span id="emptyStateMessage">No assignments found.</span>
            </div>

            <?php
                // Build unified per-course folder data with overall progress
                $courseFolders = [];
                foreach ($assignments as $a) {
                    $cKey = $a['courseCode'] . ' - ' . $a['courseName'];
                    if (!isset($courseFolders[$cKey])) {
                        $courseFolders[$cKey] = [
                            'courseCode'   => $a['courseCode'],
                            'courseName'   => $a['courseName'],
                            'items'        => [],
                            'activeCount'  => 0,
                            'doneCount'    => 0,
                            'pastDueCount' => 0,
                            'nextDue'      => null,
                            'unitsDone'    => 0,
                            'unitsTotal'   => 0
                        ];
                    }
                    $courseFolders[$cKey]['items'][] = $a;

                    $subs = $a['subTasks'] ?? [];
                    if (count($subs) > 0) {
                        $courseFolders[$cKey]['unitsTotal'] += count($subs);
                        foreach ($subs as $st) {
                            if ($st['isCompleted']) $courseFolders[$cKey]['unitsDone']++;
                        }
                    } else {
                        $courseFolders[$cKey]['unitsTotal'] += 1;
                        if ($a['taskStatus'] === 'Completed') $courseFolders[$cKey]['unitsDone'] += 1;
                    }

                    if ($a['taskStatus'] === 'Completed') {
                        $courseFolders[$cKey]['doneCount']++;
                    } else {
                        $courseFolders[$cKey]['activeCount']++;
                        if ($a['taskStatus'] === 'Past Due') $courseFolders[$cKey]['pastDueCount']++;
                        if ($courseFolders[$cKey]['nextDue'] === null) {
                            $courseFolders[$cKey]['nextDue'] = $a['dueDate'];
                        }
                    }
                }
            ?>

            <?php if (!empty($courseFolders)): ?>
            <div class="folder-section-heading">
                <span><i class="ph-fill ph-folders"></i> Course Folders (Click a folder to view assignments)</span>
                <span id="folderSelectionHint" style="font-size: 12px; font-weight: 500; text-transform: none; letter-spacing: 0;">Select any course card below</span>
            </div>

            <!-- COURSE FOLDER CARDS GRID -->
            <div class="course-folders-grid" id="courseFoldersGrid">
                <?php $themeIdx = 0; ?>
                <?php foreach ($courseFolders as $cKey => $folder): ?>
                    <?php
                        $slug = 'folder-' . preg_replace('/[^a-zA-Z0-9]/', '-', $folder['courseCode']);
                        $pct = $folder['unitsTotal'] > 0 ? round(($folder['unitsDone'] / $folder['unitsTotal']) * 100) : 0;
                        $themeClass = 'folder-theme-' . ($themeIdx % 6);
                        $themeIdx++;
                    ?>
                    <div class="course-folder-card <?= $themeClass ?>"
                         id="card-<?= $slug ?>"
                         data-folder-slug="<?= $slug ?>"
                         data-course-key="<?= htmlspecialchars(strtolower($cKey)) ?>"
                         onclick="selectCourseFolder('<?= $slug ?>')">
                        
                        <i class="ph-fill ph-laptop folder-watermark-icon"></i>

                        <div>
                            <div class="folder-card-top">
                                <span class="folder-code-badge"><?= htmlspecialchars($folder['courseCode']) ?></span>
                                <span class="folder-card-action" title="Open folder">
                                    <i class="ph-bold ph-caret-down"></i>
                                </span>
                            </div>

                            <h3 class="folder-card-title"><?= htmlspecialchars($folder['courseName']) ?></h3>

                            <div class="folder-card-meta">
                                <span><?= $folder['activeCount'] ?> Active · <?= $folder['doneCount'] ?> Done</span>
                                <?php if ($folder['pastDueCount'] > 0): ?>
                                    <span class="folder-alert-tag"><?= $folder['pastDueCount'] ?> Past Due</span>
                                <?php elseif ($folder['nextDue']): ?>
                                    <span>· Due <?= date('M d', strtotime($folder['nextDue'])) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="folder-progress-area">
                            <div class="folder-progress-labels">
                                <span id="folder-pct-<?= $slug ?>"><?= $pct ?>% Complete</span>
                                <span id="folder-steps-<?= $slug ?>"><?= $folder['unitsDone'] ?>/<?= $folder['unitsTotal'] ?> steps</span>
                            </div>
                            <div class="folder-progress-track">
                                <div class="folder-progress-fill" id="folder-bar-<?= $slug ?>" style="width: <?= $pct ?>%;"></div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- OPENED FOLDER ITEMS PANEL -->
            <div id="assignmentsList">
                <?php $themeIdx = 0; ?>
                <?php foreach ($courseFolders as $cKey => $folder): ?>
                    <?php
                        $slug = 'folder-' . preg_replace('/[^a-zA-Z0-9]/', '-', $folder['courseCode']);
                        $themeClass = 'folder-theme-' . ($themeIdx % 6);
                        $themeIdx++;
                        // Sort active assignments first, completed at bottom
                        usort($folder['items'], function($x, $y) {
                            $xDone = ($x['taskStatus'] === 'Completed') ? 1 : 0;
                            $yDone = ($y['taskStatus'] === 'Completed') ? 1 : 0;
                            if ($xDone !== $yDone) return $xDone - $yDone;
                            return strcmp($x['dueDate'], $y['dueDate']);
                        });
                    ?>
                    <div class="folder-items-drawer course-group" id="panel-<?= $slug ?>" data-folder-slug="<?= $slug ?>" style="display: none;">
                        <div class="drawer-header">
                            <div class="drawer-title-wrap">
                                <span class="drawer-color-dot <?= $themeClass ?>"></span>
                                <h3 class="drawer-title course-group-title"><?= htmlspecialchars($cKey) ?></h3>
                                <span class="course-count-pill"><?= count($folder['items']) ?> Total</span>
                            </div>
                            <button type="button" class="btn-close-drawer" onclick="closeCourseFolder()">
                                <i class="ph-bold ph-x"></i> Close Folder
                            </button>
                        </div>

                        <?php foreach ($folder['items'] as $assignment): ?>
                            <?php 
                                $priorityClass = 'badge-priority-' . strtolower($assignment['priorityLevel']); 
                                $parsedSubtasks = $assignment['subTasks'] ?? [];
                                $totalSub = count($parsedSubtasks);
                                $completedSub = 0;
                                $firstIncompleteIdx = -1;
                                
                                foreach ($parsedSubtasks as $idx => $subtask) {
                                    if ($subtask['isCompleted']) {
                                        $completedSub++;
                                    } elseif ($firstIncompleteIdx === -1) {
                                        $firstIncompleteIdx = $idx;
                                    }
                                }
                                $progressPercent = $totalSub > 0 ? round(($completedSub / $totalSub) * 100) : 0;

                                $isCompleted = ($assignment['taskStatus'] === 'Completed');
                                $isPastDue = ($assignment['taskStatus'] === 'Past Due');
                                $dueDateObj = new DateTime($assignment['dueDate']);
                                $isCompletedLate = $isCompleted && ($dueDateObj < $todayDt);

                                $diffDays = (int)$todayDt->diff($dueDateObj)->format('%r%a');
                                if ($isCompleted) {
                                    $countdownText = 'Submitted';
                                    $countdownClass = 'countdown-done';
                                } elseif ($diffDays < 0) {
                                    $overdueDays = abs($diffDays);
                                    $countdownText = $overdueDays . ($overdueDays === 1 ? ' day overdue' : ' days overdue');
                                    $countdownClass = 'countdown-overdue';
                                } elseif ($diffDays === 0) {
                                    $countdownText = 'Due Today!';
                                    $countdownClass = 'countdown-overdue';
                                } elseif ($diffDays <= 3) {
                                    $countdownText = 'Due in ' . $diffDays . ($diffDays === 1 ? ' day' : ' days');
                                    $countdownClass = 'countdown-urgent';
                                } else {
                                    $countdownText = 'In ' . $diffDays . ' days';
                                    $countdownClass = 'countdown-normal';
                                }

                                $statusClass = 'badge-status-not-started';
                                if ($assignment['taskStatus'] === 'Ongoing') $statusClass = 'badge-status-ongoing';
                                elseif ($isCompleted) $statusClass = 'badge-status-completed';
                                elseif ($isPastDue) $statusClass = 'badge-status-past-due';
                                
                                $cardClass = 'assignment-item';
                                if ($isCompleted) $cardClass .= ' completed-card';
                                elseif ($isPastDue) $cardClass .= ' past-due-card';
                                elseif ($assignment['taskStatus'] === 'Ongoing') $cardClass .= ' ongoing-card';
                                elseif ($assignment['priorityLevel'] === 'High') $cardClass .= ' priority-high-card';
                            ?>
                            <div class="<?= $cardClass ?>" id="assignment-<?= $assignment['assignmentID'] ?>" data-priority="<?= htmlspecialchars($assignment['priorityLevel']) ?>" data-status="<?= htmlspecialchars($assignment['taskStatus']) ?>">
                                <div class="assignment-header">
                                    <input type="checkbox" 
                                           class="main-checkbox" 
                                           id="main-checkbox-<?= $assignment['assignmentID'] ?>" 
                                           <?= $isCompleted ? 'checked' : '' ?>
                                           onchange="toggleMainCheckbox(<?= $assignment['assignmentID'] ?>, this)"
                                           title="Mark entire assessment as completed">
                                    
                                    <div class="assignment-info">
                                        <div class="assignment-title"><?= htmlspecialchars($assignment['assignmentTitle']) ?></div>
                                        
                                        <div class="deadline-highlight-row">
                                            <span class="due-date-chip">
                                                <i class="ph-bold ph-calendar-blank"></i>
                                                Due <?= date('M d, Y', strtotime($assignment['dueDate'])) ?> at <?= !empty($assignment['dueTime']) ? date('g:i A', strtotime($assignment['dueTime'])) : '11:59 PM' ?>
                                            </span>
                                            <span class="countdown-pill <?= $countdownClass ?>">
                                                <i class="ph-fill ph-alarm"></i> <?= $countdownText ?>
                                            </span>
                                        </div>

                                        <div class="assignment-badges">
                                            <span class="badge badge-type"><?= htmlspecialchars($assignment['assignmentType'] ?? 'Assignment') ?></span>
                                            <span class="badge <?= $priorityClass ?>"><i class="ph ph-warning"></i> <?= htmlspecialchars($assignment['priorityLevel']) ?> Priority</span>
                                            <span id="status-badge-<?= $assignment['assignmentID'] ?>" class="badge <?= $statusClass ?>">
                                                <?php if ($isPastDue): ?><i class="ph ph-warning-circle"></i> <?php endif; ?>
                                                <?= htmlspecialchars($assignment['taskStatus']) ?>
                                            </span>
                                            <?php if ($isCompletedLate): ?>
                                                <span class="badge badge-completed-late"><i class="ph ph-clock-countdown"></i> Completed Late</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <div class="assignment-actions">
                                        <?php if(!empty($assignment['pdfFile'])): ?>
                                            <a href="view_pdf.php?id=<?= (int)$assignment['assignmentID'] ?>" target="_blank" rel="noopener" title="View Document">
                                                <i class="ph ph-file-pdf"></i>
                                            </a>
                                        <?php endif; ?>
                                        <button onclick="openEditAssignment(<?= $assignment['assignmentID'] ?>)" title="Edit">
                                            <i class="ph ph-pencil"></i>
                                        </button>
                                        <button onclick="deleteAssignment(<?= $assignment['assignmentID'] ?>)" title="Delete">
                                            <i class="ph ph-trash"></i>
                                        </button>
                                    </div>
                                </div>

                                <?php if ($totalSub > 0): ?>
                                    <div class="subtasks-container">
                                        <div class="progress-wrapper">
                                            <div class="progress-text">
                                                <span>Task Progress (<strong id="progress-count-<?= $assignment['assignmentID'] ?>"><?= $completedSub ?>/<?= $totalSub ?></strong> steps done)</span>
                                                <span id="progress-text-<?= $assignment['assignmentID'] ?>"><?= $progressPercent ?>%</span>
                                            </div>
                                            <div class="progress-track">
                                                <div id="progress-bar-<?= $assignment['assignmentID'] ?>" class="progress-fill" style="width: <?= $progressPercent ?>%;"></div>
                                            </div>
                                        </div>
                                        <div class="subtask-list" id="subtask-list-<?= $assignment['assignmentID'] ?>">
                                            <?php foreach ($parsedSubtasks as $index => $subtask): ?>
                                                <?php 
                                                    $isExtra = $index >= 3;
                                                    $displayStyle = $isExtra ? 'display: none;' : '';
                                                    $extraClass = $isExtra ? ' extra-subtask' : '';
                                                    $isNextStep = (!$isCompleted && $index === $firstIncompleteIdx);
                                                    $nextClass = $isNextStep ? ' next-action-task' : '';
                                                ?>
                                                <label class="subtask-item<?= $extraClass . $nextClass ?>" style="<?= $displayStyle ?>">
                                                    <input type="checkbox" onchange="toggleSubtask(<?= $assignment['assignmentID'] ?>, <?= $index ?>, this)" <?= $subtask['isCompleted'] ? 'checked' : '' ?>>
                                                    <span id="subtask-text-<?= $assignment['assignmentID'] ?>-<?= $index ?>" style="<?= $subtask['isCompleted'] ? 'text-decoration: line-through; color: #94a3b8;' : '' ?>">
                                                        <?= htmlspecialchars($subtask['subTaskDescription']) ?>
                                                    </span>
                                                    <?php if ($isNextStep): ?>
                                                        <span class="next-step-tag">Next Step</span>
                                                    <?php endif; ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php if ($totalSub > 3): ?>
                                            <button type="button" 
                                                    class="toggle-subtasks-btn" 
                                                    data-expanded="false" 
                                                    onclick="toggleSubtasksVisibility(<?= $assignment['assignmentID'] ?>, this)">
                                                Show <?= $totalSub - 3 ?> More Steps <i class="ph ph-caret-down"></i>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <div class="notification-toast" id="notificationToast">
            <i class="ph-fill ph-check-circle"></i> <span id="notificationMessage">Success!</span>
        </div>
    </main>

    <div class="modal-overlay" id="modalOverlay" onclick="closeAllModals()"></div>

    <div class="modal" id="deleteConfirmModal">
        <div class="modal-header">
            <h2 class="modal-title">Confirm Delete</h2>
            <button class="close-modal-btn" onclick="closeModal('deleteConfirmModal')"><i class="ph ph-x"></i></button>
        </div>
        <div class="modal-body">
            <p id="deleteConfirmMessage">Are you sure you want to delete this assessment?</p>
            <div style="display:flex; gap:8px; justify-content:flex-end; margin-top:12px;">
                <button class="btn btn-outline" onclick="closeModal('deleteConfirmModal')">Cancel</button>
                <button class="btn btn-danger" id="confirmDeleteBtn">Delete</button>
            </div>
        </div>
    </div>

    <!-- ENHANCED SMART PDF UPLOAD ADD ASSESSMENT MODAL -->
    <div class="modal" id="addAssignmentModal">
        <div class="modal-header smart-modal-header">
            <div class="smart-modal-title-group">
                <div class="smart-modal-icon" id="addModalIcon">
                    <i class="ph-fill ph-file-pdf"></i>
                </div>
                <div>
                    <h2 class="modal-title" id="addModalTitle">Smart PDF Upload</h2>
                    <p class="smart-modal-subtitle" id="addModalSubtitle">Auto-extract title, deadline & subtasks from your brief</p>
                </div>
            </div>
            <button class="close-modal-btn" onclick="closeModal('addAssignmentModal')" aria-label="Close"><i class="ph ph-x"></i></button>
        </div>
        <div class="modal-body">
            <!-- VIEW 1: SMART PDF UPLOAD -->
            <div id="addStepSmartPdf" class="add-step-view">
                <?php if (empty($courses)): ?>
                    <div class="upload-error-card" style="display:block; margin-top:0; margin-bottom:16px;">
                        <div class="upload-error-title"><i class="ph-fill ph-warning-circle"></i> No Active Courses Available</div>
                        <div class="upload-error-msg" style="margin-bottom:0;">
                            You need at least one course in your active semester before uploading an assignment. 
                            <a href="academic_structure.php" style="color:#991b1b; font-weight:700; text-decoration:underline;">Go to Academic Structure →</a>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- STEP 1: COURSE SELECTION -->
                <div class="smart-step-block">
                    <div class="smart-step-header">
                        <label for="pdfCourseSelect" class="smart-step-label">
                            <span class="step-num-badge" id="step1Badge">1</span>
                            Select Target Course
                        </label>
                        <span class="step-status-pill" id="step1StatusPill">Required</span>
                    </div>
                    <select id="pdfCourseSelect" class="form-control" onchange="togglePdfUpload()" required>
                        <option value="">Choose a course from your active semester...</option>
                        <?php foreach ($courses as $course): ?>
                            <option value="<?= $course['courseID'] ?>"><?= htmlspecialchars($course['courseCode']) ?> — <?= htmlspecialchars($course['courseName']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <!-- STEP 2: DRAG & DROP PDF -->
                <div class="smart-step-block disabled-section" id="pdfUploadSection" style="margin-bottom:0;">
                    <div class="smart-step-header">
                        <label class="smart-step-label">
                            <span class="step-num-badge muted" id="step2Badge">2</span>
                            Upload Assessment Brief (PDF)
                        </label>
                        <span class="step-status-pill" id="step2StatusPill">
                            <i class="ph-fill ph-lock-simple"></i> Locked
                        </span>
                    </div>

                    <div class="drop-zone enhanced-drop-zone" id="dropZone">
                        <div class="drop-icon-circle">
                            <i class="ph-duotone ph-cloud-arrow-up"></i>
                        </div>
                        <div class="drop-title-main">Drop your assessment PDF here</div>
                        <div class="drop-subtitle-main">
                            or <span class="drop-browse-link">browse files</span> from your computer
                        </div>
                        <div class="drop-capability-pills">
                            <span class="cap-pill">Assignment</span>
                            <span class="cap-pill">Project</span>
                            <span class="cap-pill">Lab</span>
                            <span class="cap-pill">PDF • Max 10MB</span>
                        </div>
                        <input type="file" id="pdfFile" accept=".pdf" class="hidden-input">
                    </div>

                    <!-- PROCESSING PROGRESS -->
                    <div class="upload-progress-container" id="uploadProgress" style="display:none;">
                        <div class="file-preview-bar">
                            <i class="ph-fill ph-file-pdf"></i>
                            <div class="file-preview-meta">
                                <div class="file-preview-name" id="selectedFileName">document.pdf</div>
                                <div class="file-preview-size" id="selectedFileSize">0 KB</div>
                            </div>
                        </div>

                        <div class="upload-status-text">
                            <span id="progressStatusText">Uploading...</span>
                            <span id="progressPercentText">0%</span>
                        </div>
                        <div class="upload-progress-bar">
                            <div class="upload-progress-fill" id="progressBar"></div>
                        </div>
                        
                        <div class="upload-steps-list">
                            <div class="step-item" id="stepUploadItem"><i class="ph ph-circle"></i> Uploading PDF document...</div>
                            <div class="step-item" id="stepExtractItem"><i class="ph ph-circle"></i> Extracting title, deadline & subtasks...</div>
                            <div class="step-item" id="stepScheduleItem"><i class="ph ph-circle"></i> Generating study schedule...</div>
                            <div class="step-item" id="stepSaveItem"><i class="ph ph-circle"></i> Saving assessment...</div>
                        </div>
                    </div>

                    <!-- INLINE ERROR RECOVERY -->
                    <div class="upload-error-card" id="uploadErrorBox">
                        <div class="upload-error-title">
                            <i class="ph-fill ph-warning-circle"></i> Upload Could Not Be Completed
                        </div>
                        <div class="upload-error-msg" id="uploadErrorMsg">An error occurred while processing the PDF.</div>
                        <button type="button" class="btn btn-outline btn-sm" onclick="resetSmartUploadState()" style="background:#ffffff; border-color:#fca5a5; color:#991b1b;">
                            <i class="ph-bold ph-arrow-counter-clockwise"></i> Try Another PDF
                        </button>
                    </div>
                </div>

                <div class="modal-mode-footer">
                    <span>No PDF brief available?</span>
                    <button type="button" class="mode-switch-link" onclick="switchAddModalMode('manual')">
                        Enter details manually <i class="ph-bold ph-arrow-right"></i>
                    </button>
                </div>
            </div>

            <!-- VIEW 2: MANUAL ENTRY FALLBACK -->
            <div id="addStepManual" class="add-step-view" style="display:none;">
                <form id="manualAssignmentForm" onsubmit="handleManualAssignment(event)">
                    <div class="form-group">
                        <label>Target Course</label>
                        <select id="manualCourseSelect" class="form-control" required>
                            <option value="">Select a course...</option>
                            <?php foreach ($courses as $course): ?>
                                <option value="<?= $course['courseID'] ?>"><?= htmlspecialchars($course['courseCode']) ?> — <?= htmlspecialchars($course['courseName']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-row" style="display:flex; gap:12px;">
                        <div class="form-group" style="flex:1;">
                            <label>Assessment Type</label>
                            <select id="manualAssignmentType" class="form-control" required>
                                <option value="Assignment">Assignment</option>
                                <option value="Project">Project</option>
                                <option value="Lab">Lab</option>
                            </select>
                        </div>
                        <div class="form-group" style="flex:1;">
                            <label>Due Date</label>
                            <input id="manualDueDate" type="date" min="<?= date('Y-m-d') ?>" class="form-control" required>
                        </div>
                    </div>
                    <div class="form-row" style="display:flex; gap:12px;">
                        <div class="form-group" style="flex:2;">
                            <label>Assessment Title</label>
                            <input id="manualAssignmentTitle" type="text" class="form-control" placeholder="e.g., Assignment 2: Database Normalization" required>
                        </div>
                        <div class="form-group" style="flex:1;">
                            <label>Due Time</label>
                            <input id="manualDueTime" type="time" class="form-control" value="23:59" required>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Subtasks (Optional — one per line)</label>
                        <textarea id="manualSubTasks" class="form-control" rows="4" placeholder="Read requirements&#10;Design ER diagram&#10;Write SQL queries & test"></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block" id="manualAssignmentBtn">
                        <i class="ph-bold ph-plus"></i> Create Assessment
                    </button>
                </form>

                <div class="modal-mode-footer">
                    <button type="button" class="mode-switch-link" onclick="switchAddModalMode('pdf')">
                        <i class="ph-bold ph-arrow-left"></i> Back to Smart PDF Upload
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- EDIT ASSIGNMENT MODAL -->
    <div class="modal" id="editAssignmentModal">
        <div class="modal-header">
            <h2 class="modal-title">Edit Assessment</h2>
            <button class="close-modal-btn" onclick="closeModal('editAssignmentModal')"><i class="ph ph-x"></i></button>
        </div>
        <div class="modal-body">
            <form id="editAssignmentForm" onsubmit="handleEditAssignment(event)">
                <input type="hidden" id="editAssignmentID">
                <div class="form-group">
                    <label>Assessment Type</label>
                    <select id="editAssignmentType" class="form-control" required>
                        <option value="Assignment">Assignment</option>
                        <option value="Project">Project</option>
                        <option value="Lab">Lab</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Assessment Title</label>
                    <input id="editAssignmentTitle" type="text" class="form-control" required>
                </div>
                <div class="form-row" style="display: flex; gap: 12px;">
                    <div class="form-group" style="flex: 1;">
                        <label>Due Date</label>
                        <input id="editDueDate" type="date" class="form-control" required>
                    </div>
                    <div class="form-group" style="flex: 1;">
                        <label>Due Time</label>
                        <input id="editDueTime" type="time" class="form-control" value="23:59" required>
                    </div>
                </div>
                <div class="form-group">
                    <label>Subtasks</label>
                    <textarea id="editSubTasks" class="form-control" rows="5" placeholder="Enter subtasks (one per line). Use [x] for completed tasks."></textarea>
                </div>
                <button type="submit" class="btn btn-primary btn-block" id="editAssignmentBtn">Save Changes</button>
            </form>
        </div>
    </div>

    <script>
        const existingAssignments = <?php echo json_encode($assignments); ?>;

        // --- SUBTASK EXPANSION TOGGLE ---
        function toggleSubtasksVisibility(assignmentID, btn) {
            const list = document.getElementById(`subtask-list-${assignmentID}`);
            if (!list) return;

            const extraSubtasks = list.querySelectorAll('.extra-subtask');
            const isExpanded = btn.getAttribute('data-expanded') === 'true';

            extraSubtasks.forEach(task => {
                // Keep the active Next Step visible even when collapsing extra steps
                if (isExpanded && task.classList.contains('next-action-task')) {
                    task.style.display = 'flex';
                } else {
                    task.style.display = isExpanded ? 'none' : 'flex';
                }
            });

            if (isExpanded) {
                btn.setAttribute('data-expanded', 'false');
                btn.innerHTML = `Show ${extraSubtasks.length} More Steps <i class="ph ph-caret-down"></i>`;
            } else {
                btn.setAttribute('data-expanded', 'true');
                btn.innerHTML = 'Show Less <i class="ph ph-caret-up"></i>';
            }
        }

        // --- MOVE "NEXT STEP" HIGHLIGHT TO FIRST UNCHECKED SUBTASK ---
        function updateNextStepHighlight(assignmentID) {
            const list = document.getElementById(`subtask-list-${assignmentID}`);
            if (!list) return;

            const assignment = existingAssignments.find(a => a.assignmentID == assignmentID);
            const isCompleted = assignment && assignment.taskStatus === 'Completed';

            const items = list.querySelectorAll('.subtask-item');
            let foundNext = false;

            items.forEach((item) => {
                const checkbox = item.querySelector('input[type="checkbox"]');
                const existingTag = item.querySelector('.next-step-tag');

                item.classList.remove('next-action-task');
                if (existingTag) {
                    existingTag.remove();
                }

                if (!isCompleted && !foundNext && checkbox && !checkbox.checked) {
                    foundNext = true;
                    item.classList.add('next-action-task');

                    // Ensure the new Next Step is visible even if extra subtasks are collapsed
                    if (item.style.display === 'none') {
                        item.style.display = 'flex';
                    }

                    const tag = document.createElement('span');
                    tag.className = 'next-step-tag';
                    tag.textContent = 'Next Step';
                    item.appendChild(tag);
                }
            });
        }

        // --- STATUS CALCULATOR ---
        function calculateTaskStatus(subtasks, dueDateStr, currentStatus = 'Not Started') {
            let total = 0;
            let completed = 0;

            if (Array.isArray(subtasks)) {
                total = subtasks.length;
                completed = subtasks.filter(t => t.isCompleted === true || t.isCompleted === 't' || t.isCompleted == 1).length;
            }

            let baseStatus = 'Not Started';
            if (total > 0) {
                if (completed === total) baseStatus = 'Completed';
                else if (completed > 0) baseStatus = 'Ongoing';
            } else {
                baseStatus = currentStatus === 'Completed' ? 'Completed' : currentStatus;
            }
            
            if (baseStatus === 'Completed') return 'Completed';
            
            if (dueDateStr) {
                const today = new Date();
                today.setHours(0,0,0,0);
                const due = new Date(dueDateStr);
                due.setHours(0,0,0,0);
                if (due < today) return 'Past Due';
            }
            
            return baseStatus;
        }

        // --- COURSE FOLDERS & GROUPED LIVE FILTERING ---
        let currentSearchTerm = '';
        let currentStatusFilter = 'All';
        let currentPriorityFilter = 'All';
        let activeFolderSlug = null;

        function selectCourseFolder(slug) {
            if (activeFolderSlug === slug) {
                closeCourseFolder();
                return;
            }
            activeFolderSlug = slug;

            document.querySelectorAll('.course-folder-card').forEach(card => {
                card.classList.toggle('active-folder', card.dataset.folderSlug === slug);
            });

            document.querySelectorAll('.folder-items-drawer').forEach(panel => {
                panel.style.display = (panel.dataset.folderSlug === slug) ? 'block' : 'none';
            });

            const activePanel = document.getElementById('panel-' + slug);
            if (activePanel) {
                activePanel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        }

        function closeCourseFolder() {
            activeFolderSlug = null;
            document.querySelectorAll('.course-folder-card').forEach(c => c.classList.remove('active-folder'));
            document.querySelectorAll('.folder-items-drawer').forEach(p => p.style.display = 'none');
        }

        function handleSearch(e) {
            currentSearchTerm = e.target.value;
            applyFiltersAndSearch();
        }

        function setStatusFilter(status, btnElement) {
            document.querySelectorAll('#statusFilterGroup .status-pill').forEach(b => b.classList.remove('active'));
            btnElement.classList.add('active');
            currentStatusFilter = status;
            applyFiltersAndSearch();
        }

        function setPriorityFilter(priority, btnElement) {
            document.querySelectorAll('#priorityFilterGroup .priority-pill').forEach(b => b.classList.remove('active'));
            btnElement.classList.add('active');
            currentPriorityFilter = priority;
            applyFiltersAndSearch();
        }

        function resetAllFilters() {
            currentSearchTerm = '';
            currentStatusFilter = 'All';
            currentPriorityFilter = 'All';
            const searchInput = document.getElementById('searchInput');
            if (searchInput) searchInput.value = '';

            document.querySelectorAll('#statusFilterGroup .status-pill').forEach(b => b.classList.toggle('active', b.dataset.status === 'All'));
            document.querySelectorAll('#priorityFilterGroup .priority-pill').forEach(b => b.classList.toggle('active', b.dataset.priority === 'All'));
            closeCourseFolder();
            applyFiltersAndSearch();
        }

        function triggerFilterByName(filterName) {
            resetAllFilters();
            if (filterName.includes('Priority')) {
                const pName = filterName.replace(' Priority', '').trim();
                const pBtn = document.querySelector(`#priorityFilterGroup .priority-pill[data-priority="${pName}"]`);
                if (pBtn) setPriorityFilter(pName, pBtn);
            } else {
                const sBtn = document.querySelector(`#statusFilterGroup .status-pill[data-status="${filterName}"]`);
                if (sBtn) setStatusFilter(filterName, sBtn);
            }
        }

        function applyFiltersAndSearch() {
            const term = currentSearchTerm.trim().toLowerCase();
            const isFiltering = (term !== '' || currentStatusFilter !== 'All' || currentPriorityFilter !== 'All');

            const resetBtn = document.getElementById('resetFiltersBtn');
            if (resetBtn) resetBtn.style.display = isFiltering ? 'inline-flex' : 'none';

            let totalVisibleItems = 0;

            document.querySelectorAll('.folder-items-drawer').forEach(panel => {
                const slug = panel.dataset.folderSlug;
                const folderCard = document.getElementById('card-' + slug);
                const courseHeader = panel.querySelector('.course-group-title').innerText.toLowerCase();
                let visibleInCourse = 0;

                panel.querySelectorAll('.assignment-item').forEach(item => {
                    const title = item.querySelector('.assignment-title').innerText.toLowerCase();
                    const status = item.dataset.status;
                    const priority = item.dataset.priority;

                    const matchesSearch = (term === '' || courseHeader.includes(term) || title.includes(term));
                    const matchesStatus = (currentStatusFilter === 'All' || status === currentStatusFilter);
                    const matchesPriority = (currentPriorityFilter === 'All' || priority === currentPriorityFilter);

                    if (matchesSearch && matchesStatus && matchesPriority) {
                        item.style.display = 'block';
                        visibleInCourse++;
                        totalVisibleItems++;
                    } else {
                        item.style.display = 'none';
                    }
                });

                if (folderCard) {
                    folderCard.style.display = (isFiltering && visibleInCourse === 0) ? 'none' : 'flex';
                }

                if (isFiltering) {
                    panel.style.display = visibleInCourse > 0 ? 'block' : 'none';
                } else {
                    panel.style.display = (activeFolderSlug === slug) ? 'block' : 'none';
                }
            });

            const emptyState = document.getElementById('emptyState');
            if (emptyState) {
                emptyState.style.display = totalVisibleItems === 0 ? 'block' : 'none';
                const emptyStateMessage = document.getElementById('emptyStateMessage');
                if (emptyStateMessage) {
                    emptyStateMessage.innerText = currentStatusFilter === 'Past Due'
                        ? 'No past due assignments found.'
                        : 'No assignments found.';
                }
            }
        }

        // --- MASTER COMPLETION CHECKBOX ---
        async function toggleMainCheckbox(assignmentID, checkboxElem) {
            const assignment = existingAssignments.find(a => a.assignmentID == assignmentID);
            if (!assignment) return;

            const isCompleted = checkboxElem.checked;
            let newStatus = 'Not Started';

            if (isCompleted) {
                newStatus = 'Completed';
            } else {
                const today = new Date(); today.setHours(0, 0, 0, 0);
                const due = new Date(assignment.dueDate); due.setHours(0, 0, 0, 0);
                newStatus = due < today ? 'Past Due' : 'Not Started';
            }

            assignment.taskStatus = newStatus;

            if (Array.isArray(assignment.subTasks)) {
                assignment.subTasks.forEach((st, i) => {
                    st.isCompleted = isCompleted;
                    const subCb = document.querySelector(`input[onchange="toggleSubtask(${assignmentID}, ${i}, this)"]`);
                    if (subCb) subCb.checked = isCompleted;

                    const textSpan = document.getElementById(`subtask-text-${assignmentID}-${i}`);
                    if (textSpan) {
                        textSpan.style.textDecoration = isCompleted ? 'line-through' : 'none';
                        textSpan.style.color = isCompleted ? '#94a3b8' : 'inherit';
                    }
                });

                const total = assignment.subTasks.length;
                const completed = isCompleted ? total : 0;
                const pct = isCompleted ? 100 : 0;

                const progCount = document.getElementById(`progress-count-${assignmentID}`);
                const progText = document.getElementById(`progress-text-${assignmentID}`);
                const progBar = document.getElementById(`progress-bar-${assignmentID}`);
                if (progCount) progCount.innerText = `${completed}/${total}`;
                if (progText) progText.innerText = pct + '%';
                if (progBar) progBar.style.width = pct + '%';

                updateNextStepHighlight(assignmentID);
            }

            const card = document.getElementById(`assignment-${assignmentID}`);
            if (card) {
                card.setAttribute('data-status', newStatus);
                card.classList.toggle('completed-card', isCompleted);

                const statusBadge = document.getElementById(`status-badge-${assignmentID}`);
                if (statusBadge) {
                    statusBadge.innerText = newStatus;
                    statusBadge.className = 'badge ' +
                        (newStatus === 'Not Started' ? 'badge-status-not-started' :
                        (newStatus === 'Ongoing' ? 'badge-status-ongoing' : 'badge-status-completed'));
                }
            }

            try {
                const response = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'updateSubtaskProgress',
                        assignmentID: assignmentID,
                        subTasks: assignment.subTasks,
                        taskStatus: newStatus
                    })
                });
                const data = await response.json();
                if (!data.success) throw new Error('Failed to save task progress');

                if (newStatus === 'Completed') {
                    showNotification('Assessment marked as completed.', 'success');
                    setTimeout(() => reloadAndFocus(assignmentID), 1500);
                } else {
                    setTimeout(() => reloadAndFocus(assignmentID), 500);
                }
            } catch (err) {
                showNotification('Could not save progress to server', 'error');
                checkboxElem.checked = !isCompleted;
            }
        }

        async function toggleSubtask(assignmentID, index, checkboxElem) {
            const assignment = existingAssignments.find(a => a.assignmentID == assignmentID);
            if (!assignment || !assignment.subTasks[index]) return;

            assignment.subTasks[index].isCompleted = checkboxElem.checked;

            const textSpan = document.getElementById(`subtask-text-${assignmentID}-${index}`);
            if (checkboxElem.checked) {
                textSpan.style.textDecoration = 'line-through';
                textSpan.style.color = '#94a3b8';
            } else {
                textSpan.style.textDecoration = 'none';
                textSpan.style.color = 'inherit';
            }

            const total = assignment.subTasks.length;
            const completed = assignment.subTasks.filter(t => t.isCompleted).length;
            const percentage = Math.round((completed / total) * 100);

            let newStatus = calculateTaskStatus(assignment.subTasks, assignment.dueDate, assignment.taskStatus);
            assignment.taskStatus = newStatus;

            const progCount = document.getElementById(`progress-count-${assignmentID}`);
            if (progCount) progCount.innerText = `${completed}/${total}`;
            document.getElementById(`progress-text-${assignmentID}`).innerText = percentage + '%';
            document.getElementById(`progress-bar-${assignmentID}`).style.width = percentage + '%';

            // Update the Next Step highlight immediately
            updateNextStepHighlight(assignmentID);

            const card = document.getElementById(`assignment-${assignmentID}`);
            if (card) {
                card.setAttribute('data-status', newStatus);
                card.classList.toggle('completed-card', newStatus === 'Completed');

                const statusBadge = document.getElementById(`status-badge-${assignmentID}`);
                if (statusBadge) {
                    statusBadge.innerText = newStatus;
                    statusBadge.className = 'badge ' +
                        (newStatus === 'Not Started' ? 'badge-status-not-started' :
                        (newStatus === 'Ongoing' ? 'badge-status-ongoing' :
                        (newStatus === 'Past Due' ? 'badge-status-past-due' : 'badge-status-completed')));
                }
            }

            const mainCb = document.getElementById(`main-checkbox-${assignmentID}`);
            if (mainCb) mainCb.checked = (newStatus === 'Completed');

            try {
                const response = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'updateSubtaskProgress',
                        assignmentID: assignmentID,
                        subTasks: assignment.subTasks,
                        taskStatus: newStatus
                    })
                });
                const data = await response.json();
                if (!data.success) throw new Error('Failed to save task progress');

                if (newStatus === 'Completed') {
                    showNotification('Assessment marked as completed.', 'success');
                    setTimeout(() => reloadAndFocus(assignmentID), 1500);
                }
            } catch (err) {
                showNotification('Could not save progress to server', 'error');
            }
        }

        // --- UTILITIES & MODAL LOGIC ---
        function switchAddModalMode(mode) {
            const pdfView = document.getElementById('addStepSmartPdf');
            const manualView = document.getElementById('addStepManual');
            const titleEl = document.getElementById('addModalTitle');
            const subEl = document.getElementById('addModalSubtitle');
            const iconEl = document.getElementById('addModalIcon');

            if (mode === 'manual') {
                pdfView.style.display = 'none';
                manualView.style.display = 'block';
                titleEl.textContent = 'Add Assessment Manually';
                subEl.textContent = 'Enter course, deadline, and optional breakdown steps';
                iconEl.innerHTML = '<i class="ph-fill ph-note-pencil"></i>';
                // Sync pre-selected course if chosen
                const selectedCourse = document.getElementById('pdfCourseSelect').value;
                if (selectedCourse) {
                    document.getElementById('manualCourseSelect').value = selectedCourse;
                }
            } else {
                manualView.style.display = 'none';
                pdfView.style.display = 'block';
                titleEl.textContent = 'Smart PDF Upload';
                subEl.textContent = 'Auto-extract title, deadline & subtasks from your brief';
                iconEl.innerHTML = '<i class="ph-fill ph-file-pdf"></i>';
            }
        }

        function resetSmartUploadState() {
            dropZone.style.display = 'block';
            uploadProgress.style.display = 'none';
            document.getElementById('uploadErrorBox').style.display = 'none';
            fileInput.value = '';
            ['stepUploadItem', 'stepExtractItem', 'stepScheduleItem', 'stepSaveItem'].forEach(id => updateStepStatus(id, 'reset'));
        }

        function openAddAssessmentModal() {
            switchAddModalMode('pdf');
            document.getElementById('pdfCourseSelect').value = '';
            const manualForm = document.getElementById('manualAssignmentForm');
            if (manualForm) manualForm.reset();
            togglePdfUpload();
            resetSmartUploadState();
            openModal('addAssignmentModal');
        }

        function openModal(id) {
            document.getElementById('modalOverlay').classList.add('active');
            document.getElementById(id).classList.add('active');
        }

        function closeModal(id) {
            document.getElementById('modalOverlay').classList.remove('active');
            document.getElementById(id).classList.remove('active');
        }

        function closeAllModals() {
            document.querySelectorAll('.modal').forEach(m => m.classList.remove('active'));
            document.getElementById('modalOverlay').classList.remove('active');
        }

        function showNotification(message, type = 'success') {
            const toast = document.getElementById('notificationToast');
            if (!toast) return;
            const msgSpan = document.getElementById('notificationMessage');
            const icon = toast.querySelector('i');
            
            msgSpan.innerText = message;
            toast.classList.remove('success', 'error');
            
            if (type === 'error') {
                toast.classList.add('error');
                icon.className = 'ph-fill ph-warning-circle';
                icon.style.color = '#dc2626';
            } else {
                toast.classList.add('success');
                icon.className = 'ph-fill ph-check-circle';
                icon.style.color = '#16a34a';
            }
            
            toast.classList.add('show');
            clearTimeout(toast.timeoutId);
            toast.timeoutId = setTimeout(() => {
                toast.classList.remove('show');
            }, 4000);
        }

        function togglePdfUpload() {
            const courseSelect = document.getElementById('pdfCourseSelect').value;
            const uploadSection = document.getElementById('pdfUploadSection');
            const step1Pill = document.getElementById('step1StatusPill');
            const step2Badge = document.getElementById('step2Badge');
            const step2Pill = document.getElementById('step2StatusPill');

            if (courseSelect) {
                uploadSection.classList.remove('disabled-section');
                step1Pill.className = 'step-status-pill ready';
                step1Pill.innerHTML = '<i class="ph-bold ph-check"></i> Selected';
                step2Badge.classList.remove('muted');
                step2Pill.className = 'step-status-pill active-pill';
                step2Pill.innerHTML = '<i class="ph-fill ph-lock-simple-open"></i> Ready';
            } else {
                uploadSection.classList.add('disabled-section');
                step1Pill.className = 'step-status-pill';
                step1Pill.textContent = 'Required';
                step2Badge.classList.add('muted');
                step2Pill.className = 'step-status-pill';
                step2Pill.innerHTML = '<i class="ph-fill ph-lock-simple"></i> Locked';
            }
        }

        function formatBytes(bytes) {
            if (bytes < 1024) return bytes + ' B';
            if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
            return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
        }

        // --- SMART PDF AUTO-EXTRACTION & CREATION WORKFLOW ---
        const dropZone = document.getElementById('dropZone');
        const fileInput = document.getElementById('pdfFile');
        const uploadProgress = document.getElementById('uploadProgress');
        const progressBar = document.getElementById('progressBar');
        const progressPercentText = document.getElementById('progressPercentText');
        const progressStatusText = document.getElementById('progressStatusText');

        dropZone.addEventListener('click', () => fileInput.click());

        dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('dragover'); });
        dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault(); dropZone.classList.remove('dragover');
            if (e.dataTransfer.files.length) { fileInput.files = e.dataTransfer.files; processSelectedFile(e.dataTransfer.files[0]); }
        });

        fileInput.addEventListener('change', (e) => {
            if (e.target.files.length) { processSelectedFile(e.target.files[0]); }
        });

        function updateStepStatus(itemClass, status) {
            const item = document.getElementById(itemClass);
            if (!item) return;
            const icon = item.querySelector('i');
            if (status === 'active') {
                item.className = 'step-item active';
                icon.className = 'ph ph-circle-notch animate-spin';
            } else if (status === 'done') {
                item.className = 'step-item done';
                icon.className = 'ph-fill ph-check-circle';
            } else if (status === 'error') {
                item.className = 'step-item error';
                icon.className = 'ph-fill ph-x-circle';
            } else {
                item.className = 'step-item';
                icon.className = 'ph ph-circle';
            }
        }

        // --- PDF COURSE CHECK ---
        // Compares the course codes found inside the PDF with the course the student picked.
        // Returns the course ID to save under, or null if the student cancels.
        function normalizeCourseCode(code) {
            return String(code || '').toUpperCase().replace(/\s+/g, '');
        }

        function getStudentCourses() {
            return Array.from(document.querySelectorAll('#pdfCourseSelect option'))
                .filter(opt => opt.value)
                .map(opt => {
                    const [code, ...nameParts] = opt.textContent.split('—');
                    return { id: opt.value, code: normalizeCourseCode(code), label: opt.textContent.trim(), name: nameParts.join('—').trim() };
                });
        }

        async function confirmPdfCourse(extracted, selectedCourseID) {
            const pdfCodes = (Array.isArray(extracted.course_codes) && extracted.course_codes.length
                ? extracted.course_codes
                : (extracted.course_code ? [extracted.course_code] : [])).map(normalizeCourseCode);

            // Nothing to compare (no course code in the PDF): carry on
            if (pdfCodes.length === 0) return selectedCourseID;

            const courses = getStudentCourses();
            const selected = courses.find(c => c.id === String(selectedCourseID));
            if (!selected || pdfCodes.includes(selected.code)) return selectedCourseID;

            // The PDF belongs to one of the student's other courses: offer to switch
            const match = pdfCodes.map(code => courses.find(c => c.code === code)).find(Boolean);
            if (match) {
                const choice = await askCourseChoice(
                    'This PDF looks like it belongs to another course',
                    `The brief mentions <strong>${escapeHtml(match.label)}</strong>, but you chose <strong>${escapeHtml(selected.label)}</strong>.`,
                    [
                        { value: 'switch', text: `Switch to ${match.code}`, primary: true },
                        { value: 'keep', text: `Keep ${selected.code}` },
                        { value: 'cancel', text: 'Cancel' },
                    ]
                );
                if (choice === 'switch') {
                    document.getElementById('pdfCourseSelect').value = match.id;
                    return match.id;
                }
                return choice === 'keep' ? selectedCourseID : null;
            }

            // The PDF mentions a course that is not in the student's semester
            const choice = await askCourseChoice(
                'Course in the PDF is not in your semester',
                `The brief mentions <strong>${escapeHtml(pdfCodes[0])}</strong>, which is not one of your courses. You chose <strong>${escapeHtml(selected.label)}</strong>.`,
                [
                    { value: 'keep', text: `Upload to ${selected.code} anyway`, primary: true },
                    { value: 'cancel', text: 'Cancel' },
                ]
            );
            return choice === 'keep' ? selectedCourseID : null;
        }

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = String(text);
            return div.innerHTML;
        }

        /** Small choice dialog on top of the upload window. Resolves with the clicked button's value. */
        function askCourseChoice(title, messageHtml, buttons) {
            return new Promise(resolve => {
                const overlay = document.createElement('div');
                overlay.setAttribute('role', 'dialog');
                overlay.setAttribute('aria-modal', 'true');
                overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;z-index:10000;padding:16px;';

                const box = document.createElement('div');
                box.style.cssText = 'background:#fff;border-radius:16px;max-width:440px;width:100%;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.25);font-family:inherit;';
                box.innerHTML =
                    '<div style="display:flex;gap:12px;align-items:flex-start;margin-bottom:16px;">' +
                        '<i class="ph-fill ph-warning" style="font-size:28px;color:#f59e0b;flex-shrink:0;"></i>' +
                        '<div><h3 style="margin:0 0 6px;font-size:17px;color:#0f172a;">' + escapeHtml(title) + '</h3>' +
                        '<p style="margin:0;font-size:14px;line-height:1.5;color:#475569;">' + messageHtml + '</p></div>' +
                    '</div>';

                const row = document.createElement('div');
                row.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;justify-content:flex-end;';
                buttons.forEach(btn => {
                    const b = document.createElement('button');
                    b.type = 'button';
                    b.textContent = btn.text;
                    b.style.cssText = btn.primary
                        ? 'background:#4f46e5;color:#fff;border:none;border-radius:10px;padding:10px 16px;font-weight:600;cursor:pointer;'
                        : 'background:#f1f5f9;color:#334155;border:none;border-radius:10px;padding:10px 16px;font-weight:600;cursor:pointer;';
                    b.onclick = () => { overlay.remove(); resolve(btn.value); };
                    row.appendChild(b);
                });
                box.appendChild(row);
                overlay.appendChild(box);
                document.body.appendChild(overlay);
                row.querySelector('button').focus();
            });
        }

        async function processSelectedFile(file) {
            let lockedCourseID = document.getElementById('pdfCourseSelect').value;
            const errorBox = document.getElementById('uploadErrorBox');
            const errorMsg = document.getElementById('uploadErrorMsg');
            errorBox.style.display = 'none';

            if (!lockedCourseID) { showNotification('Please select a course first.', 'error'); fileInput.value = ''; return; }
            if (file.type !== 'application/pdf') {
                errorMsg.textContent = 'Invalid file format. Only PDF (.pdf) assessment briefs are supported.';
                errorBox.style.display = 'block';
                fileInput.value = '';
                return;
            }
            if (file.size > 10 * 1024 * 1024) {
                errorMsg.textContent = 'File exceeds the 10MB maximum upload limit. Please compress the PDF and try again.';
                errorBox.style.display = 'block';
                fileInput.value = '';
                return;
            }

            document.getElementById('selectedFileName').textContent = file.name;
            document.getElementById('selectedFileSize').textContent = formatBytes(file.size);

            dropZone.style.display = 'none';
            uploadProgress.style.display = 'block';

            updateStepStatus('stepUploadItem', 'active');
            progressStatusText.textContent = 'Uploading PDF...';
            progressBar.style.width = '25%';
            progressPercentText.textContent = '25%';

            const formData = new FormData();
            formData.append('pdf', file); 

            let currentStage = 'stepUploadItem';

            try {
                const response = await fetch('upload_assignment_pdf.php', { method: 'POST', body: formData });
                const data = await response.json();
                
                if (!data.success) {
                    throw new Error(data.error || 'PDF upload and extraction failed.');
                }

                updateStepStatus('stepUploadItem', 'done');
                currentStage = 'stepExtractItem';
                updateStepStatus('stepExtractItem', 'active');
                progressStatusText.textContent = 'Extracting Information...';
                progressBar.style.width = '50%';
                progressPercentText.textContent = '50%';

                await new Promise(r => setTimeout(r, 450));

                // Check the PDF belongs to the chosen course before saving anything
                const courseDecision = await confirmPdfCourse(data.extractedData || {}, lockedCourseID);
                if (!courseDecision) {
                    throw new Error('Upload cancelled. Choose the correct course, then upload the PDF again.');
                }
                lockedCourseID = courseDecision;

                updateStepStatus('stepExtractItem', 'done');
                currentStage = 'stepScheduleItem';
                updateStepStatus('stepScheduleItem', 'active');
                progressStatusText.textContent = 'Generating Schedule...';
                progressBar.style.width = '75%';
                progressPercentText.textContent = '75%';

                await new Promise(r => setTimeout(r, 450));

                updateStepStatus('stepScheduleItem', 'done');
                currentStage = 'stepSaveItem';
                updateStepStatus('stepSaveItem', 'active');
                progressStatusText.textContent = 'Saving Assessment...';
                progressBar.style.width = '90%';
                progressPercentText.textContent = '90%';

                const extracted = data.extractedData || {};
                const title = extracted.title || file.name.replace(/\.[^/.]+$/, "");
                // No deadline in the PDF: send it empty and the server uses today's Malaysian date
                // (toISOString() gave the UTC date, which is still "yesterday" before 8 AM in Malaysia)
                const dueDate = extracted.due_date || '';
                const dueTime = extracted.due_time || '';
                const type = extracted.assessment_type || 'Assignment';
                const rawSubtasks = extracted.subtasks || extracted.sub_tasks || extracted.steps || data.subtasks || [];
                const subtasks = (Array.isArray(rawSubtasks) || typeof rawSubtasks === 'string') ? rawSubtasks : [];

                const saveRes = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'addAssignment',
                        assignmentTitle: title,
                        courseID: parseInt(lockedCourseID),
                        dueDate: dueDate,
                        dueTime: dueTime,
                        taskStatus: 'Not Started',
                        assignmentType: type,
                        subTasks: subtasks,
                        pdfFile: data.filePath || ''
                    })
                });

                const saveData = await saveRes.json();
                if (!saveData.success) {
                    throw new Error(saveData.error || 'Failed to save assessment to database.');
                }

                updateStepStatus('stepSaveItem', 'done');
                progressBar.style.width = '100%';
                progressPercentText.textContent = '100%';
                progressStatusText.textContent = 'Assessment successfully created!';

                if (saveData.dueDateMissing) {
                    // Open the edit form after reload so the student can set the real due date
                    showNotification('No due date found in the PDF. It was set to today. Please set the real due date.', 'warning');
                    setTimeout(() => {
                        closeModal('addAssignmentModal');
                        reloadAndFocus(saveData.assignmentID, { openEdit: true });
                    }, 2200);
                } else {
                    setTimeout(() => {
                        showNotification('Assessment successfully created.', 'success');
                        closeModal('addAssignmentModal');
                        reloadAndFocus(saveData.assignmentID);
                    }, 900);
                }

            } catch (err) {
                console.error(err);
                updateStepStatus(currentStage, 'error');
                progressStatusText.textContent = 'Process halted';
                errorMsg.textContent = err.message || 'Error processing PDF.';
                errorBox.style.display = 'block';
                showNotification(err.message || 'Error processing PDF', 'error');
            }
        }

        // --- MANUAL ASSESSMENT CREATION ---
        async function handleManualAssignment(e) {
            e.preventDefault();
            const btn = document.getElementById('manualAssignmentBtn');
            const courseID = parseInt(document.getElementById('manualCourseSelect').value);
            const assignmentType = document.getElementById('manualAssignmentType').value;
            const assignmentTitle = document.getElementById('manualAssignmentTitle').value.trim();
            const dueDate = document.getElementById('manualDueDate').value;
            const dueTime = document.getElementById('manualDueTime').value;
            const subTasks = document.getElementById('manualSubTasks').value;

            btn.disabled = true;
            btn.innerHTML = '<i class="ph ph-circle-notch animate-spin"></i> Creating...';

            try {
                const res = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'addAssignment',
                        assignmentTitle,
                        courseID,
                        dueDate,
                        dueTime,
                        taskStatus: 'Not Started',
                        assignmentType,
                        subTasks
                    })
                });
                const data = await res.json();
                if (!data.success) throw new Error(data.error || 'Failed to create assessment.');

                showNotification('Assessment created successfully.', 'success');
                closeModal('addAssignmentModal');
                setTimeout(() => reloadAndFocus(data.assignmentID), 900);
            } catch (err) {
                showNotification(err.message || 'Failed to create assessment.', 'error');
                btn.disabled = false;
                btn.innerHTML = '<i class="ph-bold ph-plus"></i> Create Assessment';
            }
        }

        // --- EDIT ASSIGNMENT MODAL LOGIC ---
        function openEditAssignment(assignmentID) {
            const assignment = existingAssignments.find(a => a.assignmentID == assignmentID);
            if (!assignment) return;
            document.getElementById('editAssignmentID').value = assignmentID;
            document.getElementById('editAssignmentTitle').value = assignment.assignmentTitle;
            document.getElementById('editAssignmentType').value = assignment.assignmentType || 'Assignment';
            document.getElementById('editDueDate').value = assignment.dueDate;

            if (document.getElementById('editDueTime')) {
                document.getElementById('editDueTime').value = assignment.dueTime || '23:59';
            }
            
            // Convert subtasks array to multiline string format for textarea
            const subtaskLines = (assignment.subTasks || []).map(st => (st.isCompleted ? '[x] ' : '[ ] ') + st.subTaskDescription);
            document.getElementById('editSubTasks').value = subtaskLines.join('\n');
            
            openModal('editAssignmentModal');
        }

        async function handleEditAssignment(e) {
            e.preventDefault();
            const btn = document.getElementById('editAssignmentBtn');
            const assignmentID = document.getElementById('editAssignmentID').value;
            const title = document.getElementById('editAssignmentTitle').value;
            const assignmentType = document.getElementById('editAssignmentType').value;
            const dueDate = document.getElementById('editDueDate').value;
            const dueTime = document.getElementById('editDueTime') ? document.getElementById('editDueTime').value : '';
            const subTasksText = document.getElementById('editSubTasks').value;

            // Parse text lines to temp objects to calculate status
            const tempSubtasks = subTasksText.split('\n').map(l => l.trim()).filter(l => l.length > 0).map(line => {
                const isComp = /^\[(x|X)\]/.test(line);
                return { isCompleted: isComp };
            });

            const assignment = existingAssignments.find(a => a.assignmentID == assignmentID);
            const taskStatus = calculateTaskStatus(tempSubtasks, dueDate, assignment ? assignment.taskStatus : 'Not Started');

            btn.innerText = 'Saving...';
            btn.disabled = true;

            try {
                const response = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        action: 'updateAssignment',
                        assignmentID: parseInt(assignmentID),
                        assignmentTitle: title, 
                        assignmentType: assignmentType,
                        dueDate: dueDate, 
                        dueTime: dueTime,
                        subTasks: subTasksText, 
                        taskStatus: taskStatus
                    })
                });
                const data = await response.json();
                
                if (!data.success) throw new Error(data.error || 'Failed to update assessment');
                
                showNotification('Assessment updated successfully.', 'success');
                closeModal('editAssignmentModal');
                setTimeout(() => reloadAndFocus(assignmentID), 1500);

            } catch (err) {
                showNotification(err.message || 'Error updating assessment', 'error');
                btn.innerText = 'Save Changes';
                btn.disabled = false;
            }
        }

        // --- DELETE CONFIRMATION MODAL LOGIC ---
        window.pendingDeleteAssignment = null;

        function deleteAssignment(assignmentID) {
            window.pendingDeleteAssignment = assignmentID;
            document.getElementById('deleteConfirmMessage').innerText = 'Are you sure you want to delete this assessment?';
            openModal('deleteConfirmModal');
        }

        document.getElementById('confirmDeleteBtn').addEventListener('click', async function() {
            const assignmentID = window.pendingDeleteAssignment;
            if (!assignmentID) return;
            
            closeModal('deleteConfirmModal');
            const btn = document.getElementById('confirmDeleteBtn');
            btn.innerText = 'Deleting...';
            btn.disabled = true;

            try {
                const response = await fetch('assignments.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'deleteAssignment', assignmentID: parseInt(assignmentID) })
                });
                const data = await response.json();
                if (!data.success) throw new Error(data.error || 'Failed to delete assessment');
                
                showNotification('Assessment deleted successfully.', 'success');
                setTimeout(() => location.reload(), 1500); 
            } catch (err) {
                showNotification(err.message || 'Error deleting assessment', 'error');
                btn.innerText = 'Delete';
                btn.disabled = false;
            } finally {
                window.pendingDeleteAssignment = null;
            }
        });

        document.addEventListener("DOMContentLoaded", function() {
            const urlParams = new URLSearchParams(window.location.search);
            const focusParam = urlParams.get('focus');
            const openEditAfterFocus = urlParams.get('edit') === '1';

            // ?focus=<assignmentID> (from a notification or after saving) jumps to that assignment
            if (focusFromUrl('assignment-')) {
                // ?edit=1: a PDF had no due date, so open the edit form to set it
                if (openEditAfterFocus && typeof openEditAssignment === 'function') {
                    setTimeout(() => {
                        openEditAssignment(parseInt(focusParam, 10));
                        const dateInput = document.getElementById('editDueDate');
                        if (dateInput) dateInput.focus();
                    }, 900);
                }
                return;
            }
            const filterParam = urlParams.get('filter');
            if (filterParam) {
                triggerFilterByName(filterParam);
            }
        });
    </script>
</body>
</html>