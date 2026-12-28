/**
 * Adds "Add images and styles" to the menu of HTML and XML galleys (OJS 3.5).
 * js/assetsWindow.js has the window it opens.
 */
(function () {
	const ACTION = 'bulkGalleyAssetsOpen';

	// The same types as Repo::submissionFile()->supportsDependentFiles().
	const MIME_TYPES = ['text/html', 'application/xml', 'text/xml'];

	function handlerUrl(op, params) {
		const {url} = pkp.modules.useLegacyGridUrl.useLegacyGridUrl({
			component:
				'plugins.generic.bulkGalleyAssets.controllers.GalleyAssetsHandler',
			op,
			params,
		});
		return url.value;
	}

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
			const params = {
				submissionId: store.props.submission.id,
				submissionFileId: galley.submissionFileId,
				stageId: pkp.const.WORKFLOW_STAGE_ID_PRODUCTION,
			};
			// useFetch shows an error itself if the request fails.
			const {fetch, data, isSuccess} = pkp.modules.useFetch.useFetch(
				handlerUrl('checkFiles', params),
			);
			await fetch();
			if (!isSuccess.value) {
				return;
			}
			const dialog = {
				title: t('plugins.generic.bulkGalleyAssets.menuItem'),
				actions: [{label: t('common.ok'), callback: (close) => close()}],
			};
			if (data.value?.status) {
				dialog.bodyComponent = window.bulkGalleyAssets.createWindow(t);
				dialog.bodyProps = {
					galleyName: galley.label || '',
					urls: {
						checkFiles: handlerUrl('checkFiles', params),
						uploadFile: handlerUrl('uploadFile', params),
						attachFile: handlerUrl('attachFile', params),
					},
					initialState: data.value.content,
				};
				// A click next to the window must not throw away the list of files.
				dialog.isDismissible = false;
				dialog.actions = [{label: t('common.close'), callback: (close) => close()}];
			} else {
				// For example, OJS refused access.
				dialog.message =
					data.value?.content || t('plugins.generic.bulkGalleyAssets.error.failed');
			}
			openDialog(dialog);
		};
	});
})();
