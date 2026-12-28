/**
 * Shows the "Add images and styles" window (OJS 3.3).
 *
 * The menu item opens an ordinary OJS window. Its content calls the function below: see
 * openWindow() in ojs33/GalleyAssetsHandler.inc.php.
 */
(function () {
	/**
	 * @param {string} id The element to fill. OJS removes the instance with this ID when the window closes.
	 * @param {Object} texts The texts by locale key
	 * @param {Object} props What js/assetsWindow.js needs to know about the galley
	 */
	window.bulkGalleyAssets.open = function ({id, texts, props}) {
		const translate = (key, params = {}) =>
			Object.keys(params).reduce(
				(text, name) => text.split(`{$${name}}`).join(params[name]),
				texts[key] || key,
			);
		const content = window.bulkGalleyAssets.createWindow(translate);
		const instance = new pkp.Vue({
			el: `#${CSS.escape(id)}`,
			render: (createElement) => createElement(content, {ref: 'content', props}),
		});
		pkp.registry._instances[id] = instance;

		// Ask before the list of files is lost, with the same question as OJS's own forms.
		$(document.getElementById(`${id}-form`)).on('containerClose', (event, answer) => {
			if (
				instance.$refs.content.hasUnsavedFiles &&
				!confirm(pkp.localeKeys['form.dataHasChanged'])
			) {
				answer.closePermitted = false;
			}
		});
	};
})();
