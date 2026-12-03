<?php
header('Content-Type: application/json');
$storageDir = __DIR__ . '/storage/';

if (!file_exists($storageDir)) {
    mkdir($storageDir, 0777, true);
}

// Captura a subpasta atual enviada pelo Frontend
$currentSubDir = isset($_GET['dir']) ? trim($_GET['dir'], '/') : '';
$targetDir = cleanPath($storageDir . $currentSubDir);

// Segurança básica para evitar Directory Traversal (../)
if (strpos($targetDir, $storageDir) !== 0) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Acesso negado."]);
    exit;
}

// --- Operação: Criar Nova Pasta ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['new_folder'])) {
    $folderName = basename($_POST['new_folder']);
    if (mkdir($targetDir . '/' . $folderName, 0777)) {
        echo json_encode(["success" => true]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Erro ao criar pasta."]);
    }
    exit;
}

// --- Operação: Upload de Arquivo ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file'])) {
    $file = $_FILES['file'];
    $dest = $targetDir . '/' . basename($file['name']);
    if (move_uploaded_file($file['tmp_name'], $dest)) {
        echo json_encode(["success" => true]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false]);
    }
    exit;
}

// --- Operação: Deletar Item (Arquivo ou Pasta) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['delete'])) {
    $itemName = basename($_GET['delete']);
    $itemToDelete = $targetDir . '/' . $itemName;
    
    if (file_exists($itemToDelete)) {
        if (is_dir($itemToDelete)) {
            if (deleteFolderRecursive($itemToDelete)) {
                echo json_encode(["success" => true]);
            } else {
                http_response_code(500);
                echo json_encode(["success" => false, "message" => "Falha ao apagar o diretório."]);
            }
        } else {
            if (unlink($itemToDelete)) {
                echo json_encode(["success" => true]);
            } else {
                http_response_code(500);
                echo json_encode(["success" => false, "message" => "Falha ao apagar o arquivo."]);
            }
        }
    } else {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Item não encontrado."]);
    }
    exit;
}

// --- Operação Padrão: Listar Conteúdo do Diretório ---
$items = [];
if (file_exists($targetDir) && $handle = opendir($targetDir)) {
    while (false !== ($entry = readdir($handle))) {
        if ($entry == "." || $entry == "..") continue;
        
        $fullPath = $targetDir . '/' . $entry;
        $isDir = is_dir($fullPath);
        
        $itemData = [
            "name" => $entry,
            "type" => $isDir ? "directory" : "file",
            "size" => $isDir ? "--" : formatSize(filesize($fullPath)),
            "category" => $isDir ? "Pasta" : getCategory($entry)
        ];
        $items[] = $itemData;
    }
    closedir($handle);
}

// Ordena colocando pastas primeiro
usort($items, function($a, $b) {
    if ($a['type'] === $b['type']) return strcasecmp($a['name'], $b['name']);
    return $a['type'] === 'directory' ? -1 : 1;
});

// --- CÁLCULO DE ARMAZENAMENTO COMPLETO ---
$maxStorageBytes = 64 * 1073741824; // Valor fallback caso o JSON falhe (64GB)
$configFile = __DIR__ . '/server_setup.json';
if (file_exists($configFile)) {
    $configData = json_decode(file_get_contents($configFile), true);
    if (isset($configData['max_server_storage'])) {
        $maxStorageBytes = parseStorageNotation($configData['max_server_storage']);
    }
}

$usedStorageBytes = getFolderSizeRecursive($storageDir);
$freeStorageBytes = max(0, $maxStorageBytes - $usedStorageBytes);
$usedPercentage = ($maxStorageBytes > 0) ? round(($usedStorageBytes / $maxStorageBytes) * 100, 2) : 0;

echo json_encode([
    "currentDir" => $currentSubDir, 
    "items" => $items,
    "storageInfo" => [
        "total" => formatSize($maxStorageBytes),
        "used" => formatSize($usedStorageBytes),
        "free" => formatSize($freeStorageBytes),
        "percentage" => min(100, $usedPercentage)
    ]
]);

// --- FUNÇÕES AUXILIARES ---
function cleanPath($path) { return str_replace(['//', '\\'], '/', $path); }

function formatSize($b) {
    if ($b >= 1073741824) return number_format($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 2) . ' KB';
    return $b . ' bytes';
}

function getCategory($n) {
    $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
    if (in_array($ext, ['pdf', 'doc', 'docx', 'txt'])) return 'Documentos';
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'gif'])) return 'Imagens';
    if (in_array($ext, ['zip', 'rar', '7z'])) return 'Compactados';
    if (in_array($ext, ['mp4', 'mkv', 'webm'])) return 'Vídeos';
    return 'Outros';
}

function deleteFolderRecursive($dir) {
    if (!file_exists($dir)) return true;
    if (!is_dir($dir)) return unlink($dir);
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        if (!deleteFolderRecursive($dir . DIRECTORY_SEPARATOR . $item)) return false;
    }
    return rmdir($dir);
}

// Retorna o tamanho total da pasta varrendo subpastas
function getFolderSizeRecursive($dir) {
    $size = 0;
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') continue;
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            $size += getFolderSizeRecursive($path);
        } else {
            $size += filesize($path);
        }
    }
    return $size;
}

// Converte strings tipo "64G", "1024M" em bytes numéricos puros
function parseStorageNotation($notation) {
    $number = (float)$notation;
    $unit = strtoupper(substr(preg_replace('/[^a-zA-Z]/', '', $notation), 0, 1));
    switch ($unit) {
        case 'G': return $number * 1073741824;
        case 'M': return $number * 1048576;
        case 'K': return $number * 1024;
        default: return $number;
    }
}