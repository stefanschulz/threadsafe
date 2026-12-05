<?php
defined('_JEXEC') or die;
class Pkg_ThreadsafespikeInstallerScript
{
    public function preflight($type, $parent)
    {
        if (is_file(JPATH_ROOT . '/tmp/spike-refuse')) {
            \Joomla\CMS\Factory::getApplication()->enqueueMessage('The spike refuses on purpose (PHP 8.4 is needed)', 'error');
            return false;
        }
        file_put_contents(JPATH_ROOT . '/tmp/spike-script.log', "preflight $type php " . PHP_VERSION . "\n", FILE_APPEND); return true; }
    public function postflight($type, $parent) { file_put_contents(JPATH_ROOT . '/tmp/spike-script.log', "postflight $type\n", FILE_APPEND); return true; }
    public function uninstall($parent) { file_put_contents(JPATH_ROOT . '/tmp/spike-script.log', "uninstall\n", FILE_APPEND); return true; }
}
