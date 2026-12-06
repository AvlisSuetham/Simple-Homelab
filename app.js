document.addEventListener('DOMContentLoaded', () => {
    let currentPath = ''; 

    const explorerGrid = document.getElementById('explorer-grid');
    const currentPathInput = document.getElementById('current-path');
    const itemCounter = document.getElementById('item-counter');
    const btnBack = document.getElementById('btn-back');
    const btnNewFolder = document.getElementById('btn-new-folder');
    const fileInput = document.getElementById('file-input');
    const uploadForm = document.getElementById('upload-form');
    const btnCompress = document.getElementById('btn-compress');
    const btnNewFile = document.getElementById('btn-new-file');

    // Elementos do Modal de Compactação
    const compressModal = document.getElementById('compress-modal');
    const compressClose = document.getElementById('compress-close');
    const compressName = document.getElementById('compress-name');
    const compressExt = document.getElementById('compress-ext');
    const compressFormat = document.getElementById('compress-format');
    const compressLevel = document.getElementById('compress-level');
    const compressSelectAll = document.getElementById('compress-select-all');
    const compressCount = document.getElementById('compress-count');
    const compressItemsEl = document.getElementById('compress-items');
    const compressError = document.getElementById('compress-error');
    const compressDest = document.getElementById('compress-dest');
    const compressCancel = document.getElementById('compress-cancel');
    const compressConfirm = document.getElementById('compress-confirm');

    // Elementos do Modal Player
    const mediaModal = document.getElementById('media-modal');
    const modalBody = document.getElementById('modal-body');
    const modalTitle = document.getElementById('modal-title');
    const modalClose = document.getElementById('modal-close');

    // Elementos do Mini Explorador (Mover)
    const moveModal = document.getElementById('move-modal');
    const moveModalClose = document.getElementById('move-modal-close');
    const moveBtnCancel = document.getElementById('move-btn-cancel');
    const moveBtnConfirm = document.getElementById('move-btn-confirm');
    const moveBtnBack = document.getElementById('move-btn-back');
    const moveBtnNewFolder = document.getElementById('move-btn-new-folder');
    const moveCurrentPathLabel = document.getElementById('move-current-path');
    const moveExplorerGrid = document.getElementById('move-explorer-grid');

    let moveModalPath = '';
    let currentItems = [];        // itens da pasta atual (usado pelo modal de compactação)
    let compressFormats = null;   // formatos disponíveis no servidor (cache)
    let compressNameTouched = false;
    let busy = false;             // extração/compactação em andamento
    let targetItemToMove = null;

    function loadDirectory() {
        fetch(`api.php?dir=${encodeURIComponent(currentPath)}`)
            .then(res => res.json())
            .then(data => {
                explorerGrid.innerHTML = '';
                currentPath = data.currentDir;
                currentPathInput.value = currentPath ? '/' + currentPath : '/';
                
                // --- ATUALIZAÇÃO DO DESK STORAGE ---
                if (data.storageInfo) {
                    const info = data.storageInfo;
                    const storageTextEl = document.getElementById('storage-text');
                    const storageProgressEl = document.getElementById('storage-progress');
                    
                    if (storageTextEl) {
                        storageTextEl.textContent = `Disco: ${info.used} / ${info.total} (${info.percentage}%)`;
                    }
                    
                    if (storageProgressEl) {
                        storageProgressEl.style.width = `${info.percentage}%`;
                        storageProgressEl.classList.toggle('is-critical', info.percentage > 90);
                    }
                }
                // ------------------------------------

                const items = data.items || [];
                currentItems = items;
                itemCounter.textContent = `${items.length} item(ns) encontrado(s)`;

                if (items.length === 0) {
                    explorerGrid.innerHTML = `<div style="grid-column: 1/-1; text-align:center; padding:40px; color:#555; font-family:monospace;">Pasta vazia.</div>`;
                    return;
                }

                items.forEach(item => {
                    const itemDiv = document.createElement('div');
                    itemDiv.className = 'grid-item';
                    itemDiv.setAttribute('data-name', item.name);
                    itemDiv.setAttribute('data-type', item.type);
                    itemDiv.setAttribute('data-category', item.category);
                    itemDiv.setAttribute('data-editable', item.editable ? '1' : '0');

                    const fileUrl = `storage/${currentPath ? currentPath + '/' : ''}${encodeURIComponent(item.name)}`;
                    let previewHtml = '';

                    if (item.type === 'directory') {
                        previewHtml = `<div class="item-icon item-folder">📁</div>`;
                    } else if (item.category === 'Imagens') {
                        const thumbUrl = `api.php?dir=${encodeURIComponent(currentPath)}&thumbnail=${encodeURIComponent(item.name)}`;
                        previewHtml = `
                            <div class="item-thumb">
                                <img src="${thumbUrl}" alt="${item.name}" loading="lazy">
                            </div>`;
                    } else if (item.category === 'Vídeos') {
                        previewHtml = `
                            <div class="item-thumb item-thumb-video">
                                <video src="${fileUrl}#t=0.5" preload="metadata" muted playsinline></video>
                                <span class="video-badge">▶</span>
                            </div>`;
                    } else if (item.category === 'Áudios') {
                        // Ícone de música como fallback; se o arquivo tiver capa embutida, ela cobre o ícone
                        const coverThumbUrl = `api.php?dir=${encodeURIComponent(currentPath)}&cover=${encodeURIComponent(item.name)}&thumb=1`;
                        previewHtml = `
                            <div class="item-thumb item-thumb-audio" style="position:relative; overflow:hidden; display:flex; align-items:center; justify-content:center; background:var(--action-soft); color:var(--action); border-color:rgba(39, 64, 255, .25);">
                                <svg viewBox="0 0 24 24" width="28" height="28" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M9 18V5l12-2v13"/>
                                    <circle cx="6" cy="18" r="3"/>
                                    <circle cx="18" cy="16" r="3"/>
                                </svg>
                                <img src="${coverThumbUrl}" alt="" loading="lazy" style="position:absolute; inset:0; width:100%; height:100%; object-fit:cover;" onerror="this.remove()">
                            </div>`;
                    } else {
                        previewHtml = `<div class="item-icon item-file">📄</div>`;
                    }

                    const extractBtn = item.category === 'Compactados'
                        ? `<button class="btn-action btn-extract" data-name="${item.name}" title="Extrair aqui">📂</button>`
                        : '';

                    itemDiv.innerHTML = `
                        <div class="item-actions-top">
                            ${extractBtn}
                            <button class="btn-action btn-compress" data-name="${item.name}" title="Compactar...">📦</button>
                            <button class="btn-action btn-rename" data-name="${item.name}" title="Renomear">✎</button>
                            <button class="btn-action btn-move" data-name="${item.name}" title="Mover para...">⇄</button>
                            <button class="btn-quick-delete" data-name="${item.name}" title="Excluir">&times;</button>
                        </div>
                        ${previewHtml}
                        <div class="item-name" title="${item.name}">${item.name}</div>
                    `;
                    explorerGrid.appendChild(itemDiv);
                });

                bindGridEvents();
            });
    }

    function bindGridEvents() {
        // Clique no bloco para abrir pastas ou visualizar/reproduzir mídias
        document.querySelectorAll('.grid-item').forEach(item => {
            item.onclick = function() {
                const type = this.getAttribute('data-type');
                const name = this.getAttribute('data-name');
                const category = this.getAttribute('data-category');
                const fileUrl = `storage/${currentPath ? currentPath + '/' : ''}${encodeURIComponent(name)}`;

                if (type === 'directory') {
                    currentPath = currentPath ? `${currentPath}/${name}` : name;
                    loadDirectory();
                } else if (this.getAttribute('data-editable') === '1') {
                    openEditor(name);
                } else if (category === 'Imagens') {
                    openMediaModal(`<img src="${fileUrl}" class="modal-content">`, name);
                } else if (category === 'Vídeos') {
                    openMediaModal(`<video src="${fileUrl}" class="modal-content" controls autoplay></video>`, name);
                } else if (category === 'Áudios') {
                    const coverUrl = `api.php?dir=${encodeURIComponent(currentPath)}&cover=${encodeURIComponent(name)}`;
                    openMediaModal(`
                        <div class="audio-modal-player" style="background: var(--surface-2); padding: 28px 32px; border-radius: 14px; display: flex; flex-direction: column; align-items: center; gap: 18px; width: 420px; max-width: 90vw; box-shadow: 0 30px 80px rgba(0, 0, 0, .5);">
                            <div class="audio-cover-box" style="position:relative; overflow:hidden; width: 68px; height: 68px; border-radius: 50%; background: var(--action-soft); color: var(--action); display: flex; align-items: center; justify-content: center;">
                                <svg viewBox="0 0 24 24" width="32" height="32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M9 18V5l12-2v13"/>
                                    <circle cx="6" cy="18" r="3"/>
                                    <circle cx="18" cy="16" r="3"/>
                                </svg>
                                <img src="${coverUrl}" alt="Capa" style="display:none; position:absolute; inset:0; width:100%; height:100%; object-fit:cover;"
                                     onload="const box = this.parentElement; box.style.width = 'min(280px, 70vw)'; box.style.height = box.style.width; box.style.borderRadius = '12px'; this.previousElementSibling.style.display = 'none'; this.style.display = 'block';"
                                     onerror="this.remove()">
                            </div>
                            <audio src="${fileUrl}" controls autoplay style="width: 100%; outline: none;"></audio>
                        </div>
                    `, name);
                } else {
                    const a = document.createElement('a');
                    a.href = fileUrl;
                    a.download = name;
                    a.click();
                }
            };
        });

        // Extrair arquivo compactado na pasta atual
        document.querySelectorAll('.btn-extract').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation();
                if (busy) return;
                const name = this.getAttribute('data-name');
                const formData = new FormData();
                formData.append('extract_item', name);

                busy = true;
                document.body.style.cursor = 'progress';
                itemCounter.textContent = `Extraindo "${name}"...`;

                fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData })
                    .then(async (res) => {
                        let data = {};
                        try { data = await res.json(); } catch (err) { /* resposta não-JSON */ }
                        if (!res.ok || data.success === false) {
                            throw new Error(data.message || `O servidor respondeu com erro ${res.status}.`);
                        }
                    })
                    .catch((err) => alert(`Falha ao extrair: ${err.message}`))
                    .finally(() => {
                        busy = false;
                        document.body.style.cursor = '';
                        loadDirectory();
                    });
            };
        });

        // Compactar a partir de um item (abre o modal já com ele selecionado)
        document.querySelectorAll('.btn-compress').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation();
                openCompressModal([this.getAttribute('data-name')]);
            };
        });

        // Renomear item
        document.querySelectorAll('.btn-rename').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation();
                const oldName = this.getAttribute('data-name');
                const newName = prompt(`Novo nome para "${oldName}":`, oldName);
                if (!newName || newName.trim() === '' || newName === oldName) return;

                const formData = new FormData();
                formData.append('old_name', oldName);
                formData.append('new_name', newName.trim());

                fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) loadDirectory();
                        else alert(data.message || 'Erro ao renomear.');
                    });
            };
        });

        // Mover item (Abre o mini explorador)
        document.querySelectorAll('.btn-move').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation();
                const itemName = this.getAttribute('data-name');
                openMoveModal(itemName);
            };
        });

        // Botão flutuante de deletar item
        document.querySelectorAll('.btn-quick-delete').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation();
                const name = this.getAttribute('data-name');
                if (confirm(`Remover permanentemente "${name}"?`)) {
                    fetch(`api.php?dir=${encodeURIComponent(currentPath)}&delete=${encodeURIComponent(name)}`)
                        .then(() => loadDirectory());
                }
            };
        });
    }

    // --- LÓGICA DO MINI EXPLORADOR PARA MOVER ITENS ---
    function openMoveModal(itemName) {
        targetItemToMove = itemName;
        moveModalPath = '';
        document.getElementById('move-modal-title').textContent = `Mover "${itemName}" para:`;
        moveModal.style.display = 'flex';
        loadMoveModalDirectory();
    }

    function closeMoveModal() {
        moveModal.style.display = 'none';
        targetItemToMove = null;
    }

    moveModalClose.onclick = closeMoveModal;
    moveBtnCancel.onclick = closeMoveModal;
    moveModal.onclick = (e) => { if (e.target === moveModal) closeMoveModal(); };

    function loadMoveModalDirectory() {
        fetch(`api.php?dir=${encodeURIComponent(moveModalPath)}`)
            .then(res => res.json())
            .then(data => {
                moveExplorerGrid.innerHTML = '';
                moveModalPath = data.currentDir;
                moveCurrentPathLabel.textContent = '/' + moveModalPath;

                const items = data.items || [];

                if (items.length === 0) {
                    moveExplorerGrid.innerHTML = `<div style="text-align:center; padding:20px; color:#5d6677; font-family:monospace; font-size:12px;">Pasta vazia.</div>`;
                    return;
                }

                items.forEach(item => {
                    const isDir = item.type === 'directory';
                    const row = document.createElement('div');
                    row.className = 'move-grid-row';
                    row.style.cursor = isDir ? 'pointer' : 'default';
                    
                    let icon = '📄';
                    if (isDir) icon = '📁';
                    else if (item.category === 'Áudios') icon = '🎵';
                    else if (item.category === 'Vídeos') icon = '🎬';
                    else if (item.category === 'Imagens') icon = '🖼️';
                    
                    row.innerHTML = `
                        <div style="display: flex; align-items: center; gap: 8px; flex: 1; overflow: hidden;">
                            <span>${icon}</span>
                            <span style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="${item.name}">${item.name}</span>
                        </div>
                        <button class="btn-quick-delete-mini" data-name="${item.name}" title="Excluir">&times;</button>
                    `;

                    // Navega se for diretório
                    if (isDir) {
                        row.onclick = (e) => {
                            if (e.target.classList.contains('btn-quick-delete-mini')) return;
                            moveModalPath = moveModalPath ? `${moveModalPath}/${item.name}` : item.name;
                            loadMoveModalDirectory();
                        };
                    }

                    // Botão de deletar arquivo ou pasta direto pelo mini explorador
                    row.querySelector('.btn-quick-delete-mini').onclick = (e) => {
                        e.stopPropagation();
                        const tipo = isDir ? 'a pasta e todo o seu conteúdo' : 'o arquivo';
                        if (confirm(`Deseja apagar permanentemente ${tipo} "${item.name}"?`)) {
                            fetch(`api.php?dir=${encodeURIComponent(moveModalPath)}&delete=${encodeURIComponent(item.name)}`)
                                .then(() => {
                                    loadMoveModalDirectory();
                                    if (moveModalPath === currentPath) loadDirectory();
                                });
                        }
                    };

                    moveExplorerGrid.appendChild(row);
                });
            });
    }

    // Botão Voltar no mini explorador
    moveBtnBack.onclick = () => {
        if (!moveModalPath) return;
        const segments = moveModalPath.split('/');
        segments.pop();
        moveModalPath = segments.join('/');
        loadMoveModalDirectory();
    };

    // Criar nova pasta dentro do mini explorador
    moveBtnNewFolder.onclick = () => {
        const folderName = prompt("Nome da nova pasta:");
        if (!folderName) return;
        const formData = new FormData();
        formData.append('new_folder', folderName.trim());
        fetch(`api.php?dir=${encodeURIComponent(moveModalPath)}`, { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    loadMoveModalDirectory();
                    if (moveModalPath === currentPath) loadDirectory();
                } else {
                    alert(data.message || 'Erro ao criar pasta.');
                }
            });
    };

    // Confirmar a ação de mover
    moveBtnConfirm.onclick = () => {
        if (!targetItemToMove) return;

        const formData = new FormData();
        formData.append('move_item', targetItemToMove);
        formData.append('destination_dir', moveModalPath);

        fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    closeMoveModal();
                    loadDirectory();
                } else {
                    alert(data.message || 'Erro ao mover o item.');
                }
            });
    };

    // ---------- Modal de compactação ----------
    async function getCompressFormats() {
        if (compressFormats) return compressFormats;
        try {
            const res = await fetch('api.php?capabilities=1');
            const data = await res.json();
            if (Array.isArray(data.formats)) compressFormats = data.formats;
        } catch (e) { /* tenta de novo na próxima abertura */ }
        return compressFormats || [];
    }

    function iconFor(item) {
        if (item.type === 'directory') return '📁';
        if (item.category === 'Áudios') return '🎵';
        if (item.category === 'Vídeos') return '🎬';
        if (item.category === 'Imagens') return '🖼️';
        if (item.category === 'Compactados') return '🗜️';
        return '📄';
    }

    function selectedCompressNames() {
        return [...compressItemsEl.querySelectorAll('input:checked')].map(i => i.value);
    }

    function updateCompressSummary() {
        const names = selectedCompressNames();
        compressCount.textContent = `${names.length} selecionado(s)`;
        compressSelectAll.checked = names.length > 0 && names.length === currentItems.length;
        compressSelectAll.indeterminate = names.length > 0 && names.length < currentItems.length;

        if (!compressNameTouched) {
            if (names.length === 1) {
                const item = currentItems.find(i => i.name === names[0]);
                const dot = names[0].lastIndexOf('.');
                compressName.value = (item && item.type !== 'directory' && dot > 0) ? names[0].slice(0, dot) : names[0];
            } else {
                compressName.value = currentPath ? currentPath.split('/').pop() : 'arquivos';
            }
        }
    }

    function updateCompressFormat() {
        const opt = compressFormat.selectedOptions[0];
        compressExt.textContent = opt ? '.' + opt.getAttribute('data-ext') : '';
        compressLevel.disabled = compressFormat.value === 'tar';
    }

    async function openCompressModal(preselected = []) {
        if (busy) return;
        if (!currentItems.length) { alert('Esta pasta está vazia.'); return; }

        const formats = await getCompressFormats();
        if (!formats.length) {
            alert('Nenhum formato de compactação está disponível no servidor (habilite a extensão zip do PHP ou instale tar/7z).');
            return;
        }

        compressError.textContent = '';
        compressNameTouched = false;
        compressFormat.innerHTML = '';
        formats.forEach(f => {
            const opt = document.createElement('option');
            opt.value = f.id;
            opt.textContent = f.label;
            opt.setAttribute('data-ext', f.ext);
            compressFormat.appendChild(opt);
        });
        compressLevel.value = 'normal';
        updateCompressFormat();

        compressItemsEl.innerHTML = '';
        currentItems.forEach(item => {
            const row = document.createElement('label');
            row.className = 'compress-item';

            const cb = document.createElement('input');
            cb.type = 'checkbox';
            cb.value = item.name;
            cb.checked = preselected.includes(item.name);
            cb.onchange = updateCompressSummary;

            const icon = document.createElement('span');
            icon.textContent = iconFor(item);
            const name = document.createElement('span');
            name.className = 'ci-name';
            name.textContent = item.name;
            name.title = item.name;
            const size = document.createElement('span');
            size.className = 'ci-size';
            size.textContent = item.size;

            row.append(cb, icon, name, size);
            compressItemsEl.appendChild(row);
        });

        compressDest.textContent = `Destino: ${currentPath ? '/' + currentPath : '/'}`;
        updateCompressSummary();
        compressModal.style.display = 'flex';
        compressName.focus();
        compressName.select();
    }

    function closeCompressModal() {
        if (busy) return;
        compressModal.style.display = 'none';
    }

    function setCompressBusy(state) {
        busy = state;
        compressConfirm.disabled = state;
        compressCancel.disabled = state;
        compressConfirm.textContent = state ? 'Compactando...' : 'Compactar';
        document.body.style.cursor = state ? 'progress' : '';
    }

    compressName.oninput = () => { compressNameTouched = true; };
    compressFormat.onchange = updateCompressFormat;
    compressSelectAll.onchange = () => {
        compressItemsEl.querySelectorAll('input[type="checkbox"]').forEach(cb => { cb.checked = compressSelectAll.checked; });
        updateCompressSummary();
    };
    compressClose.onclick = closeCompressModal;
    compressCancel.onclick = closeCompressModal;
    compressModal.onclick = (e) => { if (e.target === compressModal) closeCompressModal(); };
    btnCompress.onclick = () => openCompressModal();

    compressConfirm.onclick = async () => {
        if (busy) return;
        const names = selectedCompressNames();
        const archiveName = compressName.value.trim();
        if (!names.length) { compressError.textContent = 'Selecione ao menos um item.'; return; }
        if (!archiveName) { compressError.textContent = 'Informe um nome para o arquivo.'; return; }
        compressError.textContent = '';

        const formData = new FormData();
        formData.append('compress_items', JSON.stringify(names));
        formData.append('archive_name', archiveName);
        formData.append('format', compressFormat.value);
        formData.append('level', compressLevel.value);

        setCompressBusy(true);
        try {
            const res = await fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData });
            let data = {};
            try { data = await res.json(); } catch (e) { /* resposta não-JSON */ }
            if (!res.ok || data.success === false) {
                throw new Error(data.message || `O servidor respondeu com erro ${res.status}.`);
            }
            setCompressBusy(false);
            closeCompressModal();
            loadDirectory();
        } catch (err) {
            setCompressBusy(false);
            compressError.textContent = `Falha ao compactar: ${err.message}`;
        }
    };

    // ---------- Editor de texto/código ----------
    const editorModal = document.getElementById('editor-modal');
    const editorText = document.getElementById('editor-text');
    const editorGutter = document.getElementById('editor-gutter');
    const editorFilename = document.getElementById('editor-filename');
    const editorDirty = document.getElementById('editor-dirty');
    const editorSave = document.getElementById('editor-save');
    const editorClose = document.getElementById('editor-close');
    const editorPos = document.getElementById('editor-pos');
    const editorMeta = document.getElementById('editor-meta');
    const editorMsg = document.getElementById('editor-msg');
    const TAB = '    ';

    let editor = null;       // { dir, name, mtime, eol, saved, saving }
    let gutterLines = 0;
    let editorMsgTimer = null;

    // Lê a resposta JSON da API e lança erro (com status) quando algo falha
    async function apiJson(res) {
        let data = {};
        try { data = await res.json(); } catch (e) { /* resposta não-JSON */ }
        if (!res.ok || data.success === false) {
            const err = new Error(data.message || `O servidor respondeu com erro ${res.status}.`);
            err.status = res.status;
            throw err;
        }
        return data;
    }

    const isEditorOpen = () => editorModal.classList.contains('is-open');
    const isEditorDirty = () => !!editor && editorText.value !== editor.saved;

    function setEditorMsg(text, kind = '', autoClearMs = 0) {
        clearTimeout(editorMsgTimer);
        editorMsg.textContent = text;
        editorMsg.className = 'editor-msg' + (kind ? ` is-${kind}` : '');
        if (autoClearMs) editorMsgTimer = setTimeout(() => { editorMsg.textContent = ''; editorMsg.className = 'editor-msg'; }, autoClearMs);
    }

    function updateEditorDirty() {
        const dirty = isEditorDirty();
        editorDirty.hidden = !dirty;
        editorSave.classList.toggle('is-dirty', dirty);
    }

    function updateEditorGutter() {
        const n = editorText.value.split('\n').length;
        if (n === gutterLines) return;
        gutterLines = n;
        editorGutter.textContent = Array.from({ length: n }, (_, i) => i + 1).join('\n');
        editorGutter.style.minWidth = `${String(n).length + 3}ch`;
    }

    function updateEditorPos() {
        const before = editorText.value.slice(0, editorText.selectionStart);
        const line = before.split('\n').length;
        const col = before.length - (before.lastIndexOf('\n') + 1) + 1;
        editorPos.textContent = `Ln ${line}, Col ${col}`;
    }

    async function openEditor(name, dir = currentPath) {
        try {
            const res = await fetch(`api.php?dir=${encodeURIComponent(dir)}&read_file=${encodeURIComponent(name)}`);
            const data = await apiJson(res);

            // A textarea normaliza quebras de linha para \n; lembramos o original para gravar igual
            const eol = data.content.includes('\r\n') ? '\r\n' : '\n';
            const text = data.content.replace(/\r\n?/g, '\n');

            editor = { dir, name, mtime: data.modified, eol, saved: text, saving: false };
            editorText.value = text;
            editorFilename.textContent = `${dir ? '/' + dir + '/' : '/'}${name}`;
            editorMeta.textContent = `UTF-8, ${eol === '\r\n' ? 'CRLF' : 'LF'}`;
            setEditorMsg('');

            gutterLines = 0;
            updateEditorGutter();
            updateEditorDirty();
            editorModal.classList.add('is-open');
            editorText.scrollTop = 0;
            editorText.scrollLeft = 0;
            editorGutter.scrollTop = 0;
            editorText.setSelectionRange(0, 0);
            updateEditorPos();
            editorText.focus();
        } catch (err) {
            alert(`Não foi possível abrir "${name}": ${err.message}`);
        }
    }

    function closeEditor() {
        if (!editor || editor.saving) return;
        if (isEditorDirty() && !confirm('Há alterações não salvas. Fechar mesmo assim?')) return;
        editorModal.classList.remove('is-open');
        editorText.value = '';
        editor = null;
    }

    async function saveEditor(force = false) {
        if (!editor || editor.saving) return;

        const text = editorText.value;
        const formData = new FormData();
        formData.append('save_file', editor.name);
        formData.append('content', editor.eol === '\r\n' ? text.replace(/\n/g, '\r\n') : text);
        formData.append('base_mtime', editor.mtime);
        if (force) formData.append('force', '1');

        editor.saving = true;
        editorSave.disabled = true;
        setEditorMsg('Salvando...');

        let overwrite = false;
        try {
            const res = await fetch(`api.php?dir=${encodeURIComponent(editor.dir)}`, { method: 'POST', body: formData });
            const data = await apiJson(res);
            editor.mtime = data.modified;
            editor.saved = text;
            updateEditorDirty();
            setEditorMsg('Salvo', 'ok', 2500);
            if (editor.dir === currentPath) loadDirectory(); // atualiza o tamanho na grade
        } catch (err) {
            if (err.status === 409) {
                overwrite = confirm(`${err.message}\n\nSobrescrever com a sua versão?`);
                setEditorMsg(overwrite ? '' : 'Não salvo: o arquivo mudou no servidor', overwrite ? '' : 'error');
            } else {
                setEditorMsg(`Falha ao salvar: ${err.message}`, 'error');
            }
        } finally {
            editor.saving = false;
            editorSave.disabled = false;
        }
        if (overwrite) saveEditor(true);
    }

    // Insere texto na seleção mantendo o histórico de desfazer (Ctrl+Z) quando o navegador permite
    function insertEditorText(text) {
        editorText.focus();
        if (!document.execCommand('insertText', false, text)) {
            editorText.setRangeText(text, editorText.selectionStart, editorText.selectionEnd, 'end');
            editorText.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    // Tab / Shift+Tab: indenta ou remove indentação da(s) linha(s) selecionada(s)
    function indentEditorSelection(outdent) {
        const v = editorText.value;
        const s = editorText.selectionStart;
        const e = editorText.selectionEnd;

        if (s === e && !outdent) { insertEditorText(TAB); return; }

        const start = s > 0 ? v.lastIndexOf('\n', s - 1) + 1 : 0;
        const end = (e > s && v[e - 1] === '\n') ? e - 1 : e;
        const block = v.slice(start, end);
        const joined = block.split('\n')
            .map(l => outdent ? l.replace(/^(?: {1,4}|\t)/, '') : TAB + l)
            .join('\n');
        if (joined === block) return;

        editorText.setSelectionRange(start, end);
        insertEditorText(joined);
        if (s === e) {
            const p = Math.max(start, s + (joined.length - block.length));
            editorText.setSelectionRange(p, p);
        } else {
            editorText.setSelectionRange(start, start + joined.length);
        }
    }

    editorText.addEventListener('keydown', (e) => {
        if (e.isComposing || e.ctrlKey || e.metaKey || e.altKey) return;
        if (e.key === 'Tab') {
            e.preventDefault();
            indentEditorSelection(e.shiftKey);
        } else if (e.key === 'Enter' && !e.shiftKey) {
            // Auto-indent: a nova linha herda a indentação da linha atual
            const v = editorText.value;
            const s = editorText.selectionStart;
            const lineStart = s > 0 ? v.lastIndexOf('\n', s - 1) + 1 : 0;
            const indent = v.slice(lineStart, s).match(/^[ \t]*/)[0];
            if (indent) {
                e.preventDefault();
                insertEditorText('\n' + indent);
            }
        }
    });

    editorText.addEventListener('input', () => {
        updateEditorGutter();
        updateEditorDirty();
        updateEditorPos();
    });
    editorText.addEventListener('scroll', () => { editorGutter.scrollTop = editorText.scrollTop; });
    document.addEventListener('selectionchange', () => {
        if (isEditorOpen() && document.activeElement === editorText) updateEditorPos();
    });

    // Ctrl+S (Cmd+S no Mac) salva; Esc fecha
    document.addEventListener('keydown', (e) => {
        if (!isEditorOpen()) return;
        if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 's') {
            e.preventDefault();
            saveEditor();
        } else if (e.key === 'Escape') {
            e.preventDefault();
            closeEditor();
        }
    }, true);

    window.addEventListener('beforeunload', (e) => {
        if (isEditorOpen() && isEditorDirty()) { e.preventDefault(); e.returnValue = ''; }
    });

    editorSave.onclick = () => saveEditor();
    editorClose.onclick = closeEditor;

    // Controle do Lightbox
    function openMediaModal(htmlContent, title) {
        modalBody.innerHTML = htmlContent;
        modalTitle.textContent = title;
        mediaModal.style.display = 'flex';
    }

    function closeMediaModal() {
        const activeMedia = modalBody.querySelector('audio, video');
        if (activeMedia) activeMedia.pause();
        mediaModal.style.display = 'none';
        modalBody.innerHTML = '';
    }

    modalClose.onclick = closeMediaModal;
    mediaModal.onclick = (e) => { if (e.target === mediaModal) closeMediaModal(); };

    // Lógica de navegação para subida de nível (Voltar)
    const handleBackNavigation = (e) => {
        if (e) e.preventDefault(); 
        if (!currentPath) return;
        
        const segments = currentPath.split('/');
        segments.pop();
        currentPath = segments.join('/');
        loadDirectory();
    };

    if (window.PointerEvent) {
        btnBack.addEventListener('pointerdown', handleBackNavigation);
    } else {
        btnBack.addEventListener('touchstart', handleBackNavigation);
        btnBack.onclick = handleBackNavigation;
    }

    // Criar Nova Pasta
    btnNewFolder.onclick = () => {
        const folderName = prompt("Nome da nova subpasta:");
        if (!folderName) return;
        const formData = new FormData();
        formData.append('new_folder', folderName);
        fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData }).then(() => loadDirectory());
    };

    // Criar Novo Arquivo (e já abrir no editor, se for texto/código)
    btnNewFile.onclick = async () => {
        const raw = prompt('Nome do novo arquivo (ex.: notas.txt, index.php):');
        if (raw === null) return;
        const name = raw.trim();
        if (!name) return;
        if (/[\/\\]/.test(name)) { alert('O nome do arquivo não pode conter "/" ou "\\".'); return; }

        const formData = new FormData();
        formData.append('new_file', name);
        try {
            const res = await fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData });
            const data = await apiJson(res);
            loadDirectory();
            if (data.editable) openEditor(data.name);
        } catch (err) {
            alert(`Falha ao criar o arquivo: ${err.message}`);
        }
    };

    // Envio de Arquivos
    function uploadFile(file) {
        const formData = new FormData();
        formData.append('file', file);
        itemCounter.textContent = `Enviando "${file.name}"...`;

        fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData })
            .then(async (res) => {
                let data = {};
                try { data = await res.json(); } catch (e) { /* resposta não-JSON */ }
                if (!res.ok || data.success === false) {
                    throw new Error(data.message || `O servidor respondeu com erro ${res.status}.`);
                }
            })
            .catch((err) => alert(`Falha no upload: ${err.message}`))
            .finally(() => {
                fileInput.value = '';
                loadDirectory();
            });
    }

    fileInput.onchange = () => { if (fileInput.files.length > 0) uploadFile(fileInput.files[0]); };
    uploadForm.addEventListener('submit', (e) => {
        e.preventDefault();
        if (fileInput.files.length > 0) uploadFile(fileInput.files[0]);
    });

    loadDirectory();
});