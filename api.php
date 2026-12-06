<?php
$storageDir = __DIR__ . '/storage/';

// Tamanho máximo (bytes) de uma capa embutida que aceitamos ler
const COVER_MAX_BYTES = 20971520; // 20 MB

// Tamanho máximo (bytes) de um arquivo de texto aberto/salvo no editor
const EDITOR_MAX_BYTES = 2097152; // 2 MB

if (!file_exists($storageDir)) {
    mkdir($storageDir, 0777, true);
}

// Captura a subpasta atual enviada pelo Frontend
$currentSubDir = isset($_GET['dir']) ? trim($_GET['dir'], '/') : '';
$targetDir = cleanPath($storageDir . $currentSubDir);

// Segurança básica para evitar Directory Traversal (../)
if (strpos($targetDir, $storageDir) !== 0 || hasDotDotSegment($currentSubDir)) {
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

// --- Operação: Capa embutida de arquivos de áudio (Retorna imagem binária, não JSON) ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['cover'])) {
    $fileName = basename($_GET['cover']);
    $filePath = $targetDir . '/' . $fileName;

    if (is_file($filePath) && getCategory($fileName) === 'Áudios') {
        $wantThumb = isset($_GET['thumb']);

        // ETag barato (mtime + tamanho): permite responder 304 sem reler o arquivo
        $etag = '"' . md5($filePath . '|' . filemtime($filePath) . '|' . filesize($filePath) . '|' . ($wantThumb ? 't' : 'f')) . '"';
        header('ETag: ' . $etag);
        header('Cache-Control: no-cache');
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            http_response_code(304);
            exit;
        }

        $cover = extractCoverArt($filePath);
        if ($cover) {
            if ($wantThumb && function_exists('imagecreatefromstring')) {
                $src = @imagecreatefromstring($cover['data']);
                if ($src) {
                    $w = imagesx($src);
                    $h = imagesy($src);
                    $scale = min(1, 240 / max($w, $h));
                    $nw = max(1, (int)round($w * $scale));
                    $nh = max(1, (int)round($h * $scale));

                    $tmp = imagecreatetruecolor($nw, $nh);
                    imagefill($tmp, 0, 0, imagecolorallocate($tmp, 255, 255, 255)); // fundo p/ PNG transparente
                    imagecopyresampled($tmp, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

                    header('Content-Type: image/jpeg');
                    imagejpeg($tmp, null, 80);
                    exit;
                }
            }
            // Original (modal) ou fallback caso a GD não esteja ativa
            header('Content-Type: ' . $cover['mime']);
            header('Content-Length: ' . strlen($cover['data']));
            echo $cover['data'];
            exit;
        }
    }
    header_remove('ETag');
    header_remove('Cache-Control');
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

// --- Operação: Criar Novo Arquivo (vazio) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['new_file'])) {
    $fileName = basename(trim((string)$_POST['new_file']));

    if ($fileName === '' || $fileName === '.' || $fileName === '..' || preg_match('/[\x00-\x1F\x7F]/', $fileName)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Nome de arquivo inválido."]);
        exit;
    }
    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Sem permissão de escrita na pasta atual."]);
        exit;
    }

    $filePath = $targetDir . '/' . $fileName;
    if (file_exists($filePath) || is_link($filePath)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Já existe um item com esse nome nesta pasta."]);
        exit;
    }

    if (file_put_contents($filePath, '') !== false) {
        echo json_encode(["success" => true, "name" => $fileName, "editable" => isEditableFile($fileName)]);
    } else {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Erro ao criar o arquivo."]);
    }
    exit;
}

// --- Operação: Ler arquivo de texto para o editor ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['read_file'])) {
    $fileName = basename((string)$_GET['read_file']);
    $filePath = $targetDir . '/' . $fileName;

    if (!is_file($filePath) || is_link($filePath)) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Arquivo não encontrado."]);
        exit;
    }
    if (!isEditableFile($fileName)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Este tipo de arquivo não pode ser aberto no editor."]);
        exit;
    }
    $size = filesize($filePath);
    if ($size > EDITOR_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(["success" => false, "message" => "Arquivo grande demais para o editor (" . formatSize($size) . "). Limite: " . formatSize(EDITOR_MAX_BYTES) . "."]);
        exit;
    }

    $content = file_get_contents($filePath);
    if ($content === false) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Não foi possível ler o arquivo (permissão negada?)."]);
        exit;
    }
    // Só abre texto UTF-8: evita corromper arquivos binários ou em outra codificação ao salvar
    if (strpos($content, "\0") !== false || preg_match('//u', $content) !== 1) {
        http_response_code(415);
        echo json_encode(["success" => false, "message" => "O arquivo não parece ser texto UTF-8 e não foi aberto para não corrompê-lo."]);
        exit;
    }

    echo json_encode(["success" => true, "content" => $content, "modified" => filemtime($filePath), "size" => $size]);
    exit;
}

// --- Operação: Salvar arquivo de texto do editor ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_file'], $_POST['content'])) {
    $fileName = basename((string)$_POST['save_file']);
    $filePath = $targetDir . '/' . $fileName;
    $content = (string)$_POST['content'];

    if (!is_file($filePath) || is_link($filePath) || !isEditableFile($fileName)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Arquivo inexistente ou de um tipo que o editor não salva."]);
        exit;
    }
    if (strlen($content) > EDITOR_MAX_BYTES) {
        http_response_code(413);
        echo json_encode(["success" => false, "message" => "Conteúdo maior que o limite do editor (" . formatSize(EDITOR_MAX_BYTES) . ")."]);
        exit;
    }
    if (preg_match('//u', $content) !== 1) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "O conteúdo não é UTF-8 válido."]);
        exit;
    }
    if (!is_writable($filePath)) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Sem permissão de escrita neste arquivo."]);
        exit;
    }

    // Alguém (ou outra aba) mexeu no arquivo depois que ele foi aberto?
    clearstatcache(true, $filePath);
    $currentMtime = filemtime($filePath);
    if (isset($_POST['base_mtime']) && !isset($_POST['force']) && (int)$_POST['base_mtime'] !== $currentMtime) {
        http_response_code(409);
        echo json_encode(["success" => false, "message" => "O arquivo foi alterado no servidor depois que você o abriu."]);
        exit;
    }

    $growth = strlen($content) - filesize($filePath);
    if ($growth > 0 && $growth > remainingStorage($storageDir)) {
        http_response_code(507);
        echo json_encode(["success" => false, "message" => "Sem espaço livre suficiente no armazenamento."]);
        exit;
    }

    if (file_put_contents($filePath, $content, LOCK_EX) === false) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Falha ao gravar o arquivo."]);
        exit;
    }
    clearstatcache(true, $filePath);
    echo json_encode(["success" => true, "modified" => filemtime($filePath), "size" => filesize($filePath)]);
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
    if (strpos($destDirPath, $storageDir) !== 0 || hasDotDotSegment($destSubDir) || !is_dir($destDirPath) || !file_exists($srcPath)) {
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

// --- Operação: Formatos de compactação disponíveis neste servidor ---
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['capabilities'])) {
    echo json_encode(["success" => true, "formats" => availableCompressFormats()]);
    exit;
}

// --- Operação: Extrair arquivo compactado (na própria pasta onde ele está) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['extract_item'])) {
    $archiveName = basename($_POST['extract_item']);
    $archivePath = $targetDir . '/' . $archiveName;

    if (!is_file($archivePath) || archiveKind($archiveName) === null) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Arquivo inexistente ou formato não suportado."]);
        exit;
    }
    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Sem permissão de escrita na pasta atual."]);
        exit;
    }

    try {
        $count = extractArchive($archivePath, $archiveName, $targetDir, remainingStorage($storageDir));
        echo json_encode(["success" => true, "count" => $count]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
    }
    exit;
}

// --- Operação: Compactar itens (arquivos e/ou pastas) da pasta atual ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['compress_items'], $_POST['format'])) {
    $names = json_decode($_POST['compress_items'], true);
    $valid = is_array($names) && count($names) > 0 && count($names) <= 5000;
    if ($valid) {
        $names = array_values(array_unique(array_map('strval', $names)));
        foreach ($names as $n) {
            if ($n === '' || $n !== basename($n) || $n === '.' || $n === '..' || !file_exists($targetDir . '/' . $n)) { $valid = false; break; }
        }
    }
    if (!$valid) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Seleção de itens inválida."]);
        exit;
    }
    if (!is_dir($targetDir) || !is_writable($targetDir)) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Sem permissão de escrita na pasta atual."]);
        exit;
    }

    try {
        $final = compressItems($targetDir, $names, $_POST['archive_name'] ?? '', $_POST['format'], $_POST['level'] ?? 'normal');
        echo json_encode(["success" => true, "name" => $final]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => $e->getMessage()]);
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
            "category" => $isDir ? "Pasta" : getCategory($entry),
            "editable" => !$isDir && isEditableFile($entry)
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
$maxStorageBytes = getMaxStorageBytes();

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

// --- EXTRAÇÃO DE CAPAS EMBUTIDAS (ID3v2 / FLAC / MP4 / OGG) ---

// Detecta o formato pelos "magic bytes" (não pela extensão) e lê só os trechos necessários.
function extractCoverArt($path) {
    $fh = @fopen($path, 'rb');
    if (!$fh) return null;

    $head = fread($fh, 12);
    rewind($fh);
    $img = null;

    if (strlen($head) >= 12) {
        if (substr($head, 0, 3) === 'ID3')        $img = coverFromId3($fh);            // MP3, AAC e afins
        elseif (substr($head, 0, 4) === 'fLaC')   $img = coverFromFlac($fh);           // FLAC
        elseif (substr($head, 4, 4) === 'ftyp')   $img = coverFromMp4($fh, filesize($path)); // M4A / MP4
        elseif (substr($head, 0, 4) === 'OggS')   $img = coverFromOgg($fh);            // OGG Vorbis / Opus
    }
    fclose($fh);

    if (!$img) return null;
    $mime = sniffImageMime($img);
    return $mime ? ['mime' => $mime, 'data' => $img] : null;
}

function sniffImageMime($d) {
    if (strncmp($d, "\xFF\xD8\xFF", 3) === 0) return 'image/jpeg';
    if (strncmp($d, "\x89PNG\r\n\x1A\n", 8) === 0) return 'image/png';
    if (strncmp($d, 'GIF8', 4) === 0) return 'image/gif';
    if (strlen($d) > 12 && strncmp($d, 'RIFF', 4) === 0 && substr($d, 8, 4) === 'WEBP') return 'image/webp';
    if (strncmp($d, 'BM', 2) === 0) return 'image/bmp';
    return null;
}

// Guarda a melhor imagem (tipo 3 = capa frontal tem prioridade). Retorna true se achou a capa frontal.
function considerPicture(&$best, &$bestType, $type, $data) {
    if ($best === null || ($type === 3 && $bestType !== 3)) {
        $best = $data;
        $bestType = $type;
    }
    return $bestType === 3;
}

function synchsafe($b) {
    return ((ord($b[0]) & 0x7F) << 21) | ((ord($b[1]) & 0x7F) << 14) | ((ord($b[2]) & 0x7F) << 7) | (ord($b[3]) & 0x7F);
}
function u32be($d, $o) { return unpack('N', substr($d, $o, 4))[1]; }
function u32le($d, $o) { return unpack('V', substr($d, $o, 4))[1]; }

// ---------- ID3v2 (frames APIC / PIC) ----------
function coverFromId3($fh) {
    $hdr = fread($fh, 10);
    if (strlen($hdr) < 10) return null;

    $ver = ord($hdr[3]);
    $flags = ord($hdr[5]);
    if ($ver < 2 || $ver > 4) return null;

    $globalUnsync = ($flags & 0x80) !== 0;
    $tagEnd = 10 + synchsafe(substr($hdr, 6, 4));
    $pos = 10;

    // Cabeçalho estendido (v2.3 / v2.4)
    if ($ver >= 3 && ($flags & 0x40)) {
        $ext = fread($fh, 4);
        if (strlen($ext) < 4) return null;
        $pos = 10 + (($ver === 4) ? synchsafe($ext) : (u32be($ext, 0) + 4));
    }

    $hdrLen = ($ver === 2) ? 6 : 10;
    $best = null;
    $bestType = -1;

    while ($pos + $hdrLen <= $tagEnd) {
        fseek($fh, $pos);
        $fhd = fread($fh, $hdrLen);
        if (strlen($fhd) < $hdrLen || $fhd[0] === "\0") break; // chegou no padding

        if ($ver === 2) {
            $id = substr($fhd, 0, 3);
            $size = (ord($fhd[3]) << 16) | (ord($fhd[4]) << 8) | ord($fhd[5]);
            $fflags = 0;
        } else {
            $id = substr($fhd, 0, 4);
            $size = ($ver === 4) ? synchsafe(substr($fhd, 4, 4)) : u32be($fhd, 4);
            $fflags = unpack('n', substr($fhd, 8, 2))[1];
        }

        $dataPos = $pos + $hdrLen;
        if ($size <= 0 || $dataPos + $size > $tagEnd) break;

        if (($id === 'APIC' || $id === 'PIC') && $size <= COVER_MAX_BYTES) {
            // v2.4: bit 0x0008 = comprimido, 0x0004 = criptografado (não suportados)
            if (!($ver === 4 && ($fflags & 0x000C))) {
                $data = fread($fh, $size);
                if ($ver === 4 && ($fflags & 0x0001)) $data = substr($data, 4);          // data length indicator
                if ($globalUnsync || ($ver === 4 && ($fflags & 0x0002))) {
                    $data = str_replace("\xFF\x00", "\xFF", $data);                      // desfaz unsynchronisation
                }
                $pic = parseApic($data, $ver === 2);
                if ($pic && considerPicture($best, $bestType, $pic['type'], $pic['data'])) return $best;
            }
        }
        $pos = $dataPos + $size;
    }

    if ($best) return $best;

    // Alguns arquivos FLAC têm uma tag ID3 na frente
    fseek($fh, $tagEnd);
    if (fread($fh, 4) === 'fLaC') {
        fseek($fh, $tagEnd);
        return coverFromFlac($fh);
    }
    return null;
}

function parseApic($d, $isV22) {
    $len = strlen($d);
    if ($len < 4) return null;

    $enc = ord($d[0]);
    $o = 1;

    if ($isV22) {
        $o += 3; // formato da imagem em 3 letras ("JPG", "PNG")
    } else {
        $end = strpos($d, "\0", $o); // MIME é sempre ISO-8859-1
        if ($end === false) return null;
        $o = $end + 1;
    }
    if ($o >= $len) return null;

    $type = ord($d[$o]);
    $o++;

    // Descrição: terminador de 1 byte (ISO/UTF-8) ou 2 bytes alinhados (UTF-16)
    if ($enc === 1 || $enc === 2) {
        while ($o + 1 < $len && !($d[$o] === "\0" && $d[$o + 1] === "\0")) $o += 2;
        $o += 2;
    } else {
        $end = strpos($d, "\0", $o);
        if ($end === false) return null;
        $o = $end + 1;
    }

    $img = ($o < $len) ? substr($d, $o) : '';

    // Rede de segurança para taggers que gravam o encoding errado: procura a assinatura da imagem
    if ($img === '' || sniffImageMime($img) === null) {
        foreach (["\xFF\xD8\xFF", "\x89PNG\r\n\x1A\n"] as $sig) {
            $p = strpos($d, $sig);
            if ($p !== false) { $img = substr($d, $p); break; }
        }
    }
    return $img !== '' ? ['type' => $type, 'data' => $img] : null;
}

// ---------- FLAC (bloco METADATA_BLOCK_PICTURE) ----------
function coverFromFlac($fh) {
    if (fread($fh, 4) !== 'fLaC') return null;

    $best = null;
    $bestType = -1;

    for ($i = 0; $i < 512; $i++) {
        $h = fread($fh, 4);
        if (strlen($h) < 4) break;

        $isLast = (ord($h[0]) & 0x80) !== 0;
        $type = ord($h[0]) & 0x7F;
        $len = (ord($h[1]) << 16) | (ord($h[2]) << 8) | ord($h[3]);

        if ($type === 6 && $len > 0 && $len <= COVER_MAX_BYTES) {
            $pic = parseFlacPicture(fread($fh, $len));
            if ($pic && considerPicture($best, $bestType, $pic['type'], $pic['data'])) return $best;
        } else {
            fseek($fh, $len, SEEK_CUR);
        }
        if ($isLast) break;
    }
    return $best;
}

// Estrutura também usada pelo OGG (dentro de um comentário em base64)
function parseFlacPicture($d) {
    $len = strlen($d);
    if ($len < 32) return null;

    $type = u32be($d, 0);
    $o = 4;
    $o += 4 + u32be($d, $o);                 // MIME
    if ($o + 4 > $len) return null;
    $o += 4 + u32be($d, $o);                 // descrição
    $o += 16;                                // largura, altura, profundidade, nº de cores
    if ($o + 4 > $len) return null;
    $dataLen = u32be($d, $o);
    $o += 4;
    if ($dataLen <= 0 || $o + $dataLen > $len) return null;

    return ['type' => $type, 'data' => substr($d, $o, $dataLen)];
}

// ---------- MP4 / M4A (átomo moov > udta > meta > ilst > covr > data) ----------
function coverFromMp4($fh, $fileSize) {
    return mp4Walk($fh, 0, $fileSize, 0);
}

function mp4Walk($fh, $start, $end, $depth) {
    if ($depth > 6) return null;
    $pos = $start;

    while ($pos + 8 <= $end) {
        fseek($fh, $pos);
        $h = fread($fh, 8);
        if (strlen($h) < 8) return null;

        $size = u32be($h, 0);
        $type = substr($h, 4, 4);
        $hdr = 8;

        if ($size === 1) {                    // tamanho de 64 bits
            $ext = fread($fh, 8);
            if (strlen($ext) < 8) return null;
            $size = unpack('J', $ext)[1];
            $hdr = 16;
        } elseif ($size === 0) {              // vai até o fim
            $size = $end - $pos;
        }
        if ($size < $hdr) return null;

        $bodyStart = $pos + $hdr;
        $bodyEnd = min($end, $pos + $size);

        if ($type === 'moov' || $type === 'udta' || $type === 'ilst') {
            $r = mp4Walk($fh, $bodyStart, $bodyEnd, $depth + 1);
            if ($r) return $r;
        } elseif ($type === 'meta') {         // "full box": 4 bytes de versão/flags antes dos filhos
            $r = mp4Walk($fh, $bodyStart + 4, $bodyEnd, $depth + 1);
            if ($r) return $r;
        } elseif ($type === 'covr') {
            return mp4ReadCovr($fh, $bodyStart, $bodyEnd);
        }
        $pos += $size; // pula direto (mdat gigante não é lido)
    }
    return null;
}

function mp4ReadCovr($fh, $start, $end) {
    $pos = $start;
    while ($pos + 16 <= $end) {
        fseek($fh, $pos);
        $h = fread($fh, 16);
        if (strlen($h) < 16) return null;

        $size = u32be($h, 0);
        if ($size < 16) return null;

        if (substr($h, 4, 4) === 'data') {
            $len = min($size, $end - $pos) - 16; // ponteiro já está após version/flags/locale
            return ($len > 0 && $len <= COVER_MAX_BYTES) ? fread($fh, $len) : null;
        }
        $pos += $size;
    }
    return null;
}

// ---------- OGG Vorbis / Opus (METADATA_BLOCK_PICTURE nos comentários) ----------
function coverFromOgg($fh) {
    $buf = '';
    $pktLen = 0;
    $done = false;
    $page = 0;

    // A 1ª página só tem o cabeçalho de identificação; o pacote de comentários começa na 2ª.
    while (!$done && strlen($buf) <= COVER_MAX_BYTES * 2) {
        $h = fread($fh, 27);
        if (strlen($h) < 27 || substr($h, 0, 4) !== 'OggS') break;

        $nSeg = ord($h[26]);
        $lacing = $nSeg > 0 ? fread($fh, $nSeg) : '';
        if (strlen($lacing) < $nSeg) break;

        $bodyLen = $nSeg > 0 ? array_sum(unpack('C*', $lacing)) : 0;
        $body = $bodyLen > 0 ? fread($fh, $bodyLen) : '';

        if ($page > 0) {
            for ($i = 0; $i < $nSeg; $i++) {
                $v = ord($lacing[$i]);
                $pktLen += $v;
                if ($v < 255) { $done = true; break; } // fim do pacote
            }
            $buf .= $body;
        }
        $page++;
    }
    if (!$done) return null;

    $pkt = substr($buf, 0, $pktLen);
    if (strncmp($pkt, 'OpusTags', 8) === 0) $o = 8;
    elseif (strncmp($pkt, "\x03vorbis", 7) === 0) $o = 7;
    else return null;

    $len = strlen($pkt);
    if ($o + 4 > $len) return null;
    $o += 4 + u32le($pkt, $o);               // vendor string
    if ($o + 4 > $len) return null;
    $count = u32le($pkt, $o);
    $o += 4;

    $best = null;
    $bestType = -1;
    for ($i = 0; $i < $count && $o + 4 <= $len; $i++) {
        $cl = u32le($pkt, $o);
        $o += 4;
        if ($o + $cl > $len) break;
        $comment = substr($pkt, $o, $cl);
        $o += $cl;

        $eq = strpos($comment, '=');
        if ($eq === false || strcasecmp(substr($comment, 0, $eq), 'METADATA_BLOCK_PICTURE') !== 0) continue;

        $bin = base64_decode(substr($comment, $eq + 1), true);
        $pic = $bin ? parseFlacPicture($bin) : null;
        if ($pic && considerPicture($best, $bestType, $pic['type'], $pic['data'])) return $best;
    }
    return $best;
}

// --- COMPACTAÇÃO / EXTRAÇÃO ---

function getMaxStorageBytes() {
    $max = 64 * 1073741824;
    $configFile = __DIR__ . '/server_setup.json';
    if (file_exists($configFile)) {
        $configData = json_decode(file_get_contents($configFile), true);
        if (isset($configData['max_server_storage'])) {
            $max = parseStorageNotation($configData['max_server_storage']);
        }
    }
    return $max;
}

function remainingStorage($storageDir) {
    $left = max(0, getMaxStorageBytes() - getFolderSizeRecursive($storageDir));
    $disk = @disk_free_space($storageDir);
    return $disk === false ? (int)$left : (int)min($left, $disk);
}

// Pasta de trabalho (fora de storage/, no mesmo disco) para extrações e compactações em andamento
function workDir() {
    $d = __DIR__ . '/.work';
    if (!is_dir($d)) @mkdir($d, 0777, true);
    return $d;
}

function cleanStaleWork() {
    $d = workDir();
    foreach (scandir($d) as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $d . '/' . $e;
        if (time() - (int)@filemtime($p) > 86400) rmTreeSafe($p);
    }
}

function findBinary(array $names) {
    static $cache = [];
    $dirs = array_unique(array_merge(explode(PATH_SEPARATOR, (string)getenv('PATH')), ['/usr/local/bin', '/usr/bin', '/bin', '/opt/homebrew/bin']));
    foreach ($names as $n) {
        if (!array_key_exists($n, $cache)) {
            $cache[$n] = null;
            foreach ($dirs as $d) {
                $p = rtrim($d, '/') . '/' . $n;
                if ($d !== '' && is_file($p) && is_executable($p)) { $cache[$n] = $p; break; }
            }
        }
        if ($cache[$n]) return $cache[$n];
    }
    return null;
}

function find7z() { return findBinary(['7zz', '7z', '7za', '7zr']); }

// Executa um comando SEM shell. Saída vai para arquivos (evita deadlock de pipes).
function runProcess(array $cmd, $cwd = null, $stdoutPath = null) {
    $work = workDir();
    $errPath = tempnam($work, 'err_');
    $ownOut = ($stdoutPath === null);
    $outPath = $ownOut ? tempnam($work, 'out_') : $stdoutPath;

    $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outPath, 'w'], 2 => ['file', $errPath, 'w']], $pipes, $cwd);
    $code = is_resource($proc) ? proc_close($proc) : -1;

    $err = tailOf($errPath);
    $out = $ownOut ? tailOf($outPath) : '';
    @unlink($errPath);
    if ($ownOut) @unlink($outPath);
    return ['code' => $code, 'err' => $err, 'out' => $out];
}

function tailOf($path) {
    $s = @filesize($path);
    return $s ? trim((string)file_get_contents($path, false, null, max(0, $s - 800))) : '';
}

function procMessage($r) {
    $m = $r['err'] !== '' ? $r['err'] : $r['out'];
    return $m !== '' ? ' Detalhes: ' . $m : '';
}

function rmTreeSafe($p) {
    if (is_link($p) || is_file($p)) return @unlink($p);
    if (!is_dir($p)) return true;
    @chmod($p, 0755);
    foreach (scandir($p) as $e) {
        if ($e === '.' || $e === '..') continue;
        rmTreeSafe($p . '/' . $e);
    }
    return @rmdir($p);
}

function copyTree($src, $dst) {
    if (is_link($src)) return;
    if (is_dir($src)) {
        if (!is_dir($dst) && !mkdir($dst, 0777, true)) throw new RuntimeException('Falha ao criar a pasta de destino.');
        foreach (scandir($src) as $e) {
            if ($e === '.' || $e === '..') continue;
            copyTree($src . '/' . $e, $dst . '/' . $e);
        }
    } elseif (!copy($src, $dst)) {
        throw new RuntimeException('Falha ao copiar "' . basename($src) . '" para o destino.');
    }
}

function moveInto($src, $dst) {
    if (@rename($src, $dst)) return;
    copyTree($src, $dst); // discos diferentes: copia e apaga
    rmTreeSafe($src);
}

// Nunca sobrescreve: se já existir, vira "nome (1).ext", "nome (2).ext"...
function uniqueName($dir, $base, $ext = '') {
    $make = function ($b) use ($ext) { return $ext !== '' ? $b . '.' . $ext : $b; };
    $name = $make($base);
    for ($i = 1; file_exists($dir . '/' . $name) || is_link($dir . '/' . $name); $i++) {
        $name = $make($base . ' (' . $i . ')');
    }
    return $name;
}

// Tipo do arquivo compactado a partir do nome (ordem importa: .tar.gz antes de .gz)
function archiveKind($name) {
    $n = strtolower($name);
    $map = [
        '.tar.gz' => 'tar', '.tgz' => 'tar', '.tar.bz2' => 'tar', '.tbz2' => 'tar', '.tar.xz' => 'tar', '.txz' => 'tar', '.tar' => 'tar',
        '.zip' => 'zip', '.7z' => '7z', '.rar' => 'rar', '.gz' => 'gz', '.bz2' => 'bz2', '.xz' => 'xz',
    ];
    foreach ($map as $suffix => $kind) {
        if (strlen($n) > strlen($suffix) && substr($n, -strlen($suffix)) === $suffix) return $kind;
    }
    return null;
}

// Valida um caminho vindo de dentro de um arquivo compactado (bloqueia "..")
function safeRelPath($name) {
    $out = [];
    foreach (explode('/', str_replace('\\', '/', $name)) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..' || strpos($seg, "\0") !== false) {
            throw new RuntimeException('O arquivo contém caminhos inseguros ("..") e foi bloqueado.');
        }
        $out[] = $seg;
    }
    return $out ? implode('/', $out) : null;
}

// O link simbólico aponta para fora da raiz do arquivo?
function linkEscapes($linkName, $target) {
    if ($target === '') return false;
    if ($target[0] === '/') return true;
    $parts = array_values(array_filter(explode('/', dirname($linkName)), function ($s) { return $s !== '' && $s !== '.'; }));
    foreach (explode('/', $target) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            if (!$parts) return true;
            array_pop($parts);
        } else {
            $parts[] = $seg;
        }
    }
    return false;
}

// Pós-extração: remove links simbólicos, normaliza permissões e devolve o tamanho total
function sanitizeExtracted($root) {
    @chmod($root, 0755);
    $size = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $p => $info) {
        if ($info->isLink()) { @unlink($p); continue; }
        if ($info->isDir()) { @chmod($p, 0755); continue; }
        @chmod($p, 0644);
        $size += $info->getSize();
    }
    return $size;
}

// ---------- Extração ----------
function extractArchive($archivePath, $archiveName, $destDir, $maxFree) {
    set_time_limit(0);
    ignore_user_abort(true);

    $kind = archiveKind($archiveName);
    if (!$kind) throw new RuntimeException('Formato de arquivo compactado não suportado.');

    cleanStaleWork();
    $tmp = workDir() . '/extract_' . bin2hex(random_bytes(6));
    if (!mkdir($tmp, 0777, true)) throw new RuntimeException('Não foi possível criar a pasta temporária (.work).');

    try {
        switch ($kind) {
            case 'zip':
                if (class_exists('ZipArchive')) extractZipNative($archivePath, $tmp, $maxFree);
                else extractWith7z($archivePath, $tmp);
                break;
            case 'tar':
                extractTar($archivePath, $tmp);
                break;
            case 'rar':
                $unrar = findBinary(['unrar']);
                if ($unrar) {
                    $r = runProcess([$unrar, 'x', '-y', '-idq', '-o+', '-p-', $archivePath, $tmp . '/']);
                    if ($r['code'] !== 0) throw new RuntimeException('Falha ao extrair o RAR (corrompido ou protegido por senha).' . procMessage($r));
                } else {
                    extractWith7z($archivePath, $tmp);
                }
                break;
            case '7z':
                extractWith7z($archivePath, $tmp);
                break;
            default: // .gz / .bz2 / .xz de um único arquivo
                extractSingleFile($archivePath, $archiveName, $kind, $tmp);
        }

        $size = sanitizeExtracted($tmp);
        if ($size > $maxFree) {
            throw new RuntimeException('O conteúdo extraído (' . formatSize($size) . ') não cabe no espaço livre do armazenamento.');
        }

        $entries = array_values(array_diff(scandir($tmp), ['.', '..']));
        if (!$entries) throw new RuntimeException('O arquivo compactado está vazio.');

        foreach ($entries as $e) {
            $isDir = is_dir($tmp . '/' . $e);
            $ext = $isDir ? '' : pathinfo($e, PATHINFO_EXTENSION);
            $base = ($ext !== '') ? substr($e, 0, -(strlen($ext) + 1)) : $e;
            if ($base === '') { $base = $e; $ext = ''; }
            moveInto($tmp . '/' . $e, $destDir . '/' . uniqueName($destDir, $base, $ext));
        }
        return count($entries);
    } finally {
        rmTreeSafe($tmp);
    }
}

function extractZipNative($path, $dest, $maxFree) {
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Não foi possível abrir o ZIP (arquivo corrompido ou não é um ZIP).');
    }

    $n = $zip->numFiles;
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $st = $zip->statIndex($i);
        $total += (int)($st['size'] ?? 0);
    }
    if ($total > $maxFree) {
        $zip->close();
        throw new RuntimeException('O conteúdo descompactado (' . formatSize($total) . ') não cabe no espaço livre do armazenamento.');
    }

    for ($i = 0; $i < $n; $i++) {
        $name = $zip->getNameIndex($i);
        try {
            $rel = safeRelPath($name);
        } catch (RuntimeException $e) {
            $zip->close();
            throw $e;
        }
        if ($rel === null) continue;

        // Ignora links simbólicos
        $opsys = 0; $attr = 0;
        if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && ((($attr >> 16) & 0170000) === 0120000)) continue;

        $target = $dest . '/' . $rel;
        $last = substr($name, -1);
        if ($last === '/' || $last === '\\') {
            if (!is_dir($target)) @mkdir($target, 0777, true);
            continue;
        }

        $parent = dirname($target);
        if (!is_dir($parent)) @mkdir($parent, 0777, true);

        $in = $zip->getStream($name);
        $out = $in ? @fopen($target, 'wb') : false;
        if (!$in || !$out) {
            if ($in) fclose($in);
            $zip->close();
            throw new RuntimeException('Não foi possível extrair "' . $name . '" (protegido por senha ou corrompido).');
        }
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
    }
    $zip->close();
}

function extractTar($path, $dest) {
    $tar = findBinary(['tar']);
    if (!$tar) throw new RuntimeException('O utilitário "tar" não está instalado no servidor.');

    // Lista o conteúdo antes e bloqueia ".." e links que apontam para fora do arquivo
    $list = tempnam(workDir(), 'lst_');
    $r = runProcess([$tar, '-tvf', $path], null, $list);
    if ($r['code'] !== 0) {
        @unlink($list);
        throw new RuntimeException('Não foi possível ler o arquivo (corrompido ou formato não suportado).' . procMessage($r));
    }
    $fh = fopen($list, 'r');
    try {
        while (($line = fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            $plain = $line;
            if ($line !== '' && $line[0] === 'l') {
                if (!preg_match('/^l\S*\s+\S+\s+\d+\s+\S+\s+\S+\s+(.+?) -> (.+)$/', $line, $m)) {
                    throw new RuntimeException('Não foi possível verificar um link simbólico do arquivo; extração bloqueada por segurança.');
                }
                if (linkEscapes($m[1], $m[2])) throw new RuntimeException('O arquivo contém um link simbólico que aponta para fora dele e foi bloqueado.');
                $plain = $m[1];
            } elseif ($line !== '' && $line[0] === 'h' && preg_match('/^(.*?) link to (.+)$/', $line, $m)) {
                if (linkEscapes('x', $m[2])) throw new RuntimeException('O arquivo contém um hard link inseguro e foi bloqueado.');
                $plain = $m[1];
            }
            if (preg_match('#(^|[\s/])\.\.(/|$)#', $plain)) {
                throw new RuntimeException('O arquivo contém caminhos inseguros ("..") e foi bloqueado.');
            }
        }
    } finally {
        fclose($fh);
        @unlink($list);
    }

    $r = runProcess([$tar, '-xf', $path, '-C', $dest, '--no-same-owner', '--no-same-permissions']);
    if ($r['code'] !== 0) throw new RuntimeException('Falha ao extrair o arquivo.' . procMessage($r));
}

function extractWith7z($path, $dest) {
    $bin = find7z();
    if (!$bin) throw new RuntimeException('Para extrair este formato instale o 7-Zip no servidor (pacote p7zip-full ou 7zip).');

    $list = tempnam(workDir(), 'lst_');
    $r = runProcess([$bin, 'l', '-slt', '-ba', '--', $path], null, $list);
    if ($r['code'] > 1) {
        @unlink($list);
        throw new RuntimeException('Não foi possível ler o arquivo (corrompido, protegido por senha ou formato não suportado).' . procMessage($r));
    }
    $fh = fopen($list, 'r');
    try {
        while (($line = fgets($fh)) !== false) {
            if (strncmp($line, 'Path = ', 7) === 0) safeRelPath(rtrim(substr($line, 7), "\r\n"));
        }
    } finally {
        fclose($fh);
        @unlink($list);
    }

    $r = runProcess([$bin, 'x', '-y', '-bd', '-o' . $dest, '--', $path]);
    if ($r['code'] > 1) throw new RuntimeException('Falha ao extrair o arquivo (corrompido ou protegido por senha).' . procMessage($r));
}

function extractSingleFile($path, $name, $kind, $dest) {
    $outName = preg_replace('/\.(gz|bz2|xz)$/i', '', $name);
    if ($outName === '' || $outName === $name) $outName = 'arquivo';

    $bin = findBinary([['gz' => 'gzip', 'bz2' => 'bzip2', 'xz' => 'xz'][$kind]]);
    if ($bin) {
        $r = runProcess([$bin, '-dc', '--', $path], null, $dest . '/' . $outName);
        if ($r['code'] !== 0) throw new RuntimeException('Falha ao descompactar (arquivo corrompido?).' . procMessage($r));
    } else {
        extractWith7z($path, $dest);
    }
}

// ---------- Compactação ----------
function availableCompressFormats() {
    $f = [];
    if (class_exists('ZipArchive')) $f[] = ['id' => 'zip', 'label' => 'ZIP (.zip)', 'ext' => 'zip'];
    if (find7z()) $f[] = ['id' => '7z', 'label' => '7-Zip (.7z)', 'ext' => '7z'];
    if (findBinary(['tar'])) {
        if (findBinary(['gzip']))  $f[] = ['id' => 'tar.gz',  'label' => 'TAR + Gzip (.tar.gz)',  'ext' => 'tar.gz'];
        if (findBinary(['bzip2'])) $f[] = ['id' => 'tar.bz2', 'label' => 'TAR + Bzip2 (.tar.bz2)', 'ext' => 'tar.bz2'];
        if (findBinary(['xz']))    $f[] = ['id' => 'tar.xz',  'label' => 'TAR + XZ (.tar.xz)',    'ext' => 'tar.xz'];
        $f[] = ['id' => 'tar', 'label' => 'TAR sem compressão (.tar)', 'ext' => 'tar'];
    }
    return $f;
}

function sanitizeArchiveBase($name, $ext) {
    $name = basename(str_replace('\\', '/', (string)$name));
    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/', '_', $name);
    $name = trim($name, " .");
    $suffix = '.' . $ext;
    if (strlen($name) > strlen($suffix) && strtolower(substr($name, -strlen($suffix))) === $suffix) {
        $name = substr($name, 0, -strlen($suffix));
    }
    $name = function_exists('mb_strcut') ? mb_strcut($name, 0, 180, 'UTF-8') : substr($name, 0, 180);
    return $name !== '' ? $name : 'arquivo';
}

function compressItems($dir, array $names, $archiveName, $formatId, $level) {
    set_time_limit(0);
    ignore_user_abort(true);

    $formats = [];
    foreach (availableCompressFormats() as $f) $formats[$f['id']] = $f;
    if (!isset($formats[$formatId])) throw new RuntimeException('Formato indisponível neste servidor.');

    $ext = $formats[$formatId]['ext'];
    $lv = ['store' => 0, 'fast' => 1, 'normal' => 6, 'max' => 9][$level] ?? 6;
    $base = sanitizeArchiveBase($archiveName, $ext);

    cleanStaleWork();
    $tmpOut = workDir() . '/pack_' . bin2hex(random_bytes(6)) . '.' . $ext;

    try {
        if ($formatId === 'zip') {
            packZip($dir, $names, $tmpOut, $lv);
        } elseif ($formatId === '7z') {
            $mx = [0 => 0, 1 => 1, 6 => 5, 9 => 9][$lv];
            $r = runProcess(array_merge([find7z(), 'a', '-t7z', '-mx=' . $mx, '-y', '-bd', '-spd', $tmpOut, '--'], $names), $dir);
            if ($r['code'] > 1) throw new RuntimeException('Falha ao gerar o arquivo 7z.' . procMessage($r));
        } else {
            $n = max(1, $lv);
            $progs = ['tar.gz' => "gzip -$n", 'tar.bz2' => "bzip2 -$n", 'tar.xz' => "xz -$n -T0"];
            $cmd = [findBinary(['tar'])];
            if (isset($progs[$formatId])) $cmd[] = '--use-compress-program=' . $progs[$formatId];
            $cmd = array_merge($cmd, ['-cf', $tmpOut, '-C', $dir, '--'], $names);
            $r = runProcess($cmd);
            if ($r['code'] !== 0) throw new RuntimeException('Falha ao gerar o arquivo TAR.' . procMessage($r));
        }

        if (!is_file($tmpOut) || filesize($tmpOut) === 0) throw new RuntimeException('O arquivo compactado não foi gerado.');

        $final = uniqueName($dir, $base, $ext);
        moveInto($tmpOut, $dir . '/' . $final);
        return $final;
    } finally {
        if (file_exists($tmpOut)) @unlink($tmpOut);
    }
}

function packZip($dir, array $names, $out, $lv) {
    $zip = new ZipArchive();
    if ($zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Não foi possível criar o ZIP.');
    }
    $method = ($lv === 0) ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE;
    $addFile = function ($abs, $rel) use ($zip, $method, $lv) {
        if ($zip->addFile($abs, $rel)) {
            $zip->setCompressionIndex($zip->numFiles - 1, $method, $lv);
        }
    };

    foreach ($names as $name) {
        $abs = $dir . '/' . $name;
        if (is_link($abs)) continue;
        if (is_dir($abs)) {
            $zip->addEmptyDir($name);
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($abs, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
            foreach ($it as $p => $info) {
                if ($info->isLink()) continue;
                $rel = $name . '/' . substr($p, strlen($abs) + 1);
                if ($info->isDir()) $zip->addEmptyDir($rel);
                else $addFile($p, $rel);
            }
        } else {
            $addFile($abs, $name);
        }
    }
    if (!$zip->close()) throw new RuntimeException('Falha ao finalizar o ZIP (espaço em disco ou permissões?).');
}

// --- FUNÇÕES AUXILIARES ---
function cleanPath($path) { return str_replace(['//', '\\'], '/', $path); }

function formatSize($b) {
    if ($b >= 1073741824) return number_format($b / 1073741824, 2) . ' GB';
    if ($b >= 1048576) return number_format($b / 1048576, 2) . ' MB';
    if ($b >= 1024) return number_format($b / 1024, 2) . ' KB';
    return $b . ' bytes';
}

// Caminho com ".." em algum segmento? (a checagem por strpos sozinha não pega "storage/../")
function hasDotDotSegment($p) {
    return preg_match('#(^|[\\\\/])\.\.([\\\\/]|$)#', (string)$p) === 1;
}

// Arquivos de texto/código que o editor embutido pode abrir e salvar
function isEditableFile($name) {
    static $exts = [
        'txt', 'md', 'markdown', 'rst', 'log', 'csv', 'tsv', 'json', 'jsonc', 'xml', 'yml', 'yaml', 'toml', 'ini', 'conf', 'cfg', 'env', 'properties',
        'html', 'htm', 'xhtml', 'css', 'scss', 'sass', 'less', 'js', 'mjs', 'cjs', 'jsx', 'ts', 'tsx', 'vue', 'svelte',
        'php', 'phtml', 'py', 'rb', 'pl', 'lua', 'go', 'rs', 'java', 'kt', 'swift', 'c', 'h', 'cpp', 'hpp', 'cs', 'gml', 'gd',
        'sh', 'bash', 'zsh', 'bat', 'cmd', 'ps1', 'sql', 'tex', 'srt', 'vtt',
        'htaccess', 'gitignore', 'gitattributes', 'editorconfig', 'dockerignore',
    ];
    static $names = ['dockerfile', 'makefile', 'readme', 'license', 'changelog', 'procfile', 'gemfile', 'rakefile', 'vagrantfile'];

    $lower = strtolower(basename((string)$name));
    if (in_array(pathinfo($lower, PATHINFO_EXTENSION), $exts, true)) return true;
    return in_array($lower, $names, true);
}

function getCategory($n) {
    $ext = strtolower(pathinfo($n, PATHINFO_EXTENSION));
    if (in_array($ext, ['pdf', 'doc', 'docx', 'txt'])) return 'Documentos';
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'svg', 'gif', 'webp'])) return 'Imagens';
    if (in_array($ext, ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'tbz2', 'xz', 'txz'])) return 'Compactados';
    if (in_array($ext, ['mp4', 'mkv', 'webm', 'mov'])) return 'Vídeos';
    if (in_array($ext, ['mp3', 'wav', 'ogg', 'flac', 'm4a', 'aac', 'opus', 'wma'])) return 'Áudios';
    return 'Outros';
}

function deleteFolderRecursive($dir) {
    if (is_link($dir)) return unlink($dir); // nunca segue links simbólicos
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