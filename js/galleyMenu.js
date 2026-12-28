/**
 * Adds "Add images and styles" to the menu of HTML and XML galleys (OJS 3.5).
 */
(function () {
	const ACTION = 'bulkGalleyAssetsOpen';

	// The same types as Repo::submissionFile()->supportsDependentFiles().
	const MIME_TYPES = ['text/html', 'application/xml', 'text/xml'];

	// The content of the window. OJS includes Vue's template compiler.
	const GalleyFiles = {
		props: {
			galleyName: {type: String, required: true},
			attachedCount: {type: Number, required: true},
			missing: {type: Array, required: true},
			problems: {type: Array, required: true},
		},
		template: `
			<div class="semantic-defaults" data-cy="bulk-galley-assets">
				<p>{{ t('plugins.generic.bulkGalleyAssets.attachedCount', {galley: galleyName, count: attachedCount}) }}</p>
				<template v-if="missing.length">
					<h3>{{ t('plugins.generic.bulkGalleyAssets.missing', {count: missing.length}) }}</h3>
					<ul>
						<li v-for="name in missing" :key="name" style="overflow-wrap: anywhere">{{ name }}</li>
					</ul>
				</template>
				<p v-else>{{ t('plugins.generic.bulkGalleyAssets.noneMissing') }}</p>
				<template v-if="problems.length">
					<h3>{{ t('plugins.generic.bulkGalleyAssets.problems') }}</h3>
					<template v-for="problem in problems" :key="problem.message">
						<p>{{ problem.message }}</p>
						<ul>
							<li v-for="file in problem.files" :key="file" style="overflow-wrap: anywhere">{{ file }}</li>
						</ul>
					</template>
				</template>
				<p>{{ t('plugins.generic.bulkGalleyAssets.notReady') }}</p>
			</div>
		`,
	};

	pkp.registry.storeExtend('galleyManager', ({store}) => {
		const {t} = pkp.modules.useLocalize.useLocalize();
		const {openDialog} = pkp.modules.useModal.useModal();

		store.extender.extendFn('getItemActions', (actions, {galley, config}) => {
			// Show it only to people who can change the galley's file. This is for
			// display only: the server must check permissions on every request.
			if (
				!config.permittedActions.includes('galleyChangeFile') ||
				!MIME_TYPES.includes(galley.file?.mimetype)
			) {
				return actions;
			}
			const item = {
				label: t('plugins.generic.bulkGalleyAssets.menuItem'),
				name: ACTION,
				icon: 'FileImage',
			};
			// Keep Delete as the last item.
			const position = actions.findIndex(({name}) => name === 'galleyDelete');
			return position === -1
				? [...actions, item]
				: [...actions.slice(0, position), item, ...actions.slice(position)];
		});

		// OJS calls the store function with the name of the chosen menu item.
		store[ACTION] = async ({galley}) => {
			const {url} = pkp.modules.useLegacyGridUrl.useLegacyGridUrl({
				component:
					'plugins.generic.bulkGalleyAssets.controllers.GalleyAssetsHandler',
				op: 'checkFiles',
				params: {
					submissionId: store.props.submission.id,
					submissionFileId: galley.submissionFileId,
					stageId: pkp.const.WORKFLOW_STAGE_ID_PRODUCTION,
				},
			});
			// useFetch shows an error itself if the request fails.
			const {fetch, data, isSuccess} = pkp.modules.useFetch.useFetch(url);
			await fetch();
			if (!isSuccess.value) {
				return;
			}
			const dialog = {
				title: t('plugins.generic.bulkGalleyAssets.menuItem'),
				actions: [{label: t('common.ok'), callback: (close) => close()}],
			};
			if (data.value?.status) {
				dialog.bodyComponent = GalleyFiles;
				dialog.bodyProps = {galleyName: galley.label || '', ...data.value.content};
			} else {
				// For example, OJS refused access.
				dialog.message =
					data.value?.content || t('plugins.generic.bulkGalleyAssets.error.failed');
			}
			openDialog(dialog);
		};
	});
})();
