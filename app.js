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
                        
                        // Alerta crítico visual se passar de 90% de uso
                        if (info.percentage > 90) {
                            storageProgressEl.style.boxShadow = '0 0 10px #ff007f';
                            storageProgressEl.style.background = 'var(--pink-accent)';
                        } else {
                            storageProgressEl.style.boxShadow = '0 0 8px var(--cyan-accent)';
                            storageProgressEl.style.background = 'linear-gradient(90deg, var(--cyan-accent), var(--pink-accent))';
                        }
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

                    // Define o ícone grande com base no tipo de arquivo
                    let icon = '📄';
                    let iconClass = 'item-file';

                    if (item.type === 'directory') {
                        icon = '📁';
                        iconClass = 'item-folder';
                    } else if (item.category === 'Imagens') {
                        icon = '🖼️';
                        iconClass = 'item-media';
                    } else if (item.category === 'Vídeos') {
                        icon = '🎬';
                        iconClass = 'item-media';
                    } else if (item.category === 'Compactados') {
                        icon = '📦';
                    }

                    itemDiv.innerHTML = `
                        <button class="btn-quick-delete" data-name="${item.name}" title="Excluir">&times;</button>
                        <div class="item-icon ${iconClass}">${icon}</div>
                        <div class="item-name" title="${item.name}">${item.name}</div>
                    `;
                    explorerGrid.appendChild(itemDiv);
                });

                bindGridEvents();
            });
    }

    function bindGridEvents() {
        // Clique no bloco para abrir pastas ou visualizar mídias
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
                } else {
                    // Arquivos comuns fazem download direto
                    const a = document.createElement('a');
                    a.href = fileUrl;
                    a.download = name;
                    a.click();
                }
            };
        });

        // Botão flutuante de deletar item
        document.querySelectorAll('.btn-quick-delete').forEach(btn => {
            btn.onclick = function(e) {
                e.stopPropagation(); // Impede o clique de ativar a abertura do arquivo/pasta
                const name = this.getAttribute('data-name');
                if (confirm(`Remover permanentemente "${name}"?`)) {
                    fetch(`api.php?dir=${encodeURIComponent(currentPath)}&delete=${encodeURIComponent(name)}`)
                        .then(() => loadDirectory());
                }
            };
        });
    }

    // Controle do Lightbox
    function openMediaModal(htmlContent, title) {
        modalBody.innerHTML = htmlContent;
        modalTitle.textContent = title;
        mediaModal.style.display = 'flex';
    }

    function closeMediaModal() {
        mediaModal.style.display = 'none';
        modalBody.innerHTML = ''; // Limpa para parar a reprodução do vídeo em background
    }

    modalClose.onclick = closeMediaModal;
    mediaModal.onclick = (e) => { if (e.target === mediaModal) closeMediaModal(); };

    // Lógica de navegação para subida de nível (Voltar) - Otimizada para Mobile e Desktop
    const handleBackNavigation = (e) => {
        if (e) e.preventDefault(); 
        if (!currentPath) return;
        
        const segments = currentPath.split('/');
        segments.pop();
        currentPath = segments.join('/');
        loadDirectory();
    };

    // Vincula listeners rápidos baseados em ponteiros para mitigar delay de toque no mobile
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
    fileInput.onchange = () => { if(fileInput.files.length > 0) document.getElementById('btn-submit-upload').click(); };
    uploadForm.addEventListener('submit', (e) => {
        e.preventDefault();
        const formData = new FormData();
        formData.append('file', fileInput.files[0]);
        fetch(`api.php?dir=${encodeURIComponent(currentPath)}`, { method: 'POST', body: formData }).then(() => {
            fileInput.value = '';
            loadDirectory();
        });
    });

    loadDirectory();
});