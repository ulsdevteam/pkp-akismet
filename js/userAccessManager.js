/**
* @file plugins/generic/akismet/js/userAccessManager.js
*
* Extends the userAccessManager Pinia store to add a "Report as Spam" action
* for users who have Akismet submission data stored.
*
* This file is loaded on management/access.tpl via AkismetPlugin::handleTemplateDisplay().
* It must load after js/build.js (which exposes pkp.registry and pkp.modules) but before
* the Vue app is initialized, so it is registered with STYLE_SEQUENCE_LAST priority.
*
* PKP's plugin extension API is documented in:
* lib/ui-library/src/docs/guide/Plugins/Plugins.mdx
*/
(function () {
	// Guard: bail out if the PKP registry isn't available on this page.
	// pkp.registry is defined in lib/pkp/js/classes/VueRegistry.js and exposed
	// globally via lib/pkp/js/load.js. Using typeof avoids a ReferenceError if
	// pkp hasn't been defined at all.
	if (typeof pkp === 'undefined' || !pkp.registry || !pkp.registry.storeExtend) {
		return;
	}


	// Access the method we need to control the user display list
	// pkp.registry.storeExtend registers a Pinia plugin that runs when the named
	// store is created. piniaContext.store is the fully-built store instance.
	// The store is defined in:
	// lib/ui-library/src/managers/UserAccessManager/UserAccessManagerStore.js
	pkp.registry.storeExtend('userAccessManager', function (piniaContext) {
		var store = piniaContext.store;


	// Make our extra link available to the store so it can be used in the dropdown for each user row.
	// getItemActions() is called by UserAccessManagerCellActions.vue to build
	// the dropdown for each user row. It is registered as an extendable function
	// via store.extender (useExtender composable), which means we can wrap it.
	// Our wrapper receives the original action array and the {user} argument,
	// adds our action if the user has stored Akismet data, and returns the array.
	store.extender.extendFn('getItemActions', function (actions, args) {
		var user = args.user;


		// akismetplugin::submittedData is stored in user_settings and included
		// in the API response because addAkismetSetting() registers it with
		// apiSummary: true in AkismetPlugin::addAkismetSetting().
		if (!user['akismetplugin::submittedData']) {
			return actions;
		}


		// Get the translation function from the useLocalize composable. It is used to translate the label and confirmation message for our action.
		// pkp.modules.useLocalize is imported as a namespace in load.js, so
		// the composable function itself is at pkp.modules.useLocalize.useLocalize.
		var t = pkp.modules.useLocalize.useLocalize().t;


	return actions.concat([{
		label: t('plugins.generic.akismet.actions.flagAsSpam'),
		// name must match a method on the store — UserAccessManagerCellActions.vue
		// dispatches clicks via store[actionName]({user}), so store.flagAsSpam
		// must exist (defined below).
		name: 'flagAsSpam',
		icon: 'Cancel',
		isWarnable: true,
	}]);
	});


	// flagAsSpam is called by UserAccessManagerCellActions.vue when that action
	// is clicked: store['flagAsSpam']({user}). It opens a confirmation dialog,
	// POSTs to AkismetHandler::markAsSpam() via the legacy component router,
	// then refreshes the user list.
	// This follows the same pattern as removeUser() in:
	// lib/ui-library/src/managers/UserAccessManager/useUserAccessManagerActions.js
	store.flagAsSpam = function (ref) {
		var user = ref.user;
		var t = pkp.modules.useLocalize.useLocalize().t;
		var modal = pkp.modules.useModal.useModal();


		// Build URL for the link
		// useLegacyGridUrl builds a component router URL pointing to
		// grid.settings.user.UserGridHandler::markAsSpam. AkismetPlugin::callbackLoadHandler()
		// intercepts this via the LoadComponentHandler hook and routes it to
		// AkismetHandler::markAsSpam() instead.
		var gridUrl = pkp.modules.useLegacyGridUrl.useLegacyGridUrl({
			component: 'grid.settings.user.UserGridHandler',
			op: 'markAsSpam',
			params: {userid: user.id},
		});


		// url is a Vue computed ref, so .value is needed to get the string.
		 var url = gridUrl.url.value;


		modal.openDialog({
			title: t('plugins.generic.akismet.actions.flagAsSpam'),
			message: t('plugins.generic.akismet.actions.confirmFlagAsSpam'),
			actions: [
				{
					label: t('common.ok'),
					isPrimary: true,
					callback: async function (close) {
						var formData = new FormData();
						// getCSRFToken is a named export from useFetch.js, available
						// as pkp.modules.useFetch.getCSRFToken because load.js imports
						// the module as: import * as useFetch from '@/composables/useFetch.js'
						formData.append('csrfToken', pkp.modules.useFetch.getCSRFToken());
						var fetchResult = pkp.modules.useFetch.useFetch(url, {
							method: 'POST',
							body: formData,
						});
						await fetchResult.fetch();
						close();
		// Remove the akismet property from the store's user list directly so the
						// action disappears immediately without a re-fetch.
						var store = pkp.registry.getPiniaStore('userAccessManager');
						var userInList = store.userList.find(function(u) { return u.id === user.id; });
						if (userInList) {
							delete userInList['akismetplugin::submittedData'];
						}

						if (!fetchResult.data.value || fetchResult.data.value.status !== true) {
							 modal.openDialogNetworkError();
							 } else {
							//Show success modal
							var notify = pkp.modules.useNotify.useNotify().notify;
							notify(t('plugins.generic.akismet.actions.spamReported'), 'success');
						}
					},
				},
				{
					label: t('common.cancel'),
					isWarnable: true,
					callback: function (close) {
						close();
					},
				},
			],
		});
		};
	});
})();
