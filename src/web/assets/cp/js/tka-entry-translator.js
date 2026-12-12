/**
 * TKA Translations - Side-by-Side Entry Translator Controller
 */

class TkaEntryTranslatorManager {
    constructor(config) {
        this.config = config || {};
        this.sections = this.config.sections || [];
        this.sites = this.config.sites || [];
        this.selectedSectionId = this.sections.length > 0 ? this.sections[0].id : null;
        this.sourceSiteId = this.config.defaultSourceSiteId || (this.sites[0] ? this.sites[0].id : null);
        this.targetSiteId = this.config.defaultTargetSiteId || (this.sites[1] ? this.sites[1].id : this.sourceSiteId);
        this.selectedEntryId = null;
        this.hasAi = Boolean(this.config.hasAi);

        this.entriesList = [];
        this.entryData = null;
        this.dirtyValues = {
            title: null,
            slug: null,
            fields: {},
            matrix: {}
        };
        this.matrixFieldMap = new Map();
        this.matrixChainMap = new Map();

        this.isLoading = false;
        this.isSaving = false;
        this.isAiTranslating = false;
        this.hideEmptyFields = true; // Hide empty fields by default to reduce clutter
        this.searchQuery = '';
        this.statusFilter = 'all';

        this.bindElements();
        this.bindEvents();

        if (this.selectedSectionId) {
            this.loadEntries();
        }
    }

    bindElements() {
        this.container = document.querySelector('.tka-entries-container');
        if (!this.container) return;

        this.sectionPills = this.container.querySelectorAll('.tka-section-pill');
        this.sourceSiteSelect = this.container.querySelector('#tka-source-site-select');
        this.targetSiteSelect = this.container.querySelector('#tka-target-site-select');
        this.entrySearchInput = this.container.querySelector('#tka-entry-search');
        this.statusFilterSelect = this.container.querySelector('#tka-entry-status-filter');
        this.entryListContainer = this.container.querySelector('#tka-entry-list');
        this.editorContainer = this.container.querySelector('#tka-entry-editor-workspace');
    }

    bindEvents() {
        // Section Pills
        this.sectionPills.forEach(pill => {
            pill.addEventListener('click', (e) => {
                const sId = parseInt(e.currentTarget.getAttribute('data-section-id'), 10);
                this.setSection(sId);
            });
        });

        // Site selects
        if (this.sourceSiteSelect) {
            this.sourceSiteSelect.addEventListener('change', () => {
                this.sourceSiteId = parseInt(this.sourceSiteSelect.value, 10);
                this.loadEntries();
            });
        }
        if (this.targetSiteSelect) {
            this.targetSiteSelect.addEventListener('change', () => {
                this.targetSiteId = parseInt(this.targetSiteSelect.value, 10);
                this.loadEntries();
            });
        }

        // Search & Filter
        if (this.entrySearchInput) {
            let timeout;
            this.entrySearchInput.addEventListener('input', () => {
                clearTimeout(timeout);
                timeout = setTimeout(() => {
                    this.searchQuery = this.entrySearchInput.value.trim();
                    this.loadEntries();
                }, 250);
            });
        }

        if (this.statusFilterSelect) {
            this.statusFilterSelect.addEventListener('change', () => {
                this.statusFilter = this.statusFilterSelect.value;
                this.loadEntries();
            });
        }

        // Global Shortcuts (Cmd+S / Ctrl+S)
        window.addEventListener('keydown', (e) => {
            if ((e.metaKey || e.ctrlKey) && e.key === 's') {
                e.preventDefault();
                if (this.hasDirtyChanges && !this.isSaving) {
                    this.saveTargetEntry();
                }
            }
        });

        // Warn before unload
        window.addEventListener('beforeunload', (e) => {
            if (this.hasDirtyChanges) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
    }

    get hasDirtyChanges() {
        return this.dirtyValues.title !== null
            || this.dirtyValues.slug !== null
            || Object.keys(this.dirtyValues.fields).length > 0
            || Object.keys(this.dirtyValues.matrix).length > 0;
    }

    setSection(sectionId) {
        if (this.hasDirtyChanges && !confirm('You have unsaved changes. Discard and switch section?')) {
            return;
        }

        this.selectedSectionId = sectionId;
        this.selectedEntryId = null;
        this.dirtyValues = { title: null, slug: null, fields: {}, matrix: {} };

        this.sectionPills.forEach(p => {
            if (parseInt(p.getAttribute('data-section-id'), 10) === sectionId) {
                p.classList.add('active');
            } else {
                p.classList.remove('active');
            }
        });

        this.loadEntries();
    }

    async loadEntries() {
        if (!this.selectedSectionId) return;

        if (this.entryListContainer) {
            this.entryListContainer.innerHTML = `<li style="padding: 20px; text-align: center; color: var(--secondary-text-color);">Loading entries…</li>`;
        }

        try {
            const url = Craft.getActionUrl('tka-translations/entries/get-entries', {
                sectionId: this.selectedSectionId,
                sourceSiteId: this.sourceSiteId,
                targetSiteId: this.targetSiteId,
                search: this.searchQuery,
                status: this.statusFilter,
            });

            const res = await fetch(url, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();

            if (data.success) {
                this.entriesList = data.items || [];
                this.renderEntryList();

                // Auto-select first entry if none selected
                if (this.entriesList.length > 0 && !this.selectedEntryId) {
                    this.selectEntry(this.entriesList[0].id);
                } else if (this.entriesList.length === 0) {
                    this.renderEmptyWorkspace('No entries found in this section matching your filters.');
                }
            }
        } catch (err) {
            console.error('Failed to load entries', err);
        }
    }

    renderEntryList() {
        if (!this.entryListContainer) return;

        if (this.entriesList.length === 0) {
            this.entryListContainer.innerHTML = `<li style="padding: 20px; text-align: center; color: var(--secondary-text-color);">No entries found.</li>`;
            return;
        }

        let html = '';
        this.entriesList.forEach(item => {
            const isActive = item.id === this.selectedEntryId;
            let badge = '';
            if (item.status === 'translated') {
                badge = `<span class="tka-badge-translated">Translated (100%)</span>`;
            } else if (item.status === 'partial') {
                badge = `<span class="tka-badge-partial">Partial (${item.translatedFields}/${item.totalFields})</span>`;
            } else {
                badge = `<span class="tka-badge-missing">Untranslated (${item.translatedFields}/${item.totalFields})</span>`;
            }

            html += `
                <li class="tka-entry-item ${isActive ? 'active' : ''}" data-entry-id="${item.id}">
                    <div class="tka-entry-title">${this.escapeHtml(item.title)}</div>
                    <div class="tka-entry-meta">
                        <span>${item.postDate ? item.postDate.split(' ')[0] : ''}</span>
                        ${badge}
                    </div>
                </li>
            `;
        });

        this.entryListContainer.innerHTML = html;

        // Bind clicks
        this.entryListContainer.querySelectorAll('.tka-entry-item').forEach(li => {
            li.addEventListener('click', (e) => {
                const eId = parseInt(e.currentTarget.getAttribute('data-entry-id'), 10);
                this.selectEntry(eId);
            });
        });
    }

    async selectEntry(entryId) {
        if (this.hasDirtyChanges && !confirm('You have unsaved changes. Discard and switch entry?')) {
            return;
        }

        this.selectedEntryId = entryId;
        this.dirtyValues = { title: null, slug: null, fields: {}, matrix: {} };

        // Update active class in sidebar
        if (this.entryListContainer) {
            this.entryListContainer.querySelectorAll('.tka-entry-item').forEach(li => {
                if (parseInt(li.getAttribute('data-entry-id'), 10) === entryId) {
                    li.classList.add('active');
                } else {
                    li.classList.remove('active');
                }
            });
        }

        if (this.editorContainer) {
            this.editorContainer.innerHTML = `<div class="tka-empty-workspace">Loading entry comparison data…</div>`;
        }

        try {
            const url = Craft.getActionUrl('tka-translations/entries/get-entry-data', {
                entryId: entryId,
                sourceSiteId: this.sourceSiteId,
                targetSiteId: this.targetSiteId,
            });

            const res = await fetch(url, {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await res.json();

            if (data.success && data.data) {
                this.entryData = data.data;
                this.renderEditor();
            } else {
                this.renderEmptyWorkspace(data.message || 'Could not load entry data.');
            }
        } catch (err) {
            console.error(err);
            this.renderEmptyWorkspace('Failed to load entry details.');
        }
    }

    getChainKey(chain) {
        return chain.map(step => `${step.m}:${step.i}`).join('>');
    }

    getDirtyMatrixValue(chain, fieldHandle) {
        let cursor = this.dirtyValues.matrix;
        for (let idx = 0; idx < chain.length; idx++) {
            const step = chain[idx];
            const blockObj = cursor?.[step.m]?.[step.i];
            if (!blockObj) return undefined;
            if (idx === chain.length - 1) {
                return blockObj[fieldHandle];
            }
            cursor = blockObj._nested;
        }
        return undefined;
    }

    setDirtyMatrixValue(chain, fieldHandle, val) {
        let cursor = this.dirtyValues.matrix;
        for (let idx = 0; idx < chain.length; idx++) {
            const step = chain[idx];
            if (!cursor[step.m]) cursor[step.m] = {};
            if (!cursor[step.m][step.i]) cursor[step.m][step.i] = {};
            if (step.id) {
                cursor[step.m][step.i]._blockId = step.id;
            }
            if (idx === chain.length - 1) {
                cursor[step.m][step.i][fieldHandle] = val;
            } else {
                if (!cursor[step.m][step.i]._nested) cursor[step.m][step.i]._nested = {};
                cursor = cursor[step.m][step.i]._nested;
            }
        }
    }

    renderFieldCard({ field, currentTgtVal, dataAttrs, aiBtnAttrs, copyBtnClass, copyBtnAttrs, extraStyle = '' }) {
        const srcVal = (field.sourceValue || '').trim();
        const isHtml = field.type === 'html';
        const isTextarea = field.type === 'textarea' || isHtml;
        const typeLabel = field.type === 'link' ? 'LINK TEXT' : String(field.type || 'text').toUpperCase();

        const inputHtml = isTextarea
            ? `
                <textarea class="tka-target-input tka-target-textarea ${isHtml ? 'html' : ''}"
                          ${dataAttrs}
                          placeholder="Enter translation…">${this.escapeHtml(currentTgtVal)}</textarea>
            `
            : `
                <input type="text"
                       class="tka-target-input"
                       ${dataAttrs}
                       value="${this.escapeHtml(currentTgtVal)}"
                       placeholder="Enter translation…">
            `;

        const aiButton = (this.hasAi && srcVal !== '') ? `
            <button type="button" class="tka-field-ai-btn ${aiBtnAttrs.className || ''}" ${aiBtnAttrs.attrs} title="Translate with AI">✨ AI</button>
        ` : '';

        const notTranslatableBadge = (field.translatable === false) ? `
            <span class="tka-field-type-badge" style="background: rgba(220, 53, 69, 0.1); color: #dc3545;" title="This field is not set to 'Translate for each site' in Craft CMS settings">SHARED</span>
        ` : '';

        const metaBadge = field.meta ? `
            <span class="tka-field-meta" title="Link target">${this.escapeHtml(field.meta)}</span>
        ` : '';

        const emptyLabel = field.isMatrixField ? '(Empty)' : '(Empty in source)';
        const sourceBoxClass = `tka-source-box ${!srcVal ? 'empty' : ''} ${field.type === 'textarea' ? 'tka-source-box--pre' : ''}`.trim();

        return `
            <div class="tka-field-card" ${extraStyle ? `style="${extraStyle}"` : ''} ${field.cardDataAttr || ''}>
                <div class="tka-field-header">
                    <div class="tka-field-label">
                        <span>${this.escapeHtml(field.name)}</span>
                        <span class="tka-field-type-badge">${this.escapeHtml(typeLabel)}</span>
                        ${metaBadge}
                        ${notTranslatableBadge}
                    </div>
                    <div class="tka-dirty-indicator" style="display: none;" title="Unsaved change"></div>
                </div>

                <div class="tka-field-grid">
                    <div>
                        <div class="${sourceBoxClass}">
                            ${srcVal ? (isHtml ? field.sourceValue : this.escapeHtml(field.sourceValue)) : emptyLabel}
                        </div>
                        ${srcVal ? `
                            <div class="tka-source-actions">
                                <button type="button" class="tka-mini-action-btn ${copyBtnClass}" ${copyBtnAttrs}>Copy to Target</button>
                            </div>
                        ` : ''}
                    </div>

                    <div class="tka-target-box">
                        ${inputHtml}
                        <div class="tka-target-actions">
                            ${aiButton}
                        </div>
                    </div>
                </div>
            </div>
        `;
    }

    renderMatrixFieldCard(bf, chain, chainKey) {
        const dirtyVal = this.getDirtyMatrixValue(chain, bf.handle);
        const currentTgt = dirtyVal ?? (bf.targetValue || '');
        const safeChainKey = this.escapeHtml(chainKey);
        const safeFieldHandle = this.escapeHtml(bf.handle);
        const dataAttrs = `data-matrix-key="${safeChainKey}" data-block-field="${safeFieldHandle}"`;

        this.matrixFieldMap.set(`${chainKey}::${bf.handle}`, bf);

        return this.renderFieldCard({
            field: { ...bf, isMatrixField: true },
            currentTgtVal: currentTgt,
            dataAttrs,
            aiBtnAttrs: { className: 'tka-matrix-ai-btn', attrs: dataAttrs },
            copyBtnClass: 'tka-copy-matrix-to-target-btn',
            copyBtnAttrs: dataAttrs,
            extraStyle: 'margin-bottom: 8px;',
        });
    }

    renderMatrixSection(m, parentChain = [], isNested = false) {
        if (!m || !Array.isArray(m.blocks)) return '';

        let blocksHtml = '';
        let visibleBlocksCount = 0;

        m.blocks.forEach(b => {
            const chain = [...parentChain, { m: m.handle, i: b.index, id: b.targetId || b.sourceId }];
            const chainKey = this.getChainKey(chain);
            this.matrixChainMap.set(chainKey, chain);

            const tabBuckets = new Map();
            const ensureTab = (tabName) => {
                const key = tabName || 'Content';
                if (!tabBuckets.has(key)) {
                    tabBuckets.set(key, []);
                }
                return tabBuckets.get(key);
            };

            let blockVisibleItems = 0;

            (b.fields || []).forEach(bf => {
                const bSrcVal = (bf.sourceValue || '').trim();
                const dirtyVal = this.getDirtyMatrixValue(chain, bf.handle);
                const bCurrentTgt = dirtyVal ?? (bf.targetValue || '');
                const bTgtVal = String(bCurrentTgt || '').trim();

                if (this.hideEmptyFields && bSrcVal === '' && bTgtVal === '') {
                    return;
                }

                blockVisibleItems++;
                ensureTab(bf.tabName).push(this.renderMatrixFieldCard(bf, chain, chainKey));
            });

            (b.nestedMatrixFields || []).forEach(nm => {
                const nestedHtml = this.renderMatrixSection(nm, chain, true);
                if (nestedHtml) {
                    blockVisibleItems++;
                    ensureTab(nm.tabName).push(nestedHtml);
                }
            });

            if (this.hideEmptyFields && blockVisibleItems === 0) {
                return;
            }

            visibleBlocksCount++;

            const visibleTabs = Array.from(tabBuckets.entries()).filter(([, items]) => items.length > 0);
            let blockFieldsHtml = '';

            if (visibleTabs.length > 1) {
                blockFieldsHtml = visibleTabs.map(([tabName, items]) => `
                    <div class="tka-block-tab-section">
                        <div class="tka-block-tab-header">
                            <span>${this.escapeHtml(tabName)}</span>
                        </div>
                        <div class="tka-block-tab-fields">
                            ${items.join('')}
                        </div>
                    </div>
                `).join('');
            } else {
                blockFieldsHtml = visibleTabs.map(([, items]) => items.join('')).join('');
            }

            blocksHtml += `
                <div class="tka-matrix-block-card">
                    <div class="tka-matrix-block-header">
                        <span>#${b.index + 1} <strong>${this.escapeHtml(b.typeName)}</strong></span>
                        <span class="light" style="font-size: 11px;">Type: <code>${this.escapeHtml(b.typeHandle)}</code></span>
                    </div>
                    <div class="tka-matrix-block-fields">
                        ${blockFieldsHtml}
                    </div>
                </div>
            `;
        });

        if (this.hideEmptyFields && visibleBlocksCount === 0) {
            return '';
        }

        const sectionClass = isNested ? 'tka-nested-matrix-section' : 'tka-matrix-section';
        const headerClass = isNested ? 'tka-nested-matrix-header' : 'tka-matrix-header';
        const titleHtml = isNested
            ? `<h4 style="margin: 0;">${this.escapeHtml(m.name)}</h4>`
            : `<h3 style="margin: 0;">${this.escapeHtml(m.name)} (Page Builder)</h3>`;

        return `
            <div class="${sectionClass}">
                <div class="${headerClass}">
                    ${titleHtml}
                    <span class="light" style="font-size: 12px;">${visibleBlocksCount} of ${m.blocks.length} block(s) shown</span>
                </div>
                <div style="display: flex; flex-direction: column; gap: 12px;">
                    ${blocksHtml || '<div class="light" style="padding: 10px;">All fields in this section are currently empty.</div>'}
                </div>
            </div>
        `;
    }

    renderEditor() {
        if (!this.editorContainer || !this.entryData) return;

        this.matrixFieldMap = new Map();
        this.matrixChainMap = new Map();

        const { entry, sourceSite, targetSite, fields, matrixFields } = this.entryData;

        const fieldTabBuckets = new Map();
        const ensureFieldTab = (tabName) => {
            const key = tabName || 'Content';
            if (!fieldTabBuckets.has(key)) {
                fieldTabBuckets.set(key, []);
            }
            return fieldTabBuckets.get(key);
        };

        fields.forEach(f => {
            const isTitle = f.handle === 'title';
            const isSlug = f.handle === 'slug';
            const srcVal = (f.sourceValue || '').trim();
            const currentTgtVal = isTitle
                ? (this.dirtyValues.title ?? (f.targetValue || ''))
                : (isSlug
                    ? (this.dirtyValues.slug ?? (f.targetValue || ''))
                    : (this.dirtyValues.fields[f.handle] ?? (f.targetValue || '')));
            const tgtVal = String(currentTgtVal || '').trim();

            // If hideEmptyFields is active, skip fields where both source and target are empty (except title & slug)
            if (this.hideEmptyFields && !isTitle && !isSlug && srcVal === '' && tgtVal === '') {
                return;
            }

            const safeHandle = this.escapeHtml(f.handle);
            const cardHtml = this.renderFieldCard({
                field: { ...f, cardDataAttr: `data-field-handle="${safeHandle}"` },
                currentTgtVal,
                dataAttrs: `data-field="${safeHandle}"`,
                aiBtnAttrs: { className: '', attrs: `data-field="${safeHandle}"` },
                copyBtnClass: 'tka-copy-to-target-btn',
                copyBtnAttrs: `data-field="${safeHandle}"`,
            });

            ensureFieldTab(f.tabName).push(cardHtml);
        });

        const visibleFieldTabs = Array.from(fieldTabBuckets.entries()).filter(([, items]) => items.length > 0);
        let fieldsHtml = '';
        if (visibleFieldTabs.length > 1) {
            fieldsHtml = visibleFieldTabs.map(([tabName, items]) => `
                <div class="tka-block-tab-section">
                    <div class="tka-block-tab-header">
                        <span>${this.escapeHtml(tabName)}</span>
                    </div>
                    <div class="tka-block-tab-fields">
                        ${items.join('')}
                    </div>
                </div>
            `).join('');
        } else {
            fieldsHtml = visibleFieldTabs.map(([, items]) => items.join('')).join('');
        }

        // Matrix Blocks (Page Builder + nested Matrix fields)
        let matrixHtml = '';
        if (matrixFields && matrixFields.length > 0) {
            matrixFields.forEach(m => {
                matrixHtml += this.renderMatrixSection(m, [], false);
            });
        }

        const headingTarget = entry.title ? entry.title : `#${entry.id}`;

        const template = `
            <div class="tka-entry-editor">
                <!-- Editor Sticky Topbar -->
                <div class="tka-editor-topbar">
                    <div class="tka-editor-title-group">
                        <h2>${this.escapeHtml(entry.typeName)}: ${this.escapeHtml(headingTarget)}</h2>
                        <div class="light">
                            Section: <strong>${this.escapeHtml(entry.sectionName)}</strong> •
                            Source: <strong>${this.escapeHtml(sourceSite.name)} (${sourceSite.language})</strong> →
                            Target: <strong>${this.escapeHtml(targetSite.name)} (${targetSite.language})</strong>
                        </div>
                    </div>

                    <div class="tka-editor-actions">
                        <label class="tka-hide-empty-toggle" title="Hide fields that are empty in both source and target">
                            <input type="checkbox" id="tka-toggle-hide-empty" ${this.hideEmptyFields ? 'checked' : ''}>
                            ${this.escapeHtml(Craft.t('tka-translations', 'Hide empty fields') || 'Hide empty fields')}
                        </label>

                        ${entry.cpEditUrl ? `
                            <a href="${entry.cpEditUrl}" target="_blank" class="btn small" title="Open native entry editor in new tab">
                                ↗ Native Editor
                            </a>
                        ` : ''}

                        ${this.hasAi ? `
                            <button type="button" class="btn secondary" id="tka-ai-translate-entry-btn">
                                ✨ AI Translate Entire Entry
                            </button>
                        ` : ''}

                        <button type="button" class="btn submit" id="tka-save-entry-btn">
                            Save Target Entry (Ctrl+S)
                        </button>
                    </div>
                </div>

                <!-- Comparison Grid Headers -->
                <div class="tka-comparison-grid-header">
                    <div class="tka-col-header">
                        <span>Source: ${this.escapeHtml(sourceSite.name)}</span>
                        <span class="badge">${sourceSite.language}</span>
                    </div>
                    <div class="tka-col-header">
                        <span>Target: ${this.escapeHtml(targetSite.name)}</span>
                        <span class="badge">${targetSite.language}</span>
                    </div>
                </div>

                <!-- Standard Custom Fields -->
                <div class="tka-fields-list">
                    ${fieldsHtml}
                </div>

                <!-- Matrix / Page Builder Blocks -->
                ${matrixHtml}
            </div>
        `;

        this.editorContainer.innerHTML = template;
        this.bindEditorEvents();
    }

    bindEditorEvents() {
        if (!this.editorContainer) return;

        // Hide Empty Fields Toggle
        const hideEmptyToggle = this.editorContainer.querySelector('#tka-toggle-hide-empty');
        if (hideEmptyToggle) {
            hideEmptyToggle.addEventListener('change', (e) => {
                this.hideEmptyFields = e.target.checked;
                this.renderEditor();
            });
        }

        // Topbar buttons
        const saveBtn = this.editorContainer.querySelector('#tka-save-entry-btn');
        if (saveBtn) saveBtn.addEventListener('click', () => this.saveTargetEntry());

        const aiAllBtn = this.editorContainer.querySelector('#tka-ai-translate-entry-btn');
        if (aiAllBtn) aiAllBtn.addEventListener('click', () => this.aiTranslateEntireEntry());

        // Field inputs (listen to both input and change events)
        const handleInputChange = (e) => {
            const fHandle = e.target.getAttribute('data-field');
            const mKey = e.target.getAttribute('data-matrix-key');
            const bField = e.target.getAttribute('data-block-field');
            const val = e.target.value;

            if (fHandle) {
                if (fHandle === 'title') this.dirtyValues.title = val;
                else if (fHandle === 'slug') this.dirtyValues.slug = val;
                else this.dirtyValues.fields[fHandle] = val;
            } else if (mKey && bField) {
                const chain = this.matrixChainMap.get(mKey);
                if (chain) {
                    this.setDirtyMatrixValue(chain, bField, val);
                }
            }
        };

        this.editorContainer.querySelectorAll('.tka-target-input').forEach(input => {
            input.addEventListener('input', handleInputChange);
            input.addEventListener('change', handleInputChange);
        });

        // Copy source to target buttons (standard fields)
        this.editorContainer.querySelectorAll('.tka-copy-to-target-btn').forEach(btn => {
            btn.addEventListener('click', (e) => {
                const fHandle = e.currentTarget.getAttribute('data-field');
                const fieldObj = this.entryData.fields.find(f => f.handle === fHandle);
                if (fieldObj) {
                    const input = this.editorContainer.querySelector(`.tka-target-input[data-field="${CSS.escape(fHandle)}"]`);
                    if (input) {
                        input.value = fieldObj.sourceValue || '';
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            });
        });

        // Copy source to target buttons (matrix block fields)
        this.editorContainer.querySelectorAll('.tka-copy-matrix-to-target-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                const mKey = btn.getAttribute('data-matrix-key');
                const bField = btn.getAttribute('data-block-field');
                const fieldObj = this.matrixFieldMap.get(`${mKey}::${bField}`);

                if (fieldObj) {
                    const input = this.editorContainer.querySelector(
                        `.tka-target-input[data-matrix-key="${CSS.escape(mKey)}"][data-block-field="${CSS.escape(bField)}"]`
                    );
                    if (input) {
                        input.value = fieldObj.sourceValue || '';
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
            });
        });

        // Single field AI buttons
        this.editorContainer.querySelectorAll('.tka-field-ai-btn:not(.tka-matrix-ai-btn)').forEach(btn => {
            btn.addEventListener('click', async (e) => {
                const fHandle = e.currentTarget.getAttribute('data-field');
                const fieldObj = this.entryData.fields.find(f => f.handle === fHandle);
                if (!fieldObj || !fieldObj.sourceValue) return;

                const input = this.editorContainer.querySelector(`.tka-target-input[data-field="${CSS.escape(fHandle)}"]`);
                btn.disabled = true;
                btn.textContent = '…';

                await this.aiTranslateSingleField(fieldObj.sourceValue, input, btn);
            });
        });

        // Matrix field AI buttons
        this.editorContainer.querySelectorAll('.tka-matrix-ai-btn').forEach(btn => {
            btn.addEventListener('click', async () => {
                const mKey = btn.getAttribute('data-matrix-key');
                const bField = btn.getAttribute('data-block-field');
                const fieldObj = this.matrixFieldMap.get(`${mKey}::${bField}`);

                if (!fieldObj || !fieldObj.sourceValue) return;

                const input = this.editorContainer.querySelector(
                    `.tka-target-input[data-matrix-key="${CSS.escape(mKey)}"][data-block-field="${CSS.escape(bField)}"]`
                );
                btn.disabled = true;
                btn.textContent = '…';

                await this.aiTranslateSingleField(fieldObj.sourceValue, input, btn);
            });
        });
    }

    async aiTranslateSingleField(sourceText, targetInputElement, btnElement) {
        if (!this.entryData) return;
        const sourceLang = this.entryData.sourceSite.language;
        const targetLang = this.entryData.targetSite.language;

        try {
            const formData = new FormData();
            formData.append(Craft.csrfTokenName, Craft.csrfTokenValue);
            formData.append('text', sourceText);
            formData.append('sourceLocale', sourceLang);
            formData.append('targetLocale', targetLang);

            const res = await fetch(Craft.getActionUrl('tka-translations/entries/ai-translate-field'), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });

            const data = await res.json();
            if (data.success && data.translation) {
                if (targetInputElement) {
                    targetInputElement.value = data.translation;
                    targetInputElement.dispatchEvent(new Event('input', { bubbles: true }));
                }
                Craft.cp.displayNotice('Field translated.');
            } else {
                Craft.cp.displayError(data.message || 'AI translation failed.');
            }
        } catch (err) {
            Craft.cp.displayError('Network error during AI translation.');
        } finally {
            if (btnElement) {
                btnElement.disabled = false;
                btnElement.textContent = '✨ AI';
            }
        }
    }

    async aiTranslateEntireEntry() {
        if (!this.entryData || this.isAiTranslating) return;

        if (!confirm('Translate all fields of this entry using AI?')) {
            return;
        }

        const aiBtn = this.editorContainer.querySelector('#tka-ai-translate-entry-btn');
        this.isAiTranslating = true;
        if (aiBtn) {
            aiBtn.disabled = true;
            aiBtn.textContent = 'Translating Entry…';
        }

        try {
            const formData = new FormData();
            formData.append(Craft.csrfTokenName, Craft.csrfTokenValue);
            formData.append('entryId', this.entryData.entry.id);
            formData.append('sourceSiteId', this.entryData.sourceSite.id);
            formData.append('targetSiteId', this.entryData.targetSite.id);

            const res = await fetch(Craft.getActionUrl('tka-translations/entries/ai-translate-entry'), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });

            const data = await res.json();
            if (data.success && data.data) {
                const tData = data.data;

                // 1. Title & Slug
                if (tData.title) {
                    const titleInput = this.editorContainer.querySelector('.tka-target-input[data-field="title"]');
                    if (titleInput) {
                        titleInput.value = tData.title;
                        titleInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }
                if (tData.slug) {
                    const slugInput = this.editorContainer.querySelector('.tka-target-input[data-field="slug"]');
                    if (slugInput) {
                        slugInput.value = tData.slug;
                        slugInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                }

                // 2. Custom Fields
                if (tData.fields) {
                    for (const [fHandle, fVal] of Object.entries(tData.fields)) {
                        const input = this.editorContainer.querySelector(`.tka-target-input[data-field="${fHandle}"]`);
                        if (input) {
                            input.value = fVal;
                            input.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    }
                }

                // 3. Matrix Blocks (including nested Matrix fields)
                const applyMatrixTranslations = (matrixObj, parentParts = []) => {
                    if (!matrixObj || typeof matrixObj !== 'object') return;
                    for (const [mHandle, blocks] of Object.entries(matrixObj)) {
                        if (!blocks || typeof blocks !== 'object') continue;
                        for (const [bIdx, bFields] of Object.entries(blocks)) {
                            if (!bFields || typeof bFields !== 'object') continue;
                            const nextParts = [...parentParts, `${mHandle}:${bIdx}`];
                            const chainKey = nextParts.join('>');
                            for (const [bField, bVal] of Object.entries(bFields)) {
                                if (bField === '_nested' && bVal && typeof bVal === 'object') {
                                    applyMatrixTranslations(bVal, nextParts);
                                    continue;
                                }
                                if (bField === '_blockId') continue;
                                const input = this.editorContainer.querySelector(
                                    `.tka-target-input[data-matrix-key="${CSS.escape(chainKey)}"][data-block-field="${CSS.escape(bField)}"]`
                                );
                                if (input) {
                                    input.value = bVal;
                                    input.dispatchEvent(new Event('input', { bubbles: true }));
                                }
                            }
                        }
                    }
                };
                if (tData.matrix) {
                    applyMatrixTranslations(tData.matrix);
                }

                Craft.cp.displayNotice('Entry translated with AI! Click Save to apply.');
            } else {
                Craft.cp.displayError(data.message || 'AI translation failed.');
            }
        } catch (err) {
            Craft.cp.displayError('Network error during AI translation.');
        } finally {
            this.isAiTranslating = false;
            if (aiBtn) {
                aiBtn.disabled = false;
                aiBtn.textContent = '✨ AI Translate Entire Entry';
            }
        }
    }

    async saveTargetEntry() {
        if (!this.entryData || this.isSaving) return;

        const saveBtn = this.editorContainer.querySelector('#tka-save-entry-btn');
        this.isSaving = true;
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.textContent = 'Saving Target Entry…';
        }

        try {
            const formData = new FormData();
            formData.append(Craft.csrfTokenName, Craft.csrfTokenValue);
            formData.append('entryId', this.entryData.entry.id);
            formData.append('targetSiteId', this.entryData.targetSite.id);

            if (this.dirtyValues.title !== null) {
                formData.append('data[title]', this.dirtyValues.title);
            }
            if (this.dirtyValues.slug !== null) {
                formData.append('data[slug]', this.dirtyValues.slug);
            }

            for (const [fHandle, val] of Object.entries(this.dirtyValues.fields)) {
                formData.append(`data[fields][${fHandle}]`, val);
            }

            const appendMatrixFormData = (obj, prefix) => {
                for (const [key, val] of Object.entries(obj)) {
                    const nextKey = `${prefix}[${key}]`;
                    if (val !== null && typeof val === 'object') {
                        appendMatrixFormData(val, nextKey);
                    } else if (val !== undefined && val !== null) {
                        formData.append(nextKey, String(val));
                    }
                }
            };
            appendMatrixFormData(this.dirtyValues.matrix, 'data[matrix]');

            const res = await fetch(Craft.getActionUrl('tka-translations/entries/save'), {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            });

            const data = await res.json();
            if (data.success) {
                Craft.cp.displayNotice('Target entry saved successfully.');
                this.dirtyValues = { title: null, slug: null, fields: {}, matrix: {} };
                // Refresh entry list & comparison
                await this.loadEntries();
                await this.selectEntry(this.selectedEntryId);
            } else {
                Craft.cp.displayError(data.message || 'Failed to save target entry.');
            }
        } catch (err) {
            Craft.cp.displayError('Network error while saving target entry.');
        } finally {
            this.isSaving = false;
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.textContent = 'Save Target Entry (Ctrl+S)';
            }
        }
    }

    renderEmptyWorkspace(message) {
        if (!this.editorContainer) return;
        this.editorContainer.innerHTML = `
            <div class="tka-empty-workspace">
                <p style="margin: 0; font-size: 14px;">${this.escapeHtml(message)}</p>
            </div>
        `;
    }

    escapeHtml(str) {
        if (str === null || str === undefined) return '';
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }
}

// Auto-initialize on load
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        if (window.tkaEntryTranslatorConfig) {
            window.tkaEntryTranslator = new TkaEntryTranslatorManager(window.tkaEntryTranslatorConfig);
        }
    });
} else {
    if (window.tkaEntryTranslatorConfig) {
        window.tkaEntryTranslator = new TkaEntryTranslatorManager(window.tkaEntryTranslatorConfig);
    }
}
