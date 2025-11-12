<?php
// index.php
// Passport Data Extraction - single file system
// রাখো: passport_reader/index.php
// দরকারি ফোল্ডার: passport_reader/bin/windows/gswin64c.exe  এবং passport_reader/uploads/

ini_set('display_errors', 1);
error_reporting(E_ALL);

// ----------------- CONFIG -----------------
$uploadDir = 'uploads' . DIRECTORY_SEPARATOR; // relative to this file
$maxFileSize = 5 * 1024 * 1024; // 5 MB
$allowedImageExt = ['jpg', 'jpeg', 'png'];
$allowedMime = [
    'image/jpeg',
    'image/png',
    'application/pdf'
];
// Gemini API Key placeholder
$apiKey = 'YOUR_GEMINI_API_KEY_HERE';

// Ghostscript executable path (change if using linux)
$pathToConverter = __DIR__ . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'windows' . DIRECTORY_SEPARATOR . 'gswin64c.exe';
if (!file_exists($pathToConverter)) {
    // try 32-bit name
    $pathToConverter = __DIR__ . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'windows' . DIRECTORY_SEPARATOR . 'gswin32c.exe';
}

// output format for gs (we will use -dFirstPage=1 -dLastPage=N when needed)
$outputFormat = ' -sDEVICE=jpeg -dTextAlphaBits=4 -r300 -dNOPAUSE -dBATCH -sOutputFile=%s -f %s ';

// ----------------- HELPERS -----------------
function safeName($name)
{
    // make filename safe
    $name = preg_replace('/[^\w\.\-]+/u', '_', $name);
    return $name;
}

function deleteDirectory($dir)
{
    if (!is_dir($dir)) return false;
    $files = array_diff(scandir($dir), array('.', '..'));
    foreach ($files as $file) {
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        is_dir($path) ? deleteDirectory($path) : @unlink($path);
    }
    return @rmdir($dir);
}

function getWebPath($filePath)
{
    // Return a web-accessible relative path for files inside this project
    // Assumes files are under the project root and script is in project root
    $real = realpath($filePath);
    $root = realpath(__DIR__);
    if (!$real || !$root) return null;
    if (str_starts_with($real, $root)) {
        $rel = substr($real, strlen($root));
        $rel = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', $rel), '/');
        return $rel;
    }
    return null;
}

function isAllowedMime($mime)
{
    global $allowedMime;
    return in_array($mime, $allowedMime);
}

function respondJson($payload)
{
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// ensure upload dir exists
if (!is_dir($uploadDir)) {
    @mkdir($uploadDir, 0777, true);
}

// ----------------- ACTION HANDLER -----------------
$action = $_POST['action'] ?? $_GET['action'] ?? '';

if ($action) {
    // always return JSON for AJAX actions
    switch ($action) {
        // ---------------- UPLOAD ----------------
        case 'upload':
            if (!isset($_FILES['userFile'])) {
                respondJson(['status' => 'error', 'message' => 'কোনো ফাইল আপলোড হয়নি।']);
            }

            $file = $_FILES['userFile'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                respondJson(['status' => 'error', 'message' => 'ফাইল আপলোডে ত্রুটি: ' . $file['error']]);
            }

            if ($file['size'] > $GLOBALS['maxFileSize']) {
                respondJson(['status' => 'error', 'message' => 'ফাইল সাইজ 5MB এর বেশি হতে পারবে না।']);
            }

            $tmpPath = $file['tmp_name'];
            $mime = mime_content_type($tmpPath);
            if (!isAllowedMime($mime)) {
                respondJson(['status' => 'error', 'message' => 'অবৈধ ফাইল টাইপ। শুধুমাত্র ইমেজ এবং PDF অনুমোদিত।']);
            }

            $origName = basename($file['name']);
            $origNameSafe = safeName(pathinfo($origName, PATHINFO_FILENAME));
            $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

            if ($mime === 'application/pdf') {
                // create folder for this PDF
                $folderName = $origNameSafe . '_' . time();
                $targetFolder = $uploadDir . $folderName . DIRECTORY_SEPARATOR;
                if (!@mkdir($targetFolder, 0777, true)) {
                    respondJson(['status' => 'error', 'message' => 'ফোল্ডার তৈরি করতে ব্যর্থ। পার্মিশন চেক করো।']);
                }
                $targetFile = $targetFolder . $origNameSafe . '.' . $ext;
                if (!move_uploaded_file($tmpPath, $targetFile)) {
                    deleteDirectory($targetFolder);
                    respondJson(['status' => 'error', 'message' => 'PDF ফাইল মুভ করতে ব্যর্থ।']);
                }

                // try to convert each page to jpeg using Ghostscript
                if (!file_exists($pathToConverter) || !is_executable($pathToConverter)) {
                    respondJson([
                        'status' => 'warning',
                        'message' => 'PDF আপলোড হয়েছে। তবে Ghostscript executable পাওয়া যায়নি, কনভার্সন করা যায়নি।',
                        'folder' => $folderName
                    ]);
                } else {
                    // Output pattern: page_001.jpg, page_002.jpg ...
                    $outputPattern = $targetFolder . '/page_%03d.jpg';
                    $escapedOutput = escapeshellarg($outputPattern);
                    $escapedInput = escapeshellarg($targetFile);

                    // Ghostscript command: -dFirstPage=1 -dLastPage=<total_pages>
                    // আমরা -dFirstPage=1 দিয়ে সব পেইজকে শুরু থেকে নিতে বলছি, -dBATCH & -dNOPAUSE থাকছে
                    $cmd = escapeshellcmd($pathToConverter) .
                        " -dNOPAUSE -dBATCH -sDEVICE=jpeg -r150 -sOutputFile={$escapedOutput} {$escapedInput}";

                    // Execute
                    exec($cmd . ' 2>&1', $outputLog, $returnCode);

                    if ($returnCode === 0) {
                        respondJson([
                            'status' => 'success',
                            'message' => 'PDF থেকে সব পেইজ JPEG আকারে কনভার্ট হয়েছে।',
                            'folder' => $targetFolder
                        ]);
                    } else {
                        respondJson([
                            'status' => 'error',
                            'message' => 'PDF কনভার্সন ব্যর্থ হয়েছে।',
                            'log' => $outputLog
                        ]);
                    }
                }
            } else {
                // image file - store directly in uploads root
                $unique = time() . '_' . bin2hex(random_bytes(4));
                $newName = $origNameSafe . '_' . $unique . '.' . $ext;
                $targetPath = $uploadDir . $newName;
                if (!move_uploaded_file($tmpPath, $targetPath)) {
                    respondJson(['status' => 'error', 'message' => 'ইমেজ সংরক্ষণে ব্যর্থ।']);
                }
                // success
                respondJson(['status' => 'success', 'message' => 'ইমেজ সফলভাবে আপলোড হয়েছে।', 'file' => $newName]);
            }
            break;

        // ---------------- LIST ----------------
        case 'list':
            $items = [];
            // list files in uploads root and directories
            $all = glob($uploadDir . '*', GLOB_NOSORT);
            foreach ($all as $path) {
                $name = basename($path);
                if (is_dir($path)) {
                    // folder (likely from PDF)
                    // find preview (first jpg inside)
                    $preview = null;
                    $files = glob($path . DIRECTORY_SEPARATOR . '*');
                    foreach ($files as $f) {
                        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                        if (in_array($ext, $allowedImageExt)) {
                            $preview = getWebPath($f);
                            break;
                        }
                    }
                    $items[] = [
                        'type' => 'folder',
                        'name' => $name,
                        'webPath' => getWebPath($path),
                        'preview' => $preview,
                        'created_at' => date('Y-m-d H:i:s', filemtime($path))
                    ];
                } else {
                    // file (image)
                    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                    if (in_array($ext, $allowedImageExt)) {
                        $items[] = [
                            'type' => 'file',
                            'name' => $name,
                            'webPath' => getWebPath($path),
                            'preview' => getWebPath($path),
                            'created_at' => date('Y-m-d H:i:s', filemtime($path))
                        ];
                    } else {
                        // ignore other file types in root
                    }
                }
            }
            // sort by created_at desc
            usort($items, function ($a, $b) {
                return strcmp($b['created_at'], $a['created_at']);
            });
            respondJson(['status' => 'success', 'files' => $items]);
            break;

        // ---------------- LIST FOLDER CONTENTS ----------------
        case 'list_folder':
            $folder = $_GET['folder'] ?? '';
            $folderSafe = basename($folder);
            $full = $uploadDir . $folderSafe;
            if (!is_dir($full)) {
                respondJson(['status' => 'error', 'message' => 'ফোল্ডার পাওয়া যায়নি।']);
            }
            $files = [];
            $all = glob($full . DIRECTORY_SEPARATOR . '*');
            foreach ($all as $f) {
                $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
                if (in_array($ext, $allowedImageExt)) {
                    $files[] = [
                        'name' => basename($f),
                        'webPath' => getWebPath($f),
                        'created_at' => date('Y-m-d H:i:s', filemtime($f))
                    ];
                } elseif ($ext === 'pdf') {
                    // also show pdf if present
                    $files[] = [
                        'name' => basename($f),
                        'webPath' => getWebPath($f),
                        'created_at' => date('Y-m-d H:i:s', filemtime($f)),
                        'is_pdf' => true
                    ];
                }
            }
            usort($files, function ($a, $b) {
                return strcmp($b['created_at'], $a['created_at']);
            });
            respondJson(['status' => 'success', 'files' => $files, 'folder' => $folderSafe]);
            break;

        // ---------------- DELETE ----------------
        case 'delete':
            $target = $_POST['target'] ?? '';
            if (!$target) respondJson(['status' => 'error', 'message' => 'টার্গেট নির্দিষ্ট করা হয়নি।']);
            // We allow deleting either a file in uploads root or a folder inside uploads
            $targetBase = basename($target);
            $fullFile = $uploadDir . $targetBase;
            if (is_dir($fullFile)) {
                $ok = deleteDirectory($fullFile);
                if ($ok) respondJson(['status' => 'success', 'message' => 'ফোল্ডার সফলভাবে মুছে ফেলা হয়েছে।']);
                else respondJson(['status' => 'error', 'message' => 'ফোল্ডার মুছে ফেলা যায়নি। পার্মিশন চেক করো।']);
            } elseif (is_file($fullFile)) {
                if (@unlink($fullFile)) respondJson(['status' => 'success', 'message' => 'ফাইল সফলভাবে মুছে ফেলা হয়েছে।']);
                else respondJson(['status' => 'error', 'message' => 'ফাইল মুছে ফেলা যায়নি।']);
            } else {
                respondJson(['status' => 'error', 'message' => 'ফাইল/ফোল্ডার পাওয়া যায়নি।']);
            }
            break;

        // ---------------- EXTRACT (Gemini) ----------------
        case 'extract':
            $filePath = $_POST['filePath'] ?? '';
            if (!$filePath) respondJson(['status' => 'error', 'message' => 'ফাইল পথ নির্দিষ্ট করা হয়নি।']);
            // make sure it's inside uploads
            $real = realpath($filePath);
            $uploadsReal = realpath($uploadDir);
            if (!$real || !$uploadsReal || !str_starts_with($real, $uploadsReal)) {
                respondJson(['status' => 'error', 'message' => 'অবৈধ ফাইল পথ।']);
            }
            if (!file_exists($real)) respondJson(['status' => 'error', 'message' => 'ফাইল পাওয়া যায়নি।']);

            if ($apiKey === 'YOUR_GEMINI_API_KEY_HERE') {
                respondJson(['status' => 'error', 'message' => 'Gemini API Key সেট করা নেই। দয়া করে $apiKey পরিবর্তন করো।']);
            }

            // prepare fields and prompt
            $fields = [
                "surname",
                "given_name",
                "passport_number",
                "date_of_birth",
                "place_of_birth",
                "date_of_issue",
                "date_of_expiry",
                "sex",
                "personal_no",
                "fathers_name",
                "mothers_name",
                "permanant_address_line1",
                "permanant_address_postalcode",
                "permanant_address_district",
                "spouse_name"
            ];

            $prompt = "You are an expert passport data extractor. Return ONLY a single valid JSON object with exactly these keys (use empty string if missing): " . json_encode($fields) . ". Do not include any extra text.";

            $fileData = file_get_contents($real);
            $mimeType = mime_content_type($real);

            $request = [
                'contents' => [[
                    'parts' => [
                        ['text' => $prompt],
                        ['inlineData' => [
                            'mimeType' => $mimeType,
                            'data' => base64_encode($fileData)
                        ]]
                    ]
                ]]
            ];

            $ch = curl_init("https://generativelanguage.googleapis.com/v1/models/gemini-2.5-flash:generateContent?key=" . urlencode($apiKey));
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($request));
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_TIMEOUT, 60); // may adjust

            $apiResp = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($httpCode !== 200) {
                respondJson(['status' => 'error', 'message' => 'Gemini API ত্রুটি। HTTP: ' . $httpCode, 'curl_error' => $curlErr, 'api_response' => $apiResp]);
            }

            $data = json_decode($apiResp, true);
            // try to extract text content
            $extractedText = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if (!$extractedText) {
                respondJson(['status' => 'error', 'message' => 'Gemini থেকে কোন টেক্সট পাওয়া যায়নি।', 'raw' => $data]);
            }

            // remove ```json fences if present
            $clean = preg_replace('/```(?:json)?\s*/i', '', $extractedText);
            $clean = preg_replace('/\s*```$/', '', $clean);
            $json = null;
            $decoded = json_decode(trim($clean), true);
            if (json_last_error() === JSON_ERROR_NONE) {
                respondJson(['status' => 'success', 'extracted_data' => $decoded, 'raw_text' => $extractedText]);
            } else {
                // try to find first {...} block
                if (preg_match('/\{.*\}/s', $clean, $m)) {
                    $try = json_decode($m[0], true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        respondJson(['status' => 'success', 'extracted_data' => $try, 'raw_text' => $extractedText]);
                    }
                }
                respondJson(['status' => 'warning', 'message' => 'Gemini থেকে প্রাপ্ত উত্তর JSON পার্স করা যায়নি।', 'raw_text' => $extractedText]);
            }

            break;

        default:
            respondJson(['status' => 'error', 'message' => 'অজানা অ্যাকশন।']);
    }

    // end action handler
}

// ----------------- HTML / UI -----------------
?>
<!doctype html>
<html lang="bn">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Passport Data Extraction System</title>
    <style>
        body {
            font-family: system-ui, -apple-system, Segoe UI, Roboto, 'Helvetica Neue', Arial;
            background: #f5f7fb;
            color: #222;
            margin: 0;
            padding: 20px
        }

        .container {
            max-width: 1100px;
            margin: 0 auto;
            background: #fff;
            padding: 22px;
            border-radius: 8px;
            box-shadow: 0 6px 24px rgba(0, 0, 0, 0.06)
        }

        h1 {
            color: #0b61d6;
            margin: 0 0 10px
        }

        .controls {
            display: flex;
            gap: 10px;
            align-items: center;
            margin-bottom: 18px
        }

        button {
            padding: 8px 12px;
            border: 0;
            border-radius: 6px;
            background: #0b61d6;
            color: #fff;
            cursor: pointer
        }

        .btn-danger {
            background: #dc3545
        }

        .btn-alt {
            background: #17a2b8
        }

        .small {
            font-size: 13px;
            color: #666
        }

        .drop {
            border: 2px dashed #0b61d6;
            padding: 28px;
            text-align: center;
            border-radius: 8px;
            background: #eef6ff;
            color: #0b61d6;
            cursor: pointer;
            position: relative
        }

        #userFile {
            position: absolute;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer
        }

        .list {
            margin-top: 18px
        }

        .item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border: 1px solid #eceef2;
            padding: 10px;
            border-radius: 8px;
            margin-bottom: 8px;
            background: #fafcff
        }

        .left {
            display: flex;
            align-items: center;
            gap: 12px
        }

        .thumb {
            width: 56px;
            height: 48px;
            object-fit: cover;
            border-radius: 6px;
            border: 1px solid #ddd
        }

        .meta {
            font-size: 13px
        }

        .actions {
            display: flex;
            gap: 8px
        }

        .message {
            padding: 10px;
            border-radius: 6px;
            margin-bottom: 10px;
            display: none
        }

        .message.success {
            background: #e6ffed;
            color: #075a2a;
            border: 1px solid #c3f0d1
        }

        .message.error {
            background: #ffe6e6;
            color: #7a1a1a;
            border: 1px solid #f3c7c7
        }

        /* modal */
        .modal {
            display: none;
            position: fixed;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.6);
            z-index: 9999;
            align-items: center;
            justify-content: center
        }

        .modal-inner {
            background: #fff;
            width: 95%;
            max-width: 1100px;
            border-radius: 8px;
            padding: 18px;
            display: flex;
            gap: 16px
        }

        .modal-left {
            flex: 1
        }

        .modal-right {
            flex: 1
        }

        .modal img {
            max-width: 100%;
            border-radius: 6px;
            border: 1px solid #ddd
        }

        .field {
            margin-bottom: 8px
        }

        .field input,
        .field textarea {
            width: 100%;
            padding: 8px;
            border: 1px solid #ddd;
            border-radius: 4px
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px
        }

        a.folder-link {
            color: #0b61d6;
            text-decoration: underline;
            cursor: pointer
        }
    </style>
</head>

<body>
    <div class="container">
        <div class="topbar">
            <h1>পাসপোর্ট ডেটা এক্সট্র্যাকশন 🛂</h1>
            <div class="small">Max file size: 5MB — PDF or Image (jpg/png)</div>
        </div>

        <div id="message" class="message"></div>

        <div class="controls">
            <button id="toggleUpload">➕ Add New</button>
            <div style="flex:1"></div>
            <button id="refreshBtn">🔄 Refresh List</button>
        </div>

        <div id="uploadArea" style="display:none;margin-bottom:14px">
            <div class="drop" id="dropArea">
                ফাইল ড্র্যাগ করে রাখো অথবা ক্লিক করে সিলেক্ট করো (Image/PDF)
                <input type="file" id="userFile" accept="image/*,application/pdf">
            </div>
            <div style="text-align:right;margin-top:8px">
                <button id="uploadBtn" style="background:#28a745" disabled>আপলোড করুন</button>
            </div>
        </div>

        <hr>

        <h3>Uploaded Items</h3>
        <div id="list" class="list">
            লোড হচ্ছে...
        </div>
    </div>

    <!-- Modal -->
    <div id="extractModal" class="modal">
        <div class="modal-inner" role="dialog" aria-modal="true">
            <div style="flex-basis:100%;display:flex;justify-content:space-between;align-items:center;margin-bottom:6px">
                <h3 style="margin:0">ডেটা এক্সট্র্যাকশন</h3>
                <div><button id="closeModal" class="btn-danger">✕ Close</button></div>
            </div>
            <div style="display:flex;gap:12px;width:100%">
                <div class="modal-left">
                    <h4>Image / Document</h4>
                    <img id="modalImage" src="" alt="preview">
                    <p id="pdfNote" style="color:#b33;display:none;margin-top:6px">* এই ফাইলটি PDF; প্রিভিউ দেখানো হচ্ছে না অথবা কনভার্ট করা নেই।</p>
                </div>
                <div class="modal-right">
                    <h4>Extracted Fields</h4>
                    <form id="extractionForm">
                        <div class="field"><label>Surname</label><input type="text" id="surname" name="surname"></div>
                        <div class="field"><label>Given Name</label><input type="text" id="given_name" name="given_name"></div>
                        <div class="field"><label>Passport Number</label><input type="text" id="passport_number" name="passport_number"></div>
                        <div class="field"><label>Date of Birth (YYYY-MM-DD)</label><input id="date_of_birth" name="date_of_birth"></div>
                        <div class="field"><label>Place of Birth</label><input id="place_of_birth" name="place_of_birth"></div>
                        <div class="field"><label>Date of Issue</label><input id="date_of_issue" name="date_of_issue"></div>
                        <div class="field"><label>Date of Expiry</label><input id="date_of_expiry" name="date_of_expiry"></div>
                        <div class="field"><label>Sex</label><input id="sex" name="sex"></div>
                        <div class="field"><label>Personal No</label><input id="personal_no" name="personal_no"></div>
                        <div class="field"><label>Father's Name</label><input id="fathers_name" name="fathers_name"></div>
                        <div class="field"><label>Mother's Name</label><input id="mothers_name" name="mothers_name"></div>
                        <div class="field"><label>Permanent Address Line1</label><input id="permanant_address_line1" name="permanant_address_line1"></div>
                        <div class="field"><label>Postal Code</label><input id="permanant_address_postalcode" name="permanant_address_postalcode"></div>
                        <div class="field"><label>District</label><input id="permanant_address_district" name="permanant_address_district"></div>
                        <div class="field"><label>Spouse Name</label><input id="spouse_name" name="spouse_name"></div>

                        <div style="margin-top:8px;display:flex;gap:8px">
                            <button id="saveBtn" type="button">🔒 Save Locally (disabled)</button>
                            <button id="rawBtn" type="button" class="btn-alt">Show Raw Response</button>
                        </div>
                        <div style="margin-top:8px">
                            <label>Raw Gemini Output</label>
                            <textarea id="rawOutput" rows="6" style="width:100%;background:#f5f6f8;padding:8px" readonly></textarea>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
        const toggleUpload = document.getElementById('toggleUpload');
        const uploadArea = document.getElementById('uploadArea');
        const userFile = document.getElementById('userFile');
        const dropArea = document.getElementById('dropArea');
        const uploadBtn = document.getElementById('uploadBtn');
        const msg = document.getElementById('message');
        const refreshBtn = document.getElementById('refreshBtn');
        const listEl = document.getElementById('list');
        const extractModal = document.getElementById('extractModal');
        const modalImage = document.getElementById('modalImage');
        const pdfNote = document.getElementById('pdfNote');
        const rawOutput = document.getElementById('rawOutput');
        const rawBtn = document.getElementById('rawBtn');
        const closeModal = document.getElementById('closeModal');

        // toggle upload area
        toggleUpload.addEventListener('click', () => {
            uploadArea.style.display = uploadArea.style.display === 'none' ? 'block' : 'none';
        });

        // drag & drop highlight
        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(ev => {
            dropArea.addEventListener(ev, (e) => {
                e.preventDefault();
                e.stopPropagation();
            });
        });
        ['dragenter', 'dragover'].forEach(ev => dropArea.addEventListener(ev, () => dropArea.style.background = '#dceeff'));
        ['dragleave', 'drop'].forEach(ev => dropArea.addEventListener(ev, () => dropArea.style.background = ''));

        dropArea.addEventListener('drop', (e) => {
            const files = e.dataTransfer.files;
            if (files.length) userFile.files = files;
            handleFiles(files);
        });

        userFile.addEventListener('change', (e) => {
            handleFiles(e.target.files);
        });

        function showMessage(type, text) {
            msg.className = 'message ' + (type || '');
            msg.innerText = text;
            msg.style.display = 'block';
            setTimeout(() => msg.style.display = 'none', 7000);
        }

        function handleFiles(files) {
            if (!files || files.length === 0) {
                uploadBtn.disabled = true;
                return;
            }
            const f = files[0];
            if (f.size > (5 * 1024 * 1024)) {
                showMessage('error', 'ফাইল সাইজ 5MB এর বেশি হতে পারে না।');
                userFile.value = '';
                uploadBtn.disabled = true;
                return;
            }
            uploadBtn.disabled = false;
            uploadBtn.textContent = f.type === 'application/pdf' ? 'Upload & Convert (PDF)' : 'Upload Image';
        }

        uploadBtn.addEventListener('click', () => {
            if (!userFile.files || userFile.files.length === 0) {
                showMessage('error', 'ফাইল সিলেক্ট করো');
                return;
            }
            uploadBtn.disabled = true;
            uploadBtn.textContent = 'Processing...';
            const fd = new FormData();
            fd.append('action', 'upload');
            fd.append('userFile', userFile.files[0]);

            fetch(location.pathname, {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json())
                .then(data => {
                    if (data.status === 'success') {
                        showMessage('success', data.message || 'সফলভাবে আপলোড হয়েছে');
                    } else if (data.status === 'warning') {
                        showMessage('error', data.message || 'ওয়ার্নিং: ' + (data.message || ''));
                    } else {
                        showMessage('error', data.message || 'আপলোডে সমস্যা হয়েছে');
                    }
                    userFile.value = '';
                    uploadBtn.disabled = false;
                    uploadBtn.textContent = 'আপলোড করুন';
                    fetchList();
                }).catch(err => {
                    console.error(err);
                    showMessage('error', 'সার্ভার সংযোগে সমস্যা');
                    uploadBtn.disabled = false;
                    uploadBtn.textContent = 'আপলোড করুন';
                });
        });

        // refresh
        refreshBtn.addEventListener('click', fetchList);

        function fetchList() {
            listEl.innerHTML = 'লোড হচ্ছে...';
            fetch(location.pathname + '?action=list')
                .then(r => r.json())
                .then(data => {
                    if (data.status !== 'success') {
                        listEl.innerHTML = '<div style="color:#b33">ফাইল লোড করা যায়নি</div>';
                        return;
                    }
                    const items = data.files || [];
                    if (items.length === 0) {
                        listEl.innerHTML = '<div class="small">কোনো ফাইল আপলোড করা হয়নি।</div>';
                        return;
                    }
                    listEl.innerHTML = '';
                    items.forEach(it => {
                        const div = document.createElement('div');
                        div.className = 'item';

                        const left = document.createElement('div');
                        left.className = 'left';
                        const thumb = document.createElement('img');
                        thumb.className = 'thumb';
                        thumb.src = it.preview ? it.preview : (it.type === 'folder' ? 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" width="56" height="48"><rect width="56" height="48" rx="6" fill="%23eef"/></svg>' : '');
                        thumb.alt = it.name;

                        const meta = document.createElement('div');
                        meta.className = 'meta';
                        meta.innerHTML = `<strong>${it.name}</strong><br><span class="small">${it.created_at} • ${it.type === 'folder' ? 'PDF Folder':'Image'}</span>`;

                        left.appendChild(thumb);
                        left.appendChild(meta);

                        const actions = document.createElement('div');
                        actions.className = 'actions';
                        // view / open
                        if (it.type === 'folder') {
                            const openBtn = document.createElement('button');
                            openBtn.textContent = 'Open';
                            openBtn.addEventListener('click', () => openFolder(it.name));
                            actions.appendChild(openBtn);
                            // preview (first image) and extract available if preview exists
                            if (it.preview) {
                                const viewBtn = document.createElement('button');
                                viewBtn.textContent = 'View';
                                viewBtn.addEventListener('click', () => openExtract(it.preview, true));
                                const extBtn = document.createElement('button');
                                extBtn.textContent = 'Extract';
                                extBtn.className = 'btn-alt';
                                extBtn.addEventListener('click', () => openExtract(it.preview, true));
                                actions.appendChild(viewBtn);
                                actions.appendChild(extBtn);
                            } else {
                                const note = document.createElement('span');
                                note.className = 'small';
                                note.style.marginRight = '8px';
                                note.textContent = '(No preview)';
                                actions.appendChild(note);
                            }
                        } else {
                            const viewBtn = document.createElement('button');
                            viewBtn.textContent = 'View';
                            viewBtn.addEventListener('click', () => openExtract(it.webPath, false));
                            const extBtn = document.createElement('button');
                            extBtn.textContent = 'Extract';
                            extBtn.className = 'btn-alt';
                            extBtn.addEventListener('click', () => openExtract(it.webPath, false));
                            actions.appendChild(viewBtn);
                            actions.appendChild(extBtn);
                        }

                        const delBtn = document.createElement('button');
                        delBtn.textContent = 'Delete';
                        delBtn.className = 'btn-danger';
                        delBtn.addEventListener('click', () => {
                            if (!confirm('Are you sure to delete "' + it.name + '" ?')) return;
                            const fd = new FormData();
                            fd.append('action', 'delete');
                            fd.append('target', it.name);
                            fetch(location.pathname, {
                                    method: 'POST',
                                    body: fd
                                })
                                .then(r => r.json()).then(d => {
                                    if (d.status === 'success') showMessage('success', d.message || 'Deleted');
                                    else showMessage('error', d.message || 'Delete failed');
                                    fetchList();
                                }).catch(e => {
                                    console.error(e);
                                    showMessage('error', 'Delete error');
                                });
                        });
                        actions.appendChild(delBtn);

                        div.appendChild(left);
                        div.appendChild(actions);
                        listEl.appendChild(div);
                    });
                }).catch(err => {
                    console.error(err);
                    listEl.innerHTML = '<div style="color:#b33">লোড ত্রুটি</div>';
                });
        }

        function openFolder(folderName) {
            // fetch folder contents and show simple list in modal-like alert or replace list
            fetch(location.pathname + '?action=list_folder&folder=' + encodeURIComponent(folderName))
                .then(r => r.json()).then(data => {
                    if (data.status !== 'success') {
                        showMessage('error', 'ফোল্ডার লোড করা যায়নি');
                        return;
                    }
                    // show folder contents in list (replace)
                    const files = data.files || [];
                    if (files.length === 0) {
                        showMessage('error', 'ফোল্ডার খালি');
                        return;
                    }
                    // build mini view in a dialog - reuse list element
                    listEl.innerHTML = '<div style="margin-bottom:10px"><button onclick="fetchList()">🔙 Back to all</button> &nbsp; <strong>Folder: ' + data.folder + '</strong></div>';
                    files.forEach(f => {
                        const div = document.createElement('div');
                        div.className = 'item';
                        const left = document.createElement('div');
                        left.className = 'left';
                        const thumb = document.createElement('img');
                        thumb.className = 'thumb';
                        thumb.src = f.webPath;
                        thumb.alt = f.name;
                        const meta = document.createElement('div');
                        meta.className = 'meta';
                        meta.innerHTML = `<strong>${f.name}</strong><br><span class="small">${f.created_at}</span>`;
                        left.appendChild(thumb);
                        left.appendChild(meta);

                        const actions = document.createElement('div');
                        actions.className = 'actions';
                        const viewBtn = document.createElement('button');
                        viewBtn.textContent = 'View';
                        viewBtn.addEventListener('click', () => openExtract(f.webPath, false));
                        const extBtn = document.createElement('button');
                        extBtn.textContent = 'Extract';
                        extBtn.className = 'btn-alt';
                        extBtn.addEventListener('click', () => openExtract(f.webPath, false));
                        const delBtn = document.createElement('button');
                        delBtn.textContent = 'Delete';
                        delBtn.className = 'btn-danger';
                        delBtn.addEventListener('click', () => {
                            if (!confirm('Delete ' + f.name + ' ?')) return;
                            const fd = new FormData();
                            fd.append('action', 'delete');
                            fd.append('target', data.folder + '/' + f.name);
                            fetch(location.pathname, {
                                method: 'POST',
                                body: fd
                            }).then(r => r.json()).then(d => {
                                showMessage(d.status === 'success' ? 'success' : 'error', d.message);
                                openFolder(data.folder);
                            });
                        });
                        actions.appendChild(viewBtn);
                        actions.appendChild(extBtn);
                        actions.appendChild(delBtn);
                        div.appendChild(left);
                        div.appendChild(actions);
                        listEl.appendChild(div);
                    });
                });
        }

        function openExtract(webPath, isPdfPreview) {
            // webPath is relative path to file
            modalImage.src = webPath;
            pdfNote.style.display = isPdfPreview ? 'block' : 'none';
            rawOutput.value = 'Processing...';
            // show modal
            extractModal.style.display = 'flex';
            // call extract endpoint with server-side file path: we need to pass real FS path
            // The server expects 'filePath' to be real path — but to avoid leaking, we pass the webPath and server will resolve
            // Build server file path by prepending current directory
            const serverPath = './' + webPath;
            const fd = new FormData();
            fd.append('action', 'extract');
            fd.append('filePath', serverPath);
            fetch(location.pathname, {
                    method: 'POST',
                    body: fd
                })
                .then(r => r.json()).then(data => {
                    rawOutput.value = JSON.stringify(data, null, 2);
                    if (data.status === 'success' && data.extracted_data) {
                        const ex = data.extracted_data;
                        document.getElementById('surname').value = ex.surname || '';
                        document.getElementById('given_name').value = ex.given_name || '';
                        document.getElementById('passport_number').value = ex.passport_number || '';
                        document.getElementById('date_of_birth').value = ex.date_of_birth || '';
                        document.getElementById('place_of_birth').value = ex.place_of_birth || '';
                        document.getElementById('date_of_issue').value = ex.date_of_issue || '';
                        document.getElementById('date_of_expiry').value = ex.date_of_expiry || '';
                        document.getElementById('sex').value = ex.sex || '';
                        document.getElementById('personal_no').value = ex.personal_no || '';
                        document.getElementById('fathers_name').value = ex.fathers_name || '';
                        document.getElementById('mothers_name').value = ex.mothers_name || '';
                        document.getElementById('permanant_address_line1').value = ex.permanant_address_line1 || '';
                        document.getElementById('permanant_address_postalcode').value = ex.permanant_address_postalcode || '';
                        document.getElementById('permanant_address_district').value = ex.permanant_address_district || '';
                        document.getElementById('spouse_name').value = ex.spouse_name || '';
                    } else {
                        showMessage('error', data.message || 'Extraction failed or no JSON returned');
                    }
                }).catch(err => {
                    console.error(err);
                    rawOutput.value = 'Network / server error';
                    showMessage('error', 'Extraction error');
                });
        }

        closeModal.addEventListener('click', () => {
            extractModal.style.display = 'none';
        });

        // raw btn to expand raw (already visible)
        rawBtn.addEventListener('click', () => {
            alert(rawOutput.value);
        });

        // init
        fetchList();
    </script>
</body>

</html>