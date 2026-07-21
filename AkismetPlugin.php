<?php

/**
 * @file plugins/generic/akismet/AkismetPlugin.inc.php
 *
 * Copyright (c) University of Pittsburgh
 * Distributed under the GNU GPL v2 or later. For full terms see the LICENSE file.
 *
 * @class AkismetPlugin
 * @ingroup plugins_generic_akismet
 *
 * @brief Akismet plugin class
 */
namespace APP\plugins\generic\akismet;

use PKP\plugins\GenericPlugin;
use PKP\config\Config;
use PKP\plugins\Hook;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\core\JSONMessage;
use PKP\db\DAORegistry;
use PKP\linkAction\request\RemoteActionConfirmationModal;
use PKP\security\Validation;
use PKP\core\PKPApplication;
use PKP\i18n\LocaleConversion;
use Exception;
use APP\facades\Repo;
use APP\core\Application;
use APP\template\TemplateManager;
use APP\notification\NotificationManager;
use APP\plugins\generic\akismet\AkismetSettingsForm as AkismetSettingsForm;

class AkismetPlugin extends GenericPlugin {
	
	/**
	 * @var requiredFields array Required Akismet API fields
	 */
	var $requiredFields = array('blog', 'user_ip', 'user_agent');

	/**
	 * @var dataUserSetting string Name of User Setting to store Akismet data
	 */
	var $dataUserSetting = 'submittedData';

	/**
	 * @copydoc LazyLoadPlugin::register()
	 */
	function register($category, $path, $mainContextId = NULL) {
		$success = parent::register($category, $path, $mainContextId);
		if (!Config::getVar('general', 'installed') || defined('RUNNING_UPGRADE')) return true;
		if ($success && $this->getEnabled()) {

			// Enable Akismet anti-spam check of new registrations
			Hook::add('registrationform::validate', array(&$this, 'checkAkismet'));
			// Once user is created, store what we sent to Akismet in their user_settings
			Hook::add('User::add', array(&$this, 'storeAkismetData'));
			// Register the Akismet data field in the user schema so EntityDAO persists it
			Hook::add('Schema::get::user', array($this, 'addAkismetToSchema'));
			// Add the Akismet data value to user API responses
			Hook::add('UserSchema::getProperties::values', array($this, 'addAkismetSetting'));
			// Add a link for a site admin to mark a user's account as 'missed' if the admin discovers that akismet failed to identify them initially
			Hook::add('TemplateManager::fetch', array($this, 'templateFetchCallback'));
			// Add a handler to process a missed spam user
			Hook::add('LoadComponentHandler', array($this, 'callbackLoadHandler'));
			// Register callback to add text to registration page
			Hook::add('TemplateManager::display', array($this, 'handleTemplateDisplay'));
			}
		return $success;
	}

	/**
	 * Override the getEnabled() method to support CLI use
	 * @see LazyLoadPlugin::getEnabled
	 */
	function getEnabled($contextId = NULL) {
		// Check the parent's functionality for normal enabling at the journal level
		if (parent::getEnabled($contextId)) {
			return true;
		}
		// If we are running in a CLI, the plugin is always enabled at the site level
		if (!isset($_SERVER['SERVER_NAME'])) {
			return true;
		}
		return false;
	}

	/**
	* Register the Akismet data field in the user schema so EntityDAO knows to persist it
	* @see Schema::get::user
	*/
	function addAkismetToSchema($hookname, $args) {
		$schema = $args[0];
		$schema->properties->{$this->getName()."::".$this->dataUserSetting} = (object) [
			'type' => 'string',
			'apiSummary' => false,
			'validation' => ['nullable']
		];
	return false;
	}

	/**
	* Extend the user schema to include the Akismet data property
	* @see Schema::get::user
	*/
	function addAkismetSetting($hookname, $args) {
		$output =& $args[1];
		$user = $args[2];
		$output[$this->getName()."::".$this->dataUserSetting] = $this->getAkismetData($user->getId());
	return false;
	}

	/**
	 * Get the display name of this plugin.
	 * @return String
	 */
	function getDisplayName() {
		return __('plugins.generic.akismet.displayName');
	}

	/**
	 * Get a description of the plugin.
	 * @return String
	 */
	function getDescription() {
		return __('plugins.generic.akismet.description');
	}

	/**
	 * @copydoc Plugin::getActions()
	 */
	function getActions($request, $verb) {
		$router = $request->getRouter();
		// Must be site administrator to access the settings option
		return array_merge(
				$this->getEnabled() && Validation::isSiteAdmin() ? array(
			new LinkAction(
					'settings', new AjaxModal(
					$router->url($request, null, null, 'manage', null, array('verb' => 'settings', 'plugin' => $this->getName(), 'category' => 'generic')), $this->getDisplayName()
					), __('manager.plugins.settings'), null
			),
				) : array(), parent::getActions($request, $verb)
		);
	}

	/**
	 * @copydoc Plugin::manage()
	 */
	function manage($args, $request) {
		$user = $request->getUser();
		$notificationManager = new NotificationManager();
		switch ($request->getUserVar('verb')) {
			case 'settings':
				if (!Validation::isSiteAdmin()) {
					return new JSONMessage(false);
				}
				$templateMgr =& TemplateManager::getManager($request);
				$templateMgr->registerPlugin('function', 'plugin_url', array(&$this, 'smartyPluginUrl'));
				$form = new AkismetSettingsForm($this);
				if ($request->getUserVar('save')) {
					$form->readInputData();
					if ($form->validate()) {
						$form->execute();
						return new JSONMessage(true);
					}
				} else {
						$form->initData();
				}
				return new JSONMessage(true, $form->fetch($request));
		}
		return parent::manage($args, $request);
	}
	
	/**
	 * Hook callback: check a form submission for spam content
	 * @see Form::validate()
	 */
	function checkAkismet($hookName, $args) {
		$request = $this->getRequest();
		$context = $request->getContext();
		$locales = array();
		if (!$context) {
			$site = $request->getSite();
			$locales = $site->getSupportedLocaleNames();
		} else {
			$locales = $context->getSupportedFormLocaleNames();
		}
		// The Akismet API key is required
		$apikey = $this->getSetting(PKPApplication::CONTEXT_SITE, 'akismetKey');
		if (empty($apikey)) {
			return false;
		}
		// Supported hooks must be enumerated here to identify the content to be checked and the form being used
		$form = NULL;
		$data = array();
		switch ($hookName) {
			case 'registrationform::validate':
				$form = $args[0];
				$data = array(
					'comment_type' => 'signup',
					'comment_author' => implode(' ', array_filter(array($form->getData('firstName'), $form->getData('middleName'), $form->getData('lastName')))),
					'comment_author_email' => $form->getData('email'),
				);
				$errorField = 'username';
				break;
			default:
				return false;
		}
		$iso639_1 = array();
		foreach (array_keys($locales) as $locale) {
			// Our locale names are of the form ISO639-1 + "_" + ISO3166-1 
			// Store the first part of the locale
			$iso639_1[] = LocaleConversion::getIso1FromLocale($locale);
		}
		$session = $this->getRequest()->getSession();
		$data = array_merge(
			$data,
			array(
				'blog' => $request->getBaseUrl(),
				'user_ip' => $request->getRemoteAddr(),
				'user_agent' => $request->getUserAgent(),
				'referrer' => $_SERVER['HTTP_REFERER'],
				'blog_lang' => implode(', ', array_unique($iso639_1)),
				'blog_charset' => ''
			)
		);
		// if the form is already invalid, do not check Akismet
		if (!$form->isValid()) {
			return false;
		}
		// send the request to Akismet
		if ($this->_sendPayload($data)) {
			$form->addError($errorField, __('plugins.generic.akismet.spamDetected'));
		} else if ($hookName === 'registrationform::validate') {
			// remember this successful check in the session
			// we'll store it as a user setting on form execution
			$session = $request->getSession();
			$session->put($this->getName()."::".$this->dataUserSetting, $data);
		}
		// returning false allows processing to continue
		return false;
	}

	/* Get the raw serialized Akismet data string for a user — used to check presence.
	* @param $userId int User ID
	* @return string|null
	*/
	function getAkismetData($userId) {
	return \Illuminate\Support\Facades\DB::table('user_settings')
		->where('user_id', $userId)
		->where('setting_name', $this->getName()."::".$this->dataUserSetting)
		->value('setting_value');
	}


	/**
	* Get the unserialized Akismet data array for a user — used when sending to Akismet.
	* @param $userId int User ID
	* @return array|null
	*/
	function getAkismetDataArray($userId) {
		$value = $this->getAkismetData($userId);
		if (!$value) return null;
		$result = @unserialize($value);
		return $result ?: null;
	}



	/**
	 * Get the data submitted to Akismet for a user
	 * @param $userId int User ID
	 */
	function unsetAkismetData($userId) {
		\Illuminate\Support\Facades\DB::table('user_settings')
		->where('user_id', $userId)
		->where('setting_name', $this->getName()."::".$this->dataUserSetting)
		->delete();
	}


	/**
	 * Hook callback: store an Akismet submission which passed the spam check, in case we later want to report it as spam
	 * @see Form::execute()
	 */
	function storeAkismetData($hookName, $args) {
		// Supported hooks must be enumerated here to identify the object being used
		switch ($hookName) {
			case 'User::add':
				// The original data can be found in the user session, per checkAkismet()
				$session = $this->getRequest()->getSession();
				$data = $session->get($this->getName()."::".$this->dataUserSetting);
				if (empty($data)) {
				break;
				}
				$user = $args[0];
				$userDAO = Repo::user()->dao;
				$settingName = $this->getName()."::".$this->dataUserSetting;
				//Take the existing user record and store the data we sent Akismet when we checked their original registration
				//Store in the database in the user_settings table as setting_name akismetPlugin::submittedData
				$user->setData($settingName, $data);
				$userDAO->update($user);
				//clear the info from the session
				$session->forget($settingName);
				break;
			default:
				return false;
		}
	}

	/**
	 * Report a missed spam user
	 * @param $userid int
	 * @return bool
	 */
	function reportMissedSpamUser($userid) {
		$data = $this->getAkismetDataArray($userid);
		if (isset($data)) {
			return $this->_sendPayload($data, true);
		}
		return false;
	}

	/**
	 * Adds an additional link to user grid row
	 * @param $hookName string The name of the invoked hook
	 * @param $params array Hook parameters
	 */
	public function templateFetchCallback($hookName, $params) {
		$request = $this->getRequest();
		$router = $request->getRouter();

		$resourceName = $params[1];
		if ($resourceName === 'controllers/grid/gridRow.tpl') {
			$templateMgr = $params[0];
			// fetch the gridrow from the template
			$row = $templateMgr->getTemplateVars('row');
			$data = $row ? $row->getData() : array();
			// Is this a User grid?
			if (is_a($data, 'User')) {
				// userid from the grid
				$userid = $data->getId();
				$akismetData = $this->getAkismetData($userid);
				// current user
				$user = $request->getUser();
				// Is data present, and is the user able to administer this row?
				if ($row->hasActions() && isset($akismetData) && !empty($akismetData) && Validation::canAdminister($userid, $user->getId())) {
					$row->addAction(new LinkAction(
						'flagAsSpam',
						new RemoteActionConfirmationModal(
							$request->getSession(),
							__('plugins.generic.akismet.actions.confirmFlagAsSpam'),
							__('plugins.generic.akismet.actions.flagAsSpam'),
							$router->url($request, null, null, 'markAsSpam', null, array('userid' => $userid))
							),
						__('plugins.generic.akismet.actions.flagAsSpam'),
						null,
						__('plugins.generic.akismet.grid.action.flagAsSpam')
					));
				}
			}
		}
	}

	/**
	 * Hook callback: register output filter to add privacy notice
	 * @see TemplateManager::display()
	 */
	function handleTemplateDisplay($hookName, $args) {
		$request = $this->getRequest();
		$templateMgr = $args[0];
		$template = $args[1];
		if ($template === 'frontend/pages/userRegister.tpl' && $this->getSetting(PKPApplication::CONTEXT_SITE, 'akismetPrivacyNotice')) {
			$templateMgr->registerFilter('output', array($this, 'registrationFilter'));
		}
		if ($template === 'management/access.tpl') {
			$templateMgr->addJavaScript('akismetUserAccessManager', $request->getBaseUrl() . '/' . $this->getPluginPath() . '/js/userAccessManager.js',['priority' => TemplateManager::STYLE_SEQUENCE_LAST, 'contexts' => 'backend']);
		}
		return false;
	}

	/**
	 * Output filter adds privacy notice to registration form.
	 * @param $output string
	 * @param $templateMgr TemplateManager
	 * @return $string
	 */
	function registrationFilter($output, $templateMgr) {
		if (preg_match('/<form[^>]+id="register"[^>]+>/', $output, $matches, PREG_OFFSET_CAPTURE)) {
			$match = $matches[0][0];
			$offset = $matches[0][1];
			$newOutput = substr($output, 0, $offset+strlen($match));
			$newOutput .= '<div id="akismetprivacy">'.__('plugins.generic.akismet.privacyNotice').'</div>';
			$newOutput .= substr($output, $offset+strlen($match));
			$output = $newOutput;
			$templateMgr->unregisterFilter('output', array($this, 'registrationFilter'));
		}
		return $output;
	}

	/**
	 * @see PKPComponentRouter::route()
	 * When the user clicks to confirm making a report to Akismet, use our custom handler for the action
	 */
	public function callbackLoadHandler($hookName, $args) {
		if ($args[0] === "grid.settings.user.UserGridHandler" && $args[1] === "markAsSpam") {
			$args[0] = "plugins.generic.akismet.AkismetHandler";
			$componentInstance = &$args[2];
			$componentInstance = new AkismetHandler();
			return true;
		}
		return false;
	}

	/**
	 * Send a payload to Akismet
	 * @param $data array Array keyed by Akismet API parameters
	 * @param $flag bool True to report the data as spam, false to check the data
	 * @return bool Is the content spam?
	 */
	function _sendPayload($data, $flag = false) {
		// Confirm the minimum required fields for Akismet are present
		foreach ($this->requiredFields as $f) {
			if (empty($data[$f])) {
				return false;
			}
		}
		$akismetKey = $this->getSetting(PKPApplication::CONTEXT_SITE, 'akismetKey');
		if (empty($akismetKey)) {
			return false;
		}
		// build the Akismet HTTP request
		$host = $akismetKey.'.rest.akismet.com';
		$path = '/1.1/' . ($flag ? 'submit-spam' : 'comment-check');
		$versionDao = DAORegistry::getDAO('VersionDAO');
		$dbVersion = $versionDao->getCurrentVersion();
		$ua = $dbVersion->getProduct().' '.$dbVersion->getVersionString().' | Akismet/3.1.7';
		$httpClient = Application::get()->getHttpClient();
		try {$response = $httpClient->request(
			'POST',
			'https://'.$host.$path,
			[
			'User-Agent'=>$ua,
			'form_params' => $data
			]
		);
		$content = (string) $response->getBody();
		}
		catch (Exception $e){
			$content='';
			error_log($e->getMessage());
		}
		return ((!$flag && $content === 'true') || ($flag && $content === 'Thanks for making the web a better place.'));
	}

	/**
	 * @see PKPPlugin::getTemplatePath()
	 */
	function getTemplatePath($inCore = false) {
		$templatePath = parent::getTemplatePath($inCore);
		$templateDir = 'templates';
		if (strlen($templatePath) >= strlen($templateDir)) {
			if (substr_compare($templatePath, $templateDir, strlen($templatePath) - strlen($templateDir), strlen($templateDir)) === 0) {
				return $templatePath;
			}
		}
	}	

}
