/**
 * Adds "Add images and styles" to the menu of HTML and XML galleys (OJS 3.5).
 */
(function () {
	const ACTION = 'bulkGalleyAssetsOpen';

	// The same types as Repo::submissionFile()->supportsDependentFiles().
	const MIME_TYPES = ['text/html', 'application/xml', 'text/xml'];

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
		store[ACTION] = () => {
			openDialog({
				title: t('plugins.generic.bulkGalleyAssets.menuItem'),
				message: t('plugins.generic.bulkGalleyAssets.notReady'),
				actions: [{label: t('common.ok'), callback: (close) => close()}],
			});
		};
	});
})();
