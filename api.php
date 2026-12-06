<?php
$storageDir = __DIR__ . '/storage/';

if (!file_exists($storageDir)) {
    mkdir($storageDir, 0777, true);
}

// Captura a subpasta atual enviada pelo Frontend
$currentSubDir = isset($_GET['dir']) ? trim($_GET['dir'], '/') : '';
$targetDir = cleanPath($storageDir . $currentSubDir);

// Segurança básica para evitar Directory Traversal (../)
if (strpos($targetDir, $storageDir) !== 0) {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Acesso negado."]);
    exit;
}

// --- Operação: Gerar Miniatura de Imagem (Retorna imagem binária, não JSON) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['thumbnail'])) {
    $fileName = basename($_GET['thumbnail']);
    $filePath = $targetDir . '/' . $fileName;

    if (file_exists($filePath) && getCategory($fileName) === 'Imagens') {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        
        // Se for SVG, entrega diretamente
        if ($ext === 'svg') {
            header('Content-Type: image/svg+xml');
            readfile($filePath);
            exit;
        }

        // Verifica se a extensão GD do PHP está ativa
        if (function_exists('imagecreatetruecolor')) {
            $info = @getimagesize($filePath);
            if ($info) {
                list($width, $height) = $info;
                $maxDim = 160;
                $srcImage = null;

                if ($ext === 'jpg' || $ext === 'jpeg') $srcImage = @imagecreatefromjpeg($filePath);
                elseif ($ext === 'png') $srcImage = @imagecreatefrompng($filePath);
                elseif ($ext === 'gif') $srcImage = @imagecreatefromgif($filePath);
                elseif ($ext === 'webp' && function_exists('imagecreatefromwebp')) $srcImage = @imagecreatefromwebp($filePath);

                if ($srcImage) {
                    $ratio = $width / $height;
                    if ($width > $height) {
                        $newWidth = $maxDim;
                        $newHeight = max(1, (int)($maxDim / $ratio));
                    } else {
                        $newHeight = $maxDim;
                        $newWidth = max(1, (int)($maxDim * $ratio));
                    }

                    $tmpImage = imagecreatetruecolor($newWidth, $newHeight);
                    
                    // Preserva transparência para PNG/WEBP/GIF
                    imagealphablending($tmpImage, false);
                    imagesavealpha($tmpImage, true);
                    
                    imagecopyresampled($tmpImage, $srcImage, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                    
                    header('Content-Type: image/jpeg');
                    header('Cache-Control: public, max-age=86400');
                    imagejpeg($tmpImage, null, 80);
                    imagedestroy($srcImage);
                    imagedestroy($tmpImage);
                    exit;
                }
            }
        }

        // Fallback: caso GD não esteja ativo, entrega a imagem original
        header('Content-Type: ' . mime_content_type($filePath));
        readfile($filePath);
        exit;
    }
    http_response_code(404);
    exit;
}

// A partir daqui todas as respostas são JSON
header('Content-Type: application/json');

// Upload maior que post_max_size
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_FILES) && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    http_response_code(413);
    echo json_encode(["success" => false, "message" => "Arquivo maior que o limite do servidor (post_max_size = " . ini_get('post_max_size') . ")."]);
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

// --- Operação: Renomear Item ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['old_name'], $_POST['new_name'])) {
    $oldName = basename($_POST['old_name']);
    $newName = basename($_POST['new_name']);
    
    $oldPath = $targetDir . '/' . $oldName;
    $newPath = $targetDir . '/' . $newName;

    if (file_exists($oldPath) && !file_exists($newPath)) {
        if (rename($oldPath, $newPath)) {
            echo json_encode(["success" => true]);
        } else {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Falha ao renomear o item."]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Item de origem não existe ou o novo nome já está em uso."]);
    }
    exit;
}

// --- Operação: Mover Arquivo/Pasta para outro diretório ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['move_item'], $_POST['destination_dir'])) {
    $itemToMove = basename($_POST['move_item']);
    $destSubDir = trim($_POST['destination_dir'], '/');
    
    $srcPath = $targetDir . '/' . $itemToMove;
    $destDirPath = cleanPath($storageDir . $destSubDir);

    // Segurança contra Directory Traversal e validação de destino
    if (strpos($destDirPath, $storageDir) !== 0 || !is_dir($destDirPath) || !file_exists($srcPath)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Pasta de destino não existe ou item inválido."]);
        exit;
    }

    // Impede mover uma pasta para dentro de si mesma
    if (is_dir($srcPath) && strpos($destDirPath . '/', $srcPath . '/') === 0) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Não é possível mover uma pasta para dentro dela mesma."]);
        exit;
    }

    $destPath = $destDirPath . '/' . $itemToMove;

    if (!file_exists($destPath)) {
        if (rename($srcPath, $destPath)) {
            echo json_encode(["success" => true]);
        } else {
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Falha ao mover o item."]);
        }
    } else {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Já existe um item com esse nome na pasta de destino."]);
    }
    exit;
}

// --- Operação: Upload de Arquivo ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file'])) {
    $file = $_FILES['file'];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $msgs = [
            UPLOAD_ERR_INI_SIZE   => 'Arquivo maior que upload_max_filesize (' . ini_get('upload_max_filesize') . ').',
            UPLOAD_ERR_FORM_SIZE  => 'Arquivo maior que o limite do formulário.',
            UPLOAD_ERR_PARTIAL    => 'Envio incompleto. Tente novamente.',
            UPLOAD_ERR_NO_FILE    => 'Nenhum arquivo foi enviado.',
            UPLOAD_ERR_NO_TMP_DIR => 'Pasta temporária do PHP não encontrada.',
            UPLOAD_ERR_CANT_WRITE => 'O PHP não conseguiu gravar o arquivo no disco.',
            UPLOAD_ERR_EXTENSION  => 'Uma extensão do PHP bloqueou o envio.',
        ];
        http_response_code(400);
        echo json_encode(["success" => false, "message" => $msgs[$file['error']] ?? 'Erro desconhecido no upload.']);
        exit;
    }

    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Sem permissão de escrita na pasta de destino (storage/)."]);
        exit;
    }

    $dest = $targetDir . '/' . basename($file['name']);
    if (move_uploaded_file($file['tmp_name'], $dest)) {
        echo json_encode(["success" => true]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Falha ao mover o arquivo para a pasta de destino."]);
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
$maxStorageBytes = 64 * 1073741824;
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
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'gif', 'webp'])) return 'Imagens';
    if (in_array($ext, ['zip', 'rar', '7z'])) return 'Compactados';
    if (in_array($ext, ['mp4', 'mkv', 'webm', 'mov'])) return 'Vídeos';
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