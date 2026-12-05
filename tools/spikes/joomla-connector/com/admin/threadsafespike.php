<?php
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Language\Text;
$app = Factory::getApplication();
if (!$app->getIdentity()->authorise('core.manage', 'com_threadsafespike')) { throw new RuntimeException('No access', 403); }
echo '<h1>ThreadSafe spike page</h1><form method="post"><input type="hidden" name="' . Session::getFormToken() . '" value="1"><button name="go">Save</button></form>';
if ($app->getInput()->post->get('go') !== null) { Session::checkToken() or die('bad token'); echo '<p>POST ok with token</p>'; }
