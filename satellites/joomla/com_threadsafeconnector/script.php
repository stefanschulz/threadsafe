<?php
/**
 * The install script of the component (docs/PHASE17.md 3.8): refuses a PHP below 8.4 (Joomla does not enforce `php_minimum` of the manifest, spike 5), makes
 * the workspace and the pointer on the first install, and removes them on uninstall (the archives only if the box on the page was ticked).
 * Written for old PHP versions on purpose.
 */

defined('_JEXEC') or die;

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;

class Com_ThreadsafeconnectorInstallerScript
{
    public function preflight($type, $parent)
    {
        if ($type === 'uninstall') {
            return true;
        }
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            Factory::getApplication()->enqueueMessage('ThreadSafe Connector needs PHP 8.4 or newer; this site runs PHP ' . PHP_VERSION . '. Nothing was installed.', 'error');

            return false;
        }

        return true;
    }

    public function postflight($type, $parent)
    {
        if ($type !== 'install' && $type !== 'discover_install') {
            return true;   // an update keeps the workspace, the pairing and the pointer where they are
        }
        $this->connector();
        $problem = ThreadSafeConnectorJoomla::attempt(function ($agent) {
            $agent->activate(ThreadSafeConnectorJoomla::tmpDirectory());
        });
        if ($problem !== null) {
            Factory::getApplication()->enqueueMessage('ThreadSafe Connector was installed but is not switched on: ' . $problem, 'warning');
        }
        $this->showWayToThePage();

        return true;
    }

    public function uninstall($parent)
    {
        $this->connector();
        $archives = (string) ComponentHelper::getParams('com_threadsafeconnector')->get('delete_archives', '0') === '1';
        $problem = ThreadSafeConnectorJoomla::attempt(function ($agent) use ($archives) {
            $agent->uninstall($archives);
        });
        if ($problem !== null) {
            Factory::getApplication()->enqueueMessage('ThreadSafe Connector could not remove its pointer and its workspace: ' . $problem, 'warning');
            // an old PHP could not load the tool: at least the pointer goes
            @unlink(rtrim(JPATH_ROOT, '/\\') . '/tmp/threadsafe-agent.php');
        }

        return true;
    }

    /** Under the message of the installer: the way to the page of the component. */
    private function showWayToThePage()
    {
        if (Factory::getApplication()->isClient('administrator')) {
            echo '<p>ThreadSafe Connector is installed. Set it up and pair it with your ThreadSafe:</p>'
                . '<p><a class="btn btn-primary" style="color:#fff;text-decoration:none" href="index.php?option=com_threadsafeconnector">Set up ThreadSafe Connector</a></p>';
        }
    }

    private function connector()
    {
        require_once JPATH_ADMINISTRATOR . '/components/com_threadsafeconnector/includes/connector.php';
    }
}
