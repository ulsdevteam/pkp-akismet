<?php

/**
 * @file plugins/generic/akismet/AkismetHandler.inc.php
 *
 * Copyright (c) University of Pittsburgh
 * Distributed under the GNU GPL v2 or later. For full terms see the LICENSE file.
 *
 * @ingroup plugins_generic_akismet
 * @brief Handles controller requests for Akismet plugin.
 */
namespace APP\plugins\generic\akismet;

use APP\handler\Handler;
use PKP\core\JSONMessage;
use PKP\security\Validation;
use PKP\plugins\PluginRegistry;
use APP\notification\NotificationManager;
use PKP\notification\Notification;
use PKP\db\DAO;

class AkismetHandler extends Handler {

	/**
	 * Handle markAsSpam action
	 * @param $args array Arguments array.
	 * @param $request PKPRequest Request object.
	 */
	function markAsSpam($args, $request) {
		$user = $request->getUser();
		// Ensure that we can administer this user
		if (!isset($args['userid']) || !Validation::canAdminister($args['userid'], $user->getId())) {
			return new JSONMessage(false, __('grid.user.cannotAdminister'));
		}
		// Report the user as spam via the Plugin
		$plugin = PluginRegistry::getPlugin('generic', 'akismetplugin');
		if ($plugin->reportMissedSpamUser($args['userid'])) {
			// Successful submission deletes the local data
			$plugin->unsetAkismetData($args['userid']);
			// Notify the user
			return new JSONMessage(true);
		} else {
			return new JSONMessage(false, __('plugins.generic.akismet.spamFailed'));
		}
	}
}
