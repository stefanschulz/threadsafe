<?php
/**
 * What the component asks of the tool (docs/PHASE17.md 3.1): where things lie, whether this site can serve, and the loading of the single-file tool as a
 * library. The component carries no logic of the backup: everything is handed to ThreadSafe\Web\AgentPlugin, which the PrestaShop module and the WordPress
 * plugin use as well. Used by the page and by the install script. Written for old PHP versions on purpose: a site on PHP below 8.4 gets a message, not a fatal error.
 */

defined('_JEXEC') or die;

class ThreadSafeConnectorJoomla
{
    const TOOL = 'threadsafe-backup.php';

    /** The directory of the component with the door and the tool: components/com_threadsafeconnector/ (an update replaces it). */
    public static function toolDirectory()
    {
        return rtrim(JPATH_ROOT, '/\\') . '/components/com_threadsafeconnector';
    }

    /** The pointer file and the workspace lie in tmp/, which an update of the component does not reach and which Joomla leaves alone (docs/PHASE17.md 8, spike 3). */
    public static function tmpDirectory()
    {
        return rtrim(JPATH_ROOT, '/\\') . '/tmp';
    }

    /** Why this site cannot serve, as a sentence, or null. */
    public static function problem()
    {
        if (version_compare(PHP_VERSION, '8.4.0', '<')) {
            return 'ThreadSafe Connector needs PHP 8.4 or newer; this site runs PHP ' . PHP_VERSION . '.';
        }
        $tmp = self::tmpDirectory();
        if (!is_dir($tmp) || !is_writable($tmp)) {
            return 'The directory ' . $tmp . ' does not exist or is not writable for the web server; the agent keeps its settings and its backups there.';
        }

        return null;
    }

    /**
     * Loads the tool as a library, once. The tool unpacks itself next to its file, so the directory of the component must be writable for the web server.
     *
     * @throws RuntimeException the tool is not there or cannot unpack itself
     */
    public static function loadTool()
    {
        if (class_exists('ThreadSafe\\Web\\AgentPlugin', false)) {
            return;
        }
        $directory = self::toolDirectory();
        $file = $directory . '/' . self::TOOL;
        if (!is_file($file)) {
            throw new RuntimeException('The file ' . self::TOOL . ' is missing from the component directory. A site that was restored from a backup has no agent: the tool leaves itself out of every backup, because a copy cannot use the pairing of the live site. To use the agent on this copy, install the component again from its ZIP and pair it anew.');
        }
        if (!is_dir($directory . '/.threadsafe-backup') && !is_writable($directory)) {
            throw new RuntimeException('The component directory ' . $directory . ' is not writable for the web server: the tool unpacks itself into a hidden directory there, once.');
        }
        define('THREADSAFE_LIBRARY', true);
        require_once $file;   // the stub returns to here after it has loaded the classes
        if (!class_exists('ThreadSafe\\Web\\AgentPlugin', false)) {
            throw new RuntimeException('The tool ' . self::TOOL . ' did not load its program.');
        }
    }

    /** @return \ThreadSafe\Web\AgentPlugin */
    public static function agent()
    {
        self::loadTool();
        $class = 'ThreadSafe\\Web\\AgentPlugin';

        return new $class(rtrim(JPATH_ROOT, '/\\'), self::tmpDirectory(), self::toolDirectory(), null, self::TOOL, 'joomla');
    }

    /** Runs a step with the agent; what goes wrong comes back as a sentence instead of ending the request. Null means it went well. */
    public static function attempt($step)
    {
        try {
            if (($problem = self::problem()) !== null) {
                return $problem;
            }
            $step(self::agent());

            return null;
        } catch (Throwable $e) {
            return $e->getMessage();
        }
    }
}
