<?php
$storageDir = __DIR__ . '/storage/';

// Tamanho máximo (bytes) de uma capa embutida que aceitamos ler
const COVER_MAX_BYTES = 20971520; // 20 MB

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
    if (in_array($ext, ['mp3', 'wav', 'ogg', 'flac', 'm4a', 'aac', 'opus', 'wma'])) return 'Áudios';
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