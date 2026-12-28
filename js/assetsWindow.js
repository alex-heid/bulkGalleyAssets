/**
 * The content of the "Add images and styles" window.
 *
 * Shared by OJS 3.3 and 3.5: it must work with Vue 2 and Vue 3.
 */
(function () {
	const TEXTS = 'plugins.generic.bulkGalleyAssets.';

	function readableSize(bytes) {
		return bytes >= 1024 * 1024
			? `${Math.floor((bytes / 1024 / 1024) * 10) / 10} MB`
			: `${Math.floor(bytes / 1024)} KB`;
	}

	// A file dropped next to the drop area must not replace the page.
	function ignoreDrop(event) {
		event.preventDefault();
	}

	/**
	 * The content of the window, as a Vue component. OJS includes Vue's template compiler.
	 *
	 * @param {Function} translate Returns the text for a locale key and its parameters
	 */
	const createWindow = (translate) => ({
		props: {
			galleyName: {type: String, required: true},
			// The address of each handler operation: checkFiles, uploadFile and attachFile
			urls: {type: Object, required: true},
			// The answer of the handler's checkFiles()
			initialState: {type: Object, required: true},
		},
		data() {
			return {
				state: this.initialState,
				// Each with: id, name, group ('new', 'existing' or 'unusable'), reason,
				// temporaryFileId, replaceFileId and choice ('skip' or 'replace')
				items: [],
				status: '',
				isBusy: false,
				isDragging: false,
				isClosed: false,
			};
		},
		computed: {
			accept() {
				return this.state.extensions.map((extension) => `.${extension}`).join(',');
			},
			newItems() {
				return this.items.filter(({group}) => group === 'new');
			},
			existingItems() {
				return this.items.filter(({group}) => group === 'existing');
			},
			unusableItems() {
				return this.items.filter(({group}) => group === 'unusable');
			},
			chosenItems() {
				return this.items.filter(
					({group, choice}) =>
						group === 'new' || (group === 'existing' && choice === 'replace'),
				);
			},
			hasUnsavedFiles() {
				return this.isBusy || this.newItems.length > 0 || this.existingItems.length > 0;
			},
		},
		mounted() {
			window.addEventListener('dragover', ignoreDrop);
			window.addEventListener('drop', ignoreDrop);
		},
		// Vue 3
		unmounted() {
			this.onClosed();
		},
		// Vue 2
		destroyed() {
			this.onClosed();
		},
		methods: {
			text(key, params) {
				return translate(TEXTS + key, params);
			},
			onClosed() {
				this.isClosed = true;
				window.removeEventListener('dragover', ignoreDrop);
				window.removeEventListener('drop', ignoreDrop);
			},
			sizeLimit() {
				return this.text('limits', {size: readableSize(this.state.maxFileSize)});
			},
			onDrop(event) {
				this.isDragging = false;
				this.addFiles([...event.dataTransfer.files]);
			},
			onChoose(event) {
				const files = [...event.target.files];
				// Lets the user choose the same file again.
				event.target.value = '';
				this.addFiles(files);
			},

			/** Send one request. Never throws: a failure is an answer with status false. */
			async send(op, data) {
				const body = new FormData();
				Object.entries(data).forEach(([key, value]) => body.append(key, value));
				body.append('csrfToken', pkp.currentUser.csrfToken);
				try {
					const response = await fetch(this.urls[op], {
						method: 'POST',
						body,
					});
					const {status, content} = await response.json();
					return {
						status,
						content: status ? content : content || this.text('error.file.failed'),
					};
				} catch (error) {
					return {status: false, content: this.text('error.file.failed')};
				}
			},

			/** Upload the files one at a time so that the server can check them. */
			async addFiles(files) {
				if (this.isBusy || !files.length) {
					return;
				}
				this.isBusy = true;
				if (!this.newItems.length && !this.existingItems.length) {
					// What is left is about files from an earlier round.
					this.items = [];
				}
				for (const [index, file] of files.entries()) {
					this.status = this.text('checking', {
						current: index + 1,
						total: files.length,
					});
					const items = await this.checkFile(file);
					if (this.isClosed) {
						return;
					}
					this.items.push(
						...items.map((item, position) => ({
							id: `${Date.now()}-${index}-${position}`,
							...item,
						})),
					);
				}
				this.status = '';
				this.isBusy = false;
			},

			/**
			 * Returns one item, or one for each file in a ZIP. The server decides what can be
			 * used. The checks before the upload only avoid useless requests.
			 */
			async checkFile(file) {
				const unusable = (name, reason) => ({name, group: 'unusable', reason});
				const isListed = (name) =>
					this.items.some((item) => item.name === name && item.group !== 'unusable');
				const extension = file.name.split('.').pop().toLowerCase();
				if (!this.state.extensions.includes(extension)) {
					return [unusable(file.name, this.text('error.file.notAccepted'))];
				}
				if (file.size > this.state.maxFileSize) {
					return [unusable(file.name, this.text('error.file.size'))];
				}
				if (isListed(file.name)) {
					return [unusable(file.name, this.text('error.file.duplicate'))];
				}
				const {status, content} = await this.send('uploadFile', {
					uploadedFile: file,
				});
				if (!status) {
					return [unusable(file.name, content)];
				}
				return content.files.map(({name, reason, temporaryFileId, replaceFileId}) => {
					if (reason) {
						return unusable(name, reason);
					}
					if (isListed(name)) {
						return unusable(name, this.text('error.file.duplicate'));
					}
					return {
						name,
						temporaryFileId,
						replaceFileId,
						group: replaceFileId ? 'existing' : 'new',
						choice: 'skip',
					};
				});
			},

			/** Attach the new files and the ones to replace. Skipped files leave the list. */
			async attach() {
				const chosen = this.chosenItems;
				const failed = [];
				let added = 0;
				let replaced = 0;
				this.isBusy = true;
				for (const [index, item] of chosen.entries()) {
					this.status = this.text('attaching', {
						current: index + 1,
						total: chosen.length,
					});
					const {status, content} = await this.send('attachFile', {
						temporaryFileId: item.temporaryFileId,
						replaceFileId: item.replaceFileId || '',
					});
					if (this.isClosed) {
						return;
					}
					if (!status) {
						failed.push({...item, group: 'unusable', reason: content});
					} else if (item.replaceFileId) {
						replaced++;
					} else {
						added++;
					}
				}
				this.items = [...this.unusableItems, ...failed];
				const {status, content} = await this.send('checkFiles', {});
				if (status) {
					this.state = content;
				}
				this.status = this.text('done', {added, replaced});
				this.isBusy = false;
			},
		},
		template: `
			<div class="semantic-defaults" data-cy="bulk-galley-assets">
				<p v-if="state.warning" style="border-inline-start: 4px solid #d00a6c; padding-inline-start: 0.75rem">
					<strong>{{ state.warning }}</strong>
				</p>
				<div
					data-cy="bulk-galley-assets-drop"
					:style="{
						border: '2px dashed ' + (isDragging ? '#006798' : '#999'),
						background: isDragging ? '#eaf4f9' : 'transparent',
						padding: '1.5rem',
						textAlign: 'center',
					}"
					@dragover.prevent="isDragging = !isBusy"
					@dragleave="isDragging = false"
					@drop.prevent="onDrop"
				>
					<p>{{ text('drop') }}</p>
					<PkpButton :is-disabled="isBusy" @click="$refs.input.click()">{{ text('choose') }}</PkpButton>
					<input ref="input" type="file" multiple hidden :accept="accept" @change="onChoose">
					<p>{{ sizeLimit() }}</p>
				</div>
				<p role="status">{{ status }}</p>

				<template v-if="newItems.length">
					<h3>{{ text('newFiles', {count: newItems.length}) }}</h3>
					<ul data-cy="bulk-galley-assets-new">
						<li v-for="item in newItems" :key="item.id" style="overflow-wrap: anywhere">{{ item.name }}</li>
					</ul>
				</template>
				<template v-if="existingItems.length">
					<h3>{{ text('existingFiles', {count: existingItems.length}) }}</h3>
					<p>{{ text('existingFilesHelp') }}</p>
					<ul data-cy="bulk-galley-assets-existing">
						<li v-for="item in existingItems" :key="item.id" style="overflow-wrap: anywhere">
							{{ item.name }}
							<span role="radiogroup" :aria-label="text('choiceFor', {name: item.name})" style="white-space: nowrap">
								<label v-for="choice in ['skip', 'replace']" :key="choice" style="margin-inline-start: 1rem">
									<input v-model="item.choice" type="radio" :name="item.id" :value="choice" :disabled="isBusy">
									{{ text(choice) }}
								</label>
							</span>
						</li>
					</ul>
				</template>
				<template v-if="unusableItems.length">
					<h3>{{ text('unusableFiles', {count: unusableItems.length}) }}</h3>
					<ul data-cy="bulk-galley-assets-unusable">
						<li v-for="item in unusableItems" :key="item.id" style="overflow-wrap: anywhere">
							<strong>{{ item.name }}</strong>: {{ item.reason }}
						</li>
					</ul>
				</template>
				<p v-if="newItems.length || existingItems.length">
					<PkpButton is-primary :is-disabled="isBusy || !chosenItems.length" @click="attach">
						{{ text('attach', {count: chosenItems.length}) }}
					</PkpButton>
				</p>

				<hr>
				<p>{{ text('attachedCount', {galley: galleyName, count: state.attachedCount}) }}</p>
				<template v-if="state.missing.length">
					<h3>{{ text('missing', {count: state.missing.length}) }}</h3>
					<ul data-cy="bulk-galley-assets-missing">
						<li v-for="name in state.missing" :key="name" style="overflow-wrap: anywhere">{{ name }}</li>
					</ul>
				</template>
				<p v-else>{{ text('noneMissing') }}</p>
				<template v-if="state.problems.length">
					<h3>{{ text('problems') }}</h3>
					<div v-for="problem in state.problems" :key="problem.message">
						<p>{{ problem.message }}</p>
						<ul>
							<li v-for="file in problem.files" :key="file" style="overflow-wrap: anywhere">{{ file }}</li>
						</ul>
					</div>
				</template>
			</div>
		`,
	});

	window.bulkGalleyAssets = {createWindow};
})();
