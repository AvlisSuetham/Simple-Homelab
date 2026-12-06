document.addEventListener('DOMContentLoaded', () => {
    let currentPath = ''; 

    const explorerGrid = document.getElementById('explorer-grid');
    const currentPathInput = document.getElementById('current-path');
    const itemCounter = document.getElementById('item-counter');
    const btnBack = document.getElementById('btn-back');
    const btnNewFolder = document.getElementById('btn-new-folder');
    const fileInput = document.getElementById('file-input');
    const uploadForm = document.getElementById('upload-form');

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

                    itemDiv.innerHTML = `
                        <div class="item-actions-top">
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